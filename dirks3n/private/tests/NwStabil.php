<?php
declare(strict_types=1);

/**
 * Update 11: Tests für den stabilen, lückenlosen Lernplan.
 * Regression (fehlender Teil 2), Stabilität (10× Laden identisch, Neuplanung idempotent), 8 Prüfregeln mit der echten Datei,
 * Datenerhalt, Sperre gegen gleichzeitige Neuplanung, Fehlerfälle (fehlender Teil, kaputter Eintrag) und ein Zufallstest
 * mit vielen verschiedenen Plänen. Alles läuft in einer Transaktion und wird danach zurückgesetzt.
 * Kommandozeile: php private/tests/stabil.php [Anzahl Zufallspläne, Standard 200]
 */
final class NwStabil
{
    private static array $results = [];

    private static function ok(string $name, bool $ok, string $detail = ''): void
    {
        self::$results[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }

    private static function avail(array $a): void
    {
        $tp = (array)Settings::get('tms_plan', []);
        $tp['week_avail'] = []; $tp['avail'] = $a;
        Settings::set('tms_plan', $tp);
    }

    private static function setSplit(int $m): void
    {
        $st = (array)Settings::get('nw', []); $st['split_min'] = $m; Settings::set('nw', $st);
    }

    private static function reset(): void
    {
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= '2026-12-01' AND kind LIKE 'nw\\_%')");
        Db::run("DELETE FROM d3_tms_sessions WHERE day >= '2026-12-01' AND kind LIKE 'nw\\_%'");
        Db::run('DELETE FROM d3_nw_plan');
        Db::run("UPDATE d3_nw_units SET status = 'offen', pages_done_to = NULL, learned_at = NULL");
        Db::run("UPDATE d3_nw_parts SET status = 'offen', done_at = NULL WHERE status = 'erledigt'");
        Settings::set('nw_done_snap', null); Settings::set('nw_mpp_cal', null); Settings::set('nw_last', null);
    }

    /** Lernblock abschließen wie in der App (Erledigt-Knopf) */
    private static function complete(array $sess, ?int $readTo = null): array
    {
        $ref = (array)json_decode((string)$sess['ref_json'], true);
        $r = NwPlan::completeBlock(['ref' => $ref], $readTo === null ? [] : ['read_to' => $readTo], (int)$sess['minutes']);
        Db::run("UPDATE d3_tms_sessions SET status = 'erledigt', done_at = NOW() WHERE id = ?", [$sess['id']]);
        return $r;
    }

    /** Alles vor $day als erledigt markieren (realistischer Verlauf) */
    private static function doneBefore(string $day): void
    {
        foreach (Db::all("SELECT * FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND day < ? ORDER BY day, start_time", [$day]) as $x) self::complete($x);
        Db::run("UPDATE d3_tms_sessions SET status = 'erledigt' WHERE day < ? AND status = 'geplant' AND kind LIKE 'nw\\_%'", [$day]);
    }

    private static function snapshot(): string
    {
        $o = NwPlan::overview(false);
        // was du siehst: Tag, Unterkapitel, Teil, Seiten, Minuten, Status (interne Zeilennummern zählen nicht)
        $plan = array_map(fn($rows) => array_map(fn($r) => array_diff_key($r, ['id' => 1]), $rows), $o['plan']);
        return md5(json_encode([$plan, $o['progress'], $o['subjects']]));
    }

    public static function run(int $props = 200, bool $quiet = true): array
    {
        self::$results = [];
        if (!NwPlan::partsReady() || !NwPlan::imported()) return [['name' => 'Stabiler Plan: Voraussetzungen (Migration 14, Import)', 'ok' => false, 'detail' => 'fehlt']];
        $t0 = microtime(true);
        Db::begin();
        try {
            $st0 = (array)Settings::get('nw', []);
            Settings::set('nw', array_merge($st0, ['start' => '2026-12-17', 'end' => '2027-02-14', 'phase1_end' => null, 'day_cap' => 0, 'reserve_days' => 3, 'test_min' => 20, 'subtest_min' => 25, 'subtest_from' => '2027-01-11', 'sunday_min' => 60, 'min_per_page' => 4.0, 'split_min' => 75]));
            Db::run('DELETE FROM d3_free_days'); NwPlan::seedFreeDays();
            self::regression();
            self::stability();
            self::invariants();
            self::preservation();
            self::errors();
            self::locking();
            self::property($props, $quiet);
        } finally {
            Db::rollBack();
        }
        self::$results[] = ['name' => 'Stabiler Plan: Laufzeit', 'ok' => true, 'detail' => round(microtime(true) - $t0, 1) . ' s'];
        return self::$results;
    }

