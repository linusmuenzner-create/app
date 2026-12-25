<?php
/**
 * dirks3n – Update 14, Etappe 2: Verknüpfungen zwischen den Daten (deterministisch, ohne KI, getestet in tests/explorer.php)
 *
 *  - values()      Tageswerte für jede Datenart der Registry, egal woher (Tageswerte, Tageskennzahlen, Lerndaten)
 *  - dayTimeline() 24 Stunden mit Spuren: Puls, Stress, Body Battery, Schritte, Schlaf, Training, Kraft, Yoga, Lernen, Mahlzeiten, Notiz
 *  - recovery()    Erholungsrechnung für ein Training: Body Battery vorher/nachher, Ruhepuls und HRV der nächsten Nacht gegen den Normalwert
 *  - patterns()    Schlaf gegen Stress, Body Battery morgens, Training, Lernen – nur ab 14 Datenpunkten, immer als Muster, nie als Ursache
 *  - loadControl() Belastungssteuerung: Verhältnis akut/chronisch, Wochenrampe, Pulszonen-Verteilung, harte Tage in Folge
 *  - quality()     Datenqualität eines Tages (was fehlt, statt Nullen)
 *  - sourceFor()   Woher ein Tageswert kommt (Ein Datensatz, eine Wahrheit)
 *
 * Zeiten: alle Zeitstempel sind Ortszeit (Europe/Berlin), so wie GarminSync sie speichert. Die Zeitachse rechnet in
 * Minuten seit Mitternacht der Wanduhr. Am Tag der Umstellung auf Sommerzeit fehlt 2:00–3:00, bei der Rückstellung
 * liegen die doppelten Minuten von 2:00–3:00 übereinander (die Minutenwerte werden dort gemittelt).
 */
declare(strict_types=1);

final class Links
{
    public const PATTERN_MIN = 14;
    public const HARD_LOAD_FACTOR = 1.5;   // harter Tag: Last ≥ 1,5 × 28-Tage-Schnitt der Trainingstage …
    public const HARD_ZONE_MIN = 20;       // … oder ≥ 20 min in Zone 4–5 … oder aerober Trainingseffekt ≥ 4,0
    public const HARD_STREAK_WARN = 3;

    // ------------------------------------------------------------------ Werte aus allen Quellen
    /** @return array<string, array<string, float>> [key => [day => value]] */
    public static function values(string $from, string $to, array $keys): array
    {
        $out = array_fill_keys($keys, []);
        $daily = []; $tk = []; $learn = [];
        foreach ($keys as $k) {
            $m = Metrics::get($k);
            if (!$m) continue;
            if (str_starts_with($m['src'], 'tk:')) $tk[$k] = substr($m['src'], 3);
            elseif ($m['src'] === 'learn') $learn[] = $k;
            else $daily[] = $k;
        }
        if ($daily) foreach (Aggregator::series($from, $to, $daily) as $k => $s) $out[$k] = $s;
        if ($tk && Aggregator::hasTable('d3_tag_kennzahlen')) {
            $cols = array_unique(array_values($tk));
            foreach (Db::all('SELECT day, ' . implode(', ', $cols) . ' FROM d3_tag_kennzahlen WHERE day BETWEEN ? AND ? ORDER BY day', [$from, $to]) as $r) {
                foreach ($tk as $k => $col) if ($r[$col] !== null) $out[$k][$r['day']] = (float)$r[$col];
            }
        }
        if ($learn) {
            $l = self::learnValues($from, $to);
            foreach ($learn as $k) $out[$k] = $l[$k] ?? [];
        }
        return $out;
    }

    /** Lernzeit (erledigte Blöcke) und Testergebnis (Tage mit ≥ 5 Antworten) je Tag */
    public static function learnValues(string $from, string $to): array
    {
        $out = ['learn_min' => [], 'learn_pct' => []];
        if (Aggregator::hasTable('d3_tms_sessions')) {
            foreach (Db::all("SELECT day, SUM(COALESCE(NULLIF(used_min, 0), minutes)) m FROM d3_tms_sessions WHERE status = 'erledigt' AND day BETWEEN ? AND ? GROUP BY day", [$from, $to]) as $r) $out['learn_min'][$r['day']] = (float)$r['m'];
        }
        if (Aggregator::hasTable('d3_nw_answers')) {
            foreach (Db::all("SELECT day, SUM(result = 'richtig') ok, COUNT(*) n FROM d3_nw_answers WHERE day BETWEEN ? AND ? GROUP BY day HAVING n >= 5", [$from, $to]) as $r) $out['learn_pct'][$r['day']] = round((int)$r['ok'] / (int)$r['n'] * 100, 1);
        }
        ksort($out['learn_min']); ksort($out['learn_pct']);
        return $out;
    }

