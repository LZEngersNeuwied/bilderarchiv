<?php
declare(strict_types=1);

/** PIN-Anmeldung mit signiertem Cookie. Eine neue PIN meldet alle Handys ab. */
final class Zugang
{
    private const COOKIE = 'bilderarchiv';

    public function __construct(private array $cfg)
    {
        if (strlen($cfg['geheimnis']) < 32 || $cfg['pin_hash'] === '') {
            throw new RuntimeException('config.php: geheimnis oder pin_hash fehlt');
        }
    }

    public function angemeldet(): bool
    {
        $t = explode('.', (string) ($_COOKIE[self::COOKIE] ?? ''), 2);
        return count($t) === 2 && ctype_digit($t[0]) && (int) $t[0] > time() && hash_equals($this->signatur($t[0]), $t[1]);
    }

    /** @return string|null Fehlermeldung oder null bei Erfolg */
    public function anmelden(string $pin): ?string
    {
        $fh = fopen($this->cfg['daten'] . '/fehlversuche.json', 'c+');
        flock($fh, LOCK_EX);
        try {
            $alle = json_decode((string) stream_get_contents($fh), true) ?: [];
            $ab = time() - 900;
            $alle = array_filter(array_map(fn($z) => array_values(array_filter($z, fn($t) => $t > $ab)), $alle));
            $ip = hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $this->cfg['geheimnis']);
            if (count($alle[$ip] ?? []) >= 10) {
                return 'Zu viele Versuche. Bitte in 15 Minuten nochmal probieren.';
            }
            if (password_verify($pin, $this->cfg['pin_hash'])) {
                $bis = (string) (time() + $this->cfg['pin_tage'] * 86400);
                setcookie(self::COOKIE, $bis . '.' . $this->signatur($bis), [
                    'expires' => (int) $bis, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                    'secure' => str_starts_with($this->cfg['url'], 'https://'),
                ]);
                return null;
            }
            $alle[$ip][] = time();
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($alle));
            return 'Die PIN stimmt nicht.';
        } finally {
            fclose($fh);
        }
    }

    private function signatur(string $bis): string
    {
        return hash_hmac('sha256', $bis . '|' . $this->cfg['pin_hash'], $this->cfg['geheimnis']);
    }
}
