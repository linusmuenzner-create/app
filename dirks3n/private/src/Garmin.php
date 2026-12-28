<?php
declare(strict_types=1);

/**
 * Garmin Personal API (Update 13, Etappe A0 und A3).
 *
 * Ehrlich vorweg: Die genaue Form der Garmin-Schnittstelle (Token-Adresse, Endpunkte, Parameter, Limits) konnte beim Bauen
 * nicht nachgelesen werden. Deshalb ist hier NICHTS davon fest eingebaut. Die App liest die offizielle Beschreibung
 * (Swagger/OpenAPI-Datei aus der Garmin-Doku) ein und baut daraus die Liste der Abfragen. Den Token-Tausch probiert sie
 * in den gängigen OAuth2-Formen und merkt sich die, die Garmin annimmt. Kein Garmin-Passwort, nirgends.
 *
 * Sicherheit: API-Schlüssel und Zugriffstoken liegen nur verschlüsselt in der DB (Crypto, Schlüssel in config.php außerhalb
 * des Webroots), werden nie geloggt, nie an den Browser gegeben (nur maskiert: „••••••3f9a“).
 */
final class Garmin
{
    /** Formen des Token-Tauschs, die nacheinander probiert werden (die erste, die ein access_token liefert, wird gemerkt) */
    public const TOKEN_STYLES = [
        'apikey_header'           => 'Kopfzeile: Authorization: ApiKey Schlüssel (so steht es in der Garmin-Doku)',
        'form_client_credentials' => 'Formular: grant_type=client_credentials, Schlüssel als client_secret',
        'form_api_key'            => 'Formular: grant_type=api_key, Schlüssel als api_key',
        'json_api_key'            => 'JSON: {"apiKey": Schlüssel}',
        'bearer_key'              => 'Kopfzeile: Authorization: Bearer Schlüssel',
        'header_api_key'          => 'Kopfzeile: X-API-Key: Schlüssel',
    ];

    /** Datentypen, nach denen die Verfügbarkeits-Tabelle fragt → Stichwörter in Endpunkt-Namen und Feldnamen */
    public const CATEGORIES = [
        'daily'        => ['Tageszusammenfassung (Schritte, Kalorien, aktive Minuten)', ['dail', 'summar', 'steps', 'activeKilocalories', 'intensityDuration', 'moderateIntensity']],
        'sleep'        => ['Schlaf (Dauer, Phasen, Score)', ['sleep', 'deepSleep', 'remSleep', 'lightSleep', 'sleepScore']],
        'hrv'          => ['HRV (Herzfrequenzvariabilität)', ['hrv', 'heartRateVariab', 'lastNightAvg', 'weeklyAvg']],
        'resting_hr'   => ['Ruhepuls', ['restingHeartRate', 'restingHr', 'resting_heart']],
        'stress'       => ['Stress', ['stress']],
        'body_battery' => ['Body Battery', ['bodyBattery', 'body_battery', 'bodybattery']],
        'spo2'         => ['Blutsauerstoff (SpO2)', ['spo2', 'pulseOx', 'oxygen']],
        'respiration'  => ['Atemfrequenz', ['respiration', 'breath']],
        'skin_temp'    => ['Hauttemperatur', ['skinTemp', 'temperature']],
        'weight'       => ['Gewicht / Körperfett', ['weight', 'bodyComp', 'bodyFat', 'bmi']],
        'vo2max'       => ['VO2max', ['vo2', 'VO2']],
        'fitness_age'  => ['Fitness-Alter', ['fitnessAge', 'fitness_age']],
        'readiness'    => ['Trainingsbereitschaft (Training Readiness)', ['readiness']],
        'activities'   => ['Aktivitäten (Trainings)', ['activit', 'activityType', 'durationInSeconds']],
        'fit_files'    => ['Aktivitäten als FIT-Datei', ['fit', 'file']],
        // Update 14: weitere Datenarten der Wunschliste (werden nur genutzt, wenn Garmin sie liefert)
        'epochs'          => ['15-Minuten-Abschnitte (Schritte, Puls)', ['epoch']],
        'training_status' => ['Trainingszustand (Training Status)', ['trainingStatus', 'training-status', 'training_status']],
        'lactate'         => ['Laktatschwelle', ['lactate']],
        'race'            => ['Renn-Prognosen', ['racePredict', 'race-predict', 'race_predict', 'racePrediction']],
        'hydration'       => ['Trinkmenge (Hydration)', ['hydration']],
        'cycle'           => ['Zyklusdaten', ['menstrual', 'womenHealth', 'womens-health', 'cycleTracking']],
        'device'          => ['Gerät (Akku, Tragezeit)', ['device']],
    ];

    /** Zum Testen austauschbar: Warten zwischen Wiederholungen (Sekunden → nichts) */
    public static $sleeper = null;
    /** Zum Testen austauschbar: eigener HTTP-Aufruf (method, url, headers, body) → [status, body, headers] */
    public static $transport = null;

    // ------------------------------------------------------------------ Einstellungen
    /** Eingebaute Beschreibung der Garmin Connect Personal API (aus der Garmin-Entwicklerseite abgeschrieben). In Tests abschaltbar. */
    public const BUILTIN_SPEC = D3_PRIVATE . '/data/garmin-personal-api.json';
    public static bool $useBuiltin = true;

    public static function config(): array
    {
        $c = array_merge(['token_url' => '', 'base_url' => '', 'endpoints' => [], 'token_style' => '', 'spec_name' => '', 'spec_at' => null,
            'interval_day_min' => 5, 'interval_night_min' => 30, 'history_days' => 730], (array)Settings::get('garmin_cfg', []));
        // Update 15b: Ohne hochgeladene Beschreibung gilt die eingebaute. Keine Datei mehr nötig.
        if (!$c['endpoints'] && self::$useBuiltin && is_file(self::BUILTIN_SPEC)) {
            $p = self::parseSpec((string)file_get_contents(self::BUILTIN_SPEC));
            $c['base_url'] = $c['base_url'] ?: $p['base'];
            $c['token_url'] = $c['token_url'] ?: $p['token_url'];
            $c['token_style'] = $c['token_style'] ?: $p['token_style'];
            $c['endpoints'] = $p['endpoints'];
            $c['spec_name'] = 'eingebaut: Garmin Connect Personal API';
            $c['spec_at'] = date('Y-m-d', (int)filemtime(self::BUILTIN_SPEC));
        }
        return $c;
    }

    public static function saveConfig(array $in): array
    {
        $c = self::config();
        foreach (['token_url', 'base_url'] as $k) {
            if (!array_key_exists($k, $in)) continue;
            $u = trim((string)$in[$k]);
            if ($u !== '' && !preg_match('~^https://[a-z0-9.-]+(:\d+)?(/[^\s]*)?$~i', $u)) throw new InvalidArgumentException('Bitte eine vollständige https://-Adresse eintragen.');
            $c[$k] = rtrim($u, '/');
        }
        foreach (['interval_day_min' => [5, 240], 'interval_night_min' => [15, 720]] as $k => [$lo, $hi]) {
            if (isset($in[$k])) $c[$k] = max($lo, min($hi, (int)$in[$k]));
        }
        Settings::set('garmin_cfg', $c);
        return $c;
    }

