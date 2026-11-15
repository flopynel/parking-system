<?php
// =========================================================================
// SMART PARKING API — "baza de date" in 3 fisiere JSON (folderul data/):
//   data/gestionare.json  — starea parcarii: capacitate, locuri ocupate, bariera, ultima captura, setari
//   data/autorizare.json  — numerele autorizate (whitelist)
//   data/istoric.json     — jurnalul intrarilor / iesirilor / respingerilor
//
// Rute (prin .htaccess: /api/parking/<ruta> -> api.php?route=<ruta>):
//   GET    status                     starea completa pentru dashboard
//   POST   capture                    poza de la ESP32-CAM (header X-Event-Type: ENTRY | EXIT)
//   POST   barrier                    actionare manuala bariera
//   POST   settings                   { maxCapacity, whitelistOnly }
//   GET    whitelist                  lista numerelor autorizate
//   POST   whitelist                  { plate, owner, phone }
//   DELETE whitelist/<numar>          sterge un numar autorizat
//   POST   sessions/<id>/close        inchide manual o sesiune (masina iesita fara captura)
//   POST   sessions/<id>/notify       trimite SMS proprietarului (prin SMS_WEBHOOK_URL)
//   GET    device?s1=0&s2=0&barrier=0  ESP32: raporteaza senzorii/bariera, primeste comanda manuala,
//                                      locurile ocupate si capacitatea (apelat ~1/secunda)
//   POST   sessions/<id>/cancel       ESP32: masina nu a trecut de bariera in 8s -> anulam intrarea
// =========================================================================

// Cheie pentru operatiile din dashboard (whitelist, bariera, setari, inchidere sesiune).
// Lasa "" ca sa dezactivezi verificarea. Daca o setezi, pune aceeasi cheie in Setari -> "Cheie API".
const ADMIN_API_KEY = "";
// URL optional pentru trimiterea SMS-urilor (primeste POST JSON: { phone, plate, message }).
const SMS_WEBHOOK_URL = "";
// Cheie OCR.space ('helloworld' = cheie de test, limitata)
const OCR_API_KEY = 'K8108952421348188957';
// Cate inregistrari pastram in istoric (cele mai vechi sunt sterse, impreuna cu pozele lor)
const HISTORY_LIMIT = 1000;
// Cat timp ramane bariera afisata ca "ridicata" dupa o captura, cand placa nu raporteaza (secunde)
const BARRIER_AUTO_OPEN_SEC = 8;
// Placa e considerata conectata daca a apelat "device" in ultimele X secunde
const DEVICE_TIMEOUT_SEC = 10;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Api-Key, X-Event-Type");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

date_default_timezone_set('Europe/Bucharest');

$dataDir = __DIR__ . '/data';
$uploadsDir = __DIR__ . '/uploads';
if (!is_dir($dataDir)) mkdir($dataDir, 0755, true);
if (!is_dir($uploadsDir)) mkdir($uploadsDir, 0755, true);

const FILE_GESTIONARE = 'gestionare.json';
const FILE_AUTORIZARE = 'autorizare.json';
const FILE_ISTORIC = 'istoric.json';

// =========================================================================
// UTILITARE
// =========================================================================

// "cv 54-flo" -> "CV54FLO", pentru comparatii intre numere scrise diferit
function normalizePlate($plate) {
    return preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$plate));
}

// "cv54  flo" -> "CV54 FLO" (forma afisata: majuscule, spatii simple)
function cleanPlate($plate) {
    return trim(preg_replace('/\s+/', ' ', strtoupper((string)$plate)));
}