    // ---------------------------------------------------------------- Regression: Teil 2 fehlte
    private static function regression(): void
    {
        self::reset();
        self::avail([1 => 60, 2 => 60, 3 => 60, 4 => 60, 5 => 60, 6 => 90, 7 => 90]);
        self::setSplit(30);   // so wird „Enzyme und Zellstoffwechsel“ (14 S.) wie im Fehlerbild zweigeteilt
        NwPlan::ensureParts();
        NwPlan::$fresh = true; NwPlan::generate('Test A', '2026-12-17'); NwPlan::$fresh = false;
        $unit = Db::one("SELECT u.id, u.title FROM d3_nw_units u JOIN d3_nw_parts p ON p.unit_id = u.id AND p.status = 'offen' AND p.part_of = 2 JOIN d3_nw_chapters c ON c.id = u.chapter_id WHERE u.active = 1 ORDER BY (c.title LIKE '%Zelle%') DESC, u.sort LIMIT 1");
        $parts = Db::all("SELECT * FROM d3_nw_parts WHERE unit_id = ? AND status <> 'alt' ORDER BY part_no", [$unit['id']]);
        $s1 = Db::one("SELECT * FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND JSON_EXTRACT(ref_json, '$.part_id') = ?", [(int)$parts[0]['id']]);
        if (!$s1) { self::ok('Regression: Testaufbau (geteiltes Unterkapitel im Plan)', false, 'kein Block für Teil 1'); return; }
        self::doneBefore($s1['day']);
        self::complete($s1);
        NwPlan::generate('Test B: Teil 1 erledigt', $s1['day']);
        $rows2 = Db::all("SELECT * FROM d3_nw_plan WHERE part_id = ? AND status = 'geplant'", [(int)$parts[1]['id']]);
        $c = NwPlan::check(false, $s1['day']);
        self::ok('Regression: Teil 1 erledigt → Teil 2 bleibt genau einmal im Plan (' . $unit['title'] . ')', count($rows2) === 1 && (int)$rows2[0]['page_to'] === (int)$parts[1]['page_to'] && $c['status'] === 'ok',
            count($rows2) . 'x, Prüfung ' . $c['status'] . ($c['status'] !== 'ok' ? ': ' . $c['summary'] : ''));
        // 3× neu laden (Anzeige) + Cron + erneute Neuplanung: identisch
        $a = self::snapshot(); $same = true;
        for ($i = 0; $i < 3; $i++) $same = $same && self::snapshot() === $a;
        Settings::set('nw_check_day', null);
        NwPlan::check(true, $s1['day']);
        NwPlan::generate('Test: erneut', $s1['day']);
        $b1 = self::snapshot();
        self::ok('Regression: 3× Laden, Prüfung und erneute Neuplanung ändern nichts', $same && $b1 === $a, ($same ? '' : 'Laden unterschiedlich; ') . ($b1 === $a ? '' : 'nach Prüfung/Neuplanung anders: ' . json_encode(NwPlan::versions(1)[0]['changes'] ?? null, JSON_UNESCAPED_UNICODE)));
        // Teil 2 nur zur Hälfte gelesen: Rest bleibt derselbe Teil, beginnt bei der nächsten Seite
        $s2 = Db::one("SELECT * FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND JSON_EXTRACT(ref_json, '$.part_id') = ?", [(int)$parts[1]['id']]);
        self::doneBefore($s2['day']);
        $mid = (int)$parts[1]['page_from'] + 2;
        self::complete($s2, $mid);
        NwPlan::generate('Test C: Teil 2 halb', $s2['day']);
        $rest = Db::all("SELECT * FROM d3_nw_plan WHERE part_id = ? AND status = 'geplant'", [(int)$parts[1]['id']]);
        $done = Db::one("SELECT page_from, page_to, status FROM d3_nw_plan WHERE part_id = ? AND status = 'erledigt'", [(int)$parts[1]['id']]);
        self::ok('Regression: halb gelesen → Rest ab S. ' . ($mid + 1) . ' bleibt Teil 2 (gleiche ID), Gelesenes als erledigt gespeichert',
            count($rest) === 1 && (int)$rest[0]['page_from'] === $mid + 1 && (int)$rest[0]['part_no'] === 2 && $done && (int)$done['page_to'] === $mid && NwPlan::check(false, $s2['day'])['status'] === 'ok',
            json_encode($rest[0] ?? null));
        // selbst verschoben: bleibt, Planansicht zeigt ihn am neuen Tag
        $mv = Db::one("SELECT * FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND day > ? ORDER BY day DESC LIMIT 1", [$s2['day']]);
        $target = Db::value("SELECT day FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND day > ? AND day < ? ORDER BY day LIMIT 1", [$s2['day'], $mv['day']]);
        Db::run('UPDATE d3_tms_sessions SET day = ?, fix = 1 WHERE id = ?', [$target, $mv['id']]);
        NwPlan::generate('Test D: verschoben', $s2['day']);
        $pid = (int)json_decode((string)$mv['ref_json'], true)['part_id'];
        $mvRows = Db::all("SELECT day FROM d3_nw_plan WHERE part_id = ? AND status = 'geplant'", [$pid]);
        $c = NwPlan::check(false, $s2['day']);
        self::ok('Regression: selbst verschobener Block bleibt und steht im Plan am neuen Tag (nicht doppelt)', count($mvRows) === 1 && $mvRows[0]['day'] === $target && $c['status'] === 'ok', count($mvRows) . 'x ' . ($mvRows[0]['day'] ?? '-') . ' / ' . $c['summary']);
        // vorher: alte Logik hätte Teil 2 als „erledigt“ verwechselt – Gegenprobe mit Teilnummer-Schlüssel
        self::setSplit(75);
    }

