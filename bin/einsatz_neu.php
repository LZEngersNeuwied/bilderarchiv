<?php
// Von Hand oder zum Testen:  php bin/einsatz_neu.php ["Stichwort"] ["2027-01-01 03:15"]
declare(strict_types=1);
PHP_SAPI === 'cli' || exit(1);
require dirname(__DIR__) . '/src/archiv.php';
$a = Archiv::ausConfig();
$zeit = new DateTimeImmutable($argv[2] ?? 'now', new DateTimeZone($a->cfg['zeitzone']));
$e = $a->einsatzAnlegen($zeit, null, $argv[1] ?? null);
echo "{$e['jahr']}/{$e['nummer']} angelegt\n{$e['link']}\n";
