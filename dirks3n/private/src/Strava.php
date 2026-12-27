<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 4: Strava direkt anbinden (offizielles OAuth 2.0, nur Lesen).
 * - Client-ID und Client-Secret deiner eigenen Strava-API-App: in private/config.php ('strava' => [...]) oder in der App
 *   (das Secret wird verschlüsselt gespeichert, der Schlüssel liegt außerhalb des Webverzeichnisses). Nie im Browser.
 * - Tokens verschlüsselt in d3_oauth_tokens (provider 'strava'), automatische Erneuerung.
 * - Abruf: Aktivitäten (neu und rückwärts), für Läufe ohne Garmin-Gegenstück auch Sekundenwerte (Streams).
 * - Grenzen von Strava: 100 Abrufe je 15 Minuten, 1000 am Tag (Standard-App). Die App bleibt deutlich darunter.
 * - Zusammenführen übernimmt Laeufe::autoMerge (Garmin hat Vorrang für Puls, Tempo, Kadenz).
 */
final class Strava
{
    public const AUTH_URL = 'https://www.strava.com/oauth/authorize';
    public const TOKEN_URL = 'https://www.strava.com/oauth/token';
    public const API = 'https://www.strava.com/api/v3';
    public const SCOPE = 'read,activity:read_all';
    public const DAILY_LIMIT = 600;   // eigene Obergrenze, unter Stravas 1000
    public const STREAM_KEYS = 'time,heartrate,velocity_smooth,distance,altitude,cadence,latlng,temp';

    /** Test-Haken wie bei Garmin: fn(method, url, headers, body) => [status, body, headers] */
    public static $transport = null;

    // ================================================================== Einrichtung
    public static function clientId(): string
    {
        return (string)((cfg('strava')['client_id'] ?? '') ?: Settings::get('strava_client_id', ''));
    }

    private static function clientSecret(): string
    {
        $c = (string)(cfg('strava')['client_secret'] ?? '');
        if ($c !== '') return $c;
        $enc = (string)Settings::get('strava_secret_enc', '');
        return $enc !== '' ? (string)Crypto::decrypt($enc) : '';
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function saveApp(string $clientId, string $secret): array
    {
        $clientId = trim($clientId); $secret = trim($secret);
        if (!preg_match('/^\d{3,12}$/', $clientId)) throw new InvalidArgumentException('Die Client-ID besteht bei Strava nur aus Ziffern.');
        Settings::set('strava_client_id', $clientId);
        if ($secret !== '') {
            if (!preg_match('/^[0-9a-f]{40}$/i', $secret)) throw new InvalidArgumentException('Das Client-Secret ist bei Strava 40 Zeichen lang (Ziffern und a bis f).');
            Settings::set('strava_secret_enc', Crypto::encrypt($secret));
        }
        return self::status();
    }

    public static function redirectUri(): string
    {
        return rtrim((string)cfg('base_url'), '/') . '/strava-callback.php';
    }

    public static function authorizationUrl(): string
    {
        Db::run('DELETE FROM d3_oauth_states WHERE created_at < ?', [now()->modify('-10 minutes')->format('Y-m-d H:i:s')]);
        $state = bin2hex(random_bytes(32));
        Db::run('INSERT INTO d3_oauth_states (state, code_verifier, created_at) VALUES (?,?,?)', [$state, 'strava', now()->format('Y-m-d H:i:s')]);
        return self::AUTH_URL . '?' . http_build_query(['client_id' => self::clientId(), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'approval_prompt' => 'auto', 'scope' => self::SCOPE, 'state' => $state]);
    }

    public static function handleCallback(string $state, string $code, string $scope = ''): void
    {
        $row = Db::one('SELECT code_verifier, created_at FROM d3_oauth_states WHERE state = ?', [$state]);
        Db::run('DELETE FROM d3_oauth_states WHERE state = ?', [$state]);
        if (!$row || $row['code_verifier'] !== 'strava' || strtotime($row['created_at']) < time() - 600) throw new RuntimeException('Der Anmeldevorgang ist abgelaufen oder ungültig. Bitte in dirks3n erneut auf „Mit Strava verbinden“ tippen.');
        if ($scope !== '' && !str_contains($scope, 'activity:read')) throw new RuntimeException('Strava hat den Zugriff auf Aktivitäten nicht erlaubt. Bitte erneut verbinden und das Häkchen bei den Aktivitäten setzen.');
        $tok = self::tokenRequest(['grant_type' => 'authorization_code', 'code' => $code]);
        self::store($tok);
        Settings::set('strava_sync', ['after' => null, 'before' => null, 'history_done' => false]);
    }

    private static function store(array $tok): void
    {
        $expires = date('Y-m-d H:i:s', (int)($tok['expires_at'] ?? (time() + (int)($tok['expires_in'] ?? 21600))) - 60);
        Db::run("INSERT INTO d3_oauth_tokens (provider, access_token, refresh_token, expires_at, scopes, account_id, status, last_error, connected_at)
                 VALUES ('strava', ?, ?, ?, ?, ?, 'connected', '', NOW())
                 ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), refresh_token = COALESCE(VALUES(refresh_token), refresh_token), expires_at = VALUES(expires_at),
                   account_id = IF(VALUES(account_id) = '', account_id, VALUES(account_id)), status = 'connected', last_error = ''",
            [Crypto::encrypt((string)$tok['access_token']), !empty($tok['refresh_token']) ? Crypto::encrypt((string)$tok['refresh_token']) : null, $expires, self::SCOPE, (string)($tok['athlete']['id'] ?? '')]);
    }

