<?php
declare(strict_types=1);

/**
 * Update 17 Lernphase: Probetests im TMSnat-Format.
 *  - So 7.3.: erster Probetest, nur Naturwissenschaften, halbe Länge (20 Aufgaben, 30 min)
 *  - Phase 3 (ab 15.3.): jeden Sonntag eine Teilsimulation (NW in voller Länge + ein weiterer Untertest im Wechsel)
 *  - So 25.4. und So 2.5.: volle Länge (alle Untertests, zwei Blöcke)
 * Aufgaben kommen nur aus vorhandenen Quellen, nichts wird erfunden:
 *  - NW: Übungsfragen aus deinen Importen (Kennzeichnung „Übungsfrage (KI, aus Buchseite)“) und Aufgaben aus dem Einstufungstest (NACHBAU)
 *  - andere Untertests: die nächste Simulation aus deinem Übungsbuch (NACHBAU) – du bearbeitest sie auf Papier mit der Uhr und trägst die Zahl richtiger Aufgaben ein
 * KI-Fragen zählen nie als ORIGINAL. ORIGINAL nur, wenn du Aufgaben ausdrücklich so importiert hast.
 * Auswertung: Quote je Untertest, hochgerechnete Punkte von 156 – immer mit „Schätzung, keine Garantie“, nie ein Prozentrang.
 */
final class Probetest
{
    public const LABELS = ['ki' => 'Übungsfrage (KI, aus Buchseite)', 'nachbau' => 'NACHBAU', 'original' => 'ORIGINAL'];
    public const FIRST = '2027-03-07';
    public const FULL = ['2027-04-25', '2027-05-02'];
    /** Volle Länge in zwei Blöcken (Reihenfolge der App, nicht zwingend die des Testtags) */
    public const FULL_PARTS = [1 => ['nw', 'mng', 'qfp'], 2 => ['fl', 'tv', 'dt', 'aps']];
    public const SUNDAY_TARGET = 85;
    public const SUNDAY_TARGET_FROM = '2027-03-01';

    /** Tage mit Probetest: Tag => halb | teil | voll (aus den Einstellungen gerechnet, nie fest im Kalender) */
    public static function days(): array
    {
        $s = NwPlan::settings();
        $out = [];
        if (self::FIRST > $s['start'] && self::FIRST <= $s['practice_end']) $out[self::FIRST] = 'halb';
        $from = (new DateTimeImmutable($s['end']))->modify('+1 day');
        for ($d = $from; $d->format('Y-m-d') <= $s['practice_end']; $d = $d->modify('+1 day')) {
            if ($d->format('N') !== '7') continue;
            $day = $d->format('Y-m-d');
            $out[$day] = in_array($day, self::FULL, true) ? 'voll' : 'teil';
        }
        ksort($out);
        return $out;
    }

    /** Welcher weitere Untertest in einer Teilsimulation dran ist (reihum, schwächster zuerst) */
    public static function rotating(string $day): string
    {
        $order = NwPlan::subtestOrder();
        $teil = array_keys(array_filter(self::days(), fn($k) => $k === 'teil'));
        $i = array_search($day, $teil, true);
        return $order[($i === false ? 0 : $i) % max(1, count($order))] ?? 'mng';
    }

