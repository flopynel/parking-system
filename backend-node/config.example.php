<?php
// Copiaza acest fisier ca "config.php" (langa api.php) si completeaza datele.
// config.php NU se urca pe GitHub (e in .gitignore) — contine parola bazei de date.
return [
    // Baza de date a aplicatiei principale HaiLaMasina.ro: de aici se citesc cheia SMSO
    // si sender ID-ul (tabela admin_settings: smso_api_key, smso_sender_id)
    'main_db' => [
        'host' => 'localhost',
        'user' => 'UTILIZATOR',
        'pass' => 'PAROLA',
        'name' => 'BAZA_DE_DATE',
    ],

    // SMS automat catre proprietarii din whitelist (cei cu telefon salvat)
    'sms_enabled' => true,
    'sms_after_minutes' => 2,      // dupa cate minute de parcare se trimite SMS-ul
    'sms_max_attempts' => 3,       // reincercari daca SMSO da eroare (la minim 1 minut distanta)

    // Formatul numarului trimis la SMSO ("0722 123 456" este convertit automat):
    //   'e164'     => +40722123456   (implicit)
    //   'intl'     => 40722123456
    //   'national' => 0722123456
    'sms_phone_format' => 'e164',
];
