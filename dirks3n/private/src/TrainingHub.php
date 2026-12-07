<?php
declare(strict_types=1);

/**
 * Training-Tab: Heute, Woche, Plan, Übungen – plus ruhige Spielelemente
 * (Wochenringe, Wochen-Serie, Level, Bestleistungen, Meilensteine, Monats-Challenge)
 * und Belastung/Erholung. Alles wird aus vorhandenen Daten berechnet – keine neuen Pflichten.
 */
final class TrainingHub
{
    /** Zählt als Einheit: mindestens 15 Minuten, Spaziergänge nicht */
    private static function counts(array $t): bool
    {
        return $t['duration_min'] >= 15 && $t['type'] !== 'walk';
    }

    private static function isMobility(array $t): bool
    {
        return $t['type'] === 'yoga' || $t['type'] === 'mobility' || stripos((string)$t['activity'], 'yoga') !== false || stripos((string)$t['activity'], 'mobil') !== false;
    }

    public static function targets(): array
    {
        $t = (array)Settings::get('train_targets', []);
        return ['sessions' => max(1, min(14, (int)($t['sessions'] ?? 4))), 'minutes' => max(30, min(1500, (int)($t['minutes'] ?? 180))),
            'mobility' => max(0, min(600, (int)($t['mobility'] ?? 60)))];
    }

    public static function setTargets(array $in): array
    {
        $cur = self::targets();
        foreach (['sessions', 'minutes', 'mobility'] as $k) if (isset($in[$k]) && $in[$k] !== '') $cur[$k] = (int)$in[$k];
        Settings::set('train_targets', $cur);
        return self::targets();
    }

    // ------------------------------------------------------------------ Woche

    /** Eine Woche: Plan je Tag, was gemacht wurde, Status, Ringe */
    public static function week(string $monday): array
    {
        $m = new DateTimeImmutable($monday);
        $sun = $m->modify('+7 days')->format('Y-m-d');
        $done = Analysis::trainings($m->format('Y-m-d'), $sun);
        $byDay = [];
        foreach ($done as $t) $byDay[$t['day']][] = $t;
        $days = [];
        $planned = 0;
        $plannedMin = 0;
        for ($i = 0; $i < 7; $i++) {
            $d = $m->modify("+$i days")->format('Y-m-d');
            $plans = array_values(array_filter(Plan::sessions($d), fn($s) => !empty($s['plan']['train'])));
            $did = $byDay[$d] ?? [];
            $real = array_values(array_filter($did, [self::class, 'counts']));
            $planned += count($plans);
            $plannedMin += array_sum(array_map(fn($s) => (int)($s['plan']['duration_min'] ?? 0), $plans));
            $status = $real ? 'done' : ($plans ? ($d < today() ? 'missed' : ($d === today() ? 'today' : 'planned')) : 'rest');
            $days[] = ['day' => $d, 'status' => $status,
                'plans' => array_map(fn($s) => ['nr' => $s['nr'], 'kind' => $s['plan']['kind'] ?? '', 'focus' => $s['plan']['focus'] ?? '', 'intensity' => $s['plan']['intensity'] ?? '',
                    'duration_min' => (int)($s['plan']['duration_min'] ?? 0), 'time' => $s['time']], $plans),
                'done' => array_map(fn($t) => ['id' => $t['id'], 'activity' => $t['activity'], 'type' => $t['type'], 'minutes' => $t['duration_min'], 'score' => $t['score'],
                    'km' => $t['distance_km'], 'start' => $t['start']], $did)];
        }
        return ['monday' => $m->format('Y-m-d'), 'days' => $days, 'rings' => self::rings($done, $planned, $plannedMin), 'planned' => $planned];
    }

