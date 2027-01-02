<?php
declare(strict_types=1);

/**
 * Ablage für das Archiv. IDs bleiben beim Umbenennen eines Ordners gleich,
 * deshalb überstehen Uploads und Datumsangaben eine geänderte Einsatznummer.
 */
interface Speicher
{
    /** @return list<array{id:string,name:string,zeit:int}> Unterordner des Jahres, leer wenn es das Jahr nicht gibt */
    public function ordner(string $jahr): array;
    /** @return array{id:string,name:string,zeit:int}|null null, wenn der Name schon vergeben ist */
    public function anlegen(string $jahr, string $name): ?array;
    /** @return bool false, wenn es die Datei dort schon gibt */
    public function ablegen(string $jahr, string $ordnerId, string $datei, string $quelle, string $mime): bool;

    /** @return string|null Inhalt einer kleinen Textdatei im Einsatzordner, null wenn es sie nicht gibt */
    public function lesen(string $jahr, string $ordnerId, string $datei): ?string;

    // Große Dateien in Teilen. Der Zustand ist ein Array, das sich als JSON ablegen lässt.
    /** @return array|null null, wenn es die Datei dort schon gibt */
    public function teileBeginnen(string $jahr, string $ordnerId, string $datei, int $groesse, string $mime): ?array;
    /** @return int Position, ab der es weitergeht; gleich der Gesamtgröße, wenn alles da ist */
    public function teilSenden(array $z, int $ab, string $quelle): int;
    /** @return int|null Position, ab der es weitergeht; null, wenn neu begonnen werden muss */
    public function teileStand(array $z): ?int;
}

final class LokalerSpeicher implements Speicher
{
    public function __construct(private string $pfad, private string $daten) {}

    public function ordner(string $jahr): array
    {
        clearstatcache();
        $liste = [];
        foreach (glob("$this->pfad/$jahr/*", GLOB_ONLYDIR) ?: [] as $p) {
            $liste[] = ['id' => (string) fileinode($p), 'name' => basename($p), 'zeit' => (int) filemtime($p)];
        }
        return $liste;
    }

    public function anlegen(string $jahr, string $name): ?array
    {
        $eltern = "$this->pfad/$jahr";
        if (!is_dir($eltern) && !@mkdir($eltern, 0770, true) && !is_dir($eltern)) {
            throw new RuntimeException("Jahresordner $eltern lässt sich nicht anlegen");
        }
        $p = "$eltern/$name";
        if (file_exists($p)) {
            return null;
        }
        if (!@mkdir($p, 0770)) {
            throw new RuntimeException("Ordner $p lässt sich nicht anlegen");
        }
        return ['id' => (string) fileinode($p), 'name' => $name, 'zeit' => time()];
    }

    public function ablegen(string $jahr, string $ordnerId, string $datei, string $quelle, string $mime): bool
    {
        foreach ($this->ordner($jahr) as $o) {
            if ($o['id'] !== $ordnerId) {
                continue;
            }
            $ziel = "$this->pfad/$jahr/{$o['name']}/$datei";
            if (file_exists($ziel)) {
                return false;
            }
            // Erst fertig kopieren, dann umbenennen: nie halbe Bilder im Archiv
            $teil = "$ziel.teil";
            if (!@copy($quelle, $teil) || !@rename($teil, $ziel)) {
                @unlink($teil);
                throw new RuntimeException("Schreiben nach $ziel fehlgeschlagen");
            }
            return true;
        }
        throw new RuntimeException('Einsatzordner nicht gefunden');
    }

    public function teileBeginnen(string $jahr, string $ordnerId, string $datei, int $groesse, string $mime): ?array
    {
        $z = ['jahr' => $jahr, 'ordner' => $ordnerId, 'datei' => $datei, 'groesse' => $groesse, 'mime' => $mime,
              'teil' => $this->daten . '/videos/' . bin2hex(random_bytes(8)) . '.teil'];
        if ($this->fertig($z)) {
            return null;
        }
        touch($z['teil']);
        return $z;
    }

