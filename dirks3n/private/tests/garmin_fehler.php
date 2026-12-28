<?php
/**
 * Garmin-Token-Tausch (HTTP 400 und andere Fehler) gegen einen nachgebauten Garmin-Server.
 * Aufruf: php private/tests/garmin_fehler.php – in einer Transaktion, wird zurückgerollt. Kein echter Schlüssel.
 * Fälle: gültig, abgelaufen, abgeschnitten, mit Leerzeichen/unsichtbaren Zeichen, falscher Content-Type (415), 429, 5xx, Netzwerkfehler,
 * nicht freigegeben (403), reines 400, 406 (Antwortformat), langer Schlüssel (2048 Zeichen) unverändert gespeichert, Antworttext im Protokoll ohne Schlüssel.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();

final class TokenMock
{
    public array $calls = [];
    public string $mode = 'ok';
    public string $key = '';
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = [$method, $url, $headers, $body];
        if (!str_ends_with(parse_url($url, PHP_URL_PATH), '/personal-api-key/token')) return [200, '[]', []];
        $auth = null;
        foreach ($headers as $h) if (stripos($h, 'Authorization: ApiKey ') === 0) $auth = substr($h, strlen('Authorization: ApiKey '));
        $json = ['content-type' => 'application/json'];
        return match ($this->mode) {
            'netz' => [0, '', ['error' => 'Could not resolve host']],
            '429' => [429, '{"message":"Too Many Requests"}', $json],
            '503' => [503, '<html>Service Unavailable</html>', ['content-type' => 'text/html']],
            '403' => [403, '{"error":"forbidden","message":"Personal API not enabled for this account"}', $json],
            '400' => [400, '', []],
            '406' => in_array('Accept: */*', $headers, true) && $auth === $this->key ? [200, '{"accessToken":"atok-406","expiresIn":86400}', $json] : [406, '{"error":"Not Acceptable"}', $json],
            '406immer' => [406, '', []],
            'abgelaufen' => [401, '{"error":"api_key_expired","message":"API key expired"}', $json],
            '415' => $body === null ? [415, '{"message":"Unsupported Media Type"}', $json] : ($auth === $this->key ? [200, '{"accessToken":"atok-415","expiresIn":86400}', $json] : [401, '{}', $json]),
            default => $method === 'POST' && $body === null && $auth === $this->key
                ? [200, json_encode(['accessToken' => 'atok-ok', 'expiresIn' => 86400]), $json]
                : [400, json_encode(['error' => 'invalid_api_key', 'message' => 'Invalid API key ' . (string)$auth]), $json],
        };
    }
}

$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $info = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '  ok   ' : '  FEHL ') . $name . ($pass || $info === '' ? '' : "  [$info]") . PHP_EOL; };
$logFile = D3_PRIVATE . '/logs/app.log';
$logBefore = is_file($logFile) ? filesize($logFile) : 0;

