<?php
declare(strict_types=1);

/**
 * Yoga & Mobility: Einheit zusammenstellen (Fokus + Minuten), speichern, Serie, Beweglichkeitstests.
 * Die KI wählt in der Tagesentscheidung nur Fokus und Dauer – die Posen stellt dirks3n selbst zusammen (keine KI-Kosten).
 */
final class Yoga
{
    public const FOCUS = [
        'football' => ['Fußballer-Mix', ['hamstrings' => 3, 'hip_flexors' => 3, 'calves' => 2, 'ankles' => 2, 'lower_back' => 2, 'hips' => 2, 'adductors' => 1]],
        'hips' => ['Hüfte & Leiste', ['hips' => 3, 'hip_flexors' => 3, 'adductors' => 2, 'lower_back' => 1]],
        'hamstrings' => ['Beinrückseite', ['hamstrings' => 3, 'calves' => 2, 'lower_back' => 2]],
        'back' => ['Rücken & Wirbelsäule', ['lower_back' => 3, 'spine' => 3, 'hips' => 1]],
        'calves_ankles' => ['Waden & Sprunggelenke', ['calves' => 3, 'ankles' => 3, 'hamstrings' => 1]],
        'recovery' => ['Regeneration', ['breath' => 2, 'hips' => 2, 'lower_back' => 2, 'hamstrings' => 2, 'spine' => 1]],
        'activation' => ['Aktivierung', ['hip_flexors' => 2, 'hamstrings' => 2, 'ankles' => 2, 'balance' => 1, 'core' => 1]],
    ];

    /** Selbst gemessene Beweglichkeitstests */
    public const TESTS = [
        'sit_reach' => ['Sitz-Reichweite', 'cm', true, 'Im Sitzen, Beine gestreckt: Wie weit kommen die Fingerspitzen über die Fußsohlen hinaus? (vor den Füßen = negativ)'],
        'knee_wall_l' => ['Knie zur Wand links', 'cm', true, 'Ferse bleibt am Boden, Knie berührt die Wand: größter Abstand Zehen – Wand.'],
        'knee_wall_r' => ['Knie zur Wand rechts', 'cm', true, 'Wie links, mit dem rechten Fuß vorn.'],
        'leg_raise_l' => ['Beinheben links', '°', true, 'Rückenlage, gestrecktes Bein heben: Winkel zum Boden (ca. schätzen oder per Handy-App messen).'],
        'leg_raise_r' => ['Beinheben rechts', '°', true, 'Wie links.'],
        'deep_squat' => ['Tiefe Hocke', 's', true, 'Wie lange hältst du die tiefe Hocke mit Fersen am Boden (max. 120 s)?'],
    ];

    /** Programme über mehrere Wochen: jede abgeschlossene Einheit (ab 5 min, max. 1 pro Tag) zählt als Schritt */
    public const PROGRAMS = [
        'morning7' => ['7 Tage Morgen-Mobility', 'Kurz und wach: jeden Morgen 10 Minuten Aktivierung.', 7, [['activation', 10]]],
        'hips14' => ['Hüfte frei in 2 Wochen', 'Hüftbeuger, Gesäß und Leiste – wird von 12 auf 20 Minuten länger.', 10, [['hips', 12], ['hips', 15], ['football', 15], ['hips', 20]]],
        'hamstrings21' => ['Beinrückseite in 3 Wochen', 'Für die Sitz-Reichweite: Beinbeuger und Waden, am Ende misst du nach.', 12, [['hamstrings', 12], ['calves_ankles', 12], ['hamstrings', 15], ['hamstrings', 20]]],
        'back10' => ['Rücken entlasten', 'Ruhige Einheiten für unteren Rücken und Wirbelsäule – gut nach langen Sitztagen.', 8, [['back', 12], ['recovery', 15], ['back', 15]]],
        'football28' => ['Fußballer: 4 Wochen', 'Drei Einheiten pro Woche rund um Training und Spiel – Verletzungsvorbeugung.', 12, [['football', 15], ['activation', 10], ['recovery', 20], ['football', 20]]],
    ];

