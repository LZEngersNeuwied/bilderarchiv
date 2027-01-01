<?php
// Nimmt Alarme per POST entgegen und legt den nächsten Einsatzordner an.
declare(strict_types=1);
require dirname(__DIR__) . '/src/archiv.php';

function antwort(int $code, array $daten): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $archiv = Archiv::ausConfig();
    $soll = (string) ($archiv->cfg['alarm_schluessel'] ?? '');
    if (strlen($soll) < 32) {
        error_log('bilderarchiv alarm: alarm_schluessel fehlt oder ist zu kurz');
        antwort(403, ['fehler' => 'alarm_schluessel ist nicht eingerichtet']);
    }
    if (!hash_equals($soll, (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''))) {
        antwort(403, ['fehler' => 'Falscher Schlüssel']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        antwort(405, ['fehler' => 'Nur POST']);
    }
    $d = json_decode((string) file_get_contents('php://input'), true);
    $id = $d['alarm_id'] ?? null;
    $zeit = $d['zeit'] ?? null;
    if (!is_string($id) || !preg_match('/^[\w-]{8,64}$/', $id) || !is_int($zeit) || abs(time() - $zeit) > 86400) {
        antwort(400, ['fehler' => 'alarm_id oder zeit ungültig']);
    }
    $e = $archiv->einsatzAnlegen(new DateTimeImmutable("@$zeit"), $id);
    antwort($e['neu'] ? 201 : 200, ['ordner' => "{$e['jahr']}/{$e['nummer']}", 'neu' => $e['neu'], 'link' => $e['link']]);
} catch (Throwable $t) {
    error_log('bilderarchiv alarm: ' . $t->getMessage());
    antwort(502, ['fehler' => 'Ordner konnte nicht angelegt werden']);   // der Absender sollte es erneut versuchen
}
