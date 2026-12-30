<?php
declare(strict_types=1);

/**
 * Update 13, Teil B – neuer Lern-Tab (Heute, Plan, Karten, Tests, Wissen).
 * Baut auf den Daten von Update 11 auf (d3_nw_*); nichts wird gelöscht oder umbenannt.
 *  - Stufen je Einheit: gelesen → geübt (Karten gesehen + Check ≥ 70 %) → gesichert (Wiederholung nach Plan bestanden)
 *  - Fortschritt bis zum Ziel wird nach „gesichert“ gerechnet, damit „fertig“ ehrlich ist
 *  - Zielnähe erst ab 100 beantworteten Fragen, immer als Schätzung mit Spanne
 */
final class Lern
{
    public const CHECK_PASS = 70;
    public const CHECK_N = [5, 8];
    public const ZIEL_MIN_ANSWERS = 100;
    public const SAFE_STAGE = 3;   // Karte hat die 7-Tage-Wiederholung bestanden
    public const MODES = ['flip' => 'Karteikarten', 'lernen' => 'Lernen', 'schreiben' => 'Schreiben', 'match' => 'Zuordnen', 'test' => 'Test', 'blitz' => 'Blitz', 'formel' => 'Formeln'];

    // ------------------------------------------------------------------ Stufen

    /** Stufe einer Einheit aus den Daten (rein lesend) */
    public static function stage(array $u, array $cardStats, array $checkPct): string
    {
        $read = $u['status'] === 'gelernt' || ($u['pages_done_to'] !== null && (int)$u['pages_done_to'] >= (int)$u['page_to']);
        if (!$read) return '';
        $cs = $cardStats[$u['id']] ?? ['n' => 0, 'seen' => 0, 'safe' => 0];
        $pct = $checkPct[$u['id']] ?? null;
        $practiced = ($cs['n'] === 0 || $cs['seen'] >= $cs['n']) && $pct !== null && $pct >= (int)(Settings::get('lern_check_pass', self::CHECK_PASS));
        if (!$practiced) return 'gelesen';
        return $cs['n'] > 0 && $cs['safe'] >= $cs['n'] ? 'gesichert' : 'geuebt';
    }

    /** Alle Stufen berechnen und speichern; Rückgabe [unit_id => stufe] */
    public static function refreshStages(): array
    {
        $cards = [];
        foreach (Db::all("SELECT unit_id, COUNT(*) n, SUM(reps > 0) seen, SUM(sr_stage >= ?) safe FROM d3_nw_cards WHERE status = 'aktiv' GROUP BY unit_id", [self::SAFE_STAGE]) as $r)
            $cards[(int)$r['unit_id']] = ['n' => (int)$r['n'], 'seen' => (int)$r['seen'], 'safe' => (int)$r['safe']];
        $check = [];
        foreach (Db::all("SELECT unit_id, result_json FROM d3_nw_tests WHERE type = 'check' AND status = 'fertig' ORDER BY id") as $t) {
            $r = (array)json_decode((string)$t['result_json'], true);
            $pct = $r['summary']['pct'] ?? null;
            if ($pct !== null) $check[(int)$t['unit_id']] = max($check[(int)$t['unit_id']] ?? 0, (int)$pct);
        }
        $out = [];
        foreach (Db::all('SELECT id, status, page_to, pages_done_to, stage FROM d3_nw_units WHERE active = 1') as $u) {
            $s = self::stage($u, $cards, $check);
            $out[(int)$u['id']] = $s;
            if ($s !== (string)$u['stage']) Db::run('UPDATE d3_nw_units SET stage = ? WHERE id = ?', [$s, $u['id']]);
        }
        return $out;
    }

