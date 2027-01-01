<?php
// Kopieren nach config.php und anpassen. Datei gehört NICHT ins Web-Verzeichnis.
return [
    // Öffentliche Adresse der WebApp, ohne Schrägstrich am Ende
    'url'       => 'https://bilder.example.org',
    'titel'     => 'Einsatzbilder Feuerwehr Musterstadt',

    // Mindestens 6, besser 8 Stellen: die Sperre nach Fehlversuchen gilt nur pro IP-Adresse
    // php -r "echo password_hash('EURE-PIN', PASSWORD_DEFAULT), PHP_EOL;"
    'pin_hash'  => '',
    // php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'geheimnis' => '',
    // Für die Alarmierung (Header x-api-key an alarm.php), genauso erzeugen wie 'geheimnis', aber eigener Wert
    'alarm_schluessel' => '',
    'pin_tage'  => 180,   // so lange bleibt ein Handy angemeldet

    'auswahl'   => 3,     // so viele Einsätze stehen zur Auswahl
    'max_mb'    => 50,    // pro Bild; siehe auch public/.user.ini
    'max_video_mb' => 2000, // pro Video; 0 = keine Videos annehmen
    'zeitzone'  => 'Europe/Berlin',
    'daten'     => __DIR__ . '/data',   // muss für PHP beschreibbar sein

    // 'graph' = SharePoint/OneDrive, 'lokal' = Ordner auf dem Server (zum Testen oder fürs NAS)
    'speicher'  => 'lokal',
    'lokal'     => ['pfad' => __DIR__ . '/data/archiv'],
    'graph'     => [
        'tenant_id'     => '',
        'client_id'     => '',
        'client_secret' => '',
        'drive_id'      => '',
        // Ordner, in dem die Jahresordner liegen. Leer = oberste Ebene.
        'pfad'          => 'Einsatzbilder',
    ],
];
