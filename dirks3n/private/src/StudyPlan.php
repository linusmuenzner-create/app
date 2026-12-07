<?php
declare(strict_types=1);

/**
 * Lernplan: Phasen rückwärts vom Testtag, Wochenpakete (1 Gemini-Aufruf pro Woche, sonst Regeln),
 * Blöcke in deine freien Zeitfenster einsortieren, Kalender, laufende Anpassung mit Begründung.
 *
 * Lernmethoden: aktives Abrufen (Aufgaben statt Lesen), verteilte Wiederholung, Mischen der Untertests in späteren Phasen,
 * Training unter Zeitdruck, 3 komplette Probedurchläufe im Endspurt, Fehleranalyse, tägliches Minimum, Pufferwochen.
 */
final class StudyPlan
{
    /** Zusätzliche belegte Zeiten (Termine aus dem Sonntags-Entwurf, noch nicht im Kalender): [[start, end], …] */
    public static array $extraBusy = [];

    public const KINDS = [
        'neu' => 'Neuer Stoff (aktiv)', 'aufgaben' => 'Aufgaben lösen', 'zeitdruck' => 'Aufgaben unter Zeitdruck', 'gemischt' => 'Gemischte Untertests',
        'wiederholung' => 'Wiederholung (fällig)', 'fehleranalyse' => 'Fehleranalyse', 'test' => 'Test', 'minimum' => 'Tägliches Minimum', 'zusatz' => 'Zusatzblock',
    ];
    public const PHASES = ['einstieg' => 'Einstieg', 'aufbau' => 'Aufbau', 'pruefung' => 'Prüfungstraining', 'endspurt' => 'Endspurt', 'puffer' => 'Pufferwoche', 'vorher' => 'Vor dem Start'];

    // ------------------------------------------------------------------ Phasen

    /** Phase einer Woche (Montag) – Rückwärtsplanung vom Testtag */
    public static function phase(string $monday): string
    {
        $p = Study::profile();
        $start = new DateTimeImmutable($p['start_date']);
        $test = new DateTimeImmutable($p['test_date']);
        $m = new DateTimeImmutable($monday);
        if ($m->modify('+6 days') < $start) return 'vorher';
        $total = max(1, (int)ceil(($test->getTimestamp() - $start->getTimestamp()) / (7 * 86400)));
        $idx = (int)floor(($m->getTimestamp() - $start->modify('monday this week')->getTimestamp()) / (7 * 86400));
        $left = (int)ceil(($test->getTimestamp() - $m->getTimestamp()) / (7 * 86400));
        if ($left <= 3) return 'endspurt';
        if ($idx > 0 && $idx % 6 === 5 && $left > 5) return 'puffer';
        if ($idx < max(1, (int)round($total * 0.12))) return 'einstieg';
        if ($idx < (int)round($total * 0.6)) return 'aufbau';
        return 'pruefung';
    }

    /** Übersicht aller Wochen bis zum Test (Meilensteine) */
    public static function roadmap(): array
    {
        $p = Study::profile();
        $out = [];
        $m = (new DateTimeImmutable($p['start_date']))->modify('monday this week');
        $test = new DateTimeImmutable($p['test_date']);
        for ($i = 0; $i < 80 && $m <= $test; $i++, $m = $m->modify('+1 week')) {
            $ph = self::phase($m->format('Y-m-d'));
            $w = Db::one('SELECT * FROM d3_study_weeks WHERE week_start = ?', [$m->format('Y-m-d')]);
            $done = (float)Db::value('SELECT COALESCE(SUM(minutes),0) FROM d3_study_daily WHERE day >= ? AND day <= ?', [$m->format('Y-m-d'), $m->modify('+6 days')->format('Y-m-d')]);
            $out[] = ['week_start' => $m->format('Y-m-d'), 'phase' => $ph, 'phase_name' => self::PHASES[$ph], 'goal_hours' => $w ? (float)$w['goal_hours'] : self::hoursFor($ph),
                'done_hours' => round($done / 60, 1), 'milestone' => self::milestone($ph, $m, $test)];
        }
        return $out;
    }

    private static function hoursFor(string $phase): float
    {
        $h = (float)Study::profile()['weekly_hours'];
        return round($h * (['puffer' => 0.7, 'einstieg' => 0.85, 'vorher' => 0][$phase] ?? 1.0), 1);
    }

    private static function milestone(string $ph, DateTimeImmutable $m, DateTimeImmutable $test): string
    {
        $left = (int)ceil(($test->getTimestamp() - $m->getTimestamp()) / (7 * 86400));
        return match ($ph) {
            'einstieg' => 'Einstufungstest, Struktur aller Materialien, Routine finden',
            'aufbau' => 'Grundlagen NW & APS schließen, Logik-Untertests mit Aufgaben, Kurztest alle 2 Wochen',
            'pruefung' => 'Gemischte Untertests, Zeitdruck, Fehlerquote senken',
            'endspurt' => $left <= 1 ? 'Kein neuer Stoff – nur Wiederholung, Schlaf, Testtaktik' : 'Probedurchläufe unter echten Bedingungen (298 min)',
            'puffer' => 'Pufferwoche: Rückstände aufholen, Wiederholung, Erholung',
            default => '',
        };
    }