function respond($payload, $code = 200) {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail($message, $code = 400) {
    respond(["ok" => false, "error" => $message], $code);
}

function jsonBody() {
    $body = json_decode(file_get_contents('php://input'), true);
    return is_array($body) ? $body : [];
}

function requireAdmin() {
    if (ADMIN_API_KEY === "") return;
    $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if (!hash_equals(ADMIN_API_KEY, $key)) fail("Cheie API invalida", 401);
}

function nowMs() {
    return (int)round(microtime(true) * 1000);
}

// ---- Acces la fisiere ---------------------------------------------------
// Un singur lock global (data/.lock) serializeaza toate scrierile, ca o captura (care asteapta OCR-ul)
// sa nu suprascrie o modificare facuta intre timp din dashboard. Citirile iau lock partajat.

$lockHandle = null;

function lockData($exclusive) {
    global $lockHandle, $dataDir;
    if (!$lockHandle) $lockHandle = fopen($dataDir . '/.lock', 'c');
    flock($lockHandle, $exclusive ? LOCK_EX : LOCK_SH);
}

function unlockData() {
    global $lockHandle;
    if ($lockHandle) flock($lockHandle, LOCK_UN);
}

function readJson($name, $default) {
    global $dataDir;
    $path = $dataDir . '/' . $name;
    if (!file_exists($path)) return $default;
    $value = json_decode(file_get_contents($path), true);
    return is_array($value) ? $value : $default;
}

function writeJson($name, $value) {
    global $dataDir;
    $path = $dataDir . '/' . $name;
    $tmp = $path . '.tmp';
    file_put_contents($tmp, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $path);
}

// Ruleaza $fn sub lock exclusiv; $fn primeste cele 3 "tabele" prin referinta.
// Se salveaza doar fisierele din $save (ESP32 apeleaza "device" in fiecare secunda — nu rescriem istoricul degeaba).
function transaction(callable $fn, array $save = [FILE_GESTIONARE, FILE_AUTORIZARE, FILE_ISTORIC]) {
    lockData(true);
    try {
        $g = loadGestionare();
        $a = readJson(FILE_AUTORIZARE, []);
        $h = readJson(FILE_ISTORIC, []);
        $hOriginal = $h;
        reconcileSpots($g, $h);
        $result = $fn($g, $a, $h);
        reconcileSpots($g, $h);
        if (in_array(FILE_GESTIONARE, $save, true)) writeJson(FILE_GESTIONARE, $g);
        if (in_array(FILE_AUTORIZARE, $save, true)) writeJson(FILE_AUTORIZARE, $a);
        // Istoricul se salveaza si cand reconcileSpots a atribuit locuri (ca locul sa nu se schimbe la fiecare cerere)
        if (in_array(FILE_ISTORIC, $save, true) || $h !== $hOriginal) writeJson(FILE_ISTORIC, trimHistory($h));
        return $result;
    } finally {
        unlockData();
    }
}

function defaultGestionare() {
    return [
        "maxCapacity" => 5,
        "whitelistOnly" => false,   // true = intra doar numerele din autorizare.json
        "lastSeen" => 0,
        "barrier" => ["manualOpen" => false, "autoOpenUntil" => 0],
        "deviceSeen" => 0,          // ultimul apel "device" de la ESP32
        "barrierReported" => false, // pozitia reala a barierei, raportata de ESP32
        "sensor1Active" => false,
        "sensor2Active" => false,
        "activeSpots" => [],        // [{ spot, plate, entryAt, sessionId }]
        "lastCapture" => null,
    ];
}

function loadGestionare() {
    return array_replace(defaultGestionare(), readJson(FILE_GESTIONARE, []));
}

// Pastram doar ultimele HISTORY_LIMIT inregistrari, dar niciodata nu stergem masini aflate in parcare.
function trimHistory($history) {
    global $uploadsDir;
    if (count($history) <= HISTORY_LIMIT) return $history;
    $keep = [];
    $removed = [];
    foreach ($history as $i => $s) {
        if ($i < HISTORY_LIMIT || $s['status'] === 'parked') $keep[] = $s;
        else $removed[] = $s;
    }
    foreach ($removed as $s) {
        foreach ([$s['photo'] ?? '', $s['exitPhoto'] ?? ''] as $photo) {
            if (preg_match('#^/uploads/(cap_[\w.-]+\.jpg)$#', $photo, $m)) @unlink($uploadsDir . '/' . $m[1]);
        }
    }
    return $keep;
}

// Istoricul e sursa de adevar pentru masinile din parcare: locurile ocupate (gestionare.json) se
// reconstruiesc din sesiunile "parked". Astfel locuri ramase fara sesiune (fisiere desincronizate)
// nu mai blocheaza parcarea, iar o sesiune "parked" fara loc primeste unul.
function reconcileSpots(&$g, &$history) {
    $cap = max(1, (int)$g['maxCapacity']);
    $spots = [];
    $used = [];
    $needSpot = [];
    foreach ($history as $i => $s) {
        if (($s['status'] ?? '') !== 'parked') continue;
        $spot = (int)($s['spot'] ?? 0);
        if ($spot >= 1 && $spot <= $cap && !isset($used[$spot])) {
            $used[$spot] = true;
            $spots[] = ["spot" => $spot, "plate" => $s['plate'], "entryAt" => $s['entryAt'], "sessionId" => $s['id']];
        } else {
            $needSpot[] = $i;
        }
    }
    foreach ($needSpot as $i) {
        $free = array_values(array_diff(range(1, $cap), array_keys($used)));
        $s = $history[$i];
        if (!$free) {
            // Mai multe masini decat locuri (ex: capacitate redusa) — o afisam fara loc pe harta
            $history[$i]['spot'] = null;
            continue;
        }
        $spot = $free[array_rand($free)];
        $used[$spot] = true;
        $history[$i]['spot'] = $spot;
        $spots[] = ["spot" => $spot, "plate" => $s['plate'], "entryAt" => $s['entryAt'], "sessionId" => $s['id']];
    }
    $g['activeSpots'] = $spots;
}


function findWhitelist($whitelist, $plate) {
    $n = normalizePlate($plate);
    if ($n === '') return null;
    foreach ($whitelist as $w) {
        if (normalizePlate($w['plate']) === $n) return $w;
    }
    return null;
}

function freeSpots($g) {
    $taken = array_column($g['activeSpots'], 'spot');
    return array_values(array_filter(range(1, max(1, $g['maxCapacity'])), fn($n) => !in_array($n, $taken, true)));
}

// Nu avem senzori pe fiecare loc, asa ca atribuim un loc liber la intamplare
function randomFreeSpot($g) {
    $free = freeSpots($g);
    return $free ? $free[array_rand($free)] : null;
}

function deviceConnected($g) {
    return (time() - $g['deviceSeen']) < DEVICE_TIMEOUT_SEC;
}

// Pozitia barierei afisata in pagina: cea raportata de placa (plus comanda manuala in curs de preluare);
// daca placa nu raporteaza, o estimam din capturi.
function barrierOpenNow($g) {
    if (deviceConnected($g)) return $g['barrierReported'] || $g['barrier']['manualOpen'];
    return $g['barrier']['manualOpen'] || time() < $g['barrier']['autoOpenUntil'];
}

// Marcheaza o sesiune ca iesita si elibereaza locul ei.
function closeSessionAt(&$g, &$history, $idx, $note = null, $exitPhoto = null) {
    $id = $history[$idx]['id'];
    $history[$idx]['status'] = 'exited';
    $history[$idx]['exitAt'] = nowMs();
    $history[$idx]['spot'] = null;
    if ($note) $history[$idx]['note'] = $note;
    if ($exitPhoto) $history[$idx]['exitPhoto'] = $exitPhoto;
    $g['activeSpots'] = array_values(array_filter($g['activeSpots'], fn($a) => $a['sessionId'] !== $id));
}

function computeStats($history) {
    $todayStart = strtotime('today') * 1000;
    $entries = 0; $exits = 0; $rejected = 0; $stayTotal = 0;
    foreach ($history as $s) {
        if ($s['entryAt'] >= $todayStart) {
            if (!empty($s['cancelled'])) continue;   // tranzit anulat: nici intrare, nici respingere
            if ($s['status'] === 'blocked') $rejected++;
            elseif (empty($s['exitOnly'])) $entries++;
        }
        if (!empty($s['exitAt']) && $s['exitAt'] >= $todayStart) {
            $exits++;
            $stayTotal += $s['exitAt'] - $s['entryAt'];
        }
    }
    return [
        "entriesToday" => $entries,
        "exitsToday" => $exits,
        "avgStayMinutes" => $exits ? (int)round($stayTotal / $exits / 60000) : 0,
        "rejectedToday" => $rejected,
    ];
}

// =========================================================================
// MIGRARE din vechiul parking_data.json (o singura data)
// =========================================================================
$legacyFile = __DIR__ . '/parking_data.json';
if (file_exists($legacyFile) && !file_exists($dataDir . '/' . FILE_GESTIONARE)) {
    lockData(true);
    $old = json_decode(file_get_contents($legacyFile), true) ?: [];
    $whitelist = array_map(fn($w) => [
        "plate" => cleanPlate($w['plate'] ?? ''), "owner" => $w['owner'] ?? '', "phone" => $w['phone'] ?? '',
    ], $old['whitelist'] ?? []);
    $g = defaultGestionare();
    $g['maxCapacity'] = (int)($old['maxCapacity'] ?? 5);
    $history = [];
    foreach ($old['sessions'] ?? [] as $s) {
        $exit = DateTime::createFromFormat('d.m.Y, H:i:s', $s['exitTime'] ?? '');
        $entryAt = isset($s['entryTs']) ? $s['entryTs'] * 1000 : nowMs();
        $parked = ($s['status'] ?? '') === 'În Parcare';
        $session = [
            "id" => (string)($s['id'] ?? uniqid()),
            "plate" => $s['plate'] ?? 'NECUNOSCUT',
            "accessType" => strpos($s['accessType'] ?? '', 'Whitelist') !== false ? 'whitelist' : 'visitor',
            "entryAt" => $entryAt,
            "exitAt" => $exit ? $exit->getTimestamp() * 1000 : null,
            "status" => $parked ? 'parked' : 'exited',
            "spot" => null,
            "photo" => $s['photoUrl'] ?? '',
            "confidence" => 0,
        ];
        if (!empty($s['exitNote'])) $session['note'] = $s['exitNote'];
        if ($parked) {
            $spot = randomFreeSpot($g);
            if ($spot !== null) {
                $session['spot'] = $spot;
                $g['activeSpots'][] = ["spot" => $spot, "plate" => $session['plate'], "entryAt" => $entryAt, "sessionId" => $session['id']];
            } else {
                $session['status'] = 'exited';
                $session['exitAt'] = $entryAt;
            }
        }
        $history[] = $session;
    }
    writeJson(FILE_GESTIONARE, $g);
    writeJson(FILE_AUTORIZARE, $whitelist);
    writeJson(FILE_ISTORIC, $history);
    rename($legacyFile, $legacyFile . '.migrated');
    unlockData();
}

// Initializare fisiere la prima rulare
if (!file_exists($dataDir . '/' . FILE_GESTIONARE)) {
    lockData(true);
    if (!file_exists($dataDir . '/' . FILE_GESTIONARE)) {
        writeJson(FILE_GESTIONARE, defaultGestionare());
        writeJson(FILE_AUTORIZARE, [
            ["plate" => "CV 10 PRO", "owner" => "Soare Florin", "phone" => "0700000000"],
            ["plate" => "BV 25 XYZ", "owner" => "Test Auto 1", "phone" => "0700000001"],
        ]);
        writeJson(FILE_ISTORIC, []);
    }
    unlockData();
}

// =========================================================================
// RUTARE
// =========================================================================
// Ruta vine din .htaccess (?route=...) sau, ca rezerva, din URL (/api/parking/<ruta>)
$route = $_GET['route'] ?? '';
if ($route === '') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('#/api/parking/(.+)$#', (string)$path, $m)) $route = $m[1];
}
$route = trim(urldecode($route), '/');
$method = $_SERVER['REQUEST_METHOD'];

