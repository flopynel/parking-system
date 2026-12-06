#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include "esp_camera.h"
#include "soc/soc.h"
#include "soc/rtc_cntl_reg.h"
#include <Wire.h>
#include <Adafruit_GFX.h>
#include <Adafruit_SSD1306.h>
#include <ESP32Servo.h>

// =========================================================================
// CONFIGURARE WI-FI SI SERVER
// =========================================================================
const char* WIFI_SSID = "S21 Ultra 5G";
const char* WIFI_PASS = "cristian";
// Baza API-ului: <API_BASE>/capture, <API_BASE>/device, <API_BASE>/sessions/<id>/cancel
const char* API_BASE = "https://parking.hailamasina.ro/api/parking";

// =========================================================================
// PINI CAMERA OV2640 (AI-THINKER ESP32-CAM)
// =========================================================================
#define PWDN_GPIO_NUM     32
#define RESET_GPIO_NUM    -1
#define XCLK_GPIO_NUM      0
#define SIOD_GPIO_NUM     26
#define SIOC_GPIO_NUM     27
#define Y9_GPIO_NUM       35
#define Y8_GPIO_NUM       34
#define Y7_GPIO_NUM       39
#define Y6_GPIO_NUM       36
#define Y5_GPIO_NUM       21
#define Y4_GPIO_NUM       19
#define Y3_GPIO_NUM       18
#define Y2_GPIO_NUM        5
#define VSYNC_GPIO_NUM    25
#define HREF_GPIO_NUM     23
#define PCLK_GPIO_NUM     22

// =========================================================================
// PINI PERIFERICE
// =========================================================================
#define I2C_SDA       14
#define I2C_SCL       15
#define TRIG_COMUN    12
#define ECHO_INTRARE  13
#define ECHO_IESIRE   3   // GPIO3 (U0RXD). NU folosi GPIO16: e CS-ul PSRAM pe ESP32-CAM!
#define SERVO_PIN     2
#define FLASH_LED     4

#define SCREEN_WIDTH  128
#define SCREEN_HEIGHT 32
Adafruit_SSD1306 display(SCREEN_WIDTH, SCREEN_HEIGHT, &Wire, -1);
Servo barrierServo;

const float PRAG_DETECTIE_CM = 8.0;
const float PRAG_ELIBERARE_CM = 12.0;
const unsigned long TIMEOUT_TRANZIT = 8000;
const int PAUZA_INAINTE_DE_POZA_SEC = 3;            // masina ajunge in fata camerei inainte de captura
const unsigned long INTERVAL_SINCRONIZARE = 1000;  // cat de des intrebam serverul (ms)
const unsigned long SERVER_OFFLINE_DUPA = 8000;    // fara raspuns de atata timp -> mod offline
bool cameraOk = false;

// Valori locale (folosite si cand serverul nu raspunde). Cand serverul e online le preluam de acolo,
// asa ca inchiderea unei sesiuni / schimbarea capacitatii din pagina ajung si pe placa.
int capacitateMax = 5;
int masiniPrezente = 0;
// Dupa un tranzit ignoram scurt valorile de la server (pot fi dintr-o cerere pornita inainte de tranzit)
unsigned long ignoraServerPanaLa = 0;

// =========================================================================
// STARE PARTAJATA intre task-ul de comunicatie (core 0) si loop() (core 1)
// =========================================================================
SemaphoreHandle_t httpMutex;                  // o singura conexiune HTTPS odata (memorie TLS limitata)
volatile bool senzor1Activ = false;           // raportate serverului -> afisate in pagina
volatile bool senzor2Activ = false;
volatile bool barieraRidicata = false;
volatile bool comandaManualaDeschis = false;  // butonul "Actioneaza Bariera Manual" din pagina
volatile int serverOcupate = 0;
volatile int serverCapacitate = 5;
volatile unsigned long ultimulRaspunsServer = 0;
volatile bool amRaspunsServer = false;

struct RaspunsCaptura {
  bool valid = false;   // serverul a raspuns cu JSON valid
  bool allow = true;
  String plate;
  String reasonCode;    // FULL | UNAUTHORIZED | UNREAD
  String sessionId;
  int spot = 0;
};

bool initCamera();
void conectareWiFi();
float citesteSenzorCm(int echoPin);
void actualizeazaOLED(String rand1, String rand2);
void afiseazaStareParcare();
void asteaptaEliberareSenzori();
RaspunsCaptura trimitePozaLaServer(const char* tipEveniment);
void anuleazaSesiune(const String& sessionId);
void taskComunicatie(void* param);