    public function teilSenden(array $z, int $ab, string $quelle): int
    {
        $fh = fopen($z['teil'], 'r+b') ?: throw new RuntimeException('Zwischendatei fehlt');
        flock($fh, LOCK_EX);
        fseek($fh, 0, SEEK_END);
        if (ftell($fh) === $ab) {
            $q = fopen($quelle, 'rb');
            if (stream_copy_to_stream($q, $fh) !== filesize($quelle)) {
                ftruncate($fh, $ab);
                throw new RuntimeException('Zwischendatei lässt sich nicht schreiben (Platte voll?)');
            }
            fclose($q);
        }
        fflush($fh);
        $stand = ftell($fh);
        if ($stand === $z['groesse']) {
            $this->ablegen($z['jahr'], $z['ordner'], $z['datei'], $z['teil'], $z['mime']);
            unlink($z['teil']);
        }
        fclose($fh);
        return $stand;
    }

    public function teileStand(array $z): ?int
    {
        clearstatcache();
        return is_file($z['teil']) ? filesize($z['teil']) : ($this->fertig($z) ? $z['groesse'] : null);
    }

    public function lesen(string $jahr, string $ordnerId, string $datei): ?string
    {
        foreach ($this->ordner($jahr) as $o) {
            if ($o['id'] === $ordnerId) {
                $f = "$this->pfad/$jahr/{$o['name']}/$datei";
                return is_file($f) ? (string) file_get_contents($f, false, null, 0, 65536) : null;
            }
        }
        return null;
    }

    private function fertig(array $z): bool
    {
        foreach ($this->ordner($z['jahr']) as $o) {
            if ($o['id'] === $z['ordner']) {
                return file_exists("$this->pfad/{$z['jahr']}/{$o['name']}/{$z['datei']}");
            }
        }
        throw new RuntimeException('Einsatzordner nicht gefunden');
    }
}

final class GraphFehler extends RuntimeException {}

final class GraphSpeicher implements Speicher
{
    private ?CurlHandle $curl = null;
    private string $graph;
    private string $login;

    public function __construct(private array $cfg, private string $daten)
    {
        foreach (['tenant_id', 'client_id', 'client_secret', 'drive_id'] as $k) {
            if (($cfg[$k] ?? '') === '') {
                throw new RuntimeException("config.php: graph.$k fehlt");
            }
        }
        $this->graph = $cfg['graph_url'] ?? 'https://graph.microsoft.com/v1.0';
        $this->login = $cfg['login_url'] ?? 'https://login.microsoftonline.com';
    }

    public function ordner(string $jahr): array
    {
        $url = $this->pfadUrl($jahr) . ':/children?$select=id,name,folder,createdDateTime&$top=200';
        $liste = [];
        while ($url) {
            [$code, $r] = $this->ruf('GET', $url);
            if ($code === 404) {
                return [];
            }
            $this->pruefe($code, $r, "Ordner $jahr lesen");
            foreach ($r['value'] as $i) {
                if (isset($i['folder'])) {
                    $liste[] = $this->eintrag($i);
                }
            }
            $url = $r['@odata.nextLink'] ?? null;
        }
        return $liste;
    }

    public function anlegen(string $jahr, string $name): ?array
    {
        [$code, $r] = $this->ruf('GET', $this->pfadUrl($jahr));
        if ($code === 404) {
            $wurzel = trim($this->cfg['pfad'] ?? '', '/') === '' ? $this->drive() . '/root' : $this->pfadUrl('');
            [$code, $w] = $this->ruf('GET', $wurzel);
            $this->pruefe($code, $w, 'Archivordner „' . ($this->cfg['pfad'] ?? '') . '“ öffnen');
            [$code, $r] = $this->neuerOrdner($w['id'], $jahr);
            if ($code === 409) {
                [$code, $r] = $this->ruf('GET', $this->pfadUrl($jahr));
            }
        }
        $this->pruefe($code, $r, "Jahresordner $jahr");
        [$code, $r] = $this->neuerOrdner($r['id'], $name);
        if ($code === 409) {
            return null;
        }
        $this->pruefe($code, $r, "Ordner $jahr/$name anlegen");
        return $this->eintrag($r);
    }