    /** Fortschritt nach Seiten: gelesen / geübt / gesichert (je Stufe die Seiten aller Einheiten, die mindestens diese Stufe haben) */
    public static function progress(?array $stages = null): array
    {
        $stages ??= self::refreshStages();
        $p = ['pages' => 0, 'gelesen' => 0, 'geuebt' => 0, 'gesichert' => 0, 'units' => 0, 'by_subject' => []];
        foreach (NwPlan::units() as $u) {
            $s = $stages[$u['id']] ?? '';
            $p['pages'] += $u['pages']; $p['units']++;
            $sub = &$p['by_subject'][$u['subject']];
            $sub ??= ['pages' => 0, 'gelesen' => 0, 'geuebt' => 0, 'gesichert' => 0];
            $sub['pages'] += $u['pages'];
            foreach (['gelesen' => ['gelesen', 'geuebt', 'gesichert'], 'geuebt' => ['geuebt', 'gesichert'], 'gesichert' => ['gesichert']] as $k => $ok) if (in_array($s, $ok, true)) { $p[$k] += $u['pages']; $sub[$k] += $u['pages']; }
            unset($sub);
        }
        $p['pct'] = $p['pages'] ? (int)floor(100 * $p['gesichert'] / $p['pages']) : 0;
        $p['pct_read'] = $p['pages'] ? (int)floor(100 * $p['gelesen'] / $p['pages']) : 0;
        return $p;
    }

    // ------------------------------------------------------------------ Heute

    public static function home(): array
    {
        $today = today();
        $stages = NwPlan::imported() ? self::refreshStages() : [];
        $sess = array_values(array_filter(TmsPlan::day($today), fn($s) => str_starts_with((string)$s['kind'], 'nw_')));
        $daily = null;
        foreach ($sess as $s) if ($s['kind'] === 'nw_test') $daily = ['session_id' => $s['id'], 'done' => $s['status'] === 'erledigt', 'minutes' => $s['minutes']];
        $ph = NwPlan::phases($today);
        $cur = null; foreach ($ph['phases'] as $p) if ($p['active']) $cur = $p;
        $type = NwPlan::dayType($today);
        return [
            'today' => $today, 'day_type' => $type, 'free_reason' => NwPlan::freeDays()[$today]['reason'] ?? null,
            'blocks' => $sess, 'daily_test' => $daily, 'progress' => NwPlan::imported() ? self::progress($stages) : null, 'phase' => $cur, 'phases' => $ph['phases'], 'exam' => $ph['exam'],
            'days_to_exam' => (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($ph['exam']))->format('%r%a'),
            'due' => ['cards' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE status = 'aktiv' AND due <= ?", [$today]),
                'questions' => Migrate::hasColumn('d3_nw_questions', 'due') ? (int)Db::value("SELECT COUNT(*) FROM d3_nw_questions WHERE status = 'aktiv' AND due IS NOT NULL AND due <= ?", [$today]) : 0],
            'imports' => Migrate::hasColumn('d3_nw_units', 'import_status') ? array_count_values(array_column(Db::all('SELECT import_status FROM d3_nw_units WHERE active = 1 AND learn = 1'), 'import_status')) : [],
            'warnings' => array_slice(array_values(array_filter((array)Settings::get('tms_conflicts', []), fn($w) => in_array($w['type'] ?? '', ['zu_voll', 'phase1', 'knapp', 'lang'], true))), 0, 3),
            'sunday' => (int)(new DateTimeImmutable($today))->format('N') === 7,
        ] + (class_exists('LernPhase') && NwPlan::available() ? ['phase17' => LernPhase::homeExtras()] : []);
    }

    // ------------------------------------------------------------------ Kurz-Check je Einheit (B5)

    /** 5 bis 8 Fragen aus der Einheit (Übungsfragen zuerst, dann Karten), deterministisch nach Lernziel und ID */
    public static function checkItems(int $unitId): array
    {
        $q = Db::all("SELECT q.id FROM d3_nw_questions q LEFT JOIN d3_nw_goals g ON g.id = q.goal_id WHERE q.unit_id = ? AND q.status = 'aktiv' ORDER BY g.nr IS NULL, g.nr, q.id", [$unitId]);
        $c = Db::all("SELECT c.id FROM d3_nw_cards c WHERE c.unit_id = ? AND c.status = 'aktiv' ORDER BY COALESCE(c.weight, 3) DESC, c.id", [$unitId]);
        $items = [];
        // je Lernziel eine Frage zuerst, damit möglichst alle Lernziele drankommen
        foreach ($q as $r) $items[] = ['k' => 'q', 'id' => (int)$r['id'], 'unit_id' => $unitId];
        foreach ($c as $r) $items[] = ['k' => 'c', 'id' => (int)$r['id'], 'unit_id' => $unitId];
        return array_slice($items, 0, max(self::CHECK_N[0], min(self::CHECK_N[1], count($items))));
    }