    /** Drei Ringe: Einheiten, Minuten, Mobility (Ziel = Plan der Woche, sonst eigenes Ziel) */
    private static function rings(array $done, int $planned, int $plannedMin): array
    {
        $t = self::targets();
        $real = array_values(array_filter($done, [self::class, 'counts']));
        $mob = array_sum(array_map(fn($x) => $x['duration_min'], array_filter($done, [self::class, 'isMobility'])));
        $mins = array_sum(array_column($real, 'duration_min'));
        $ring = fn($key, $label, $val, $goal, $unit) => ['key' => $key, 'label' => $label, 'value' => (int)round($val), 'goal' => (int)$goal, 'unit' => $unit,
            'pct' => $goal > 0 ? (int)min(100, round($val / $goal * 100)) : 100];
        return [
            $ring('sessions', 'Einheiten', count($real), $planned > 0 ? $planned : $t['sessions'], ''),
            $ring('minutes', 'Minuten', $mins, $plannedMin > 0 ? $plannedMin : $t['minutes'], 'min'),
            $ring('mobility', 'Mobility', $mob, $t['mobility'], 'min'),
        ];
    }

    // ------------------------------------------------------------------ Spielelemente

    /** Wochen in Folge mit vollem Einheiten-Ring (aktuelle Woche zählt erst, wenn sie voll ist) */
    public static function weekStreak(): array
    {
        $mon = new DateTimeImmutable('monday this week');
        $t = self::targets();
        $from = $mon->modify('-52 weeks')->format('Y-m-d');
        $count = [];
        foreach (Analysis::trainings($from, $mon->modify('+7 days')->format('Y-m-d')) as $x) {
            if (!self::counts($x)) continue;
            $wk = (new DateTimeImmutable($x['day']))->modify('monday this week')->format('Y-m-d');
            $count[$wk] = ($count[$wk] ?? 0) + 1;
        }
        // Ziel je Woche: geplante Einheiten, sonst eigenes Ziel; in Wochen ohne Plan höchstens 3 (keine Überforderung)
        $goalOf = function (string $wk) use ($t) {
            $n = (int)Db::value('SELECT COUNT(*) FROM d3_decisions WHERE day >= ? AND day < ? AND train = 1', [$wk, (new DateTimeImmutable($wk))->modify('+7 days')->format('Y-m-d')]);
            return $n > 0 ? $n : min(3, $t['sessions']);
        };
        $cur = 0;
        $thisDone = ($count[$mon->format('Y-m-d')] ?? 0) >= $goalOf($mon->format('Y-m-d'));
        if ($thisDone) $cur++;
        for ($w = $mon->modify('-1 week'); $w->format('Y-m-d') >= $from; $w = $w->modify('-1 week')) {
            $k = $w->format('Y-m-d');
            if (($count[$k] ?? 0) >= $goalOf($k)) $cur++; else break;
        }
        $best = (int)Settings::get('train_week_streak_best', 0);
        if ($cur > $best) { $best = $cur; Settings::set('train_week_streak_best', $best); }
        return ['weeks' => $cur, 'best' => $best, 'this_week_done' => $thisDone];
    }

    /** Gesamtwerte seit Beginn (für Level und Meilensteine) */
    private static function totals(): array
    {
        // Ergebnis 30 Minuten zwischenspeichern (die Zählung über alle Jahre ist auf dem Webspace sonst spürbar)
        $c = (array)Settings::get('train_totals_cache', []);
        if (($c['at'] ?? 0) > time() - 1800 && isset($c['data'])) return $c['data'];
        $data = self::computeTotals();
        Settings::set('train_totals_cache', ['at' => time(), 'data' => $data]);
        return $data;
    }

    public static function computeTotals(): array
    {
        $all = array_filter(Aggregator::dedupedWorkouts('2000-01-01 00:00:00', now()->modify('+1 day')->format('Y-m-d 00:00:00')), fn($w) => (float)$w['duration_min'] >= 15);
        $r = ['n' => count($all), 'm' => (int)round(array_sum(array_map(fn($w) => (float)$w['duration_min'], $all)))];
        $km = (float)Db::value("SELECT COALESCE(SUM(value),0) FROM d3_daily_metrics WHERE metric = 'run_km'");
        $vol = Lyfta::available() ? (float)Db::value('SELECT COALESCE(SUM(volume),0) FROM d3_lyfta_workouts') : 0.0;
        $mob = Aggregator::hasTable('d3_yoga_sessions') ? (int)Db::value('SELECT COUNT(*) FROM d3_yoga_sessions WHERE actual_sec >= 300') : 0;
        $prs = Lyfta::available() ? (int)Db::value('SELECT COUNT(*) FROM d3_lyfta_sets WHERE is_record = 1') : 0;
        return ['sessions' => (int)$r['n'], 'minutes' => (int)$r['m'], 'run_km' => round($km, 1), 'tonnes' => round($vol / 1000, 1), 'mobility' => $mob, 'prs' => $prs];
    }