    /** Blöcke eines Probetest-Tags (für den Kalender) */
    public static function blocks(string $kind, string $day): array
    {
        $st = Tms::SUBTESTS;
        $mk = function (int $part, array $subs, ?int $min = null, string $title = '') use ($st, $kind): array {
            $m = $min ?? (int)array_sum(array_map(fn($k) => $st[$k][3], $subs));
            $names = implode(', ', array_map(fn($k) => $st[$k][1], $subs));
            return ['kind' => $kind, 'part' => $part, 'subtests' => $subs, 'minutes' => $m,
                'title' => $title !== '' ? $title : 'Probetest' . ($kind === 'voll' ? ' volle Länge, Teil ' . $part : ' (Teilsimulation)') . ': ' . $names . ' (' . $m . ' min)',
                'detail' => 'TMSnat-Format mit fester Zeit je Untertest. Aufgaben: Übungsfragen aus deinen Importen (KI, gekennzeichnet), Einstufungsaufgaben (NACHBAU) und Simulationen aus deinem Übungsbuch (NACHBAU). Auswertung danach – Schätzung, keine Garantie.'];
        };
        if ($kind === 'halb') return [$mk(1, ['nw'], 30, 'Probetest 1: Naturwissenschaften, halbe Länge (20 Aufgaben, 30 min)')];
        if ($kind === 'voll') return [$mk(1, self::FULL_PARTS[1]), $mk(2, self::FULL_PARTS[2])];
        return [$mk(1, ['nw', self::rotating($day)])];
    }

    /** Übersicht für die Tests-Seite: Termine, Status, Ergebnisse */
    public static function overview(): array
    {
        $list = [];
        foreach (self::days() as $day => $kind) {
            $sess = Db::all("SELECT id, status, start_time, minutes, ref_json FROM d3_tms_sessions WHERE day = ? AND kind = 'nw_probe' ORDER BY start_time, id", [$day]);
            $tests = Db::all("SELECT id, status, result_json FROM d3_nw_tests WHERE type = 'probe' AND day = ? ORDER BY id", [$day]);
            $res = null;
            foreach ($tests as $t) if ($t['status'] === 'fertig') $res = ((array)json_decode((string)$t['result_json'], true))['summary'] ?? $res;
            $list[] = ['day' => $day, 'kind' => $kind, 'label' => ['halb' => 'Nur NW, halbe Länge', 'teil' => 'Teilsimulation', 'voll' => 'Volle Länge'][$kind],
                'blocks' => array_map(fn($b) => ['part' => $b['part'], 'subtests' => $b['subtests'], 'minutes' => $b['minutes'], 'title' => $b['title']], self::blocks($kind, $day)),
                'sessions' => array_map(fn($x) => ['id' => (int)$x['id'], 'status' => $x['status'], 'time' => $x['start_time'] ? substr($x['start_time'], 0, 5) : null], $sess),
                'result' => $res, 'past' => $day < today()];
        }
        return ['tests' => $list, 'bank' => self::bank(), 'labels' => self::LABELS, 'sunday_target' => self::SUNDAY_TARGET, 'sunday_target_from' => self::SUNDAY_TARGET_FROM,
            'note' => 'Probetests sind eine Schätzung, keine Garantie. Ohne offizielle Normtabelle rechnet die App keinen Prozentrang aus.'];
    }

    /** Was an Aufgaben da ist (ehrlich gezählt) */
    public static function bank(): array
    {
        $ki = Aggregator::hasTable('d3_nw_questions') ? (int)Db::value("SELECT COUNT(*) FROM d3_nw_questions WHERE status = 'aktiv'") : 0;
        $nb = Aggregator::hasTable('d3_pt_tasks') ? (int)Db::value("SELECT COUNT(*) FROM d3_pt_tasks WHERE active = 1 AND grp = 'nw'") : 0;
        $sims = [];
        if (Aggregator::hasTable('d3_tms_units')) foreach (Db::all("SELECT subtest, COUNT(*) n, SUM(done_at IS NULL) open_n FROM d3_tms_units WHERE kind = 'simulation' GROUP BY subtest") as $r) $sims[$r['subtest']] = ['total' => (int)$r['n'], 'open' => (int)$r['open_n']];
        return ['nw_ki' => $ki, 'nw_nachbau' => $nb, 'sims' => $sims];
    }

    // ------------------------------------------------------------------ Durchführung

