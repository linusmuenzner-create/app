<?php
declare(strict_types=1);

/**
 * Statistik-Überblick: Kacheln mit Vergleich zum Zeitraum davor, Ziele, Lernen, Ernährung,
 * Tageswerte (für Kalender-Raster und Tageszusammenfassung) und einfache Erkenntnisse.
 * Alles regelbasiert aus den eigenen Daten – keine KI-Aufrufe.
 */
final class StatsOverview
{
    public static function build(string $start, string $end, string $prevStart, string $prevEnd, array $days, array $summary, array $workouts): array
    {
        $range = count($days);
        $prevWorkouts = Analysis::trainings($prevStart, (new DateTimeImmutable($prevEnd))->modify('+1 day')->format('Y-m-d'));
        $study = self::study($start, $end);
        $studyPrev = self::study($prevStart, $prevEnd);
        $food = self::food($start, $end);
        $foodPrev = self::food($prevStart, $prevEnd);
        $s = fn($m, $k = 'sum') => $summary[$m][$k] ?? null;

        $train = count(array_filter($workouts, fn($w) => ($w['type'] ?? '') !== 'yoga'));
        $trainPrev = count(array_filter($prevWorkouts, fn($w) => ($w['type'] ?? '') !== 'yoga'));
        $prevSum = fn($m) => self::prevSum($prevStart, $prevEnd, $m);

        $tiles = [
            ['sec' => 'koerper', 'key' => 'sleep', 'label' => 'Schlaf', 'icon' => 'moon', 'v' => $s('sleep_min', 'avg'), 'p' => $s('sleep_min', 'prev_avg'), 'fmt' => 'hm', 'unit' => 'h Ø', 'hib' => true],
            ['sec' => 'koerper', 'key' => 'hrv', 'label' => 'HRV', 'icon' => 'wave', 'v' => $s('hrv', 'avg'), 'p' => $s('hrv', 'prev_avg'), 'dec' => 0, 'unit' => 'ms Ø', 'hib' => true],
            ['sec' => 'koerper', 'key' => 'rhr', 'label' => 'Ruhepuls', 'icon' => 'heart', 'v' => $s('resting_hr', 'avg'), 'p' => $s('resting_hr', 'prev_avg'), 'dec' => 0, 'unit' => 'bpm Ø', 'hib' => false],
            ['sec' => 'koerper', 'key' => 'steps', 'label' => 'Schritte', 'icon' => 'steps', 'v' => $s('steps', 'avg'), 'p' => $s('steps', 'prev_avg'), 'dec' => 0, 'unit' => 'pro Tag', 'hib' => true],
            ['sec' => 'training', 'key' => 'sessions', 'label' => 'Trainings', 'icon' => 'dumbbell', 'v' => $train, 'p' => $trainPrev, 'dec' => 0, 'unit' => 'Einheiten', 'hib' => true],
            ['sec' => 'training', 'key' => 'tmin', 'label' => 'Trainingszeit', 'icon' => 'timer', 'v' => (float)($s('training_min') ?? 0), 'p' => $prevSum('training_min'), 'fmt' => 'hm', 'unit' => 'h gesamt', 'hib' => true],
            ['sec' => 'training', 'key' => 'mob', 'label' => 'Mobility', 'icon' => 'lotus', 'v' => (float)($s('yoga_min') ?? 0), 'p' => $prevSum('yoga_min'), 'dec' => 0, 'unit' => 'min gesamt', 'hib' => true],
            ['sec' => 'training', 'key' => 'run', 'label' => 'Laufen', 'icon' => 'run', 'v' => (float)($s('run_km') ?? 0), 'p' => $prevSum('run_km'), 'dec' => 1, 'unit' => 'km gesamt', 'hib' => true],
        ];
        if ($study['available']) {
            $tiles[] = ['sec' => 'lernen', 'key' => 'study', 'label' => 'Lernzeit', 'icon' => 'book', 'v' => $study['minutes'], 'p' => $studyPrev['minutes'], 'fmt' => 'hm', 'unit' => 'h gesamt', 'hib' => true];
            $tiles[] = ['sec' => 'lernen', 'key' => 'sdays', 'label' => 'Lerntage', 'icon' => 'calendar', 'v' => $study['days_active'], 'p' => $studyPrev['days_active'], 'dec' => 0, 'unit' => "von $range Tagen", 'hib' => true];
        }
        if ($food['available'] && $food['logged'] > 0) {
            $tiles[] = ['sec' => 'ernaehrung', 'key' => 'kcal', 'label' => 'Kalorien', 'icon' => 'bowl', 'v' => $food['kcal_avg'], 'p' => $foodPrev['kcal_avg'], 'dec' => 0, 'unit' => 'kcal Ø (erfasst)', 'hib' => null];
            $tiles[] = ['sec' => 'ernaehrung', 'key' => 'protein', 'label' => 'Eiweiß', 'icon' => 'bowl', 'v' => $food['protein_avg'], 'p' => $foodPrev['protein_avg'], 'dec' => 0, 'unit' => 'g Ø (erfasst)', 'hib' => true];
        }

        // Ziele auf den Zeitraum hochgerechnet (Wochenziele × Wochen)
        $weeks = $range / 7;
        $tt = TrainingHub::targets();
        $targets = [
            ['label' => 'Trainings', 'done' => $train, 'goal' => max(1, (int)round($tt['sessions'] * $weeks)), 'unit' => ''],
            ['label' => 'Trainingsminuten', 'done' => (int)round((float)($s('training_min') ?? 0)), 'goal' => max(1, (int)round($tt['minutes'] * $weeks)), 'unit' => 'min'],
            ['label' => 'Mobility', 'done' => (int)round((float)($s('yoga_min') ?? 0)), 'goal' => max(1, (int)round($tt['mobility'] * $weeks)), 'unit' => 'min'],
        ];
        if ($study['available'] && $study['plan'] > 0) $targets[] = ['label' => 'Lernplan', 'done' => (int)round($study['minutes']), 'goal' => (int)$study['plan'], 'unit' => 'min'];
        if ($food['available'] && $food['logged'] > 0) $targets[] = ['label' => 'Eiweißziel erreicht', 'done' => $food['protein_hit'], 'goal' => $food['logged'], 'unit' => 'Tage'];

        // Tageswerte (Raster + Tageszusammenfassung)
        $daily = [];
        $sumByDay = fn($m) => Aggregator::series($start, $end, [$m])[$m] ?? [];
        $tmin = $sumByDay('training_min');
        $ymin = $sumByDay('yoga_min');
        $sleep = $sumByDay('sleep_min');
        $steps = $sumByDay('steps');
        $ready = [];
        foreach (Db::all('SELECT day, readiness FROM d3_decisions WHERE day >= ? AND day <= ?', [$start, $end]) as $r) $ready[$r['day']] = $r['readiness'] !== null ? (int)$r['readiness'] : null;
        foreach ($days as $d) {
            $daily[] = [
                'day' => $d,
                'train' => isset($tmin[$d]) ? (int)round((float)$tmin[$d]) : 0,
                'mob' => isset($ymin[$d]) ? (int)round((float)$ymin[$d]) : 0,
                'study' => (int)round($study['by_day'][$d] ?? 0),
                'kcal' => $food['by_day'][$d]['kcal'] ?? null,
                'protein' => $food['by_day'][$d]['protein'] ?? null,
                'sleep' => isset($sleep[$d]) ? (int)round((float)$sleep[$d]) : null,
                'steps' => isset($steps[$d]) ? (int)$steps[$d] : null,
                'readiness' => $ready[$d] ?? null,
            ];
        }

        return [
            'tiles' => $tiles,
            'targets' => $targets,
            'daily' => $daily,
            'study' => ['available' => $study['available'], 'minutes' => $study['minutes'], 'subtests' => $study['subtests'], 'plan' => $study['plan']],
            'food' => ['available' => $food['available'], 'logged' => $food['logged'], 'targets' => $food['available'] ? Nutrition::targets() : null],
            'insights' => self::insights($tiles, $targets, $daily, $range),
        ];
    }