// ---- GET status ---------------------------------------------------------
if ($route === 'status' && $method === 'GET') {
    lockData(false);
    $g = loadGestionare();
    $a = readJson(FILE_AUTORIZARE, []);
    $h = readJson(FILE_ISTORIC, []);
    unlockData();
    reconcileSpots($g, $h);

    $device = deviceConnected($g);
    respond([
        "esp32Online" => $device || (time() - $g['lastSeen']) < 120,
        "occupiedSpots" => count($g['activeSpots']),
        "maxCapacity" => $g['maxCapacity'],
        "whitelistOnly" => $g['whitelistOnly'],
        "barrierState" => barrierOpenNow($g) ? "OPEN" : "CLOSED",
        "sensor1Active" => $device && $g['sensor1Active'],
        "sensor2Active" => $device && $g['sensor2Active'],
        "stats" => computeStats($h),
        "lastCapture" => $g['lastCapture'],
        "activeSpots" => array_map(fn($s) => ["spot" => $s['spot'], "plate" => $s['plate'], "entryAt" => $s['entryAt']], $g['activeSpots']),
        "sessions" => $h,
        "whitelist" => $a,
    ]);
}

// ---- POST capture (ESP32-CAM) -------------------------------------------
if ($route === 'capture' && $method === 'POST') {
    $eventType = strtoupper($_SERVER['HTTP_X_EVENT_TYPE'] ?? ($_GET['type'] ?? 'ENTRY'));
    if (!in_array($eventType, ['ENTRY', 'EXIT'], true)) $eventType = 'ENTRY';

    $rawImage = file_get_contents('php://input');
    $imagePath = $uploadsDir . '/last_capture.jpg';
    $captureTs = time();
    $historyImg = '';
    if ($rawImage && strlen($rawImage) > 100) {
        file_put_contents($imagePath, $rawImage);
        $historyImg = '/uploads/cap_' . $captureTs . '_' . substr(uniqid(), -5) . '.jpg';
        file_put_contents(__DIR__ . $historyImg, $rawImage);
    }

    // Publicam poza IMEDIAT (inainte de OCR, care dureaza ~1s), ca dashboard-ul sa o afiseze
    // cu "SE CITESTE..." la urmatorul poll. Numarul real apare cand termina OCR-ul.
    transaction(function (&$g) use ($eventType, $captureTs) {
        $g['lastSeen'] = time();
        $g['lastCapture'] = [
            "imageUrl" => "/uploads/last_capture.jpg?t=" . $captureTs,
            "plate" => "SE CITESTE...",
            "eventType" => $eventType,
            "timestamp" => date("c"),
            "confidence" => 0.0,
            "standardRo" => false,
        ];
    }, [FILE_GESTIONARE]);

    // ---- OCR extern (OCR.space), fara lock: poate dura cateva secunde ----
    $detectedPlate = "NECUNOSCUT";
    $confidence = 0.0;
    $isStandardRomanian = false;

    if ($historyImg !== '' && file_exists($imagePath)) {
        $postFields = [
            'apikey' => OCR_API_KEY,
            'language' => 'eng',
            // ATENTIE: valorile trebuie trimise ca STRING-uri. PHP cURL transforma false in "" si true in "1",
            // iar OCR.space respinge cererea cu "Value for parameter ... is invalid".
            'isOverlayRequired' => 'false',
            'scale' => 'true',
            'detectOrientation' => 'true',
            'filetype' => 'JPG',
            'OCREngine' => '2',
            'file' => new CURLFile($imagePath, 'image/jpeg', 'last_capture.jpg'),
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'https://api.ocr.space/parse/image');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        $response = curl_exec($ch);
        if ($response === false) error_log('[OCR] cURL error: ' . curl_error($ch));
        curl_close($ch);

        if ($response) {
            $resultJson = json_decode($response, true);
            if (!empty($resultJson['IsErroredOnProcessing'])) {
                error_log('[OCR] OCR.space error: ' . json_encode($resultJson['ErrorMessage'] ?? $resultJson));
            }
            if (isset($resultJson['ParsedResults'][0]['ParsedText'])) {
                $rawText = strtoupper($resultJson['ParsedResults'][0]['ParsedText']);
                $cleanText = preg_replace('/[^A-Z0-9]/', ' ', $rawText);
                $cleanText = trim(preg_replace('/\s+/', ' ', $cleanText));

                // Validare standard romanesc (ex: CV 10 PRO, B 123 ABC). Grupurile asigura formatul cu spatii.
                $judete = 'AB|AR|AG|BC|BH|BN|BT|BV|BR|BZ|CS|CL|CJ|CT|CV|DB|DJ|GL|GR|GJ|HR|HD|IL|IS|IF|MM|MH|MS|NT|OT|PH|SM|SJ|SB|SV|TR|TM|TL|VS|VL|VN';
                $romanianPatterns = [
                    '/\b(B)\s*(\d{2,3})\s*([A-Z]{3})\b/',
                    '/\b(' . $judete . ')\s*(\d{2})\s*([A-Z]{3})\b/',
                    '/\b(MAI)\s*(\d{3,5})\b/',
                    '/\b(CD|TC)\s*(\d{3})\s*(\d{2})\b/',
                ];
                foreach ($romanianPatterns as $pattern) {
                    if (preg_match($pattern, $cleanText, $matches)) {
                        $detectedPlate = implode(' ', array_slice($matches, 1));
                        $isStandardRomanian = true;
                        $confidence = 95.0;
                        break;
                    }
                }
                if (!$isStandardRomanian) {
                    error_log('[OCR] Niciun numar RO valid in textul citit: "' . $cleanText . '"');
                }
            }
        }
    }

    // ---- Logica de acces si contorizare (sub lock) ----
    $result = transaction(function (&$g, &$whitelist, &$history) use ($eventType, $detectedPlate, $confidence, $isStandardRomanian, $historyImg, $captureTs) {
        $now = nowMs();
        $plate = $detectedPlate;
        $finalEvent = $eventType;
        $allow = true;
        $reason = null;
        $reasonCode = null;
        $session = null;
        $known = $plate !== "NECUNOSCUT";

        if ($eventType === 'ENTRY') {
            $authorized = $known && findWhitelist($whitelist, $plate) !== null;

            // Aceeasi masina figureaza deja in parcare -> iesirea ei nu a fost detectata; inchidem sesiunea veche
            if ($known) {
                foreach ($history as $i => $s) {
                    if ($s['status'] === 'parked' && normalizePlate($s['plate']) === normalizePlate($plate)) {
                        closeSessionAt($g, $history, $i, "Închisă automat: mașina a intrat din nou (ieșire nedetectată)");
                    }
                }
            }

            $spot = randomFreeSpot($g);
            if ($spot === null) {
                $allow = false;
                $reason = "Parcare plină";
                $reasonCode = "FULL";
            } elseif ($g['whitelistOnly'] && !$authorized) {
                $allow = false;
                $reason = $known ? "Număr neautorizat" : "Număr necitit";
                $reasonCode = $known ? "UNAUTHORIZED" : "UNREAD";
            }

            $session = [
                "id" => uniqid('s', true),
                "plate" => $plate,
                "accessType" => $allow ? ($authorized ? "whitelist" : "visitor") : "rejected",
                "entryAt" => $now,
                "exitAt" => null,
                "status" => $allow ? "parked" : "blocked",
                "spot" => $allow ? $spot : null,
                "photo" => $historyImg,
                "confidence" => $confidence,
            ];
            if ($reason) $session['note'] = $reason;
            if (!$allow) $finalEvent = "REJECTED";
            if ($allow && !$known) $session['note'] = "Număr necitit de OCR";
            array_unshift($history, $session);

            if ($allow) {
                $g['activeSpots'][] = ["spot" => $spot, "plate" => $plate, "entryAt" => $now, "sessionId" => $session['id']];
                $g['barrier']['autoOpenUntil'] = time() + BARRIER_AUTO_OPEN_SEC;
            }
        } else { // EXIT
            // 1) Sesiunea deschisa cu ACELASI numar
            $exitIdx = null;
            if ($known) {
                foreach ($history as $i => $s) {
                    if ($s['status'] === 'parked' && normalizePlate($s['plate']) === normalizePlate($plate)) { $exitIdx = $i; break; }
                }
            }
            // 2) Altfel, cea mai VECHE sesiune deschisa (sesiunile noi sunt la inceput), ca locurile
            //    ocupate sa ramana sincronizate cu numaratoarea fizica a ESP32.
            $matched = $exitIdx !== null;
            if (!$matched) {
                for ($i = count($history) - 1; $i >= 0; $i--) {
                    if ($history[$i]['status'] === 'parked') { $exitIdx = $i; break; }
                }
            }
            if ($exitIdx !== null) {
                closeSessionAt($g, $history, $exitIdx, $matched ? null : "Ieșire fără potrivire număr (citit: $plate)", $historyImg ?: null);
                if (!$known) $plate = $history[$exitIdx]['plate'];
            } else {
                // Nicio masina inregistrata in parcare — pastram totusi iesirea (cu poza) in istoric
                array_unshift($history, [
                    "id" => uniqid('s', true),
                    "plate" => $plate,
                    "accessType" => "visitor",
                    "entryAt" => $now,
                    "exitAt" => $now,
                    "status" => "exited",
                    "spot" => null,
                    "photo" => $historyImg,
                    "exitPhoto" => $historyImg,
                    "confidence" => $confidence,
                    "note" => "Ieșire fără intrare înregistrată",
                    "exitOnly" => true,
                ]);
            }
            $g['barrier']['autoOpenUntil'] = time() + BARRIER_AUTO_OPEN_SEC;
        }

        $g['lastSeen'] = time();
        $g['lastCapture'] = [
            "imageUrl" => "/uploads/last_capture.jpg?t=" . $captureTs,
            "plate" => $plate,
            "eventType" => $finalEvent,
            "timestamp" => date("c"),   // ISO 8601; "d.m.Y" era citit de browser ca LUNA.ZI
            "confidence" => $confidence,
            "standardRo" => $isStandardRomanian,
        ];

        return [
            "allow" => $allow,
            "plate" => $plate,
            "reason" => $reason,
            "reasonCode" => $reasonCode,
            // ESP32 afiseaza locul pe OLED si, daca masina nu intra in 8s, anuleaza sesiunea cu acest id
            "sessionId" => ($allow && $session) ? $session['id'] : null,
            "spot" => ($allow && $session) ? $session['spot'] : null,
            "standardRo" => $isStandardRomanian,
            "freeSpots" => $g['maxCapacity'] - count($g['activeSpots']),
        ];
    });

    respond($result);
}