bool serverOnline() {
  return amRaspunsServer && (millis() - ultimulRaspunsServer < SERVER_OFFLINE_DUPA);
}

void seteazaBariera(bool ridicata) {
  barrierServo.write(ridicata ? 90 : 0);
  barieraRidicata = ridicata;
}

// Dupa un tranzit, bariera ramane sus doar daca a fost ridicata manual din pagina
void coboaraBarieraDupaTranzit() {
  seteazaBariera(serverOnline() && comandaManualaDeschis);
}

void setup() {
  WRITE_PERI_REG(RTC_CNTL_BROWN_OUT_REG, 0);
  // Doar TX (GPIO1) pentru log-uri; RX (GPIO3) e folosit de senzorul de iesire
  Serial.begin(115200, SERIAL_8N1, -1, 1);
  delay(500);

  pinMode(TRIG_COMUN, OUTPUT);
  pinMode(ECHO_INTRARE, INPUT);
  pinMode(ECHO_IESIRE, INPUT);
  pinMode(FLASH_LED, OUTPUT);
  digitalWrite(FLASH_LED, LOW);

  // 1. OLED
  Wire.begin(I2C_SDA, I2C_SCL);
  if (!display.begin(SSD1306_SWITCHCAPVCC, 0x3C)) {
    Serial.println("EROARE: Nu gasesc OLED-ul!");
  }

  actualizeazaOLED("INIT SISTEM", "PORNIRE...");
  delay(1000);

  // 2. Camera OV2640 (Pornita PRIMA, inainte de Wi-Fi, pentru a prinde RAM contiguu)
  cameraOk = initCamera();
  if (!cameraOk) {
    actualizeazaOLED("EROARE CAMERA!", "VERIFICA PANGLICA");
    Serial.println("EROARE CRITICA: Camera OV2640 nu a putut fi initializata!");
  } else {
    actualizeazaOLED("CAMERA OK", "PORNIRE WIFI...");
  }
  delay(1000);

  // 3. Servomotor SG90
  ESP32PWM::allocateTimer(2);
  barrierServo.setPeriodHertz(50);
  barrierServo.attach(SERVO_PIN, 500, 2400);
  seteazaBariera(false);

  // 4. Wi-Fi
  conectareWiFi();

  // 5. Comunicatia periodica cu serverul ruleaza separat pe core 0,
  //    ca loop()-ul (senzori, bariera) sa nu fie blocat de cererile HTTPS
  httpMutex = xSemaphoreCreateMutex();
  xTaskCreatePinnedToCore(taskComunicatie, "comunicatie", 12288, NULL, 1, NULL, 0);

  afiseazaStareParcare();
}

bool initCamera() {
  camera_config_t config = {};
  config.ledc_channel = LEDC_CHANNEL_0;
  config.ledc_timer = LEDC_TIMER_0;
  config.pin_d0 = Y2_GPIO_NUM;
  config.pin_d1 = Y3_GPIO_NUM;
  config.pin_d2 = Y4_GPIO_NUM;
  config.pin_d3 = Y5_GPIO_NUM;
  config.pin_d4 = Y6_GPIO_NUM;
  config.pin_d5 = Y7_GPIO_NUM;
  config.pin_d6 = Y8_GPIO_NUM;
  config.pin_d7 = Y9_GPIO_NUM;
  config.pin_xclk = XCLK_GPIO_NUM;
  config.pin_pclk = PCLK_GPIO_NUM;
  config.pin_vsync = VSYNC_GPIO_NUM;
  config.pin_href = HREF_GPIO_NUM;
  config.pin_sccb_sda = SIOD_GPIO_NUM;
  config.pin_sccb_scl = SIOC_GPIO_NUM;
  config.pin_pwdn = PWDN_GPIO_NUM;
  config.pin_reset = RESET_GPIO_NUM;
  config.xclk_freq_hz = 10000000; // Redus la 10MHz pentru stabilitate maxima pe cabluri lungi
  config.pixel_format = PIXFORMAT_JPEG;
  config.grab_mode = CAMERA_GRAB_WHEN_EMPTY;
  config.fb_count = 1;
  if (psramFound()) {
    config.frame_size = FRAMESIZE_VGA;
    config.jpeg_quality = 15;
    config.fb_location = CAMERA_FB_IN_PSRAM;
  } else {
    // Fara PSRAM, framebuffer-ul trebuie sa incapa in DRAM
    Serial.println("ATENTIE: PSRAM negasit, folosesc rezolutie mica in DRAM");
    config.frame_size = FRAMESIZE_QVGA;
    config.jpeg_quality = 20;
    config.fb_location = CAMERA_FB_IN_DRAM;
  }

  esp_err_t err = esp_camera_init(&config);
  if (err != ESP_OK) {
    Serial.printf("Eroare init camera: 0x%x\n", err);
    return false;
  }
  return true;
}