    public static function isConnected(): bool
    {
        return (bool)Db::value("SELECT 1 FROM d3_oauth_tokens WHERE provider = 'strava' AND status = 'connected'");
    }

    public static function disconnect(): void
    {
        Db::run("DELETE FROM d3_oauth_tokens WHERE provider = 'strava'");
        Settings::set('strava_sync', null);
    }

    public static function status(): array
    {
        $t = Db::one("SELECT status, last_error, connected_at, expires_at FROM d3_oauth_tokens WHERE provider = 'strava'");
        $st = (array)Settings::get('strava_sync', []);
        return ['configured' => self::configured(), 'client_id' => self::clientId(), 'secret_set' => self::clientSecret() !== '', 'from_config' => !empty(cfg('strava')['client_id']),
            'connected' => (bool)$t && $t['status'] === 'connected', 'status' => $t['status'] ?? null, 'last_error' => $t['last_error'] ?? '', 'connected_at' => $t['connected_at'] ?? null,
            'redirect_uri' => self::redirectUri(), 'callback_domain' => parse_url(self::redirectUri(), PHP_URL_HOST) ?: '', 'last_sync' => $st['last'] ?? null, 'history_done' => !empty($st['history_done']),
            'oldest' => $st['oldest'] ?? null, 'activities' => Aggregator::hasTable('d3_strava_activities') ? (int)Db::value('SELECT COUNT(*) FROM d3_strava_activities') : 0,
            'requests_today' => self::requestsToday()];
    }

