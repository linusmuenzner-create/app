<?php
declare(strict_types=1);

/**
 * Habit-Tracker: Gewohnheiten mit Häufigkeit, Tageszeit, Zähler, Erinnerung (Push),
 * automatischem Abhaken (Yoga, Training, Schritte, Schlaf), Serien und Monatsauswertung.
 */
final class Habits
{
    /** Linien-Icons für Gewohnheiten (statt Emojis) */
    public const ICONS = ['habit', 'drop', 'lotus', 'stretch', 'book', 'moon', 'leaf', 'walk', 'run', 'dumbbell', 'snow', 'sun', 'phone', 'tooth', 'pill', 'edit', 'heart', 'clock'];
    private const LEGACY = ['✅' => 'habit', '💧' => 'drop', '🧘' => 'lotus', '🤸' => 'stretch', '📖' => 'book', '😴' => 'moon', '🥗' => 'leaf', '🚶' => 'walk',
        '🏃' => 'run', '💪' => 'dumbbell', '🧊' => 'snow', '☀' => 'sun', '📵' => 'phone', '🦷' => 'tooth', '💊' => 'pill', '✍' => 'edit'];

    /** Icon-Name prüfen; alte Emojis werden auf das passende Icon abgebildet */
    public static function iconOf(string $v): string
    {
        $v = trim($v);
        if (in_array($v, self::ICONS, true)) return $v;
        foreach (self::LEGACY as $e => $icon) if ($v !== '' && str_starts_with($v, $e)) return $icon;
        return 'habit';
    }

    public const PARTS = ['morning' => 'Morgens', 'midday' => 'Mittags', 'evening' => 'Abends', 'anytime' => 'Jederzeit'];
    public const PART_TIMES = ['morning' => '08:00', 'midday' => '12:30', 'evening' => '19:30', 'anytime' => '18:00'];
    public const AUTO = [
        '' => ['Manuell', null, ''],
        'yoga' => ['Yoga gemacht', 10, 'min'],
        'training' => ['Training gemacht', 20, 'min'],
        'steps' => ['Schritte erreicht', 10000, 'Schritte'],
        'sleep' => ['Genug geschlafen', 7.5, 'h'],
        'study' => ['Gelernt (TMSnat)', 20, 'min'],
    ];
    /** Ruhige Farben (Stil B); alte, kräftige Farben werden beim Anzeigen auf die neuen abgebildet */
    public const COLORS = ['#6fbf9f', '#7aa7e0', '#a395ea', '#d6a372', '#d98a9a', '#5fb3b3', '#c9a75a', '#8a97a6'];
    private const OLD_COLORS = ['#7cc000', '#1f7fd1', '#7b61e8', '#d9621f', '#d22d6b', '#0e9f8f', '#c99400', '#5b6472'];