void conectareWiFi() {
  actualizeazaOLED("WIFI:", WIFI_SSID);
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);

  int incercari = 0;
  while (WiFi.status() != WL_CONNECTED && incercari < 30) {
    delay(500);
    Serial.print(".");
    incercari++;
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println("\nWiFi Conectat! IP: " + WiFi.localIP().toString());
    actualizeazaOLED("WIFI OK", WiFi.localIP().toString());
    delay(1500);
  } else {
    Serial.println("\nEroare: Nu s-a putut conecta la WiFi.");
    actualizeazaOLED("WIFI EROARE", "VERIFICA HOTSPOT");
    delay(2000);
  }
}

float citesteSenzorCm(int echoPin) {
  digitalWrite(TRIG_COMUN, LOW);
  delayMicroseconds(2);
  digitalWrite(TRIG_COMUN, HIGH);
  delayMicroseconds(10);
  digitalWrite(TRIG_COMUN, LOW);

  long durata = pulseIn(echoPin, HIGH, 25000);
  if (durata == 0) return 999.0;
  return durata * 0.0343 / 2.0;
}

void actualizeazaOLED(String rand1, String rand2) {
  display.clearDisplay();
  display.setTextColor(SSD1306_WHITE);
  display.setTextSize(1);
  display.setCursor(0, 0);
  display.println(rand1);
  display.setTextSize(2);
  display.setCursor(0, 14);
  display.println(rand2);
  display.display();
}

void afiseazaStareParcare() {
  if (barieraRidicata && comandaManualaDeschis) {
    actualizeazaOLED("BARIERA DIN PAGINA", "RIDICATA");
    return;
  }
  int libere = max(0, capacitateMax - masiniPrezente);
  String statusSus;
  if (serverOnline()) statusSus = (libere > 0) ? "PARCARE DISPONIBILA" : "PARCARE COMPLETA!";
  else statusSus = (libere > 0) ? "DISPONIBIL (OFFLINE)" : "COMPLET (OFFLINE)";
  String statusJos = "LIBER: " + String(libere) + "/" + String(capacitateMax);
  actualizeazaOLED(statusSus, statusJos);
}

// =========================================================================
// COMUNICATIE CU SERVERUL
// =========================================================================
// Trimite o cerere HTTPS si intoarce codul HTTP (<= 0 = eroare de retea). Raspunsul ajunge in `raspuns`.
int cerereHttp(const String& url, bool post, uint8_t* body, size_t len, const char* tipEveniment,
               String& raspuns, uint16_t timeoutMs) {
  if (WiFi.status() != WL_CONNECTED) return -1;
  int cod = -1;
  xSemaphoreTake(httpMutex, portMAX_DELAY);
  {
    WiFiClientSecure client;
    client.setInsecure();
    HTTPClient http;
    if (http.begin(client, url)) {
      http.setTimeout(timeoutMs);
      if (tipEveniment) {
        http.addHeader("Content-Type", "image/jpeg");
        http.addHeader("X-Event-Type", tipEveniment);
      }
      if (!post) cod = http.GET();
      else if (body) cod = http.POST(body, len);
      else cod = http.POST(String(""));
      if (cod > 0) raspuns = http.getString();
      http.end();
    }
  }
  xSemaphoreGive(httpMutex);
  return cod;
}