// ---- POST barrier (manual din dashboard) --------------------------------
if ($route === 'barrier' && $method === 'POST') {
    requireAdmin();
    // ESP32 preia comanda la urmatoarea sincronizare (~1s) prin ruta "device"
    $state = transaction(function (&$g) {
        $open = barrierOpenNow($g);
        $g['barrier'] = ["manualOpen" => !$open, "autoOpenUntil" => 0];
        return $open ? "CLOSED" : "OPEN";
    }, [FILE_GESTIONARE]);
    respond(["ok" => true, "barrierState" => $state]);
}

// ---- POST settings ------------------------------------------------------
if ($route === 'settings' && $method === 'POST') {
    requireAdmin();
    $body = jsonBody();
    $result = transaction(function (&$g, &$whitelist, &$history) use ($body) {
        if (isset($body['maxCapacity'])) {
            $cap = (int)$body['maxCapacity'];
            if ($cap < 1 || $cap > 50) fail("Capacitatea trebuie să fie între 1 și 50");
            $occupied = count($g['activeSpots']);
            if ($cap < $occupied) fail("Sunt $occupied mașini în parcare — capacitatea nu poate fi sub $occupied");
            // Masinile de pe locuri care nu mai exista sunt mutate pe locuri libere de reconcileSpots()
            $g['maxCapacity'] = $cap;
        }
        if (isset($body['whitelistOnly'])) $g['whitelistOnly'] = (bool)$body['whitelistOnly'];
        return ["maxCapacity" => $g['maxCapacity'], "whitelistOnly" => $g['whitelistOnly']];
    });
    respond(["ok" => true] + $result);
}

