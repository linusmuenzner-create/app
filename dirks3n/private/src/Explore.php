<?php
/**
 * dirks3n – Update 14, Etappe 3: Daten für den Explorer (Körper-Bereich)
 *  - overview()  alle Datenarten mit letztem Wert, Normalwert, „heute auffällig“, Mini-Verlauf, Favoriten, Befunde
 *  - metric()    Detail einer Datenart: Zeitraum, Normalwert-Band, Min/Max/Schnitt, Vergleich Vorzeitraum, Tagesliste, Verknüpfungen
 *  - day()       ein Tag: Zeitachse, alle Werte mit Quelle, Datenqualität, Befunde, Trainings, vorhandene Rohdaten
 *  - raw()       Garmin-Rohdaten eines Tages (unverändert)
 *  - csv()       Export einer oder zweier Datenarten
 *  - workoutExtra() Aktivität: GPS-Linie, Verlauf, Abschnitte, Zonen, Erholung, ähnliche Aktivitäten
 *  - prefs()     Favoriten, gespeicherte Vergleiche, Startseiten-Karten
 * Werte ohne Daten bleiben null – nie 0.
 */
declare(strict_types=1);

final class Explore
{
    public const RANGES = ['tag' => 1, 'woche' => 7, 'monat' => 30, '3monate' => 91, 'jahr' => 365, 'alles' => 0];

    /** Datenarten, die angezeigt werden (ohne ausgeschaltete optionale) */
    public static function keys(): array
    {
        $opt = (array)Settings::get('explore_opt', []);
        return array_keys(array_filter(Metrics::all(), fn($m) => empty($m['opt']) || !empty($opt[$m['opt']])));
    }

    /** Normalwert und Band (25.–75. Perzentil) aus den 28 Tagen vor $day, nur ab 14 Tagen */
    public static function baseline(array $series, string $day): ?array
    {
        $from = (new DateTimeImmutable($day))->modify('-28 days')->format('Y-m-d');
        $v = array_values(array_filter($series, fn($x, $d) => $d >= $from && $d < $day, ARRAY_FILTER_USE_BOTH));
        if (count($v) < Body::BASE_MIN) return null;
        sort($v);
        $q = function (float $p) use ($v) { $i = $p * (count($v) - 1); $lo = (int)floor($i); $hi = (int)ceil($i); return $v[$lo] + ($v[$hi] - $v[$lo]) * ($i - $lo); };
        return ['value' => round(Body::median($v), 2), 'low' => round($q(0.25), 2), 'high' => round($q(0.75), 2), 'n' => count($v)];
    }

    /** „Heute auffällig“: deutlich außerhalb des eigenen Bands (mehr als eine Bandbreite neben der Kante) */
    public static function unusual(?float $v, ?array $b): ?string
    {
        if ($v === null || !$b) return null;
        $w = max($b['high'] - $b['low'], abs($b['value']) * 0.10, 1e-9);
        if ($v > $b['high'] + $w) return 'hoch';
        if ($v < $b['low'] - $w) return 'niedrig';
        return null;
    }

    /** Summen (Schritte, Trainings, Minuten) sind tagsüber unvollständig und schwanken mit dem Trainingsplan – dafür kein „auffällig“ */
    public static function canBeUnusual(string $k): bool
    {
        $m = Metrics::get($k);
        return $m && $m['agg'] !== 'sum' && $m['g'] !== 'aktivitaet' && !in_array($k, ['body_battery', 'bb_min', 'stress_max', 'learn_min'], true);
    }

