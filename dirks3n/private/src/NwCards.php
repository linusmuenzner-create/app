<?php
declare(strict_types=1);

/**
 * Update 11 (g/h): Karten und Übungsfragen der Lernphase, Wiederholung nach Relevanz, Lernziel-Checkliste, Wissenskarte.
 *
 * Wiederholungs-Abstände (Tage) je Relevanz – Stufe 1 bis 6:
 *   Relevanz 3 (hoch):    1, 2, 4, 7, 12, 21
 *   Relevanz 2 (mittel):  1, 3, 6, 11, 19, 32
 *   Relevanz 1 (niedrig): 2, 4, 9, 16, 28, 45
 * Freie Tage zählen nicht: Fälligkeiten rutschen auf den nächsten Lerntag, Überfälligkeit wächst an freien Tagen nicht.
 * Priorität = (überfällige Lerntage + 1) × Relevanzgewicht (3:2:1) × Schwäche + Bonus für noch nicht bestandene Lernziele.
 * Relevanz 1 behält einen Mindestanteil, damit nichts ganz vergessen wird.
 */
final class NwCards
{
    /** Update 13 (B7): feste Abstände 1, 3, 7, 14, 30 Tage für alle Relevanzstufen (Relevanz wirkt über die Priorität), nie nach der Prüfung */
    public const INTERVALS = [3 => [1, 3, 7, 14, 30], 2 => [1, 3, 7, 14, 30], 1 => [1, 3, 7, 14, 30]];
    public const REL_WEIGHT = [3 => 3, 2 => 2, 1 => 1];
    public const GOAL_BONUS = 2.0;
    public const R1_MIN_SHARE = 0.15;
    public const AMPEL_GREEN = 85, AMPEL_YELLOW = 60;
    /** Antwortmöglichkeiten je Übungsfrage (für die Ratekorrektur) */
    public const MC_OPTIONS = 5;
    public const MC_LABEL = 'Übungsfrage (KI, aus Buchseite)';

    // ------------------------------------------------------------------ Anlegen

    public static function hash(string $front): string
    {
        return sha1(NwImport::norm($front));
    }

