<?php
// Nimmt Videos in Teilen entgegen: aktion = start | teil | stand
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

function zahl(string $feld): ?int
{
    $s = (string) ($_POST[$feld] ?? '');
    return ctype_digit($s) && strlen($s) < 16 ? (int) $s : null;
}

try {
    $archiv = Archiv::ausConfig();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_BILDERARCHIV'] ?? '') !== '1') {
        antwort(405, ['fehler' => 'Ungültige Anfrage.']);
    }
    if (!(new Zugang($archiv->cfg))->angemeldet()) {
        antwort(401, ['fehler' => 'Bitte die Seite neu laden und die PIN eingeben.']);
    }
    $aktion = $_POST['aktion'] ?? '';
    $uid = (string) ($_POST['upload'] ?? '');
    if ($aktion === 'stand') {
        antwort(200, $archiv->videoWeiter($uid, null, null));
    }
    $t = $_FILES['teil'] ?? null;
    if (!$t || $t['error'] !== UPLOAD_ERR_OK || $t['size'] < 1 || !is_uploaded_file($t['tmp_name'])) {
        antwort(503, ['fehler' => 'Ein Teil des Videos kam nicht vollständig an.']);   // Browser wiederholt
    }
    if ($aktion === 'start') {
        $max = (int) ($archiv->cfg['max_video_mb'] ?? 2000);
        $groesse = zahl('groesse') ?? 0;
        if ($groesse > $max * 1048576) {
            antwort(413, ['fehler' => $max ? "Das Video ist zu groß (höchstens $max MB)." : 'Videos werden nicht angenommen.']);
        }
        $ms = zahl('zeit');
        antwort(200, $archiv->videoBeginnen((string) ($_POST['einsatz'] ?? ''), $t['tmp_name'], $groesse,
            (string) ($_POST['name'] ?? ''), $ms ? intdiv($ms, 1000) : null));
    }
    if ($aktion === 'teil') {
        antwort(200, $archiv->videoWeiter($uid, zahl('ab') ?? -1, $t['tmp_name']));
    }
    antwort(400, ['fehler' => 'Ungültige Anfrage.']);
} catch (InvalidArgumentException $e) {
    antwort(422, ['fehler' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('bilderarchiv video: ' . $e->getMessage());
    antwort(502, ['fehler' => 'Das Archiv ist gerade nicht erreichbar.']);
}