    private static function prevSum(string $a, string $b, string $m): ?float
    {
        $v = Aggregator::series($a, $b, [$m])[$m] ?? [];
        return $v ? (float)array_sum($v) : null;
    }

    private static function study(string $start, string $end): array
    {
        if (!Aggregator::hasTable('d3_study_sessions')) return ['available' => false, 'minutes' => 0, 'days_active' => 0, 'by_day' => [], 'subtests' => [], 'plan' => 0];
        $to = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $by = [];
        foreach (Db::all('SELECT DATE(started_at) d, SUM(minutes) m FROM d3_study_sessions WHERE started_at >= ? AND started_at < ? GROUP BY DATE(started_at)', ["$start 00:00:00", "$to 00:00:00"]) as $r) $by[$r['d']] = (float)$r['m'];
        $subs = [];
        foreach (Db::all("SELECT COALESCE(NULLIF(subtest,''),'sonst') s, SUM(minutes) m FROM d3_study_sessions WHERE started_at >= ? AND started_at < ? GROUP BY s ORDER BY m DESC", ["$start 00:00:00", "$to 00:00:00"]) as $r) {
            $subs[] = ['key' => $r['s'], 'label' => self::subName((string)$r['s']), 'minutes' => (int)round((float)$r['m'])];
        }
        $plan = Aggregator::hasTable('d3_study_blocks')
            ? (int)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_study_blocks WHERE day >= ? AND day <= ? AND day <= ? AND status <> 'ausgelassen'", [$start, $end, today()]) : 0;
        return ['available' => true, 'minutes' => (float)array_sum($by), 'days_active' => count(array_filter($by, fn($m) => $m >= 15)), 'by_day' => $by, 'subtests' => $subs, 'plan' => $plan];
    }

    private static function subName(string $k): string
    {
        return (string)(Study::SUBTESTS[$k][0] ?? ($k === 'sonst' ? 'Sonstiges' : strtoupper($k)));
    }

