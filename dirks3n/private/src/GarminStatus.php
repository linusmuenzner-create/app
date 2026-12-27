<?php
declare(strict_types=1);

/**
 * Update 15: Prüf-Werkzeug für die Garmin-Daten.
 * Einstellungen > Garmin > Vollständigkeit zeigt:
 * - Matrix je Datenart;
 * - Lücken mit „Jetzt nachladen“;
 * - Abfragen mit Status;
 * - Abrufe pro Tag;
 * - Tagesvergleich mit „Abweichung melden“;
 * - einen Diagnose-Bericht zum Kopieren.
 * Der Bericht enthält nie Schlüssel, Token oder Messwerte, nur Namen, Zahlen von Tagen und HTTP-Status.
 */
final class GarminStatus
{
    public const WINDOW = 30;
    /** Datenarten, die nicht jeden Tag anfallen (Wiegen, Trainings, Wochenwerte): fehlende Tage sind dort keine Lücke */
    public const NOT_DAILY = ['weight', 'vo2max', 'fitness_age', 'activities', 'fit_files', 'training_status', 'lactate', 'race', 'hydration', 'cycle', 'device'];

    /** Datenarten aus Garmin (Rohdaten-Typen) mit Tagen, Lücken und letztem Datum */
    public static function matrix(?string $today = null): array
    {
        $today ??= today();
        $to = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $from = (new DateTimeImmutable($today))->modify('-' . self::WINDOW . ' days')->format('Y-m-d');
        $have = [];
        if (Aggregator::hasTable('d3_garmin_raw')) {
            foreach (Db::all("SELECT dtype, day, MAX(fetched_at) AS f FROM d3_garmin_raw WHERE day BETWEEN ? AND ? AND json NOT LIKE '{\"nicht_geliefert%' GROUP BY dtype, day", [$from, $today]) as $r) {
                $have[$r['dtype']][$r['day']] = $r['f'];
            }
        }
        $last = [];
        if (Aggregator::hasTable('d3_garmin_raw')) foreach (Db::all('SELECT dtype, MAX(day) AS d, MAX(fetched_at) AS f FROM d3_garmin_raw GROUP BY dtype') as $r) $last[$r['dtype']] = $r;
        // welche Abfrage gehört zu welcher Datenart, und was hat Garmin zuletzt geantwortet?
        $st = GarminSync::state();
        $epByCat = [];
        foreach (Garmin::config()['endpoints'] as $ep) {
            $cat = Garmin::categoryOf($ep['path'] . ' ' . ($ep['label'] ?? '')) ?? 'other';
            $epByCat[$cat][] = ['label' => $ep['label'], 'status' => $st['ep'][GarminSync::epId($ep)]['status'] ?? null, 'error' => $st['ep'][GarminSync::epId($ep)]['error'] ?? null,
                'enabled' => !empty($ep['enabled'])];
        }
        $rows = [];
        foreach (Garmin::CATEGORIES as $cat => [$label]) {
            $days = array_keys($have[$cat] ?? []);
            $inWin = array_filter($days, fn($d) => $d <= $to);
            $eps = $epByCat[$cat] ?? [];
            $first = $inWin ? min($inWin) : null;
            $gaps = [];
            if ($first && count($inWin) >= 3 && !in_array($cat, self::NOT_DAILY, true)) { // Lücken nur zwischen dem ersten Tag mit Daten und gestern
                for ($d = $first; $d <= $to; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) if (!isset($have[$cat][$d])) $gaps[] = $d;
            }
            $statusTxt = match (true) {
                (bool)array_filter($eps, fn($e) => in_array($e['status'], [401, 403], true)) && !$days => 'Von Garmin nicht freigegeben (403)',
                (bool)array_filter($eps, fn($e) => $e['status'] === 404) && !$days => 'Gibt es bei Garmin nicht (404)',
                !$days && !$eps => 'Keine Abfrage dafür in der Garmin-Beschreibung',
                !$days && !isset($last[$cat]) => 'Noch nie geliefert',
                !$inWin => 'Seit über ' . self::WINDOW . ' Tagen nichts',
                count($gaps) > 0 => 'Teilweise',
                in_array($cat, self::NOT_DAILY, true) => 'Kommt an (nicht täglich)',
                default => 'Kommt an',
            };
            $rows[] = ['dtype' => $cat, 'name' => $label, 'days' => count($inWin), 'window' => self::WINDOW, 'gaps' => $gaps, 'last_day' => $last[$cat]['d'] ?? null,
                'fetched' => $last[$cat]['f'] ?? null, 'endpoints' => $eps, 'status' => $statusTxt,
                'level' => match ($statusTxt) { 'Kommt an', 'Kommt an (nicht täglich)' => 'ja', 'Teilweise' => 'teilweise', default => 'nein' }];
        }
        return $rows;
    }