    /** Karte anlegen. Rückgabe: true | 'dup' | false (ungültig) */
    public static function add(int $unitId, array $c)
    {
        $front = trim((string)($c['front'] ?? '')); $back = trim((string)($c['back'] ?? ''));
        if (mb_strlen($front) < 3 || $back === '') return false;
        $h = self::hash($front);
        if (Db::value('SELECT id FROM d3_nw_cards WHERE unit_id = ? AND hash = ?', [$unitId, $h])) return 'dup';
        // auch gleiche Rückseite + sehr ähnliche Vorderseite gilt als doppelt
        foreach (Db::all("SELECT front, back FROM d3_nw_cards WHERE unit_id = ? AND status <> 'geloescht'", [$unitId]) as $o) {
            if (NwImport::norm($o['back']) === NwImport::norm($back) && similar_text(NwImport::norm($o['front']), NwImport::norm($front), $pct) && $pct > 85) return 'dup';
        }
        $type = in_array($c['ctype'] ?? '', NwAnalysis::CARD_TYPES, true) ? $c['ctype'] : 'frage';
        Db::run('INSERT INTO d3_nw_cards (unit_id, goal_id, item_id, ctype, front, back, source, page, relevance, difficulty, hash, due) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [
            $unitId, $c['goal_id'] ?? null, $c['item_id'] ?? null, $type, mb_substr(($type === 'nachbau' && !str_starts_with($front, 'NACHBAU') ? 'NACHBAU: ' : '') . $front, 0, 1000), mb_substr($back, 0, 2000),
            mb_substr((string)($c['source'] ?? ''), 0, 1000), isset($c['page']) && is_numeric($c['page']) ? (int)$c['page'] : null, $c['relevance'] ?? null,
            max(1, min(3, (int)($c['difficulty'] ?? 2))), $h, today()]);
        return true;
    }

    /** Übungsfrage: genau 5 verschiedene Antworten, genau eine richtig (Index 0–4). Erst nach der zweiten Prüfung aktiv. */
    public static function validQuestion(array $q): ?string
    {
        $opts = array_values(array_map(fn($o) => trim((string)$o), (array)($q['options'] ?? [])));
        if (mb_strlen(trim((string)($q['stem'] ?? ''))) < 5) return 'Frage fehlt';
        if (count($opts) !== 5) return 'nicht genau 5 Antworten';
        if (in_array('', $opts, true)) return 'leere Antwort';
        if (count(array_unique(array_map([NwImport::class, 'norm'], $opts))) !== 5) return 'doppelte Antworten';
        $c = $q['correct'] ?? -1;
        if (!is_int($c) || $c < 0 || $c > 4) return 'keine eindeutig richtige Antwort';
        return null;
    }

    public static function addQuestion(int $unitId, array $q)
    {
        if ($err = self::validQuestion($q)) return $err;
        $h = self::hash((string)$q['stem']);
        if (Db::value('SELECT id FROM d3_nw_questions WHERE unit_id = ? AND hash = ?', [$unitId, $h])) return 'dup';
        Db::run("INSERT INTO d3_nw_questions (unit_id, goal_id, stem, options_json, correct, explanation, source, page, relevance, hash, checked, status) VALUES (?,?,?,?,?,?,?,?,?,?, 'offen', 'pausiert')", [
            $unitId, $q['goal_id'] ?? null, mb_substr(trim((string)$q['stem']), 0, 1000), json_encode(array_values(array_map('trim', $q['options'])), JSON_UNESCAPED_UNICODE), (int)$q['correct'],
            mb_substr((string)($q['explanation'] ?? ''), 0, 1500), mb_substr((string)($q['source'] ?? ''), 0, 1000), $q['page'] ?? null, $q['relevance'] ?? null, $h]);
        return true;
    }

    // ------------------------------------------------------------------ Bearbeiten, Löschen, Melden

    public static function card(int $id): array
    {
        $c = Db::one('SELECT c.*, g.text goal_text, g.operator goal_operator, u.title unit_title FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE c.id = ?', [$id]);
        if (!$c) throw new InvalidArgumentException('Karte nicht gefunden.');
        return self::present($c);
    }

    private static function present(array $c): array
    {
        $rel = $c['relevance'] !== null ? (int)$c['relevance'] : 2;
        return ['id' => (int)$c['id'], 'unit_id' => (int)$c['unit_id'], 'goal_id' => $c['goal_id'] !== null ? (int)$c['goal_id'] : null, 'goal' => $c['goal_text'] ?? null, 'operator' => $c['goal_operator'] ?? null,
            'unit' => $c['unit_title'] ?? null, 'type' => $c['ctype'], 'front' => $c['front'], 'back' => $c['back'], 'source' => $c['source'], 'page' => $c['page'] !== null ? (int)$c['page'] : null,
            'relevance' => $rel, 'difficulty' => (int)$c['difficulty'], 'status' => $c['status'], 'note' => $c['report_note'], 'stage' => (int)$c['sr_stage'], 'due' => $c['due'],
            'lapses' => (int)$c['lapses'], 'unsure' => (int)$c['unsure'], 'last' => $c['last_result'], 'edited' => (bool)$c['edited']];
    }

    /** Von dir bearbeitet = von dir geprüft: eine gemeldete Karte wird wieder aktiv */
    public static function save(int $id, array $in): array
    {
        $c = self::card($id);
        $front = trim((string)($in['front'] ?? $c['front'])); $back = trim((string)($in['back'] ?? $c['back']));
        if (mb_strlen($front) < 3 || $back === '') throw new InvalidArgumentException('Vorder- und Rückseite dürfen nicht leer sein.');
        Db::run("UPDATE d3_nw_cards SET front = ?, back = ?, hash = ?, edited = 1, status = IF(status = 'gemeldet', 'aktiv', status), report_note = '', difficulty = ? WHERE id = ?", [mb_substr($front, 0, 1000), mb_substr($back, 0, 2000), self::hash($front . '#' . $id), max(1, min(3, (int)($in['difficulty'] ?? $c['difficulty']))), $id]);
        return self::card($id);
    }

    public static function delete(int $id): void
    {
        Db::run("UPDATE d3_nw_cards SET status = 'geloescht' WHERE id = ?", [$id]);
    }

    /** Melden: Karte pausiert, bis sie erneut geprüft (oder von dir freigegeben) ist */
    public static function report(string $kind, int $id, string $note): void
    {
        $t = $kind === 'q' ? 'd3_nw_questions' : 'd3_nw_cards';
        Db::run("UPDATE $t SET status = 'gemeldet', report_note = ? WHERE id = ?", [mb_substr(trim($note) ?: 'von dir gemeldet', 0, 490), $id]);
    }

    public static function release(string $kind, int $id): void
    {
        if ($kind === 'q') {
            $q = Db::one('SELECT checked FROM d3_nw_questions WHERE id = ?', [$id]);
            if (!$q || $q['checked'] !== 'ok') throw new InvalidArgumentException('Übungsfragen werden erst nach bestandener zweiter Prüfung freigegeben („Neu prüfen“).');
            Db::run("UPDATE d3_nw_questions SET status = 'aktiv', report_note = '' WHERE id = ?", [$id]);
            return;
        }
        Db::run("UPDATE d3_nw_cards SET status = 'aktiv', report_note = '' WHERE id = ?", [$id]);
    }

    /** Gemeldete Karte/Frage erneut prüfen lassen (Flash, nur Text gegen den Quellsatz) */
    public static function recheck(string $kind, int $id): array
    {
        if ($kind === 'q') {
            $q = Db::one('SELECT * FROM d3_nw_questions WHERE id = ?', [$id]);
            if (!$q) throw new InvalidArgumentException('Frage nicht gefunden.');
            $opts = (array)json_decode((string)$q['options_json'], true);
            $text = "Frage: {$q['stem']}\n" . implode("\n", array_map(fn($k, $v) => "($k) $v", array_keys($opts), $opts)) . "\nQuellsatz aus dem Buch (S. {$q['page']}): {$q['source']}";
        } else {
            $c = self::card($id);
            $text = "Karte vorne: {$c['front']}\nKarte hinten: {$c['back']}\nQuellsatz aus dem Buch (S. {$c['page']}): {$c['source']}";
        }
        $system = 'Du prüfst eine Lernkarte oder Übungsfrage streng gegen den Quellsatz aus dem Lehrbuch. Urteil ok, falsch oder unsicher, kurzer Grund. Bei einer Frage: Index (0 bis 4) der einzig richtigen Antwort. Keine Emojis.';
        $schema = ['type' => 'object', 'properties' => ['urteil' => ['type' => 'string', 'enum' => ['ok', 'falsch', 'unsicher']], 'grund' => ['type' => 'string'], 'richtige_antwort' => ['type' => ['integer', 'null']]], 'required' => ['urteil', 'grund']];
        $r = Gemini::structured('nw_verify', $system, [['type' => 'text', 'text' => $text]], $schema, 800);
        if (!$r['ok']) throw new RuntimeException($r['error'] ?? 'Gemini nicht erreichbar');
        $v = $r['data'];
        if ($kind === 'q') {
            $ok = ($v['urteil'] ?? '') === 'ok' && isset($v['richtige_antwort']) && (int)$v['richtige_antwort'] === (int)$q['correct'];
            Db::run('UPDATE d3_nw_questions SET checked = ?, status = ?, report_note = ? WHERE id = ?', [$ok ? 'ok' : 'falsch', $ok ? 'aktiv' : 'gemeldet', $ok ? '' : 'Erneute Prüfung: ' . mb_substr((string)$v['grund'], 0, 400), $id]);
        } else {
            $ok = ($v['urteil'] ?? '') === 'ok';
            Db::run('UPDATE d3_nw_cards SET status = ?, report_note = ? WHERE id = ?', [$ok ? 'aktiv' : 'gemeldet', $ok ? '' : 'Erneute Prüfung: ' . mb_substr((string)$v['grund'], 0, 400), $id]);
        }
        return ['ok' => $ok, 'reason' => (string)($v['grund'] ?? '')];
    }

    // ------------------------------------------------------------------ Wiederholung

    /** Lerntag + n Lerntage später (freie Tage überspringen) */
    public static function addLearnDays(string $day, int $n): string
    {
        $d = new DateTimeImmutable($day);
        $d = $d->modify('+' . max(0, $n) . ' days');
        $guard = 0;
        while (NwPlan::isFree($d->format('Y-m-d')) && $guard++ < 30) $d = $d->modify('+1 day');
        return $d->format('Y-m-d');
    }

    /** Überfällige Tage ohne freie Tage */
    public static function overdueDays(?string $due, ?string $today = null): int
    {
        $today ??= today();
        if ($due === null || $due >= $today) return 0;
        $n = 0;
        for ($d = (new DateTimeImmutable($due))->modify('+1 day'); $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) if (!NwPlan::isFree($d->format('Y-m-d'))) $n++;
        return $n;
    }

    /** Neuer Stand nach einer Antwort (reine Rechnung) */
    public static function schedule(array $c, string $result, ?string $today = null): array
    {
        $today ??= today();
        $rel = isset($c['relevance']) && isset(self::INTERVALS[(int)$c['relevance']]) ? (int)$c['relevance'] : 2;
        $iv = self::INTERVALS[$rel];
        $stage = (int)($c['sr_stage'] ?? $c['stage'] ?? 0);
        if ($result === 'richtig') {
            $stage = min(count($iv), $stage + 1);
            $due = self::addLearnDays($today, $iv[$stage - 1]);
        } elseif ($result === 'unsicher') {
            // richtig, aber geraten/unsicher: verlängert NICHT – Stufe und Abstand bleiben wie bisher
            $due = self::addLearnDays($today, $iv[max(0, $stage - 1)]);
        } else {
            $stage = 0;
            $due = self::addLearnDays($today, 1);
        }
        // nie über den Tag vor der Prüfung hinaus (Standard 7.5.2027): so kommt jede Karte vor dem TMS noch einmal dran
        $cap = (new DateTimeImmutable((string)(NwPlan::settings()['exam'] ?? '2027-05-08')))->modify('-1 day')->format('Y-m-d');
        if ($due > $cap && $today < $cap) $due = $cap;
        return ['sr_stage' => $stage, 'due' => $due];
    }

    public static function weakness(array $c): float
    {
        return 1.0 + 0.5 * (int)$c['lapses'] + 0.25 * (int)$c['unsure'] + (($c['last_result'] ?? $c['last'] ?? null) === 'falsch' ? 1.0 : 0.0);
    }

    public static function priority(array $c, ?string $today = null): float
    {
        $rel = isset($c['relevance']) && $c['relevance'] !== null ? (int)$c['relevance'] : 2;
        $p = (self::overdueDays($c['due'] ?? null, $today) + 1) * (self::REL_WEIGHT[$rel] ?? 2) * self::weakness($c);
        if (!empty($c['goal_open'])) $p += self::GOAL_BONUS;
        return round($p, 3);
    }

    /** Fällige Karten nach Priorität, Relevanz 1 behält einen Mindestanteil */
    public static function due(int $limit = 20, array $filter = [], ?string $today = null): array
    {
        $today ??= today();
        $where = ["c.status = 'aktiv'", 'c.due <= ?']; $args = [$today];
        if (!empty($filter['subject_id'])) { $where[] = 'u.subject_id = ?'; $args[] = (int)$filter['subject_id']; }
        if (!empty($filter['relevance'])) { $where[] = 'COALESCE(c.relevance, 2) = ?'; $args[] = (int)$filter['relevance']; }
        if (!empty($filter['unit_id'])) { $where[] = 'c.unit_id = ?'; $args[] = (int)$filter['unit_id']; }
        if (!empty($filter['exclude'])) { $where[] = 'c.id NOT IN (' . implode(',', array_map('intval', $filter['exclude'])) . ')'; }
        $rows = Db::all('SELECT c.*, u.title unit_title, g.text goal_text, g.operator goal_operator, (c.goal_id IS NOT NULL AND g.passed_at IS NULL) goal_open
            FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE ' . implode(' AND ', $where), $args);
        return self::pick($rows, $limit, $today);
    }

    /** Auswahl nach Priorität mit Mindestanteil Relevanz 1 (rein, testbar) */
    public static function pick(array $rows, int $limit, ?string $today = null): array
    {
        foreach ($rows as &$r) $r['prio'] = self::priority($r, $today);
        unset($r);
        usort($rows, fn($a, $b) => $b['prio'] <=> $a['prio'] ?: (int)$a['id'] <=> (int)$b['id']);
        $r1 = array_values(array_filter($rows, fn($r) => (int)($r['relevance'] ?? 2) === 1));
        $minR1 = $r1 ? min(count($r1), (int)ceil($limit * self::R1_MIN_SHARE)) : 0;
        $out = array_slice($rows, 0, $limit);
        $have = count(array_filter($out, fn($r) => (int)($r['relevance'] ?? 2) === 1));
        if ($have < $minR1) {
            $ids = array_column($out, 'id');
            $add = array_slice(array_values(array_filter($r1, fn($r) => !in_array($r['id'], $ids, true))), 0, $minR1 - $have);
            $out = array_merge(array_slice($out, 0, max(0, count($out) - count($add))), $add);
        }
        return array_map(fn($r) => self::present($r) + ['prio' => $r['prio']], $out);
    }

    /** Eine Antwort: Wiederholungsstand, Lernziel-Checkliste, Unterkapitel-Status */
    public static function answer(string $kind, int $id, string $result, string $context = 'wdh', ?int $testId = null): array
    {
        if (!in_array($result, ['richtig', 'unsicher', 'falsch'], true)) throw new InvalidArgumentException('Ergebnis: richtig, unsicher oder falsch.');
        $row = $kind === 'q' ? Db::one('SELECT id, unit_id, goal_id FROM d3_nw_questions WHERE id = ?', [$id]) : Db::one('SELECT * FROM d3_nw_cards WHERE id = ?', [$id]);
        if (!$row) throw new InvalidArgumentException('Nicht gefunden.');
        Db::run('INSERT INTO d3_nw_answers (kind, ref_id, unit_id, goal_id, result, context, test_id, day) VALUES (?,?,?,?,?,?,?,?)', [$kind === 'q' ? 'q' : 'c', $id, $row['unit_id'], $row['goal_id'], $result, $context, $testId, today()]);
        if ($context === 'blitz') return ['ok' => true, 'due' => null];   // Blitz-Runde: zählt in der Statistik, ändert den Wiederholungsplan nicht
        if ($kind === 'q' && Migrate::hasColumn('d3_nw_questions', 'sr_stage')) {   // Update 13: Übungsfragen bekommen denselben Wiederholungsplan
            $qr = Db::one('SELECT relevance, sr_stage FROM d3_nw_questions WHERE id = ?', [$id]);
            $n = self::schedule($qr, $result);
            Db::run('UPDATE d3_nw_questions SET sr_stage = ?, due = ?, reps = reps + 1, lapses = lapses + ?, last_result = ?, last_at = NOW() WHERE id = ?', [$n['sr_stage'], $n['due'], $result === 'falsch' ? 1 : 0, $result, $id]);
        }
        if ($kind !== 'q') {
            $n = self::schedule($row, $result);
            Db::run('UPDATE d3_nw_cards SET sr_stage = ?, due = ?, reps = reps + 1, lapses = lapses + ?, unsure = unsure + ?, last_result = ?, last_at = NOW() WHERE id = ?',
                [$n['sr_stage'], $n['due'], $result === 'falsch' ? 1 : 0, $result === 'unsicher' ? 1 : 0, $result, $id]);
        }
        if ($row['goal_id'] && in_array($result, ['richtig', 'unsicher'], true)) {
            Db::run('UPDATE d3_nw_goals SET passed_at = COALESCE(passed_at, NOW()) WHERE id = ?', [$row['goal_id']]);
            self::refreshUnit((int)$row['unit_id']);
        }
        return ['ok' => true, 'due' => $n['due'] ?? null];
    }

    /** Ein Unterkapitel ist erst „gelernt“, wenn alle Seiten gelesen sind UND jedes Lernziel eine bestandene Abfrage hat */
    public static function refreshUnit(int $unitId): string
    {
        $u = Db::one('SELECT page_to, pages_done_to, status FROM d3_nw_units WHERE id = ?', [$unitId]);
        if (!$u) return '';
        $read = $u['pages_done_to'] !== null && (int)$u['pages_done_to'] >= (int)$u['page_to'];
        $goals = (int)Db::value('SELECT COUNT(*) FROM d3_nw_goals WHERE unit_id = ?', [$unitId]);
        $open = (int)Db::value('SELECT COUNT(*) FROM d3_nw_goals WHERE unit_id = ? AND passed_at IS NULL', [$unitId]);
        $status = $read && ($goals === 0 || $open === 0) ? 'gelernt' : ($u['pages_done_to'] !== null ? 'teil' : 'offen');
        if ($status !== $u['status']) Db::run('UPDATE d3_nw_units SET status = ?, learned_at = IF(? = \'gelernt\', COALESCE(learned_at, NOW()), learned_at) WHERE id = ?', [$status, $status, $unitId]);
        return $status;
    }

    // ------------------------------------------------------------------ Übersichten

    public static function goalsOf(int $unitId): array
    {
        return array_map(fn($g) => ['id' => (int)$g['id'], 'nr' => (int)$g['nr'], 'text' => $g['text'], 'operator' => $g['operator'], 'page' => $g['page'] !== null ? (int)$g['page'] : null,
            'passed' => $g['passed_at'] !== null, 'cards' => (int)$g['cards'], 'questions' => (int)$g['questions']],
            Db::all("SELECT g.*, (SELECT COUNT(*) FROM d3_nw_cards c WHERE c.goal_id = g.id AND c.status <> 'geloescht') cards,
                (SELECT COUNT(*) FROM d3_nw_questions q WHERE q.goal_id = g.id AND q.status = 'aktiv') questions FROM d3_nw_goals g WHERE g.unit_id = ? ORDER BY g.nr", [$unitId]));
    }

    public static function unitDetail(int $unitId): array
    {
        $u = NwPlan::unit($unitId);
        if (!$u) throw new InvalidArgumentException('Unterkapitel nicht gefunden.');
        $up = Db::one("SELECT id FROM d3_nw_uploads WHERE units_json = ? ORDER BY status IN ('analyse','fertig','fehler','bereit') DESC, id DESC LIMIT 1", [json_encode([$unitId])]);
        $cards = array_map(fn($c) => self::present($c), Db::all("SELECT c.*, g.text goal_text, g.operator goal_operator FROM d3_nw_cards c LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE c.unit_id = ? AND c.status <> 'geloescht' ORDER BY c.goal_id IS NULL, c.goal_id, c.id", [$unitId]));
        $qs = array_map(fn($q) => ['id' => (int)$q['id'], 'goal_id' => $q['goal_id'] !== null ? (int)$q['goal_id'] : null, 'stem' => $q['stem'], 'options' => json_decode((string)$q['options_json'], true), 'correct' => (int)$q['correct'],
            'explanation' => $q['explanation'], 'checked' => $q['checked'], 'status' => $q['status'], 'note' => $q['report_note'], 'page' => $q['page'], 'label' => self::MC_LABEL],
            Db::all("SELECT * FROM d3_nw_questions WHERE unit_id = ? AND status <> 'geloescht' ORDER BY id", [$unitId]));
        $relmap = (array)Settings::get('nw_relmap', []);
        $row = Db::one('SELECT coverage, analysed_at FROM d3_nw_units WHERE id = ?', [$unitId]);
        return ['unit' => $u, 'goals' => self::goalsOf($unitId), 'cards' => $cards, 'questions' => $qs, 'coverage' => $row['coverage'] !== null ? (int)$row['coverage'] : null,
            'analysed_at' => $row['analysed_at'], 'upload' => $up ? NwUpload::get((int)$up['id']) : null, 'analysis' => $up ? NwAnalysis::status((int)$up['id']) : null,
            'items' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_items WHERE unit_id = ? AND verdict <> 'falsch'", [$unitId]),
            'relmap' => ['answered' => !empty($relmap['answered']), 'last' => $relmap['last'] ?? null], 'mc_label' => self::MC_LABEL];
    }

    /**
     * Quote mit Ratekorrektur: richtig = 1, „richtig, aber unsicher“ = 0,5 (wird getrennt gezeigt), falsch = 0.
     * Falsche Antworten in Multiple-Choice-Fragen (5 Optionen) zählen −1/4, damit Raten sich nicht lohnt: (R − F/(k−1)) / n.
     * $answers: Liste von Ergebnissen oder von ['result' => …, 'kind' => 'q'|'c'].
     */
    public static function score(array $answers): array
    {
        $n = count($answers); $r = 0; $u = 0; $f = 0; $fMc = 0;
        foreach ($answers as $a) {
            $res = is_array($a) ? (string)$a['result'] : (string)$a;
            if ($res === 'richtig') $r++; elseif ($res === 'unsicher') $u++; else { $f++; if (is_array($a) && ($a['kind'] ?? '') === 'q') $fMc++; }
        }
        $pct = $n ? (int)round(100 * max(0.0, $r + 0.5 * $u - $fMc / (self::MC_OPTIONS - 1)) / $n) : null;
        return ['n' => $n, 'richtig' => $r, 'unsicher' => $u, 'falsch' => $f, 'mc_falsch' => $fMc, 'pct' => $pct, 'ampel' => self::ampel($pct)];
    }

    public static function ampel(?int $pct): string
    {
        return $pct === null ? 'grau' : ($pct >= self::AMPEL_GREEN ? 'gruen' : ($pct >= self::AMPEL_YELLOW ? 'gelb' : 'rot'));
    }

    /**
     * Wissenslandkarte je Fach → Kapitel → Unterkapitel → Lernziel: ratekorrigierte Quote (letzte 12 Antworten je Unterkapitel, 6 je Lernziel),
     * Trend gegenüber der Vorwoche, Ampel 85/60, „richtig, aber unsicher“ getrennt, Reparatur-Liste mit Seiten.
     */
    public static function knowledgeMap(?string $today = null): array
    {
        $today ??= today();
        $w1 = (new DateTimeImmutable($today))->modify('-7 days')->format('Y-m-d');
        $w2 = (new DateTimeImmutable($today))->modify('-14 days')->format('Y-m-d');
        $units = []; $chapters = []; $subjects = [];
        foreach (NwPlan::units() as $u) {
            $ans = Db::all('SELECT result, kind, day FROM d3_nw_answers WHERE unit_id = ? ORDER BY id DESC LIMIT 12', [$u['id']]);
            if (!$ans && $u['status'] === 'offen') continue;
            $all = Db::all('SELECT result, kind, day FROM d3_nw_answers WHERE unit_id = ? AND day > ? ORDER BY id DESC', [$u['id'], $w2]);
            $now = self::score(array_values(array_filter($all, fn($a) => $a['day'] > $w1)));
            $prev = self::score(array_values(array_filter($all, fn($a) => $a['day'] <= $w1)));
            $goals = [];
            foreach (Db::all('SELECT id, nr, text, page FROM d3_nw_goals WHERE unit_id = ? ORDER BY nr', [$u['id']]) as $g) {
                $ga = Db::all('SELECT result, kind FROM d3_nw_answers WHERE goal_id = ? ORDER BY id DESC LIMIT 6', [$g['id']]);
                $goals[] = ['id' => (int)$g['id'], 'nr' => (int)$g['nr'], 'text' => $g['text'], 'page' => $g['page'] !== null ? (int)$g['page'] : null] + self::score($ga);
            }
            $sc = self::score($ans);
            $row = ['id' => $u['id'], 'code' => $u['code'], 'title' => $u['title'], 'subject' => $u['subject'], 'subject_id' => $u['subject_id'], 'chapter' => $u['chapter_nr'], 'chapter_title' => $u['chapter_title'],
                'relevance' => $u['relevance'], 'status' => $u['status'], 'page_from' => $u['page_from'], 'page_to' => $u['page_to'],
                'trend' => $now['pct'] !== null && $prev['pct'] !== null ? $now['pct'] - $prev['pct'] : null, 'goals' => $goals] + $sc;
            $units[] = $row;
            $ck = $u['subject_id'] . ':' . $u['chapter_nr'];
            $chapters[$ck]['answers'] = array_merge($chapters[$ck]['answers'] ?? [], $ans);
            $chapters[$ck] += ['subject' => $u['subject'], 'nr' => $u['chapter_nr'], 'title' => $u['chapter_title']];
            $subjects[$u['subject']] = array_merge($subjects[$u['subject']] ?? [], $ans);
        }
        $chOut = [];
        foreach ($chapters as $c) $chOut[] = ['subject' => $c['subject'], 'nr' => $c['nr'], 'title' => $c['title']] + self::score($c['answers']);
        $subOut = [];
        foreach ($subjects as $name => $a) $subOut[] = ['name' => $name] + self::score($a);
        // Reparatur: rote Unterkapitel und alle roten/gelben Lernziele mit Seite
        $repair = array_values(array_filter($units, fn($u) => $u['ampel'] === 'rot' || array_filter($u['goals'], fn($g) => in_array($g['ampel'], ['rot', 'gelb'], true))));
        foreach ($repair as &$r) $r['weak_goals'] = array_values(array_filter($r['goals'], fn($g) => in_array($g['ampel'], ['rot', 'gelb'], true)));
        unset($r);
        usort($repair, fn($a, $b) => ($a['ampel'] === 'rot' ? 0 : 1) <=> ($b['ampel'] === 'rot' ? 0 : 1) ?: ($b['relevance'] ?? 2) <=> ($a['relevance'] ?? 2) ?: ($a['pct'] ?? 0) <=> ($b['pct'] ?? 0));
        $c = ['gruen' => 0, 'gelb' => 0, 'rot' => 0, 'grau' => 0];
        foreach ($units as $u) $c[$u['ampel']]++;
        return ['units' => $units, 'chapters' => $chOut, 'subjects' => $subOut, 'counts' => $c, 'repair' => $repair, 'unsure_total' => array_sum(array_column($units, 'unsicher')),
            'thresholds' => [self::AMPEL_GREEN, self::AMPEL_YELLOW], 'learned' => count(array_filter($units, fn($u) => in_array($u['status'], ['teil', 'gelernt'], true)))];
    }

    public static function counts(): array
    {
        return ['cards' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE status = 'aktiv'"), 'due' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE status = 'aktiv' AND due <= ?", [today()]),
            'reported' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE status = 'gemeldet'") + (int)Db::value("SELECT COUNT(*) FROM d3_nw_questions WHERE status = 'gemeldet'"),
            'questions' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_questions WHERE status = 'aktiv'")];
    }

    public static function list(array $f): array
    {
        $where = ["c.status <> 'geloescht'"]; $args = [];
        if (!empty($f['status'])) { $where[] = 'c.status = ?'; $args[] = (string)$f['status']; }
        if (!empty($f['subject_id'])) { $where[] = 'u.subject_id = ?'; $args[] = (int)$f['subject_id']; }
        if (!empty($f['relevance'])) { $where[] = 'COALESCE(c.relevance, 2) = ?'; $args[] = (int)$f['relevance']; }
        $rows = Db::all('SELECT c.*, u.title unit_title, g.text goal_text, g.operator goal_operator FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE ' . implode(' AND ', $where) . ' ORDER BY c.due, c.id LIMIT 300', $args);
        $q = Db::all("SELECT q.*, u.title unit_title FROM d3_nw_questions q JOIN d3_nw_units u ON u.id = q.unit_id WHERE q.status = 'gemeldet' ORDER BY q.id LIMIT 100");
        return ['cards' => array_map(fn($c) => self::present($c), $rows), 'reported_questions' => array_map(fn($r) => ['id' => (int)$r['id'], 'stem' => $r['stem'], 'unit' => $r['unit_title'], 'note' => $r['report_note']], $q), 'counts' => self::counts()];
    }
}