    /** Level: 1 Punkt je Trainingsminute, 15 je Mobility-Einheit, 25 je Bestleistung. Stufen werden langsam größer. */
    public static function level(array $tot): array
    {
        $xp = $tot['minutes'] + 15 * $tot['mobility'] + 25 * $tot['prs'];
        $need = fn(int $n) => 250 * $n * ($n - 1); // Level 1: 0, 2: 500, 3: 1500, 4: 3000 …
        $lvl = 1;
        while ($need($lvl + 1) <= $xp && $lvl < 99) $lvl++;
        $a = $need($lvl);
        $b = $need($lvl + 1);
        return ['level' => $lvl, 'xp' => $xp, 'from' => $a, 'to' => $b, 'pct' => (int)round(($xp - $a) / max(1, $b - $a) * 100), 'missing' => $b - $xp];
    }

    private const MILESTONES = [
        'sessions' => ['Einheiten', '', [10, 25, 50, 100, 200, 365, 500, 1000]],
        'run_km' => ['Lauf-Kilometer', 'km', [25, 50, 100, 250, 500, 1000, 2000]],
        'tonnes' => ['Tonnen bewegt', 't', [10, 50, 100, 250, 500, 1000]],
        'mobility' => ['Mobility-Einheiten', '', [5, 10, 25, 50, 100, 200]],
        'prs' => ['Bestleistungen', '', [5, 10, 25, 50, 100]],
    ];

    public static function milestones(array $tot): array
    {
        $reached = [];
        $next = [];
        foreach (self::MILESTONES as $k => [$label, $unit, $steps]) {
            $v = (float)$tot[$k];
            $got = array_values(array_filter($steps, fn($s) => $v >= $s));
            if ($got) $reached[] = ['key' => $k, 'label' => $label, 'value' => end($got), 'unit' => $unit];
            $n = array_values(array_filter($steps, fn($s) => $v < $s))[0] ?? null;
            if ($n !== null && ($v > 0 || $k === 'sessions')) {
                $prev = $got ? end($got) : 0;
                $next[] = ['key' => $k, 'label' => $label, 'value' => $v, 'goal' => $n, 'unit' => $unit, 'pct' => (int)round(($v - $prev) / max(1, $n - $prev) * 100)];
            }
        }
        usort($next, fn($a, $b) => $b['pct'] <=> $a['pct']);
        return ['reached' => $reached, 'next' => array_slice($next, 0, 3)];
    }