    public static function overview(?string $day = null): array
    {
        $day ??= today();
        $keys = self::keys();
        $from = (new DateTimeImmutable($day))->modify('-42 days')->format('Y-m-d');
        $vals = Links::values($from, $day, $keys);
        $favs = array_values(array_intersect((array)Settings::get('explore_favs', []), $keys));
        $items = [];
        foreach ($keys as $k) {
            $m = Metrics::get($k); $s = $vals[$k] ?? [];
            $lastDay = $s ? (string)array_key_last($s) : null;
            $v = $lastDay !== null ? $s[$lastDay] : null;
            $b = $lastDay ? self::baseline($s, $lastDay) : null;
            $spark = [];
            for ($i = 13; $i >= 0; $i--) { $d = (new DateTimeImmutable($day))->modify("-$i days")->format('Y-m-d'); $spark[] = $s[$d] ?? null; }
            $items[] = ['key' => $k, 'name' => $m['n'], 'group' => $m['g'], 'unit' => $m['u'], 'value' => $v, 'text' => $v !== null ? Metrics::format($k, $v) : null, 'day' => $lastDay,
                'stale' => $lastDay !== null && $lastDay < (new DateTimeImmutable($day))->modify('-2 days')->format('Y-m-d'),
                'baseline' => $b, 'unusual' => $lastDay === $day && self::canBeUnusual($k) ? self::unusual($v, $b) : null, 'better' => $m['better'], 'spark' => $spark, 'fav' => in_array($k, $favs, true)];
        }
        return ['day' => $day, 'groups' => Metrics::GROUPS, 'items' => $items, 'favs' => $favs, 'insights' => Insights::forDay($day), 'insights_state' => Insights::readiness($day),
            'load' => Links::loadControl($day), 'quality' => Links::quality($day)];
    }

    /** Zeitraum [from, to] für einen Bereich (alles = ab dem ältesten Wert) */
    public static function span(string $range, string $end, string $key): array
    {
        $n = self::RANGES[$range] ?? 30;
        if ($n === 0) {
            $m = Metrics::get($key);
            $first = null;
            if ($m && $m['src'] === 'daily') $first = Db::value('SELECT MIN(day) FROM d3_daily_metrics WHERE metric = ?', [$key]);
            elseif ($m && str_starts_with($m['src'], 'tk:') && Aggregator::hasTable('d3_tag_kennzahlen')) $first = Db::value('SELECT MIN(day) FROM d3_tag_kennzahlen');
            $from = $first ?: (new DateTimeImmutable($end))->modify('-364 days')->format('Y-m-d');
            if ($from < (new DateTimeImmutable($end))->modify('-1095 days')->format('Y-m-d')) $from = (new DateTimeImmutable($end))->modify('-1095 days')->format('Y-m-d');
            return [$from, $end];
        }
        return [(new DateTimeImmutable($end))->modify('-' . ($n - 1) . ' days')->format('Y-m-d'), $end];
    }

    private static function stats(array $v): array
    {
        $x = array_values($v);
        if (!$x) return ['n' => 0, 'min' => null, 'max' => null, 'avg' => null, 'sum' => null];
        return ['n' => count($x), 'min' => min($x), 'max' => max($x), 'avg' => round(array_sum($x) / count($x), 2), 'sum' => round(array_sum($x), 2),
            'min_day' => array_search(min($x), $v, true), 'max_day' => array_search(max($x), $v, true)];
    }