    // ------------------------------------------------------------------ Tageszeitachse
    private static function mod(string $dt, string $day): int
    {
        // Minuten seit Mitternacht (Wanduhr), auf den Tag begrenzt
        if (substr($dt, 0, 10) < $day) return 0;
        if (substr($dt, 0, 10) > $day) return 1440;
        return (int)substr($dt, 11, 2) * 60 + (int)substr($dt, 14, 2);
    }

    /** Länge des Kalendertags in Stunden (23 bei Umstellung auf Sommerzeit, 25 bei Rückstellung) */
    public static function dayHours(string $day): int
    {
        $tz = new DateTimeZone('Europe/Berlin');
        $a = new DateTimeImmutable("$day 00:00:00", $tz);
        return (int)round(($a->modify('+1 day')->getTimestamp() - $a->getTimestamp()) / 3600);
    }

    /** Minutenwerte eines Tages in Eimer zu $res Minuten (Mittel oder Summe) */
    private static function intraTrack(string $metric, string $day, int $res, bool $sum = false): array
    {
        if (!Aggregator::hasTable('d3_intraday')) return [];
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $rows = Db::all('SELECT ts, value FROM d3_intraday WHERE metric = ? AND ts >= ? AND ts < ? ORDER BY ts', [$metric, "$day 00:00:00", "$next 00:00:00"]);
        $b = [];
        foreach ($rows as $r) { $k = intdiv(self::mod($r['ts'], $day), $res) * $res; $b[$k][] = (float)$r['value']; }
        $out = [];
        foreach ($b as $k => $v) $out[] = [$k, round($sum ? array_sum($v) : array_sum($v) / count($v), 1)];
        return $out;
    }