    /** Ein maskierter Blick auf den Schlüssel (nie der Klartext) */
    public static function keyStatus(): array
    {
        $enc = (string)Settings::get('garmin_key_enc', '');
        $exp = Settings::get('garmin_key_expires');
        $days = $exp ? (int)floor((strtotime($exp . ' 23:59:59') - time()) / 86400) : null;
        return [
            'has_key' => $enc !== '',
            'masked' => $enc !== '' ? '••••••' . (string)Settings::get('garmin_key_tail', '') : '',
            'expires' => $exp,
            'days_left' => $days,
            'warn' => $days === null ? null : ($days < 0 ? 'abgelaufen' : ($days <= 3 ? 'rot' : ($days <= 14 ? 'gelb' : null))),
            'saved_at' => Settings::get('garmin_key_saved'),
            'length' => $enc !== '' ? (int)Settings::get('garmin_key_len', 0) ?: null : null,
            'last_error' => Settings::get('garmin_last_error'),
        ];
    }

    /**
     * Schlüssel vor dem Speichern und vor dem Senden bereinigen: „ApiKey “/„Bearer “ davor, Anführungszeichen, Leerzeichen,
     * Zeilenumbrüche, Tabs, geschützte Leerzeichen und unsichtbare Zeichen (Zero-Width, Steuerzeichen) entfernen.
     * @return array{key:string, removed:string[]}
     */
    public static function cleanKey(string $raw): array
    {
        $removed = [];
        $k = $raw;
        if (preg_match('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', $k)) $removed[] = 'unsichtbare Zeichen';
        if (preg_match('/[\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', $k)) $removed[] = 'geschützte Leerzeichen';
        if (preg_match('/[\r\n]/', $k)) $removed[] = 'Zeilenumbrüche';
        if (preg_match('/[ \t]/', trim($k))) $removed[] = 'Leerzeichen';
        // alle Leer- und Steuerzeichen (Unicode) weg; ohne /u-fähige Eingabe nur ASCII
        $clean = @preg_replace('/[\p{Z}\p{C}\s]+/u', '', $k);
        $k = $clean === null ? preg_replace('/\s+/', '', $k) : $clean;
        $k2 = preg_replace('/^(Authorization:)?(ApiKey|Bearer)[:=]?/i', '', $k);
        if ($k2 !== $k) { $removed[] = 'das Wort „ApiKey“ davor'; $k = $k2; }
        $k2 = trim($k, "\"'`\u{201C}\u{201D}\u{201E}\u{2018}\u{2019}\u{00AB}\u{00BB}<>");
        if ($k2 !== $k) { $removed[] = 'Anführungszeichen'; $k = $k2; }
        return ['key' => $k, 'removed' => array_values(array_unique($removed))];
    }

    /** Länge und Form prüfen, bevor etwas gesendet wird (nichts erfunden: Garmin nennt keine feste Länge) */
    public static function keyShape(string $key): array
    {
        $len = strlen($key);
        $problems = [];
        if ($len === 0) $problems[] = 'Der Schlüssel ist leer.';
        elseif ($len < 20) $problems[] = "Der Schlüssel ist nur $len Zeichen lang. Er sieht abgeschnitten aus.";
        if (preg_match('/[^\x21-\x7E]/', $key)) $problems[] = 'Der Schlüssel enthält Zeichen, die in einem Schlüssel nicht vorkommen (z. B. Umlaute oder Sonderzeichen vom Kopieren).';
        if (preg_match('/(\.\.\.|…)$/u', $key)) $problems[] = 'Der Schlüssel endet mit „…“. Er wurde beim Kopieren gekürzt angezeigt.';
        if ($len > 4096) $problems[] = 'Der Schlüssel ist ungewöhnlich lang. Vielleicht wurde mehr als nur der Schlüssel kopiert.';
        return ['ok' => !$problems, 'length' => $len, 'problems' => $problems];
    }

    public static function saveKey(?string $key, ?string $expires): array
    {
        $note = [];
        if ($key !== null && trim($key) !== '') {
            $c = self::cleanKey($key);
            $key = $c['key'];
            $shape = self::keyShape($key);
            if (!$shape['ok']) throw new InvalidArgumentException(implode(' ', $shape['problems']) . ' Bitte in Garmin Connect einen neuen Schlüssel erstellen und komplett kopieren.');
            if (!Crypto::configured()) throw new RuntimeException('Verschlüsselung nicht eingerichtet: in config.php fehlt encryption_key.');
            $enc = Crypto::encrypt($key);
            Settings::set('garmin_key_enc', $enc);
            // Rundweg: gespeichert = eingegeben (Spalte zu kurz, doppelt kodiert usw. würde hier auffallen)
            Settings::flush();
            if (Crypto::decrypt((string)Settings::get('garmin_key_enc', '')) !== $key) {
                Settings::set('garmin_key_enc', null);
                throw new RuntimeException('Der Schlüssel wurde beim Speichern verändert. Bitte melde das, damit ich es reparieren kann.');
            }
            Settings::set('garmin_key_tail', substr($key, -4));
            Settings::set('garmin_key_len', strlen($key));
            Settings::set('garmin_key_saved', now()->format('Y-m-d H:i'));
            Settings::set('garmin_token_enc', null);   // altes Token passt nicht mehr
            Settings::set('garmin_token_exp', null);
            Settings::set('garmin_last_error', null);
            $note = $c['removed'];
        }
        if ($expires !== null) {
            if ($expires !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) throw new InvalidArgumentException('Ablaufdatum bitte als Datum.');
            Settings::set('garmin_key_expires', $expires ?: null);
        }
        return self::keyStatus() + ['cleaned' => $note];
    }

    public static function deleteKey(): void
    {
        foreach (['garmin_key_enc', 'garmin_key_tail', 'garmin_key_len', 'garmin_key_saved', 'garmin_token_enc', 'garmin_token_exp', 'garmin_key_expires', 'garmin_last_error'] as $k) Settings::set($k, null);
    }

    private static function key(): ?string
    {
        $enc = (string)Settings::get('garmin_key_enc', '');
        return $enc === '' ? null : Crypto::decrypt($enc);
    }

    // ------------------------------------------------------------------ Swagger / OpenAPI einlesen
    /**
     * Baut aus der offiziellen API-Beschreibung die Abfrage-Liste. Nimmt nur GET-Abfragen ohne Pfad-Platzhalter
     * (außer Datum), erkennt Datums-Parameter und legt nichts an, was die Datei nicht beschreibt.
     */
    public static function importSpec(string $json, string $name = 'openapi.json'): array
    {
        $p = self::parseSpec($json);
        $c = self::config();
        $c['base_url'] = $p['base'] !== '' ? $p['base'] : $c['base_url'];
        $c['token_url'] = $p['token_url'] !== '' ? $p['token_url'] : $c['token_url'];
        if ($p['token_style'] !== '') $c['token_style'] = $p['token_style'];
        $c['endpoints'] = $p['endpoints'];
        $c['spec_name'] = mb_substr($name, 0, 120);
        $c['spec_at'] = now()->format('Y-m-d H:i');
        Settings::set('garmin_cfg', $c);
        return ['endpoints' => count($p['endpoints']), 'base_url' => $c['base_url'], 'token_url' => $c['token_url'],
            'missing' => array_values(array_filter([$c['base_url'] === '' ? 'Basis-Adresse' : null, $c['token_url'] === '' ? 'Token-Adresse' : null]))];
    }