    public static function metric(string $key, string $range = 'monat', ?string $end = null, ?string $compare = null): array
    {
        $m = Metrics::get($key);
        if (!$m) throw new InvalidArgumentException('Unbekannte Datenart');
        $end ??= today();
        $range = isset(self::RANGES[$range]) ? $range : 'monat';
        $out = ['key' => $key, 'meta' => Metrics::forClient()[$key], 'range' => $range, 'end' => $end];
        $names = fn(array $ks) => array_values(array_filter(array_map(fn($k) => ($mm = Metrics::get($k)) ? ['key' => $k, 'name' => $mm['n']] : null, $ks)));
        $out['by'] = $names($m['by']); $out['affects'] = $names($m['to']);
        // „Tag“: Tagesverlauf, wenn es Minutenwerte gibt
        if ($range === 'tag') {
            $tl = Links::dayTimeline($end, 5);
            $track = null;
            foreach ($tl['tracks'] as $t) if (!empty($m['intra']) && ($t['key'] === $m['intra'] || ($m['intra'] === 'steps_15' && $t['key'] === 'steps'))) $track = $t;
            $v = Links::values($end, $end, [$key])[$key][$end] ?? null;
            $out += ['intraday' => $track, 'value' => $v, 'text' => $v !== null ? Metrics::format($key, $v) : null, 'series' => [], 'stats' => self::stats($v !== null ? [$end => $v] : []), 'source' => Links::sourceFor($key, Links::sourcesForDay($end))];
            return $out;
        }
        [$from, $to] = self::span($range, $end, $key);
        $len = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        $pFrom = (new DateTimeImmutable($from))->modify("-$len days")->format('Y-m-d');
        $pTo = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        $keys = array_values(array_unique(array_filter([$key, $compare && Metrics::get($compare) ? $compare : null])));
        $all = Links::values((new DateTimeImmutable($pFrom))->modify('-28 days')->format('Y-m-d'), $to, $keys);
        $cur = array_filter($all[$key], fn($d) => $d >= $from && $d <= $to, ARRAY_FILTER_USE_KEY);
        $prev = array_filter($all[$key], fn($d) => $d >= $pFrom && $d <= $pTo, ARRAY_FILTER_USE_KEY);
        $st = self::stats($cur); $ps = self::stats($prev);
        $base = self::baseline($all[$key], (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d'));
        $agg = in_array($m['agg'], ['sum'], true) || in_array($key, ['training_min', 'training_load', 'strength_min', 'workouts', 'yoga_min', 'run_km', 'learn_min'], true) ? 'sum' : 'avg';
        $cmpVal = fn($s) => $s['n'] ? ($agg === 'sum' ? $s['sum'] : $s['avg']) : null;
        $delta = $cmpVal($st) !== null && $cmpVal($ps) !== null ? round($cmpVal($st) - $cmpVal($ps), 2) : null;
        // Tagesreihe mit Lücken als null (nie 0)
        $days = []; $series = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) { $k = $d->format('Y-m-d'); $days[] = $k; $series[] = $cur[$k] ?? null; }
        $list = [];
        foreach (array_reverse($cur, true) as $d => $v) $list[] = ['day' => $d, 'value' => $v, 'text' => Metrics::format($key, $v)];
        $out += ['from' => $from, 'to' => $to, 'days' => $days, 'series' => $series, 'stats' => $st, 'prev' => ['from' => $pFrom, 'to' => $pTo] + $ps, 'agg' => $agg, 'delta' => $delta,
            'baseline' => $base, 'list' => array_slice($list, 0, 400),
            'source' => self::sourceSummary($key, $from, $to)];
        if (count($keys) > 1) {
            $c = $keys[1];
            $out['compare'] = ['key' => $c, 'meta' => Metrics::forClient()[$c], 'series' => array_map(fn($d) => $all[$c][$d] ?? null, $days)];
            $out['compare']['pattern'] = Links::pattern(Links::pairs($cur, array_filter($all[$c], fn($d) => $d >= $from && $d <= $to, ARRAY_FILTER_USE_KEY)), $split = (float)($base['value'] ?? ($st['avg'] ?? 0)), $m['n'] . ' über ' . Metrics::format($key, $split), Metrics::get($c)['n'], ['key' => $c], $key);
        }
        return $out;
    }

    /** Quellen einer Datenart im Zeitraum */
    public static function sourceSummary(string $key, string $from, string $to): array
    {
        $m = Metrics::get($key);
        if (!$m || $m['src'] !== 'daily') return [Links::sourceFor($key, [])];
        $raw = ['sleep_min' => 'sleep', 'hr_avg' => 'heart_rate'][$key] ?? $key;
        $rows = Db::all('SELECT source, COUNT(*) n FROM d3_health_samples WHERE metric = ? AND start_at >= ? AND start_at <= ? GROUP BY source ORDER BY n DESC', [$raw, "$from 00:00:00", "$to 23:59:59"]);
        if ($rows) return array_map(fn($r) => Catalog::sourceLabel((string)$r['source']), $rows);
        return [Links::sourceFor($key, [])];
    }

    public static function day(string $day): array
    {
        $keys = self::keys();
        $vals = Links::values((new DateTimeImmutable($day))->modify('-29 days')->format('Y-m-d'), $day, $keys);
        $src = Links::sourcesForDay($day);
        $groups = [];
        foreach ($keys as $k) {
            if (!isset($vals[$k][$day])) continue;
            $m = Metrics::get($k); $v = $vals[$k][$day];
            $b = self::baseline($vals[$k], $day);
            $groups[$m['g']][] = ['key' => $k, 'name' => $m['n'], 'value' => $v, 'text' => Metrics::format($k, $v), 'source' => Links::sourceFor($k, $src), 'baseline' => $b, 'unusual' => self::canBeUnusual($k) ? self::unusual($v, $b) : null];
        }
        $raw = Aggregator::hasTable('d3_garmin_raw') ? Db::all('SELECT dtype, COUNT(*) n, MAX(fetched_at) last FROM d3_garmin_raw WHERE day = ? GROUP BY dtype ORDER BY dtype', [$day]) : [];
        $prev = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        return ['day' => $day, 'prev' => $prev, 'next' => $next <= today() ? $next : null, 'timeline' => Links::dayTimeline($day), 'groups' => $groups, 'group_names' => Metrics::GROUPS,
            'quality' => Links::quality($day), 'insights' => Insights::forDay($day), 'raw' => array_map(fn($r) => ['dtype' => $r['dtype'], 'label' => Garmin::CATEGORIES[$r['dtype']][0] ?? $r['dtype'], 'n' => (int)$r['n'], 'last' => $r['last']], $raw),
            'readiness' => Readiness::forDay($day)['card'] ?? null];
    }

    public static function raw(string $day, ?string $dtype = null): array
    {
        if (!Aggregator::hasTable('d3_garmin_raw')) return ['day' => $day, 'items' => []];
        $rows = Db::all('SELECT dtype, endpoint, natural_id, fetched_at, json FROM d3_garmin_raw WHERE day = ?' . ($dtype ? ' AND dtype = ?' : '') . ' ORDER BY dtype, natural_id LIMIT 60', $dtype ? [$day, $dtype] : [$day]);
        return ['day' => $day, 'dtype' => $dtype, 'items' => array_map(fn($r) => ['dtype' => $r['dtype'], 'label' => Garmin::CATEGORIES[$r['dtype']][0] ?? $r['dtype'], 'endpoint' => $r['endpoint'], 'id' => $r['natural_id'], 'fetched_at' => $r['fetched_at'],
            'json' => json_decode((string)$r['json'], true) ?? (string)$r['json']], $rows)];
    }

    /** CSV (Semikolon, deutsches Komma) – Tage ohne Wert bleiben leer */
    public static function csv(string $key, string $range, ?string $end = null, ?string $compare = null): array
    {
        $d = self::metric($key, $range === 'tag' ? 'woche' : $range, $end, $compare);
        $num = fn($v) => $v === null ? '' : str_replace('.', ',', (string)round((float)$v, 3));
        $head = ['Datum', $d['meta']['n'] . ($d['meta']['u'] ? ' (' . $d['meta']['u'] . ')' : '')];
        if (!empty($d['compare'])) $head[] = $d['compare']['meta']['n'] . ($d['compare']['meta']['u'] ? ' (' . $d['compare']['meta']['u'] . ')' : '');
        $lines = [implode(';', $head)];
        foreach ($d['days'] as $i => $day) {
            $row = [$day, $num($d['series'][$i])];
            if (!empty($d['compare'])) $row[] = $num($d['compare']['series'][$i]);
            $lines[] = implode(';', $row);
        }
        return ['filename' => 'dirks3n-' . $key . ($compare ? '-' . $compare : '') . '-' . $d['from'] . '-bis-' . $d['to'] . '.csv', 'csv' => "\u{FEFF}" . implode("\r\n", $lines) . "\r\n"];
    }

    // ------------------------------------------------------------------ Aktivität
    public static function workoutExtra(int $id): ?array
    {
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) return null;
        $det = json_decode((string)$w['details_json'], true) ?: [];
        $zb = Analysis::hrZoneBounds();
        $zones = Links::workoutZones($w, $zb['bounds']);
        // ähnliche Aktivitäten: gleiche Art, Dauer/Distanz ±30 %, die letzten 180 Tage
        $sim = [];
        $rows = Db::all('SELECT id, activity, start_at, duration_min, distance_km, avg_hr, details_json FROM d3_workouts WHERE activity = ? AND id <> ? AND start_at >= ? ORDER BY start_at DESC LIMIT 200',
            [$w['activity'], $id, (new DateTimeImmutable($w['start_at']))->modify('-180 days')->format('Y-m-d')]);
        foreach ($rows as $r) {
            $okDur = (float)$w['duration_min'] > 0 && abs((float)$r['duration_min'] - (float)$w['duration_min']) <= 0.3 * (float)$w['duration_min'];
            $okDist = $w['distance_km'] === null || ($r['distance_km'] !== null && abs((float)$r['distance_km'] - (float)$w['distance_km']) <= 0.3 * max(0.1, (float)$w['distance_km']));
            if (!$okDur || !$okDist) continue;
            $rd = json_decode((string)$r['details_json'], true) ?: [];
            $sim[] = ['id' => (int)$r['id'], 'day' => substr($r['start_at'], 0, 10), 'min' => round((float)$r['duration_min']), 'km' => $r['distance_km'] !== null ? round((float)$r['distance_km'], 2) : null,
                'hr' => $r['avg_hr'] !== null ? (int)round((float)$r['avg_hr']) : null, 'pace_s' => $rd['pace_s'] ?? null];
            if (count($sim) >= 8) break;
        }
        $hrs = array_filter(array_column($sim, 'hr')); $paces = array_filter(array_column($sim, 'pace_s'));
        return ['id' => $id, 'track' => $det['track'] ?? null, 'series' => $det['series'] ?? null, 'splits' => $det['splits'] ?? null, 'laps' => $det['laps'] ?? null,
            'zones' => $zones ? array_map(fn($z, $min, $b) => ['zone' => $z[0], 'label' => $z[1], 'from_bpm' => $b, 'minutes' => $min], Analysis::ZONES, $zones, $zb['bounds']) : null, 'zone_method' => $zb['method'],
            'facts' => array_filter(['te_aerobic' => $det['te_aerobic'] ?? null, 'te_anaerobic' => $det['te_anaerobic'] ?? null, 'te_label' => $det['te_label'] ?? null, 'load' => $det['load'] ?? null, 'recovery_h' => $det['recovery_h'] ?? null,
                'max_hr' => $det['max_hr'] ?? null, 'cadence' => $det['cadence'] ?? null, 'stride_cm' => $det['stride_cm'] ?? null, 'elev_m' => $det['elev_m'] ?? null, 'power' => $det['power'] ?? null, 'vo2max' => $det['vo2max'] ?? null, 'device' => $det['device'] ?? null], fn($v) => $v !== null),
            'recovery' => Links::recovery($id), 'similar' => $sim,
            'similar_avg' => ['hr' => $hrs ? (int)round(array_sum($hrs) / count($hrs)) : null, 'pace_s' => $paces ? (int)round(array_sum($paces) / count($paces)) : null, 'n' => count($sim)],
            'source' => Catalog::sourceLabel((string)$w['source'])];
    }