    private const TRANSITION_S = 8;  // Zeit zum Wechseln in die nächste Pose
    private const SIDE_SWITCH_S = 5; // Seitenwechsel

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_yoga_sessions');
    }

    // ------------------------------------------------------------------ Einheit zusammenstellen

    /**
     * @return array{title:string, focus:string, minutes:int, steps:array}
     * steps: [{key, side ('' | 'rechts' | 'links'), hold, transition}]
     */
    public static function build(string $focus, int $minutes, string $day = '', string $intensity = 'mittel'): array
    {
        $focus = isset(self::FOCUS[$focus]) ? $focus : 'football';
        $minutes = max(5, min(60, $minutes));
        $budget = $minutes * 60;
        $poses = YogaPoses::POSES;
        $weights = self::FOCUS[$focus][1];
        $holdFactor = $focus === 'recovery' ? 1.3 : ($focus === 'activation' ? 0.7 : ($intensity === 'leicht' ? 1.15 : 1.0));
        if ($minutes <= 15) $holdFactor *= 0.85;

        // Anfang und Ende stehen fest
        if ($focus === 'activation') {
            $open = ['leg_swings', 'world_greatest'];
            $close = ['mountain'];
        } else {
            $open = $minutes >= 20 ? ['breath', 'cat_cow'] : ['cat_cow'];
            $close = $minutes >= 15 ? ['supine_twist', 'savasana'] : ['childs'];
        }
        $savasana = (int)min(300, max(60, $budget * 0.08));

        // Passende Posen bewerten
        $seed = crc32(($day ?: today()) . $focus);
        $scored = [];
        foreach ($poses as $k => $p) {
            if (in_array($k, array_merge($open, $close, ['savasana', 'mountain', 'breath']), true)) continue;
            if ($focus === 'activation' && in_array($p[1], ['supine', 'prone'], true) && $k !== 'bridge') continue;
            if ($focus === 'recovery' && in_array($k, ['plank', 'side_plank', 'leg_swings', 'world_greatest', 'tree', 'quad_stand'], true)) continue;
            $score = 0.0;
            foreach ($p[4] as $t) $score += $weights[$t] ?? 0;
            if ($score <= 0) continue;
            // etwas Abwechslung von Tag zu Tag
            $score += (crc32($k . $seed) % 100) / 60;
            $scored[$k] = $score;
        }
        arsort($scored);

        $cost = function (string $k) use ($poses, $holdFactor): int {
            $p = $poses[$k];
            $hold = self::hold($p[3], $holdFactor);
            return $p[2] ? 2 * $hold + self::SIDE_SWITCH_S + self::TRANSITION_S : $hold + self::TRANSITION_S;
        };
        $used = 0;
        foreach (array_merge($open, $close) as $k) {
            $used += $k === 'savasana' ? $savasana + self::TRANSITION_S : $cost($k);
        }
        $main = [];
        foreach (array_keys($scored) as $k) {
            $c = $cost($k);
            if ($used + $c > $budget + 20) continue;
            $main[] = $k;
            $used += $c;
        }
        // Reihenfolge für einen ruhigen Ablauf: Stehen → Knien → Bauch → Sitzen → Rücken
        $order = ['stand' => 0, 'kneel' => 1, 'prone' => 2, 'seated' => 3, 'supine' => 4];
        usort($main, fn($a, $b) => $order[$poses[$a][1]] <=> $order[$poses[$b][1]] ?: strcmp($a, $b));
        // Restzeit auf die Endentspannung bzw. Haltezeiten verteilen
        $rest = $budget - $used;
        if (in_array('savasana', $close, true) && $rest > 0) $savasana = min(480, $savasana + $rest);

        $steps = [];
        foreach (array_merge($open, $main, $close) as $k) {
            $p = $poses[$k];
            $hold = $k === 'savasana' ? $savasana : self::hold($p[3], $holdFactor);
            if ($p[2]) {
                $steps[] = ['key' => $k, 'side' => 'rechts', 'hold' => $hold, 'transition' => self::TRANSITION_S];
                $steps[] = ['key' => $k, 'side' => 'links', 'hold' => $hold, 'transition' => self::SIDE_SWITCH_S];
            } else {
                $steps[] = ['key' => $k, 'side' => '', 'hold' => $hold, 'transition' => self::TRANSITION_S];
            }
        }
        $total = array_sum(array_map(fn($s) => $s['hold'] + $s['transition'], $steps));
        return [
            'title' => self::FOCUS[$focus][0],
            'focus' => $focus,
            'minutes' => (int)round($total / 60),
            'seconds' => $total,
            'steps' => $steps,
        ];
    }

    private static function hold(int $base, float $factor): int
    {
        return (int)max(20, round($base * $factor / 5) * 5);
    }

    /** Plan für heute: aus der Tagesentscheidung (Fokus/Minuten) oder Standard 30 min Fußballer-Mix */
    public static function today(?string $focus = null, ?int $minutes = null): array
    {
        $dec = Decision::get(today());
        $y = $dec['details']['yoga'] ?? null;
        $prog = self::program();
        $pStep = $prog && !$prog['done'] ? $prog['next'] : null;
        $f = $focus ?: ($y['focus'] ?? ($pStep['focus'] ?? 'football'));
        $m = $minutes ?: (int)($y['minutes'] ?? ($pStep['minutes'] ?? 30));
        $plan = self::build($f, $m, today(), $dec['intensity'] ?? 'mittel');
        $plan['coach_note'] = $y['note'] ?? '';
        $plan['from_coach'] = $y !== null && !$focus && !$minutes;
        $plan['from_program'] = !$plan['from_coach'] && $pStep && !$focus && !$minutes ? $prog['name'] : null;
        return $plan;
    }

    // ------------------------------------------------------------------ Programme

    public static function program(): ?array
    {
        $s = (array)Settings::get('yoga_program', []);
        if (empty($s['key']) || !isset(self::PROGRAMS[$s['key']])) return null;
        [$name, $desc, $n, $cycle] = self::PROGRAMS[$s['key']];
        $done = count((array)($s['days'] ?? []));
        $step = $cycle[$done % count($cycle)];
        return ['key' => $s['key'], 'name' => $name, 'description' => $desc, 'sessions' => $n, 'done_sessions' => min($n, $done), 'started' => $s['started'] ?? null,
            'pct' => (int)round(min($n, $done) / $n * 100), 'done' => $done >= $n, 'done_today' => in_array(today(), (array)($s['days'] ?? []), true),
            'next' => ['focus' => $step[0], 'focus_name' => self::FOCUS[$step[0]][0], 'minutes' => $step[1]]];
    }

    public static function programs(): array
    {
        $cur = self::program();
        $hist = (array)Settings::get('yoga_programs_done', []);
        return array_map(fn($k, $p) => ['key' => $k, 'name' => $p[0], 'description' => $p[1], 'sessions' => $p[2],
            'minutes' => array_values(array_unique(array_map(fn($c) => $c[1], $p[3]))), 'active' => $cur && $cur['key'] === $k, 'finished' => (int)($hist[$k] ?? 0)],
            array_keys(self::PROGRAMS), self::PROGRAMS);
    }

    public static function setProgram(?string $key): ?array
    {
        if ($key === null || $key === '') { Settings::set('yoga_program', []); return null; }
        if (!isset(self::PROGRAMS[$key])) throw new InvalidArgumentException('Unbekanntes Programm');
        Settings::set('yoga_program', ['key' => $key, 'started' => today(), 'days' => []]);
        return self::program();
    }

    /** Nach einer Einheit: Programmschritt zählen (einmal pro Tag) */
    private static function countProgram(string $day, int $sec): ?array
    {
        $s = (array)Settings::get('yoga_program', []);
        if (empty($s['key']) || !isset(self::PROGRAMS[$s['key']]) || $sec < 300) return null;
        $days = (array)($s['days'] ?? []);
        if (in_array($day, $days, true)) return self::program();
        $days[] = $day;
        $s['days'] = $days;
        Settings::set('yoga_program', $s);
        $p = self::program();
        if ($p && $p['done'] && count($days) === $p['sessions']) {
            $h = (array)Settings::get('yoga_programs_done', []);
            $h[$s['key']] = (int)($h[$s['key']] ?? 0) + 1;
            Settings::set('yoga_programs_done', $h);
            Notify::add('yoga', 'Programm geschafft', $p['name'] . ': alle ' . $p['sessions'] . ' Einheiten erledigt. Zeit, die Beweglichkeit neu zu messen.', '#/yoga', true);
        }
        return $p;
    }

    // ------------------------------------------------------------------ Bibliothek mit Progressionen

    public static function library(): array
    {
        $count = [];
        if (self::available()) {
            foreach (Db::all('SELECT done_json FROM d3_yoga_sessions') as $r) {
                $seen = [];
                foreach ((array)json_decode((string)$r['done_json'], true) as $d) {
                    if (($d['held'] ?? 0) >= 10 && !isset($seen[$d['key']])) { $count[$d['key']] = ($count[$d['key']] ?? 0) + 1; $seen[$d['key']] = 1; }
                }
            }
        }
        $poses = YogaPoses::all();
        foreach ($poses as $k => &$p) {
            $p['times'] = $count[$k] ?? 0;
            $p['unlocked'] = empty($p['easier']) || ($count[$p['easier']] ?? 0) >= 3 || $p['times'] > 0;
        }
        unset($p);
        return ['poses' => $poses, 'families' => array_keys(YogaPoses::PROGRESSIONS), 'targets' => YogaPoses::TARGETS,
            'positions' => ['stand' => 'Stehen', 'kneel' => 'Knien', 'seated' => 'Sitzen', 'supine' => 'Rückenlage', 'prone' => 'Bauchlage']];
    }

    // ------------------------------------------------------------------ Speichern

    /**
     * Einheit speichern. $done = [{key, side, held}] (tatsächlich gehaltene Sekunden).
     * Zählt als Mobilitäts-Training; eine gleichzeitig von der Uhr erfasste Yoga-Einheit wird nicht doppelt gezählt.
     */
    public static function finish(array $plan, array $done, string $startedAt, int $actualSec): array
    {
        $start = new DateTimeImmutable($startedAt);
        if ($start > now() || $start < now()->modify('-6 hours')) $start = now()->modify("-$actualSec seconds");
        $actualSec = max(0, min(4 * 3600, $actualSec));
        $clean = [];
        foreach (array_slice($done, 0, 200) as $d) {
            $k = (string)($d['key'] ?? '');
            if (!isset(YogaPoses::POSES[$k])) continue;
            $clean[] = ['key' => $k, 'side' => in_array($d['side'] ?? '', ['rechts', 'links'], true) ? $d['side'] : '', 'held' => max(0, min(900, (int)($d['held'] ?? 0)))];
        }
        $planned = (int)($plan['seconds'] ?? 0);
        $status = $planned > 0 && $actualSec < $planned * 0.8 ? 'partial' : 'done';
        $focus = isset(self::FOCUS[$plan['focus'] ?? '']) ? $plan['focus'] : 'football';
        $end = $start->modify("+$actualSec seconds");
        Db::run('INSERT INTO d3_yoga_sessions (day, title, focus, planned_min, actual_sec, plan_json, done_json, status, started_at, finished_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$start->format('Y-m-d'), self::FOCUS[$focus][0], $focus, (int)round($planned / 60), $actualSec,
             json_encode(array_slice((array)($plan['steps'] ?? []), 0, 200)), json_encode($clean), $status,
             $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
        $id = (int)Db::pdo()->lastInsertId();
        if ($actualSec >= 180) {
            $min = round($actualSec / 60, 1);
            Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, load_score) VALUES ('dirks3n', ?, 'mobility', ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE end_at = VALUES(end_at), duration_min = VALUES(duration_min), load_score = VALUES(load_score)",
                ['Yoga · ' . self::FOCUS[$focus][0], $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $min, round($min * HealthIngest::LOAD_FACTORS['mobility'], 1)]);
            Aggregator::recomputeDay($start->format('Y-m-d'));
        }
        Habits::autoComplete($start->format('Y-m-d'));
        $prog = self::countProgram($start->format('Y-m-d'), $actualSec);
        return ['id' => $id, 'status' => $status, 'streak' => self::streak(), 'program' => $prog];
    }

    public static function session(int $id): ?array
    {
        $r = Db::one('SELECT * FROM d3_yoga_sessions WHERE id = ?', [$id]);
        if (!$r) return null;
        $names = array_map(fn($p) => $p[0], YogaPoses::POSES);
        return [
            'id' => (int)$r['id'], 'day' => $r['day'], 'title' => $r['title'], 'focus' => $r['focus'], 'status' => $r['status'],
            'planned_min' => (int)$r['planned_min'], 'actual_min' => round((int)$r['actual_sec'] / 60, 1), 'started_at' => $r['started_at'],
            'done' => array_map(fn($d) => $d + ['name' => $names[$d['key']] ?? $d['key']], (array)json_decode((string)$r['done_json'], true)),
        ];
    }

    // ------------------------------------------------------------------ Serie & Statistik

    /** Tage in Folge mit Yoga (mind. 5 Minuten); heute zählt, wenn schon erledigt */
    public static function streak(): array
    {
        $days = array_flip(array_column(Db::all('SELECT DISTINCT day FROM d3_yoga_sessions WHERE actual_sec >= 300 AND day >= ?', [now()->modify('-400 days')->format('Y-m-d')]), 'day'));
        $cur = 0;
        $d = now();
        if (!isset($days[$d->format('Y-m-d')])) $d = $d->modify('-1 day');
        while (isset($days[$d->format('Y-m-d')])) {
            $cur++;
            $d = $d->modify('-1 day');
        }
        $longest = 0;
        $run = 0;
        $prev = null;
        $list = array_keys($days);
        sort($list);
        foreach ($list as $day) {
            $run = ($prev && (new DateTimeImmutable($prev))->modify('+1 day')->format('Y-m-d') === $day) ? $run + 1 : 1;
            $longest = max($longest, $run);
            $prev = $day;
        }
        return ['current' => $cur, 'longest' => $longest, 'done_today' => isset($days[today()])];
    }

    public static function stats(): array
    {
        if (!self::available()) return [];
        $since = now()->modify('-30 days')->format('Y-m-d');
        $agg = Db::one('SELECT COUNT(*) c, COALESCE(SUM(actual_sec),0) s FROM d3_yoga_sessions WHERE day >= ?', [$since]);
        $poseCount = [];
        foreach (Db::all('SELECT done_json FROM d3_yoga_sessions WHERE day >= ?', [now()->modify('-90 days')->format('Y-m-d')]) as $r) {
            foreach ((array)json_decode((string)$r['done_json'], true) as $d) {
                if (($d['held'] ?? 0) > 5) $poseCount[$d['key']] = ($poseCount[$d['key']] ?? 0) + 1;
            }
        }
        arsort($poseCount);
        $daily = [];
        foreach (Db::all('SELECT day, SUM(actual_sec) s FROM d3_yoga_sessions WHERE day >= ? GROUP BY day', [now()->modify('-27 days')->format('Y-m-d')]) as $r) {
            $daily[$r['day']] = round((int)$r['s'] / 60);
        }
        $cal = [];
        for ($i = 27; $i >= 0; $i--) {
            $d = now()->modify("-$i days")->format('Y-m-d');
            $cal[] = ['day' => $d, 'minutes' => $daily[$d] ?? 0];
        }
        return [
            'sessions_30d' => (int)$agg['c'],
            'minutes_30d' => (int)round((int)$agg['s'] / 60),
            'streak' => self::streak(),
            'top_poses' => array_map(fn($k, $c) => ['key' => $k, 'name' => YogaPoses::POSES[$k][0] ?? $k, 'count' => $c], array_slice(array_keys($poseCount), 0, 8), array_slice(array_values($poseCount), 0, 8)),
            'calendar' => $cal,
            'history' => array_map(fn($r) => ['id' => (int)$r['id'], 'day' => $r['day'], 'title' => $r['title'], 'minutes' => round((int)$r['actual_sec'] / 60), 'status' => $r['status']],
                Db::all('SELECT id, day, title, actual_sec, status FROM d3_yoga_sessions ORDER BY started_at DESC LIMIT 30')),
        ];
    }

    /** Kompakt für die KI */
    public static function contextForPrompt(string $day): array
    {
        if (!self::available()) return [];
        $st = self::streak();
        $last = Db::one('SELECT day, focus, actual_sec FROM d3_yoga_sessions WHERE day < ? ORDER BY started_at DESC LIMIT 1', [$day]);
        return array_filter([
            'done_today' => (bool)Db::value('SELECT COUNT(*) FROM d3_yoga_sessions WHERE day = ? AND actual_sec >= 300', [$day]),
            'streak_days' => $st['current'],
            'minutes_7d' => (int)round((int)Db::value('SELECT COALESCE(SUM(actual_sec),0) FROM d3_yoga_sessions WHERE day >= ? AND day < ?', [(new DateTimeImmutable($day))->modify('-7 days')->format('Y-m-d'), $day]) / 60),
            'last' => $last ? ['day' => $last['day'], 'focus' => $last['focus'], 'min' => (int)round((int)$last['actual_sec'] / 60)] : null,
        ], fn($v) => $v !== null);
    }

    // ------------------------------------------------------------------ Beweglichkeitstests

    public static function saveTest(string $key, float $value, string $day, string $note = ''): void
    {
        if (!isset(self::TESTS[$key])) throw new InvalidArgumentException('Unbekannter Test');
        Db::run('INSERT INTO d3_mobility_tests (test_key, day, value, note) VALUES (?,?,?,?)', [$key, $day, round($value, 1), mb_substr($note, 0, 200)]);
    }

    public static function deleteTest(int $id): void
    {
        Db::run('DELETE FROM d3_mobility_tests WHERE id = ?', [$id]);
    }

    public static function tests(): array
    {
        $out = [];
        foreach (self::TESTS as $k => [$label, $unit, $higher, $how]) {
            $rows = Db::all('SELECT id, day, value FROM d3_mobility_tests WHERE test_key = ? ORDER BY day, id', [$k]);
            $out[] = ['key' => $k, 'label' => $label, 'unit' => $unit, 'higher_is_better' => $higher, 'how' => $how,
                'values' => array_map(fn($r) => ['id' => (int)$r['id'], 'day' => $r['day'], 'value' => (float)$r['value']], $rows)];
        }
        return $out;
    }
}