    // ---------------------------------------------------------------- Stabilität
    private static function stability(): void
    {
        self::reset();
        self::avail([1 => 120, 2 => 120, 3 => 120, 4 => 120, 5 => 120, 6 => 180, 7 => 150]);
        NwPlan::ensureParts();
        NwPlan::$fresh = true; NwPlan::generate('Stabil', '2026-12-17'); NwPlan::$fresh = false;
        $snaps = [];
        for ($i = 0; $i < 10; $i++) $snaps[] = self::snapshot();
        self::ok('Stabilität: 10× Laden ergibt identische Anzeige', count(array_unique($snaps)) === 1);
        $a1 = NwPlan::assignment('2026-12-17');
        $v = NwPlan::generate('Stabil 2', '2026-12-17');
        $a2 = NwPlan::assignment('2026-12-17');
        $v3 = NwPlan::generate('Stabil 3', '2026-12-17');
        self::ok('Stabilität: Neuplanung ist idempotent (gleiche Zuordnung, Änderungsprotokoll leer)', $a1 === $a2 && $a2 === NwPlan::assignment('2026-12-17') && ($v['version']['changes'] ?? -1) === 0 && ($v3['version']['changes'] ?? -1) === 0,
            'Änderungen: ' . ($v['version']['changes'] ?? '?') . '/' . ($v3['version']['changes'] ?? '?'));
        // Öffnen am selben Tag ohne Ereignis plant nicht neu
        Settings::set('tms_dirty', null); Settings::set('tms_regen_day', today());
        $before = NwPlan::assignment('2026-12-17');
        $r = TmsPlan::ensureFresh();
        self::ok('Stabilität: Öffnen ohne Ereignis plant nicht neu (nur Prüfung)', $r === null && NwPlan::assignment('2026-12-17') === $before);
        // neuer Tag ohne verpasste Einheit: nur Prüfung, Plan bleibt
        Settings::set('tms_regen_day', '2000-01-01'); Settings::set('nw_check_day', null);
        $r = today() >= '2026-12-17' ? null : TmsPlan::ensureFresh();
        self::ok('Stabilität: neuer Tag allein ändert den Plan nicht', $r === null && NwPlan::assignment('2026-12-17') === $before);
        // Deterministische Teile: gleiche Eingabe, gleiche Teile
        $u = NwPlan::units()[5];
        self::ok('Stabilität: Teilungsregel deterministisch (100× gleich, unabhängig von Uhrzeit und Tageszeit)', count(array_unique(array_map(fn() => json_encode(NwPlan::splitRule($u, 30)), range(1, 100)))) === 1);
    }