// Sincronizare periodica: trimitem starea senzorilor si a barierei (afisate in pagina) si primim
// comanda manuala de bariera, numarul de masini si capacitatea setate din pagina.
void taskComunicatie(void* param) {
  for (;;) {
    if (WiFi.status() != WL_CONNECTED) {
      WiFi.reconnect();
      vTaskDelay(pdMS_TO_TICKS(3000));
      continue;
    }

    String url = String(API_BASE) + "/device?s1=" + (senzor1Activ ? "1" : "0") +
                 "&s2=" + (senzor2Activ ? "1" : "0") + "&barrier=" + (barieraRidicata ? "1" : "0");
    String raspuns;
    int cod = cerereHttp(url, false, nullptr, 0, nullptr, raspuns, 5000);
    if (cod == 200) {
      JsonDocument doc;
      if (!deserializeJson(doc, raspuns)) {
        serverOcupate = doc["occupied"] | (int)serverOcupate;
        serverCapacitate = doc["capacity"] | (int)serverCapacitate;
        comandaManualaDeschis = doc["manualOpen"] | false;
        ultimulRaspunsServer = millis();
        amRaspunsServer = true;
      }
    } else {
      Serial.printf("[SYNC] Eroare HTTP: %d\n", cod);
    }
    vTaskDelay(pdMS_TO_TICKS(INTERVAL_SINCRONIZARE));
  }
}

// Aplicam pe placa ce s-a schimbat din pagina (doar cand nu e niciun tranzit in desfasurare)
void aplicaStareServer() {
  if (!serverOnline() || (long)(millis() - ignoraServerPanaLa) < 0) return;
  bool schimbat = false;
  if (masiniPrezente != serverOcupate || capacitateMax != serverCapacitate) {
    masiniPrezente = serverOcupate;
    capacitateMax = serverCapacitate;
    schimbat = true;
  }
  if (barieraRidicata != comandaManualaDeschis) {
    seteazaBariera(comandaManualaDeschis);
    schimbat = true;
  }
  if (schimbat) afiseazaStareParcare();
}

RaspunsCaptura trimitePozaLaServer(const char* tipEveniment) {
  RaspunsCaptura r;
  actualizeazaOLED("CAPTURA FOTO...", tipEveniment);
  digitalWrite(FLASH_LED, HIGH);
  delay(100);

  camera_fb_t * fb = NULL;
  if (cameraOk) {
    fb = esp_camera_fb_get();          // primul cadru e de obicei vechi -> il aruncam
    if (fb) esp_camera_fb_return(fb);
    fb = esp_camera_fb_get();
  }
  digitalWrite(FLASH_LED, LOW);

  if (!fb) {
    Serial.println("Eroare cadru camera!");
    return r;  // valid = false -> decizie locala
  }

  actualizeazaOLED("CITIRE NUMAR...", String(fb->len / 1024) + " KB");
  String raspuns;
  // OCR-ul de pe server poate dura cateva secunde -> timeout generos
  int cod = cerereHttp(String(API_BASE) + "/capture?type=" + tipEveniment, true,
                       fb->buf, fb->len, tipEveniment, raspuns, 25000);
  esp_camera_fb_return(fb);
  Serial.printf("HTTP POST Status: %d\n", cod);
  if (cod <= 0) return r;
  Serial.println("Raspuns: " + raspuns);

  JsonDocument doc;
  if (cod == 200 && !deserializeJson(doc, raspuns)) {
    r.valid = true;
    r.allow = doc["allow"] | true;
    r.plate = doc["plate"] | "";
    r.reasonCode = doc["reasonCode"] | "";
    r.sessionId = doc["sessionId"] | "";
    r.spot = doc["spot"] | 0;
  }
  return r;
}

// Masina nu a trecut de bariera in timp util -> stergem sesiunea creata la captura
void anuleazaSesiune(const String& sessionId) {
  if (sessionId.isEmpty()) return;
  String raspuns;
  int cod = cerereHttp(String(API_BASE) + "/sessions/" + sessionId + "/cancel", true,
                       nullptr, 0, nullptr, raspuns, 8000);
  Serial.printf("Anulare sesiune %s: %d\n", sessionId.c_str(), cod);
}

void asteaptaEliberareSenzori() {
  while (true) {
    bool s1 = citesteSenzorCm(ECHO_INTRARE) < PRAG_ELIBERARE_CM;
    bool s2 = citesteSenzorCm(ECHO_IESIRE) < PRAG_ELIBERARE_CM;
    senzor1Activ = s1;
    senzor2Activ = s2;
    if (!s1 && !s2) break;
    delay(100);
  }
  senzor1Activ = false;
  senzor2Activ = false;
  delay(400);
}

// Pauza dintre detectia senzorului si poza, cu numaratoare inversa pe OLED
void pauzaInaintePoza(const char* titlu) {
  for (int s = PAUZA_INAINTE_DE_POZA_SEC; s > 0; s--) {
    actualizeazaOLED(titlu, "POZA IN " + String(s) + "s");
    delay(1000);
  }
}

