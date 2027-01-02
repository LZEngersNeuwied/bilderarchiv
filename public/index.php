<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/archiv.php';
require dirname(__DIR__) . '/src/zugang.php';

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$h = fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES);
$fehler = null;
$drin = false;
$einsaetze = [];
$titel = 'Einsatzbilder';
$wunsch = (string) ($_GET['e'] ?? '');
try {
    $archiv = Archiv::ausConfig();
    $titel = $archiv->cfg['titel'];
    $zugang = new Zugang($archiv->cfg);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $fehler = $zugang->anmelden(trim((string) ($_POST['pin'] ?? '')));
        if ($fehler === null) {
            header('Location: ./' . ($wunsch !== '' ? '?e=' . rawurlencode($wunsch) : ''), true, 303);
            exit;
        }
    }
    $drin = $zugang->angemeldet();
    if ($drin) {
        $einsaetze = $archiv->auswahl();
    }
} catch (Throwable $e) {
    error_log('bilderarchiv: ' . $e->getMessage());
    http_response_code(503);
    $fehler = 'Das Archiv ist gerade nicht erreichbar. Bitte später nochmal probieren.';
}
$maxVideo = (int) (isset($archiv) ? $archiv->cfg['max_video_mb'] ?? 2000 : 0);
$wahltext = $maxVideo ? 'Bilder und Videos auswählen' : 'Bilder auswählen';
$tage = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
if (!in_array($wunsch, array_column($einsaetze, 'id'), true)) {
    $wunsch = '';
}
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= $h($titel) ?></title>
<link rel="stylesheet" href="app.css?v=<?= filemtime(__DIR__ . '/app.css') ?>">
</head>
<body>
<main>
<h1><?= $h($titel) ?></h1>
<?php if ($fehler): ?><p class="meldung fehler" role="alert"><?= $h($fehler) ?></p><?php endif ?>
<?php if (!$drin && isset($zugang)): ?>
<form method="post">
  <label for="pin">PIN</label>
  <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" required autofocus>
  <button class="haupt">Weiter</button>
</form>
<?php elseif ($drin && !$einsaetze && !$fehler): ?>
<p class="meldung">Noch kein Einsatz vorhanden.</p>
<?php elseif ($einsaetze): ?>
<form id="formular" data-max="<?= (int) $archiv->cfg['max_mb'] ?>" data-max-video="<?= $maxVideo ?>">
  <fieldset>
    <legend>Zu welchem Einsatz?</legend>
    <?php foreach ($einsaetze as $e): ?>
    <label class="einsatz">
      <input type="radio" name="einsatz" value="<?= $h($e['id']) ?>" required<?= $e['id'] === $wunsch ? ' checked' : '' ?>>
      <span class="nr"><?= $h($e['nummer']) ?></span>
      <span class="wann">
        <strong><?= $tage[(int) $archiv->datum($e['zeit'], 'w')] . ', ' . $archiv->datum($e['zeit'], 'd.m.Y') ?></strong>
        <span><?= $h(implode(' · ', array_filter([$e['mitUhrzeit'] ? $archiv->datum($e['zeit'], 'H:i') . ' Uhr' : null, $e['stichwort']]))) ?></span>
      </span>
    </label>
    <?php endforeach ?>
  </fieldset>
  <label for="name">Dein Name</label>
  <input id="name" name="name" autocomplete="name" maxlength="40" required>
  <label class="waehlen" for="bilder"><span id="anzahl"><?= $wahltext ?></span></label>
  <input id="bilder" type="file" accept="image/jpeg,image/png,image/webp<?= $maxVideo ? ',video/mp4,video/quicktime' : '' ?>" multiple>
  <button class="haupt" id="senden">Hochladen</button>
</form>
<section id="stand" hidden aria-live="polite">
  <p id="text"></p>
  <progress id="balken" max="1" value="0"></progress>
  <ul id="probleme"></ul>
  <button class="haupt" id="nochmal" hidden>Fehlgeschlagene nochmal senden</button>
  <button class="neben" id="weitere" hidden>Weitere hochladen</button>
</section>
<script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script>
<?php endif ?>
</main>
</body>
</html>