    /** Beschreibung lesen, ohne etwas zu speichern. @return array{base:string, token_url:string, token_style:string, endpoints:array} */
    public static function parseSpec(string $json): array
    {
        $s = json_decode($json, true);
        if (!is_array($s) || (!isset($s['paths']) || !is_array($s['paths']))) throw new InvalidArgumentException('Das ist keine Swagger-/OpenAPI-Beschreibung (es fehlt "paths").');
        $base = '';
        if (!empty($s['servers'][0]['url'])) $base = (string)$s['servers'][0]['url'];
        elseif (!empty($s['host'])) $base = 'https://' . $s['host'] . ($s['basePath'] ?? '');
        $tokenUrl = (string)($s['x-d3-token']['url'] ?? '');
        $style = isset($s['x-d3-token']['style'], self::TOKEN_STYLES[$s['x-d3-token']['style']]) ? (string)$s['x-d3-token']['style'] : '';
        $schemes = $s['components']['securitySchemes'] ?? $s['securityDefinitions'] ?? [];
        if ($tokenUrl === '') foreach ((array)$schemes as $sc) {
            foreach ((array)($sc['flows'] ?? []) as $flow) if (!empty($flow['tokenUrl'])) { $tokenUrl = (string)$flow['tokenUrl']; break 2; }
            if (!empty($sc['tokenUrl'])) { $tokenUrl = (string)$sc['tokenUrl']; break; }
        }
        $eps = [];
        foreach ($s['paths'] as $path => $ops) {
            $op = $ops['get'] ?? null;
            if (!is_array($op)) continue;
            $params = array_merge((array)($ops['parameters'] ?? []), (array)($op['parameters'] ?? []));
            $pathParams = array_values(array_filter($params, fn($p) => ($p['in'] ?? '') === 'path'));
            preg_match_all('/\{([^}]+)\}/', (string)$path, $ph);
            // Datum im Pfad: ein Tag ({calendarDate}) oder Zeitraum ({startDate}/{endDate}, {fromDate}/{toDate}, {fromDate}/{untilDate})
            $dates = [];
            foreach ($ph[1] as $n) {
                $decl = array_values(array_filter($pathParams, fn($p) => ($p['name'] ?? '') === $n))[0] ?? ['name' => $n];
                if (self::isDateParam($decl)) $dates[] = $n;
            }
            $pathRange = null;
            if (count($dates) === 1) $pathRange = ['type' => 'path_date', 'name' => $dates[0]];
            elseif (count($dates) === 2) $pathRange = ['type' => 'path_range', 'start' => $dates[0], 'end' => $dates[1]];
            elseif (count($dates) > 2) continue;
            // Update 15: Abfragen mit genau einer ID im Pfad (z. B. /activities/{activityId}/fit) werden als Folge-Abfrage behalten:
            // Die App ruft sie für jede neue ID auf, die eine Listen-Abfrage geliefert hat. Früher wurden sie verworfen.
            $ids = array_values(array_diff($ph[1], $dates));
            if (count($ids) > 1) continue;
            $child = $ids[0] ?? null;
            $q = array_values(array_filter($params, fn($p) => ($p['in'] ?? '') === 'query'));
            $range = $child ? ['type' => 'none'] : ($pathRange ?? self::rangeOf($q, null));
            $cands = [];
            if (!$child && !$pathRange && is_array($op['x-d3-param-candidates'] ?? null)) {
                foreach ($op['x-d3-param-candidates'] as $cd) {
                    if (isset($cd['start'], $cd['end'])) $cands[] = ['type' => 'start_end', 'start' => (string)$cd['start'], 'end' => (string)$cd['end'], 'fmt' => 'date'];
                    elseif (isset($cd['name'])) $cands[] = ['type' => 'date', 'name' => (string)$cd['name'], 'fmt' => 'date'];
                }
                if ($cands && ($range['type'] ?? 'none') === 'none') $range = $cands[0];
            }
            foreach ($q as $p) if (preg_match('/^(page|pageToken|cursor|next|nextPageToken|offset|start)$/i', (string)($p['name'] ?? ''))) { $range['page'] = (string)$p['name']; break; }
            $produces = array_keys((array)($op['responses']['200']['content'] ?? [])) ?: (array)($op['produces'] ?? $s['produces'] ?? []);
            $label = trim((string)($op['summary'] ?? $op['operationId'] ?? $path));
            $ep = ['id' => substr(md5($path), 0, 10), 'path' => (string)$path, 'label' => mb_substr($label, 0, 120),
                'tag' => (string)($op['tags'][0] ?? ''), 'range' => $range, 'binary' => (bool)array_filter($produces, fn($m) => !str_contains((string)$m, 'json')),
                'max_days' => ($range['type'] ?? '') === 'path_range' ? 7 : null, 'enabled' => ($op['x-d3-enabled'] ?? true) !== false, 'child' => $child];
            if (count($cands) > 1) $ep['candidates'] = $cands;
            $eps[] = $ep;
        }
        if (!$eps) throw new InvalidArgumentException('In der Beschreibung steht keine Abfrage, die die App ohne weitere Angaben aufrufen kann.');
        return ['base' => rtrim($base, '/'), 'token_url' => $tokenUrl, 'token_style' => $style, 'endpoints' => $eps];
    }

    /**
     * Update 15b: Datums-Parameter, die die Beschreibung nicht nennt, werden der Reihe nach probiert.
     * Lehnt Garmin eine Variante mit 400 ab, kommt die nächste dran; die erste, die klappt, wird gemerkt.
     * @return bool true = es gibt eine neue Variante (nochmal versuchen)
     */
    public static function nextCandidate(string $epId): bool
    {
        $c = self::config();
        foreach ($c['endpoints'] as $k => $e) {
            if ((string)($e['id'] ?? substr(md5($e['path']), 0, 10)) !== $epId || empty($e['candidates']) || !empty($e['range_ok'])) continue;
            $i = (int)($e['cand_i'] ?? 0) + 1;
            if ($i >= count($e['candidates'])) return false;
            $c['endpoints'][$k]['cand_i'] = $i;
            $c['endpoints'][$k]['range'] = $e['candidates'][$i];
            Settings::set('garmin_cfg', $c);
            return true;
        }
        return false;
    }

    /** Die aktuelle Variante hat geklappt: merken, nicht mehr wechseln */
    public static function confirmRange(string $epId): void
    {
        $c = self::config();
        foreach ($c['endpoints'] as $k => $e) {
            if ((string)($e['id'] ?? substr(md5($e['path']), 0, 10)) !== $epId || empty($e['candidates']) || !empty($e['range_ok'])) continue;
            $c['endpoints'][$k]['range_ok'] = true;
            Settings::set('garmin_cfg', $c);
        }
    }