// ---- ESP32: sincronizare periodica ---------------------------------------
if ($route === 'device' && $method === 'GET') {
    $result = transaction(function (&$g) {
        $g['lastSeen'] = time();
        $g['deviceSeen'] = time();
        $g['sensor1Active'] = ($_GET['s1'] ?? '0') === '1';
        $g['sensor2Active'] = ($_GET['s2'] ?? '0') === '1';
        $g['barrierReported'] = ($_GET['barrier'] ?? '0') === '1';
        return [
            "manualOpen" => $g['barrier']['manualOpen'],
            "occupied" => count($g['activeSpots']),
            "capacity" => $g['maxCapacity'],
        ];
    }, [FILE_GESTIONARE]);
    respond($result);
}

// ---- ESP32: masina nu a trecut de bariera -> anulam intrarea -------------
if (preg_match('#^sessions/([^/]+)/cancel$#', $route, $m) && $method === 'POST') {
    $id = $m[1];
    transaction(function (&$g, &$whitelist, &$history) use ($id) {
        foreach ($history as $i => $s) {
            if ($s['id'] !== $id) continue;
            // Doar intrari foarte recente pot fi anulate (ruta nu cere cheie, fiind apelata de placa)
            if ($s['status'] !== 'parked' || nowMs() - $s['entryAt'] > 120000) fail("Sesiunea nu mai poate fi anulată", 409);
            // Nu stergem intrarea: ramane in jurnal (cu poza), marcata ca anulata, si elibereaza locul
            $history[$i]['status'] = 'blocked';
            $history[$i]['spot'] = null;
            $history[$i]['cancelled'] = true;
            $history[$i]['note'] = "Tranzit anulat: mașina nu a ajuns la senzorul 2 în 8 s";
            $g['activeSpots'] = array_values(array_filter($g['activeSpots'], fn($a) => $a['sessionId'] !== $id));
            return;
        }
        fail("Sesiune inexistentă", 404);
    });
    respond(["ok" => true]);
}

