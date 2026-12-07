<?php
declare(strict_types=1);

/**
 * Web-Push (iPhone ab iOS 16.4, App vom Home-Bildschirm) – ohne Zusatz-Bibliothek.
 *  - VAPID-Schlüssel (P-256) erzeugt dirks3n einmalig selbst und speichert sie in der Datenbank.
 *  - Nachrichten werden nach RFC 8291 (aes128gcm) verschlüsselt, Anmeldung per ES256-JWT (RFC 8292).
 * Apple/Google sehen nur verschlüsselte Daten.
 */
final class WebPush
{
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function supported(): bool
    {
        return function_exists('openssl_pkey_derive') && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    public static function hasSubscriptions(): bool
    {
        return Aggregator::hasTable('d3_push_subscriptions') && (int)Db::value('SELECT COUNT(*) FROM d3_push_subscriptions') > 0;
    }

    // ------------------------------------------------------------------ Schlüssel

    /** @return array{public:string, private_pem:string} public = base64url (65 Byte, unkomprimiert) */
    public static function vapid(): array
    {
        $k = Settings::get('vapid');
        if (is_array($k) && !empty($k['public']) && !empty($k['private_pem'])) {
            return ['public' => $k['public'], 'private_pem' => str_starts_with($k['private_pem'], '-----') ? $k['private_pem'] : (string)Crypto::decrypt($k['private_pem'])];
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$key) throw new RuntimeException('VAPID-Schlüssel konnte nicht erzeugt werden (OpenSSL)');
        openssl_pkey_export($key, $pem);
        $pub = self::b64u(self::rawPublic($key));
        Settings::set('vapid', ['public' => $pub, 'private_pem' => Crypto::configured() ? Crypto::encrypt($pem) : $pem]);
        return ['public' => $pub, 'private_pem' => $pem];
    }

    private static function rawPublic($key): string
    {
        $d = openssl_pkey_get_details($key);
        return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ Abos

    public static function subscribe(array $sub): void
    {
        $endpoint = (string)($sub['endpoint'] ?? '');
        $p256 = (string)($sub['keys']['p256dh'] ?? '');
        $auth = (string)($sub['keys']['auth'] ?? '');
        $host = (string)parse_url($endpoint, PHP_URL_HOST);
        if (!str_starts_with($endpoint, 'https://') || $p256 === '' || $auth === '') throw new InvalidArgumentException('Ungültiges Push-Abo');
        // nur bekannte Push-Dienste (Apple, Google, Mozilla, Microsoft)
        if (!preg_match('/(^|\.)(push\.apple\.com|googleapis\.com|mozilla\.com|mozaws\.net|notify\.windows\.com)$/', $host) && !cfg('push_allow_any_host', false)) {
            throw new InvalidArgumentException('Unbekannter Push-Dienst: ' . $host);
        }
        if (strlen(self::b64d($p256)) !== 65 || strlen(self::b64d($auth)) !== 16) throw new InvalidArgumentException('Ungültige Push-Schlüssel');
        Db::run('INSERT INTO d3_push_subscriptions (endpoint_hash, endpoint, p256dh, auth) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth)', [hash('sha256', $endpoint), $endpoint, $p256, $auth]);
    }

    public static function unsubscribe(string $endpoint): void
    {
        Db::run('DELETE FROM d3_push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
    }

    // ------------------------------------------------------------------ Senden

    /** An alle Geräte senden. @return int erfolgreich zugestellt */
    public static function sendAll(string $title, string $body, string $url = '#/heute', string $tag = ''): int
    {
        if (!self::supported() || !Aggregator::hasTable('d3_push_subscriptions')) return 0;
        $title = trim(Ai::stripEmoji($title)); $body = trim(Ai::stripEmoji($body)); // keine Emojis in Mitteilungen
        $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag], JSON_UNESCAPED_UNICODE);
        $ok = 0;
        foreach (Db::all('SELECT * FROM d3_push_subscriptions') as $s) {
            $status = self::send($s['endpoint'], $s['p256dh'], $s['auth'], $payload);
            if ($status >= 200 && $status < 300) {
                $ok++;
                Db::run('UPDATE d3_push_subscriptions SET last_ok_at = NOW() WHERE id = ?', [$s['id']]);
            } elseif (in_array($status, [404, 410], true)) {
                Db::run('DELETE FROM d3_push_subscriptions WHERE id = ?', [$s['id']]); // Abo abgelaufen
            } else {
                app_log("Push an " . parse_url($s['endpoint'], PHP_URL_HOST) . " fehlgeschlagen ($status)");
            }
        }
        return $ok;
    }

    /** Eine verschlüsselte Nachricht senden; gibt den HTTP-Status zurück */
    public static function send(string $endpoint, string $p256dh, string $auth, string $payload, int $ttl = 86400): int
    {
        $body = self::encrypt($payload, self::b64d($p256dh), self::b64d($auth));
        $v = self::vapid();
        $u = parse_url($endpoint);
        $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $jwt = self::jwt($aud, $v['private_pem']);
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: ' . $ttl, 'Urgency: normal',
                'Authorization: vapid t=' . $jwt . ', k=' . $v['public'],
            ],
        ]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }

    /** RFC 8291: Inhalt für den Empfänger verschlüsseln */
    public static function encrypt(string $plain, string $uaPublic, string $authSecret, ?string $salt = null, $asKey = null): string
    {
        $asKey ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublic($asKey);
        $uaKey = openssl_pkey_get_public(self::pemFromRaw($uaPublic));
        if (!$uaKey) throw new RuntimeException('Push-Schlüssel des Geräts ungültig');
        $shared = openssl_pkey_derive($uaKey, $asKey, 32);
        if ($shared === false) throw new RuntimeException('ECDH fehlgeschlagen');
        $salt ??= random_bytes(16);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($plain . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }

    private static function jwt(string $aud, string $pem): string
    {
        $sub = (string)cfg('push_contact', '') ?: rtrim((string)cfg('base_url', 'https://localhost'), '/');
        $h = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $c = self::b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private($pem);
        if (!openssl_sign("$h.$c", $der, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('JWT-Signatur fehlgeschlagen');
        return "$h.$c." . self::b64u(self::derToRaw($der));
    }

    /** ECDSA-Signatur von DER (ASN.1) nach R||S (je 32 Byte) */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    private static function pemFromRaw(string $raw): string
    {
        $der = hex2bin(self::SPKI_PREFIX) . $raw;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function b64d(string $s): string
    {
        return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}
