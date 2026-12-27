<?php
/**
 * Update 15: Tests der Garmin-Datenpipeline gegen einen nachgebauten Server.
 * Aufruf: php private/tests/pipeline.php
 * Alles läuft in einer Transaktion, die am Ende zurückgerollt wird. Deine Daten bleiben unverändert.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();

final class PipeMock
{
    public array $calls = [];
    public int $tokens = 0;
    public string $token = '';
    public array $script = [];       // Pfad → Liste von [status, body, headers]
    public array $empty = [];        // Tage ohne Daten (Lücken)
    public array $steps = [];        // Tag → Schritte (für Korrekturen)
    public ?int $expireTokenAfter = null; // nach so vielen Abrufen läuft das Token ab
    public int $activityDup = 0;     // Aktivität doppelt liefern
    public string $fit = '';
    public int $fitStart = 0;
    public int $dataFrom = 0;        // vor diesem Tag (Unix) liefert Garmin nichts (Anfang der Historie)

    public function spec(): string
    {
        $se = fn($fmt = 'date') => [['name' => 'startDate', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => $fmt]], ['name' => 'endDate', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => $fmt]]];
        return json_encode(['openapi' => '3.0.1', 'servers' => [['url' => 'https://pipe.garmin.test/v1']],
            'components' => ['securitySchemes' => ['o' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 'https://pipe.garmin.test/oauth/token']]]]],
            'paths' => [
                '/dailies' => ['get' => ['summary' => 'Daily summaries', 'parameters' => $se()]],
                '/stressDetails' => ['get' => ['summary' => 'Stress details', 'parameters' => [
                    ['name' => 'uploadStartTimeInSeconds', 'in' => 'query', 'schema' => ['type' => 'integer']], ['name' => 'uploadEndTimeInSeconds', 'in' => 'query', 'schema' => ['type' => 'integer']]]]],
                '/hrv/{calendarDate}' => ['get' => ['summary' => 'HRV summary', 'parameters' => [['name' => 'calendarDate', 'in' => 'path', 'schema' => ['type' => 'string', 'format' => 'date']]]]],
                '/activities' => ['get' => ['summary' => 'Activities', 'parameters' => array_merge($se(), [['name' => 'pageToken', 'in' => 'query', 'schema' => ['type' => 'string']]])]],
                '/activities/{activityId}/fit' => ['get' => ['summary' => 'Activity FIT file', 'responses' => ['200' => ['content' => ['application/octet-stream' => []]]]]],
                '/pulseOx' => ['get' => ['summary' => 'Pulse Ox', 'parameters' => $se()]],
            ]]);
    }

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $u = parse_url($url); $path = preg_replace('~^/v1~', '', $u['path'] ?? ''); parse_str($u['query'] ?? '', $q);
        $this->calls[] = [$method, $path, $q];
        if ($path === '/oauth/token' && array_filter($headers, fn($h) => stripos($h, 'X-API-Key') === 0)) return [400, '{"error":"unsupported"}', []];
        if ($path === '/oauth/token') { $this->tokens++; $this->token = 'tok' . $this->tokens; return [200, json_encode(['access_token' => $this->token, 'expires_in' => 86400]), []]; }
        $auth = '';
        foreach ($headers as $h) if (stripos($h, 'Authorization: Bearer ') === 0) $auth = substr($h, 22);
        if ($this->expireTokenAfter !== null && count($this->calls) > $this->expireTokenAfter) { $this->expireTokenAfter = null; $this->token = 'abgelaufen'; }
        if ($auth !== $this->token) return [401, '{"error":"expired"}', []];
        if (!empty($this->script[$path])) return array_shift($this->script[$path]);
        $days = function () use ($q) {
            if (isset($q['startDate'])) { $o = []; for ($d = strtotime($q['startDate']); $d <= strtotime($q['endDate']); $d += 86400) $o[] = date('Y-m-d', $d); return $o; }
            if (isset($q['uploadStartTimeInSeconds'])) { $o = []; for ($d = (int)$q['uploadStartTimeInSeconds']; $d < (int)$q['uploadEndTimeInSeconds']; $d += 86400) $o[] = (new DateTimeImmutable('@' . $d))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d'); return $o; }
            return [];
        };
        $ok = fn(string $d) => !in_array($d, $this->empty, true) && strtotime($d) >= $this->dataFrom;
        $ts = fn(string $d, string $hm = '00:00') => (new DateTimeImmutable("$d $hm", new DateTimeZone('Europe/Berlin')))->getTimestamp();
        switch (true) {
            case $path === '/dailies':
                if (count($days()) > 7) return [400, '{"error":"range"}', []];
                $o = [];
                foreach ($days() as $d) if ($ok($d)) $o[] = ['summaryId' => 'd-' . $d, 'calendarDate' => $d, 'startTimeInSeconds' => $ts($d), 'durationInSeconds' => 86400,
                    'steps' => $this->steps[$d] ?? 9000, 'restingHeartRateInBeatsPerMinute' => 52, 'newFancyMetric' => 7.5, 'deviceExtra' => ['sensor' => 'x']];
                return [200, json_encode($o), []];
            case $path === '/stressDetails':
                $o = [];
                foreach ($days() as $d) if ($ok($d)) $o[] = ['summaryId' => 's-' . $d, 'calendarDate' => $d, 'startTimeInSeconds' => $ts($d), 'averageStressLevel' => 30,
                    'timeOffsetStressLevelValues' => ['0' => 20, '3600' => 25, '7200' => 30], 'timeOffsetBodyBatteryValues' => ['0' => 50, '3600' => 55]];
                return [200, json_encode($o), []];
            case str_starts_with($path, '/hrv/'):
                $d = substr($path, 5);
                return [200, $ok($d) ? json_encode(['summaryId' => 'h-' . $d, 'calendarDate' => $d, 'lastNightAvg' => 60, 'hrvValues' => ['300' => 58, '600' => 62]]) : '[]', []];
            case $path === '/activities':
                if (count($days()) > 7) return [400, '{"error":"range"}', []];
                $all = [];
                foreach ($days() as $d) if ($ok($d) && date('N', strtotime($d)) === '3') // mittwochs ein Lauf
                    $all[] = ['activityId' => 'a-' . $d, 'summaryId' => 'a-' . $d, 'activityType' => 'RUNNING', 'startTimeInSeconds' => $ts($d, '18:00'), 'durationInSeconds' => 1800, 'distanceInMeters' => 5000, 'averageHeartRateInBeatsPerMinute' => 150];
                if ($this->activityDup) $all = array_merge($all, $all);
                // Seiten: höchstens 1 Aktivität pro Seite
                $page = (int)($q['pageToken'] ?? 0);
                $out = ['activities' => array_slice($all, $page, 1)];
                if ($page + 1 < count($all)) $out['nextPageToken'] = (string)($page + 1);
                return [200, json_encode($out), []];
            case preg_match('~^/activities/([^/]+)/fit$~', $path, $m) === 1:
                return [200, $this->fit, ['content-type' => 'application/octet-stream']];
            case $path === '/pulseOx':
                return [403, '{"error":"not enabled"}', []];
        }
        return [404, '{}', []];
    }

    /** Große FIT-Datei: n Messpunkte im Sekundenabstand */
    public static function bigFit(int $start, int $n): string
    {
        $fs = $start - FitParser::FIT_EPOCH;
        $msgs = [[18, [[2, 0x86, $fs], [7, 0x86, $n * 1000], [9, 0x86, $n * 300], [5, 0x00, 1]]]];
        for ($i = 0; $i < $n; $i++) $msgs[] = [20, [[253, 0x86, $fs + $i], [3, 0x02, 120 + ($i % 40)], [5, 0x86, $i * 300], [6, 0x84, 3000], [0, 0x85, 626000000 + $i * 10], [1, 0x85, 110000000 + $i * 10]]];
        return FitParser::build($msgs);
    }
}