    // ------------------------------------------------------------------ Woche erzeugen

    /**
     * Lernplan für eine Woche erzeugen (falls noch nicht vorhanden).
     * $hours überschreibt die Wochenstunden (z. B. aus der Sonntags-Planung).
     */
    public static function generateWeek(string $monday, ?float $hours = null, bool $force = false): array
    {
        Study::ensureTables();
        $prof = Study::profile();
        if (!$prof['onboarding_done']) throw new InvalidArgumentException('Bitte zuerst das Lern-Onboarding abschließen.');
        if (!StudyTest::placementDone()) throw new InvalidArgumentException('Erst den Einstufungstest machen (ca. 1 h) – danach plant der Coach deine Lernwoche nach deinen Ergebnissen.');
        $m = new DateTimeImmutable($monday);
        $mondayStr = $m->format('Y-m-d');
        $sun = $m->modify('+6 days')->format('Y-m-d');
        $existing = (int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day >= ? AND day <= ? AND kind NOT IN ('zusatz','minimum','test')", [$mondayStr, $sun]);
        if ($existing && !$force) return self::week($mondayStr);
        if ($force) {
            // nur noch nicht erledigte Blöcke ab heute neu planen
            $from = max($mondayStr, today());
            foreach (Db::all("SELECT id, task_from, test_id FROM d3_study_blocks WHERE day >= ? AND day <= ? AND status = 'geplant' AND kind NOT IN ('test')", [$from, $sun]) as $b) {
                Db::run('DELETE FROM d3_study_usage WHERE block_id = ?', [$b['id']]);
                self::removeCalendar((int)$b['id']);
                Db::run('DELETE FROM d3_study_blocks WHERE id = ?', [$b['id']]);
            }
        }
        $phase = self::phase($mondayStr);
        if ($phase === 'vorher') return self::week($mondayStr);
        $goal = $hours ?? self::hoursFor($phase);
        self::scheduleTests($mondayStr);
        $ctx = self::weekContext($mondayStr, $phase, $goal);
        $engine = 'rules';
        $plan = null;
        if (Ai::available()) {
            $res = Ai::structured('study_plan', self::systemPrompt(), [['type' => 'text', 'text' => json_encode($ctx, JSON_UNESCAPED_UNICODE)]], self::schema(), 5000);
            if ($res['ok']) { $plan = $res['data']; $engine = 'ai'; }
            else app_log('Lernplan per KI nicht möglich: ' . $res['error']);
        }
        $items = $plan ? self::fromAi($plan, $ctx) : [];
        if (!$items) { $items = self::rules($ctx); $engine = 'rules'; $plan = null; }
        $focus = $plan['focus'] ?? self::rulesFocus($ctx);
        Db::run('INSERT INTO d3_study_weeks (week_start, phase, goal_hours, focus_json, engine) VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE phase = VALUES(phase), goal_hours = VALUES(goal_hours), focus_json = VALUES(focus_json), engine = VALUES(engine)',
            [$mondayStr, $phase, $goal, json_encode(['text' => $focus, 'priorities' => $ctx['priorities']], JSON_UNESCAPED_UNICODE), $engine]);
        $warnings = self::place($items, $mondayStr, max($mondayStr, today()));
        if ($warnings) Settings::set('study_place_warnings_' . $mondayStr, $warnings);
        return self::week($mondayStr);
    }

    private static function weekContext(string $monday, string $phase, float $goal): array
    {
        $f = StudyTrack::forecast();
        $prio = [];
        foreach ($f['subtests'] as $k => $s) {
            $prio[$k] = ['short' => $s['short'], 'now_pct' => $s['now_pct'], 'points_per_hour' => $s['points_per_hour'], 'assumed' => $s['assumed']];
        }
        $items = [];
        foreach (Db::all("SELECT i.id, i.subtest, i.title, i.kind, i.status, i.task_count, s.label, s.name FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id
                          WHERE s.active = 1 AND i.status IN ('offen','in_arbeit','wiederholen') AND i.subtest IN ('nw','mng','qfp','fl','tv','dt','aps') AND i.reserved = 0
                          ORDER BY FIELD(i.status,'wiederholen','in_arbeit','offen'), s.sort, i.sort LIMIT 120") as $i) {
            $items[] = ['id' => (int)$i['id'], 'sub' => $i['subtest'], 'title' => mb_substr($i['title'], 0, 60), 'kind' => $i['kind'], 'status' => $i['status'], 'label' => $i['label'], 'source' => $i['name']];
        }
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = (new DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d');
            if ($d < today()) continue;
            $fb = Calendar::footballContext($d);
            $days[] = ['day' => $d, 'weekday' => Calendar::WEEKDAYS[$i + 1], 'free_min' => self::freeMinutes($d), 'football' => $fb['phase'] ?? '',
                'training_today' => !empty($fb['training_today']), 'test' => (bool)Db::value("SELECT id FROM d3_study_blocks WHERE day = ? AND kind = 'test'", [$d])];
        }
        return [
            'phase' => self::PHASES[$phase], 'goal_hours' => $goal, 'weeks_left' => $f['weeks_left'], 'target' => $f['target'], 'forecast' => [$f['low'], $f['mid'], $f['high']],
            'priorities' => $prio, 'format' => array_map(fn($s) => ['tasks' => $s[2], 'minutes' => $s[3]], Study::SUBTESTS),
            'items' => $items, 'due_reviews' => StudyTrack::due()['count'], 'days' => $days, 'max_block_min' => (int)Study::profile()['max_block_min'],
            'original_check' => StudyTrack::originalCheck()['warnings'],
        ];
    }

    private static function systemPrompt(): string
    {
        return <<<TXT
Du planst eine Lernwoche für den TMSnat (Medizinertest). Ziel hat höchste Priorität. Erfinde KEINE Aufgaben und keine Inhalte – plane nur, welche vorhandenen Materialien (items, per id) wann bearbeitet werden.
Regeln:
- Gesamtminuten ≈ goal_hours*60, verteilt auf days nach free_min (nie mehr als free_min). An Tagen mit test=true nur kurze Wiederholung (15–20 min). Fußball: MD (Spieltag) maximal 30 min, MD-1 eher leicht.
- Blöcke 25–max_block_min Minuten. Pro Tag 1–3 Blöcke, jeden Tag mindestens 20 min (tägliches Minimum).
- Mehr Zeit für Untertests mit hohen points_per_hour und niedrigem now_pct; starke Untertests nur halten.
- Phase Einstieg/Aufbau: neuer Stoff aktiv (kind "neu", nur mit Abrufen/Aufgaben danach) und "aufgaben"; Prüfungstraining: "zeitdruck" und "gemischt" (Untertests mischen); Endspurt: "zeitdruck", "wiederholung", kein neuer Stoff in den letzten Tagen.
- Jeden Tag ein Block "wiederholung" (15–25 min), wenn due_reviews > 0. Einmal pro Woche "fehleranalyse" (30 min).
- Aufgabenblöcke: original=true bevorzugen (offizielle Aufgaben), Nachbau ergänzend. tasks = sinnvolle Anzahl passend zur Zeit (Format: Zeit je Aufgabe = minutes/tasks).
- focus: 2–3 Sätze auf Deutsch, du-Form: Schwerpunkte der Woche und warum.
TXT;
    }

    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => [
            'focus' => ['type' => 'string'],
            'blocks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'day' => ['type' => 'string'], 'subtest' => ['type' => 'string', 'enum' => array_keys(Study::SUBTESTS)],
                'kind' => ['type' => 'string', 'enum' => ['neu', 'aufgaben', 'zeitdruck', 'gemischt', 'wiederholung', 'fehleranalyse']],
                'minutes' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'], 'tasks' => ['type' => 'integer'], 'original' => ['type' => 'boolean'],
            ], 'required' => ['day', 'subtest', 'kind', 'minutes']]],
        ], 'required' => ['focus', 'blocks']];
    }

    private static function fromAi(array $plan, array $ctx): array
    {
        $validDays = array_column($ctx['days'], 'day');
        $itemIds = array_column($ctx['items'], 'id');
        $out = [];
        foreach (array_slice((array)($plan['blocks'] ?? []), 0, 40) as $b) {
            if (!in_array($b['day'] ?? '', $validDays, true) || !isset(Study::SUBTESTS[$b['subtest'] ?? ''])) continue;
            $out[] = ['day' => $b['day'], 'subtest' => $b['subtest'], 'kind' => isset(self::KINDS[$b['kind'] ?? '']) ? $b['kind'] : 'aufgaben',
                'minutes' => max(15, min((int)$ctx['max_block_min'], (int)($b['minutes'] ?? 30))),
                'item_id' => in_array((int)($b['item_id'] ?? 0), $itemIds, true) ? (int)$b['item_id'] : null,
                'tasks' => max(0, min(60, (int)($b['tasks'] ?? 0))), 'original' => !empty($b['original'])];
        }
        return $out;
    }

    /** Regeln ohne KI: Minuten nach Punkten pro Lernstunde verteilen, Phase bestimmt die Art der Blöcke */
    private static function rules(array $ctx): array
    {
        $total = $ctx['goal_hours'] * 60;
        $days = array_values(array_filter($ctx['days'], fn($d) => $d['free_min'] >= 20));
        if (!$days) return [];
        $weights = [];
        foreach ($ctx['priorities'] as $k => $p) {
            $weights[$k] = max(0.05, $p['points_per_hour']) * ($p['now_pct'] < 55 ? 1.4 : 1.0);
        }
        $sumW = array_sum($weights);
        $ph = $ctx['phase'];
        $kindsByPhase = [
            'Einstieg' => ['neu', 'aufgaben', 'neu'], 'Aufbau' => ['neu', 'aufgaben', 'zeitdruck', 'aufgaben'],
            'Prüfungstraining' => ['zeitdruck', 'gemischt', 'aufgaben', 'zeitdruck'], 'Endspurt' => ['zeitdruck', 'wiederholung', 'gemischt'], 'Pufferwoche' => ['wiederholung', 'aufgaben'],
        ];
        $cycle = $kindsByPhase[$ph] ?? ['aufgaben'];
        $minutesLeft = array_map(fn($k) => $total * $weights[$k] / $sumW, array_combine(array_keys($weights), array_keys($weights)));
        $out = [];
        $ci = 0;
        $perDay = $total / count($days);
        foreach ($days as $di => $d) {
            $budget = min($d['free_min'], $d['test'] ? 20 : ($d['football'] === 'MD' ? 30 : $perDay));
            if ($ctx['due_reviews'] > 0 || $d['test']) {
                $out[] = ['day' => $d['day'], 'subtest' => self::topKey($minutesLeft), 'kind' => 'wiederholung', 'minutes' => 20, 'item_id' => null, 'tasks' => 0, 'original' => false];
                $budget -= 20;
            }
            if ($di === count($days) - 1 && !$d['test']) {
                $out[] = ['day' => $d['day'], 'subtest' => self::topKey($minutesLeft), 'kind' => 'fehleranalyse', 'minutes' => 30, 'item_id' => null, 'tasks' => 0, 'original' => false];
                $budget -= 30;
            }
            while ($budget >= 25) {
                $k = self::topKey($minutesLeft);
                $len = (int)min($ctx['max_block_min'], max(25, min($budget, 60)));
                $kind = $cycle[$ci++ % count($cycle)];
                $item = null;
                foreach ($ctx['items'] as $it) {
                    if ($it['sub'] === $k && ($kind === 'neu' ? in_array($it['kind'], ['modul', 'kapitel', 'vorlesung', 'tutorium', 'thema'], true) : true)) { $item = $it['id']; break; }
                }
                $tasks = in_array($kind, ['aufgaben', 'zeitdruck', 'gemischt'], true) ? (int)max(4, floor($len * 60 / Study::secPerTask($k) * ($kind === 'aufgaben' ? 0.7 : 1))) : 0;
                $out[] = ['day' => $d['day'], 'subtest' => $k, 'kind' => $kind, 'minutes' => $len, 'item_id' => $item, 'tasks' => $tasks, 'original' => $kind !== 'neu'];
                $minutesLeft[$k] -= $len;
                $budget -= $len;
            }
        }
        return $out;
    }

    private static function topKey(array $m): string
    {
        arsort($m);
        return (string)array_key_first($m);
    }

    private static function rulesFocus(array $ctx): string
    {
        $p = $ctx['priorities'];
        uasort($p, fn($a, $b) => $b['points_per_hour'] <=> $a['points_per_hour']);
        $top = array_slice(array_column($p, 'short'), 0, 2);
        return "Phase {$ctx['phase']}: Schwerpunkt " . implode(' und ', $top) . ' – dort bringt eine Lernstunde aktuell die meisten Punkte. Täglich Wiederholung, einmal pro Woche Fehleranalyse.';
    }

    // ------------------------------------------------------------------ Einsortieren in freie Zeit

    /** Freie Lernminuten eines Tages: deine Lernfenster minus Termine im Kalender */
    public static function freeMinutes(string $day): int
    {
        return (int)floor(array_sum(array_map(fn($s) => $s[1] - $s[0], self::freeSlots($day))) / 60);
    }

    /** @return array<int, array{0:int,1:int}> freie Zeitspannen (Unix-Zeit) */
    public static function freeSlots(string $day): array
    {
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        $busy = [];
        foreach (Calendar::eventsForDay($day) as $e) {
            if ((int)$e['all_day'] || $e['origin'] === 'study') continue;
            $busy[] = [strtotime($e['start_at']) - 15 * 60, strtotime($e['end_at']) + 15 * 60]; // 15 min Puffer
        }
        foreach (self::$extraBusy as $e) {
            if (substr($e[0], 0, 10) === $day) $busy[] = [strtotime($e[0]) - 15 * 60, strtotime($e[1]) + 15 * 60];
        }
        foreach (Db::all("SELECT start_time, minutes FROM d3_study_blocks WHERE day = ? AND start_time IS NOT NULL AND status IN ('geplant','erledigt')", [$day]) as $b) {
            $s = strtotime("$day {$b['start_time']}");
            $busy[] = [$s, $s + (int)$b['minutes'] * 60 + 10 * 60];
        }
        $slots = [];
        foreach (Study::windowsFor($wd) as $w) {
            $a = strtotime("$day {$w['from']}:00");
            $z = strtotime("$day {$w['to']}:00");
            if ($day === today()) $a = max($a, time() + 10 * 60);
            $segs = [[$a, $z]];
            foreach ($busy as [$bs, $be]) {
                $next = [];
                foreach ($segs as [$s, $e]) {
                    if ($be <= $s || $bs >= $e) { $next[] = [$s, $e]; continue; }
                    if ($bs > $s) $next[] = [$s, $bs];
                    if ($be < $e) $next[] = [$be, $e];
                }
                $segs = $next;
            }
            foreach ($segs as $sg) if ($sg[1] - $sg[0] >= 15 * 60) $slots[] = $sg;
        }
        usort($slots, fn($x, $y) => $x[0] <=> $y[0]);
        return $slots;
    }

    /** Blöcke anlegen und in freie Zeit legen; was nicht passt, rutscht auf den nächsten Tag (mit Grund) */
    private static function place(array $items, string $monday, string $fromDay): array
    {
        $warn = [];
        $sun = (new DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        foreach ($items as $it) {
            $day = $it['day'];
            $placed = false;
            $reason = '';
            for ($tries = 0; $tries < 7 && $day <= $sun; $tries++) {
                if ($day >= $fromDay) {
                    $slot = null;
                    foreach (self::freeSlots($day) as $s) {
                        if (($s[1] - $s[0]) / 60 >= min($it['minutes'], 25)) { $slot = $s; break; }
                    }
                    if ($slot) {
                        $min = (int)min($it['minutes'], floor(($slot[1] - $slot[0]) / 60));
                        self::createBlock($day, date('H:i', $slot[0]), $min, $it, $reason);
                        $placed = true;
                        break;
                    }
                }
                $reason = 'Kein Platz am ' . (new DateTimeImmutable($it['day']))->format('d.m.') . ' (Termine) – verschoben.';
                $day = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
            }
            if (!$placed) $warn[] = 'Kein freies Zeitfenster für ' . (Study::SUBTESTS[$it['subtest']][1] ?? '') . ' (' . $it['minutes'] . ' min) – mehr Lernzeit-Fenster freigeben oder Stunden senken.';
        }
        return array_values(array_unique($warn));
    }

    public static function createBlock(string $day, ?string $time, int $minutes, array $it, string $reason = ''): int
    {
        $sub = $it['subtest'];
        $kind = $it['kind'];
        $item = !empty($it['item_id']) ? Db::one('SELECT i.*, s.name AS source_name, s.label FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id WHERE i.id = ?', [$it['item_id']]) : null;
        $short = Study::SUBTESTS[$sub][1] ?? $sub;
        $title = self::KINDS[$kind] . ' · ' . $short;
        $label = $item['label'] ?? '';
        $instr = match ($kind) {
            'neu' => $item ? "Bearbeite „{$item['title']}“ ({$item['source_name']}). Danach ohne Unterlagen 5 Kernpunkte aufschreiben (aktives Abrufen)." : "Neuen Stoff für $short erarbeiten, danach Kernpunkte ohne Hilfe aufschreiben.",
            'wiederholung' => 'Fällige Wiederholungen abarbeiten (Lernen → „Heute fällig“): Fehler und Kapitel ohne Lösung nochmal lösen.',
            'fehleranalyse' => 'Fehler-Log der Woche durchgehen: Ursache prüfen, Lösungsweg nachvollziehen, Merksatz notieren.',
            'gemischt' => 'Aufgaben aus mehreren Untertests im Wechsel (Interleaving), Zeit pro Aufgabe wie im Test.',
            'minimum' => 'Mini-Block: 20 min fällige Wiederholung – damit die Serie nicht reißt.',
            default => '',
        };
        Db::run('INSERT INTO d3_study_blocks (day, start_time, minutes, subtest, kind, item_id, label, title, instruction, task_target, reason) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$day, $time ? "$time:00" : null, $minutes, $sub, $kind, $item['id'] ?? null, $label, mb_substr($title, 0, 200), mb_substr($instr, 0, 400), (int)($it['tasks'] ?? 0), mb_substr($reason, 0, 300)]);
        $id = (int)Db::pdo()->lastInsertId();
        // Aufgabenblöcke: konkrete Aufgabennummern aus echten Quellen vergeben
        if (in_array($kind, ['aufgaben', 'zeitdruck', 'gemischt', 'zusatz'], true) && (int)($it['tasks'] ?? 0) > 0) {
            $n = (int)$it['tasks'];
            $seg = StudyTest::allocateForBlock($id, $sub, $n, !isset($it['original']) || $it['original']) ?? StudyTest::allocateForBlock($id, $sub, $n, false);
            if ($seg) {
                $count = $seg['to'] - $seg['from'] + 1;
                $time = (int)round($count * Study::secPerTask($sub) / 60);
                Db::run('UPDATE d3_study_blocks SET item_id = ?, label = ?, task_from = ?, task_to = ?, task_target = ?, instruction = ? WHERE id = ?',
                    [$seg['item_id'], $seg['label'], $seg['from'], $seg['to'], $count,
                     mb_substr("{$seg['source']} – {$seg['title']}: Aufgaben {$seg['from']}–{$seg['to']} ($count Aufgaben" . ($kind !== 'aufgaben' ? ", Zielzeit $time min wie im Test" : ', erst genau, dann schneller') . '). Danach Ergebnis eintragen.', 0, 400), $id]);
            } else {
                Db::run('UPDATE d3_study_blocks SET instruction = ? WHERE id = ?', ["Keine freien Aufgaben für $short eingetragen – bitte bei den Quellen Aufgabensets mit Anzahl ergänzen. Solange: Kapitel wiederholen.", $id]);
            }
        }
        self::syncCalendar($id);
        return $id;
    }

    // ------------------------------------------------------------------ Kalender

    public static function syncCalendar(int $blockId): void
    {
        $b = Db::one('SELECT * FROM d3_study_blocks WHERE id = ?', [$blockId]);
        self::removeCalendar($blockId);
        if (!$b || !$b['start_time'] || !in_array($b['status'], ['geplant', 'erledigt'], true)) return;
        $week = (new DateTimeImmutable($b['day']))->modify('monday this week')->format('Y-m-d');
        $wp = Db::one('SELECT status FROM d3_week_plans WHERE week_start = ?', [$week]);
        if ($wp && $wp['status'] === 'entwurf') return; // erst nach deiner Bestätigung in den Kalender
        $start = new DateTimeImmutable("{$b['day']} {$b['start_time']}");
        Db::run("INSERT IGNORE INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes) VALUES ('study', ?, ?, '', ?, ?, 0, 'lernen', ?)",
            ['study-' . $blockId, mb_substr($b['title'], 0, 250), $start->format('Y-m-d H:i:s'), $start->modify("+{$b['minutes']} minutes")->format('Y-m-d H:i:s'), mb_substr($b['instruction'], 0, 500)]);
    }

    public static function removeCalendar(int $blockId): void
    {
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid = ?", ['study-' . $blockId]);
    }

    // ------------------------------------------------------------------ Anpassen

    /**
     * Täglich früh (Cron): Rückstand verteilen, bei schlechtem Schlaf/Krankheit die Art des Lernens ändern,
     * tägliches Minimum sicherstellen. Jede Änderung bekommt einen Grund.
     */
    public static function adaptDay(string $day): array
    {
        Study::ensureTables();
        $prof = Study::profile();
        if (!$prof['onboarding_done'] || $day < $prof['start_date'] || $day > $prof['test_date']) return [];
        $log = [];
        // 1) Rückstand: offene Blöcke der letzten 3 Tage auf die nächsten freien Tage dieser/nächster Woche
        foreach (Db::all("SELECT * FROM d3_study_blocks WHERE day < ? AND day >= ? AND status = 'geplant' AND kind NOT IN ('minimum','wiederholung','test')", [$day, (new DateTimeImmutable($day))->modify('-3 days')->format('Y-m-d')]) as $b) {
            Db::run("UPDATE d3_study_blocks SET status = 'verschoben', reason = 'Nicht geschafft – neu eingeplant' WHERE id = ?", [$b['id']]);
            Db::run('DELETE FROM d3_study_usage WHERE block_id = ?', [$b['id']]); // Aufgaben wieder frei
            self::removeCalendar((int)$b['id']);
            $target = $day;
            for ($i = 0; $i < 5; $i++) {
                if (self::freeMinutes($target) >= (int)$b['minutes']) break;
                $target = (new DateTimeImmutable($target))->modify('+1 day')->format('Y-m-d');
            }
            $slot = self::freeSlots($target)[0] ?? null;
            self::createBlock($target, $slot ? date('H:i', $slot[0]) : null, (int)$b['minutes'],
                ['subtest' => $b['subtest'], 'kind' => $b['kind'], 'item_id' => $b['item_id'], 'tasks' => (int)$b['task_target'], 'original' => $b['label'] !== 'nachbau'],
                'Rückstand vom ' . (new DateTimeImmutable($b['day']))->format('d.m.') . ' nachgeholt.');
            $log[] = 'Rückstand ' . $b['title'] . ' → ' . (new DateTimeImmutable($target))->format('d.m.');
        }
        // 2) Gesundheit: schlechter Schlaf / niedrige Bereitschaft → Wiederholung statt neuer Stoff (nicht kürzen)
        $v = Aggregator::dayValues($day);
        $ready = Readiness::forDay($day)['score'];
        $sick = false;
        $dec = Decision::get($day);
        foreach ((array)($dec['details']['warnings'] ?? []) as $w) if (stripos((string)$w, 'Infekt') !== false) $sick = true;
        if (($v['sleep_min'] ?? 999) < 360 || ($ready !== null && $ready < 45) || $sick) {
            $why = $sick ? 'Anzeichen für Infekt' : (($v['sleep_min'] ?? 999) < 360 ? 'wenig Schlaf (' . round(($v['sleep_min'] ?? 0) / 60, 1) . ' h)' : "niedrige Bereitschaft ($ready)");
            $n = Db::run("UPDATE d3_study_blocks SET kind = 'wiederholung', title = REPLACE(title, 'Neuer Stoff (aktiv)', 'Wiederholung (fällig)'), reason = ? WHERE day = ? AND status = 'geplant' AND kind = 'neu'",
                ["Heute $why – Wiederholung statt neuer Stoff, der neue Stoff kommt später.", $day])->rowCount();
            if ($n) $log[] = "$n Block/Blöcke auf Wiederholung umgestellt ($why)";
            if ($sick) {
                // Bei Krankheit: nur Minimum heute, Rest auf die Pufferzeit der Woche
                foreach (Db::all("SELECT id FROM d3_study_blocks WHERE day = ? AND status = 'geplant' AND kind NOT IN ('minimum','test')", [$day]) as $b) {
                    Db::run("UPDATE d3_study_blocks SET day = ?, reason = 'Krank – auf später verschoben (Gegenplan)' WHERE id = ?", [(new DateTimeImmutable($day))->modify('+2 days')->format('Y-m-d'), $b['id']]);
                    self::syncCalendar((int)$b['id']);
                }
                $log[] = 'Krank: heute nur Minimum, Rest auf übermorgen';
            }
        }
        // 3) Tägliches Minimum
        if (!(int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day = ? AND status IN ('geplant','erledigt')", [$day])) {
            $slot = self::freeSlots($day)[0] ?? null;
            self::createBlock($day, $slot ? date('H:i', $slot[0]) : null, 20, ['subtest' => 'nw', 'kind' => 'minimum'], 'Tägliches Minimum – damit die Serie nicht reißt.');
            $log[] = 'Tägliches Minimum ergänzt';
        }
        StudyTrack::updateDaily($day);
        return $log;
    }

    /** Gleiche Fehlerursache zweimal in Folge → Zusatzblock morgen */
    public static function addExtraBlock(string $sub, string $cause): void
    {
        $day = now()->modify('+1 day')->format('Y-m-d');
        if (Db::value("SELECT id FROM d3_study_blocks WHERE day = ? AND kind = 'zusatz' AND subtest = ?", [$day, $sub])) return;
        $slot = self::freeSlots($day)[0] ?? null;
        $id = self::createBlock($day, $slot ? date('H:i', $slot[0]) : null, 30, ['subtest' => $sub, 'kind' => 'zusatz', 'tasks' => $cause === 'wissen' ? 0 : 6, 'original' => true],
            'Gleiche Fehlerursache („' . Study::CAUSES[$cause] . '“) zweimal in Folge.');
        $tip = ['wissen' => 'Wissenslücke schließen: Thema im Kompendium/Lernvideo nachlesen, dann ohne Hilfe erklären.',
            'zeit' => 'Zeittraining: Aufgaben mit Stoppuhr, nach Zielzeit weiter, schwere markieren und später lösen.',
            'fluechtigkeit' => 'Genauigkeit: jede Antwort kurz gegenprüfen, Signalwörter in der Frage markieren.',
            'taktik' => 'Taktik: Reihenfolge leicht→schwer, immer eine Antwort geben, Zeit pro Aufgabe im Blick.'][$cause];
        Db::run("UPDATE d3_study_blocks SET instruction = CONCAT(?, ' ', instruction) WHERE id = ?", [$tip, $id]);
    }

    /** Kurztest alle 2 Wochen (Samstag), 3 Probedurchläufe im Endspurt, Einstufungstest am Anfang */
    public static function scheduleTests(string $monday): void
    {
        $p = Study::profile();
        $start = (new DateTimeImmutable($p['start_date']))->modify('monday this week');
        $test = new DateTimeImmutable($p['test_date']);
        $m = new DateTimeImmutable($monday);
        $sat = $m->modify('+5 days')->format('Y-m-d');
        $weekIdx = (int)floor(($m->getTimestamp() - $start->getTimestamp()) / (7 * 86400));
        $left = (int)ceil(($test->getTimestamp() - $m->getTimestamp()) / (7 * 86400));
        $hasEinstufung = (int)Db::value("SELECT COUNT(*) FROM d3_study_tests WHERE kind IN ('einstufung1h','einstufung')") > 0;
        $plan = [];
        if (!$hasEinstufung) $plan[] = ['einstufung1h', max(today(), $m->modify('+1 day')->format('Y-m-d'))];
        if ($left >= 1 && $left <= 3) $plan[] = ['simulation', $sat];
        elseif ($weekIdx >= 1 && $weekIdx % 2 === 1) $plan[] = ['kurz', $sat];
        foreach ($plan as [$kind, $day]) {
            if ($day < today() || $day >= $test->format('Y-m-d')) continue;
            if (Db::value("SELECT id FROM d3_study_blocks WHERE kind = 'test' AND day = ? AND title LIKE ?", [$day, '%' . StudyTest::NAMES[$kind] . '%'])) continue;
            $min = (int)round(array_sum(array_map(fn($k, $n) => $n * Study::secPerTask($k) / 60, array_keys(StudyTest::PLANS[$kind]), StudyTest::PLANS[$kind])));
            Db::run("INSERT INTO d3_study_blocks (day, start_time, minutes, subtest, kind, title, instruction, reason) VALUES (?, ?, ?, 'allg', 'test', ?, ?, ?)",
                [$day, $kind === 'kurz' ? '10:00:00' : '09:00:00', $min + ($kind === 'simulation' ? 60 : 0), StudyTest::NAMES[$kind],
                 $kind === 'simulation' ? 'Kompletter Durchlauf unter echten Bedingungen: 298 min netto + 60 min Pause, keine Hilfsmittel, Handy weg.'
                    : 'Unter Zeitdruck bei der Quelle lösen, Antworten im Antwortbogen eintragen. Die App nennt dir die genauen Aufgaben.',
                 str_starts_with($kind, 'einstufung') ? 'Standortbestimmung zum Start' : ($kind === 'kurz' ? 'Kurztest alle 2 Wochen' : 'Probedurchlauf im Endspurt')]);
            self::syncCalendar((int)Db::pdo()->lastInsertId());
        }
    }

    // ------------------------------------------------------------------ Lesen

    public static function day(string $day): array
    {
        Study::ensureTables();
        return array_map([self::class, 'presentBlock'], Db::all("SELECT b.*, i.title AS item_title, s.name AS source_name, s.link FROM d3_study_blocks b
            LEFT JOIN d3_study_items i ON i.id = b.item_id LEFT JOIN d3_study_sources s ON s.id = i.source_id
            WHERE b.day = ? AND b.status <> 'verschoben' ORDER BY b.start_time IS NULL, b.start_time, b.id", [$day]));
    }

    public static function presentBlock(array $b): array
    {
        return ['id' => (int)$b['id'], 'day' => $b['day'], 'time' => $b['start_time'] ? substr($b['start_time'], 0, 5) : null, 'minutes' => (int)$b['minutes'],
            'subtest' => $b['subtest'], 'short' => Study::SUBTESTS[$b['subtest']][1] ?? '', 'kind' => $b['kind'], 'kind_name' => self::KINDS[$b['kind']] ?? $b['kind'],
            'title' => $b['title'], 'instruction' => $b['instruction'], 'label' => $b['label'], 'item_id' => $b['item_id'] ? (int)$b['item_id'] : null,
            'item_title' => $b['item_title'] ?? null, 'source' => $b['source_name'] ?? null, 'link' => $b['link'] ?? null,
            'task_target' => (int)$b['task_target'], 'task_from' => $b['task_from'] !== null ? (int)$b['task_from'] : null, 'task_to' => $b['task_to'] !== null ? (int)$b['task_to'] : null,
            'test_id' => $b['test_id'] ? (int)$b['test_id'] : null, 'status' => $b['status'], 'reason' => $b['reason'],
            'correct' => $b['correct'] !== null ? (int)$b['correct'] : null, 'total' => $b['total'] !== null ? (int)$b['total'] : null,
            'used_min' => $b['used_min'] !== null ? (int)$b['used_min'] : null, 'confidence' => $b['confidence'] !== null ? (int)$b['confidence'] : null, 'cause' => $b['cause']];
    }

    public static function week(string $monday): array
    {
        $m = new DateTimeImmutable($monday);
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $m->modify("+$i days")->format('Y-m-d');
            $days[] = ['day' => $d, 'blocks' => self::day($d), 'minutes_done' => StudyTrack::minutesOn($d)];
        }
        $w = Db::one('SELECT * FROM d3_study_weeks WHERE week_start = ?', [$m->format('Y-m-d')]);
        return ['week_start' => $m->format('Y-m-d'), 'phase' => self::phase($m->format('Y-m-d')), 'phase_name' => self::PHASES[self::phase($m->format('Y-m-d'))],
            'goal_hours' => $w ? (float)$w['goal_hours'] : null, 'engine' => $w['engine'] ?? null, 'focus' => $w ? (json_decode((string)$w['focus_json'], true)['text'] ?? '') : '',
            'review' => $w && $w['review_json'] ? json_decode((string)$w['review_json'], true) : null,
            'warnings' => (array)Settings::get('study_place_warnings_' . $m->format('Y-m-d'), []), 'days' => $days];
    }

    /** Block verschieben (Kalender-Tippen oder Coach) */
    public static function moveBlock(int $id, string $day, ?string $time, string $reason): array
    {
        $b = Db::one('SELECT * FROM d3_study_blocks WHERE id = ?', [$id]);
        if (!$b || $b['status'] !== 'geplant') throw new InvalidArgumentException('Nur geplante Blöcke lassen sich verschieben');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new InvalidArgumentException('Datum fehlt');
        if ($time !== null && !preg_match('/^\d{2}:\d{2}$/', $time)) $time = null;
        if ($time === null) {
            $slot = null;
            foreach (self::freeSlots($day) as $s) if (($s[1] - $s[0]) / 60 >= (int)$b['minutes']) { $slot = $s; break; }
            $time = $slot ? date('H:i', $slot[0]) : null;
        }
        Db::run('UPDATE d3_study_blocks SET day = ?, start_time = ?, reason = ? WHERE id = ?', [$day, $time ? "$time:00" : null, mb_substr($reason ?: 'Von dir verschoben', 0, 300), $id]);
        self::syncCalendar($id);
        StudyTrack::updateDaily($b['day']);
        StudyTrack::updateDaily($day);
        return self::presentBlock(Db::one('SELECT b.*, NULL item_title, NULL source_name, NULL link FROM d3_study_blocks b WHERE b.id = ?', [$id]));
    }

    /** Testblock öffnen → Test anlegen (Aufgaben werden jetzt vergeben) */
    public static function startTestBlock(int $blockId): array
    {
        $b = Db::one('SELECT * FROM d3_study_blocks WHERE id = ?', [$blockId]);
        if (!$b || $b['kind'] !== 'test') throw new InvalidArgumentException('Kein Testblock');
        if ($b['test_id']) return StudyTest::get((int)$b['test_id']);
        $kind = array_search($b['title'], StudyTest::NAMES, true) ?: 'kurz';
        $t = StudyTest::create($kind, $b['day']);
        Db::run('UPDATE d3_study_blocks SET test_id = ? WHERE id = ?', [$t['id'], $blockId]);
        return $t;
    }

    /** Wochenreview (Sonntag): Soll/Ist, Fortschritt, Prognose */
    public static function weeklyReview(string $monday): array
    {
        $sun = (new DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        $r = StudyTrack::review($monday, $sun);
        $f = StudyTrack::forecast();
        $r['forecast'] = ['low' => $f['low'], 'mid' => $f['mid'], 'high' => $f['high'], 'status' => $f['status'], 'actions' => $f['actions']];
        Db::run('UPDATE d3_study_weeks SET review_json = ? WHERE week_start = ?', [json_encode($r, JSON_UNESCAPED_UNICODE), $monday]);
        return $r;
    }
}
