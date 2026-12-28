<?php
declare(strict_types=1);

/**
 * Garmin-Tests gegen einen nachgebauten Server (kein echtes Garmin nötig).
 * Aufruf: php private/tests/garmin.php   (läuft in einer Transaktion, danach wird alles zurückgerollt)
 * Wird auch vom Selbsttest aufgerufen.
 */
final class GarminMock
{
    public array $calls = [];
    public int $tokenCount = 0;
    public array $script = [];      // Pfad → Liste von Antworten [status, body, headers] (nacheinander)
    public string $acceptStyle = 'json_api_key';
    public int $maxDays = 7;
    public string $validToken = 'tok-1';

    public const KEY = 'gk_test_9f2c4b8e1d7a6035aa11';

    public function spec(): string
    {
        return json_encode([
            'openapi' => '3.0.1',
            'servers' => [['url' => 'https://mock.garmin.test/personal/v1']],
            'components' => ['securitySchemes' => ['oauth' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 'https://mock.garmin.test/oauth/token']]]]],
            'paths' => [
                '/dailies' => ['get' => ['summary' => 'Daily summaries', 'tags' => ['Health'], 'parameters' => [
                    ['name' => 'startDate', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']],
                    ['name' => 'endDate', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']]]]],
                '/sleeps' => ['get' => ['summary' => 'Sleep summaries', 'parameters' => [
                    ['name' => 'uploadStartTimeInSeconds', 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ['name' => 'uploadEndTimeInSeconds', 'in' => 'query', 'schema' => ['type' => 'integer']]]]],
                '/hrv/{calendarDate}' => ['get' => ['summary' => 'HRV summary', 'parameters' => [['name' => 'calendarDate', 'in' => 'path', 'schema' => ['type' => 'string', 'format' => 'date']]]]],
                '/stress' => ['get' => ['summary' => 'Stress details', 'parameters' => [
                    ['name' => 'startDate', 'in' => 'query', 'schema' => ['format' => 'date']], ['name' => 'endDate', 'in' => 'query', 'schema' => ['format' => 'date']]]]],
                '/activities/{activityId}' => ['get' => ['summary' => 'One activity']],    // braucht ID → wird übersprungen
                '/activities/{activityId}/fit' => ['get' => ['summary' => 'FIT file']],
                '/profile' => ['get' => ['summary' => 'User profile']],
                '/upload' => ['post' => ['summary' => 'Upload']],                      // kein GET → übersprungen
            ],
        ]);
    }

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $u = parse_url($url);
        $path = $u['path'] ?? '';
        parse_str($u['query'] ?? '', $q);
        $this->calls[] = [$method, $path, $q, $headers];
        if ($path === '/oauth/token') {
            $style = $this->styleOf($headers, (string)$body);
            if ($style !== $this->acceptStyle) return [400, '{"error":"invalid_request"}', []];
            $this->tokenCount++;
            $this->validToken = 'tok-' . $this->tokenCount;
            return [200, json_encode(['access_token' => $this->validToken, 'token_type' => 'bearer', 'expires_in' => 86400]), []];
        }
        $auth = '';
        foreach ($headers as $h) if (stripos($h, 'Authorization: Bearer ') === 0) $auth = substr($h, 22);
        if ($auth !== $this->validToken) return [401, '{"error":"expired"}', []];
        $key = preg_replace('~^/personal/v1~', '', $path);
        if (!empty($this->script[$key])) return array_shift($this->script[$key]);
        $days = function () use ($q): int {
            if (isset($q['startDate'], $q['endDate'])) return (int)((strtotime($q['endDate']) - strtotime($q['startDate'])) / 86400) + 1;
            if (isset($q['uploadStartTimeInSeconds'])) return (int)round(((int)$q['uploadEndTimeInSeconds'] - (int)$q['uploadStartTimeInSeconds']) / 86400);
            return 1;
        };
        if ($days() > $this->maxDays) return [400, '{"error":"range too large"}', []];
        switch (true) {
            case $key === '/dailies':
                $out = [];
                for ($d = strtotime($q['startDate']); $d <= strtotime($q['endDate']); $d += 86400) $out[] = ['calendarDate' => date('Y-m-d', $d), 'steps' => 8000, 'activeKilocalories' => 420, 'restingHeartRateInBeatsPerMinute' => 52, 'bodyBatteryChargedValue' => 60];
                return [200, json_encode($out), []];
            case $key === '/sleeps':
                return [200, json_encode([['startTimeInSeconds' => (int)$q['uploadStartTimeInSeconds'] + 3600 * 23, 'durationInSeconds' => 27000, 'deepSleepDurationInSeconds' => 5400, 'remSleepInSeconds' => 6000, 'overallSleepScore' => ['value' => 81]]]), []];
            case str_starts_with($key, '/hrv/'):
                return [200, json_encode(['calendarDate' => substr($key, 5), 'lastNightAvg' => 64, 'weeklyAvg' => 61]), []];
            case $key === '/stress':
                return [403, '{"error":"not available for this device"}', []];
            case $key === '/profile':
                return [200, json_encode(['userId' => 'x', 'vo2MaxRunning' => null]), []];
        }
        return [404, '{}', []];
    }

    private function styleOf(array $headers, string $body): string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'X-API-Key: ') === 0) return 'header_api_key';
            if (stripos($h, 'Authorization: Bearer ') === 0) return 'bearer_key';
        }
        if (str_starts_with($body, '{')) return 'json_api_key';
        parse_str($body, $f);
        return ($f['grant_type'] ?? '') === 'client_credentials' ? 'form_client_credentials' : 'form_api_key';
    }

    /** @return array<array{0:string,1:bool,2:string}> [Name, ok, Detail] */
    public static function run(): array
    {
        $R = [];
        $ok = function (string $n, bool $c, string $d = '') use (&$R) { $R[] = [$n, $c, $d]; };
        $m = new self();
        Garmin::$transport = $m;
        $waits = [];
        Garmin::$sleeper = function ($s) use (&$waits) { $waits[] = $s; };
        try {
            Garmin::deleteKey();
            Settings::set('garmin_cfg', null);
            try { Garmin::token(); $ok('Ohne Schlüssel: klare Meldung', false); } catch (RuntimeException $e) { $ok('Ohne Schlüssel: klare Meldung', str_contains($e->getMessage(), 'Schlüssel')); }
            try { Garmin::saveKey('kurz', null); $ok('Zu kurzer Schlüssel wird abgelehnt', false); } catch (InvalidArgumentException $e) { $ok('Zu kurzer Schlüssel wird abgelehnt', true); }
            $st = Garmin::saveKey(self::KEY, (new DateTimeImmutable(today()))->modify('+10 days')->format('Y-m-d'));
            $ok('Schlüssel nur maskiert sichtbar', $st['masked'] === '••••••a11' . '' || str_ends_with($st['masked'], substr(self::KEY, -4)), $st['masked']);
            $ok('Ablauf in 10 Tagen = gelbe Warnung', $st['warn'] === 'gelb', (string)$st['warn']);
            $raw = (string)Db::value("SELECT v FROM d3_settings WHERE k = 'garmin_key_enc'");
            $ok('Schlüssel in der DB verschlüsselt', $raw !== '' && !str_contains($raw, self::KEY));
            $ok('Status enthält den Schlüssel nicht', !str_contains(json_encode(Garmin::status()), self::KEY));
            $ok('3 Tage vorher: rote Warnung', Garmin::saveKey(null, (new DateTimeImmutable(today()))->modify('+2 days')->format('Y-m-d'))['warn'] === 'rot');

            $imp = Garmin::importSpec($m->spec(), 'garmin-personal-api.json');
            $c = Garmin::config();
            $paths = array_column($c['endpoints'], 'path');
            $ok('Swagger: Basis- und Token-Adresse erkannt', $imp['base_url'] === 'https://mock.garmin.test/personal/v1' && $imp['token_url'] === 'https://mock.garmin.test/oauth/token');
            $ok('Swagger: alle GET-Abfragen (7), Abfragen mit ID als Folge-Abfrage je Aktivität, kein POST', count($paths) === 7 && !in_array('/upload', $paths, true)
                && (array_column($c['endpoints'], null, 'path')['/activities/{activityId}/fit']['child'] ?? '') === 'activityId' && empty(array_column($c['endpoints'], null, 'path')['/dailies']['child']), implode(', ', $paths));
            $byPath = array_column($c['endpoints'], null, 'path');
            $ok('Swagger: Datumsbereich erkannt (Datum, Sekunden, Pfad)', ($byPath['/dailies']['range']['type'] ?? '') === 'start_end' && ($byPath['/sleeps']['range']['fmt'] ?? '') === 'epoch' && ($byPath['/hrv/{calendarDate}']['range']['type'] ?? '') === 'path_date');
            try { Garmin::importSpec('{"foo":1}'); $ok('Falsche Datei wird abgelehnt', false); } catch (InvalidArgumentException $e) { $ok('Falsche Datei wird abgelehnt', true); }

            // Token-Tausch: probiert Formen, merkt sich die angenommene
            $t = Garmin::token();
            $ok('Token-Tausch findet die richtige Form', $t === 'tok-1' && Garmin::config()['token_style'] === 'json_api_key');
            $before = $m->tokenCount;
            Garmin::token();
            $ok('Token wird 24 h wiederverwendet', $m->tokenCount === $before);
            $tokRaw = (string)Db::value("SELECT v FROM d3_settings WHERE k = 'garmin_token_enc'");
            $ok('Token in der DB verschlüsselt', $tokRaw !== '' && !str_contains($tokRaw, 'tok-1'));
            Settings::set('garmin_token_exp', time() - 10);
            Garmin::token();
            $ok('Nach 24 h: neuer Tausch', $m->tokenCount === $before + 1);

            // 401 mitten im Abruf → neu tauschen, einmal wiederholen
            $m->validToken = 'tok-ungültig-gemacht';
            $m->script['/profile'] = [];
            $r = Garmin::get('/profile');
            $ok('401: Token neu getauscht und wiederholt', $r['status'] === 200, 'Status ' . $r['status']);
            // 429 mit Retry-After, dann ok
            $waits = [];
            $m->script['/profile'] = [[429, '{}', ['retry-after' => '5']], [200, '{"userId":"x"}', []]];
            $r = Garmin::get('/profile');
            $ok('429: wartet (Retry-After) und wiederholt', $r['status'] === 200 && $waits === [5.0], json_encode($waits));
            // 5xx dreimal → Abbruch nach 3 Versuchen, exponentiell
            $waits = [];
            $m->script['/profile'] = [[503, '', []], [502, '', []], [500, '', []], [200, '{}', []]];
            $r = Garmin::get('/profile');
            $ok('5xx: höchstens 3 Versuche, Wartezeit 1 s, 2 s', $r['status'] === 500 && $r['attempts'] === 3 && $waits == [1, 2], json_encode([$r['status'], $r['attempts'], $waits]));
            $m->script['/profile'] = [];

            // Zeitraum-Parameter mit Sommerzeit-Wechsel
            $q = Garmin::rangeQuery(['type' => 'start_end', 'start' => 's', 'end' => 'e', 'fmt' => 'epoch'], '2027-03-28', '2027-03-28');
            $ok('Sommerzeit-Tag 28.3.2027 hat 23 Stunden', ((int)$q['e'] - (int)$q['s']) === 23 * 3600);
            $q = Garmin::rangeQuery(['type' => 'start_end', 'start' => 's', 'end' => 'e', 'fmt' => 'epoch'], '2026-10-25', '2026-10-25');
            $ok('Winterzeit-Tag 25.10.2026 hat 25 Stunden', ((int)$q['e'] - (int)$q['s']) === 25 * 3600);

            // Entdeckungslauf
            $m->calls = [];
            $run = Garmin::discover(30, 100);
            $rows = array_column($run['endpoints'], null, 'path');
            $ok('Entdeckung: Tageswerte gefunden, Zeitraum begrenzt auf 7 Tage', ($rows['/dailies']['status'] ?? 0) === 200 && ($rows['/dailies']['max_days'] ?? 0) === 7 && $rows['/dailies']['records'] >= 28, json_encode([$rows['/dailies']['max_days'] ?? null, $rows['/dailies']['records'] ?? null]));
            $ok('Entdeckung: ältestes Datum ermittelt', ($rows['/dailies']['oldest'] ?? '') === $run['from'], (string)($rows['/dailies']['oldest'] ?? ''));
            $ok('Entdeckung: 403 klar beschrieben', ($rows['/stress']['status'] ?? 0) === 403 && str_contains((string)$rows['/stress']['note'], 'Kein Zugriff'));
            $ok('Entdeckung: Feldnamen mit Typ, keine Werte', isset($rows['/dailies']['fields']['steps']) && $rows['/dailies']['fields']['steps'] === 'Zahl' && !str_contains(json_encode($run['endpoints']), '8000'));
            $ok('Entdeckung: HRV je Tag nur 3 Stichproben', count(array_filter($m->calls, fn($c) => str_contains($c[1], '/hrv/'))) === 3);
            $av = array_column($run['availability'], null, 'key');
            $ok('Verfügbarkeit: Schlaf ja, HRV ja, Stress nein, Fitness-Alter nein', ($av['sleep']['state'] ?? '') === 'ja' && ($av['hrv']['state'] ?? '') === 'ja' && ($av['stress']['state'] ?? '') === 'nein' && ($av['fitness_age']['state'] ?? '') === 'nein',
                json_encode(array_map(fn($a) => $a['state'], $av)));
            $ok('Verfügbarkeit: VO2max-Feld leer = teilweise', ($av['vo2max']['state'] ?? '') === 'teilweise', (string)($av['vo2max']['state'] ?? ''));
            $ok('Entdeckung gespeichert und wieder lesbar', (Garmin::lastDiscovery()['run_id'] ?? '') === $run['run_id']);

            // Rohdaten idempotent, Änderung kommt an
            $ep = ['path' => '/dailies', 'label' => 'Daily summaries'];
            $n0 = (int)Db::value('SELECT COUNT(*) FROM d3_garmin_raw');
            Garmin::storeRaw($ep, '2030-12-20', '[{"calendarDate":"2030-12-20","steps":1}]');
            Garmin::storeRaw($ep, '2030-12-20', '[{"calendarDate":"2030-12-20","steps":1}]');
            $ok('Doppelt holen ändert nichts', (int)Db::value('SELECT COUNT(*) FROM d3_garmin_raw') === $n0 + 1);
            Garmin::storeRaw($ep, '2030-12-20', '[{"calendarDate":"2030-12-20","steps":2}]');
            $ok('Nachträgliche Korrektur überschreibt', str_contains((string)Db::value("SELECT json FROM d3_garmin_raw WHERE natural_id = '/dailies@2030-12-20'"), '"steps":2'));

            // Falscher Schlüssel
            $m->acceptStyle = 'nichts';
            Settings::set('garmin_token_exp', 0);
            try { Garmin::token(true); $ok('Falscher Schlüssel: verständliche Meldung', false); } catch (RuntimeException $e) { $ok('Falscher Schlüssel: verständliche Meldung', preg_match('/Schlüssel (nicht|unbekannt)|nicht angenommen|lehnt/u', $e->getMessage()) && !str_contains($e->getMessage(), self::KEY)); }
            $log = (string)@file_get_contents(dirname(__DIR__) . '/logs/app.log');
            $ok('Schlüssel steht nicht im Log', !str_contains($log, self::KEY));
        } catch (Throwable $e) {
            $ok('Garmin-Test abgebrochen', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            Garmin::$transport = null;
            Garmin::$sleeper = null;
        }
        return $R;
    }
}