    public static function startCheck(int $unitId): array
    {
        if (!NwPlan::unit($unitId)) throw new InvalidArgumentException('Einheit nicht gefunden.');
        $open = Db::one("SELECT id FROM d3_nw_tests WHERE type = 'check' AND unit_id = ? AND status = 'offen' ORDER BY id DESC LIMIT 1", [$unitId]);
        if ($open) return NwTests::get((int)$open['id']);
        $items = self::checkItems($unitId);
        if (!$items) throw new InvalidArgumentException('Für diese Einheit gibt es noch keine Karten oder Fragen. Erst importieren (Lernen › Import).');
        Db::run("INSERT INTO d3_nw_tests (type, day, unit_id, status, items_json, result_json) VALUES ('check', ?, ?, 'offen', ?, ?)", [today(), $unitId, json_encode($items), json_encode(['answers' => (object)[]])]);
        return NwTests::get((int)Db::pdo()->lastInsertId());
    }

    // ------------------------------------------------------------------ Karten-Modi (B8)

    /** Stapel für einen Modus: fällige zuerst (Priorität), dann neue nach Wichtigkeit; Filter Fach/Einheit/Relevanz */
    public static function deck(string $mode, array $f = []): array
    {
        $n = max(4, min(60, (int)($f['n'] ?? ($mode === 'blitz' ? 40 : ($mode === 'match' ? 6 : 20)))));
        if ($mode === 'formel') return self::formulas($f, $n);
        if ($mode === 'test') return self::questionDeck($f, $n);
        $where = ["c.status = 'aktiv'"]; $args = [];
        if (!empty($f['subject_id'])) { $where[] = 'u.subject_id = ?'; $args[] = (int)$f['subject_id']; }
        if (!empty($f['unit_id'])) { $where[] = 'c.unit_id = ?'; $args[] = (int)$f['unit_id']; }
        if (!empty($f['relevance'])) { $where[] = 'COALESCE(c.relevance, 2) = ?'; $args[] = (int)$f['relevance']; }
        if (!empty($f['only_due'])) { $where[] = 'c.due <= ?'; $args[] = today(); }
        $rows = Db::all('SELECT c.*, u.title unit_title, g.text goal_text, g.operator goal_operator, (c.goal_id IS NOT NULL AND g.passed_at IS NULL) goal_open
            FROM d3_nw_cards c JOIN d3_nw_units u ON u.id = c.unit_id LEFT JOIN d3_nw_goals g ON g.id = c.goal_id WHERE ' . implode(' AND ', $where), $args);
        $due = array_values(array_filter($rows, fn($r) => $r['due'] !== null && $r['due'] <= today()));
        $new = array_values(array_filter($rows, fn($r) => !($r['due'] !== null && $r['due'] <= today())));
        $out = NwCards::pick($due, $n);
        if (count($out) < $n) {
            usort($new, fn($a, $b) => (int)$a['reps'] <=> (int)$b['reps'] ?: (int)($b['weight'] ?? 3) <=> (int)($a['weight'] ?? 3) ?: (int)$a['id'] <=> (int)$b['id']);
            $out = array_merge($out, NwCards::pick(array_slice($new, 0, $n - count($out)), $n - count($out)));
        }
        return ['mode' => $mode, 'cards' => array_slice($out, 0, $n), 'total' => count($rows), 'due' => count($due)];
    }

    /** Fragenpool: fällige zuerst, sonst nach Relevanz, Schwäche und ID (deterministisch); gemeldete nie */
    public static function questionDeck(array $f, int $n): array
    {
        $where = ["q.status = 'aktiv'"]; $args = [];
        if (!empty($f['subject_id'])) { $where[] = 'u.subject_id = ?'; $args[] = (int)$f['subject_id']; }
        if (!empty($f['unit_id'])) { $where[] = 'q.unit_id = ?'; $args[] = (int)$f['unit_id']; }
        if (!empty($f['relevance'])) { $where[] = 'COALESCE(q.relevance, 2) = ?'; $args[] = (int)$f['relevance']; }
        $hasDue = Migrate::hasColumn('d3_nw_questions', 'due');
        $rows = Db::all('SELECT q.*, u.title unit_title FROM d3_nw_questions q JOIN d3_nw_units u ON u.id = q.unit_id WHERE ' . implode(' AND ', $where), $args);
        $t = today();
        usort($rows, function ($a, $b) use ($t, $hasDue) {
            $da = $hasDue && $a['due'] !== null && $a['due'] <= $t; $db = $hasDue && $b['due'] !== null && $b['due'] <= $t;
            return (int)$db <=> (int)$da ?: (int)($b['relevance'] ?? 2) <=> (int)($a['relevance'] ?? 2) ?: (int)($b['lapses'] ?? 0) <=> (int)($a['lapses'] ?? 0) ?: (int)$a['id'] <=> (int)$b['id'];
        });
        $qs = array_map(fn($q) => ['id' => (int)$q['id'], 'unit_id' => (int)$q['unit_id'], 'unit' => $q['unit_title'], 'stem' => $q['stem'], 'options' => json_decode((string)$q['options_json'], true),
            'correct' => (int)$q['correct'], 'explanation' => $q['explanation'], 'workings' => $q['workings'] ?? null, 'page' => $q['page'] !== null ? (int)$q['page'] : null, 'source' => $q['source'],
            'label' => $q['label'] ?? NwCards::MC_LABEL], array_slice($rows, 0, $n));
        return ['mode' => 'test', 'questions' => $qs, 'total' => count($rows)];
    }

    /** Formel-Modus: Formeln aus dem Import (mit Größen) und Formel-Karten */
    public static function formulas(array $f, int $n): array
    {
        $out = [];
        $where = "e.kind = 'formel' AND e.status = 'aktiv'"; $args = [];
        if (!empty($f['unit_id'])) { $where .= ' AND e.unit_id = ?'; $args[] = (int)$f['unit_id']; }
        if (!empty($f['subject_id'])) { $where .= ' AND u.subject_id = ?'; $args[] = (int)$f['subject_id']; }
        if (Aggregator::hasTable('d3_lern_extras')) foreach (Db::all("SELECT e.*, u.title unit_title FROM d3_lern_extras e JOIN d3_nw_units u ON u.id = e.unit_id WHERE $where ORDER BY COALESCE(e.weight, 3) DESC, e.id LIMIT $n", $args) as $e) {
            $d = (array)json_decode((string)$e['data_json'], true);
            $out[] = ['id' => 'x' . $e['id'], 'unit' => $e['unit_title'], 'name' => $d['name'] ?? '', 'latex' => $d['formel_latex'] ?? '', 'groessen' => $d['groessen'] ?? [], 'anwendung' => $d['anwendung'] ?? '', 'page' => $d['seite'] ?? null];
        }
        $deck = self::deck('flip', $f + ['n' => $n]);
        foreach ($deck['cards'] as $c) if ($c['type'] === 'formel') $out[] = ['id' => 'c' . $c['id'], 'card_id' => $c['id'], 'unit' => $c['unit'], 'name' => $c['front'], 'latex' => $c['back'], 'groessen' => [], 'anwendung' => '', 'page' => $c['page']];
        return ['mode' => 'formel', 'formulas' => array_slice($out, 0, $n), 'total' => count($out)];
    }

    // ------------------------------------------------------------------ Wissen und Zielnähe (B9)

    /**
     * Zielnähe: ratekorrigierte Quote der letzten 300 Antworten auf Übungsfragen und Karten aus Tests, gewichtet mit dem Anteil
     * des gesicherten Stoffs. Erst ab 100 Antworten, sonst ehrlich „noch zu wenig Daten“. Immer Spanne (±), nie ein exakter Prozentrang.
     */
    public static function zielnaehe(): array
    {
        $rows = Db::all("SELECT kind, result FROM d3_nw_answers WHERE context IN ('abschluss20','sonntag','final','check','test') ORDER BY id DESC LIMIT 300");
        $n = count($rows);
        if ($n < self::ZIEL_MIN_ANSWERS) return ['ready' => false, 'answers' => $n, 'need' => self::ZIEL_MIN_ANSWERS, 'text' => "Noch zu wenig Daten: $n von " . self::ZIEL_MIN_ANSWERS . ' Antworten in Tests.'];
        $sc = NwCards::score($rows);
        $prog = self::progress();
        $cover = $prog['pages'] ? $prog['gelesen'] / $prog['pages'] : 0.0;
        // Wissen über den ganzen Stoff = Quote im gelernten Teil × Anteil gelernt + Ratewahrscheinlichkeit (20 %) im Rest
        $est = ($sc['pct'] / 100) * $cover + 0.2 * (1 - $cover);
        $se = sqrt(max(0.0001, $est * (1 - $est) / $n));
        $lo = max(0, (int)round(100 * ($est - 1.96 * $se))); $hi = min(100, (int)round(100 * ($est + 1.96 * $se)));
        $goal = (int)(Settings::get('tms_goal', [])['target_pct'] ?? 0);
        return ['ready' => true, 'answers' => $n, 'quote' => $sc['pct'], 'cover' => (int)round(100 * $cover), 'estimate' => (int)round(100 * $est), 'low' => $lo, 'high' => $hi, 'goal' => $goal ?: null,
            'text' => "Schätzung: etwa $lo bis $hi % der NW-Fragen richtig (Quote im gelernten Stoff {$sc['pct']} %, gelernt " . (int)round(100 * $cover) . ' %). Keine Prozentrang-Aussage.'];
    }

    /** Statistik: Antworten der letzten 14 Tage, Quote je Fach, Kartenstufen, Lernserie (freie Tage zählen nicht dagegen) */
    public static function stats(): array
    {
        $from = (new DateTimeImmutable(today()))->modify('-13 days')->format('Y-m-d');
        $daily = [];
        foreach (Db::all("SELECT day, COUNT(*) n, SUM(result = 'richtig') r FROM d3_nw_answers WHERE day >= ? GROUP BY day", [$from]) as $r) $daily[$r['day']] = ['n' => (int)$r['n'], 'r' => (int)$r['r']];
        $days = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= today(); $d = $d->modify('+1 day')) { $k = $d->format('Y-m-d'); $days[] = ['day' => $k, 'n' => $daily[$k]['n'] ?? 0, 'r' => $daily[$k]['r'] ?? 0, 'free' => NwPlan::isFree($k)]; }
        $bySub = [];
        foreach (Db::all("SELECT s.name, a.kind, a.result FROM d3_nw_answers a JOIN d3_nw_units u ON u.id = a.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE a.day >= ?", [(new DateTimeImmutable(today()))->modify('-27 days')->format('Y-m-d')]) as $r) $bySub[$r['name']][] = $r;
        $sub = []; foreach ($bySub as $k => $list) $sub[] = ['subject' => $k] + NwCards::score($list);
        $stages = [];
        foreach (Db::all("SELECT LEAST(sr_stage, 5) s, COUNT(*) n FROM d3_nw_cards WHERE status = 'aktiv' GROUP BY LEAST(sr_stage, 5)") as $r) $stages[(int)$r['s']] = (int)$r['n'];
        $streak = 0;
        for ($d = new DateTimeImmutable(today()); $streak < 400; $d = $d->modify('-1 day')) {
            $k = $d->format('Y-m-d');
            if (NwPlan::isFree($k)) continue;
            $act = isset($daily[$k]) || (int)Db::value("SELECT COUNT(*) FROM d3_nw_answers WHERE day = ?", [$k]) > 0;
            if (!$act) { if ($k === today()) continue; break; }
            $streak++;
        }
        return ['days' => $days, 'subjects' => $sub, 'stages' => $stages, 'streak' => $streak, 'zielnaehe' => self::zielnaehe(), 'progress' => NwPlan::imported() ? self::progress() : null];
    }
}