    public function ablegen(string $jahr, string $ordnerId, string $datei, string $quelle, string $mime): bool
    {
        $url = $this->drive() . '/items/' . rawurlencode($ordnerId) . ':/' . rawurlencode($datei)
             . ':/content?@microsoft.graph.conflictBehavior=fail';
        [$code, $r] = $this->ruf('PUT', $url, null, $quelle, $mime);
        if ($code === 409) {
            return false;
        }
        $this->pruefe($code, $r, "Bild $datei ablegen");
        return true;
    }

    public function teileBeginnen(string $jahr, string $ordnerId, string $datei, int $groesse, string $mime): ?array
    {
        $item = $this->drive() . '/items/' . rawurlencode($ordnerId) . ':/' . rawurlencode($datei);
        if ($this->vorhanden($item)) {
            return null;
        }
        [$code, $r] = $this->ruf('POST', "$item:/createUploadSession", ['item' => ['@microsoft.graph.conflictBehavior' => 'fail']]);
        if ($code === 409) {
            return null;
        }
        $this->pruefe($code, $r, "Video $datei beginnen");
        return ['url' => $r['uploadUrl'], 'item' => $item, 'groesse' => $groesse];
    }

    public function teilSenden(array $z, int $ab, string $quelle): int
    {
        $n = filesize($quelle);
        $fh = fopen($quelle, 'rb');
        // Die uploadUrl ist selbst der Zugang, ein Authorization-Header wäre hier falsch
        [$code, $r] = $this->http($z['url'], [
            CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => $n, CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', sprintf('Content-Range: bytes %d-%d/%d', $ab, $ab + $n - 1, $z['groesse'])],
        ]);
        fclose($fh);
        if ($code === 200 || $code === 201) {
            return $z['groesse'];
        }
        if ($code === 409 && $this->vorhanden($z['item'])) {
            return $z['groesse'];
        }
        if (in_array($code, [404, 409, 416], true)) {   // Teil war schon da oder Upload schon fertig
            return $this->teileStand($z) ?? throw new InvalidArgumentException('Der Upload ist abgelaufen. Bitte nochmal senden.');
        }
        $this->pruefe($code, $r, 'Videoteil senden');
        return $this->naechste($r, $ab + $n);
    }

    public function teileStand(array $z): ?int
    {
        [$code, $r] = $this->http($z['url'], [CURLOPT_TIMEOUT => 20]);
        if ($code === 200) {
            return $this->naechste($r, 0);
        }
        if ($code !== 404 && $code !== 410) {
            $this->pruefe($code, $r, 'Stand des Videos abfragen');
        }
        return $this->vorhanden($z['item']) ? $z['groesse'] : null;
    }

    public function lesen(string $jahr, string $ordnerId, string $datei): ?string
    {
        // Graph leitet auf eine Downloadadresse um; curl gibt das Token dabei nicht an den fremden Server weiter
        [$code, $r, $text] = $this->ruf('GET', $this->drive() . '/items/' . rawurlencode($ordnerId) . ':/' . rawurlencode($datei) . ':/content');
        if ($code === 404) {
            return null;
        }
        $this->pruefe($code, $r, "$datei lesen");
        return substr($text, 0, 65536);
    }

    private function naechste(array $r, int $sonst): int
    {
        return isset($r['nextExpectedRanges'][0]) ? (int) explode('-', $r['nextExpectedRanges'][0])[0] : $sonst;
    }

    private function vorhanden(string $item): bool
    {
        [$code, $r] = $this->ruf('GET', $item);
        if ($code !== 404) {
            $this->pruefe($code, $r, 'Datei nachsehen');
        }
        return $code !== 404;
    }

    private function eintrag(array $i): array
    {
        return ['id' => $i['id'], 'name' => $i['name'], 'zeit' => strtotime($i['createdDateTime'] ?? 'now')];
    }