    /** Probetest zu einem Kalenderblock starten (oder den offenen fortsetzen) */
    public static function start(int $sessionId): array
    {
        $s = TmsPlan::session($sessionId);
        if ($s['kind'] !== 'nw_probe') throw new InvalidArgumentException('Dieser Block ist kein Probetest.');
        $open = Db::one("SELECT id FROM d3_nw_tests WHERE session_id = ? AND type = 'probe' ORDER BY id DESC LIMIT 1", [$sessionId]);
        if ($open) return self::get((int)$open['id']);
        $ref = (array)($s['ref'] ?? []);
        $kind = (string)($ref['probe'] ?? 'teil');
        $subs = (array)($ref['subtests'] ?? ['nw']);
        $sections = [];
        foreach ($subs as $st) {
            if (!isset(Tms::SUBTESTS[$st])) continue;
            $tasks = $st === 'nw' && $kind === 'halb' ? 20 : (int)Tms::SUBTESTS[$st][2];
            $min = $st === 'nw' && $kind === 'halb' ? 30 : (int)round(Tms::SUBTESTS[$st][3]);
            $sections[] = $st === 'nw' ? self::nwSection($tasks, $min) : self::bookSection($st, $tasks, $min);
        }
        Db::run("INSERT INTO d3_nw_tests (type, day, session_id, status, items_json, result_json) VALUES ('probe', ?, ?, 'offen', ?, ?)",
            [$s['day'], $sessionId, json_encode(['kind' => $kind, 'sections' => $sections], JSON_UNESCAPED_UNICODE), json_encode(['answers' => (object)[]])]);
        $id = (int)Db::pdo()->lastInsertId();
        try { TmsPlan::start($sessionId); } catch (Throwable $e) { app_log('Probetest starten: ' . $e->getMessage()); }
        return self::get($id);
    }

    /** NW-Teil: zuerst NACHBAU-Aufgaben aus dem Einstufungstest, dann deine Übungsfragen (KI). Fehlt etwas, steht es ehrlich da. */
    public static function nwSection(int $tasks, int $min): array
    {
        $items = [];
        if (Aggregator::hasTable('d3_pt_tasks')) foreach (Db::all("SELECT id, label FROM d3_pt_tasks WHERE active = 1 AND grp = 'nw' ORDER BY id LIMIT " . $tasks) as $t)
            $items[] = ['src' => 'pt', 'id' => (int)$t['id'], 'label' => strtolower((string)$t['label']) === 'original' ? 'original' : 'nachbau'];
        if (count($items) < $tasks && Aggregator::hasTable('d3_nw_questions')) {
            // ausgewogen über die Unterkapitel; schwache zuerst
            $rows = Db::all("SELECT id, unit_id FROM d3_nw_questions WHERE status = 'aktiv' ORDER BY COALESCE(lapses, 0) DESC, id");
            $by = []; foreach ($rows as $r) $by[(int)$r['unit_id']][] = (int)$r['id'];
            while (count($items) < $tasks && $by) foreach (array_keys($by) as $u) {
                if (count($items) >= $tasks) break;
                $items[] = ['src' => 'q', 'id' => array_shift($by[$u]), 'label' => 'ki'];
                if (!$by[$u]) unset($by[$u]);
            }
        }
        return ['subtest' => 'nw', 'name' => Tms::SUBTESTS['nw'][0], 'tasks' => $tasks, 'minutes' => $min, 'mode' => 'app', 'items' => $items,
            'missing' => max(0, $tasks - count($items)),
            'missing_text' => count($items) < $tasks ? 'Nur ' . count($items) . ' von ' . $tasks . ' Aufgaben sind in der App. Die übrigen ' . ($tasks - count($items)) . ' bitte aus deinem Übungsbuch bearbeiten und unten als Zahl eintragen.' : ''];
    }