    private static function isDateParam(array $p): bool
    {
        $f = (string)($p['schema']['format'] ?? $p['format'] ?? '');
        return in_array($f, ['date', 'date-time'], true) || preg_match('/date|day|time/i', (string)($p['name'] ?? ''));
    }

    /** Wie wird der Zeitraum übergeben? date | start_end (Datum/Zeit/Sekunden) | none */
    private static function rangeOf(array $q, ?string $dateInPath): array
    {
        if ($dateInPath) return ['type' => 'path_date', 'name' => $dateInPath];
        $start = $end = $single = null;
        foreach ($q as $p) {
            $n = (string)($p['name'] ?? '');
            if (!self::isDateParam($p)) continue;
            if (preg_match('/start|from|begin/i', $n)) $start = $p;
            elseif (preg_match('/end|to|until/i', $n)) $end = $p;
            elseif ($single === null) $single = $p;
        }
        $fmt = function (?array $p): string {
            if (!$p) return 'date';
            $f = (string)($p['schema']['format'] ?? $p['format'] ?? '');
            $t = (string)($p['schema']['type'] ?? $p['type'] ?? '');
            if ($t === 'integer' || preg_match('/seconds|epoch/i', (string)$p['name'])) return 'epoch';
            return $f === 'date-time' ? 'datetime' : 'date';
        };
        if ($start && $end) return ['type' => 'start_end', 'start' => $start['name'], 'end' => $end['name'], 'fmt' => $fmt($start)];
        if ($single) return ['type' => 'date', 'name' => $single['name'], 'fmt' => $fmt($single)];
        return ['type' => 'none'];
    }