    private function drive(): string
    {
        return $this->graph . '/drives/' . rawurlencode($this->cfg['drive_id']);
    }

    private function pfadUrl(string $jahr): string
    {
        $teile = array_filter(explode('/', ($this->cfg['pfad'] ?? '') . '/' . $jahr), fn($t) => $t !== '');
        return $this->drive() . '/root:/' . implode('/', array_map('rawurlencode', $teile));
    }

    private function neuerOrdner(string $elternId, string $name): array
    {
        return $this->ruf('POST', $this->drive() . '/items/' . rawurlencode($elternId) . '/children', [
            'name' => $name,
            'folder' => new stdClass(),
            '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
    }

    private function pruefe(int $code, array $r, string $was): void
    {
        if ($code < 200 || $code > 299) {
            throw new GraphFehler("$was: HTTP $code " . ($r['error']['code'] ?? '') . ' ' . ($r['error']['message'] ?? ''), $code);
        }
    }

    /** @return array{0:int,1:array,2:string} */
    private function ruf(string $methode, string $url, ?array $json = null, ?string $datei = null, string $mime = ''): array
    {
        for ($versuch = 1; ; $versuch++) {
            $kopf = ['Authorization: Bearer ' . $this->token($versuch > 1)];
            $opt = [CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => $methode === 'GET', CURLOPT_MAXREDIRS => 3];
            $fh = null;
            if ($json !== null) {
                $kopf[] = 'Content-Type: application/json';
                $opt[CURLOPT_POSTFIELDS] = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            if ($datei !== null) {
                $fh = fopen($datei, 'rb');
                $kopf[] = "Content-Type: $mime";
                $opt = [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($datei), CURLOPT_TIMEOUT => 180];
            }
            [$code, $r, $warten, $text] = $this->http($url, $opt + [CURLOPT_HTTPHEADER => $kopf]);
            if ($fh) {
                fclose($fh);
            }
            // Abgelaufenes Token oder Drosselung: kurz warten und nochmal
            if ($versuch < 3 && in_array($code, [401, 429, 503, 504], true)) {
                if ($code !== 401) {
                    sleep(min(max($warten, 1), 5));
                }
                continue;
            }
            return [$code, $r, $text];
        }
    }

    private function http(string $url, array $opt): array
    {
        $warten = 0;
        $ch = $this->curl ??= curl_init();   // eine Verbindung für mehrere Anfragen
        curl_reset($ch);
        curl_setopt_array($ch, $opt + [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => function ($ch, $z) use (&$warten) {
                if (stripos($z, 'Retry-After:') === 0) {
                    $warten = (int) trim(substr($z, 12));
                }
                return strlen($z);
            },
        ]);
        $text = curl_exec($ch);
        if ($text === false) {
            throw new GraphFehler('Microsoft 365 nicht erreichbar: ' . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (array) json_decode($text, true), $warten, $text];
    }

    private function token(bool $neu): string
    {
        $cache = $this->daten . '/token.json';
        if (!$neu && is_file($cache)) {
            $t = json_decode((string) file_get_contents($cache), true);
            if (($t['bis'] ?? 0) > time() + 60 && ($t['app'] ?? '') === $this->cfg['client_id']) {
                return $t['token'];
            }
        }
        [$code, $r] = $this->http("$this->login/" . rawurlencode($this->cfg['tenant_id']) . '/oauth2/v2.0/token', [
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->cfg['client_id'],
                'client_secret' => $this->cfg['client_secret'],
                'scope' => 'https://graph.microsoft.com/.default',
            ]),
        ]);
        if ($code !== 200) {
            throw new GraphFehler("Anmeldung bei Microsoft 365: HTTP $code " . ($r['error_description'] ?? ''), $code);
        }
        $tmp = tempnam($this->daten, 'tok');
        file_put_contents($tmp, json_encode(['app' => $this->cfg['client_id'], 'token' => $r['access_token'], 'bis' => time() + (int) $r['expires_in']]));
        rename($tmp, $cache);
        return $r['access_token'];
    }
}
