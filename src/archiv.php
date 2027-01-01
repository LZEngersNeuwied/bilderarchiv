<?php
declare(strict_types=1);
require_once __DIR__ . '/speicher.php';

final class Archiv
{
    private Speicher $speicher;
    private DateTimeZone $zone;

    public function __construct(public readonly array $cfg)
    {
        $this->zone = new DateTimeZone($cfg['zeitzone']);
        if (!is_dir($cfg['daten']) || !is_writable($cfg['daten'])) {
            throw new RuntimeException("Datenordner {$cfg['daten']} fehlt oder ist nicht beschreibbar");
        }
        $this->speicher = $cfg['speicher'] === 'graph'
            ? new GraphSpeicher($cfg['graph'], $cfg['daten'])
            : new LokalerSpeicher($cfg['lokal']['pfad'], $cfg['daten']);
    }

    public static function ausConfig(?string $datei = null): self
    {
        $datei ??= getenv('BILDERARCHIV_CONFIG') ?: dirname(__DIR__) . '/config.php';
        return new self(require $datei);
    }

    /**
     * Legt den Ordner für einen neuen Einsatz an: höchste vorhandene Nummer des Jahres + 1.
     * Mit $alarmId führt ein doppelt gemeldeter Alarm nicht zu einem zweiten Ordner.
     *
     * @return array{id:string,jahr:string,nummer:string,zeit:int,stichwort:?string,link:string,neu:bool}
     */
    public function einsatzAnlegen(?DateTimeInterface $zeit = null, ?string $alarmId = null, ?string $stichwort = null): array
    {
        $ts = ($zeit ?? new DateTimeImmutable())->getTimestamp();
        $jahr = $this->datum($ts, 'Y');
        $sperre = fopen($this->cfg['daten'] . '/sperre', 'c');
        flock($sperre, LOCK_EX);   // zwei Alarme gleichzeitig: einer nach dem anderen
        try {
            $index = $this->index();
            if ($alarmId !== null && $alarmId !== '') {
                foreach ($this->einsaetze($jahr) as $e) {
                    if (($index[$e['id']]['alarm'] ?? null) === $alarmId) {
                        return $e + ['link' => $this->link($e['id']), 'neu' => false];
                    }
                }
            }
            for ($i = 0; $i < 5; $i++) {
                $alle = $this->einsaetze($jahr);
                $naechste = ($alle ? (int) $alle[0]['nummer'] : 0) + 1;
                if ($naechste > 999) {
                    throw new RuntimeException("Nummernkreis $jahr ist voll (Ordner 999 vorhanden)");
                }
                $ordner = $this->speicher->anlegen($jahr, sprintf('%03d', $naechste));
                if ($ordner === null) {
                    continue;   // wurde gerade von Hand angelegt: neu nachsehen
                }
                $index[$ordner['id']] = ['zeit' => $ts, 'alarm' => $alarmId, 'stichwort' => $stichwort];
                $this->indexSpeichern($index);
                return ['id' => $ordner['id'], 'jahr' => $jahr, 'nummer' => $ordner['name'], 'zeit' => $ts,
                        'stichwort' => $stichwort, 'link' => $this->link($ordner['id']), 'neu' => true];
            }
            throw new RuntimeException('Keine freie Einsatznummer gefunden');
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    /** Die letzten Einsätze, neueste zuerst; im Januar auch aus dem Vorjahr. */
    public function letzte(int $anzahl): array
    {
        $jahr = (int) $this->datum(time(), 'Y');
        $liste = $this->einsaetze((string) $jahr);
        if (count($liste) < $anzahl) {
            $liste = array_merge($liste, $this->einsaetze((string) ($jahr - 1)));
        }
        return array_slice($liste, 0, $anzahl);
    }

    /** @return array{einsatz:array,neu:bool} */
    public function bildAblegen(string $id, string $tmp, string $wer, ?int $dateiZeit): array
    {
        $e = $this->waehlbar($id);
        [$mime, $endung] = self::bildtyp($tmp) ?? throw new InvalidArgumentException('Das ist kein unterstütztes Bild.');
        $name = $this->aufnahme($tmp, $mime, $dateiZeit) . '_' . self::namensteil($wer)
              . '_' . substr(hash_file('sha256', $tmp), 0, 8) . ".$endung";
        return ['einsatz' => $e, 'neu' => $this->speicher->ablegen($e['jahr'], $id, $name, $tmp, $mime)];
    }

    /**
     * Beginnt ein Video und legt gleich den ersten Teil ab.
     * @return array{upload:?string,weiter:int,neu:bool,ordner:string}
     */
    public function videoBeginnen(string $id, string $teil, int $groesse, string $wer, ?int $dateiZeit): array
    {
        $e = $this->waehlbar($id);
        [$mime, $endung] = self::videotyp($teil) ?? throw new InvalidArgumentException('Dieses Videoformat wird nicht unterstützt (nur MP4 und MOV).');
        if ($groesse < filesize($teil)) {
            throw new InvalidArgumentException('Ungültige Dateigröße.');
        }
        $dir = $this->cfg['daten'] . '/videos';
        if (!is_dir($dir) && !@mkdir($dir, 0770) && !is_dir($dir)) {
            throw new RuntimeException("Ordner $dir lässt sich nicht anlegen");
        }
        foreach (glob("$dir/*") ?: [] as $alt) {   // liegengebliebene Uploads
            if (filemtime($alt) < time() - 3 * 86400) {
                @unlink($alt);
            }
        }
        // Prüfsumme aus Größe und Anfang: das ganze Video liegt hier nie am Stück vor
        $name = $this->datum($dateiZeit && $dateiZeit < time() + 86400 ? $dateiZeit : time(), 'Ymd-His') . '_' . self::namensteil($wer)
              . '_' . substr(hash('sha256', $groesse . hash_file('sha256', $teil)), 0, 8) . ".$endung";
        $ordner = $e['jahr'] . '/' . $e['nummer'];
        $z = $this->speicher->teileBeginnen($e['jahr'], $id, $name, $groesse, $mime);
        if ($z === null) {
            return ['upload' => null, 'weiter' => $groesse, 'neu' => false, 'ordner' => $ordner];
        }
        $uid = bin2hex(random_bytes(16));
        $this->videoMerken($uid, ['zustand' => $z, 'ordner' => $ordner]);
        try {
            $weiter = $this->speicher->teilSenden($z, 0, $teil);
        } catch (GraphFehler $f) {
            error_log('bilderarchiv video: ' . $f->getMessage());
            $weiter = 0;   // angelegt ist er, der Browser schickt den Teil nochmal
        }
        return ['upload' => $uid, 'weiter' => $weiter, 'neu' => true, 'ordner' => $ordner];
    }

    /** Nächster Teil, oder ohne $teil nur der aktuelle Stand. */
    public function videoWeiter(string $uid, ?int $ab, ?string $teil): array
    {
        $datei = $this->cfg['daten'] . "/videos/$uid.json";
        $v = preg_match('/^[0-9a-f]{32}$/', $uid) && is_file($datei) ? json_decode((string) file_get_contents($datei), true) : null;
        $weiter = null;
        if ($v) {
            $z = $v['zustand'];
            if ($teil !== null && ($ab < 0 || $ab + filesize($teil) > $z['groesse'])) {
                throw new InvalidArgumentException('Ungültiger Videoteil.');
            }
            $weiter = $teil === null ? $this->speicher->teileStand($z) : $this->speicher->teilSenden($z, $ab, $teil);
        }
        if ($weiter === null) {
            throw new InvalidArgumentException('Der Upload ist abgelaufen. Bitte nochmal senden.');
        }
        return ['upload' => $uid, 'weiter' => $weiter, 'neu' => true, 'ordner' => $v['ordner']];
    }

    private function videoMerken(string $uid, array $v): void
    {
        $f = $this->cfg['daten'] . "/videos/$uid.json";
        if (file_put_contents($f, json_encode($v, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException("$f lässt sich nicht schreiben");
        }
        chmod($f, 0600);   // enthält die Upload-Adresse
    }

    private function waehlbar(string $id): array
    {
        // Etwas mehr als angezeigt: ein neuer Alarm darf laufende Uploads nicht abbrechen
        foreach ($this->letzte($this->cfg['auswahl'] + 7) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        throw new InvalidArgumentException('Der Einsatz steht nicht mehr zur Auswahl. Bitte die Seite neu laden.');
    }

    public function datum(int $ts, string $format): string
    {
        return (new DateTimeImmutable("@$ts"))->setTimezone($this->zone)->format($format);
    }

    private function einsaetze(string $jahr): array
    {
        $index = $this->index();
        $liste = [];
        foreach ($this->speicher->ordner($jahr) as $o) {
            // „007“ und auch „007 Brand Lagerhalle“
            if (preg_match('/^(\d{3})(?!\d)/', $o['name'], $m)) {
                $liste[] = ['id' => $o['id'], 'jahr' => $jahr, 'nummer' => $m[1],
                            'zeit' => $index[$o['id']]['zeit'] ?? $o['zeit'],
                            'stichwort' => $index[$o['id']]['stichwort'] ?? null];
            }
        }
        usort($liste, fn($a, $b) => strcmp($b['nummer'], $a['nummer']));
        return $liste;
    }

    private function link(string $id): string
    {
        return $this->cfg['url'] . '/?e=' . rawurlencode($id);
    }

    private function index(): array
    {
        $f = $this->cfg['daten'] . '/einsaetze.json';
        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    private function indexSpeichern(array $index): void
    {
        $tmp = tempnam($this->cfg['daten'], 'idx');
        file_put_contents($tmp, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        chmod($tmp, 0660);
        rename($tmp, $this->cfg['daten'] . '/einsaetze.json');
    }

    private static function bildtyp(string $tmp): ?array
    {
        $kopf = (string) file_get_contents($tmp, false, null, 0, 32);
        if (substr($kopf, 4, 4) === 'ftyp' && in_array(substr($kopf, 8, 4), ['heic', 'heix', 'mif1', 'msf1', 'heim', 'heis'], true)) {
            return ['image/heic', 'heic'];
        }
        $typen = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        return isset($typen[$mime]) ? [$mime, $typen[$mime]] : null;
    }

    private static function videotyp(string $tmp): ?array
    {
        $kopf = (string) file_get_contents($tmp, false, null, 0, 12);
        if (substr($kopf, 4, 4) !== 'ftyp') {
            return null;
        }
        $marke = substr($kopf, 8, 4);
        if ($marke === 'qt  ') {
            return ['video/quicktime', 'mov'];
        }
        return preg_match('/^(iso[m2-9]|mp4[12]|avc1|hvc1|M4V |MSNV|3gp.|dash)$/', $marke) ? ['video/mp4', 'mp4'] : null;
    }

    private function aufnahme(string $tmp, string $mime, ?int $dateiZeit): string
    {
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $x = @exif_read_data($tmp) ?: [];
            if (preg_match('/^(\d{4}):(\d\d):(\d\d) (\d\d):(\d\d):(\d\d)/', $x['DateTimeOriginal'] ?? '', $m) && $m[1] > '2000') {
                return "$m[1]$m[2]$m[3]-$m[4]$m[5]$m[6]";
            }
        }
        return $this->datum($dateiZeit && $dateiZeit < time() + 86400 ? $dateiZeit : time(), 'Ymd-His');
    }

    private static function namensteil(string $s): string
    {
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $s = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');
        return substr($s, 0, 40) ?: 'unbekannt';
    }
}