    public static function dayTimeline(string $day, int $res = 5): array
    {
        $res = in_array($res, [1, 5, 15], true) ? $res : 5;
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $from = "$day 00:00:00"; $to = "$next 00:00:00";
        $tracks = [];
        $add = function (string $key, string $label, string $kind, array $data, string $unit = '', ?string $source = null, ?string $link = null, array $extra = []) use (&$tracks) {
            $tracks[] = ['key' => $key, 'label' => $label, 'kind' => $kind, 'unit' => $unit, 'data' => $data, 'empty' => !$data, 'source' => $source, 'link' => $link] + $extra;
        };

        // Puls: Garmin-Minutenwerte, sonst Fitbit-5-Minuten-Werte
        $hr = self::intraTrack('hr', $day, $res); $hrSrc = 'Garmin Personal API';
        if (!$hr) {
            $b = [];
            foreach (Db::all('SELECT ts, bpm_avg FROM d3_heart_rate WHERE ts >= ? AND ts < ? ORDER BY ts', [$from, $to]) as $r) $b[intdiv(self::mod($r['ts'], $day), $res) * $res][] = (float)$r['bpm_avg'];
            foreach ($b as $k => $v) $hr[] = [$k, round(array_sum($v) / count($v), 1)];
            $hrSrc = $hr ? 'Fitbit (Google)' : null;
        }
        $add('hr', 'Puls', 'line', $hr, 'bpm', $hrSrc, '#/koerper/m/hr_avg');
        $st = self::intraTrack('stress', $day, $res);
        $add('stress', 'Stress', 'line', $st, '', $st ? 'Garmin Personal API' : null, '#/koerper/m/stress', ['max' => 100]);
        $bb = self::intraTrack('body_battery', $day, $res);
        $add('body_battery', 'Body Battery', 'line', $bb, '', $bb ? 'Garmin Personal API' : null, '#/koerper/m/body_battery', ['max' => 100]);
        $steps = self::intraTrack('steps_15', $day, 15, true); $stepSrc = 'Garmin Personal API'; $stepRes = 15;
        if (!$steps) { $steps = self::intraTrack('steps_hour', $day, 60, true); $stepSrc = 'Fitbit (Google)'; $stepRes = 60; }
        $add('steps', 'Schritte', 'bars', $steps, 'Schritte', $steps ? $stepSrc : null, '#/koerper/m/steps', ['res' => $stepRes]);

        // Schlaf: Phasen der besten Quelle, die den Tag berühren (Nacht davor und Abend)
        $rows = Db::all("SELECT start_at, end_at, text_value, source FROM d3_health_samples WHERE metric = 'sleep' AND start_at < ? AND end_at > ? AND text_value <> 'inbed' ORDER BY start_at", [$to, $from]);
        $best = Aggregator::bestSource(array_column($rows, 'source'));
        $sleep = [];
        foreach ($rows as $r) if ($r['source'] === $best) $sleep[] = ['a' => self::mod($r['start_at'], $day), 'b' => self::mod($r['end_at'], $day), 'stage' => $r['text_value'] ?: 'asleep', 'start' => $r['start_at'], 'end' => $r['end_at']];
        $add('sleep', 'Schlaf', 'segments', array_values(array_filter($sleep, fn($s) => $s['b'] > $s['a'])), '', $best ? Catalog::sourceLabel($best) : null, '#/koerper/m/sleep_min');

        // Trainings (ohne Doppelte), aufgeteilt in Ausdauer, Kraft (Lyfta), Mobility/Yoga
        $groups = ['training' => [], 'strength' => [], 'yoga' => []];
        foreach (Aggregator::dedupedWorkouts($from, $to) as $w) {
            $g = $w['category'] === 'strength' ? 'strength' : ($w['category'] === 'mobility' ? 'yoga' : 'training');
            $groups[$g][] = ['a' => self::mod($w['start_at'], $day), 'b' => max(self::mod($w['start_at'], $day) + 1, self::mod($w['end_at'], $day)), 'id' => (int)$w['id'], 'title' => $w['activity'],
                'start' => $w['start_at'], 'end' => $w['end_at'], 'min' => round((float)$w['duration_min']), 'km' => $w['distance_km'] !== null ? round((float)$w['distance_km'], 2) : null,
                'hr' => $w['avg_hr'] !== null ? (int)round((float)$w['avg_hr']) : null, 'source' => Catalog::sourceLabel((string)$w['source']), 'link' => '#/training/w/' . (int)$w['id']];
        }
        $add('training', 'Training', 'segments', $groups['training'], '', null, '#/training');
        $add('strength', 'Kraft (Lyfta)', 'segments', $groups['strength'], '', null, '#/training');
        $add('yoga', 'Mobility und Yoga', 'segments', $groups['yoga'], '', null, '#/yoga');

        // Lernblöcke: erledigt mit Uhrzeit, geplante gestrichelt; ohne Uhrzeit nur in der Liste
        $learn = []; $untimed = [];
        if (Aggregator::hasTable('d3_tms_sessions')) {
            foreach (Db::all('SELECT id, start_time, minutes, used_min, status, title, kind, done_at FROM d3_tms_sessions WHERE day = ? ORDER BY start_time', [$day]) as $r) {
                $min = (int)($r['used_min'] ?: $r['minutes']);
                $item = ['title' => $r['title'] ?: 'Lernblock', 'status' => $r['status'], 'min' => $min, 'kind' => $r['kind']];
                if ($r['start_time']) { $a = (int)substr($r['start_time'], 0, 2) * 60 + (int)substr($r['start_time'], 3, 2); $learn[] = $item + ['a' => $a, 'b' => min(1440, $a + $min)]; }
                else $untimed[] = $item;
            }
        }
        $add('learn', 'Lernen', 'segments', $learn, '', $learn || $untimed ? 'dirks3n (Lernplan)' : null, '#/lernen', ['untimed' => $untimed]);

        $meals = [];
        if (Aggregator::hasTable('d3_nutrition')) {
            foreach (Db::all('SELECT eaten_at, label, kcal, protein_g FROM d3_nutrition WHERE day = ? ORDER BY eaten_at', [$day]) as $r) $meals[] = ['at' => self::mod($r['eaten_at'], $day), 'title' => $r['label'] ?: 'Mahlzeit', 'kcal' => (int)$r['kcal'], 'protein' => round((float)$r['protein_g'])];
        }
        $add('meals', 'Mahlzeiten', 'points', $meals, '', $meals ? 'dirks3n (Ernährung)' : null, '#/ernaehrung');

        $note = Aggregator::hasTable('d3_day_log') ? Db::one('SELECT mood, energy, line, water_ml FROM d3_day_log WHERE day = ?', [$day]) : null;
        $noteData = $note && ($note['mood'] !== null || $note['energy'] !== null || trim((string)$note['line']) !== '') ? [['mood' => $note['mood'] !== null ? (int)$note['mood'] : null, 'energy' => $note['energy'] !== null ? (int)$note['energy'] : null, 'line' => (string)$note['line']]] : [];
        $add('note', 'Notiz und Stimmung', 'day', $noteData, '', $noteData ? 'dirks3n (Tagebuch)' : null, '#/heute');

        return ['day' => $day, 'hours' => self::dayHours($day), 'res' => $res, 'tracks' => $tracks];
    }

