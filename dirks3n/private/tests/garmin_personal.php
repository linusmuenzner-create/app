<?php
/**
 * Update 15b: Eingebaute Beschreibung der Garmin Connect Personal API, gegen einen nachgebauten Server.
 * Aufruf: php private/tests/garmin_personal.php
 * Alles läuft in einer Transaktion und wird am Ende zurückgerollt. Kein echter Schlüssel, kein echtes Garmin.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();

final class PersonalMock
{
    public array $calls = [];
    public int $tokens = 0;
    public string $tokenShape = 'access_token';
    public const KEY = 'pk_test_0a1b2c3d4e5f60718293';

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $u = parse_url($url);
        $path = $u['path'] ?? '';
        parse_str($u['query'] ?? '', $q);
        $this->calls[] = [$method, $path, $q, $headers];
        if ($path === '/personalapitoken-service/personal-api/personal-api-key/token') {
            // So steht es in der Garmin-Doku: POST mit Kopfzeile „Authorization: ApiKey <Schlüssel>“
            if ($method !== 'POST' || !in_array('Authorization: ApiKey ' . self::KEY, $headers, true)) return [401, '{"error":"unauthorized"}', []];
            $this->tokens++;
            return [200, json_encode([$this->tokenShape => 'ptok-' . $this->tokens, 'expiresIn' => 3600]), []];
        }
        if (!in_array('Authorization: Bearer ptok-' . $this->tokens, $headers, true)) return [401, '{}', []];
        $day = fn(string $d) => (new DateTimeImmutable($d . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp() * 1000;
        if ($path === '/sleep-service/sleep/dailySleep') {
            // Die Doku nennt den Parameter nicht. Hier heißt er calendarDate (zweite Variante): „date“ wird mit 400 abgelehnt.
            if (!isset($q['calendarDate'])) return [400, '{"message":"calendarDate required"}', []];
            $d = $q['calendarDate'];
            $start = $day($d) - 2 * 3600 * 1000; // 22:00 UTC am Vorabend
            return [200, json_encode(['dailySleepDTO' => ['calendarDate' => $d, 'sleepTimeSeconds' => 27000, 'sleepStartTimestampGMT' => $start, 'sleepEndTimestampGMT' => $start + 28800 * 1000,
                'sleepScores' => ['overall' => ['value' => 81]]],
                'sleepLevels' => [['startGMT' => gmdate('Y-m-d\TH:i:s.0', intdiv($start, 1000)), 'endGMT' => gmdate('Y-m-d\TH:i:s.0', intdiv($start, 1000) + 3600), 'activityLevel' => 0.0],
                                  ['startGMT' => gmdate('Y-m-d\TH:i:s.0', intdiv($start, 1000) + 3600), 'endGMT' => gmdate('Y-m-d\TH:i:s.0', intdiv($start, 1000) + 28800), 'activityLevel' => 1.0]]]), []];
        }
        if (preg_match('~^/usersummary-service/stats/steps/daily/(\d{4}-\d{2}-\d{2})/(\d{4}-\d{2}-\d{2})$~', $path, $m)) {
            $out = [];
            for ($d = $m[1]; $d <= $m[2]; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $out[] = ['calendarDate' => $d, 'totalSteps' => 8000 + (int)substr($d, 8, 2), 'stepGoal' => 7500];
            return [200, json_encode($out), []];
        }
        if (preg_match('~^/hrv-service/hrv/(\d{4}-\d{2}-\d{2})$~', $path, $m)) {
            return [200, json_encode(['hrvSummary' => ['calendarDate' => $m[1], 'lastNightAvg' => 58, 'weeklyAvg' => 61, 'status' => 'BALANCED'], 'hrvReadings' => []]), []];
        }
        if ($path === '/activitylist-service/activities/search/activities') {
            if (!isset($q['startDate'], $q['endDate'])) return [400, '{}', []];
            if ($q['startDate'] > '2031-06-18' || $q['endDate'] < '2031-06-18') return [200, '[]', []];
            return [200, json_encode([['activityId' => 777001, 'activityName' => 'Berlin Laufen', 'startTimeGMT' => '2031-06-18 16:00:00', 'startTimeLocal' => '2031-06-18 18:00:00',
                'activityType' => ['typeKey' => 'running'], 'duration' => 1800.5, 'distance' => 5400.0, 'averageHR' => 151.0, 'calories' => 420.0]]), []];
        }
        if ($path === '/download-service/files/activity/777001') return [404, '', []];
        if ($path === '/activity-service/activity/777001') return [200, json_encode(['activityId' => 777001, 'summaryDTO' => ['startTimeGMT' => '2031-06-18T16:00:00.0', 'duration' => 1800.5, 'distance' => 5400.0]]), []];
        return [200, '[]', []];
    }
}

$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $info = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '  ok   ' : '  FEHL ') . $name . ($pass || $info === '' ? '' : "  [$info]") . PHP_EOL; };

Db::begin();
$m = new PersonalMock();
try {
    Garmin::$transport = $m; Garmin::$sleeper = fn() => null;
    foreach (['garmin_cfg', 'garmin_sync_state', 'garmin_token_enc', 'garmin_token_exp'] as $k) Settings::set($k, null);
    foreach (['d3_garmin_raw', 'd3_garmin_fetch_log', 'd3_garmin_fields'] as $tb) Db::run("DELETE FROM $tb");
    Db::run("DELETE FROM d3_health_samples WHERE source = 'garmin' AND start_at >= '2031-01-01'");
    Db::run("DELETE FROM d3_workouts WHERE start_at >= '2031-01-01'");

    // ---------------------------------------------------------------- Eingebaute Beschreibung
    $c = Garmin::config();
    $by = array_column($c['endpoints'], null, 'path');
    $t('Ohne hochgeladene Datei: eingebaute Beschreibung mit allen 25 Abfragen aus der Garmin-Seite', count($c['endpoints']) === 25 && $c['base_url'] === 'https://personal.connectapi.garmin.com', count($c['endpoints']) . ' ' . $c['base_url']);
    $t('Token-Adresse und Art genau wie in der Garmin-Doku (POST, Authorization: ApiKey)',
        $c['token_url'] === 'https://personal.connectapi.garmin.com/personalapitoken-service/personal-api/personal-api-key/token' && $c['token_style'] === 'apikey_header');
    $t('Zeitraum im Pfad ({startDate}/{endDate}) erkannt, nicht mehr als Folge-Abfrage verworfen',
        ($by['/usersummary-service/stats/steps/daily/{startDate}/{endDate}']['range']['type'] ?? '') === 'path_range' && empty($by['/usersummary-service/stats/steps/daily/{startDate}/{endDate}']['child']));
    $t('Ein Tag im Pfad ({calendarDate}) erkannt', ($by['/hrv-service/hrv/{calendarDate}']['range']['type'] ?? '') === 'path_date');
    $t('FIT-Download je Aktivität als Datei-Folge-Abfrage', ($by['/download-service/files/activity/{activityId}']['child'] ?? '') === 'activityId' && !empty($by['/download-service/files/activity/{activityId}']['binary']));
    $t('Nicht nötige Abfragen (Aktivitätsarten, Workout, Gewichtsziel) sind aus', empty($by['/activity-service/activity/activityTypes/simple']['enabled']) && empty($by['/goal-service/goal/user/effective/weightgoal/{startDate}/{endDate}']['enabled']));
    $t('Pfad mit Zeitraum wird richtig gefüllt', Garmin::fillPath('/a/{startDate}/{endDate}', ['type' => 'path_range', 'start' => 'startDate', 'end' => 'endDate'], '2031-06-01', '2031-06-07') === '/a/2031-06-01/2031-06-07');

    // ---------------------------------------------------------------- Token
    Garmin::saveKey(PersonalMock::KEY, '2031-12-31');
    $tok = Garmin::token(true);
    $tc = array_values(array_filter($m->calls, fn($x) => str_ends_with($x[1], '/token')));
    $t('Token-Tausch: genau ein POST mit „Authorization: ApiKey …“, sofort angenommen', $tok === 'ptok-1' && count($tc) === 1 && $tc[0][0] === 'POST', count($tc) . ' Versuche');
    $m->tokenShape = 'accessToken';
    $t('Token auch unter anderem Feldnamen (accessToken) erkannt', Garmin::token(true) === 'ptok-2');
    $t('Token und Schlüssel verschlüsselt gespeichert, nie im Klartext', !str_contains(json_encode(Settings::get('garmin_token_enc')), 'ptok') && !str_contains((string)Settings::get('garmin_key_enc'), PersonalMock::KEY));

    // ---------------------------------------------------------------- Abruf
    $cfg = Garmin::config();
    foreach ($cfg['endpoints'] as &$e) $e['enabled'] = in_array($e['path'], ['/sleep-service/sleep/dailySleep', '/usersummary-service/stats/steps/daily/{startDate}/{endDate}',
        '/hrv-service/hrv/{calendarDate}', '/activitylist-service/activities/search/activities', '/download-service/files/activity/{activityId}', '/activity-service/activity/{activityId}'], true);
    unset($e);
    $cfg['history_days'] = 30;
    Settings::set('garmin_cfg', $cfg);
    $r = GarminSync::run(120, '2031-06-20');
    $c2 = array_column(Garmin::config()['endpoints'], null, 'path');
    $sl = $c2['/sleep-service/sleep/dailySleep'];
    $t('Unbekannter Datums-Parameter: „date“ abgelehnt, „calendarDate“ probiert und gemerkt', ($sl['range']['name'] ?? '') === 'calendarDate' && !empty($sl['range_ok']), json_encode($sl['range']));
    $sleep = Db::one("SELECT MIN(start_at) s, MAX(end_at) e FROM d3_health_samples WHERE source = 'garmin' AND metric = 'sleep' AND DATE(end_at) = '2031-06-19'");
    $t('Schlaf aus dailySleepDTO/sleepLevels: Phasen mit richtiger Uhrzeit (Berlin)', $sleep && $sleep['s'] === '2031-06-19 00:00:00' && $sleep['e'] === '2031-06-19 08:00:00', json_encode($sleep));
    $t('Schlaf-Score aus sleepScores.overall.value', (float)Db::value("SELECT value FROM d3_health_samples WHERE source = 'garmin' AND metric = 'sleep_score' AND DATE(start_at) = '2031-06-19'") === 81.0);
    $steps = Db::all("SELECT DATE(start_at) d, value FROM d3_health_samples WHERE source = 'garmin' AND metric = 'steps' AND start_at >= '2031-06-14' ORDER BY d");
    $t('Schritte über Zeitraum im Pfad: jeder Tag einzeln mit eigenem Wert', count($steps) === 7 && (int)$steps[0]['value'] === 8014, json_encode($steps));
    $t('HRV aus hrvSummary.lastNightAvg', (float)Db::value("SELECT value FROM d3_health_samples WHERE source = 'garmin' AND metric = 'hrv' AND DATE(start_at) = '2031-06-20'") === 58.0);
    $w = Db::one("SELECT * FROM d3_workouts WHERE source = 'garmin' AND start_at = '2031-06-18 18:00:00'");
    $t('Lauf aus der Aktivitätsliste: Start (GMT → Berlin), 30 min, 5,4 km, Puls 151', $w && abs((float)$w['duration_min'] - 30.0) < 0.1 && abs((float)$w['distance_km'] - 5.4) < 0.01 && (int)$w['avg_hr'] === 151, json_encode($w));
    $t('Folge-Abfragen für die Aktivität (Details und Datei) angefragt', (bool)array_filter($m->calls, fn($x) => $x[1] === '/download-service/files/activity/777001') && (bool)array_filter($m->calls, fn($x) => $x[1] === '/activity-service/activity/777001'));
    $t('Rohdaten unverändert gespeichert (Original-Feldnamen)', (bool)Db::value("SELECT 1 FROM d3_garmin_raw WHERE endpoint = '/sleep-service/sleep/dailySleep' AND json LIKE '%dailySleepDTO%' AND json NOT LIKE '%sleepLevelsMap%'"));
    $t('Kein Schlüssel und kein Token im Abruf-Protokoll', !Db::value("SELECT 1 FROM d3_garmin_fetch_log WHERE error LIKE ? OR error LIKE '%ptok-%'", ['%' . PersonalMock::KEY . '%']));

    // ---------------------------------------------------------------- Kleinteile
    $zipFile = tempnam(sys_get_temp_dir(), 'z');
    $z = new ZipArchive(); $z->open($zipFile, ZipArchive::OVERWRITE); $z->addFromString('777001_ACTIVITY.fit', 'FITBYTES'); $z->close();
    $t('FIT aus ZIP ausgepackt (Garmin Connect liefert die Datei gezippt)', GarminSync::unzipFit((string)file_get_contents($zipFile)) === 'FITBYTES');
    @unlink($zipFile);
    $t('Gewicht in Gramm aus latestWeight übernommen', (GarminSync::normalize('weight', ['summaryDate' => '2031-06-01', 'latestWeight' => ['weight' => 72500.0, 'bodyFat' => 14.2]])['weightInGrams'] ?? null) === 72500.0);
    $bb = GarminSync::normalize('body_battery', ['date' => '2031-06-01', 'bodyBatteryValuesArray' => [[1938204000000, 40], [1938207600000, 62]]]);
    $t('Body Battery: letzter Stand aus dem Tagesverlauf, Verlauf als Zeitreihe', ($bb['bodyBatteryMostRecentValue'] ?? null) === 62.0 && ($bb['timeOffsetBodyBatteryValues'][3600] ?? null) === 62.0);
} catch (Throwable $e) {
    $t('Unerwarteter Fehler', false, get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    Garmin::$transport = null; Garmin::$sleeper = null;
    Db::rollBack();
    Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