    /** Untertest aus dem Übungsbuch: die nächste offene Simulation (Seitenangabe), Ergebnis als Zahl */
    public static function bookSection(string $st, int $tasks, int $min): array
    {
        $u = Aggregator::hasTable('d3_tms_units') ? Db::one("SELECT id, title, sim_no, page_from, page_to FROM d3_tms_units WHERE subtest = ? AND kind = 'simulation' ORDER BY done_at IS NOT NULL, sort, id LIMIT 1", [$st]) : null;
        return ['subtest' => $st, 'name' => Tms::SUBTESTS[$st][0], 'tasks' => $tasks, 'minutes' => $min, 'mode' => 'buch', 'label' => 'nachbau',
            'sim' => $u ? ['id' => (int)$u['id'], 'title' => $u['title'], 'sim_no' => $u['sim_no'] !== null ? (int)$u['sim_no'] : null, 'page_from' => $u['page_from'] !== null ? (int)$u['page_from'] : null, 'page_to' => $u['page_to'] !== null ? (int)$u['page_to'] : null] : null,
            'text' => $u ? 'Simulation ' . ($u['sim_no'] ?? '') . ($u['page_from'] ? ' (S. ' . $u['page_from'] . '–' . $u['page_to'] . ')' : '') . ' aus deinem Übungsbuch, ' . $min . ' min mit Uhr. Danach die Zahl richtiger Aufgaben eintragen.'
                : 'Keine Simulation für diesen Untertest in der App. Bitte eine aus deinem Übungsbuch wählen und die Zahl richtiger Aufgaben eintragen.'];
    }

    public static function get(int $id): array
    {
        $t = Db::one("SELECT * FROM d3_nw_tests WHERE id = ? AND type = 'probe'", [$id]);
        if (!$t) throw new InvalidArgumentException('Probetest nicht gefunden.');
        $data = (array)json_decode((string)$t['items_json'], true);
        $res = (array)json_decode((string)$t['result_json'], true);
        $ans = (array)($res['answers'] ?? []);
        $done = $t['status'] === 'fertig';
        $sections = [];
        foreach ((array)($data['sections'] ?? []) as $si => $sec) {
            $out = $sec; $out['index'] = $si; $out['items'] = [];
            foreach ((array)($sec['items'] ?? []) as $ii => $it) {
                $key = $si . '.' . $ii;
                $a = $ans[$key] ?? null;
                $q = self::item($it);
                if (!$q) continue;
                $out['items'][] = $q + ['key' => $key, 'answer' => $a, 'label_text' => self::LABELS[$it['label']] ?? $it['label'],
                    'correct' => $done || $a !== null ? $q['correct_raw'] : null, 'explanation' => $done || $a !== null ? $q['explanation_raw'] : null];
            }
            foreach ($out['items'] as &$x) { unset($x['correct_raw'], $x['explanation_raw']); } unset($x);
            $out['book_correct'] = isset($ans['b' . $si]) ? (int)$ans['b' . $si] : null;
            $sections[] = $out;
        }
        return ['id' => (int)$t['id'], 'day' => $t['day'], 'kind' => $data['kind'] ?? 'teil', 'status' => $t['status'], 'session_id' => $t['session_id'] !== null ? (int)$t['session_id'] : null,
            'sections' => $sections, 'summary' => $res['summary'] ?? null, 'labels' => self::LABELS, 'note' => 'Schätzung, keine Garantie.'];
    }

    /** Eine Aufgabe aus der Quelle laden (ohne die Lösung vorab zu zeigen) */
    private static function item(array $it): ?array
    {
        if ($it['src'] === 'pt') {
            $r = Db::one('SELECT id, stem, options_json, correct, solution FROM d3_pt_tasks WHERE id = ?', [$it['id']]);
            if (!$r) return null;
            $opts = (array)json_decode((string)$r['options_json'], true);
            $letters = array_keys($opts) === range(0, count($opts) - 1) ? null : array_keys($opts);
            $ci = $letters ? array_search($r['correct'], $letters, true) : (ord(strtoupper((string)$r['correct'])) - 65);
            return ['src' => 'pt', 'id' => (int)$r['id'], 'stem' => $r['stem'], 'options' => array_values($opts), 'html' => true, 'correct_raw' => (int)$ci, 'explanation_raw' => $r['solution']];
        }
        $r = Db::one('SELECT id, stem, options_json, correct, explanation, page FROM d3_nw_questions WHERE id = ?', [$it['id']]);
        if (!$r) return null;
        return ['src' => 'q', 'id' => (int)$r['id'], 'stem' => $r['stem'], 'options' => (array)json_decode((string)$r['options_json'], true), 'html' => false, 'page' => $r['page'],
            'correct_raw' => (int)$r['correct'], 'explanation_raw' => $r['explanation']];
    }

