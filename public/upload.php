<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/archiv.php';
require dirname(__DIR__) . '/src/zugang.php';

function antwort(int $code, array $daten): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $archiv = Archiv::ausConfig();
    // Eigener Header: fremde Seiten können ihn ohne CORS-Freigabe nicht mitschicken
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_BILDERARCHIV'] ?? '') !== '1') {
        antwort(405, ['fehler' => 'Ungültige Anfrage.']);
    }
    if (!(new Zugang($archiv->cfg))->angemeldet()) {
        antwort(401, ['fehler' => 'Bitte die Seite neu laden und die PIN eingeben.']);
    }
    $b = $_FILES['bild'] ?? null;
    $fehler = $b['error'] ?? UPLOAD_ERR_INI_SIZE;   // ohne Datei: post_max_size überschritten
    if (in_array($fehler, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($b['size'] ?? 0) > $archiv->cfg['max_mb'] * 1048576) {
        antwort(413, ['fehler' => "Das Bild ist zu groß (höchstens {$archiv->cfg['max_mb']} MB)."]);
    }
    if ($fehler !== UPLOAD_ERR_OK || !is_uploaded_file($b['tmp_name'])) {
        antwort(400, ['fehler' => 'Das Bild kam nicht vollständig an.']);
    }
    $ms = (string) ($_POST['zeit'] ?? '');
    $erg = $archiv->bildAblegen(
        (string) ($_POST['einsatz'] ?? ''), $b['tmp_name'], (string) ($_POST['name'] ?? ''),
        ctype_digit($ms) ? intdiv((int) $ms, 1000) : null
    );
    antwort(200, ['neu' => $erg['neu'], 'ordner' => $erg['einsatz']['jahr'] . '/' . $erg['einsatz']['nummer']]);
} catch (InvalidArgumentException $e) {
    antwort(422, ['fehler' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('bilderarchiv upload: ' . $e->getMessage());
    antwort(502, ['fehler' => 'Das Archiv ist gerade nicht erreichbar.']);
}
