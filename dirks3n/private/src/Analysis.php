<?php
declare(strict_types=1);

/**
 * Auswertungen ohne KI: Trainingsliste aus allen Quellen, Details (Puls, Zonen, Sätze, Pace),
 * Tagesdetails (Minuten-Puls, Stunden-Schritte, Schlafphasen), Zusammenhänge, Auffälligkeiten, Bestwerte.
 */
final class Analysis
{
    public const TYPE_NAMES = ['strength' => 'Krafttraining', 'run' => 'Laufen', 'yoga' => 'Yoga', 'cardio' => 'Ausdauer', 'hiit' => 'HIIT/Boxen', 'mobility' => 'Mobilität', 'walk' => 'Gehen', 'other' => 'Training'];

    public const ZONES = [
        ['Z1', 'Sehr leicht', 0.50], ['Z2', 'Grundlage', 0.60], ['Z3', 'Tempo', 0.70], ['Z4', 'Schwelle', 0.80], ['Z5', 'Maximum', 0.90],
    ];

    /** Geschätztes Maximalgewicht (Epley), nur sinnvoll bis ca. 12 Wiederholungen */
    public static function e1rm(float $weight, int $reps): float
    {
        if ($weight <= 0 || $reps <= 0) return 0.0;
        if ($reps === 1) return $weight;
        return $weight * (1 + min($reps, 12) / 30);
    }