    private static function food(string $start, string $end): array
    {
        if (!Nutrition::available()) return ['available' => false, 'logged' => 0, 'kcal_avg' => null, 'protein_avg' => null, 'protein_hit' => 0, 'by_day' => []];
        $t = Nutrition::targets();
        $by = [];
        foreach (Db::all('SELECT day, SUM(kcal) k, SUM(protein_g) p FROM d3_nutrition WHERE day >= ? AND day <= ? GROUP BY day', [$start, $end]) as $r) {
            $by[$r['day']] = ['kcal' => (int)$r['k'], 'protein' => (int)round((float)$r['p'])];
        }
        $n = count($by);
        return ['available' => true, 'logged' => $n,
            'kcal_avg' => $n ? array_sum(array_column($by, 'kcal')) / $n : null,
            'protein_avg' => $n ? array_sum(array_column($by, 'protein')) / $n : null,
            'protein_hit' => count(array_filter($by, fn($d) => $d['protein'] >= $t['protein'] * 0.9)),
            'by_day' => $by];
    }

    /** Kurze, verständliche Sätze – nur wenn die Daten es hergeben */
    private static function insights(array $tiles, array $targets, array $daily, int $range): array
    {
        $out = [];
        $byKey = [];
        foreach ($tiles as $t) $byKey[$t['key']] = $t;
        $cmp = function (string $k, string $what, float $minDiff, callable $txt) use ($byKey, &$out) {
            $t = $byKey[$k] ?? null;
            if (!$t || $t['v'] === null || $t['p'] === null) return;
            $diff = (float)$t['v'] - (float)$t['p'];
            if (abs($diff) < $minDiff) return;
            $good = $t['hib'] === null ? null : (($diff > 0) === $t['hib']);
            $out[] = ['good' => $good, 'sec' => $t['sec'], 'text' => $txt($diff)];
        };
        $n = fn($x, $d = 0) => number_format(abs($x), $d, ',', '.');
        $cmp('sleep', 'Schlaf', 10, fn($d) => 'Du schläfst im Schnitt ' . $n($d) . ' min ' . ($d > 0 ? 'länger' : 'kürzer') . ' als im Zeitraum davor.');
        $cmp('hrv', 'HRV', 3, fn($d) => 'Deine HRV ist ' . $n($d) . ' ms ' . ($d > 0 ? 'höher' : 'niedriger') . ' als davor' . ($d > 0 ? ' – gutes Zeichen für Erholung.' : ' – achte auf Schlaf und Pausen.'));
        $cmp('rhr', 'Ruhepuls', 2, fn($d) => 'Dein Ruhepuls liegt ' . $n($d) . ' bpm ' . ($d > 0 ? 'höher' : 'tiefer') . ' als davor.');
        $cmp('sessions', 'Trainings', 1, fn($d) => 'Du hast ' . $n($d) . ' Training' . (abs($d) == 1 ? '' : 's') . ' ' . ($d > 0 ? 'mehr' : 'weniger') . ' gemacht als im Zeitraum davor.');
        $cmp('study', 'Lernzeit', 30, fn($d) => 'Du hast ' . $n($d / 60, 1) . ' h ' . ($d > 0 ? 'mehr' : 'weniger') . ' gelernt als davor.');
        $cmp('protein', 'Eiweiß', 10, fn($d) => 'An erfassten Tagen isst du ' . $n($d) . ' g Eiweiß ' . ($d > 0 ? 'mehr' : 'weniger') . ' als davor.');

        foreach ($targets as $t) {
            $pct = $t['goal'] > 0 ? $t['done'] / $t['goal'] : 0;
            if ($pct >= 1) $out[] = ['good' => true, 'sec' => 'ziele', 'text' => "Ziel geschafft: {$t['label']} ({$t['done']} von {$t['goal']}" . ($t['unit'] ? " {$t['unit']}" : '') . ').'];
        }

        // Bester Tag: am meisten Bewegung + Lernen
        $best = null;
        foreach ($daily as $d) {
            $v = $d['train'] + $d['mob'] + $d['study'];
            if ($v > 0 && (!$best || $v > $best['v'])) $best = ['v' => $v, 'day' => $d['day']];
        }
        if ($best && $range >= 7) {
            $out[] = ['good' => true, 'sec' => 'tag', 'day' => $best['day'], 'text' => 'Aktivster Tag: ' . (new DateTimeImmutable($best['day']))->format('d.m.') . ' mit ' . $best['v'] . ' min Training, Mobility und Lernen.'];
        }
        // Schlaf vs. nächster Tag (nur wenn genug Daten)
        $short = $long = [];
        foreach ($daily as $d) {
            if ($d['sleep'] === null || $d['readiness'] === null) continue;
            if ($d['sleep'] < 390) $short[] = $d['readiness']; elseif ($d['sleep'] >= 450) $long[] = $d['readiness'];
        }
        if (count($short) >= 3 && count($long) >= 3) {
            $diff = array_sum($long) / count($long) - array_sum($short) / count($short);
            if ($diff >= 5) $out[] = ['good' => true, 'sec' => 'koerper', 'text' => 'Nach mehr als 7,5 h Schlaf ist deine Bereitschaft im Schnitt ' . round($diff) . ' Punkte höher als nach unter 6,5 h.'];
        }
        return array_slice($out, 0, 7);
    }
}