    // ------------------------------------------------------------------ Einstellungen des Explorers
    public static function prefs(array $in = null): array
    {
        $keys = self::keys();
        if ($in !== null) {
            if (isset($in['favs'])) Settings::set('explore_favs', array_values(array_slice(array_intersect(array_map('strval', (array)$in['favs']), $keys), 0, 12)));
            if (isset($in['views'])) {
                $views = [];
                foreach (array_slice((array)$in['views'], 0, 20) as $v) {
                    if (!is_array($v) || !Metrics::get((string)($v['a'] ?? '')) || !Metrics::get((string)($v['b'] ?? ''))) continue;
                    $views[] = ['a' => (string)$v['a'], 'b' => (string)$v['b'], 'range' => isset(self::RANGES[$v['range'] ?? '']) ? $v['range'] : 'monat', 'name' => mb_substr(trim((string)($v['name'] ?? '')), 0, 60)];
                }
                Settings::set('explore_views', $views);
            }
            if (isset($in['opt'])) Settings::set('explore_opt', array_filter(['cycle' => !empty($in['opt']['cycle'])]));
            if (isset($in['heute'])) Settings::set('heute_layout', self::cleanLayout((array)$in['heute']));
        }
        return ['favs' => array_values(array_intersect((array)Settings::get('explore_favs', []), $keys)), 'views' => (array)Settings::get('explore_views', []),
            'opt' => (array)Settings::get('explore_opt', []), 'heute' => self::layout()];
    }