// ---- Whitelist ----------------------------------------------------------
if ($route === 'whitelist' && $method === 'GET') {
    lockData(false);
    $a = readJson(FILE_AUTORIZARE, []);
    unlockData();
    respond($a);
}

if ($route === 'whitelist' && $method === 'POST') {
    requireAdmin();
    $body = jsonBody();
    $plate = cleanPlate($body['plate'] ?? '');
    if (normalizePlate($plate) === '') fail("Numărul de înmatriculare lipsește");
    $entry = [
        "plate" => $plate,
        "owner" => trim((string)($body['owner'] ?? '')),
        "phone" => trim((string)($body['phone'] ?? '')),
    ];
    transaction(function (&$g, &$whitelist) use ($entry) {
        if (findWhitelist($whitelist, $entry['plate'])) fail("Numărul {$entry['plate']} există deja", 409);
        $whitelist[] = $entry;
    }, [FILE_AUTORIZARE]);
    respond(["ok" => true, "entry" => $entry]);
}

if (preg_match('#^whitelist/(.+)$#', $route, $m) && $method === 'DELETE') {
    requireAdmin();
    $target = normalizePlate($m[1]);
    transaction(function (&$g, &$whitelist) use ($target) {
        $before = count($whitelist);
        $whitelist = array_values(array_filter($whitelist, fn($w) => normalizePlate($w['plate']) !== $target));
        if (count($whitelist) === $before) fail("Numărul nu există în whitelist", 404);
    }, [FILE_AUTORIZARE]);
    respond(["ok" => true]);
}