void afiseazaRespingere(const RaspunsCaptura& r) {
  if (r.reasonCode == "UNAUTHORIZED") actualizeazaOLED("ACCES NEAUTORIZAT", r.plate);
  else if (r.reasonCode == "UNREAD") actualizeazaOLED("NR. NECITIT", "RESPINS");
  else actualizeazaOLED("ACCES RESPINS!", "PLIN " + String(masiniPrezente) + "/" + String(capacitateMax));
}

void loop() {
  float distIntrare = citesteSenzorCm(ECHO_INTRARE);
  delay(30);
  float distIesire = citesteSenzorCm(ECHO_IESIRE);
  senzor1Activ = distIntrare < PRAG_DETECTIE_CM;
  senzor2Activ = distIesire < PRAG_DETECTIE_CM;

  if (senzor1Activ) {
    // ---------------- INTRARE: decizia o ia serverul (whitelist, locuri libere) ----------------
    RaspunsCaptura r;
    if (!serverOnline() && masiniPrezente >= capacitateMax) {
      r.allow = false;                 // offline si plin: respingem local, fara poza
    } else {
      pauzaInaintePoza("VEHICUL LA INTRARE");
      // Masina a plecat de la bariera in timpul pauzei -> nu facem poza degeaba
      if (citesteSenzorCm(ECHO_INTRARE) >= PRAG_ELIBERARE_CM) {
        Serial.println("Vehiculul a plecat de la senzorul 1 inainte de poza");
        afiseazaStareParcare();
        return;
      }
      r = trimitePozaLaServer("ENTRY");
      if (!r.valid) r.allow = masiniPrezente < capacitateMax;  // server indisponibil -> decizie locala
    }

    if (!r.allow) {
      afiseazaRespingere(r);
      delay(2500);
      asteaptaEliberareSenzori();
      afiseazaStareParcare();
      return;
    }

    if (r.valid && r.spot > 0) actualizeazaOLED("INTRARE OK - MERGETI", "LOCUL " + String(r.spot));
    else actualizeazaOLED("INTRARE OK", "AVANSATI->");
    seteazaBariera(true);

    unsigned long startTranzit = millis();
    bool intrareConfirmata = false;
    while (millis() - startTranzit < TIMEOUT_TRANZIT) {
      if (citesteSenzorCm(ECHO_IESIRE) < PRAG_DETECTIE_CM) {
        senzor2Activ = true;
        intrareConfirmata = true;
        break;
      }
      delay(50);
    }

    if (intrareConfirmata) {
      masiniPrezente++;
      asteaptaEliberareSenzori();
    } else {
      Serial.println("Intrare neconfirmata de senzorul 2 in 8s -> tranzit anulat");
      actualizeazaOLED("NU A INTRAT IN 8s", "ANULAT");
      if (r.valid) anuleazaSesiune(r.sessionId);  // altfel serverul ar numara o masina care nu a intrat
      delay(1500);
    }
    coboaraBarieraDupaTranzit();
    ignoraServerPanaLa = millis() + 2500;
    afiseazaStareParcare();
  }
  else if (senzor2Activ) {
    // ---------------- IESIRE ----------------
    actualizeazaOLED("IESIRE...", "<-AVANSATI");
    seteazaBariera(true);

    unsigned long startTranzit = millis();
    bool iesireConfirmata = false;
    while (millis() - startTranzit < TIMEOUT_TRANZIT) {
      if (citesteSenzorCm(ECHO_INTRARE) < PRAG_DETECTIE_CM) {
        senzor1Activ = true;
        iesireConfirmata = true;
        break;
      }
      delay(50);
    }

    if (iesireConfirmata) {
      pauzaInaintePoza("IESIRE CONFIRMATA");
      RaspunsCaptura r = trimitePozaLaServer("EXIT");  // serverul inchide sesiunea si elibereaza locul
      if (masiniPrezente > 0) masiniPrezente--;
      if (r.valid && r.plate.length()) actualizeazaOLED("DRUM BUN!", r.plate);
      asteaptaEliberareSenzori();
    }
    coboaraBarieraDupaTranzit();
    ignoraServerPanaLa = millis() + 2500;
    afiseazaStareParcare();
  }
  else {
    aplicaStareServer();
  }

  delay(80);
}
