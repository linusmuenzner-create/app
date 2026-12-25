<?php
declare(strict_types=1);

/**
 * Update 11 (i/j): Tests der Lernphase.
 *  - abschluss20: 20 Minuten am Ende jedes Lerntags: 40 % heutiger Stoff (Lernziele zuerst), 40 % fällig, 20 % schwach
 *  - sonntag:     ganzer bisher gelernter Stoff, Länge = Sonntagszeit / 1,5 min; Rotation über 2 Wochen, rote Themen immer dabei
 *  - final:       31.1., großer Abschlusstest über alles
 * Pro Frage etwa 1,5 Minuten. Übungsfragen (KI) sind gekennzeichnet und fließen in keine Prozentrang-Aussage ein.
 */
final class NwTests
{
    public const MIN_PER_ITEM = 1.5;
    public const MIX = ['heute' => 0.4, 'faellig' => 0.4, 'schwach' => 0.2];
    public const ROTATION_DAYS = 14;
    public const TYPES = ['nw_test' => 'abschluss20', 'nw_sonntag' => 'sonntag', 'nw_final' => 'final'];

    public static function size(int $minutes): int
    {
        return max(3, (int)floor($minutes / self::MIN_PER_ITEM));
    }

    /** Zusammenstellung 40/40/20 (rein, testbar): $pools = ['heute' => [...], 'faellig' => [...], 'schwach' => [...]] jeweils sortiert */
    public static function compose(array $pools, int $n): array
    {
        $want = [];
        $acc = 0;
        foreach (self::MIX as $k => $share) { $want[$k] = (int)round($n * $share); $acc += $want[$k]; }
        $want['heute'] += $n - $acc;
        $out = []; $seen = [];
        $take = function (string $k, int $max) use (&$pools, &$out, &$seen): int {
            $got = 0;
            foreach ($pools[$k] ?? [] as $it) {
                if ($got >= $max) break;
                $key = $it['k'] . $it['id'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true; $out[] = $it + ['pool' => $k]; $got++;
            }
            return $got;
        };
        $short = 0;
        foreach (['heute', 'faellig', 'schwach'] as $k) $short += $want[$k] - $take($k, $want[$k]);
        // Lücken mit den anderen Töpfen füllen
        foreach (['faellig', 'heute', 'schwach'] as $k) if ($short > 0) $short -= $take($k, $short);
        return $out;
    }

    private static function cardItem(array $c): array
    {
        return ['k' => 'c', 'id' => (int)$c['id'], 'unit_id' => (int)$c['unit_id']];
    }

    /** Test zur Einheit starten (oder den offenen fortsetzen) */
    public static function start(int $sessionId): array
    {
        $s = TmsPlan::session($sessionId);
        $type = self::TYPES[$s['kind']] ?? null;
        if (!$type) throw new InvalidArgumentException('Diese Einheit ist kein Test.');
        $open = Db::one("SELECT id FROM d3_nw_tests WHERE session_id = ? AND status = 'offen' ORDER BY id DESC LIMIT 1", [$sessionId]);
        if ($open) return self::get((int)$open['id']);
        $n = self::size((int)$s['minutes']);
        $items = $type === 'abschluss20' ? self::buildDaily($s['day'], $n) : self::buildSunday($s['day'], $n, $type === 'final');
        Db::run("INSERT INTO d3_nw_tests (type, day, session_id, status, items_json, result_json) VALUES (?,?,?, 'offen', ?, ?)",
            [$type, $s['day'], $sessionId, json_encode($items), json_encode(['answers' => (object)[]])]);
        $id = (int)Db::pdo()->lastInsertId();   // vor TmsPlan::start lesen – das schreibt selbst
        try { TmsPlan::start($sessionId); } catch (Throwable $e) { app_log('NW-Test starten: ' . $e->getMessage()); }
        return self::get($id);
    }

    /** Freier Test ohne Kalenderblock (z. B. „jetzt 10 Fragen“) */
    public static function startFree(int $n = 10): array
    {
        $items = self::buildDaily(today(), max(3, min(40, $n)));
        Db::run("INSERT INTO d3_nw_tests (type, day, status, items_json, result_json) VALUES ('frei', ?, 'offen', ?, ?)", [today(), json_encode($items), json_encode(['answers' => (object)[]])]);
        return self::get((int)Db::pdo()->lastInsertId());
    }

    public static function buildDaily(string $day, int $n): array
    {
        $todayUnits = array_map('intval', array_column(Db::all("SELECT DISTINCT unit_id FROM d3_nw_plan WHERE day = ? AND status IN ('geplant','erledigt')", [$day]), 'unit_id'));
        $heute = [];
        if ($todayUnits) {
            $in = implode(',', $todayUnits);
            // Lernziele zuerst: je Lernziel erst eine Übungsfrage (wenn geprüft), dann Karten mit Lernziel-Bezug, dann der Rest
            foreach (Db::all("SELECT q.id, q.unit_id FROM d3_nw_questions q JOIN d3_nw_goals g ON g.id = q.goal_id WHERE q.unit_id IN ($in) AND q.status = 'aktiv' ORDER BY g.passed_at IS NOT NULL, g.nr") as $q) $heute[] = ['k' => 'q', 'id' => (int)$q['id'], 'unit_id' => (int)$q['unit_id']];
            foreach (Db::all("SELECT c.id, c.unit_id FROM d3_nw_cards c LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE c.unit_id IN ($in) AND c.status = 'aktiv'
                ORDER BY c.goal_id IS NULL, g.passed_at IS NOT NULL, c.goal_id, c.id") as $c) $heute[] = self::cardItem($c);
        }
        $exclude = $todayUnits ? ['exclude' => array_map('intval', array_column(Db::all('SELECT id FROM d3_nw_cards WHERE unit_id IN (' . implode(',', $todayUnits) . ')'), 'id'))] : [];
        $faellig = array_map(fn($c) => ['k' => 'c', 'id' => $c['id'], 'unit_id' => $c['unit_id']], NwCards::due($n * 2, $exclude, $day));
        if (Migrate::hasColumn('d3_nw_questions', 'due')) {   // Update 13: fällige Übungsfragen gehören auch in den Topf (fällige werden nie vergessen)
            $dq = array_map(fn($q) => ['k' => 'q', 'id' => (int)$q['id'], 'unit_id' => (int)$q['unit_id']], Db::all("SELECT id, unit_id FROM d3_nw_questions WHERE status = 'aktiv' AND due IS NOT NULL AND due <= ? ORDER BY due, COALESCE(relevance, 2) DESC, id LIMIT " . ($n * 2), [$day]));
            $faellig = array_merge($dq, $faellig);
        }
        $schwach = array_map(fn($c) => self::cardItem($c), Db::all("SELECT id, unit_id FROM d3_nw_cards WHERE status = 'aktiv' AND reps > 0 AND (lapses > 0 OR unsure > 0 OR last_result = 'falsch')
            ORDER BY (lapses * 2 + unsure + (last_result = 'falsch') * 2) DESC, last_at LIMIT " . ($n * 2)));
        return self::compose(['heute' => $heute, 'faellig' => $faellig, 'schwach' => $schwach], $n);
    }

    /** Reihum je Unterkapitel ziehen (Reihenfolge innerhalb eines Unterkapitels bleibt) */
    public static function spread(array $items, int $n, int $minUnits = 0): array
    {
        $n = max($n, min($minUnits, count($items)));
        $byUnit = [];
        foreach ($items as $it) $byUnit[$it['unit_id']][] = $it;
        $out = [];
        while (count($out) < $n && $byUnit) {
            foreach (array_keys($byUnit) as $u) {
                if (count($out) >= $n) break;
                $out[] = array_shift($byUnit[$u]);
                if (!$byUnit[$u]) unset($byUnit[$u]);
            }
        }
        return $out;
    }

    /**
     * Sonntag/final: alle gelernten Unterkapitel. Passt alles in die Zeit (1,5 min je Frage), kommt jedes Unterkapitel vor.
     * Sonst: rote Unterkapitel immer, danach die, die am längsten nicht im Sonntagstest waren (spätestens alle 14 Tage), dann der Rest.
     */
    public static function buildSunday(string $day, int $n, bool $final = false): array
    {
        $map = NwCards::knowledgeMap($day);
        $red = array_map('intval', array_column(array_filter($map['units'], fn($u) => $u['ampel'] === 'rot'), 'id'));
        $lastAsked = [];
        foreach (Db::all("SELECT unit_id, MAX(day) d FROM d3_nw_answers WHERE context IN ('sonntag','final') AND day < ? GROUP BY unit_id", [$day]) as $x) $lastAsked[(int)$x['unit_id']] = $x['d'];
        $limit = (new DateTimeImmutable($day))->modify('-' . self::ROTATION_DAYS . ' days')->format('Y-m-d');
        $rows = Db::all("SELECT c.id, c.unit_id, c.relevance, c.last_at, c.lapses, u.sort FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id
            WHERE c.status = 'aktiv' AND u.status IN ('teil','gelernt') AND u.active = 1 AND c.created_at <= ?", [$day . ' 23:59:59']);
        $byUnit = [];
        foreach ($rows as $r) $byUnit[(int)$r['unit_id']][] = self::cardItem($r) + ['rel' => (int)($r['relevance'] ?? 2), 'last' => $r['last_at'], 'lapses' => (int)$r['lapses']];
        // Übungsfragen als Ergänzung je Unterkapitel
        foreach (Db::all("SELECT q.id, q.unit_id FROM d3_nw_questions q JOIN d3_nw_units u ON u.id = q.unit_id WHERE q.status = 'aktiv' AND u.status IN ('teil','gelernt') AND u.active = 1") as $q)
            $byUnit[(int)$q['unit_id']][] = ['k' => 'q', 'id' => (int)$q['id'], 'unit_id' => (int)$q['unit_id'], 'rel' => 2, 'last' => null, 'lapses' => 0];
        $rank = function (int $u) use ($red, $lastAsked, $limit): array {
            $la = $lastAsked[$u] ?? null;
            return [in_array($u, $red, true) ? 0 : ($la === null || $la <= $limit ? 1 : 2), (string)$la];
        };
        $ids = array_keys($byUnit);
        usort($ids, fn($a, $b) => $rank($a) <=> $rank($b) ?: $a <=> $b);
        $items = [];
        foreach ($ids as $u) {
            $list = $byUnit[$u];
            usort($list, fn($a, $b) => $b['lapses'] <=> $a['lapses'] ?: ($a['k'] === 'c' ? 0 : 1) <=> ($b['k'] === 'c' ? 0 : 1) ?: strcmp((string)$a['last'], (string)$b['last']));
            foreach ($list as $it) $items[] = $it;
        }
        // reihum je Unterkapitel: erst je eine Frage für jedes Unterkapitel (in obiger Reihenfolge), dann die zweite usw.
        $out = self::spread($items, $n, count(array_intersect($ids, $red)));
        return array_map(fn($it) => ['k' => $it['k'], 'id' => $it['id'], 'unit_id' => $it['unit_id'], 'pool' => in_array($it['unit_id'], $red, true) ? 'rot' : 'stoff'], $out);
    }

    /** Abdeckung: x von y gelernten Unterkapiteln kommen im Test vor */
    public static function coverage(array $items): array
    {
        $learned = (int)Db::value("SELECT COUNT(*) FROM d3_nw_units WHERE status IN ('teil','gelernt') AND active = 1 AND learn = 1");
        return ['units' => count(array_unique(array_map(fn($i) => (int)$i['unit_id'], $items))), 'of' => $learned];
    }

    public static function get(int $id): array
    {
        $t = Db::one('SELECT * FROM d3_nw_tests WHERE id = ?', [$id]);
        if (!$t) throw new InvalidArgumentException('Test nicht gefunden.');
        $items = (array)json_decode((string)$t['items_json'], true);
        $res = (array)json_decode((string)$t['result_json'], true);
        $ans = (array)($res['answers'] ?? []);
        $out = [];
        foreach ($items as $i => $it) {
            $a = $ans[(string)$i] ?? null;
            if ($it['k'] === 'q') {
                $q = Db::one('SELECT q.*, u.title unit_title FROM d3_nw_questions q JOIN d3_nw_units u ON u.id = q.unit_id WHERE q.id = ?', [$it['id']]);
                if (!$q) continue;
                $out[] = ['i' => $i, 'k' => 'q', 'id' => (int)$q['id'], 'label' => NwCards::MC_LABEL, 'unit' => $q['unit_title'], 'stem' => $q['stem'], 'options' => json_decode((string)$q['options_json'], true),
                    'page' => $q['page'], 'answer' => $a, 'pool' => $it['pool'] ?? '', 'correct' => $a !== null ? (int)$q['correct'] : null, 'explanation' => $a !== null ? $q['explanation'] : null];
            } else {
                $c = Db::one('SELECT c.*, u.title unit_title, g.text goal_text FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE c.id = ?', [$it['id']]);
                if (!$c) continue;
                $out[] = ['i' => $i, 'k' => 'c', 'id' => (int)$c['id'], 'unit' => $c['unit_title'], 'goal' => $c['goal_text'], 'type' => $c['ctype'], 'front' => $c['front'], 'back' => $c['back'],
                    'page' => $c['page'], 'answer' => $a, 'pool' => $it['pool'] ?? ''];
            }
        }
        return ['id' => (int)$t['id'], 'type' => $t['type'], 'day' => $t['day'], 'session_id' => $t['session_id'] !== null ? (int)$t['session_id'] : null, 'status' => $t['status'],
            'items' => $out, 'answered' => count($ans), 'total' => count($out), 'result' => $res['summary'] ?? null,
            'coverage' => in_array($t['type'], ['sonntag', 'final'], true) ? self::coverage($items) : null,
            'minutes' => $t['session_id'] ? (int)Db::value('SELECT minutes FROM d3_tms_sessions WHERE id = ?', [$t['session_id']]) : (int)round(count($out) * self::MIN_PER_ITEM)];
    }

    /** Antwort: Karte = Selbsteinschätzung (richtig | unsicher | falsch), Übungsfrage = gewählte Antwort (+ „unsicher“) */
    public static function answer(int $testId, int $i, array $in): array
    {
        $t = Db::one('SELECT * FROM d3_nw_tests WHERE id = ?', [$testId]);
        if (!$t || $t['status'] !== 'offen') throw new InvalidArgumentException('Test ist schon abgeschlossen.');
        $items = (array)json_decode((string)$t['items_json'], true);
        if (!isset($items[$i])) throw new InvalidArgumentException('Frage nicht gefunden.');
        $res = (array)json_decode((string)$t['result_json'], true);
        $ans = (array)($res['answers'] ?? []);
        if (isset($ans[(string)$i])) return self::get($testId);
        $it = $items[$i];
        if ($it['k'] === 'q') {
            $correct = (int)Db::value('SELECT correct FROM d3_nw_questions WHERE id = ?', [$it['id']]);
            $opt = (int)($in['option'] ?? -1);
            $result = $opt === $correct ? (!empty($in['unsure']) ? 'unsicher' : 'richtig') : 'falsch';
            $ans[(string)$i] = ['result' => $result, 'option' => $opt];
        } else {
            $result = (string)($in['result'] ?? '');
            if (!in_array($result, ['richtig', 'unsicher', 'falsch'], true)) throw new InvalidArgumentException('Bitte richtig, unsicher oder falsch wählen.');
            $ans[(string)$i] = ['result' => $result];
        }
        NwCards::answer($it['k'], (int)$it['id'], $result, $t['type'] === 'frei' ? 'wdh' : $t['type'], $testId);
        $res['answers'] = $ans;
        Db::run('UPDATE d3_nw_tests SET result_json = ? WHERE id = ?', [json_encode($res, JSON_UNESCAPED_UNICODE), $testId]);
        return self::get($testId);
    }

    public static function finish(int $testId, ?int $usedMin = null): array
    {
        $t = self::get($testId);
        if ($t['status'] === 'fertig') return $t;
        $per = [];
        foreach ($t['items'] as $it) {
            $r = $it['answer']['result'] ?? null;
            if ($r === null) continue;
            $u = (int)Db::value($it['k'] === 'q' ? 'SELECT unit_id FROM d3_nw_questions WHERE id = ?' : 'SELECT unit_id FROM d3_nw_cards WHERE id = ?', [$it['id']]);
            $per[$u][] = ['result' => $r, 'kind' => $it['k']];
        }
        $all = array_merge([], ...array_values($per ?: [[]]));
        $sum = NwCards::score($all);
        $units = [];
        foreach ($per as $u => $list) { $x = NwPlan::unit($u); $units[] = ['id' => $u, 'title' => $x['title'] ?? '', 'page_from' => $x['page_from'] ?? null, 'page_to' => $x['page_to'] ?? null] + NwCards::score($list); }
        usort($units, fn($a, $b) => $a['pct'] <=> $b['pct']);
        $wrong = array_values(array_map(fn($it) => ['k' => $it['k'], 'id' => $it['id'], 'text' => $it['k'] === 'q' ? $it['stem'] : $it['front'], 'unit' => $it['unit']],
            array_filter($t['items'], fn($it) => ($it['answer']['result'] ?? '') === 'falsch')));
        $summary = $sum + ['units' => $units, 'repair' => array_values(array_filter($units, fn($u) => $u['ampel'] === 'rot')), 'wrong' => $wrong, 'skipped' => $t['total'] - $t['answered']];
        $res = (array)json_decode((string)Db::value('SELECT result_json FROM d3_nw_tests WHERE id = ?', [$testId]), true);
        $res['summary'] = $summary;
        Db::run("UPDATE d3_nw_tests SET status = 'fertig', result_json = ? WHERE id = ?", [json_encode($res, JSON_UNESCAPED_UNICODE), $testId]);
        if ($t['type'] === 'check' && class_exists('Lern')) { try { Lern::refreshStages(); } catch (Throwable $e) { app_log('Stufen: ' . $e->getMessage()); } }
        if ($t['session_id']) {
            try { TmsPlan::complete($t['session_id'], ['used_min' => $usedMin ?? $t['minutes'], 'nw_test' => $summary]); } catch (Throwable $e) { app_log('NW-Test abschließen: ' . $e->getMessage()); }
        }
        return self::get($testId);
    }

    /** Ist der Lerntag geschafft? Seiten hochgeladen, Lernziele abgefragt, Abschlusstest beendet */
    public static function dayStatus(string $day): array
    {
        $rows = Db::all("SELECT DISTINCT p.unit_id, u.title FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.day = ? AND p.status IN ('geplant','erledigt')", [$day]);
        if (!$rows) return ['learn_day' => false];
        $ids = array_map('intval', array_column($rows, 'unit_id'));
        $uploaded = 0;
        foreach ($ids as $u) if (Db::value("SELECT id FROM d3_nw_uploads WHERE units_json = ? AND status IN ('bereit','analyse','fertig') LIMIT 1", [json_encode([$u])])) $uploaded++;
        $in = implode(',', $ids);
        $goals = (int)Db::value("SELECT COUNT(*) FROM d3_nw_goals WHERE unit_id IN ($in)");
        $asked = (int)Db::value("SELECT COUNT(DISTINCT goal_id) FROM d3_nw_answers WHERE goal_id IN (SELECT id FROM d3_nw_goals WHERE unit_id IN ($in))");
        $test = (bool)Db::value("SELECT id FROM d3_nw_tests WHERE type = 'abschluss20' AND day = ? AND status = 'fertig' LIMIT 1", [$day]);
        $steps = ['pages' => $uploaded === count($ids), 'goals' => $goals > 0 && $asked >= $goals, 'test' => $test];
        return ['learn_day' => true, 'units' => count($ids), 'uploaded' => $uploaded, 'goals' => $goals, 'goals_asked' => $asked, 'test' => $test, 'steps' => $steps, 'done' => !in_array(false, $steps, true)];
    }
}