    // ================================================================== HTTP
    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        if (self::$transport) return (self::$transport)($method, $url, $headers, $body);
        $ch = curl_init($url);
        $rh = [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$rh) { $p = explode(':', $h, 2); if (count($p) === 2) $rh[strtolower(trim($p[0]))] = trim($p[1]); return strlen($h); }]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return [$raw === false ? 0 : $st, (string)$raw, $rh];
    }

    private static function tokenRequest(array $fields): array
    {
        [$st, $body] = self::http('POST', self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query($fields + ['client_id' => self::clientId(), 'client_secret' => self::clientSecret()]));
        $j = json_decode($body, true) ?: [];
        if ($st !== 200 || empty($j['access_token'])) {
            $msg = $st === 400 || $st === 401 ? 'Strava hat die Anmeldung abgelehnt (HTTP ' . $st . '). Bitte neu verbinden.' : 'Strava nicht erreichbar (HTTP ' . $st . ').';
            if ($st === 400 || $st === 401) Db::run("UPDATE d3_oauth_tokens SET status = 'reauth', last_error = ? WHERE provider = 'strava'", [$msg]);
            throw new RuntimeException($msg);
        }
        return $j;
    }

    public static function accessToken(): string
    {
        $t = Db::one("SELECT access_token, refresh_token, expires_at, status FROM d3_oauth_tokens WHERE provider = 'strava'");
        if (!$t || $t['status'] !== 'connected') throw new RuntimeException('Strava ist nicht verbunden.');
        if (strtotime((string)$t['expires_at']) > time() + 60) return (string)Crypto::decrypt((string)$t['access_token']);
        $tok = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => (string)Crypto::decrypt((string)$t['refresh_token'])]);
        self::store($tok);
        return (string)$tok['access_token'];
    }

    /** GET mit Wiederholung bei 429/5xx, Zähler pro Tag */
    public static function get(string $path, array $query = []): array
    {
        $url = self::API . $path . ($query ? '?' . http_build_query($query) : '');
        $tok = self::accessToken();
        for ($i = 0; $i < 3; $i++) {
            [$st, $body, $h] = self::http('GET', $url, ['Authorization: Bearer ' . $tok, 'Accept: application/json'], null);
            self::count();
            if ($st === 401 && $i === 0) { Db::run("UPDATE d3_oauth_tokens SET expires_at = NOW() WHERE provider = 'strava'"); $tok = self::accessToken(); continue; }
            if ($st === 429 || $st >= 500 || $st === 0) { if ($st === 429) break; continue; }
            break;
        }
        return ['status' => $st, 'json' => json_decode($body, true), 'headers' => $h ?? []];
    }

    private static function count(): void
    {
        $k = 'strava_req_' . today();
        Settings::set($k, (int)Settings::get($k, 0) + 1);
        Settings::set('strava_req_' . Kern::addDays(today(), -2), null);
    }

    public static function requestsToday(): int
    {
        return (int)Settings::get('strava_req_' . today(), 0);
    }

    // ================================================================== Abruf
    public const SPORT = ['Run' => 'Laufen', 'TrailRun' => 'Trailrun', 'VirtualRun' => 'Laufband', 'Walk' => 'Gehen', 'Hike' => 'Wandern', 'Ride' => 'Radfahren', 'VirtualRide' => 'Indoor-Rad',
        'EBikeRide' => 'E-Bike', 'WeightTraining' => 'Krafttraining', 'Workout' => 'Training', 'Yoga' => 'Yoga', 'Soccer' => 'Fußball', 'Swim' => 'Schwimmen', 'Crossfit' => 'Crossfit'];

    /**
     * Neue Aktivitäten holen (seit der letzten), danach rückwärts bis 2 Jahre. Höchstens $maxRequests Abrufe pro Lauf.
     */
    public static function sync(int $maxRequests = 8): array
    {
        if (!self::configured() || !self::isConnected()) return ['ok' => false, 'message' => 'Strava ist nicht verbunden.', 'saved' => 0];
        if (self::requestsToday() >= self::DAILY_LIMIT) return ['ok' => true, 'message' => 'Tagesgrenze für Strava-Abrufe erreicht, morgen geht es weiter.', 'saved' => 0];
        $st = (array)Settings::get('strava_sync', []) + ['after' => null, 'before' => null, 'history_done' => false];
        $saved = 0; $req = 0; $msg = '';
        try {
            // 1. Neue Aktivitäten
            $after = $st['after'] ? (int)$st['after'] - 3 * 86400 : time() - 30 * 86400;   // 3 Tage Überlappung für Nachträge
            for ($page = 1; $page <= 5 && $req < $maxRequests; $page++) {
                $r = self::get('/athlete/activities', ['after' => $after, 'per_page' => 100, 'page' => $page]); $req++;
                if ($r['status'] !== 200) { $msg = self::err($r['status']); break; }
                $list = (array)$r['json'];
                foreach ($list as $a) { $saved += self::storeActivity($a); $st['after'] = max((int)$st['after'], strtotime((string)$a['start_date'])); }
                if (count($list) < 100) break;
            }
            $st['oldest'] ??= $list ? substr((string)end($list)['start_date_local'], 0, 10) : null;
            // 2. Rückwärts (Verlauf)
            if (!$st['history_done'] && $req < $maxRequests && $msg === '') {
                $before = $st['before'] ?: time() - 30 * 86400;
                $r = self::get('/athlete/activities', ['before' => $before, 'per_page' => 100, 'page' => 1]); $req++;
                if ($r['status'] === 200) {
                    $list = (array)$r['json'];
                    foreach ($list as $a) { $saved += self::storeActivity($a); $before = min($before, strtotime((string)$a['start_date'])); }
                    $st['before'] = $before; $st['oldest'] = date('Y-m-d', $before);
                    if (count($list) < 100 || $before < time() - 730 * 86400) $st['history_done'] = true;
                } else $msg = self::err($r['status']);
            }
            // 3. Sekundenwerte für Läufe ohne Garmin-Gegenstück
            Laeufe::autoMerge(Kern::addDays(today(), -60));
            foreach (Db::all("SELECT s.strava_id, s.workout_id FROM d3_strava_activities s JOIN d3_workouts w ON w.id = s.workout_id
                              LEFT JOIN d3_workout_overrides o ON o.workout_id = w.id
                              WHERE s.streams = 0 AND s.is_run = 1 AND w.source = 'strava' AND o.merged_into IS NULL ORDER BY w.start_at DESC LIMIT 10") as $x) {
                if ($req >= $maxRequests) break;
                $r = self::get('/activities/' . $x['strava_id'] . '/streams', ['keys' => self::STREAM_KEYS, 'key_by_type' => 'true']); $req++;
                if ($r['status'] === 200) { self::storeStreams((int)$x['workout_id'], (array)$r['json']); Db::run('UPDATE d3_strava_activities SET streams = 1 WHERE strava_id = ?', [$x['strava_id']]); }
                elseif ($r['status'] === 404) Db::run('UPDATE d3_strava_activities SET streams = 2 WHERE strava_id = ?', [$x['strava_id']]);
                else break;
            }
        } catch (Throwable $e) {
            $msg = $e->getMessage();
        }
        $st['last'] = now()->format('Y-m-d H:i:s');
        Settings::set('strava_sync', $st);
        if ($msg !== '') Db::run("UPDATE d3_oauth_tokens SET last_error = ? WHERE provider = 'strava'", [mb_substr($msg, 0, 400)]);
        return ['ok' => $msg === '', 'message' => $msg ?: "$saved Aktivitäten von Strava gespeichert.", 'saved' => $saved, 'requests' => $req];
    }

    private static function err(int $st): string
    {
        return match (true) {
            $st === 401 => 'Strava: Anmeldung abgelaufen. Bitte neu verbinden.',
            $st === 403 => 'Strava: Kein Zugriff (Berechtigung fehlt).',
            $st === 429 => 'Strava: Zu viele Abrufe. Es geht in 15 Minuten weiter.',
            $st >= 500 || $st === 0 => 'Strava ist gerade nicht erreichbar.',
            default => "Strava antwortet mit HTTP $st.",
        };
    }

    /** Eine Strava-Aktivität speichern: Rohdaten in d3_strava_activities, Training in d3_workouts (Quelle „strava“) */
    public static function storeActivity(array $a): int
    {
        $id = (string)($a['id'] ?? '');
        if ($id === '' || empty($a['start_date'])) return 0;
        $type = (string)($a['sport_type'] ?? $a['type'] ?? 'Workout');
        $isRun = in_array($type, ['Run', 'TrailRun', 'VirtualRun'], true);
        $start = (new DateTimeImmutable((string)$a['start_date']))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $dur = (float)($a['elapsed_time'] ?? $a['moving_time'] ?? 0) / 60;
        $w = ['activity' => self::SPORT[$type] ?? $type, 'start' => $start->format('Y-m-d H:i:s'), 'end' => $start->modify('+' . (int)round($dur * 60) . ' seconds')->format('Y-m-d H:i:s'),
            'duration_min' => round($dur, 1), 'distance_km' => isset($a['distance']) ? round((float)$a['distance'] / 1000, 3) : null, 'avg_hr' => $a['average_heartrate'] ?? null,
            'energy_kcal' => $a['calories'] ?? (isset($a['kilojoules']) ? round((float)$a['kilojoules'] * 0.239) : null), 'type' => $isRun ? 'running' : strtolower($type),
            'details' => ['strava' => ['id' => $id, 'name' => mb_substr((string)($a['name'] ?? ''), 0, 120), 'moving_min' => round((float)($a['moving_time'] ?? 0) / 60, 1),
                'elev_gain' => $a['total_elevation_gain'] ?? null, 'max_hr' => $a['max_heartrate'] ?? null, 'avg_cadence' => $a['average_cadence'] ?? null, 'avg_temp' => $a['average_temp'] ?? null,
                'kudos' => $a['kudos_count'] ?? null, 'achievements' => $a['achievement_count'] ?? null, 'suffer' => $a['suffer_score'] ?? null, 'polyline' => $a['map']['summary_polyline'] ?? null]]];
        $existing = Db::one('SELECT workout_id FROM d3_strava_activities WHERE strava_id = ?', [$id]);
        $wid = null;
        if ($existing && $existing['workout_id'] && Db::value('SELECT id FROM d3_workouts WHERE id = ?', [$existing['workout_id']])) {
            $wid = (int)$existing['workout_id'];
            if (Db::value('SELECT source FROM d3_workouts WHERE id = ?', [$wid]) === 'strava')
                Db::run('UPDATE d3_workouts SET duration_min = ?, distance_km = ?, avg_hr = ?, details_json = ? WHERE id = ?', [$w['duration_min'], $w['distance_km'], $w['avg_hr'], json_encode($w['details'], JSON_UNESCAPED_UNICODE), $wid]);
        } else {
            // gleiche Startzeit und Art schon da (z. B. von Garmin): kein zweiter Eintrag, nur verknüpfen
            $same = Db::value('SELECT id FROM d3_workouts WHERE start_at = ? AND activity = ?', [$w['start'], mb_substr($w['activity'], 0, 80)]);
            if ($same) $wid = (int)$same;
            else { GarminSync::storeWorkouts([$w], 'strava'); $wid = (int)Db::value("SELECT id FROM d3_workouts WHERE source = 'strava' AND start_at = ? AND activity = ?", [$w['start'], mb_substr($w['activity'], 0, 80)]); }
        }
        Db::run('INSERT INTO d3_strava_activities (strava_id, workout_id, sport, start_at, is_run, json) VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE workout_id = VALUES(workout_id), sport = VALUES(sport), start_at = VALUES(start_at), json = VALUES(json)',
            [$id, $wid, $type, $w['start'], $isRun ? 1 : 0, json_encode($a, JSON_UNESCAPED_UNICODE)]);
        return 1;
    }

    /** Strava-Streams in Sekundenwerte umsetzen */
    public static function storeStreams(int $workoutId, array $s): int
    {
        $t = $s['time']['data'] ?? [];
        if (!$t) return 0;
        $rows = [];
        foreach ($t as $i => $sec) {
            $ll = $s['latlng']['data'][$i] ?? null;
            $rows[] = ['t' => (int)$sec, 'hr' => $s['heartrate']['data'][$i] ?? null, 'speed' => $s['velocity_smooth']['data'][$i] ?? null, 'dist' => $s['distance']['data'][$i] ?? null,
                'elev' => $s['altitude']['data'][$i] ?? null, 'cad' => isset($s['cadence']['data'][$i]) ? (int)$s['cadence']['data'][$i] : null, 'temp' => $s['temp']['data'][$i] ?? null,
                'lat' => $ll[0] ?? null, 'lon' => $ll[1] ?? null, 'power' => null];
        }
        return Laeufe::storeSamples($workoutId, $rows);
    }
}