Db::begin();
$m = new TokenMock();
try {
    Garmin::$transport = $m; Garmin::$sleeper = fn() => null;
    foreach (['garmin_cfg', 'garmin_token_enc', 'garmin_token_exp', 'garmin_last_error'] as $k) Settings::set($k, null);
    $KEY = 'gpk_' . str_repeat('A1b2C3d4', 6);   // erfundener Testschlüssel
    $m->key = $KEY;
    $try = function () { try { Garmin::token(true); return null; } catch (GarminAuthError $e) { return $e->info; } };

    // ---- Bereinigen und Form
    $c = Garmin::cleanKey("  ApiKey \u{200B}" . $KEY . "\u{00A0}\n\"");
    $t('Bereinigen: ApiKey-Wort, Zero-Width, geschütztes Leerzeichen, Zeilenumbruch, Anführungszeichen entfernt', $c['key'] === $KEY && count($c['removed']) >= 4, json_encode($c['removed'], JSON_UNESCAPED_UNICODE));
    $t('Form: zu kurz → „sieht abgeschnitten aus“', str_contains(implode(' ', Garmin::keyShape('abc123')['problems']), 'abgeschnitten'));
    $t('Form: Umlaut → falsches Zeichen erkannt', !Garmin::keyShape(str_repeat('a', 30) . 'ä')['ok']);
    $t('Form: endet mit … → gekürzt erkannt', !Garmin::keyShape(str_repeat('a', 30) . '...')['ok']);
    $threw = false; try { Garmin::saveKey('kurz', null); } catch (InvalidArgumentException $e) { $threw = str_contains($e->getMessage(), 'abgeschnitten'); }
    $t('Speichern lehnt abgeschnittenen Schlüssel mit Hinweis ab', $threw);

    // ---- Speichern: Leerzeichen und unsichtbare Zeichen beim Einfügen
    $st = Garmin::saveKey(" \t" . $KEY . "\u{200B} ", null);
    $t('Speichern mit Leerzeichen und Zero-Width: bereinigt und gemeldet', in_array('unsichtbare Zeichen', $st['cleaned'], true) && $st['length'] === strlen($KEY));
    $long = str_repeat('Zx9-', 512);   // 2048 Zeichen
    Garmin::saveKey($long, null); Settings::flush();
    $t('Langer Schlüssel (2048 Zeichen) wird unverändert gespeichert (Spalte groß genug, keine Doppel-Kodierung)', Garmin::keyStatus()['length'] === 2048 && (new ReflectionMethod('Garmin', 'key'))->invoke(null) === $long);
    Garmin::saveKey($KEY, null);

    // ---- gültig: genau ein POST wie in der Doku, ohne Inhalt
    $m->mode = 'ok'; $m->calls = [];
    $tok = Garmin::token(true);
    $c0 = $m->calls[0] ?? [];
    $t('Gültig: Token erhalten', $tok === 'atok-ok');
    $t('Genau wie in der Doku: ein POST, Authorization: ApiKey, ohne Inhalt und ohne Content-Type', count($m->calls) === 1 && $c0[0] === 'POST' && $c0[3] === null && !array_filter($c0[2], fn($h) => stripos($h, 'Content-Type') === 0));
    $t('Kein Raten mehr: Schlüssel nie im Inhalt oder in anderen Kopfzeilen', !array_filter($m->calls, fn($c) => str_contains((string)$c[3], $KEY) || array_filter($c[2], fn($h) => str_contains($h, $KEY) && stripos($h, 'Authorization: ApiKey') !== 0)));
    $t('Nach Erfolg kein alter Fehler mehr gespeichert', Settings::get('garmin_last_error') === null);

    // ---- alter, beim Speichern noch nicht bereinigter Schlüssel (mit Leerzeichen) wird vor dem Senden bereinigt
    Settings::set('garmin_key_enc', Crypto::encrypt(' ' . $KEY . "\u{FEFF}\n"));
    $t('Alter Schlüssel mit Leerzeichen/BOM: vor dem Senden bereinigt, Token klappt', Garmin::token(true) === 'atok-ok');
    Garmin::saveKey($KEY, null);

    // ---- Fehlerfälle
    $cases = [
        'falsch' => ['unbekannt', 'Schlüssel unbekannt'],
        'abgelaufen' => ['abgelaufen', 'abgelaufen'],
        '403' => ['nicht_freigegeben', 'nicht freigegeben'],
        '400' => ['abgelehnt', 'unvollständig'],
        '429' => ['zu_viele', 'warten'],
        '503' => ['garmin_stoerung', 'Störung'],
        'netz' => ['netz', 'Keine Verbindung'],
    ];
    foreach ($cases as $mode => [$code, $word]) {
        if ($mode === 'falsch') { Settings::set('garmin_key_enc', Crypto::encrypt($KEY . 'XYZ')); $m->mode = 'ok'; } else { Garmin::saveKey($KEY, null); $m->mode = (string)$mode; }
        $m->calls = [];
        $i = $try();
        $txt = $i ? ($i['title'] . ' ' . $i['text'] . ' ' . $i['action']) : '';
        $t("Fehler $mode: verständliche Meldung ($code) mit nächster Handlung", $i && $i['code'] === $code && str_contains($txt, $word) && $i['action'] !== '', $i ? $i['code'] . ': ' . $txt : 'kein Fehler');
        $t("Fehler $mode: genau 1 Anfrage (kein Durchprobieren)", count($m->calls) === 1, count($m->calls) . ' Anfragen');
    }
    $t('Nicht freigegeben: Hinweis auf Datei-Import und Kurzbefehl', $i !== null && ($x = (function () use ($m, $try, $KEY) { Garmin::saveKey($KEY, null); $m->mode = '403'; return $try(); })()) && $x['fallback'] === true && str_contains($x['action'], 'Datei-Import') && str_contains($x['action'], 'Kurzbefehl'));

    // ---- Antworttext im Protokoll und in „Details“, nie der Schlüssel
    Settings::set('garmin_key_enc', Crypto::encrypt($KEY . 'XYZ')); $m->mode = 'ok';
    $i = $try();
    $t('Details: Antworttext von Garmin gespeichert', str_contains((string)$i['detail'], 'invalid_api_key') && $i['status'] === 400 && $i['content_type'] === 'application/json');
    $t('Details: Schlüssel daraus entfernt', !str_contains(json_encode(Settings::get('garmin_last_error')), $KEY));
    $log = is_file($logFile) ? (string)file_get_contents($logFile, false, null, $logBefore) : '';
    $t('Protokoll: Antwort von Garmin geloggt', str_contains($log, 'Garmin Token-Tausch abgelehnt: HTTP 400') && str_contains($log, 'invalid_api_key'));
    $t('Protokoll: nie der Schlüssel', !str_contains($log, $KEY) && !str_contains($log, substr($KEY, 4, 20)));
    $t('Status für die Oberfläche: letzter Fehler sichtbar, Schlüssel nur maskiert', (Garmin::status()['key']['last_error']['code'] ?? '') === 'unbekannt' && !str_contains(json_encode(Garmin::status()), $KEY));

    // ---- falscher Content-Type: zweiter Versuch mit Content-Type, sonst nichts
    Garmin::saveKey($KEY, null); $m->mode = '415'; $m->calls = [];
    $t('415 (Content-Type bemängelt): ein zweiter Versuch mit Content-Type, dann Token', Garmin::token(true) === 'atok-415' && count($m->calls) === 2);
    // ---- HTTP 406 (Antwortformat): Token-Tausch erlaubt jedes Format wie curl in der Garmin-Doku
    Garmin::saveKey($KEY, null); $m->mode = '406'; $m->calls = [];
    $t('406: erste Anfrage mit „Accept: */*“ wie curl, Token klappt mit genau 1 Anfrage', Garmin::token(true) === 'atok-406' && count($m->calls) === 1 && in_array('Accept: */*', $m->calls[0][2], true));
    $m->mode = '406immer'; $m->calls = [];
    $i = $try();
    $t('406 bleibt: höchstens 3 Anfragen (andere Formate), klare Meldung „am Schlüssel liegt das nicht“', count($m->calls) === 3 && $i && $i['code'] === 'antwortformat' && str_contains($i['text'], 'Am Schlüssel liegt das nicht'), $i ? $i['code'] : 'kein Fehler');
    $t('Normale Abrufe verlangen kein enges Format mehr (*/* erlaubt)', str_contains(Garmin::ACCEPT_DEFAULT, '*/*'));
    $t('Unbekannter Status: Meldung beschuldigt nicht den Schlüssel', !str_contains(Garmin::explain(418, '')['title'], 'Schlüssel'));
    $t('Ohne Schlüssel: Meldung „Noch kein Schlüssel“', (function () use ($try) { Garmin::deleteKey(); $i = $try(); return $i && $i['code'] === 'kein_schluessel'; })());
} catch (Throwable $e) { echo 'ABBRUCH: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . PHP_EOL; $all++;
} finally {
    Garmin::$transport = null; Garmin::$sleeper = null;
    Db::rollBack();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