    public static function colorOf(string $c): string
    {
        $i = array_search(strtolower($c), self::OLD_COLORS, true);
        return $i !== false ? self::COLORS[$i] : $c;
    }

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_habits');
    }

    // ------------------------------------------------------------------ Verwalten

    public static function all(bool $withArchived = false): array
    {
        $rows = Db::all('SELECT * FROM d3_habits ' . ($withArchived ? '' : 'WHERE archived = 0 ') . 'ORDER BY archived, sort, id');
        return array_map([self::class, 'present'], $rows);
    }

    private static function present(array $h): array
    {
        return [
            'id' => (int)$h['id'], 'name' => $h['name'], 'emoji' => self::iconOf((string)$h['emoji']), 'icon' => self::iconOf((string)$h['emoji']), 'color' => self::colorOf((string)$h['color']),
            'schedule_type' => $h['schedule_type'], 'weekdays' => array_map('intval', array_filter(explode(',', (string)$h['weekdays']))),
            'times_per_week' => (int)$h['times_per_week'], 'part_of_day' => $h['part_of_day'],
            'time_of_day' => $h['time_of_day'] ? substr($h['time_of_day'], 0, 5) : null, 'reminder' => (bool)$h['reminder'],
            'target_value' => $h['target_value'] !== null ? (float)$h['target_value'] : null, 'target_unit' => $h['target_unit'],
            'auto_source' => $h['auto_source'], 'auto_threshold' => $h['auto_threshold'] !== null ? (float)$h['auto_threshold'] : null,
            'sort' => (int)$h['sort'], 'archived' => (bool)$h['archived'],
        ];
    }

    public static function save(array $in): array
    {
        $id = (int)($in['id'] ?? 0);
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        if ($name === '') throw new InvalidArgumentException('Bitte einen Namen eingeben');
        $type = in_array($in['schedule_type'] ?? '', ['daily', 'weekdays', 'per_week'], true) ? $in['schedule_type'] : 'daily';
        $wd = array_values(array_unique(array_filter(array_map('intval', (array)($in['weekdays'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
        sort($wd);
        if ($type === 'weekdays' && !$wd) throw new InvalidArgumentException('Bitte mindestens einen Wochentag wählen');
        $tpw = max(1, min(7, (int)($in['times_per_week'] ?? 3)));
        $part = isset(self::PARTS[$in['part_of_day'] ?? '']) ? $in['part_of_day'] : 'anytime';
        $time = preg_match('/^\d{2}:\d{2}$/', (string)($in['time_of_day'] ?? '')) ? $in['time_of_day'] . ':00' : null;
        $target = isset($in['target_value']) && $in['target_value'] !== '' && $in['target_value'] !== null && (float)$in['target_value'] > 0 ? (float)$in['target_value'] : null;
        $auto = isset(self::AUTO[(string)($in['auto_source'] ?? '')]) ? (string)($in['auto_source'] ?? '') : '';
        $thr = $auto !== '' ? ((isset($in['auto_threshold']) && $in['auto_threshold'] !== '' && (float)$in['auto_threshold'] > 0) ? (float)$in['auto_threshold'] : (float)self::AUTO[$auto][1]) : null;
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($in['color'] ?? '')) ? $in['color'] : self::COLORS[0];
        $emoji = self::iconOf((string)($in['icon'] ?? $in['emoji'] ?? '')); // Feld heißt aus Kompatibilität noch "emoji", enthält aber einen Icon-Namen
        $vals = [$name, $emoji, $color, $type, implode(',', $wd ?: [1, 2, 3, 4, 5, 6, 7]), $type === 'per_week' ? $tpw : 0, $part, $time,
            !empty($in['reminder']) ? 1 : 0, $target, mb_substr(trim((string)($in['target_unit'] ?? '')), 0, 20), $auto, $thr];
        if ($id > 0) {
            Db::run('UPDATE d3_habits SET name=?, emoji=?, color=?, schedule_type=?, weekdays=?, times_per_week=?, part_of_day=?, time_of_day=?, reminder=?, target_value=?, target_unit=?, auto_source=?, auto_threshold=? WHERE id = ?',
                array_merge($vals, [$id]));
        } else {
            $sort = (int)Db::value('SELECT COALESCE(MAX(sort), 0) + 1 FROM d3_habits');
            Db::run('INSERT INTO d3_habits (name, emoji, color, schedule_type, weekdays, times_per_week, part_of_day, time_of_day, reminder, target_value, target_unit, auto_source, auto_threshold, sort)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$sort]));
            $id = (int)Db::pdo()->lastInsertId();
        }
        self::autoComplete(today());
        return self::present(Db::one('SELECT * FROM d3_habits WHERE id = ?', [$id]));
    }

    public static function archive(int $id, bool $archived = true): void
    {
        Db::run('UPDATE d3_habits SET archived = ? WHERE id = ?', [$archived ? 1 : 0, $id]);
    }

    public static function delete(int $id): void
    {
        Db::run('DELETE FROM d3_habit_logs WHERE habit_id = ?', [$id]);
        Db::run('DELETE FROM d3_habits WHERE id = ?', [$id]);
    }

    public static function reorder(array $ids): void
    {
        foreach (array_values($ids) as $i => $id) {
            Db::run('UPDATE d3_habits SET sort = ? WHERE id = ?', [$i + 1, (int)$id]);
        }
    }

    // ------------------------------------------------------------------ Fälligkeit

    /** Ist die Gewohnheit an diesem Tag geplant? (bei "X pro Woche": bis das Wochenziel erreicht ist) */
    public static function isDue(array $h, string $day, ?array $logs = null): bool
    {
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        if ($h['schedule_type'] === 'weekdays') return in_array($wd, $h['weekdays'], true);
        if ($h['schedule_type'] === 'per_week') {
            $monday = (new DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
            $done = 0;
            foreach ($logs ?? self::logs([$h['id']], $monday, $day) as $l) {
                if ((int)$l['habit_id'] === $h['id'] && $l['day'] >= $monday && $l['day'] < $day && (int)$l['done']) $done++;
            }
            return $done < $h['times_per_week'];
        }
        return true;
    }

    private static function logs(array $ids, string $from, string $to): array
    {
        if (!$ids) return [];
        $place = implode(',', array_fill(0, count($ids), '?'));
        return Db::all("SELECT * FROM d3_habit_logs WHERE habit_id IN ($place) AND day >= ? AND day <= ?", array_merge($ids, [$from, $to]));
    }

    // ------------------------------------------------------------------ Heute

    public static function today(string $day): array
    {
        if (!self::available()) return ['items' => [], 'done' => 0, 'total' => 0];
        $habits = self::all();
        $monday = (new DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
        $logs = self::logs(array_column($habits, 'id'), $monday, $day);
        $byKey = [];
        foreach ($logs as $l) $byKey[$l['habit_id'] . '|' . $l['day']] = $l;
        $items = [];
        $done = 0;
        foreach ($habits as $h) {
            $log = $byKey[$h['id'] . '|' . $day] ?? null;
            $isDone = $log && (int)$log['done'];
            $due = self::isDue($h, $day, $logs);
            if (!$due && !$isDone) {
                continue; // z. B. Wochenziel schon erreicht oder heute kein Termin
            }
            $weekDone = 0;
            if ($h['schedule_type'] === 'per_week') {
                foreach ($logs as $l) if ((int)$l['habit_id'] === $h['id'] && (int)$l['done']) $weekDone++;
            }
            $items[] = $h + [
                'done' => $isDone, 'value' => $log ? (float)$log['value'] : 0.0, 'auto_done' => $log && (int)$log['auto'],
                'week_done' => $weekDone, 'streak' => self::streak($h)['current'],
                'time' => $h['time_of_day'] ?: null,
            ];
            if ($isDone) $done++;
        }
        $order = ['morning' => 0, 'midday' => 1, 'evening' => 2, 'anytime' => 3];
        usort($items, fn($a, $b) => [$order[$a['part_of_day']], $a['time'] ?? '99', $a['sort']] <=> [$order[$b['part_of_day']], $b['time'] ?? '99', $b['sort']]);
        return ['day' => $day, 'items' => $items, 'done' => $done, 'total' => count($items), 'parts' => self::PARTS];
    }

    /** Abhaken / Zähler setzen. $value null = umschalten */
    public static function log(int $habitId, string $day, ?float $value = null, ?bool $done = null): array
    {
        $h = Db::one('SELECT * FROM d3_habits WHERE id = ?', [$habitId]);
        if (!$h) throw new InvalidArgumentException('Gewohnheit nicht gefunden');
        if ($day > today()) throw new InvalidArgumentException('Zukünftige Tage kannst du noch nicht abhaken');
        $h = self::present($h);
        $cur = Db::one('SELECT * FROM d3_habit_logs WHERE habit_id = ? AND day = ?', [$habitId, $day]);
        if ($value !== null) {
            $value = max(0, min(100000, $value));
            $isDone = $h['target_value'] ? $value >= $h['target_value'] : $value > 0;
        } else {
            $isDone = $done ?? !($cur && (int)$cur['done']);
            $value = $isDone ? ($h['target_value'] ?: 1) : 0;
        }
        Db::run('INSERT INTO d3_habit_logs (habit_id, day, value, done, auto) VALUES (?,?,?,?,0)
                 ON DUPLICATE KEY UPDATE value = VALUES(value), done = VALUES(done), auto = 0', [$habitId, $day, $value, $isDone ? 1 : 0]);
        return self::today($day);
    }

    /**
     * Automatisch abhaken (nur Gewohnheiten mit Quelle; manuell Erledigtes wird nie zurückgesetzt).
     */
    public static function autoComplete(string $day): int
    {
        if (!self::available()) return 0;
        $habits = array_filter(self::all(), fn($h) => $h['auto_source'] !== '');
        if (!$habits) return 0;
        $vals = Aggregator::dayValues($day);
        $yoga = Yoga::available() ? (int)Db::value('SELECT COALESCE(SUM(actual_sec),0) FROM d3_yoga_sessions WHERE day = ?', [$day]) / 60 : 0;
        $yoga = max($yoga, (float)($vals['yoga_min'] ?? 0));
        $current = [
            'yoga' => $yoga,
            'training' => (float)($vals['training_min'] ?? 0) - (float)($vals['yoga_min'] ?? 0),
            'steps' => (float)($vals['steps'] ?? 0),
            'sleep' => (float)($vals['sleep_min'] ?? 0) / 60,
            'study' => Tms::minutesOn($day), // ab dem neuen Lernplan echte Lernminuten, bis dahin 0
        ];
        $n = 0;
        foreach ($habits as $h) {
            $v = $current[$h['auto_source']] ?? 0;
            $thr = $h['auto_threshold'] ?? (float)self::AUTO[$h['auto_source']][1];
            $log = Db::one('SELECT * FROM d3_habit_logs WHERE habit_id = ? AND day = ?', [$h['id'], $day]);
            if ($log && (int)$log['auto'] === 0 && (int)$log['done']) continue;
            $ok = $v >= $thr;
            if ($ok || ($log && (int)$log['auto'])) {
                Db::run('INSERT INTO d3_habit_logs (habit_id, day, value, done, auto) VALUES (?,?,?,?,1)
                         ON DUPLICATE KEY UPDATE value = VALUES(value), done = VALUES(done), auto = 1', [$h['id'], $day, round($v, 1), $ok ? 1 : 0]);
                if ($ok) $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ Serien & Statistik

    /**
     * Serie: täglich/Wochentage = geplante Tage in Folge erledigt (heute bricht die Serie noch nicht);
     * X pro Woche = Wochen in Folge mit erreichtem Ziel.
     */
    public static function streak(array $h, ?string $upTo = null): array
    {
        $upTo ??= today();
        $from = (new DateTimeImmutable($upTo))->modify('-400 days')->format('Y-m-d');
        $done = [];
        foreach (Db::all('SELECT day FROM d3_habit_logs WHERE habit_id = ? AND done = 1 AND day >= ? AND day <= ?', [$h['id'], $from, $upTo]) as $r) {
            $done[$r['day']] = true;
        }
        $created = substr((string)Db::value('SELECT created_at FROM d3_habits WHERE id = ?', [$h['id']]), 0, 10) ?: $from;
        $start = max($from, $created);
        if ($h['schedule_type'] === 'per_week') {
            $weeks = [];
            foreach (array_keys($done) as $d) {
                $w = (new DateTimeImmutable($d))->modify('monday this week')->format('Y-m-d');
                $weeks[$w] = ($weeks[$w] ?? 0) + 1;
            }
            $cur = 0;
            $longest = 0;
            $run = 0;
            $w = (new DateTimeImmutable($start))->modify('monday this week');
            $thisWeek = (new DateTimeImmutable($upTo))->modify('monday this week')->format('Y-m-d');
            for (; $w->format('Y-m-d') <= $thisWeek; $w = $w->modify('+1 week')) {
                $k = $w->format('Y-m-d');
                $met = ($weeks[$k] ?? 0) >= $h['times_per_week'];
                if ($met) { $run++; $longest = max($longest, $run); }
                elseif ($k !== $thisWeek) $run = 0;
            }
            $cur = $run;
            return ['current' => $cur, 'longest' => $longest, 'unit' => 'Wochen'];
        }
        $run = 0;
        $longest = 0;
        for ($d = new DateTimeImmutable($start); $d->format('Y-m-d') <= $upTo; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if (!self::isDue($h, $k, [])) continue;
            if (isset($done[$k])) { $run++; $longest = max($longest, $run); }
            elseif ($k !== $upTo) $run = 0;
        }
        return ['current' => $run, 'longest' => $longest, 'unit' => 'Tage'];
    }

    /** Detail einer Gewohnheit: Kalender (90 Tage), Serien, Erfolgsquote */
    public static function detail(int $id): array
    {
        $row = Db::one('SELECT * FROM d3_habits WHERE id = ?', [$id]);
        if (!$row) throw new InvalidArgumentException('Gewohnheit nicht gefunden');
        $h = self::present($row);
        $from = now()->modify('-89 days')->format('Y-m-d');
        $created = substr((string)$row['created_at'], 0, 10);
        $logs = [];
        foreach (Db::all('SELECT day, value, done, auto FROM d3_habit_logs WHERE habit_id = ? AND day >= ?', [$id, $from]) as $l) {
            $logs[$l['day']] = $l;
        }
        $cal = [];
        $due = 0;
        $hit = 0;
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= today(); $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $isDue = $h['schedule_type'] === 'per_week' ? true : self::isDue($h, $k, []);
            $isDone = isset($logs[$k]) && (int)$logs[$k]['done'];
            $status = $isDone ? 'done' : ($k < $created ? 'none' : ($isDue ? ($k === today() ? 'open' : 'missed') : 'free'));
            if ($h['schedule_type'] === 'per_week' && !$isDone && $status === 'missed') $status = 'free';
            $cal[] = ['day' => $k, 'status' => $status, 'value' => isset($logs[$k]) ? (float)$logs[$k]['value'] : null, 'auto' => isset($logs[$k]) && (int)$logs[$k]['auto']];
            if ($k >= $created && $k < today() && $h['schedule_type'] !== 'per_week' && $isDue) { $due++; if ($isDone) $hit++; }
        }
        if ($h['schedule_type'] === 'per_week') {
            $weeks = max(1, (int)ceil(min(90, (new DateTimeImmutable(today()))->diff(new DateTimeImmutable(max($from, $created)))->days + 1) / 7));
            $count = count(array_filter($cal, fn($c) => $c['status'] === 'done'));
            $rate = min(100, (int)round($count / ($weeks * $h['times_per_week']) * 100));
        } else {
            $rate = $due ? (int)round($hit / $due * 100) : null;
        }
        return ['habit' => $h, 'streak' => self::streak($h), 'rate' => $rate, 'calendar' => $cal];
    }

    // ------------------------------------------------------------------ Monatsauswertung

    /** Kennzahlen eines Monats (YYYY-MM) – ohne KI */
    public static function monthStats(string $month): array
    {
        $first = new DateTimeImmutable("$month-01");
        $last = $first->modify('last day of this month');
        $end = min($last->format('Y-m-d'), now()->modify('-1 day')->format('Y-m-d'));
        $habits = self::all(true);
        $weekdayMiss = array_fill(1, 7, 0);
        $daily = [];
        $rows = [];
        foreach ($habits as $h) {
            $created = substr((string)Db::value('SELECT created_at FROM d3_habits WHERE id = ?', [$h['id']]), 0, 10);
            $done = [];
            foreach (Db::all('SELECT day FROM d3_habit_logs WHERE habit_id = ? AND done = 1 AND day >= ? AND day <= ?', [$h['id'], $first->format('Y-m-d'), $end]) as $l) {
                $done[$l['day']] = true;
            }
            $due = 0;
            $hit = 0;
            $run = 0;
            $longest = 0;
            for ($d = $first; $d->format('Y-m-d') <= $end; $d = $d->modify('+1 day')) {
                $k = $d->format('Y-m-d');
                if ($k < $created) continue;
                $isDone = isset($done[$k]);
                $isDue = $h['schedule_type'] === 'per_week' ? false : self::isDue($h, $k, []);
                if ($isDue) {
                    $due++;
                    $daily[$k]['due'] = ($daily[$k]['due'] ?? 0) + 1;
                    if ($isDone) { $hit++; $run++; $longest = max($longest, $run); $daily[$k]['done'] = ($daily[$k]['done'] ?? 0) + 1; }
                    else { $run = 0; $weekdayMiss[(int)$d->format('N')]++; }
                }
            }
            if ($h['schedule_type'] === 'per_week') {
                $days = max(1, (new DateTimeImmutable($end))->diff(new DateTimeImmutable(max($first->format('Y-m-d'), $created)))->days + 1);
                $due = (int)round($days / 7 * $h['times_per_week']);
                $hit = min($due, count($done));
                $longest = null;
            }
            if ($due <= 0 && !$done) continue;
            $rows[] = ['id' => $h['id'], 'name' => $h['name'], 'emoji' => self::iconOf((string)$h['emoji']), 'icon' => self::iconOf((string)$h['emoji']), 'color' => self::colorOf((string)$h['color']), 'due' => $due, 'done' => $hit,
                'rate' => $due ? (int)round($hit / $due * 100) : null, 'longest_streak' => $longest];
        }
        usort($rows, fn($a, $b) => ($b['rate'] ?? -1) <=> ($a['rate'] ?? -1));
        $totalDue = array_sum(array_column($rows, 'due'));
        $totalDone = array_sum(array_column($rows, 'done'));
        ksort($daily);
        $wdNames = Calendar::WEEKDAYS;
        arsort($weekdayMiss);
        $prevMonth = $first->modify('-1 month')->format('Y-m');
        $prev = Db::value('SELECT stats_json FROM d3_habit_reports WHERE month = ?', [$prevMonth]);
        $prevRate = $prev ? (json_decode((string)$prev, true)['overall_rate'] ?? null) : null;
        return [
            'month' => $month,
            'overall_rate' => $totalDue ? (int)round($totalDone / $totalDue * 100) : null,
            'prev_rate' => $prevRate,
            'habits' => $rows,
            'best' => $rows[0]['name'] ?? null,
            'worst' => $rows ? end($rows)['name'] : null,
            'miss_weekdays' => array_slice(array_map(fn($wd, $c) => ['weekday' => $wdNames[$wd], 'misses' => $c], array_keys($weekdayMiss), array_values($weekdayMiss)), 0, 3),
            'daily' => array_map(fn($k, $v) => ['day' => $k, 'rate' => ($v['due'] ?? 0) ? (int)round(($v['done'] ?? 0) / $v['due'] * 100) : null], array_keys($daily), array_values($daily)),
        ];
    }

    /** Monatsbericht erstellen (Cron am 1. des Monats) – genau 1 KI-Aufruf, nur Zahlen */
    public static function createReport(string $month, bool $force = false): ?array
    {
        if (!$force && Db::value('SELECT month FROM d3_habit_reports WHERE month = ?', [$month])) return null;
        $stats = self::monthStats($month);
        if (!$stats['habits']) return null;
        $summary = self::summaryRules($stats);
        if (Ai::available()) {
            $payload = [
                'monat' => $month, 'quote_gesamt' => $stats['overall_rate'], 'quote_vormonat' => $stats['prev_rate'],
                'gewohnheiten' => array_map(fn($h) => ['name' => $h['name'], 'quote' => $h['rate'], 'erledigt' => $h['done'], 'geplant' => $h['due'], 'laengste_serie' => $h['longest_streak']], $stats['habits']),
                'meiste_auslasser' => $stats['miss_weekdays'],
            ];
            $res = Ai::structured('habit_report', 'Du bist der Coach der App dirks3n. Schreibe auf Deutsch (du-Form) eine kurze Monatsauswertung der Gewohnheiten: 2 Sätze Fazit und 2–3 konkrete, freundliche Tipps. Nur die gegebenen Zahlen verwenden.',
                [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                ['type' => 'object', 'properties' => ['summary' => ['type' => 'string'], 'tips' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['summary', 'tips'], 'additionalProperties' => false], 1500);
            if ($res['ok']) {
                $summary = trim((string)$res['data']['summary']) . "\n" . implode("\n", array_map(fn($t) => '– ' . trim((string)$t), array_slice((array)$res['data']['tips'], 0, 4)));
            }
        }
        Db::run('INSERT INTO d3_habit_reports (month, stats_json, summary) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stats_json = VALUES(stats_json), summary = VALUES(summary), created_at = NOW()',
            [$month, json_encode($stats, JSON_UNESCAPED_UNICODE), mb_substr($summary, 0, 3000)]);
        $label = self::monthLabel($month);
        Notify::add('habit_report', "Deine Gewohnheiten im $label", ($stats['overall_rate'] !== null ? $stats['overall_rate'] . ' % erledigt. ' : '') . 'Tippe für die Auswertung.', '#/gewohnheiten/bericht/' . $month, true);
        return self::report($month);
    }

    private static function summaryRules(array $s): string
    {
        $t = $s['overall_rate'] !== null ? "Du hast {$s['overall_rate']} % deiner geplanten Gewohnheiten geschafft" : 'Auswertung';
        if ($s['prev_rate'] !== null && $s['overall_rate'] !== null) {
            $diff = $s['overall_rate'] - $s['prev_rate'];
            $t .= $diff >= 0 ? " (+$diff Punkte zum Vormonat)." : " ($diff Punkte zum Vormonat).";
        } else {
            $t .= '.';
        }
        if ($s['best']) $t .= " Am besten lief „{$s['best']}“.";
        if ($s['miss_weekdays'] && $s['miss_weekdays'][0]['misses'] > 0) $t .= " Die meisten Auslasser gab es am {$s['miss_weekdays'][0]['weekday']}.";
        return $t;
    }

    public static function monthLabel(string $month): string
    {
        $m = ['01' => 'Januar', '02' => 'Februar', '03' => 'März', '04' => 'April', '05' => 'Mai', '06' => 'Juni', '07' => 'Juli', '08' => 'August', '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Dezember'];
        return ($m[substr($month, 5, 2)] ?? $month) . ' ' . substr($month, 0, 4);
    }

    public static function report(string $month): ?array
    {
        $r = Db::one('SELECT * FROM d3_habit_reports WHERE month = ?', [$month]);
        return $r ? ['month' => $r['month'], 'label' => self::monthLabel($r['month']), 'stats' => json_decode((string)$r['stats_json'], true), 'summary' => $r['summary'], 'created_at' => $r['created_at']] : null;
    }

    public static function reports(): array
    {
        return array_map(fn($r) => ['month' => $r['month'], 'label' => self::monthLabel($r['month']), 'rate' => json_decode((string)$r['stats_json'], true)['overall_rate'] ?? null],
            Db::all('SELECT month, stats_json FROM d3_habit_reports ORDER BY month DESC LIMIT 24'));
    }

    // ------------------------------------------------------------------ Erinnerungen (Cron alle 5 Minuten)

    public static function sendReminders(): int
    {
        if (!self::available() || !WebPush::hasSubscriptions()) return 0;
        $day = today();
        $nowHm = now()->format('H:i');
        $sent = 0;
        foreach (self::today($day)['items'] as $h) {
            if (!$h['reminder'] || $h['done']) continue;
            $at = $h['time'] ?: self::PART_TIMES[$h['part_of_day']];
            $atTs = strtotime("$day $at:00");
            // im Fenster von 0–20 Minuten nach der Uhrzeit (Cronjob läuft alle 5 Minuten)
            if (time() < $atTs || time() > $atTs + 20 * 60) continue;
            $key = "habit-{$h['id']}-$day";
            if (Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', [$key])) continue;
            Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', [$key]);
            $body = $h['target_value'] ? 'Ziel: ' . rtrim(rtrim(number_format($h['target_value'], 1, ',', ''), '0'), ',') . ' ' . $h['target_unit'] : 'Zeit für deine Gewohnheit.';
            WebPush::sendAll($h['name'], $body, '#/heute', 'habit-' . $h['id']);
            $sent++;
        }
        unset($nowHm);
        return $sent;
    }
}