    /** Antwort speichern: App-Aufgabe ($key = "Abschnitt.Aufgabe", option) oder Buch-Abschnitt ($key = "bN", correct = Zahl) */
    public static function answer(int $id, string $key, array $in): array
    {
        $t = Db::one("SELECT * FROM d3_nw_tests WHERE id = ? AND type = 'probe'", [$id]);
        if (!$t || $t['status'] !== 'offen') throw new InvalidArgumentException('Der Probetest ist schon abgeschlossen.');
        $data = (array)json_decode((string)$t['items_json'], true);
        $res = (array)json_decode((string)$t['result_json'], true);
        $ans = (array)($res['answers'] ?? []);
        if (preg_match('/^b(\d+)$/', $key, $m)) {
            $sec = $data['sections'][(int)$m[1]] ?? null;
            if (!$sec) throw new InvalidArgumentException('Abschnitt nicht gefunden.');
            $max = $sec['mode'] === 'buch' ? (int)$sec['tasks'] : (int)($sec['missing'] ?? 0);
            $n = (int)($in['correct'] ?? -1);
            if ($n < 0 || $n > $max) throw new InvalidArgumentException("Bitte eine Zahl von 0 bis $max eintragen.");
            $ans[$key] = $n;
        } elseif (preg_match('/^(\d+)\.(\d+)$/', $key, $m)) {
            $it = $data['sections'][(int)$m[1]]['items'][(int)$m[2]] ?? null;
            if (!$it) throw new InvalidArgumentException('Aufgabe nicht gefunden.');
            if (isset($ans[$key])) return self::get($id);
            $q = self::item($it);
            $opt = (int)($in['option'] ?? -1);
            $ans[$key] = ['option' => $opt, 'result' => $q && $opt === $q['correct_raw'] ? (!empty($in['unsure']) ? 'unsicher' : 'richtig') : 'falsch'];
            // Übungsfragen fließen in die Wiederholung ein (wie in den anderen Tests); Einstufungsaufgaben nicht
            if ($it['src'] === 'q' && class_exists('NwCards')) { try { NwCards::answer('q', (int)$it['id'], $ans[$key]['result'], 'probe', $id); } catch (Throwable $e) { app_log('Probetest Antwort: ' . $e->getMessage()); } }
        } else throw new InvalidArgumentException('Unbekannte Antwort.');
        $res['answers'] = $ans;
        Db::run('UPDATE d3_nw_tests SET result_json = ? WHERE id = ?', [json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
        return self::get($id);
    }

    /** Abschluss mit Auswertung (rein rechnerisch aus deinen Antworten) */
    public static function finish(int $id, ?int $usedMin = null): array
    {
        $t = Db::one("SELECT * FROM d3_nw_tests WHERE id = ? AND type = 'probe'", [$id]);
        if (!$t) throw new InvalidArgumentException('Probetest nicht gefunden.');
        if ($t['status'] === 'fertig') return self::get($id);
        $data = (array)json_decode((string)$t['items_json'], true);
        $res = (array)json_decode((string)$t['result_json'], true);
        $summary = self::evaluate($data, (array)($res['answers'] ?? []));
        $res['summary'] = $summary;
        Db::run("UPDATE d3_nw_tests SET status = 'fertig', result_json = ? WHERE id = ?", [json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
        if ($t['session_id']) { try { TmsPlan::complete((int)$t['session_id'], ['used_min' => $usedMin ?? 0, 'probe' => $summary]); } catch (Throwable $e) { app_log('Probetest abschließen: ' . $e->getMessage()); } }
        return self::get($id);
    }

    /** Auswertung (rein, testbar): Quote je Untertest, Quelle der Aufgaben, Hochrechnung auf 156 Punkte */
    public static function evaluate(array $data, array $ans): array
    {
        $subs = []; $byLabel = [];
        foreach ((array)($data['sections'] ?? []) as $si => $sec) {
            $right = 0; $asked = 0;
            foreach ((array)($sec['items'] ?? []) as $ii => $it) {
                $a = $ans[$si . '.' . $ii] ?? null;
                $asked++;
                $ok = $a !== null && in_array($a['result'] ?? '', ['richtig', 'unsicher'], true);
                if ($ok) $right++;
                $byLabel[$it['label']]['n'] = ($byLabel[$it['label']]['n'] ?? 0) + 1;
                $byLabel[$it['label']]['r'] = ($byLabel[$it['label']]['r'] ?? 0) + (int)$ok;
            }
            $book = $ans['b' . $si] ?? null;
            if ($sec['mode'] === 'buch') { $asked = (int)$sec['tasks']; $right = $book !== null ? (int)$book : 0; $byLabel['nachbau']['n'] = ($byLabel['nachbau']['n'] ?? 0) + $asked; $byLabel['nachbau']['r'] = ($byLabel['nachbau']['r'] ?? 0) + $right; }
            elseif (!empty($sec['missing']) && $book !== null) { $asked += (int)$sec['missing']; $right += (int)$book; $byLabel['nachbau']['n'] = ($byLabel['nachbau']['n'] ?? 0) + (int)$sec['missing']; $byLabel['nachbau']['r'] = ($byLabel['nachbau']['r'] ?? 0) + (int)$book; }
            $entered = $sec['mode'] === 'buch' ? $book !== null : true;
            $subs[] = ['subtest' => $sec['subtest'], 'name' => $sec['name'], 'tasks' => $asked, 'right' => $right, 'pct' => $asked > 0 ? (int)round(100 * $right / $asked) : null, 'entered' => $entered];
        }
        $known = array_filter($subs, fn($x) => $x['entered'] && $x['pct'] !== null);
        $pts = 0.0; $real = 0;
        foreach ($known as $x) { $pts += Tms::SUBTESTS[$x['subtest']][2] * $x['pct'] / 100; $real += Tms::SUBTESTS[$x['subtest']][2]; }
        $kiN = $byLabel['ki']['n'] ?? 0; $allN = array_sum(array_map(fn($x) => $x['n'], $byLabel));
        $goal = Tms::profile();
        $pct = $real > 0 ? (int)round(100 * $pts / $real) : null;
        return ['subtests' => $subs, 'labels' => $byLabel, 'pct' => $pct, 'points' => $real > 0 ? (int)round($pts) : null, 'of' => $real, 'full' => $real === Tms::TOTAL_TASKS,
            'target_pct' => (int)$goal['target_pct'], 'reached' => $pct !== null ? $pct >= (int)$goal['target_pct'] : null, 'ki_share' => $allN ? (int)round(100 * $kiN / $allN) : 0,
            'weakest' => $known ? array_values(array_slice((function ($k) { usort($k, fn($a, $b) => $a['pct'] <=> $b['pct']); return $k; })(array_values($known)), 0, 2)) : [],
            'note' => 'Schätzung, keine Garantie. ' . ($kiN ? "$kiN von $allN Aufgaben sind KI-Übungsfragen aus deinen Buchseiten – sie sind nicht geprüft wie echte Testaufgaben. " : '') . 'Ein Prozentrang lässt sich ohne offizielle Normtabelle nicht berechnen.'];
    }
}