    /**
     * Monats-Challenge: wechselt jeden Monat, passt sich deinem Schnitt der letzten 3 Monate an (+10 %).
     * Nur Arten, die du auch wirklich machst.
     */
    public static function challenge(?string $day = null): array
    {
        $d = new DateTimeImmutable($day ?? today());
        $first = $d->modify('first day of this month')->format('Y-m-d');
        $next = $d->modify('first day of next month')->format('Y-m-d');
        $from3 = $d->modify('first day of this month')->modify('-3 months')->format('Y-m-d');
        $measure = function (string $from, string $to): array {
            $l = Analysis::trainings($from, $to);
            $real = array_filter($l, [self::class, 'counts']);
            return [
                'sessions' => count($real),
                'mobility' => count(array_filter($l, fn($t) => self::isMobility($t) && $t['duration_min'] >= 10)),
                'run_km' => round(array_sum(array_map(fn($t) => $t['type'] === 'run' ? (float)$t['distance_km'] : 0, $l)), 1),
                'strength' => count(array_filter($real, fn($t) => $t['type'] === 'strength')),
            ];
        };
        $past = $measure($from3, $first);
        $now = $measure($first, $next);
        $defs = [
            'sessions' => ['Einheiten im ' . self::monthName($d), '', 8],
            'mobility' => ['Mobility-Einheiten im ' . self::monthName($d), '', 6],
            'run_km' => ['Kilometer laufen im ' . self::monthName($d), 'km', 20],
            'strength' => ['Krafttrainings im ' . self::monthName($d), '', 6],
        ];
        $keys = array_values(array_filter(array_keys($defs), fn($k) => $k === 'sessions' || $k === 'mobility' || $past[$k] > 0));
        $key = $keys[((int)$d->format('n') + (int)$d->format('Y')) % count($keys)];
        [$label, $unit, $min] = $defs[$key];
        $goal = max($min, (int)ceil($past[$key] / 3 * 1.1));
        if ($key === 'run_km') $goal = (int)(ceil($goal / 5) * 5);
        $daysLeft = (int)$d->diff(new DateTimeImmutable($next))->days;
        return ['key' => $key, 'label' => $label, 'unit' => $unit, 'goal' => $goal, 'value' => $now[$key], 'pct' => (int)min(100, round($now[$key] / max(1, $goal) * 100)),
            'done' => $now[$key] >= $goal, 'days_left' => $daysLeft, 'basis' => 'dein Schnitt der letzten 3 Monate + 10 %'];
    }

    private static function monthName(DateTimeImmutable $d): string
    {
        return ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'][(int)$d->format('n') - 1];
    }

    // ------------------------------------------------------------------ Belastung & Erholung