    // Startseite: Blöcke 1–4 fest, 5–7 ein-/ausblendbar; 3 Mini-Kennzahlen wählbar
    public const HEUTE_OPTIONAL = ['lernen', 'auffaellig', 'woche'];
    public const HEUTE_MINI_DEFAULT = ['sleep_min', 'body_battery', 'hrv'];

    public static function layout(): array
    {
        return self::cleanLayout((array)Settings::get('heute_layout', []));
    }

    public static function cleanLayout(array $l): array
    {
        $hidden = array_values(array_intersect((array)($l['hidden'] ?? []), self::HEUTE_OPTIONAL));
        $mini = array_values(array_slice(array_unique(array_filter((array)($l['mini'] ?? []), fn($k) => Metrics::get((string)$k) !== null)), 0, 3));
        if (count($mini) < 3) $mini = array_values(array_slice(array_unique(array_merge($mini, self::HEUTE_MINI_DEFAULT, ['resting_hr', 'steps'])), 0, 3));
        $week = Metrics::get((string)($l['week'] ?? '')) ? (string)$l['week'] : 'sleep_min';
        return ['hidden' => $hidden, 'mini' => $mini, 'week' => $week];
    }

    // ------------------------------------------------------------------ Startseite (Update 14, Etappe 4)
    /** Sync-Punkt: grün bis 2 h, gelb bis 12 h, sonst rot (grau = noch nie Daten) */
    public static function syncState(?string $last, ?string $now = null): array
    {
        if (!$last) return ['level' => 'grau', 'at' => null, 'min' => null];
        $min = (int)floor(((new DateTimeImmutable($now ?? 'now'))->getTimestamp() - (new DateTimeImmutable($last))->getTimestamp()) / 60);
        return ['level' => $min <= 120 ? 'gruen' : ($min <= 720 ? 'gelb' : 'rot'), 'at' => $last, 'min' => max(0, $min)];
    }