    /** Alle Lücken (Tage) über alle Datenarten */
    public static function gapDays(?array $matrix = null): array
    {
        $matrix ??= self::matrix();
        $d = [];
        foreach ($matrix as $r) array_push($d, ...$r['gaps']);
        $d = array_values(array_unique($d));
        sort($d);
        return $d;
    }

    /** „Jetzt nachladen“: Lücken (oder gewählte Tage) in die Warteschlange, Lauf startet sofort */
    public static function queueRepair(?array $days = null, ?string $today = null): array
    {
        $days = $days !== null ? array_values(array_filter($days, fn($d) => is_string($d) && self::isDay($d))) : self::gapDays(self::matrix($today));
        $st = GarminSync::state();
        $st['repair'] = array_values(array_unique(array_merge((array)($st['repair'] ?? []), array_slice($days, 0, 120))));
        Settings::set('garmin_sync_state', $st);
        return $st['repair'];
    }

    public static function isDay(string $d): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    }

    /** Übersicht für die Seite */
    public static function overview(): array
    {
        $st = GarminSync::state();
        $m = self::matrix();
        $eps = [];
        foreach (Garmin::config()['endpoints'] as $ep) {
            $id = GarminSync::epId($ep);
            $e = $st['ep'][$id] ?? [];
            $eps[] = ['id' => $id, 'label' => $ep['label'], 'path' => $ep['path'], 'enabled' => !empty($ep['enabled']), 'kind' => !empty($ep['child']) ? 'je Aktivität' : (!empty($ep['binary']) ? 'Datei' : 'Zeitraum'),
                'max_days' => $ep['max_days'] ?? null, 'at' => $e['at'] ?? null, 'status' => $e['status'] ?? null, 'error' => $e['error'] ?? null, 'records' => $e['last_records'] ?? null,
                'skip_until' => $e['skip_until'] ?? null];
        }
        $perDay = Aggregator::hasTable('d3_garmin_fetch_log')
            ? Db::all('SELECT DATE(at_utc) AS d, COUNT(*) AS n, SUM(http_status = 429) AS n429, SUM(http_status >= 500 OR http_status = 0) AS n5xx FROM d3_garmin_fetch_log WHERE at_utc >= UTC_DATE() - INTERVAL 6 DAY GROUP BY DATE(at_utc) ORDER BY d')
            : [];
        $passes = [];
        foreach (GarminSync::PASS_NAMES as $k => $n) {
            if (!isset(GarminSync::PASSES[$k])) continue;
            $passes[] = ['key' => $k, 'name' => $n, 'finished' => $st['pass'][$k]['finished'] ?? null, 'running' => !empty($st['pass'][$k]['cursor'])];
        }
        $fields = Aggregator::hasTable('d3_garmin_fields')
            ? Db::all("SELECT dtype, path, ftype, seen, status, metric_key, first_seen FROM d3_garmin_fields WHERE status IN ('neu','freigegeben') ORDER BY status = 'neu' DESC, seen DESC LIMIT 200") : [];
        return [
            'configured' => GarminSync::configured(), 'light' => GarminSync::light($st), 'band' => GarminSync::bandSync($st), 'matrix' => $m, 'gap_days' => self::gapDays($m),
            'repair_queue' => array_values((array)($st['repair'] ?? [])), 'endpoints' => $eps, 'requests_today' => GarminSync::requestsToday(), 'requests_per_day' => $perDay,
            'passes' => $passes, 'history' => GarminSync::historyProgress($st), 'child_queue' => count((array)($st['child_queue'] ?? [])),
            'fields_new' => array_values(array_filter($fields, fn($f) => $f['status'] === 'neu')), 'fields_released' => array_values(array_filter($fields, fn($f) => $f['status'] === 'freigegeben')),
            'fields_total' => Aggregator::hasTable('d3_garmin_fields') ? (int)Db::value('SELECT COUNT(*) FROM d3_garmin_fields') : 0,
            'reports' => Aggregator::hasTable('d3_garmin_reports') ? Db::all('SELECT id, day, metric, app_value, note, status, created_at FROM d3_garmin_reports ORDER BY id DESC LIMIT 20') : [],
            'last_error' => $st['last_error'] ?? null, 'fails' => (int)($st['fails'] ?? 0), 'last_passes' => $st['last_passes'] ?? [],
            'interval' => ['day' => Garmin::config()['interval_day_min'], 'night' => Garmin::config()['interval_night_min']],
        ];
    }

    /** Vergleichsansicht: alle Werte eines Tags, so wie die App sie hat (zum Abgleich mit der Garmin-Connect-App) */
    public static function compareDay(string $day): array
    {
        $vals = [];
        foreach (Db::all('SELECT metric, value FROM d3_daily_metrics WHERE day = ?', [$day]) as $r) $vals[$r['metric']] = (float)$r['value'];
        $src = Links::sourcesForDay($day);
        $groups = [];
        foreach (Metrics::all() as $k => $m) {
            if (($m['src'] ?? 'daily') !== 'daily' || !empty($m['learn'])) continue;
            $v = $vals[$k] ?? null;
            $groups[$m['g']][] = ['key' => $k, 'name' => $m['n'], 'value' => $v, 'text' => $v === null ? 'nicht vorhanden' : Metrics::format($k, $v), 'source' => $v === null ? '' : Links::sourceFor($k, $src)];
        }
        $workouts = Db::all('SELECT id, source, activity, start_at, duration_min, distance_km, avg_hr FROM d3_workouts WHERE start_at >= ? AND start_at < ? + INTERVAL 1 DAY ORDER BY start_at', [$day, $day]);
        return ['day' => $day, 'groups' => $groups, 'group_names' => Metrics::GROUPS, 'workouts' => $workouts,
            'raw_types' => Aggregator::hasTable('d3_garmin_raw') ? array_column(Db::all('SELECT DISTINCT dtype FROM d3_garmin_raw WHERE day = ?', [$day]), 'dtype') : []];
    }

    public static function report(string $day, string $metric, string $note): array
    {
        if (!self::isDay($day)) throw new InvalidArgumentException('Ungültiger Tag.');
        if (!Metrics::get($metric)) throw new InvalidArgumentException('Unbekannte Datenart.');
        $v = Db::value('SELECT value FROM d3_daily_metrics WHERE day = ? AND metric = ?', [$day, $metric]);
        Db::run('INSERT INTO d3_garmin_reports (day, metric, app_value, note) VALUES (?,?,?,?)',
            [$day, $metric, $v === null ? 'nicht vorhanden' : Metrics::format($metric, (float)$v), mb_substr(trim($note), 0, 500)]);
        return ['id' => (int)Db::pdo()->lastInsertId()];
    }

    /**
     * Diagnose-Bericht als Text zum Kopieren und Weiterschicken.
     * Er enthält keine Schlüssel, Token oder Messwerte, nur Datenarten, Tage, HTTP-Status und Feldnamen.
     */
    public static function diagnosisText(): array
    {
        $o = self::overview();
        $c = Garmin::config();
        $k = Garmin::keyStatus();
        $L = [];
        $L[] = 'dirks3n Garmin-Diagnose, ' . now()->format('d.m.Y H:i') . ' (Version ' . D3_APP_VERSION . ')';
        $L[] = 'Basis-Adresse: ' . (parse_url((string)$c['base_url'], PHP_URL_HOST) ?: 'fehlt') . ' | Token-Adresse: ' . (($c['token_url'] ?? '') !== '' ? 'vorhanden' : 'fehlt') . ' | Token-Form: ' . ($c['token_style'] ?: 'noch nicht ermittelt');
        $L[] = 'Schlüssel: ' . ($k['has_key'] ? 'gespeichert' : 'fehlt') . ($k['expires'] ? ', läuft ab am ' . $k['expires'] . ' (noch ' . $k['days_left'] . ' Tage)' : ', Ablaufdatum nicht eingetragen');
        $L[] = 'Beschreibung: ' . ($c['spec_name'] ?: 'nicht eingelesen') . ($c['spec_at'] ? ' vom ' . $c['spec_at'] : '') . ', ' . count($c['endpoints']) . ' Abfragen';
        $L[] = 'Takt: tagsüber alle ' . $c['interval_day_min'] . ' Min., nachts alle ' . $c['interval_night_min'] . ' Min. | Abrufe heute: ' . $o['requests_today'];
        $L[] = 'Letzter Erfolg: ' . (GarminSync::state()['last_ok'] ?? 'nie') . ' | Fehler in Folge: ' . $o['fails'] . ($o['last_error'] ? ' | Letzter Fehler: ' . $o['last_error'] : '');
        $L[] = $o['band']['text'];
        $L[] = 'Historie: ' . ($o['history']['done'] ? 'fertig' : $o['history']['pct'] . ' %') . ($o['history']['oldest'] ? ', ältester Tag ' . $o['history']['oldest'] : '');
        $L[] = '';
        $L[] = 'VOLLSTÄNDIGKEIT (letzte ' . self::WINDOW . ' Tage)';
        foreach ($o['matrix'] as $r) {
            $L[] = sprintf('- %s: %s, %d Tage, %d Lücken, zuletzt %s', $r['name'], $r['status'], $r['days'], count($r['gaps']), $r['last_day'] ?? '–')
                . ($r['endpoints'] ? ' | Abfragen: ' . implode('; ', array_map(fn($e) => $e['label'] . ' (' . ($e['status'] ?? 'nie') . ')', $r['endpoints'])) : '');
        }
        $L[] = '';
        $L[] = 'ABFRAGEN';
        foreach ($o['endpoints'] as $e) {
            $L[] = sprintf('- %s %s [%s] Status %s, %s Datensätze, zuletzt %s%s', $e['enabled'] ? '' : '(aus)', $e['path'], $e['kind'], $e['status'] ?? 'nie', $e['records'] ?? '–', $e['at'] ?? 'nie', $e['error'] ? ' | ' . $e['error'] : '');
        }
        $L[] = '';
        $L[] = 'NEUE FELDER (' . count($o['fields_new']) . ' von ' . $o['fields_total'] . ')';
        foreach (array_slice($o['fields_new'], 0, 80) as $f) $L[] = '- ' . $f['dtype'] . ': ' . $f['path'] . ' (' . $f['ftype'] . ', ' . $f['seen'] . '×)';
        $text = implode("\n", $L);
        // Sicherheitsnetz: nie Schlüssel oder Token im Bericht
        foreach (['garmin_key_enc', 'garmin_token_enc'] as $sk) {
            $enc = (string)Settings::get($sk, '');
            if ($enc !== '') { $plain = Crypto::decrypt($enc); if ($plain && str_contains($text, $plain)) $text = str_replace($plain, '[entfernt]', $text); }
        }
        return ['text' => $text];
    }
}