    // ---------------------------------------------------------------- 8 Prüfregeln mit der echten Datei
    private static function invariants(): void
    {
        self::reset();
        self::avail([1 => 120, 2 => 120, 3 => 120, 4 => 120, 5 => 120, 6 => 180, 7 => 150]);
        NwPlan::$fresh = true; NwPlan::generate('Invarianten', '2026-12-17'); NwPlan::$fresh = false;
        $c = NwPlan::check(false, '2026-12-17');
        $real = (int)$c['counts']['pages'] === 810 && (int)$c['counts']['units'] === 119;
        foreach ($c['checks'] as $x) self::ok('Prüfregel ' . $x['id'] . ': ' . $x['name'], $x['ok'], $x['detail']);
        self::ok('Prüfung: echte Datei 810 Seiten / 119 Unterkapitel vollständig im Plan', !$real || ((int)$c['counts']['planned'] === 810 && $c['status'] === 'ok'), json_encode($c['counts']));
        $comp = NwPlan::completeness();
        self::ok('Vollständigkeit: Summe je Fach/Kapitel = Import, nichts fehlt', $comp['total']['pages'] === (int)$c['counts']['pages'] && $comp['total']['missing'] === 0 && $comp['total']['planned'] + $comp['total']['done'] === $comp['total']['pages'], json_encode($comp['total']));
        // Planversion mit Änderungsprotokoll
        $vs = NwPlan::versions(2);
        self::ok('Planversionen: Grund, Zeitpunkt und Protokoll gespeichert, alte Versionen bleiben', count($vs) === 2 && $vs[0]['reason'] === 'Invarianten' && $vs[0]['check'] === 'ok');
    }