    public static function load(): array
    {
        $r = Readiness::forDay(today());
        $s = Aggregator::series(now()->modify('-35 days')->format('Y-m-d'), today(), ['training_load']);
        $a = 0.0; $c = 0.0;
        for ($j = 1; $j <= 28; $j++) {
            $v = $s['training_load'][now()->modify("-$j days")->format('Y-m-d')] ?? 0;
            if ($j <= 7) $a += $v;
            $c += $v;
        }
        $ratio = $c > 0 ? round(($a / 7) / ($c / 28), 2) : null;
        [$cls, $text] = $ratio === null ? ['none', 'Noch zu wenig Daten']
            : ($ratio > 1.5 ? ['critical', 'Deutlich mehr als gewohnt – Verletzungsrisiko, lieber locker']
            : ($ratio > 1.3 ? ['warning', 'Mehr als gewohnt – auf die Erholung achten']
            : ($ratio < 0.8 ? ['ok', 'Weniger als gewohnt – du hast Luft nach oben'] : ['good', 'Im grünen Bereich'])));
        // Muskelgruppen: wann zuletzt hart belastet (Lyfta-Sätze)
        $muscles = [];
        if (Lyfta::available()) {
            $rows = Db::all('SELECT e.body_parts, MAX(w.performed_at) at, COUNT(*) sets FROM d3_lyfta_sets s
                             JOIN d3_lyfta_workouts w ON w.id = s.workout_id JOIN d3_lyfta_exercises e ON e.id = s.exercise_id
                             WHERE w.performed_at >= ? AND s.set_type = 0 GROUP BY e.body_parts', [now()->modify('-7 days')->format('Y-m-d H:i:s')]);
            $parts = [];
            foreach ($rows as $row) {
                foreach (array_filter(array_map('trim', explode(',', (string)$row['body_parts']))) as $p) {
                    if (!isset($parts[$p]) || $row['at'] > $parts[$p]['at']) $parts[$p] = ['at' => $row['at'], 'sets' => (int)$row['sets'] + ($parts[$p]['sets'] ?? 0)];
                }
            }
            foreach ($parts as $p => $x) {
                $h = (int)round((time() - strtotime($x['at'])) / 3600);
                $need = $x['sets'] >= 8 ? 72 : 48;
                $muscles[] = ['part' => $p, 'hours' => $h, 'ready' => $h >= $need, 'pct' => (int)min(100, round($h / $need * 100)), 'need_h' => $need];
            }
            usort($muscles, fn($a, $b) => $a['pct'] <=> $b['pct']);
        }
        $hard = array_values(array_filter(Aggregator::dedupedWorkouts(now()->modify('-30 days')->format('Y-m-d 00:00:00'), now()->format('Y-m-d H:i:s')), fn($w) => (float)$w['load_score'] >= 60));
        $last = $hard ? end($hard) : null;
        return ['readiness' => ['score' => $r['score'], 'label' => $r['label']], 'acwr' => $ratio, 'acute' => round($a / 7), 'chronic' => round($c / 28),
            'status' => $cls, 'text' => $text, 'muscles' => array_slice($muscles, 0, 8),
            'last_hard_h' => $last ? (int)round((time() - strtotime($last['start_at'])) / 3600) : null];
    }

    // ------------------------------------------------------------------ Übersicht (Training → Heute)

    public static function today(): array
    {
        $tot = self::totals();
        $week = self::week((new DateTimeImmutable('monday this week'))->format('Y-m-d'));
        $todayRow = array_values(array_filter($week['days'], fn($d) => $d['day'] === today()))[0] ?? null;
        return [
            'today' => $todayRow,
            'sessions' => Plan::sessions(today()),
            'rings' => $week['rings'],
            'streak' => self::weekStreak(),
            'level' => self::level($tot),
            'totals' => $tot,
            'milestones' => self::milestones($tot),
            'challenge' => self::challenge(),
            'records' => array_slice(Analysis::recentRecords(30), 0, 5),
            'load' => self::load(),
            'targets' => self::targets(),
            'nutrition' => Nutrition::day(today()),
        ];
    }

    // ------------------------------------------------------------------ Plan (die nächsten 14 Tage)

    public static function plan(): array
    {
        $out = [];
        for ($i = 0; $i < 14; $i++) {
            $d = now()->modify("+$i days")->format('Y-m-d');
            $s = Plan::sessions($d);
            $out[] = ['day' => $d, 'sessions' => array_map(fn($x) => ['nr' => $x['nr'], 'time' => $x['time'], 'end' => $x['end'], 'origin' => $x['origin'],
                'train' => !empty($x['plan']['train']), 'kind' => $x['plan']['kind'] ?? '', 'focus' => $x['plan']['focus'] ?? '', 'intensity' => $x['plan']['intensity'] ?? '',
                'duration_min' => (int)($x['plan']['duration_min'] ?? 0), 'exercises' => count((array)($x['plan']['session'] ?? []))], $s)];
        }
        return ['days' => $out, 'templates' => Templates::all(), 'lyfta' => ['configured' => Lyfta::configured()]];
    }

    // ------------------------------------------------------------------ Übungen

    public static function exercises(): array
    {
        $list = Lyfta::available() ? Lyfta::exerciseStats(300) : [];
        $best = [];
        if ($list) {
            foreach (Db::all('SELECT exercise_id, MAX(weight * (1 + LEAST(reps, 12) / 30)) b, MAX(weight) w FROM d3_lyfta_sets WHERE weight > 0 AND reps BETWEEN 1 AND 12 AND set_type = 0 GROUP BY exercise_id') as $r) {
                $best[(int)$r['exercise_id']] = ['e1rm' => round((float)$r['b'], 1), 'top' => round((float)$r['w'], 1)];
            }
        }
        foreach ($list as &$e) {
            $e['e1rm'] = $best[$e['id']]['e1rm'] ?? null;
            $e['top'] = $best[$e['id']]['top'] ?? null;
            $e['pattern'] = Exercises::pattern($e['name']);
            $e['last'] = $e['last'] ? substr($e['last'], 0, 10) : null;
        }
        unset($e);
        $parts = [];
        foreach ($list as $e) foreach (array_filter(array_map('trim', explode(',', (string)$e['body_parts']))) as $p) $parts[$p] = ($parts[$p] ?? 0) + 1;
        arsort($parts);
        return ['list' => $list, 'parts' => array_keys($parts), 'prefs' => Exercises::prefs()];
    }
}