// ---- Sesiuni ------------------------------------------------------------
if (preg_match('#^sessions/([^/]+)/close$#', $route, $m) && $method === 'POST') {
    requireAdmin();
    $id = $m[1];
    transaction(function (&$g, &$whitelist, &$history) use ($id) {
        foreach ($history as $i => $s) {
            if ($s['id'] === $id) {
                if ($s['status'] !== 'parked') fail("Sesiunea nu mai este activă", 409);
                closeSessionAt($g, $history, $i, "Închisă manual din dashboard");
                return;
            }
        }
        fail("Sesiune inexistentă", 404);
    });
    respond(["ok" => true]);
}

if (preg_match('#^sessions/([^/]+)/notify$#', $route, $m) && $method === 'POST') {
    requireAdmin();
    $id = $m[1];
    lockData(false);
    $history = readJson(FILE_ISTORIC, []);
    $whitelist = readJson(FILE_AUTORIZARE, []);
    unlockData();

    $session = null;
    foreach ($history as $s) if ($s['id'] === $id) { $session = $s; break; }
    if (!$session) fail("Sesiune inexistentă", 404);
    $owner = findWhitelist($whitelist, $session['plate']);
    if (!$owner || trim($owner['phone']) === '') fail("Nu există telefon pentru {$session['plate']} (doar numerele din whitelist au telefon)", 404);
    if (SMS_WEBHOOK_URL === "") fail("Trimiterea SMS nu este configurată (SMS_WEBHOOK_URL în api.php)", 501);

    $message = $session['status'] === 'parked'
        ? "Mașina {$session['plate']} este în parcare din " . date('d.m.Y H:i', intdiv($session['entryAt'], 1000)) . "."
        : "Notificare parcare pentru {$session['plate']}.";
    $ch = curl_init(SMS_WEBHOOK_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(["phone" => $owner['phone'], "plate" => $session['plate'], "message" => $message], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $code >= 400) fail("Serviciul SMS a răspuns cu eroare ($code)", 502);
    respond(["ok" => true, "phone" => $owner['phone']]);
}

if ($route === '' ) respond(["status" => "API Smart Parking Activ (OCR Extern)"]);
fail("Rută necunoscută: $method $route", 404);