    // ------------------------------------------------------------------ Erholung nach einem Training
    /** Letzter Wert einer Minutenreihe vor $ts bzw. erster nach $ts (innerhalb von $win Minuten) */
    private static function intraAt(string $metric, string $ts, bool $before, int $win = 120): ?array
    {
        if (!Aggregator::hasTable('d3_intraday')) return null;
        $edge = date('Y-m-d H:i:s', strtotime($ts) + ($before ? -1 : 1) * $win * 60);
        $r = $before
            ? Db::one('SELECT ts, value FROM d3_intraday WHERE metric = ? AND ts <= ? AND ts >= ? ORDER BY ts DESC LIMIT 1', [$metric, $ts, $edge])
            : Db::one('SELECT ts, value FROM d3_intraday WHERE metric = ? AND ts >= ? AND ts <= ? ORDER BY ts LIMIT 1', [$metric, $ts, $edge]);
        return $r ? ['ts' => $r['ts'], 'value' => (float)$r['value']] : null;
    }

    public static function recovery(int $workoutId, ?string $today = null): ?array
    {
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$workoutId]);
        if (!$w) return null;
        $today ??= today();
        $day = substr($w['start_at'], 0, 10);
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $det = json_decode((string)$w['details_json'], true) ?: [];
        $items = [];
        $bbA = self::intraAt('body_battery', $w['start_at'], true);
        $bbB = self::intraAt('body_battery', $w['end_at'], false);
        if ($bbA && $bbB) {
            $drop = (int)round($bbA['value'] - $bbB['value']);
            $items[] = ['key' => 'bb', 'label' => 'Body Battery', 'value' => $drop, 'text' => 'Vorher ' . (int)$bbA['value'] . ', danach ' . (int)$bbB['value'] . ($drop > 0 ? " (−$drop)." : ' (kein Rückgang).'), 'link' => "#/koerper/tag/$day"];
        } else $items[] = ['key' => 'bb', 'label' => 'Body Battery', 'value' => null, 'text' => 'Kein Body-Battery-Verlauf rund um das Training.'];

        $base = Body::baselines($next);
        $vals = Aggregator::series($next, $next, ['resting_hr', 'hrv']);
        $waiting = $next > $today || ($next === $today && !isset($vals['hrv'][$next]) && !isset($vals['resting_hr'][$next]));
        foreach (['resting_hr' => ['Ruhepuls am Tag danach', 'bpm', 'höher', 'niedriger'], 'hrv' => ['HRV in der Nacht danach', 'ms', 'höher', 'niedriger']] as $k => [$label, $unit, $up, $down]) {
            $v = $vals[$k][$next] ?? null; $b = $base[$k]['value'] ?? null;
            if ($v === null) { $items[] = ['key' => $k, 'label' => $label, 'value' => null, 'text' => $waiting ? 'Die Nacht nach dem Training steht noch aus.' : 'Von Garmin für diese Nacht nicht geliefert.']; continue; }
            if ($b === null) { $items[] = ['key' => $k, 'label' => $label, 'value' => $v, 'text' => round($v) . " $unit. " . ($base[$k]['note'] ?? 'Noch kein Normalwert.'), 'link' => "#/koerper/m/$k"]; continue; }
            $diff = $v - $b; $pct = (int)round($diff / $b * 100);
            $items[] = ['key' => $k, 'label' => $label, 'value' => $v, 'baseline' => $b, 'diff' => round($diff, 1),
                'text' => round($v) . " $unit, Normalwert " . round($b) . " $unit" . (abs($pct) < 3 ? ' – im normalen Bereich.' : ' – ' . abs($pct) . ' % ' . ($diff > 0 ? $up : $down) . '.'), 'link' => "#/koerper/m/$k"];
        }
        if (!empty($det['recovery_h'])) $items[] = ['key' => 'garmin', 'label' => 'Erholungszeit laut Garmin', 'value' => (float)$det['recovery_h'], 'text' => round((float)$det['recovery_h']) . ' Stunden.'];

        // Gesamturteil: nur aus vorhandenen Werten
        $flags = 0; $known = 0;
        foreach ($items as $it) {
            if ($it['key'] === 'resting_hr' && isset($it['diff'])) { $known++; if ($it['diff'] >= 5) $flags++; }
            if ($it['key'] === 'hrv' && isset($it['diff'], $it['baseline'])) { $known++; if ($it['diff'] <= -0.15 * $it['baseline']) $flags++; }
        }
        $summary = !$known ? ($waiting ? 'Die Erholung lässt sich erst nach der nächsten Nacht beurteilen.' : 'Für eine Erholungsrechnung fehlen Ruhepuls oder HRV mit Normalwert.')
            : ($flags ? 'In der Nacht danach warst du noch nicht ganz erholt (' . $flags . ' von ' . $known . ' Werten deutlich abweichend).' : 'In der Nacht danach lagen Ruhepuls und HRV im normalen Bereich.');
        return ['workout_id' => $workoutId, 'day' => $day, 'next' => $next, 'items' => $items, 'summary' => $summary, 'known' => $known, 'flags' => $flags];
    }

    // ------------------------------------------------------------------ Muster: Schlaf gegen den Tag
    /** Paare [x, y] aus zwei Reihen am selben Tag */
    public static function pairs(array $x, array $y): array
    {
        $p = [];
        foreach ($x as $d => $v) if (isset($y[$d])) $p[$d] = [(float)$v, (float)$y[$d]];
        return $p;
    }

    /** Muster aus Paaren: Mittel oberhalb/unterhalb der Grenze, Korrelation. Unter 14 Punkten: ready=false */
    public static function pattern(array $pairs, float $split, string $xLabel, string $yLabel, ?array $ym = null, ?string $xm = null): array
    {
        $n = count($pairs);
        if ($n < self::PATTERN_MIN) return ['ready' => false, 'n' => $n, 'text' => "Muster erst ab " . self::PATTERN_MIN . " Tagen mit beiden Werten (bisher $n)."];
        $hi = array_filter($pairs, fn($p) => $p[0] >= $split); $lo = array_filter($pairs, fn($p) => $p[0] < $split);
        // Liegen fast alle Tage auf einer Seite der festen Grenze, an deinem eigenen Median teilen (immer zwei ähnlich große Gruppen)
        if ((count($hi) < 5 || count($lo) < 5) && $xm) {
            $med = Body::median(array_column($pairs, 0));
            $hi = array_filter($pairs, fn($p) => $p[0] > $med); $lo = array_filter($pairs, fn($p) => $p[0] <= $med);
            $xLabel = 'mehr als ' . Metrics::format($xm, $med) . ' (dein Median)';
            $split = $med;
        }
        $avg = fn($a) => $a ? array_sum(array_column($a, 1)) / count($a) : null;
        $f = fn($v) => $v === null ? '–' : ($ym ? Metrics::format($ym['key'], $v) : (string)round($v, 1));
        $r = Body::pearson(array_values($pairs));
        $strength = $r === null ? 'kein' : (abs($r) >= 0.5 ? 'deutlicher' : (abs($r) >= 0.3 ? 'mäßiger' : 'kaum ein'));
        $ys = array_column($pairs, 1);
        if (max($ys) - min($ys) < 1e-9) return ['ready' => true, 'n' => $n, 'hi' => null, 'lo' => null, 'n_hi' => count($hi), 'n_lo' => count($lo), 'r' => null,
            'text' => "$yLabel war an allen $n Tagen gleich – daraus lässt sich kein Muster ablesen.", 'points' => array_map(fn($d, $p) => [$d, $p[0], $p[1]], array_keys($pairs), $pairs)];
        $text = ($hi && $lo)
            ? "$yLabel an Tagen mit $xLabel: " . $f($avg($hi)) . ' (' . count($hi) . ' Tage), sonst ' . $f($avg($lo)) . ' (' . count($lo) . ' Tage).'
            : 'Fast alle Tage liegen auf einer Seite der Grenze, ein Vergleich ist noch nicht möglich.';
        return ['ready' => true, 'n' => $n, 'hi' => $avg($hi) !== null ? round($avg($hi), 1) : null, 'lo' => $avg($lo) !== null ? round($avg($lo), 1) : null, 'n_hi' => count($hi), 'n_lo' => count($lo), 'r' => $r,
            'text' => $text . " Korrelation r = " . ($r === null ? '–' : str_replace('.', ',', (string)$r)) . " ($strength Zusammenhang). Das ist ein Muster in deinen Daten, kein Beweis für Ursache und Wirkung.",
            'split' => $split, 'points' => array_map(fn($d, $p) => [$d, $p[0], $p[1]], array_keys($pairs), $pairs)];
    }

    public static function patterns(string $to, int $days = 90): array
    {
        $from = (new DateTimeImmutable($to))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $v = self::values($from, $to, ['sleep_min', 'stress', 'bb_start', 'training_load', 'learn_pct', 'readiness']);
        $sleep = $v['sleep_min'];
        // Training: Last am Tag nach der Nacht (nur Trainingstage)
        $train = array_filter($v['training_load'], fn($x) => $x > 0);
        $defs = [
            ['key' => 'sleep_stress', 'x' => 'sleep_min', 'y' => 'stress', 'title' => 'Schlaf und Stress am Tag', 'xl' => 'mindestens 7 h Schlaf', 'yl' => 'Stress im Schnitt'],
            ['key' => 'sleep_bb', 'x' => 'sleep_min', 'y' => 'bb_start', 'title' => 'Schlaf und Body Battery morgens', 'xl' => 'mindestens 7 h Schlaf', 'yl' => 'Body Battery morgens'],
            ['key' => 'sleep_train', 'x' => 'sleep_min', 'y' => 'training_load', 'title' => 'Schlaf und Trainingslast', 'xl' => 'mindestens 7 h Schlaf', 'yl' => 'Trainingslast (nur Trainingstage)', 'data' => $train],
            ['key' => 'sleep_learn', 'x' => 'sleep_min', 'y' => 'learn_pct', 'title' => 'Schlaf und Lernleistung', 'xl' => 'mindestens 7 h Schlaf', 'yl' => 'Richtige Antworten'],
        ];
        $out = [];
        foreach ($defs as $d) {
            $p = self::pattern(self::pairs($sleep, $d['data'] ?? $v[$d['y']]), 420, $d['xl'], $d['yl'], ['key' => $d['y']], 'sleep_min');
            $out[] = ['key' => $d['key'], 'title' => $d['title'], 'x' => $d['x'], 'y' => $d['y']] + $p;
        }
        return ['from' => $from, 'to' => $to, 'items' => $out];
    }

    // ------------------------------------------------------------------ Belastungssteuerung
    /** Minuten je Pulszone eines Trainings: aus den Garmin-Zonen, sonst aus dem Pulsverlauf */
    public static function workoutZones(array $w, array $bounds): ?array
    {
        $det = is_array($w['details_json'] ?? null) ? $w['details_json'] : (json_decode((string)($w['details_json'] ?? ''), true) ?: []);
        if (!empty($det['zones_min']) && is_array($det['zones_min']) && count($det['zones_min']) === 5) return array_map('floatval', array_values($det['zones_min']));
        $s = $det['series'] ?? null;
        if (!$s || empty($s['hr']) || empty($s['t'])) return null;
        $z = [0.0, 0.0, 0.0, 0.0, 0.0];
        $n = count($s['t']);
        for ($i = 0; $i < $n; $i++) {
            $hr = $s['hr'][$i] ?? null;
            if ($hr === null) continue;
            $dt = $i + 1 < $n ? ($s['t'][$i + 1] - $s['t'][$i]) : ($n > 1 ? ($s['t'][$n - 1] - $s['t'][0]) / ($n - 1) : 0);
            $idx = Analysis::zoneIdx((float)$hr, $bounds);
            if ($idx >= 0) $z[$idx] += $dt / 60;
        }
        return array_map(fn($x) => round($x, 1), $z);
    }

    public static function loadControl(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $from = $d->modify('-55 days')->format('Y-m-d');
        $s = Aggregator::series($from, $day, ['training_load', 'steps', 'sleep_min', 'resting_hr']);
        $ld = Body::load($day, $s);
        // Wochenrampe: letzte 7 Tage gegen die 7 davor
        $sum = function (int $a, int $b) use ($d, $s) { $x = 0.0; for ($i = $a; $i < $b; $i++) $x += (float)($s['training_load'][$d->modify("-$i days")->format('Y-m-d')] ?? 0); return $x; };
        $w1 = $sum(0, 7); $w0 = $sum(7, 14);
        $ramp = $w0 > 0 ? (int)round(($w1 - $w0) / $w0 * 100) : null;

        // Pulszonen der letzten 7 und 28 Tage, harte Tage
        $zb = Analysis::hrZoneBounds()['bounds'];
        $z7 = [0, 0, 0, 0, 0]; $z28 = [0, 0, 0, 0, 0]; $withZones = 0; $hardZone = []; $hardTe = [];
        foreach (Aggregator::dedupedWorkouts($d->modify('-27 days')->format('Y-m-d') . ' 00:00:00', $d->modify('+1 day')->format('Y-m-d') . ' 00:00:00') as $w) {
            $wd = substr($w['start_at'], 0, 10);
            $z = self::workoutZones($w, $zb);
            $det = json_decode((string)$w['details_json'], true) ?: [];
            if (($det['te_aerobic'] ?? 0) >= 4.0) $hardTe[$wd] = true;
            if (!$z) continue;
            $withZones++;
            foreach ($z as $i => $m) { $z28[$i] += $m; if ($wd > $d->modify('-7 days')->format('Y-m-d')) $z7[$i] += $m; }
            $hardZone[$wd] = ($hardZone[$wd] ?? 0) + $z[3] + $z[4];
        }
        $pct = fn($z) => array_sum($z) > 0 ? array_map(fn($x) => (int)round($x / array_sum($z) * 100), $z) : null;

        // harter Tag: viel Last im Vergleich zu deinen üblichen Trainingstagen, viel Zone 4–5 oder hoher Trainingseffekt
        $trainDays = array_filter($s['training_load'], fn($x, $k) => $x > 0 && $k < $day && $k >= $d->modify('-28 days')->format('Y-m-d'), ARRAY_FILTER_USE_BOTH);
        $typical = $trainDays ? array_sum($trainDays) / count($trainDays) : null;
        $isHard = function (string $k) use ($s, $typical, $hardZone, $hardTe) {
            $l = (float)($s['training_load'][$k] ?? 0);
            return ($typical && count($s['training_load']) >= 7 && $l >= self::HARD_LOAD_FACTOR * $typical) || ($hardZone[$k] ?? 0) >= self::HARD_ZONE_MIN || !empty($hardTe[$k]);
        };
        $streak = 0;
        for ($i = 0; $i < 14; $i++) { if (!$isHard($d->modify("-$i days")->format('Y-m-d'))) break; $streak++; }
        $hard7 = 0;
        for ($i = 0; $i < 7; $i++) if ($isHard($d->modify("-$i days")->format('Y-m-d'))) $hard7++;

        $acwr = $ld['ramp'];
        $status = $acwr === null ? null : ($acwr > 1.5 ? 'zu_hoch' : ($acwr > 1.3 ? 'hoch' : ($acwr < 0.8 ? 'niedrig' : 'gut')));
        $msgs = [];
        if ($acwr !== null) $msgs[] = 'Belastungsverhältnis ' . str_replace('.', ',', (string)$acwr) . ': ' . ['zu_hoch' => 'deutlich mehr als du gewohnt bist (über 1,5).', 'hoch' => 'etwas mehr als gewohnt (1,3 bis 1,5).', 'niedrig' => 'weniger als gewohnt (unter 0,8).', 'gut' => 'im gewohnten Bereich (0,8 bis 1,3).'][$status];
        else $msgs[] = 'Belastungsverhältnis erst ab ' . Body::BASE_MIN . ' Tagen mit Daten in den letzten 4 Wochen (bisher ' . $ld['days28'] . ').';
        if ($ramp !== null) $msgs[] = 'Wochenlast ' . ($ramp >= 0 ? '+' : '') . $ramp . ' % gegenüber der Woche davor.';
        if ($streak >= self::HARD_STREAK_WARN) $msgs[] = "Zu viele harte Tage in Folge: $streak.";
        return ['day' => $day, 'acwr' => $acwr, 'status' => $status, 'acute' => $ld['acute'], 'chronic' => $ld['chronic'], 'days28' => $ld['days28'],
            'week' => round($w1), 'week_before' => round($w0), 'ramp_pct' => $ramp,
            'zones7' => array_map(fn($x) => round($x), $z7), 'zones28' => array_map(fn($x) => round($x), $z28), 'zones7_pct' => $pct($z7), 'zones28_pct' => $pct($z28), 'zone_workouts' => $withZones,
            'zone_labels' => array_map(fn($z, $b) => ['zone' => $z[0], 'label' => $z[1], 'from_bpm' => $b], Analysis::ZONES, $zb),
            'hard_streak' => $streak, 'hard7' => $hard7, 'hard_warn' => $streak >= self::HARD_STREAK_WARN, 'typical_load' => $typical !== null ? round($typical) : null, 'text' => $msgs];
    }

    // ------------------------------------------------------------------ Datenqualität und Quelle
    public const CORE = ['sleep_min' => 'Schlaf', 'hrv' => 'HRV', 'resting_hr' => 'Ruhepuls', 'steps' => 'Schritte', 'stress' => 'Stress', 'body_battery' => 'Body Battery'];

    public static function quality(string $day): array
    {
        $v = Aggregator::dayValues($day);
        $have = []; $miss = [];
        foreach (self::CORE as $k => $l) { if (isset($v[$k])) $have[] = $l; else $miss[] = $l; }
        $pct = (int)round(count($have) / count(self::CORE) * 100);
        return ['day' => $day, 'pct' => $pct, 'level' => !$have ? 'keine' : ($miss ? 'teilweise' : 'voll'), 'have' => $have, 'missing' => $miss,
            'text' => !$have ? 'Für diesen Tag sind keine Körperdaten da.' : ($miss ? 'Unvollständig: ' . implode(', ', $miss) . ' fehlt.' : 'Alle Kernwerte sind da.')];
    }

    /** Quelle eines Tageswerts: beste Quelle der Rohwerte, „aus dem Tagesverlauf“ oder „in der App berechnet“ */
    public static function sourcesForDay(string $day): array
    {
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $rows = Db::all('SELECT metric, source FROM d3_health_samples WHERE start_at >= ? AND start_at < ? GROUP BY metric, source', [(new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d') . ' 18:00:00', "$next 00:00:00"]);
        $by = [];
        foreach ($rows as $r) $by[$r['metric']][] = $r['source'];
        $out = [];
        foreach ($by as $m => $srcs) $out[$m] = Catalog::sourceLabel((string)Aggregator::bestSource($srcs));
        return $out;
    }

    public static function sourceFor(string $key, array $daySources): string
    {
        $m = Metrics::get($key);
        if (!$m) return '';
        if (str_starts_with($m['src'], 'tk:')) return 'In der App berechnet';
        if ($m['src'] === 'learn') return 'dirks3n (Lernen)';
        $raw = ['sleep_min' => 'sleep', 'sleep_deep_min' => 'sleep', 'sleep_core_min' => 'sleep', 'sleep_rem_min' => 'sleep', 'sleep_awake_min' => 'sleep', 'sleep_bedtime' => 'sleep', 'sleep_wake' => 'sleep',
            'hr_avg' => 'heart_rate', 'hr_min' => 'heart_rate', 'hr_max' => 'heart_rate'][$key] ?? $key;
        if (isset($daySources[$raw])) return $daySources[$raw];
        if (in_array($key, ['training_min', 'training_load', 'strength_min', 'workouts', 'yoga_min', 'run_km'], true)) return 'Aus deinen Trainings berechnet';
        if (!empty($m['intra']) || in_array($key, ['bb_start', 'bb_max', 'bb_min', 'spo2_min', 'stress_max', 'stress_rest_min', 'stress_low_min', 'stress_med_min', 'stress_high_min', 'hr_avg', 'hr_min', 'hr_max'], true)) return 'Aus dem Tagesverlauf berechnet';
        return 'In der App berechnet';
    }
}