    /** Tagesplan: Termine, Lernblöcke, Trainings – nach Uhrzeit, Überschneidungen markiert */
    public static function agenda(array $events, array $sessions, array $workouts): array
    {
        $items = []; $allDay = [];
        foreach ($events as $e) {
            if (!empty($e['all_day'])) { $allDay[] = ['title' => $e['title'], 'kind' => 'termin']; continue; }
            $isTrain = str_starts_with((string)($e['category'] ?? ''), 'football') || ($e['category'] ?? '') === 'sport';
            $items[] = ['start' => $e['start'], 'end' => $e['end'], 'title' => $e['title'], 'kind' => $isTrain ? 'training' : 'termin', 'link' => '#/kalender', 'sub' => $e['location'] ?? '', 'status' => null];
        }
        foreach ($sessions as $s) {
            if (in_array($s['kind'] ?? '', ['pause'], true) || ($s['status'] ?? '') === 'verpasst' || empty($s['time'])) continue;
            $end = date('H:i', strtotime('2000-01-01 ' . $s['time']) + 60 * (int)$s['minutes']);
            $items[] = ['start' => $s['time'], 'end' => $end, 'title' => $s['title'] ?: ($s['kind_name'] ?? 'Lernblock'), 'kind' => 'lernen', 'link' => '#/lernen', 'sub' => ($s['kind_name'] ?? '') . ' · ' . (int)$s['minutes'] . ' min', 'status' => $s['status'], 'id' => $s['id']];
        }
        foreach ($workouts as $w) {
            if (empty($w['start'])) continue;
            $end = date('H:i', strtotime('2000-01-01 ' . $w['start']) + 60 * (int)round((float)($w['duration_min'] ?? 0)));
            $items[] = ['start' => $w['start'], 'end' => $end, 'title' => $w['activity'], 'kind' => 'erledigt', 'link' => '#/training/w/' . $w['id'], 'sub' => round((float)($w['duration_min'] ?? 0)) . ' min erledigt', 'status' => 'erledigt'];
        }
        usort($items, fn($a, $b) => strcmp($a['start'], $b['start']) ?: strcmp($a['end'], $b['end']));
        // Überschneidungen (nur Geplantes, nicht schon Erledigtes)
        $n = count($items);
        for ($i = 0; $i < $n; $i++) {
            $items[$i]['conflict'] = $items[$i]['conflict'] ?? false;
            if ($items[$i]['kind'] === 'erledigt' || $items[$i]['status'] === 'erledigt') continue;
            for ($j = $i + 1; $j < $n; $j++) {
                if ($items[$j]['kind'] === 'erledigt' || $items[$j]['status'] === 'erledigt') continue;
                if ($items[$j]['start'] < $items[$i]['end'] && $items[$i]['start'] < $items[$j]['end']) { $items[$i]['conflict'] = true; $items[$j]['conflict'] = true; }
            }
        }
        return ['items' => $items, 'all_day' => $allDay, 'conflicts' => count(array_filter($items, fn($x) => $x['conflict']))];
    }