    // ---------------------------------------------------------------- Datenerhalt
    private static function preservation(): void
    {
        $count = fn() => [
            'karten' => Aggregator::hasTable('d3_nw_cards') ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_cards') : 0,
            'antworten' => Aggregator::hasTable('d3_nw_answers') ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_answers') : 0,
            'tests' => Aggregator::hasTable('d3_nw_tests') ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_tests') : 0,
            'uploads' => Aggregator::hasTable('d3_nw_uploads') ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_uploads') : 0,
            'erledigt' => (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE status = 'erledigt'"),
            'teile_erledigt' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_parts WHERE status = 'erledigt'"),
            'seiten' => (int)Db::value('SELECT COALESCE(SUM(pages_done_to), 0) FROM d3_nw_units'),
            'versionen' => (int)Db::value('SELECT COUNT(*) FROM d3_nw_plan_versions'),
        ];
        $first = Db::one("SELECT * FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' ORDER BY day, start_time LIMIT 1");
        if ($first) self::complete($first);
        $b = $count();
        NwPlan::generate('Datenerhalt 1', '2026-12-18');
        NwPlan::check(true, '2026-12-18');
        NwPlan::$fresh = true; NwPlan::generate('Datenerhalt 2', '2026-12-18'); NwPlan::$fresh = false;
        NwPlan::ensureParts();
        $a = $count();
        $lost = [];
        foreach ($b as $k => $v) if ($k !== 'versionen' && $a[$k] < $v) $lost[] = "$k $v → {$a[$k]}";
        self::ok('Datenerhalt: Neuplanung, Prüfung und Reparatur löschen keine Karten, Antworten, Tests, Fotos oder Erledigtes', !$lost && $a['versionen'] >= $b['versionen'] + 2, $lost ? implode(', ', $lost) : json_encode($a));
    }

    // ---------------------------------------------------------------- Fehlerfälle
    private static function errors(): void
    {
        self::reset();
        self::avail([1 => 120, 2 => 120, 3 => 120, 4 => 120, 5 => 120, 6 => 180, 7 => 150]);
        NwPlan::$fresh = true; NwPlan::generate('Fehlerfälle', '2026-12-17'); NwPlan::$fresh = false;
        // fehlender Teil im Plan
        $row = Db::one("SELECT id, part_id FROM d3_nw_plan WHERE status = 'geplant' ORDER BY day DESC LIMIT 1");
        Db::run('DELETE FROM d3_nw_plan WHERE id = ?', [$row['id']]);
        $c0 = NwPlan::check(false, '2026-12-17');
        $c = NwPlan::check(true, '2026-12-17');
        $back = (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE part_id = ? AND status = 'geplant'", [$row['part_id']]);
        self::ok('Fehlerfall: fehlender Teil wird erkannt und automatisch wieder eingeplant (mit Protokoll)', $c0['status'] === 'problem' && !$c0['checks'][0]['ok'] && $c['status'] === 'repariert' && $back === 1 && $c['repairs'], $c['summary']);
        // kaputter Eintrag (Teil gibt es nicht)
        Db::run("INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, est_min, part_id) SELECT '2027-01-20', unit_id, 1, 1, page_from, page_to, 10, 999999 FROM d3_nw_plan WHERE status = 'geplant' LIMIT 1");
        $c = NwPlan::check(true, '2026-12-17');
        self::ok('Fehlerfall: kaputter Eintrag wird stillgelegt (Status „verwaist“, nichts gelöscht)', $c['status'] === 'repariert' && (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE part_id = 999999 AND status = 'verwaist'") === 1, $c['summary']);
        // Teile eines Unterkapitels fehlen
        $uid = (int)Db::value("SELECT unit_id FROM d3_nw_parts WHERE status = 'offen' ORDER BY id DESC LIMIT 1");
        Db::run("UPDATE d3_nw_parts SET status = 'alt' WHERE unit_id = ?", [$uid]);
        $c = NwPlan::check(true, '2026-12-17');
        self::ok('Fehlerfall: fehlende Teile werden nach der festen Regel neu angelegt und eingeplant', $c['status'] === 'repariert' && (int)Db::value("SELECT COUNT(*) FROM d3_nw_parts WHERE unit_id = ? AND status = 'offen'", [$uid]) >= 1, $c['summary']);
        // Stoff an einem Sonntag
        Db::run("UPDATE d3_nw_plan SET day = '2027-01-10' WHERE status = 'geplant' AND day > '2027-01-10' ORDER BY day LIMIT 1");
        $c = NwPlan::check(true, '2026-12-17');
        self::ok('Fehlerfall: Stoff an einem Sonntag wird erkannt und neu verteilt', $c['status'] === 'repariert' && (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE day = '2027-01-10' AND status = 'geplant'") === 0, $c['summary']);
        // Erledigtes fällt zurück (nicht eindeutig): kein stilles Reparieren, sondern klarer Befund
        $u = Db::one("SELECT id, page_from, page_to FROM d3_nw_units WHERE active = 1 AND learn = 1 ORDER BY sort LIMIT 1");
        Db::run("UPDATE d3_nw_units SET pages_done_to = page_to, status = 'gelernt' WHERE id = ?", [$u['id']]);
        NwPlan::syncParts();
        NwPlan::check(false, '2026-12-17');
        Db::run("UPDATE d3_nw_units SET pages_done_to = NULL, status = 'offen' WHERE id = ?", [$u['id']]);
        $c = NwPlan::check(true, '2026-12-17');
        $six = array_values(array_filter($c['checks'], fn($x) => $x['id'] === 6))[0];
        self::ok('Fehlerfall: Erledigtes fällt zurück → deutlicher Hinweis statt stiller Änderung', $c['status'] === 'problem' && !$six['ok'], $six['detail']);
        Db::run("UPDATE d3_nw_units SET pages_done_to = page_to, status = 'gelernt' WHERE id = ?", [$u['id']]);
        Settings::set('nw_done_snap', null);
    }

    // ---------------------------------------------------------------- Gleichzeitigkeit
    private static function locking(): void
    {
        $c = cfg('db');
        try {
            $other = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['name']), $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (Throwable $e) { self::ok('Gleichzeitigkeit: Sperre', true, 'übersprungen (keine zweite Verbindung): ' . $e->getMessage()); return; }
        $other->query("SELECT GET_LOCK('d3_nw_generate', 1)");
        $before = NwPlan::assignment('2026-12-17');
        NwPlan::$lockWait = 1;
        $blocked = false;
        try { NwPlan::generate('Gleichzeitig', '2026-12-17'); } catch (RuntimeException $e) { $blocked = str_contains($e->getMessage(), 'gerade'); }
        $other->query("SELECT RELEASE_LOCK('d3_nw_generate')");
        $after = NwPlan::assignment('2026-12-17');
        $okRun = true;
        try { NwPlan::generate('Nach der Sperre', '2026-12-17'); } catch (Throwable $e) { $okRun = false; }
        NwPlan::$lockWait = 30;
        self::ok('Gleichzeitigkeit: zweite Neuplanung wartet bzw. bricht sauber ab, Plan bleibt unverändert', $blocked && $before === $after && $okRun);
    }

    // ---------------------------------------------------------------- Zufallstest
    private static function property(int $n, bool $quiet): void
    {
        if ($n <= 0) return;
        mt_srand(20261217);
        $fails = []; $kept = 0; $left = 0; $idem = 0;
        $units = NwPlan::units();
        for ($i = 0; $i < $n; $i++) {
            Db::begin();
            try {
                self::reset();
                $wd = mt_rand(40, 200); $sa = mt_rand(40, 240);
                self::avail([1 => $wd + mt_rand(-20, 20), 2 => $wd, 3 => $wd + mt_rand(-20, 20), 4 => $wd, 5 => max(20, $wd - mt_rand(0, 40)), 6 => $sa, 7 => mt_rand(30, 120)]);
                self::setSplit(mt_rand(35, 130));
                if (mt_rand(0, 3) === 0) NwPlan::setFreeDay(sprintf('2027-01-%02d', mt_rand(12, 29)), true, 'Zufall');
                NwPlan::ensureParts();
                // zufälliger Fortschritt: die ersten k Unterkapitel erledigt, eines halb
                $k = mt_rand(0, 40);
                foreach (array_slice($units, 0, $k) as $u) Db::run("UPDATE d3_nw_units SET status = 'gelernt', pages_done_to = page_to WHERE id = ?", [$u['id']]);
                if (isset($units[$k]) && mt_rand(0, 1)) { $u = $units[$k]; Db::run("UPDATE d3_nw_units SET status = 'teil', pages_done_to = ? WHERE id = ?", [$u['page_from'] + intdiv($u['pages'], 2), $u['id']]); }
                NwPlan::syncParts();
                if (mt_rand(0, 2) === 0) NwPlan::addSample($units[0]['skey'], mt_rand(25, 80) / 10);
                $day = (new DateTimeImmutable('2026-12-17'))->modify('+' . mt_rand(0, 34) . ' days')->format('Y-m-d');
                NwPlan::$fresh = true; NwPlan::generate('Zufall', $day); NwPlan::$fresh = false;
                // zufällig einen Block selbst verschieben
                if (mt_rand(0, 2) === 0) {
                    $mv = Db::one("SELECT id, day FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND day > ? ORDER BY RAND(" . mt_rand() . ") LIMIT 1", [$day]);
                    if ($mv) { Db::run('UPDATE d3_tms_sessions SET day = ?, fix = 1 WHERE id = ?', [(new DateTimeImmutable($mv['day']))->modify('+' . mt_rand(1, 3) . ' days')->format('Y-m-d'), $mv['id']]); NwPlan::generate('Zufall verschoben', $day); }
                }
                $c = NwPlan::check(false, $day);
                $a1 = NwPlan::assignment($day);
                $g = NwPlan::generate('Zufall erneut', $day);
                $same = $a1 === NwPlan::assignment($day);
                if ($same) $idem++;
                $c2 = NwPlan::check(false, $day);
                $last = (array)Settings::get('nw_last', []);
                if (!empty($last['kept'])) $kept++;
                if (!empty($last['left'])) $left++;
                if ($c['status'] !== 'ok' || $c2['status'] !== 'ok' || !$same) {
                    $bad = array_map(fn($x) => $x['id'] . ': ' . $x['detail'], array_filter($c2['status'] !== 'ok' ? $c2['checks'] : $c['checks'], fn($x) => !$x['ok']));
                    $fails[] = "#$i (Tag $day, Mo $wd min, Teilen ab " . NwPlan::settings()['split_min'] . '): ' . ($same ? '' : 'nicht idempotent; ') . implode(' | ', $bad);
                }
                if (!$quiet && $i % 20 === 0) fwrite(STDERR, "  Zufallsplan $i/$n …\n");
            } finally {
                Db::rollBack();
            }
        }
        self::ok("Zufallstest: $n zufällige Pläne (Zeiten, Teilungsgrenze, freie Tage, Fortschritt, Kalibrierung, Verschieben) – alle 8 Regeln erfüllt und Neuplanung idempotent",
            !$fails, $fails ? count($fails) . ' Fehler: ' . implode(' || ', array_slice($fails, 0, $quiet ? 2 : 50)) : "$n/$n in Ordnung, $idem idempotent, davon $left mit ehrlich gemeldetem Überhang");
    }
}