    public static function paceStr(?float $secPerKm): ?string
    {
        if (!$secPerKm || $secPerKm <= 0) return null;
        $s = (int)round($secPerKm);
        return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT);
    }

    /** Letzte Läufe (für Tempo-Vorgaben) */
    public static function recentRuns(int $n, string $beforeDay): array
    {
        // Update 8: über die zusammengeführte Liste (deine Änderungen gelten, ausgeblendete zählen nicht)
        $rows = array_reverse(array_values(array_filter(Aggregator::dedupedWorkouts((new DateTimeImmutable($beforeDay))->modify('-90 days')->format('Y-m-d 00:00:00'), "$beforeDay 00:00:00"),
            fn($w) => $w['category'] === 'cardio' && (float)$w['distance_km'] > 0.3)));
        $out = [];
        $seen = [];
        foreach ($rows as $w) {
            if (!Aggregator::isRun($w)) continue;
            $key = substr($w['start_at'], 0, 15); // gleiche Läufe aus mehreren Quellen nur einmal
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $pace = (float)$w['duration_min'] * 60 / (float)$w['distance_km'];
            $det = $w['details_json'] ? (array)json_decode((string)$w['details_json'], true) : [];
            $kmPaces = array_values(array_filter(array_map(fn($sp) => isset($sp['pace_s']) && ($sp['km'] ?? 1) >= 0.9 ? self::paceStr((float)$sp['pace_s']) : null, (array)($det['splits'] ?? []))));
            $out[] = array_filter(['date' => substr($w['start_at'], 0, 10), 'km' => round((float)$w['distance_km'], 2), 'min' => round((float)$w['duration_min']),
                'pace' => self::paceStr($pace), 'pace_s' => (int)round($pace), 'avg_hr' => $w['avg_hr'] !== null ? (int)$w['avg_hr'] : null,
                'km_paces' => $kmPaces ? array_slice($kmPaces, 0, 15) : null, 'cadence' => $det['cadence'] ?? null,
                'laps' => !empty($det['laps']) ? array_map(fn($l) => self::paceStr($l['pace_s'] ?? null) . ' (' . gmdate('i:s', (int)$l['sec']) . ')', array_slice($det['laps'], 0, 12)) : null],
                fn($v) => $v !== null);
            if (count($out) >= $n) break;
        }
        return $out;
    }

    /** Maximalpuls: höherer Wert aus Alter (220 − Alter) und gemessenem Maximum */
    public static function maxHr(): int
    {
        $p = Settings::profile();
        $age = !empty($p['birth_year']) ? (int)date('Y') - (int)$p['birth_year'] : 30;
        $byAge = 220 - $age;
        $since = now()->modify('-180 days')->format('Y-m-d');
        $observed = (float)(Db::value('SELECT MAX(bpm_avg) FROM d3_heart_rate WHERE ts >= ?', [$since]) ?? 0);
        // Update 14: auch Garmin-Minutenwerte berücksichtigen (Fitbit-Tabelle ist bei Garmin leer)
        if (Aggregator::hasTable('d3_intraday')) $observed = max($observed, (float)(Db::value("SELECT MAX(value) FROM d3_intraday WHERE metric = 'hr' AND ts >= ?", [$since]) ?? 0));
        return (int)max($byAge, min(215, $observed));
    }

    /**
     * Persönliche Pulszonen: mit Ruhepuls nach Karvonen (Herzfrequenz-Reserve), sonst % vom Maximalpuls.
     * @return array{bounds:int[], max:int, rest:?int, method:string} bounds = Untergrenzen Z1..Z5
     */
    public static function hrZoneBounds(): array
    {
        static $cache = null;
        if ($cache) return $cache;
        // Update 15: übernommene Lauf-Zonen (Training › Lauf-Zonen) gelten überall
        if (class_exists('Zonen')) {
            try {
                $z = Zonen::current();
                if ($z['source'] === 'übernommen' && count($z['hr']) === 5)
                    return $cache = ['bounds' => array_column($z['hr'], 'from'), 'max' => (int)($z['basis']['hfmax'] ?? end($z['hr'])['to']), 'rest' => $z['basis']['rest'] ?? null,
                        'method' => ($z['model'] === 'karvonen' ? 'Herzfrequenzreserve' : ($z['model'] === 'lthr' ? '% der Laktatschwelle (LTHR ' . $z['basis']['lthr'] . ')' : '% HFmax')) . ', aus Training › Lauf-Zonen'];
            } catch (Throwable) {}
        }
        $max = self::maxHr();
        $rest = Db::value("SELECT AVG(value) FROM d3_daily_metrics WHERE metric = 'resting_hr' AND day >= ?", [now()->modify('-21 days')->format('Y-m-d')]);
        $rest = $rest !== null ? (int)round((float)$rest) : null;
        $bounds = [];
        foreach (self::ZONES as $z) {
            $bounds[] = $rest ? (int)round($rest + $z[2] * ($max - $rest)) : (int)round($z[2] * $max);
        }
        return $cache = ['bounds' => $bounds, 'max' => $max, 'rest' => $rest, 'method' => $rest ? 'Herzfrequenz-Reserve (Ruhepuls ' . $rest . ', max ' . $max . ')' : '% vom Maximalpuls (' . $max . ')'];
    }

    public static function zoneIdx(float $bpm, array $bounds): int
    {
        $z = -1;
        foreach ($bounds as $i => $b) {
            if ($bpm >= $b) $z = $i;
        }
        return $z;
    }

    public static function zoneOf(float $bpm, int $max): int
    {
        $pct = $bpm / max(1, $max);
        $z = -1;
        foreach (self::ZONES as $i => $zz) {
            if ($pct >= $zz[2]) $z = $i;
        }
        return $z;
    }

    /** Puls im Zeitraum (Minutenwerte) */
    public static function hrBetween(string $from, string $to): array
    {
        return array_map(fn($r) => [$r['ts'], (float)$r['bpm_avg'], (float)$r['bpm_min'], (float)$r['bpm_max']],
            Db::all('SELECT ts, bpm_avg, bpm_min, bpm_max FROM d3_heart_rate WHERE ts >= ? AND ts < ? ORDER BY ts', [$from, $to]));
    }

    // ------------------------------------------------------------------ Trainings-Tab

    /** Alle Trainings aus allen Quellen (ohne Doppelte), neueste zuerst */
    public static function trainings(string $from, string $to): array
    {
        $out = [];
        foreach (array_reverse(Aggregator::dedupedWorkouts("$from 00:00:00", "$to 00:00:00")) as $w) {
            $out[] = self::presentWorkout($w);
        }
        $scores = Rating::scores(array_column($out, 'id'));
        foreach ($out as &$o) {
            $o['score'] = $scores[$o['id']]['score'] ?? null;
            $o['rpe'] = $scores[$o['id']]['rpe'] ?? null;
        }
        unset($o);
        return $out;
    }

    public static function presentWorkout(array $w): array
    {
        $km = $w['distance_km'] !== null ? (float)$w['distance_km'] : null;
        $run = Aggregator::isRun($w);
        $lyftaId = $w['source'] === 'lyfta' ? Db::value('SELECT id FROM d3_lyfta_workouts WHERE performed_at = ? LIMIT 1', [$w['start_at']]) : null;
        $yogaId = $w['source'] === 'dirks3n' ? Db::value('SELECT id FROM d3_yoga_sessions WHERE started_at = ? LIMIT 1', [$w['start_at']]) : null;
        return [
            'id' => (int)$w['id'],
            'source' => $w['source'],
            'sources' => array_values(array_unique(array_merge([$w['source']], $w['merged_sources'] ?? []))),
            'activity' => $w['activity'],
            'category' => $w['category'],
            'type' => $lyftaId ? 'strength' : ($yogaId ? 'yoga' : ($run ? 'run' : $w['category'])),
            'day' => substr($w['start_at'], 0, 10),
            'start' => substr($w['start_at'], 11, 5),
            'start_at' => $w['start_at'],
            'end_at' => $w['end_at'],
            'duration_min' => round((float)$w['duration_min']),
            'energy_kcal' => $w['energy_kcal'] !== null ? round((float)$w['energy_kcal']) : null,
            'distance_km' => $km !== null ? round($km, 2) : null,
            'pace' => $run && $km ? self::paceStr((float)$w['duration_min'] * 60 / $km) : null,
            'avg_hr' => $w['avg_hr'] !== null ? round((float)$w['avg_hr']) : null,
            'load' => round((float)$w['load_score']),
            'lyfta_id' => $lyftaId ? (int)$lyftaId : null,
            'yoga_id' => $yogaId ? (int)$yogaId : null,
            'manual' => Workouts::isManual((string)$w['source']),
            'edited' => (bool)($w['edited'] ?? false),
        ];
    }

    /** Ein Training im Detail */
    public static function workoutDetail(int $id, bool $withRating = true): ?array
    {
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) return null;
        if (class_exists('Workouts') && Workouts::available()) $w = Workouts::apply([$w])[0];
        // Falls dieses Training in der Liste mit einem anderen zusammengeführt wurde: zusammengeführte Fassung nehmen
        foreach (Aggregator::dedupedWorkouts(substr($w['start_at'], 0, 10) . ' 00:00:00', (new DateTimeImmutable(substr($w['start_at'], 0, 10)))->modify('+1 day')->format('Y-m-d 00:00:00')) as $x) {
            if ((int)$x['id'] === $id) { $w = $x; break; }
        }
        $out = self::presentWorkout($w);
        $from = (new DateTimeImmutable($w['start_at']))->modify('-3 minutes')->format('Y-m-d H:i:s');
        $to = (new DateTimeImmutable($w['end_at']))->modify('+10 minutes')->format('Y-m-d H:i:s');
        $hr = self::hrBetween($from, $to);
        $zb = self::hrZoneBounds();
        $max = $zb['max'];
        $zones = array_fill(0, 5, 0);
        $inside = array_filter($hr, fn($r) => $r[0] >= $w['start_at'] && $r[0] < $w['end_at']);
        foreach ($inside as $r) {
            $z = self::zoneIdx($r[1], $zb['bounds']);
            if ($z >= 0) $zones[$z]++;
        }
        $avg = $inside ? array_sum(array_column($inside, 1)) / count($inside) : null;
        // Erholung: Puls 2 Minuten nach Ende vs. letzte Minute
        $endHr = $inside ? end($inside)[1] : null;
        $after = array_values(array_filter($hr, fn($r) => $r[0] >= (new DateTimeImmutable($w['end_at']))->modify('+2 minutes')->format('Y-m-d H:i:s')));
        $out['hr'] = [
            'series' => array_map(fn($r) => [substr($r[0], 11, 5), $r[1]], $hr),
            'start' => substr($w['start_at'], 11, 5), 'end' => substr($w['end_at'], 11, 5),
            'avg' => $avg !== null ? round($avg) : $out['avg_hr'],
            'max' => $inside ? max(array_column($inside, 3)) : null,
            'max_hr' => $max,
            'zones' => array_map(fn($zz, $min, $b) => ['zone' => $zz[0], 'label' => $zz[1], 'from_bpm' => $b, 'minutes' => $min], self::ZONES, $zones, $zb['bounds']),
            'zone_method' => $zb['method'],
            'recovery_2min' => $endHr !== null && $after ? (int)round($endHr - $after[0][1]) : null,
        ];
        if ($out['lyfta_id']) $out['lyfta'] = Lyfta::workout($out['lyfta_id']);
        $out['run'] = self::runDetails($w, $hr);
        if ($out['yoga_id']) $out['yoga'] = Yoga::session($out['yoga_id']);
        $dec = Decision::get($out['day']);
        if ($dec) {
            $out['plan'] = Decision::summary($dec);
            $out['plan_vs_actual'] = self::planVsActual($dec, $w, $out);
            $out['plan_intensity'] = $dec['intensity'];
            $out['readiness'] = $dec['readiness'];
        }
        if ($withRating) $out['rating'] = Rating::forWorkout((int)$w['id']);
        return $out;
    }

    /** Lauf-Analyse aus den Uhr-Daten (km-Splits, Runden) – Puls je Abschnitt notfalls aus den Minutenwerten */
    public static function runDetails(array $w, array $hr): ?array
    {
        $det = !empty($w['details_json']) ? (array)json_decode((string)$w['details_json'], true) : [];
        if (!$det && !Aggregator::isRun($w)) return null;
        $fill = function (array $list) use ($hr): array {
            foreach ($list as $i => &$sp) {
                $sp['no'] = $i + 1;
                if (!isset($sp['hr']) && isset($sp['start'], $sp['end'])) {
                    $in = array_filter($hr, fn($r) => $r[0] >= substr($sp['start'], 0, 16) . ':00' && $r[0] < $sp['end']);
                    if ($in) $sp['hr'] = (int)round(array_sum(array_column($in, 1)) / count($in));
                }
                if (isset($sp['pace_s'])) $sp['pace'] = self::paceStr((float)$sp['pace_s']);
                $sp['time'] = gmdate($sp['sec'] >= 3600 ? 'G:i:s' : 'i:s', (int)$sp['sec']);
            }
            unset($sp);
            return $list;
        };
        $splits = $fill((array)($det['splits'] ?? []));
        $laps = $fill((array)($det['laps'] ?? []));
        $full = array_values(array_filter($splits, fn($sp) => ($sp['km'] ?? 1) >= 0.9 && isset($sp['pace_s'])));
        $summary = [];
        if (count($full) >= 2) {
            $p = array_column($full, 'pace_s');
            $fast = $full[array_search(min($p), $p, true)];
            $slow = $full[array_search(max($p), $p, true)];
            $half = intdiv(count($p), 2);
            $first = array_sum(array_slice($p, 0, $half)) / max(1, $half);
            $second = array_sum(array_slice($p, count($p) - $half)) / max(1, $half);
            $mean = array_sum($p) / count($p);
            $sd = sqrt(array_sum(array_map(fn($x) => ($x - $mean) ** 2, $p)) / count($p));
            $summary = [
                'fastest' => ['no' => $fast['no'], 'pace' => $fast['pace']],
                'slowest' => ['no' => $slow['no'], 'pace' => $slow['pace']],
                'negative_split' => $second < $first - 3,
                'half_diff_s' => (int)round($second - $first),
                'evenness' => $sd <= 8 ? 'sehr gleichmäßig' : ($sd <= 18 ? 'gleichmäßig' : 'schwankend'),
            ];
        }
        return [
            'splits' => $splits, 'laps' => $laps, 'summary' => $summary,
            'cadence' => $det['cadence'] ?? null, 'elev_m' => $det['elev_m'] ?? null, 'stride_cm' => $det['stride_cm'] ?? null,
            'ground_ms' => $det['ground_ms'] ?? null, 'vo2max' => $det['vo2max'] ?? null, 'pauses' => $det['pauses'] ?? 0,
            'zones_min' => $det['zones_min'] ?? null, 'gps' => $det['gps'] ?? null,
            'has_watch_data' => (bool)$det,
        ];
    }

    /** Plan und tatsächliche Einheit vergleichen */
    public static function planVsActual(array $dec, array $w, array $present): array
    {
        $session = (array)($dec['details']['session'] ?? []);
        $rows = [];
        if ($present['type'] === 'run') {
            $plannedMin = 0.0;
            $paceSum = 0.0;
            $paceMin = 0.0;
            foreach ($session as $s) {
                if (!in_array($s['block'] ?? '', ['aufwaermen', 'lauf', 'intervall', 'cooldown'], true)) continue;
                $m = (float)($s['minutes'] ?? 0) * max(1, (int)($s['sets'] ?? 1));
                if (($s['block'] ?? '') === 'intervall') $m += max(0, (int)($s['sets'] ?? 1) - 1) * (int)($s['rest_s'] ?? 0) / 60;
                $plannedMin += $m;
                if (!empty($s['pace']) && preg_match('/^(\d+):(\d{2})$/', $s['pace'], $mm)) {
                    $paceSum += ($mm[1] * 60 + $mm[2]) * $m;
                    $paceMin += $m;
                }
            }
            if ($plannedMin > 0) {
                $rows[] = ['label' => 'Dauer', 'plan' => round($plannedMin) . ' min', 'actual' => $present['duration_min'] . ' min',
                    'ok' => abs($present['duration_min'] - $plannedMin) <= max(5, $plannedMin * 0.15)];
            }
            $hasIntervals = (bool)array_filter($session, fn($x) => ($x['block'] ?? '') === 'intervall');
            if ($paceMin > 0 && $present['pace'] && !$hasIntervals) { // bei Intervallen zählt der Vergleich je Intervall (unten)
                $planned = $paceSum / $paceMin;
                [$pm, $ps] = array_map('intval', explode(':', $present['pace']));
                $actual = $pm * 60 + $ps;
                $rows[] = ['label' => 'Ø Pace', 'plan' => self::paceStr($planned) . ' /km', 'actual' => $present['pace'] . ' /km',
                    'ok' => abs($actual - $planned) <= 20, 'note' => $actual < $planned - 20 ? 'schneller als geplant' : ($actual > $planned + 20 ? 'langsamer als geplant' : '')];
            }
            // Intervalle: Runden der Uhr den geplanten Wiederholungen zuordnen
            $det = !empty($w['details_json']) ? (array)json_decode((string)$w['details_json'], true) : [];
            $laps = (array)($det['laps'] ?? []);
            foreach ($session as $s) {
                if (($s['block'] ?? '') !== 'intervall' || empty($s['sets']) || empty($s['minutes']) || !$laps) continue;
                $target = (float)$s['minutes'] * 60;
                $cand = array_values(array_filter($laps, fn($l) => abs($l['sec'] - $target) <= 0.35 * $target && isset($l['pace_s'])));
                if (count($cand) > (int)$s['sets']) { // die schnellsten = Belastung, Rest = Trabpausen
                    $sorted = $cand;
                    usort($sorted, fn($a, $b) => $a['pace_s'] <=> $b['pace_s']);
                    $keep = array_slice($sorted, 0, (int)$s['sets']);
                    $cand = array_values(array_filter($cand, fn($l) => in_array($l, $keep, true)));
                }
                $planPace = null;
                if (!empty($s['pace']) && preg_match('/^(\d+):(\d{2})$/', $s['pace'], $mm)) $planPace = $mm[1] * 60 + $mm[2];
                foreach ($cand as $i => $l) {
                    $diff = $planPace ? (int)round($l['pace_s'] - $planPace) : null;
                    $rows[] = ['label' => 'Intervall ' . ($i + 1), 'plan' => ($planPace ? self::paceStr($planPace) . ' /km' : gmdate('i:s', (int)$target)),
                        'actual' => self::paceStr($l['pace_s']) . ' /km · ' . gmdate('i:s', (int)$l['sec']),
                        'ok' => $diff === null || $diff <= 8, 'note' => $diff === null ? '' : ($diff > 8 ? "$diff s/km zu langsam" : ($diff < -8 ? abs($diff) . ' s/km schneller' : 'im Ziel'))];
                }
                if (count($cand) < (int)$s['sets']) {
                    $rows[] = ['label' => 'Intervalle', 'plan' => $s['sets'] . '×', 'actual' => count($cand) . '× erkannt', 'ok' => false,
                        'note' => 'Tipp: auf der Uhr bei jedem Intervall „Runde“ drücken'];
                }
            }
        } elseif ($present['type'] === 'strength' && !empty($present['lyfta_id'])) {
            $done = [];
            foreach (Db::all('SELECT exercise_id, COUNT(*) c FROM d3_lyfta_sets WHERE workout_id = ? GROUP BY exercise_id', [$present['lyfta_id']]) as $r) {
                $done[(int)$r['exercise_id']] = (int)$r['c'];
            }
            foreach ($session as $s) {
                if (($s['block'] ?? '') !== 'uebung') continue;
                $id = (int)($s['lyfta_id'] ?? 0);
                $rows[] = ['label' => $s['name'], 'plan' => ($s['sets'] ?? '?') . ' Sätze', 'actual' => isset($done[$id]) ? $done[$id] . ' Sätze' : '–',
                    'ok' => isset($done[$id]) && $done[$id] >= (int)($s['sets'] ?? 0)];
            }
        } else {
            $rows[] = ['label' => 'Dauer', 'plan' => $dec['duration_min'] ? $dec['duration_min'] . ' min' : '–', 'actual' => $present['duration_min'] . ' min',
                'ok' => !$dec['duration_min'] || abs($present['duration_min'] - $dec['duration_min']) <= max(5, $dec['duration_min'] * 0.2)];
        }
        return ['planned_kind' => $dec['kind'], 'rows' => $rows];
    }

    /** Übersicht für den Trainings-Tab */
    public static function overview(int $days = 28): array
    {
        $to = now()->modify('+1 day')->format('Y-m-d');
        $from = now()->modify("-$days days")->format('Y-m-d');
        Rating::rateMissing(array_column(self::trainings($from, $to), 'id'));
        $list = self::trainings($from, $to);
        $byType = [];
        foreach ($list as $t) {
            $k = $t['type'];
            $byType[$k] ??= ['type' => $k, 'count' => 0, 'minutes' => 0, 'km' => 0.0];
            $byType[$k]['count']++;
            $byType[$k]['minutes'] += $t['duration_min'];
            $byType[$k]['km'] += (float)($t['distance_km'] ?? 0);
        }
        // Wochen (12) nach Art
        $weeks = [];
        $start = new DateTimeImmutable('monday this week');
        $start = $start->modify('-11 weeks');
        foreach (self::trainings($start->format('Y-m-d'), $to) as $t) {
            $wk = (new DateTimeImmutable($t['day']))->modify('monday this week')->format('Y-m-d');
            $weeks[$wk][$t['type']] = ($weeks[$wk][$t['type']] ?? 0) + $t['duration_min'];
        }
        $weekRows = [];
        for ($i = 0; $i < 12; $i++) {
            $wk = $start->modify("+$i weeks")->format('Y-m-d');
            $weekRows[] = ['week' => $wk] + ($weeks[$wk] ?? []);
        }
        // Belastung: akut/chronisch über 8 Wochen
        $s = Aggregator::series(now()->modify('-90 days')->format('Y-m-d'), today(), ['training_load']);
        $acwr = [];
        for ($i = 55; $i >= 0; $i--) {
            $d = now()->modify("-$i days");
            $a = 0.0;
            $c = 0.0;
            for ($j = 1; $j <= 28; $j++) {
                $v = $s['training_load'][$d->modify("-$j days")->format('Y-m-d')] ?? 0;
                if ($j <= 7) $a += $v;
                $c += $v;
            }
            $acwr[] = ['day' => $d->format('Y-m-d'), 'acute' => round($a / 7, 1), 'chronic' => round($c / 28, 1), 'ratio' => $c > 0 ? round(($a / 7) / ($c / 28), 2) : null];
        }
        $runs = self::recentRuns(40, $to);
        return [
            'days' => $days,
            'list' => array_slice($list, 0, 80),
            'by_type' => array_values($byType),
            'weeks' => $weekRows,
            'acwr' => $acwr,
            'body_parts' => Lyfta::available() ? Lyfta::volumeByBodyPart($from, $to) : [],
            'top_exercises' => Lyfta::available() ? array_slice(array_values(array_filter(Lyfta::exerciseStats(40), fn($e) => $e['sessions'] > 0)), 0, 15) : [],
            'records' => self::recentRecords(30),
            'runs' => [
                'count' => count($runs),
                'km' => round(array_sum(array_column($runs, 'km')), 1),
                'best_pace' => $runs ? self::paceStr(min(array_filter(array_column($runs, 'pace_s')) ?: [0])) : null,
                'longest_km' => $runs ? max(array_column($runs, 'km')) : null,
                'list' => array_slice($runs, 0, 20),
            ],
            'yoga' => Yoga::stats(),
            'zones' => self::runZones(),
            'ratings' => Rating::trend($days),
            'max_hr' => self::maxHr(),
            'lyfta' => ['configured' => Lyfta::configured(), 'last_sync' => Settings::get('lyfta_last_sync')],
        ];
    }

    /**
     * Deine Laufzonen: Pace-Zonen aus deinen besten Abschnitten (km-Splits) bzw. Läufen,
     * Pulszonen, Verteilung locker/mittel/hart der letzten 4 Wochen und aerobe Effizienz.
     */
    public static function runZones(): array
    {
        $runs = array_values(array_filter(Aggregator::dedupedWorkouts(now()->modify('-120 days')->format('Y-m-d 00:00:00'), now()->modify('+1 day')->format('Y-m-d 00:00:00')),
            fn($w) => in_array($w['category'], ['cardio', 'hiit'], true) && (float)$w['distance_km'] > 0.3));
        $runs = array_values(array_filter($runs, fn($w) => Aggregator::isRun($w)));
        // 1) Referenz-Pace ≈ 5-km-Wettkampftempo: beste 5 km am Stück aus Splits, sonst Riegel-Hochrechnung
        $best = null;
        $basis = '';
        foreach ($runs as $w) {
            $det = $w['details_json'] ? (array)json_decode((string)$w['details_json'], true) : [];
            $p = array_values(array_filter(array_map(fn($sp) => ($sp['km'] ?? 1) >= 0.9 ? ($sp['pace_s'] ?? null) : null, (array)($det['splits'] ?? []))));
            foreach ([5 => 1.0, 4 => 1.015, 3 => 1.03] as $k => $f) {
                if (count($p) < $k) continue;
                for ($i = 0; $i + $k <= count($p); $i++) {
                    $v = array_sum(array_slice($p, $i, $k)) / $k * $f;
                    if ($best === null || $v < $best) { $best = $v; $basis = "beste $k km am Stück (" . substr($w['start_at'], 0, 10) . ')'; }
                }
                break;
            }
            if ((float)$w['distance_km'] >= 3) {
                $t = (float)$w['duration_min'] * 60;
                $v = $t * (5 / (float)$w['distance_km']) ** 1.06 / 5;
                if ($best === null || $v < $best * 0.97) { $best = $v; $basis = 'hochgerechnet aus Lauf am ' . substr($w['start_at'], 0, 10); }
            }
        }
        $zb = self::hrZoneBounds();
        $hrRange = fn($a, $b) => $zb['bounds'][$a] . '–' . ($b < 5 ? $zb['bounds'][$b] - 1 : $zb['max']);
        $pace = [];
        if ($best) {
            $z = fn($a, $b) => self::paceStr($best * $a) . '–' . self::paceStr($best * $b);
            $pace = [
                ['key' => 'recovery', 'name' => 'Regeneration', 'pace' => 'langsamer als ' . self::paceStr($best * 1.40), 'hr' => 'unter ' . $zb['bounds'][1], 'use' => 'nach Spielen, sehr locker'],
                ['key' => 'easy', 'name' => 'Locker (Grundlage)', 'pace' => $z(1.22, 1.38), 'hr' => $hrRange(1, 2), 'use' => 'der Großteil deiner Läufe'],
                ['key' => 'steady', 'name' => 'Dauerlauf zügig', 'pace' => $z(1.12, 1.20), 'hr' => $hrRange(2, 3), 'use' => 'längere zügige Läufe'],
                ['key' => 'threshold', 'name' => 'Schwelle (Tempo)', 'pace' => $z(1.04, 1.09), 'hr' => $hrRange(3, 4), 'use' => 'Tempoläufe 15–30 min, 3–4 × 8 min'],
                ['key' => 'interval', 'name' => 'Intervall (VO₂max)', 'pace' => $z(0.97, 1.01), 'hr' => $hrRange(4, 5), 'use' => '3–5 min Intervalle'],
                ['key' => 'speed', 'name' => 'Schnelligkeit', 'pace' => 'schneller als ' . self::paceStr($best * 0.95), 'hr' => '–', 'use' => '200–400 m, Sprints'],
            ];
        }
        // 2) Verteilung der Lauf-/Ausdauer-Minuten (28 Tage) nach Pulszonen
        $dist = ['easy' => 0, 'moderate' => 0, 'hard' => 0];
        foreach (array_filter(Aggregator::dedupedWorkouts(now()->modify('-28 days')->format('Y-m-d 00:00:00'), now()->modify('+1 day')->format('Y-m-d 00:00:00')), fn($w) => in_array($w['category'], ['cardio', 'hiit'], true)) as $w) {
            foreach (self::hrBetween($w['start_at'], $w['end_at']) as $r) {
                $zi = self::zoneIdx($r[1], $zb['bounds']);
                if ($zi < 0) continue;
                $dist[$zi <= 1 ? 'easy' : ($zi === 2 ? 'moderate' : 'hard')]++;
            }
        }
        $total = array_sum($dist);
        $pct = $total ? array_map(fn($v) => (int)round($v / $total * 100), $dist) : null;
        $advice = '';
        if ($pct) {
            if ($pct['easy'] < 70) $advice = "Nur {$pct['easy']} % deiner Ausdauer-Minuten waren locker (Ziel ca. 80 %). Mehr Läufe wirklich langsam – das macht dich auf Dauer schneller.";
            elseif ($pct['hard'] < 5 && $total > 120) $advice = 'Fast alles locker – eine Einheit pro Woche mit Intervallen oder Tempo bringt neue Reize.';
            else $advice = 'Gute Verteilung – überwiegend locker, gezielt hart.';
        }
        // 3) Aerobe Effizienz: Meter pro Herzschlag bei Läufen (steigt = fitter)
        $eff = [];
        foreach ($runs as $w) {
            if (!$w['avg_hr'] || (float)$w['avg_hr'] < 90) continue;
            $mPerMin = (float)$w['distance_km'] * 1000 / max(1, (float)$w['duration_min']);
            $eff[] = ['day' => substr($w['start_at'], 0, 10), 'value' => round($mPerMin / (float)$w['avg_hr'], 3)];
        }
        $trend = null;
        if (count($eff) >= 6) {
            $n = intdiv(count($eff), 3);
            $a = array_sum(array_column(array_slice($eff, 0, $n), 'value')) / $n;
            $b = array_sum(array_column(array_slice($eff, -$n), 'value')) / $n;
            $trend = round(($b - $a) / $a * 100, 1);
        }
        return [
            'reference_pace' => $best ? self::paceStr($best) : null,
            'basis' => $basis,
            'pace' => $pace,
            'hr' => ['bounds' => $zb['bounds'], 'max' => $zb['max'], 'rest' => $zb['rest'], 'method' => $zb['method']],
            'distribution' => $pct, 'minutes' => $total, 'advice' => $advice,
            'efficiency' => $eff, 'efficiency_trend_pct' => $trend,
        ];
    }

    /** Kompakt für die KI */
    public static function zonesForPrompt(): array
    {
        $z = self::runZones();
        return array_filter([
            'pace_zones' => $z['pace'] ? array_column(array_map(fn($p) => [$p['key'], $p['pace'] . ' /km, Puls ' . $p['hr']], $z['pace']), 1, 0) : null,
            'intensity_mix_28d' => $z['distribution'],
            'aerobic_efficiency_trend_pct' => $z['efficiency_trend_pct'],
        ], fn($v) => $v !== null && $v !== []);
    }

    /** Neue Bestwerte (geschätztes Maximum) in den letzten X Tagen */
    public static function recentRecords(int $days): array
    {
        if (!Lyfta::available()) return [];
        $since = now()->modify("-$days days")->format('Y-m-d H:i:s');
        $rows = Db::all('SELECT s.exercise_id, s.exercise_name, MAX(s.weight * (1 + LEAST(s.reps, 12) / 30)) AS best, MAX(w.performed_at) AS at
                         FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id
                         WHERE w.performed_at >= ? AND s.weight > 0 AND s.reps BETWEEN 1 AND 12 AND s.set_type = 0 GROUP BY s.exercise_id, s.exercise_name', [$since]);
        $out = [];
        foreach ($rows as $r) {
            $before = Db::value('SELECT MAX(s.weight * (1 + LEAST(s.reps, 12) / 30)) FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id
                                 WHERE s.exercise_id = ? AND w.performed_at < ? AND s.weight > 0 AND s.reps BETWEEN 1 AND 12 AND s.set_type = 0', [$r['exercise_id'], $since]);
            if ($before !== null && (float)$r['best'] > (float)$before + 0.4) {
                $out[] = ['exercise_id' => (int)$r['exercise_id'], 'name' => $r['exercise_name'], 'e1rm' => round((float)$r['best'], 1), 'before' => round((float)$before, 1), 'day' => substr($r['at'], 0, 10)];
            }
        }
        usort($out, fn($a, $b) => strcmp($b['day'], $a['day']));
        return array_slice($out, 0, 10);
    }

    // ------------------------------------------------------------------ Tagesdetails (Statistik → Tag antippen)

    public static function dayDetail(string $day): array
    {
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $hr = self::hrBetween("$day 00:00:00", "$next 00:00:00");
        $hourly = ['steps_hour' => array_fill(0, 24, null), 'active_kcal_hour' => array_fill(0, 24, null)];
        foreach (Db::all('SELECT metric, ts, value FROM d3_intraday WHERE ts >= ? AND ts < ?', ["$day 00:00:00", "$next 00:00:00"]) as $r) {
            $hourly[$r['metric']][(int)substr($r['ts'], 11, 2)] = (float)$r['value'];
        }
        return [
            'day' => $day,
            'values' => Aggregator::dayValues($day),
            'hr' => array_map(fn($r) => [substr($r[0], 11, 5), $r[1], $r[2], $r[3]], $hr),
            'max_hr' => self::maxHr(),
            'steps_hour' => $hourly['steps_hour'],
            'kcal_hour' => $hourly['active_kcal_hour'],
            'sleep' => self::hypnogram($day),
            'workouts' => self::trainings($day, $next),
            'decision' => Decision::summary(Decision::get($day)),
            'readiness' => Readiness::forDay($day),
        ];
    }

    /** Schlafphasen der Nacht vor $day */
    public static function hypnogram(string $day): array
    {
        $winFrom = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d') . ' 20:00:00';
        $rows = Db::all("SELECT start_at, end_at, text_value, source FROM d3_health_samples WHERE metric = 'sleep' AND end_at >= ? AND end_at < ? ORDER BY start_at",
            [$winFrom, "$day 20:00:00"]);
        $best = Aggregator::bestSource(array_column($rows, 'source'));
        $google = $best ? array_values(array_filter($rows, fn($r) => $r['source'] === $best)) : [];
        if ($google) $rows = $google;
        else {
            // nur eine Quelle verwenden (die mit den meisten Einträgen)
            $by = [];
            foreach ($rows as $r) $by[$r['source']][] = $r;
            uasort($by, fn($a, $b) => count($b) <=> count($a));
            $rows = $by ? reset($by) : [];
        }
        return array_values(array_map(fn($r) => ['stage' => $r['text_value'], 'start' => $r['start_at'], 'end' => $r['end_at']],
            array_filter($rows, fn($r) => $r['text_value'] !== 'inbed')));
    }

    // ------------------------------------------------------------------ Zusammenhänge, Auffälligkeiten, Bestwerte

    private static function pearson(array $x, array $y): ?array
    {
        $n = count($x);
        if ($n < 8) return null;
        $mx = array_sum($x) / $n;
        $my = array_sum($y) / $n;
        $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sxy += ($x[$i] - $mx) * ($y[$i] - $my);
            $sxx += ($x[$i] - $mx) ** 2;
            $syy += ($y[$i] - $my) ** 2;
        }
        if ($sxx <= 0 || $syy <= 0) return null;
        return ['r' => round($sxy / sqrt($sxx * $syy), 2), 'n' => $n];
    }

    /** Ausgewählte Zusammenhänge zwischen Schlaf, Erholung und Leistung */
    public static function correlations(string $from, string $to): array
    {
        $metrics = ['sleep_min', 'hrv', 'resting_hr', 'training_load', 'steps', 'sleep_deep_min'];
        $s = Aggregator::series((new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d'), $to, $metrics);
        $readiness = [];
        foreach (Db::all('SELECT day, readiness FROM d3_decisions WHERE day >= ? AND day <= ? AND readiness IS NOT NULL', [$from, $to]) as $r) {
            $readiness[$r['day']] = (float)$r['readiness'];
        }
        $volume = [];
        if (Lyfta::available()) {
            foreach (Db::all('SELECT DATE(performed_at) d, SUM(volume) v FROM d3_lyfta_workouts WHERE performed_at >= ? AND performed_at <= ? GROUP BY DATE(performed_at)', ["$from 00:00:00", "$to 23:59:59"]) as $r) {
                $volume[$r['d']] = (float)$r['v'];
            }
        }
        $s['readiness'] = $readiness;
        $s['lyfta_volume'] = $volume;
        $pairs = [
            ['sleep_min', 'hrv', 0, 'Schlafdauer', 'HRV am Morgen'],
            ['sleep_min', 'resting_hr', 0, 'Schlafdauer', 'Ruhepuls'],
            ['sleep_deep_min', 'hrv', 0, 'Tiefschlaf', 'HRV'],
            ['training_load', 'hrv', 1, 'Belastung am Vortag', 'HRV am nächsten Morgen'],
            ['training_load', 'resting_hr', 1, 'Belastung am Vortag', 'Ruhepuls am nächsten Morgen'],
            ['sleep_min', 'lyfta_volume', 0, 'Schlafdauer', 'Kraft-Volumen am selben Tag'],
            ['readiness', 'lyfta_volume', 0, 'Bereitschaft', 'Kraft-Volumen'],
            ['steps', 'sleep_min', -1, 'Schritte am Tag', 'Schlaf in der Nacht danach'],
        ];
        $out = [];
        foreach ($pairs as [$a, $b, $lag, $la, $lb]) {
            $x = [];
            $y = [];
            for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
                $dayB = $d->format('Y-m-d');
                $dayA = $lag === 0 ? $dayB : $d->modify(($lag > 0 ? '-' : '+') . abs($lag) . ' day')->format('Y-m-d');
                if (isset($s[$a][$dayA], $s[$b][$dayB])) {
                    $x[] = $s[$a][$dayA];
                    $y[] = $s[$b][$dayB];
                }
            }
            $res = self::pearson($x, $y);
            if (!$res) continue;
            $abs = abs($res['r']);
            $strength = $abs >= 0.5 ? 'deutlich' : ($abs >= 0.3 ? 'mittel' : ($abs >= 0.15 ? 'schwach' : 'kaum'));
            $dir = $res['r'] > 0 ? 'mehr → mehr' : 'mehr → weniger';
            $out[] = ['a' => $la, 'b' => $lb, 'r' => $res['r'], 'n' => $res['n'], 'strength' => $strength,
                'text' => $strength === 'kaum' ? "Kein erkennbarer Zusammenhang zwischen $la und $lb." : "$la und $lb hängen $strength zusammen ($dir).",
                'points' => array_map(fn($i) => [round($x[$i], 1), round($y[$i], 1)], array_keys($x))];
        }
        usort($out, fn($p, $q) => abs($q['r']) <=> abs($p['r']));
        return $out;
    }

    /** Auffällige Werte der letzten 14 Tage (mehr als 2 Standardabweichungen vom 60-Tage-Schnitt) */
    public static function anomalies(string $to): array
    {
        $metrics = ['hrv' => ['HRV', 'ms', true], 'resting_hr' => ['Ruhepuls', 'bpm', false], 'sleep_min' => ['Schlaf', 'min', true],
            'spo2' => ['Sauerstoffsättigung', '%', true], 'skin_temp' => ['Hauttemperatur (Abw.)', '°C', null], 'resp_rate' => ['Atemfrequenz', '/min', null]];
        $from = (new DateTimeImmutable($to))->modify('-75 days')->format('Y-m-d');
        $s = Aggregator::series($from, $to, array_keys($metrics));
        $recentFrom = (new DateTimeImmutable($to))->modify('-13 days')->format('Y-m-d');
        $out = [];
        foreach ($metrics as $m => [$label, $unit, $higherBetter]) {
            $base = array_values(array_filter($s[$m], fn($d) => $d < $recentFrom, ARRAY_FILTER_USE_KEY));
            if (count($base) < 14) continue;
            $mean = array_sum($base) / count($base);
            $sd = sqrt(array_sum(array_map(fn($v) => ($v - $mean) ** 2, $base)) / count($base));
            if ($sd <= 0) continue;
            foreach ($s[$m] as $d => $v) {
                if ($d < $recentFrom) continue;
                $z = ($v - $mean) / $sd;
                if (abs($z) >= 2) {
                    $out[] = ['day' => $d, 'metric' => $m, 'label' => $label, 'value' => round($v, 1), 'unit' => $unit, 'mean' => round($mean, 1), 'z' => round($z, 1),
                        'good' => $higherBetter === null ? null : (($z > 0) === $higherBetter)];
                }
            }
        }
        usort($out, fn($a, $b) => strcmp($b['day'], $a['day']));
        return $out;
    }

    public static function bests(string $from, string $to): array
    {
        $defs = [
            ['steps', 'MAX', 'Meiste Schritte', ''], ['sleep_min', 'MAX', 'Längster Schlaf', 'min'], ['hrv', 'MAX', 'Höchste HRV', 'ms'],
            ['resting_hr', 'MIN', 'Niedrigster Ruhepuls', 'bpm'], ['active_kcal', 'MAX', 'Aktivste Tag', 'kcal'], ['training_load', 'MAX', 'Höchste Belastung', ''],
            ['run_km', 'MAX', 'Längster Lauf-Tag', 'km'],
        ];
        $out = [];
        foreach ($defs as [$m, $fn, $label, $unit]) {
            $order = $fn === 'MAX' ? 'DESC' : 'ASC';
            $r = Db::one("SELECT day, value FROM d3_daily_metrics WHERE metric = ? AND day >= ? AND day <= ? AND value > 0 ORDER BY value $order LIMIT 1", [$m, $from, $to]);
            if ($r) $out[] = ['metric' => $m, 'label' => $label, 'day' => $r['day'], 'value' => round((float)$r['value'], 1), 'unit' => $unit];
        }
        return $out;
    }
}