    /** Training heute: Wie geplant / Reduzieren / Erholung aus der Bereitschaft – Pflichteinheiten bleiben, nur ein Hinweis */
    public static function trainingAdvice(?int $score, bool $duty, bool $train): ?array
    {
        if ($score === null) return ['key' => null, 'label' => 'Ohne Bereitschaft keine Empfehlung', 'text' => 'Es fehlen Schlaf oder HRV mit Normalwert. Trainiere nach Gefühl.'];
        if (!$train) return ['key' => 'erholung', 'label' => 'Ruhetag', 'text' => 'Heute ist kein Training geplant.'];
        $key = $score >= 70 ? 'wie_geplant' : ($score >= 50 ? 'reduzieren' : 'erholung');
        $label = ['wie_geplant' => 'Wie geplant', 'reduzieren' => 'Reduzieren', 'erholung' => 'Erholung'][$key];
        $text = ['wie_geplant' => 'Deine Werte passen zum Plan.', 'reduzieren' => 'Etwa ein Drittel weniger Umfang oder eine Stufe leichter.', 'erholung' => 'Locker bewegen, Mobility oder ganz frei.'][$key];
        if ($duty && $key !== 'wie_geplant') $text = 'Pflichteinheit aus dem Vereinsplan: Sie bleibt unverändert. Hör auf deinen Körper und sag dem Trainer Bescheid, wenn es dir nicht gut geht.';
        return ['key' => $key, 'label' => $label, 'text' => $text, 'duty' => $duty];
    }

    public static function heute(string $day, array $events, array $sessions, array $workouts, ?array $dec, ?int $score): array
    {
        $layout = self::layout();
        $keys = array_values(array_unique(array_merge($layout['mini'], [$layout['week']])));
        $from = (new DateTimeImmutable($day))->modify('-35 days')->format('Y-m-d');
        $vals = Links::values($from, $day, $keys);
        $mini = [];
        foreach ($layout['mini'] as $k) {
            $m = Metrics::get($k); $s = $vals[$k] ?? []; $v = $s[$day] ?? null;
            $b = self::baseline($s, $day);
            $mini[] = ['key' => $k, 'name' => $m['n'], 'value' => $v, 'text' => $v !== null ? Metrics::format($k, $v) : null, 'baseline' => $b,
                'cmp' => $v !== null && $b ? ($v > $b['high'] ? 'über normal' : ($v < $b['low'] ? 'unter normal' : 'normal')) : null];
        }
        $wk = $layout['week']; $wm = Metrics::get($wk); $week = [];
        for ($i = 6; $i >= 0; $i--) { $d = (new DateTimeImmutable($day))->modify("-$i days")->format('Y-m-d'); $v = $vals[$wk][$d] ?? null; $week[] = ['day' => $d, 'value' => $v, 'text' => $v !== null ? Metrics::format($wk, $v) : null]; }
        $garminRaw = Aggregator::hasTable('d3_garmin_raw') ? Db::value('SELECT MAX(fetched_at) FROM d3_garmin_raw') : null;
        $other = Db::value("SELECT MAX(received_at) FROM d3_sync_log WHERE kind IN ('google','google_fast','health','lyfta')");
        $last = max((string)$garminRaw, (string)$other) ?: null;
        // Update 15: Garmin-Daten zählen ab dem Zeitpunkt, an dem das Band zuletzt synchronisiert hat (nicht ab dem Abruf)
        $band = GarminSync::configured() ? GarminSync::bandSync() : null;
        if ($band && !empty($band['ts'])) $last = max((string)$other, (string)$band['ts']) ?: null;
        $det = $dec['details'] ?? [];
        return ['layout' => $layout, 'mini' => $mini, 'week' => ['key' => $wk, 'name' => $wm['n'], 'meta' => Metrics::forClient()[$wk], 'days' => $week],
            'insights' => array_slice(Insights::forDay($day), 0, 3), 'quality' => Links::quality($day), 'sync' => self::syncState($last),
            'garmin' => ['configured' => GarminSync::configured(), 'light' => GarminSync::light(), 'band' => $band],
            'agenda' => self::agenda($events, $sessions, $workouts),
            'advice' => $dec === null ? null : self::trainingAdvice($score, !empty($det['plan_unit']['duty']) && empty($det['plan_unit']['skipped']), (bool)($dec['train'] ?? false)),
            'metrics' => array_map(fn($m) => ['key' => $m['key'], 'n' => $m['n']], array_values(Metrics::forClient()))];
    }
}