    // ------------------------------------------------------------------ HTTP
    private static function http(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (self::$transport) return (self::$transport)($method, $url, $headers, $body);
        if (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://127.0.0.1')) throw new RuntimeException('Nur verschlüsselte Verbindungen (https).');
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: dirks3n-private/1.0'], self::hasHeader($headers, 'Accept') ? [] : [self::ACCEPT_DEFAULT], $headers),
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) { $p = explode(':', $h, 2); if (count($p) === 2) $respHeaders[strtolower(trim($p[0]))] = trim($p[1]); return strlen($h); }]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $res = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) return [0, '', ['error' => $err]];
        return [$status, (string)$res, $respHeaders];
    }

    /**
     * Antwortformate für normale Abrufe. Früher stand hier nur JSON und Binärdaten: Garmin antwortete dann mit HTTP 406
     * („nicht annehmbar“), wenn es etwas anderes schicken wollte. Jetzt ist jedes Format erlaubt, JSON nur bevorzugt.
     */
    public const ACCEPT_DEFAULT = 'Accept: application/json, application/octet-stream;q=0.9, */*;q=0.5';

    private static function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $h) if (stripos($h, $name . ':') === 0) return true;
        return false;
    }

    private static function pause(float $s): void
    {
        if (self::$sleeper) { (self::$sleeper)($s); return; }
        usleep((int)($s * 1e6));
    }

    /** Zugriffstoken (24 h gültig, kein Refresh): aus dem Speicher oder neu tauschen */
    public static function token(bool $force = false): string
    {
        if (!$force) {
            $exp = (int)Settings::get('garmin_token_exp', 0);
            $enc = (string)Settings::get('garmin_token_enc', '');
            if ($enc !== '' && $exp > time() + 120) { $t = Crypto::decrypt($enc); if ($t) return $t; }
        }
        $key = self::key();
        if ($key !== null) $key = self::cleanKey($key)['key'];   // auch alte, schon gespeicherte Schlüssel bereinigen
        if (!$key) throw new GarminAuthError(self::explain(-1, ''));
        $shape = self::keyShape($key);
        if (!$shape['ok']) throw new GarminAuthError(self::explain(-2, implode(' ', $shape['problems'])));
        $c = self::config();
        if ($c['token_url'] === '') throw new RuntimeException('Token-Adresse fehlt. Bitte die API-Beschreibung von Garmin einlesen oder die Adresse eintragen.');

        // Garmin selbst: genau so, wie es in der Garmin-Doku steht (curl -X POST … -H 'Authorization: ApiKey …'),
        // ohne Inhalt und ohne Content-Type. Nur wenn Garmin genau das bemängelt (411/415), ein zweiter Versuch mit leerem Inhalt.
        // Andere Formen werden bei Garmin nicht mehr geraten: Sie verdeckten die echte Antwort (früher stand am Ende nur der Code der letzten Form).
        $official = (bool)preg_match('~^https://[^/]*garmin\.com/~i', $c['token_url']);
        if ($official) {
            // „Accept: */*“ wie curl in der Garmin-Anleitung: Garmin darf in jedem Format antworten (sonst HTTP 406).
            $tries = [['apikey_header', ['Accept: */*', 'Authorization: ApiKey ' . $key], null]];
        } else {
            $styles = array_keys(self::TOKEN_STYLES);
            if ($c['token_style'] && isset(self::TOKEN_STYLES[$c['token_style']])) $styles = array_values(array_unique(array_merge([$c['token_style']], $styles)));
            $tries = array_map(fn($style) => array_merge([$style], match ($style) {
                'apikey_header' => [['Authorization: ApiKey ' . $key], null],
                'form_client_credentials' => [['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'client_credentials', 'client_secret' => $key])],
                'form_api_key' => [['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'api_key', 'api_key' => $key])],
                'json_api_key' => [['Content-Type: application/json'], json_encode(['apiKey' => $key])],
                'bearer_key' => [['Authorization: Bearer ' . $key], null],
                'header_api_key' => [['X-API-Key: ' . $key], null],
            }), $styles);
        }
        $first = null;
        for ($i = 0; $i < count($tries); $i++) {
            [$style, $h, $b] = $tries[$i];
            [$st, $body, $rh] = self::http('POST', $c['token_url'], $h, $b);
            $j = json_decode($body, true);
            // Feldname des Tokens steht nicht in der Doku: die üblichen Schreibweisen, sonst eine reine Text-Antwort
            $tok = is_array($j) ? ($j['access_token'] ?? $j['accessToken'] ?? $j['token'] ?? $j['personalApiToken'] ?? null) : null;
            if ($tok === null && !is_array($j) && preg_match('/^[A-Za-z0-9._~+\/=-]{20,}$/', trim($body))) $tok = trim($body);
            if ($st >= 200 && $st < 300 && is_string($tok) && $tok !== '') {
                $ttl = (int)($j['expires_in'] ?? $j['expiresIn'] ?? 86400);
                if ($ttl > 10 ** 9) $ttl = (int)($ttl > 10 ** 12 ? $ttl / 1000 : $ttl) - time(); // Ablaufzeitpunkt statt Dauer
                Settings::set('garmin_token_enc', Crypto::encrypt($tok));
                Settings::set('garmin_token_exp', time() + max(300, min(86400 * 2, $ttl)));
                Settings::set('garmin_last_error', null);
                if ($c['token_style'] !== $style) { $c['token_style'] = $style; if (Settings::get('garmin_cfg')) Settings::set('garmin_cfg', $c); }
                return $tok;
            }
            $first ??= [$st, $body, (array)$rh];
            // 406 = Garmin mag das verlangte Antwortformat nicht: höchstens zwei weitere Formate, sonst nichts raten
            if ($official && $st === 406 && $i < 2) {
                $tries[] = ['apikey_header', [$i === 0 ? 'Accept: application/json' : 'Accept: text/plain', 'Authorization: ApiKey ' . $key], null];
                $first = [$st, $body, (array)$rh];
                continue;
            }
            if ($official && $i === 0 && in_array($st, [411, 415], true)) {
                $tries[] = ['apikey_header', ['Accept: */*', 'Authorization: ApiKey ' . $key, 'Content-Type: application/json'], ''];
                $first = [$st, $body, (array)$rh];
                continue;
            }
            if ($official) $first = [$st, $body, (array)$rh];
            if ($st === 429 || $st >= 500 || $st === 0) break; // nicht weiter probieren, wenn Garmin überlastet oder nicht erreichbar ist
        }
        [$st, $body, $rh] = $first;
        $excerpt = self::safeExcerpt($body, [$key]);
        $info = self::explain($st, $body) + ['detail' => $excerpt, 'content_type' => (string)($rh['content-type'] ?? ''), 'at' => now()->format('Y-m-d H:i')];
        Settings::set('garmin_last_error', $info);
        app_log('Garmin Token-Tausch abgelehnt: HTTP ' . $st . ($info['content_type'] ? ' (' . $info['content_type'] . ')' : '') . ' Antwort: ' . ($excerpt !== '' ? $excerpt : '(leer)'));
        throw new GarminAuthError($info);
    }

    /** Antworttext kürzen und säubern: nie den Schlüssel, nie Tokens, keine Steuerzeichen, höchstens 400 Zeichen */
    public static function safeExcerpt(string $body, array $secrets = []): string
    {
        $t = $body;
        foreach ($secrets as $sec) if (is_string($sec) && strlen($sec) >= 6) $t = str_replace($sec, '[Schlüssel]', $t);
        $t = preg_replace('/[A-Za-z0-9._~+\/=-]{32,}/', '[…]', $t);          // lange Zeichenketten (Tokens, Schlüssel-Teile)
        $t = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', (string)$t);
        $t = trim(preg_replace('/\s+/', ' ', (string)$t));
        return mb_strlen($t) > 400 ? mb_substr($t, 0, 400) . ' …' : $t;
    }

    /**
     * Fehler beim Token-Tausch in einfachem Deutsch: Titel, Text, nächste Handlung, ob die Rückfälle (Datei-Import, Kurzbefehl) helfen.
     * -1 = kein Schlüssel, -2 = Schlüssel hat eine falsche Form, 0 = keine Verbindung.
     */
    public static function explain(int $st, string $body): array
    {
        $b = strtolower($body);
        $has = fn(array $w) => (bool)array_filter($w, fn($x) => str_contains($b, $x));
        $renew = 'In Garmin Connect (Einstellungen > Persönlicher API-Schlüssel) einen neuen Schlüssel erstellen, komplett kopieren und hier einfügen.';
        $fallback = 'Bis dahin kommen deine Daten über den Garmin-Datei-Import oder den Apple-Health-Kurzbefehl (Mehr > Import, Mehr > Einstellungen > Kurzbefehl).';
        $r = match (true) {
            $st === -1 => ['code' => 'kein_schluessel', 'title' => 'Noch kein Schlüssel gespeichert', 'text' => 'Die App hat noch keinen Garmin-Schlüssel.', 'action' => $renew],
            $st === -2 => ['code' => 'form', 'title' => 'Der Schlüssel sieht nicht vollständig aus', 'text' => $body, 'action' => $renew],
            $st === 0 => ['code' => 'netz', 'title' => 'Keine Verbindung zu Garmin', 'text' => 'Der Server hat Garmin nicht erreicht (Netzwerk oder Zeitüberschreitung).', 'action' => 'In ein paar Minuten noch einmal „Verbindung testen“ tippen.'],
            $st === 429 => ['code' => 'zu_viele', 'title' => 'Zu viele Anfragen', 'text' => 'Garmin bremst gerade, weil in kurzer Zeit zu viele Anfragen kamen.', 'action' => 'Etwa 15 Minuten warten und dann noch einmal testen.'],
            $st >= 500 => ['code' => 'garmin_stoerung', 'title' => 'Garmin hat gerade eine Störung', 'text' => "Garmin antwortet mit einem Serverfehler (HTTP $st). Am Schlüssel liegt das nicht.", 'action' => 'Später noch einmal testen.'],
            $has(['expired', 'abgelaufen']) => ['code' => 'abgelaufen', 'title' => 'Schlüssel abgelaufen', 'text' => 'Garmin sagt: Der Schlüssel ist abgelaufen.', 'action' => $renew],
            $st === 403 || $has(['not enabled', 'not eligible', 'not allowed', 'not authorized for', 'forbidden', 'access denied', 'program', 'consent']) => ['code' => 'nicht_freigegeben', 'title' => 'Zugang nicht freigegeben', 'text' => 'Garmin sagt: Dein Konto oder Gerät ist für die Personal API nicht freigegeben.', 'action' => 'Prüfen, ob du in Garmin Connect die Bedingungen der Personal API angenommen hast. Wenn Garmin den Zugang nicht anbietet, kann die App das nicht umgehen. ' . $fallback, 'fallback' => true],
            $st === 406 => ['code' => 'antwortformat', 'title' => 'Garmin will in einem anderen Format antworten', 'text' => 'Garmin antwortet mit HTTP 406 („nicht annehmbar“). Das heißt: Die App hat ein Antwortformat verlangt, das Garmin nicht liefert. Am Schlüssel liegt das nicht.', 'action' => 'Seit Version 43 lässt die App jedes Antwortformat zu. Bitte noch einmal „Verbindung testen“ tippen. Kommt 406 wieder: Schick mir einen Screenshot von „Details“.'],
            $st === 404 => ['code' => 'adresse', 'title' => 'Garmin kennt die Adresse nicht', 'text' => 'Die Token-Adresse antwortet mit „nicht gefunden“ (HTTP 404). Vielleicht hat Garmin die Schnittstelle geändert.', 'action' => 'Schick mir einen Screenshot von „Details“. ' . $fallback, 'fallback' => true],
            $st === 401 || $has(['invalid', 'unknown', 'not found', 'unauthorized', 'bad credentials', 'malformed']) => ['code' => 'unbekannt', 'title' => 'Garmin kennt den Schlüssel nicht', 'text' => 'Garmin sagt: Schlüssel unbekannt oder ungültig. Meist ist er beim Kopieren unvollständig geworden, oder er wurde in Garmin Connect gelöscht.', 'action' => $renew],
            $st === 400 => ['code' => 'abgelehnt', 'title' => 'Garmin lehnt die Anfrage ab', 'text' => 'Garmin antwortet mit „ungültige Anfrage“ (HTTP 400). Am häufigsten ist der Schlüssel beim Kopieren unvollständig geworden oder abgelaufen.', 'action' => $renew . ' Hilft das nicht: Schick mir einen Screenshot von „Details“.'],
            default => ['code' => 'sonst', 'title' => 'Garmin hat die Anfrage nicht angenommen', 'text' => "Garmin antwortet mit HTTP $st. Ob es am Schlüssel liegt, steht unter „Details“ in Garmins Antwort.", 'action' => 'Schick mir einen Screenshot von „Details“. Wenn dort „invalid“ oder „expired“ steht: ' . $renew],
        };
        return $r + ['status' => max(0, $st), 'fallback' => $r['fallback'] ?? false];
    }

    /**
     * Eine Abfrage mit Wiederholung: abgelaufenes Token → neu tauschen und einmal wiederholen;
     * 429/5xx/Netzfehler → warten (1, 2, 4 s, bei Retry-After dessen Wert, höchstens 30 s), nach 3 Versuchen aufgeben.
     * @return array{status:int, body:string, json:mixed, attempts:int}
     */
    public static function get(string $path, array $query = []): array
    {
        $c = self::config();
        $url = (str_starts_with($path, 'http') ? $path : $c['base_url'] . $path) . ($query ? (str_contains($path, '?') ? '&' : '?') . http_build_query($query) : '');
        $token = self::token();
        $refreshed = false;
        for ($attempt = 1; ; $attempt++) {
            [$st, $body, $hdr] = self::http('GET', $url, ['Authorization: Bearer ' . $token]);
            if ($st === 401 && !$refreshed) { $token = self::token(true); $refreshed = true; $attempt--; continue; }
            if (($st === 429 || $st >= 500 || $st === 0) && $attempt < 3) {
                $wait = isset($hdr['retry-after']) && is_numeric($hdr['retry-after']) ? (float)$hdr['retry-after'] : 2 ** ($attempt - 1);
                self::pause(min(30, $wait));
                continue;
            }
            return ['status' => $st, 'body' => $body, 'json' => json_decode($body, true), 'attempts' => $attempt, 'headers' => is_array($hdr) ? $hdr : []];
        }
    }

    /** Abfrage-Parameter für einen Zeitraum [von, bis] (Tage, Europe/Berlin) */
    public static function rangeQuery(array $range, string $from, string $to): array
    {
        $tz = new DateTimeZone('Europe/Berlin');
        $f = new DateTimeImmutable($from . ' 00:00:00', $tz);
        $t = (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day');
        $fmt = fn(DateTimeImmutable $d, string $how) => match ($how) { 'epoch' => (string)$d->getTimestamp(), 'datetime' => $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), default => $d->format('Y-m-d') };
        return match ($range['type'] ?? 'none') {
            'path_range' => [],
            'start_end' => [$range['start'] => $fmt($f, $range['fmt']), $range['end'] => ($range['fmt'] === 'date' ? $to : $fmt($t, $range['fmt']))],
            'date' => [$range['name'] => $fmt($f, $range['fmt'])],
            default => [],
        };
    }

    // ------------------------------------------------------------------ Entdeckungslauf (A0)
    /**
     * Ruft jede eingelesene Abfrage für die letzten $days Tage auf und hält fest: Status, gefundene Feldnamen mit Typ
     * (KEINE Werte), Anzahl Datensätze, ältestes Datum, größter angenommener Zeitraum. Rohantworten gehen in d3_garmin_raw
     * (Datenbank, nicht ins Log).
     */
    public static function discover(int $days = 30, int $budgetSec = 100): array
    {
        $c = self::config();
        if (!$c['endpoints']) throw new RuntimeException('Noch keine Abfragen bekannt. Bitte zuerst die API-Beschreibung von Garmin einlesen.');
        $started = microtime(true);
        $token = self::token(true); // prüft gleich den Schlüssel
        unset($token);
        $to = (new DateTimeImmutable(today()))->modify('-1 day')->format('Y-m-d');
        $from = (new DateTimeImmutable($to))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $runId = now()->format('YmdHis');
        $rows = [];
        foreach ($c['endpoints'] as $i => $ep) {
            if (empty($ep['enabled'])) continue;
            if (microtime(true) - $started > $budgetSec) { $rows[] = ['path' => $ep['path'], 'label' => $ep['label'], 'status' => null, 'note' => 'Zeit aufgebraucht – beim nächsten Test weiter']; continue; }
            $row = self::probe($ep, $from, $to);
            $c['endpoints'][$i]['max_days'] = $row['max_days'];
            $rows[] = $row;
            Db::run('INSERT INTO d3_garmin_discovery (run_id, endpoint, label, http_status, fields, records, oldest, max_days, note) VALUES (?,?,?,?,?,?,?,?,?)',
                [$runId, $ep['path'], $ep['label'], $row['status'], json_encode($row['fields'], JSON_UNESCAPED_UNICODE), $row['records'], $row['oldest'], $row['max_days'], $row['note']]);
            self::pause(0.3);
        }
        Settings::set('garmin_cfg', $c);
        Settings::set('garmin_discovery_at', now()->format('Y-m-d H:i'));
        return ['run_id' => $runId, 'from' => $from, 'to' => $to, 'endpoints' => $rows, 'availability' => self::availability($rows)];
    }

    /** Eine Abfrage erkunden: erst 1 Tag, dann der ganze Zeitraum, sonst 7-Tage-Stücke */
    private static function probe(array $ep, string $from, string $to): array
    {
        $range = $ep['range'] ?? ['type' => 'none'];
        $res = ['path' => $ep['path'], 'label' => $ep['label'], 'status' => null, 'fields' => [], 'records' => 0, 'oldest' => null, 'max_days' => null, 'note' => ''];
        if (!empty($ep['binary'])) { $res['note'] = 'Datei-Download (z. B. FIT) – wird erst beim Abruf einzelner Aktivitäten genutzt'; }
        $call = function (string $f, string $t) use ($ep, $range) {
            try { return self::get(self::fillPath($ep['path'], $range, $f, $t), self::rangeQuery($range, $f, $t)); }
            catch (Throwable $e) { return ['status' => 0, 'body' => '', 'json' => null, 'error' => $e->getMessage()]; }
        };
        if (($range['type'] ?? '') === 'path_date' || ($range['type'] ?? '') === 'date') {
            // je Tag ein Aufruf – im Entdeckungslauf nur 3 Stichproben (gestern, vor 7, vor 29 Tagen), damit kein Limit reißt
            $samples = array_unique([$to, (new DateTimeImmutable($to))->modify('-6 days')->format('Y-m-d'), $from]);
            $jsons = [];
            foreach ($samples as $d) { $r = $call($d, $d); $res['status'] = $res['status'] ?? $r['status']; if ($r['status'] >= 200 && $r['status'] < 300) { $jsons[] = $r['json']; self::storeRaw($ep, $d, $r['body']); } elseif (!$res['status'] || $res['status'] < 300) $res['status'] = $r['status']; }
            $res['max_days'] = 1;
            return self::summarize($res, $jsons, 'Stichproben an ' . count($samples) . ' Tagen');
        }
        if (($range['type'] ?? 'none') === 'none') {
            $r = $call($from, $to);
            $res['status'] = $r['status'];
            if ($r['status'] >= 200 && $r['status'] < 300) self::storeRaw($ep, $to, $r['body']);
            return self::summarize($res, $r['status'] < 300 ? [$r['json']] : [], $r['error'] ?? '');
        }
        $one = $call($to, $to);
        $res['status'] = $one['status'];
        if ($one['status'] < 200 || $one['status'] >= 300) return self::summarize($res, [], self::statusNote($one['status'], $one['error'] ?? ''));
        $all = $call($from, $to);
        if ($all['status'] >= 200 && $all['status'] < 300) {
            $res['max_days'] = (int)((new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days) + 1;
            self::storeRaw($ep, $to, $all['body']);
            return self::summarize($res, [$all['json']], '');
        }
        $jsons = [$one['json']];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') < $to; $d = $d->modify('+7 days')) {
            $e = min($to, $d->modify('+6 days')->format('Y-m-d'));
            $r = $call($d->format('Y-m-d'), $e);
            if ($r['status'] >= 200 && $r['status'] < 300) { $jsons[] = $r['json']; $res['max_days'] = 7; self::storeRaw($ep, $e, $r['body']); }
            else { $res['max_days'] = $res['max_days'] ?? 1; break; }
        }
        return self::summarize($res, $jsons, $res['max_days'] === 7 ? 'Garmin nimmt höchstens etwa 7 Tage je Abfrage' : 'Garmin nimmt nur 1 Tag je Abfrage');
    }

    public static function fillPath(string $path, array $range, string $day, ?string $to = null): string
    {
        return match ($range['type'] ?? '') {
            'path_date' => str_replace('{' . $range['name'] . '}', $day, $path),
            'path_range' => str_replace(['{' . $range['start'] . '}', '{' . $range['end'] . '}'], [$day, $to ?? $day], $path),
            default => $path,
        };
    }

    private static function statusNote(int $st, string $err): string
    {
        return match (true) {
            $st === 0 => 'Keine Verbindung' . ($err ? ': ' . mb_substr($err, 0, 120) : ''),
            $st === 401, $st === 403 => 'Kein Zugriff (für dein Konto oder Gerät nicht freigegeben)',
            $st === 404 => 'Gibt es nicht (404)',
            $st === 429 => 'Zu viele Abfragen – Garmin bremst (429)',
            $st >= 500 => 'Fehler bei Garmin (' . $st . ')',
            default => 'HTTP ' . $st,
        };
    }

    private static function summarize(array $res, array $jsons, string $note): array
    {
        $fields = [];
        $records = 0;
        $oldest = null;
        foreach ($jsons as $j) {
            if ($j === null) continue;
            $list = self::recordList($j);
            $records += count($list);
            foreach (array_slice($list, 0, 50) as $rec) {
                self::fieldsOf($rec, '', $fields);
                $d = self::recordDate($rec);
                if ($d && (!$oldest || $d < $oldest)) $oldest = $d;
            }
        }
        ksort($fields);
        $res['fields'] = array_slice($fields, 0, 150, true);
        $res['records'] = $records;
        $res['oldest'] = $oldest;
        $res['note'] = trim($res['note'] . ($res['note'] && $note ? ' · ' : '') . ($note ?: ($res['status'] >= 200 && $res['status'] < 300 ? '' : self::statusNote((int)$res['status'], ''))));
        return $res;
    }

    /** Liste der Datensätze in einer Antwort: Liste selbst, oder die erste Liste darin, sonst das Objekt */
    public static function recordList($j): array
    {
        if (!is_array($j) || !$j) return [];
        if (array_is_list($j)) return array_values(array_filter($j, 'is_array'));
        // Update 15: Ein Objekt, das selbst ein Datensatz ist (hat Datum, ID oder „summary“), bleibt ganz.
        // Früher wurde die erste Liste darin genommen: Bei Aktivitätsdetails waren das die Messpunkte („samples“) statt der Aktivität.
        foreach (['calendarDate', 'summaryId', 'activityId', 'startTimeInSeconds', 'summary', 'measurementTimeInSeconds', 'date', 'dailySleepDTO', 'hrvSummary', 'summaryDTO'] as $k) if (array_key_exists($k, $j)) return [$j];
        // Hülle wie {"dailies": [...], "sleeps": [...], "nextPageToken": "..."}: alle Listen mit Objekten zusammen
        $out = []; $hasList = false; $other = false;
        foreach ($j as $k => $v) {
            if (is_array($v) && array_is_list($v)) { $hasList = true; if ($v && is_array($v[0])) array_push($out, ...array_values(array_filter($v, 'is_array'))); }
            elseif (!in_array(strtolower((string)$k), ['nextpagetoken', 'pagetoken', 'next', 'links', '_links', 'pagination', 'total', 'count', 'page', 'size', 'metadata', 'meta', 'cursor', 'nextcursor'], true)) $other = true;
        }
        // reine Hülle (nur Listen und Seiten-Angaben): ihre Datensätze, auch wenn das keine sind – die Hülle selbst ist kein Datensatz
        if ($hasList && !$other) return $out;
        return $out ?: [$j];
    }

    /** Update 15: Hinweis auf die nächste Seite einer Antwort (Feld im JSON oder Link-Kopfzeile), sonst null */
    public static function nextPage($j, array $headers): ?array
    {
        if (!empty($headers['link']) && preg_match('/<([^>]+)>\s*;\s*rel="?next"?/i', (string)$headers['link'], $m)) return ['url' => $m[1]];
        if (!is_array($j) || array_is_list($j)) return null;
        foreach (['nextPageToken', 'pageToken', 'nextCursor', 'cursor'] as $k) if (!empty($j[$k]) && is_scalar($j[$k])) return ['token' => (string)$j[$k]];
        foreach ([$j['next'] ?? null, $j['links']['next'] ?? null, $j['_links']['next']['href'] ?? null, $j['pagination']['next'] ?? null] as $n) {
            if (is_string($n) && preg_match('~^https://~', $n)) return ['url' => $n];
        }
        if (isset($j['pagination']['nextPage']) && is_scalar($j['pagination']['nextPage'])) return ['token' => (string)$j['pagination']['nextPage']];
        return null;
    }

    /** Update 15: eindeutige ID eines Datensatzes (für Rohdaten je Datensatz und Folge-Abfragen) */
    public static function recordId($rec): ?string
    {
        if (!is_array($rec)) return null;
        foreach (['summaryId', 'activityId', 'id', 'sleepId', 'uuid'] as $k) if (isset($rec[$k]) && is_scalar($rec[$k]) && (string)$rec[$k] !== '') return (string)$rec[$k];
        if (isset($rec['summary']) && is_array($rec['summary'])) return self::recordId($rec['summary']);
        return null;
    }

    /** Feldnamen mit Typ (keine Werte!) – verschachtelt mit Punkt */
    public static function fieldsOf($v, string $prefix, array &$out, int $depth = 0): void
    {
        if (!is_array($v) || $depth > 3) return;
        if (array_is_list($v)) { if ($v && is_array($v[0])) self::fieldsOf($v[0], $prefix . '[]', $out, $depth + 1); return; }
        foreach ($v as $k => $x) {
            $name = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            $type = is_array($x) ? (array_is_list($x) ? 'Liste' : 'Objekt') : (is_int($x) ? 'Zahl' : (is_float($x) ? 'Kommazahl' : (is_bool($x) ? 'Ja/Nein' : ($x === null ? 'leer' : 'Text'))));
            if (!isset($out[$name]) || $out[$name] === 'leer') $out[$name] = $type;
            if (is_array($x)) self::fieldsOf($x, $name, $out, $depth + 1);
        }
    }

    /** Datum eines Datensatzes (calendarDate, startTimeInSeconds …) als Y-m-d in Europe/Berlin */
    public static function recordDate($rec): ?string
    {
        if (!is_array($rec)) return null;
        if (isset($rec['summary']) && is_array($rec['summary']) && !isset($rec['startTimeInSeconds'])) return self::recordDate($rec['summary']); // Aktivitätsdetails
        foreach (['calendarDate', 'date', 'summaryDate', 'day'] as $k) if (!empty($rec[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$rec[$k])) return substr((string)$rec[$k], 0, 10);
        foreach (['startTimeInSeconds', 'startTimeGMT', 'startTime', 'measurementTimeInSeconds', 'timestamp'] as $k) {
            if (!isset($rec[$k])) continue;
            $v = $rec[$k];
            $ts = is_numeric($v) ? (int)($v > 1e12 ? $v / 1000 : $v) : strtotime((string)$v);
            if ($ts) return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        }
        return null;
    }

    /** Rohantwort speichern (idempotent: gleiche Abfrage + Tag überschreibt, nachträgliche Änderungen kommen so an) */
    public static function storeRaw(array $ep, string $day, string $body, ?string $recId = null): void
    {
        if ($body === '' || strlen($body) > 8 * 1024 * 1024) return;
        $nat = $ep['path'] . '@' . ($recId !== null ? 'id:' . $recId : $day);
        Db::run('INSERT INTO d3_garmin_raw (dtype, endpoint, day, natural_id, json, hash, fetched_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE json = IF(hash = VALUES(hash), json, VALUES(json)), fetched_at = IF(hash = VALUES(hash), fetched_at, VALUES(fetched_at)), hash = VALUES(hash)',
            [self::categoryOf($ep['path'] . ' ' . ($ep['label'] ?? '')) ?? 'other', $ep['path'], $day, mb_substr($nat, 0, 255), $body, sha1($body)]);
    }

    public static function categoryOf(string $text): ?string
    {
        $t = strtolower($text);
        foreach (['epochs', 'fitness_age', 'body_battery', 'readiness', 'training_status', 'lactate', 'race', 'vo2max', 'hrv', 'sleep', 'stress', 'spo2', 'respiration', 'skin_temp', 'weight', 'hydration', 'cycle', 'activities', 'device', 'daily'] as $cat) {
            foreach (self::CATEGORIES[$cat][1] as $kw) if (str_contains($t, strtolower($kw))) return $cat;
        }
        return null;
    }

    /** „Das liefert Garmin für dein Gerät“: je Datentyp ja / teilweise / nein, mit Fundstelle */
    public static function availability(array $rows): array
    {
        $out = [];
        foreach (self::CATEGORIES as $cat => [$label, $kws]) {
            $hits = []; $okEndpoint = false; $tried = false;
            foreach ($rows as $r) {
                $ok = $r['status'] >= 200 && $r['status'] < 300;
                $inName = self::categoryOf($r['path'] . ' ' . $r['label']) === $cat;
                if ($inName) $tried = true;
                $fieldHits = array_filter((array)($r['fields'] ?? []), function ($type, $f) use ($kws) { foreach ($kws as $k) if (stripos((string)$f, $k) !== false) return true; return false; }, ARRAY_FILTER_USE_BOTH);
                $withValue = array_filter($fieldHits, fn($type) => $type !== 'leer');
                if ($ok && ($fieldHits || ($inName && $r['records'] > 0))) { $okEndpoint = $okEndpoint || ($r['records'] > 0 && ($withValue || (!$fieldHits && $inName))); $hits[] = $r['path']; }
            }
            $state = $hits ? ($okEndpoint ? 'ja' : 'teilweise') : 'nein';
            $out[] = ['key' => $cat, 'label' => $label, 'state' => $state, 'where' => array_values(array_unique($hits)),
                'note' => $state === 'nein' ? ($tried ? 'Abfrage vorhanden, aber keine Daten geliefert' : 'In der API-Beschreibung nicht gefunden') : ($state === 'teilweise' ? 'Felder vorhanden, im Zeitraum aber keine Werte' : '')];
        }
        return $out;
    }

    /** Letzter Entdeckungslauf aus der DB (für die Einstellungsseite) */
    public static function lastDiscovery(): ?array
    {
        $run = Db::value('SELECT MAX(run_id) FROM d3_garmin_discovery');
        if (!$run) return null;
        $rows = [];
        foreach (Db::all('SELECT * FROM d3_garmin_discovery WHERE run_id = ? ORDER BY id', [$run]) as $r) {
            $rows[] = ['path' => $r['endpoint'], 'label' => $r['label'], 'status' => $r['http_status'] === null ? null : (int)$r['http_status'], 'fields' => (array)json_decode((string)$r['fields'], true),
                'records' => (int)$r['records'], 'oldest' => $r['oldest'], 'max_days' => $r['max_days'] === null ? null : (int)$r['max_days'], 'note' => $r['note']];
        }
        return ['run_id' => $run, 'at' => Settings::get('garmin_discovery_at'), 'endpoints' => $rows, 'availability' => self::availability($rows)];
    }

    /** Alles für die Einstellungsseite – ohne Geheimnisse */
    public static function status(): array
    {
        $c = self::config();
        return ['key' => self::keyStatus(), 'token_url' => $c['token_url'], 'base_url' => $c['base_url'], 'token_style' => preg_match('~^https://[^/]*garmin\.com/~i', (string)$c['token_url']) ? self::TOKEN_STYLES['apikey_header'] : ($c['token_style'] ? self::TOKEN_STYLES[$c['token_style']] ?? '' : ''),
            'spec' => $c['spec_name'] ? ['name' => $c['spec_name'], 'at' => $c['spec_at'], 'endpoints' => count($c['endpoints'])] : null,
            'intervals' => ['day' => $c['interval_day_min'], 'night' => $c['interval_night_min']],
            'discovery' => self::lastDiscovery(), 'sync' => Settings::get('garmin_sync_state', null), 'crypto' => Crypto::configured()];
    }
}

/** Fehler beim Token-Tausch mit Erklärung für die Oberfläche (Titel, Text, nächste Handlung, Details) */
final class GarminAuthError extends RuntimeException
{
    public function __construct(public array $info)
    {
        parent::__construct(trim(($info['title'] ?? 'Garmin-Fehler') . '. ' . ($info['text'] ?? '') . ' ' . ($info['action'] ?? '')));
    }
}