Db::begin();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL; };
try {
    $m = new PipeMock();
    Garmin::$transport = $m;
    Garmin::$sleeper = function () {};
    Settings::set('garmin_sync_state', null);
    Settings::set('garmin_custom_metrics', null);
    Metrics::reset();
    foreach (['d3_garmin_raw', 'd3_garmin_fetch_log', 'd3_garmin_fields', 'd3_activity_samples'] as $tb) Db::run("DELETE FROM $tb");
    Db::run("DELETE FROM d3_health_samples WHERE source = 'garmin' AND start_at >= '2031-01-01'");
    Db::run("DELETE FROM d3_workouts WHERE start_at >= '2031-01-01'");
    Db::run("DELETE FROM d3_intraday WHERE ts >= '2031-01-01'");
    Db::run("DELETE FROM d3_daily_metrics WHERE day >= '2031-01-01'");
    Garmin::saveKey('gk_pipeline_test_5d1a9b3c7e', '2031-07-01');
    $imp = Garmin::importSpec($m->spec(), 'pipe.json');
    $cfg = Garmin::config(); $cfg['history_days'] = 60; $cfg['token_style'] = ''; Settings::set('garmin_cfg', $cfg);
    $today = '2031-06-20';
    $m->dataFrom = strtotime('2031-05-01');
    $m->fitStart = (new DateTimeImmutable('2031-06-18 18:00', new DateTimeZone('Europe/Berlin')))->getTimestamp();
    $m->fit = PipeMock::bigFit($m->fitStart, 1800);
    $byPath = array_column(Garmin::config()['endpoints'], null, 'path');
    $t('Beschreibung: FIT je Aktivität wird als Folge-Abfrage behalten (früher verworfen)', ($byPath['/activities/{activityId}/fit']['child'] ?? null) === 'activityId' && !empty($byPath['/activities/{activityId}/fit']['binary']));
    $t('Beschreibung: Seiten-Parameter pageToken erkannt', ($byPath['/activities']['range']['page'] ?? '') === 'pageToken');

    // ---------------------------------------------------------------- Erster Lauf: live + Historie, mit Token-Ablauf mitten im Lauf
    $m->expireTokenAfter = 6;
    $r1 = GarminSync::run(300, $today);
    $st = GarminSync::state();
    $t('Token läuft mitten im Lauf ab: neu getauscht, Lauf geht weiter', $r1['ok'] && $m->tokens === 2, $r1['message'] . ' Tokens: ' . $m->tokens);
    $t('Eine gesperrte Abfrage (403) bremst die anderen nicht, Ampel nicht rot', $r1['ok'] && str_contains((string)$st['last_error'], 'Pulse Ox') && GarminSync::light()['color'] === 'gruen', (string)$st['last_error']);
    $t('Gesperrte Abfrage wird bis morgen übersprungen (spart Abrufe)', !empty($st['ep'][$byPath['/pulseOx']['id']]['skip_until']));
    $h = GarminSync::historyProgress($st);
    $t('Historie: bis zum Anfang der Daten geholt (45 leere Tage = Ende), Fortschritt 100 %', $h['done'] && $h['pct'] === 100 && $h['oldest'] <= '2031-05-01', json_encode($h));
    $stepsDays = (int)Db::value("SELECT COUNT(DISTINCT DATE(start_at)) FROM d3_health_samples WHERE source = 'garmin' AND metric = 'steps' AND start_at >= '2031-05-01'");
    $t('Historie: jeder Tag ab 1.5. hat Schritte', $stepsDays === 51, (string)$stepsDays);
    $t('Mehrseitige Antwort: alle Läufe (jede Seite) gespeichert', (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'garmin' AND start_at >= '2031-05-01'") === 7,
        (string)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'garmin' AND start_at >= '2031-05-01'"));
    $fitCalls = count(array_filter($m->calls, fn($c) => str_ends_with($c[1], '/fit')));
    $t('FIT je Lauf geholt (7 Läufe = 7 Dateien)', $fitCalls === 7, (string)$fitCalls);
    $wid = (int)Db::value("SELECT id FROM d3_workouts WHERE source = 'garmin' AND start_at = '2031-06-18 18:00:00'");
    $n = (int)Db::value('SELECT COUNT(*) FROM d3_activity_samples WHERE workout_id = ?', [$wid]);
    $t('Große FIT-Datei (1800 Sekunden) vollständig als Zeitreihe gespeichert', $n === 1800, (string)$n);
    $p = Db::one('SELECT hr, speed, dist, lat FROM d3_activity_samples WHERE workout_id = ? AND t = 600', [$wid]);
    $t('FIT-Werte umgerechnet: Puls, Tempo 3 m/s, Strecke 1800 m, GPS in Grad', $p && (int)$p['hr'] === 120 && abs((float)$p['speed'] - 3.0) < 0.01 && abs((float)$p['dist'] - 1800) < 0.5 && abs((float)$p['lat'] - 52.47) < 0.1, json_encode($p));
    $t('FIT-Datei liegt außerhalb des Webverzeichnisses', is_file(D3_PRIVATE . '/uploads/garmin-fit/a-2031-06-18.fit'));
    $t('Rohdaten zuerst: jede Tageszusammenfassung als eigener Datensatz gespeichert', (int)Db::value("SELECT COUNT(*) FROM d3_garmin_raw WHERE endpoint = '/dailies' AND natural_id LIKE '/dailies@id:d-%'") === 51);

    // Felderkatalog
    $f = Db::one("SELECT status, ftype FROM d3_garmin_fields WHERE dtype = 'daily' AND path = 'newFancyMetric'");
    $t('Unbekanntes Feld landet im Felderkatalog als „neu“', $f && $f['status'] === 'neu' && $f['ftype'] === 'Kommazahl', json_encode($f));
    $t('Bekanntes Feld steht als „genutzt“ im Katalog', Db::value("SELECT status FROM d3_garmin_fields WHERE dtype = 'daily' AND path = 'steps'") === 'genutzt');
    $t('Verschachteltes unbekanntes Feld wird auch erfasst', Db::value("SELECT status FROM d3_garmin_fields WHERE dtype = 'daily' AND path = 'deviceExtra.sensor'") === 'neu');
    // Nichts verworfen: jedes Feld der Rohdaten steht im Katalog
    $missing = [];
    foreach (Db::all("SELECT dtype, json FROM d3_garmin_raw WHERE json LIKE '{%' AND json NOT LIKE '{\"datei%' LIMIT 200") as $raw) {
        $fl = []; Garmin::fieldsOf(json_decode($raw['json'], true), '', $fl);
        foreach (array_keys($fl) as $path) if (!Db::value('SELECT 1 FROM d3_garmin_fields WHERE dtype = ? AND path = ?', [$raw['dtype'], $path])) $missing[] = $raw['dtype'] . ':' . $path;
    }
    $t('Kein Feld geht verloren: jedes Feld der Rohdaten steht im Felderkatalog', !$missing, implode(', ', array_slice(array_unique($missing), 0, 5)));
    $rel = GarminSync::releaseField('daily', 'newFancyMetric', 'Neuer Wert', 'Pkt');
    $t('Freigabe: neues Feld wird zur Kennzahl', Metrics::get($rel['key'])['n'] === 'Neuer Wert');
    GarminSync::run(60, $today, 'live');
    $v = Db::value("SELECT value FROM d3_daily_metrics WHERE day = ? AND metric = ?", ['2031-06-19', $rel['key']]);
    $t('Freigegebenes Feld hat nach dem nächsten Abruf Werte', $v !== null && abs((float)$v - 7.5) < 0.01, var_export($v, true));
    try { GarminSync::releaseField('daily', 'deviceExtra.sensor', 'Text', ''); $t('Text-Feld lässt sich nicht als Kennzahl freigeben', false); } catch (InvalidArgumentException $e) { $t('Text-Feld lässt sich nicht als Kennzahl freigeben', true); }

    // ---------------------------------------------------------------- Live-Lauf: wenige Abrufe
    $before = count($m->calls);
    $r = GarminSync::run(60, $today, 'live');
    $liveCalls = count($m->calls) - $before;
    $t('Live-Lauf (alle 5 Min.): nur die letzten 2 Tage, höchstens 10 Abrufe', $r['ok'] && $liveCalls <= 10, (string)$liveCalls);
    $perDay = 12 * 18 * $liveCalls + 2 * 6 * $liveCalls + 24 * 3 * 4 + 14 * 5;
    $t('Abrufe pro Tag geschätzt (5-Min.-Takt tagsüber, 30 Min. nachts, stündliche Korrektur): unter 3000', $perDay < 3000, (string)$perDay);
    $t('Abrufe heute werden gezählt', GarminSync::requestsToday() >= count(array_filter($m->calls, fn($c) => $c[1] !== '/oauth/token')) - 1,
        GarminSync::requestsToday() . ' / ' . count($m->calls));
    $t('Wiederholter Abruf: keine doppelten Werte', (int)Db::value("SELECT COUNT(*) FROM d3_health_samples WHERE source = 'garmin' AND metric = 'steps' AND DATE(start_at) = '2031-06-19'") === 1);

    // Nachträgliche Korrektur (Garmin ändert einen Wert vom Vortag) → stündlicher Durchgang übernimmt ihn
    $m->steps['2031-06-18'] = 12345;
    GarminSync::run(60, $today, 'stunde');
    $t('Nachträgliche Korrektur vom Vortag wird übernommen (stündlich, 3 Tage)', (float)Db::value("SELECT value FROM d3_health_samples WHERE source = 'garmin' AND metric = 'steps' AND start_at = '2031-06-18 00:00:00'") === 12345.0);

    // Doppelte Aktivität
    $m->activityDup = 1;
    GarminSync::run(60, $today, 'nacht');
    $m->activityDup = 0;
    $t('Doppelt gelieferte Aktivität: nur einmal gespeichert', (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'garmin' AND start_at = '2031-06-18 18:00:00'") === 1);
    $t('FIT wird nicht zweimal geholt', count(array_filter($m->calls, fn($c) => $c[1] === '/activities/a-2031-06-18/fit')) === 1);

    // ---------------------------------------------------------------- Lücken
    foreach (['2031-06-10', '2031-06-11'] as $d) { Db::run("DELETE FROM d3_garmin_raw WHERE day = ? AND dtype IN ('daily','stress','hrv')", [$d]); }
    $mx = array_column(GarminStatus::matrix($today), null, 'dtype');
    $t('Lückenerkennung: 2 fehlende Tage bei der Tageszusammenfassung', $mx['daily']['gaps'] === ['2031-06-10', '2031-06-11'] && $mx['daily']['level'] === 'teilweise', json_encode($mx['daily']['gaps']));
    $t('Gesperrte Datenart klar benannt: „nicht freigegeben“ statt leer', str_contains($mx['spo2']['status'], 'nicht freigegeben'), $mx['spo2']['status']);
    $q = GarminStatus::queueRepair(null, $today);
    $rr = GarminSync::run(60, $today, 'luecken');
    if (getenv('DBG')) { echo json_encode([$q, $rr, Db::all("SELECT natural_id, day FROM d3_garmin_raw WHERE day IN ('2031-06-10','2031-06-11')"), array_slice(array_reverse(Db::all('SELECT ep_id, pass, day_from, http_status, records FROM d3_garmin_fetch_log')), 0, 6)]), PHP_EOL; }
    $mx = array_column(GarminStatus::matrix($today), null, 'dtype');
    $t('„Jetzt nachladen“: Lücken danach 0', $rr['ok'] && $mx['daily']['gaps'] === [] && empty(GarminSync::state()['repair']), json_encode($mx['daily']['gaps']));

    // ---------------------------------------------------------------- 429 und 5xx, Fortsetzen
    $m->script['/dailies'] = [[429, '{}', ['retry-after' => '2']], [429, '{}', []], [429, '{}', []]];
    $r429 = GarminSync::run(60, $today, 'live');
    $st = GarminSync::state();
    $t('429: drei Versuche mit Wartezeit, dann Pause und klare Meldung', !$r429['ok'] && !empty($st['backoff_until']) && str_contains((string)$st['last_error'], '429'));
    $st['backoff_until'] = null; Settings::set('garmin_sync_state', $st);
    $m->script['/hrv/2031-06-19'] = [[503, '', []], [503, '', []], [503, '', []]];
    $r5 = GarminSync::run(60, $today, 'live');
    $t('5xx: wird protokolliert und beim nächsten Lauf wiederholt', !$r5['ok'] && (int)Db::value('SELECT COUNT(*) FROM d3_garmin_fetch_log WHERE http_status = 503') >= 1);
    $st = GarminSync::state(); $st['backoff_until'] = null; Settings::set('garmin_sync_state', $st);
    $t('Danach wieder erfolgreich', GarminSync::run(60, $today, 'live')['ok']);

    // Drei Fehlschläge in Folge → genau eine Benachrichtigung
    $nBefore = (int)Db::value("SELECT COUNT(*) FROM d3_notifications WHERE kind = 'garmin' AND title LIKE '%3 Versuchen%'");
    for ($i = 0; $i < 4; $i++) { $m->script['/dailies'] = [[500, '', []], [500, '', []], [500, '', []]]; GarminSync::run(60, $today, 'live'); $st = GarminSync::state(); $st['backoff_until'] = null; Settings::set('garmin_sync_state', $st); }
    $t('3 Fehler in Folge: genau eine Benachrichtigung', (int)Db::value("SELECT COUNT(*) FROM d3_notifications WHERE kind = 'garmin' AND title LIKE '%3 Versuchen%'") === $nBefore + 1);
    Garmin::saveKey(null, (new DateTimeImmutable(today()))->modify('+5 days')->format('Y-m-d'));
    GarminSync::run(60, $today, 'live');
    GarminSync::run(60, $today, 'live');
    $t('Schlüssel läuft in wenigen Tagen ab: Benachrichtigung (einmal)', (int)Db::value("SELECT COUNT(*) FROM d3_notifications WHERE kind = 'garmin' AND title LIKE 'Garmin-Schlüssel läuft%'") >= 1
        && (int)Db::value("SELECT COUNT(*) FROM d3_notifications WHERE kind = 'garmin' AND title LIKE 'Garmin-Schlüssel läuft in % Tagen ab'") <= 2);

    // ---------------------------------------------------------------- Zeitlimit: Abbruch und Fortsetzen
    $st = GarminSync::state(); unset($st['pass']['woche']); $st['backoff_until'] = null; Settings::set('garmin_sync_state', $st);
    $slow = new class($m) { public function __construct(public PipeMock $m) {} public function __invoke(...$a) { usleep(40000); return ($this->m)(...$a); } };
    Garmin::$transport = $slow;
    GarminSync::run(4, $today, 'woche');
    $st = GarminSync::state();
    $t('Hosting-Zeitlimit: Lauf hört rechtzeitig auf und merkt sich die Stelle', !empty($st['pass']['woche']['cursor']));
    Garmin::$transport = $m;
    for ($i = 0; $i < 5 && !empty(GarminSync::state()['pass']['woche']['cursor']); $i++) GarminSync::run(60, $today, 'woche');
    $t('Nächster Lauf setzt fort und schließt den 90-Tage-Abgleich ab', !empty(GarminSync::state()['pass']['woche']['finished']));

    // Sperrdatei
    $hl = fopen(D3_PRIVATE . '/cache/garmin-sync.lock', 'c'); flock($hl, LOCK_EX);
    $rl = GarminSync::run(10, $today);
    flock($hl, LOCK_UN); fclose($hl);
    $t('Sperrdatei: kein zweiter Lauf gleichzeitig', str_contains($rl['message'], 'läuft bereits'));

    // ---------------------------------------------------------------- Zeitpläne
    $base = ['pass' => ['stunde' => ['finished' => '2031-06-20 10:00:00'], 'nacht' => ['finished' => '2031-06-20 03:00:00'], 'woche' => ['finished' => '2031-06-18 03:00:00']], 'history' => ['done' => true]];
    $p1 = GarminSync::plan($base, $today, new DateTimeImmutable('2031-06-20 10:30:00'));
    $p2 = GarminSync::plan($base, $today, new DateTimeImmutable('2031-06-20 11:00:00'));
    $p3 = GarminSync::plan($base, $today, new DateTimeImmutable('2031-06-21 03:00:00'));
    $p4 = GarminSync::plan($base, $today, new DateTimeImmutable('2031-06-25 03:00:00'));
    $t('Staffelung: alle 5 Min. nur „live“, stündlich 3 Tage, nachts 14 Tage, wöchentlich 90 Tage',
        $p1 === ['live'] && $p2 === ['live', 'stunde'] && in_array('nacht', $p3, true) && !in_array('woche', $p3, true) && in_array('woche', $p4, true), json_encode([$p1, $p2, $p3, $p4]));

    // ---------------------------------------------------------------- Datensätze richtig erkennen, Sommerzeit, Band-Synchronisation
    $det = ['summary' => ['activityId' => 9, 'startTimeInSeconds' => 100, 'durationInSeconds' => 600], 'samples' => [['startTimeInSeconds' => 100], ['startTimeInSeconds' => 105]], 'laps' => []];
    $t('Aktivitätsdetails = 1 Datensatz (früher wurden die Messpunkte als Datensätze gelesen)', count(Garmin::recordList($det)) === 1);
    $t('Leere Hülle {"activities": []} ist kein Datensatz (früher als Daten gespeichert)', Garmin::recordList(['activities' => [], 'nextPageToken' => null]) === []);
    $t('Hülle mit mehreren Listen: alle Datensätze gelesen', count(Garmin::recordList(['dailies' => [['a' => 1], ['a' => 2]], 'sleeps' => [['b' => 1]], 'nextPageToken' => 'x'])) === 3);
    $dst = (new DateTimeImmutable('2031-03-30 00:00', new DateTimeZone('Europe/Berlin')))->getTimestamp();
    $t('Sommerzeit: Datensatz kurz nach Mitternacht zählt zum richtigen Tag', Garmin::recordDate(['startTimeInSeconds' => $dst + 60]) === '2031-03-30' && Garmin::recordDate(['startTimeInSeconds' => $dst - 60]) === '2031-03-29');
    $t('Band zuletzt synchronisiert: aus dem neuesten Messzeitpunkt, nicht aus dem Abruf', GarminSync::newestTs(['startTimeInSeconds' => 1000, 'timeOffsetStressLevelValues' => ['0' => 1, '7200' => 2]]) === 8200);
    $s = GarminSync::state(); $s['newest_data_ts'] = time() - 4 * 3600; Settings::set('garmin_sync_state', $s);
    $b = GarminSync::bandSync();
    $t('Mehr als 3 Stunden ohne neue Daten: Hinweis „Garmin Connect öffnen“', $b['warn'] && str_contains($b['hint'], 'Garmin-Connect-App') && str_contains($b['text'], 'vor 4 Std.'), json_encode($b));

    // Gemerkte Token-Art passt nicht mehr (z. B. nach Schlüsselwechsel): andere Arten werden probiert
    $c = Garmin::config(); $c['token_style'] = 'header_api_key'; Settings::set('garmin_cfg', $c);
    Settings::set('garmin_token_enc', null); Settings::set('garmin_token_exp', null);
    $m->token = 'x';
    $t('Gemerkte Token-Art passt nicht mehr: andere Arten werden probiert, Abruf klappt', GarminSync::run(60, $today, 'live')['ok']);
    // Nicht-tägliche Datenart: fehlende Tage sind keine Lücke
    $mx = array_column(GarminStatus::matrix($today), null, 'dtype');
    $t('Trainings (nicht täglich): fehlende Tage zählen nicht als Lücke', $mx['activities']['gaps'] === [] && $mx['activities']['level'] === 'ja', $mx['activities']['status']);

    // ---------------------------------------------------------------- Diagnose-Bericht und Abweichung melden
    $diag = GarminStatus::diagnosisText()['text'];
    $t('Diagnose-Bericht: ohne Schlüssel und Token, mit Datenarten und Status', !str_contains($diag, 'gk_pipeline_test') && !str_contains($diag, 'tok') && str_contains($diag, 'Tageszusammenfassung') && str_contains($diag, 'Pulse Ox'));
    $cd = GarminStatus::compareDay('2031-06-19');
    $t('Vergleichsansicht: Werte des Tags mit Quelle', (bool)array_filter(array_merge(...array_values($cd['groups'])), fn($x) => $x['key'] === 'steps' && $x['value'] !== null));
    $rep = GarminStatus::report('2031-06-19', 'steps', 'Garmin Connect zeigt 9.120');
    $t('Abweichung melden: Fall gespeichert', (int)Db::value('SELECT COUNT(*) FROM d3_garmin_reports WHERE id = ?', [$rep['id']]) === 1);
    $ov = GarminStatus::overview();
    $t('Übersicht: Matrix, Abfragen, Abrufe pro Tag, neue Felder', count($ov['matrix']) >= 15 && count($ov['endpoints']) === 6 && $ov['requests_today'] > 0 && count($ov['fields_new']) >= 1);
} finally {
    Garmin::$transport = null; Garmin::$sleeper = null;
    Db::rollBack();
    Settings::flush();
    Metrics::reset();
    foreach (glob(D3_PRIVATE . '/uploads/garmin-fit/a-2031-*.fit') ?: [] as $f) @unlink($f);
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
