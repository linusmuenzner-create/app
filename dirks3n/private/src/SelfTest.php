<?php
declare(strict_types=1);

/**
 * Automatische Tests der wichtigsten Coach-/Planabläufe – direkt auf deinem Server, ohne KI.
 * Alles läuft in einer Datenbank-Transaktion, die am Ende zurückgerollt wird: deine Daten bleiben unverändert.
 * Start: Profil → „Selbsttest“  oder  php private/tests/run.php
 */
final class SelfTest
{
    private static array $results = [];

    public const FIXED_NOW = '2026-12-17 10:00:00';

    public static function run(): array
    {
        Migrate::run();
        self::$results = [];
        PlanOps::$quiet = true;
        ClubPlan::$off = true;   // Grundprüfungen ohne Vereinsplan; der Vereinsplan hat eigene Prüfungen
        // Testtage ohne eigene Termine am Nachmittag/Abend (sonst lehnt das Regelwerk die Test-Uhrzeiten zu Recht ab)
        [$d1, $d2] = self::freeDays();
        $started = microtime(true);
        // Festes Datum (Update 13): Die Lernplan-Prüfungen beziehen sich auf den Planstart 17.12.2026.
        // Mit dem echten Datum lägen Plantage in der Vergangenheit und Tests würden ohne App-Fehler rot.
        $prevNow = $GLOBALS['D3_FIXED_NOW'] ?? null;
        $GLOBALS['D3_FIXED_NOW'] = self::FIXED_NOW;
        Db::begin();
        try {
            self::scenarios($d1, $d2);
        } catch (Throwable $e) {
            self::check('Unerwarteter Fehler', false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } finally {
            Db::rollBack(); // nichts bleibt gespeichert
            $GLOBALS['D3_FIXED_NOW'] = $prevNow;
            PlanOps::$quiet = false;
            ClubPlan::$off = false;
            DayPlanner::clearCache();
            CoachContext::invalidate();
        }
        $ok = !in_array(false, array_column(self::$results, 'ok'), true);
        return ['ok' => $ok, 'passed' => count(array_filter(self::$results, fn($r) => $r['ok'])), 'total' => count(self::$results),
            'seconds' => round(microtime(true) - $started, 2), 'results' => self::$results, 'note' => 'Testdaten wurden nach dem Test vollständig zurückgesetzt. Festes Testdatum: 17.12.2026.'];
    }

    private static function freeDays(): array
    {
        $busy = function (string $d): bool {
            foreach (Calendar::eventsForDay($d) as $e) {
                if ((int)$e['all_day'] === 1 || in_array($e['origin'], ['plan', 'study'], true)) continue;
                if (substr($e['end_at'], 11, 5) > '15:00' && substr($e['start_at'], 11, 5) < '23:00') return true;
            }
            return false;
        };
        for ($i = 2; $i < 60; $i++) {
            $a = now()->modify("+$i days")->format('Y-m-d');
            $b = now()->modify('+' . ($i + 1) . ' days')->format('Y-m-d');
            if (!$busy($a) && !$busy($b)) return [$a, $b];
        }
        return [now()->modify('+2 days')->format('Y-m-d'), now()->modify('+3 days')->format('Y-m-d')];
    }

    private static function check(string $name, bool $ok, string $detail = ''): void
    {
        self::$results[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }

    private static function basePlan(string $time = '17:00'): array
    {
        return Coach::planFromFlat(['plan_kind' => 'Kraft', 'plan_focus' => 'Oberkörper', 'plan_intensity' => 'mittel', 'plan_minutes' => 60, 'plan_time' => $time,
            'plan_items' => ['Squat | 4 × 6–8', 'Bench Press | 3 × 8–10', 'Bent Over Row | 3 × 8–10', 'Plank | 3 × 45 s'], 'reason' => 'Testplan']);
    }

    private static function names(string $day, int $nr = 1): array
    {
        $s = Plan::sessions($day)[$nr - 1] ?? null;
        return $s ? array_column($s['plan']['session'], 'name') : [];
    }

    private static function calCount(string $day): int
    {
        return (int)Db::value("SELECT COUNT(*) FROM d3_calendar_events WHERE origin = 'plan' AND uid LIKE ?", ["plan-$day-%"]);
    }

    private static function calTime(string $day, int $slot = 0): ?string
    {
        $v = Db::value("SELECT start_at FROM d3_calendar_events WHERE origin = 'plan' AND uid = ?", [Plan::uid($day, $slot)]);
        return $v ? substr((string)$v, 11, 5) : null;
    }

    private static function reset(string ...$days): void
    {
        foreach ($days as $d) {
            Db::run("UPDATE d3_tms_sessions SET start_time = NULL WHERE day = ?", [$d]);   // Lernblöcke der Testtage stören die Test-Uhrzeiten nicht (wird zurückgerollt)
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND DATE(start_at) = ?", [$d]);
            Db::run('DELETE FROM d3_plan_extra WHERE day = ?', [$d]);
            Db::run('DELETE FROM d3_decisions WHERE day = ?', [$d]);
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'plan' AND uid LIKE ?", ["plan-$d-%"]);
        }
    }

    private static function setup(string $d1, string $d2): void
    {
        self::reset($d1, $d2);
        Plan::put($d1, 0, self::basePlan(), 'ai');
        Plan::syncCalendar($d1);
    }

    private static function scenarios(string $d1, string $d2): void
    {
        $orig = Plan::fingerprint(self::basePlan());

        // 1) Übung tauschen
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'swap_exercise', 'day' => $d1, 'session' => 1, 'exercise' => 'bench press', 'new' => 'Dumbbell Bench Press', 'remember' => false]], 'user');
        $n = self::names($d1);
        $item = Plan::sessions($d1)[0]['plan']['session'][1] ?? [];
        self::check('Übung tauschen: neue Übung im Plan', in_array('Dumbbell Bench Press', $n, true) && !in_array('Bench Press', $n, true), implode(', ', $n));
        self::check('Übung tauschen: andere Übungen bleiben (4 Stück)', count($n) === 4 && $n[0] === 'Squat' && $n[2] === 'Bent Over Row');
        self::check('Übung tauschen: Sätze/Wdh. übernommen', ($item['sets'] ?? 0) === 3 && ($item['reps_min'] ?? 0) === 8, json_encode(['sets' => $item['sets'] ?? null, 'reps' => $item['reps_min'] ?? null]));
        self::check('Übung tauschen: Nachprüfung (Plan + Kalender) ok', !empty($b['verify']['ok']), self::fails($b));
        PlanOps::undo($b['batch']);
        self::check('Übung tauschen: Rückgängig stellt Original her', Plan::fingerprint(Plan::get($d1, 0)) === $orig);

        // 2) Einheit verschieben (anderer Tag, feste Uhrzeit)
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'move_session', 'day' => $d1, 'session' => 1, 'to_day' => $d2, 'time' => '18:00']], 'user');
        $src = Plan::get($d1, 0);
        $dst = Plan::sessions($d2)[0]['plan'] ?? null;
        self::check('Verschieben: Ursprungstag ohne Training', $src !== null && !$src['train']);
        self::check('Verschieben: Zieltag hat die Einheit', $dst && $dst['kind'] === 'Kraft' && count($dst['session']) === 4);
        self::check('Verschieben: Kalender Zieltag 18:00, Ursprungstag leer', self::calTime($d2) === '18:00' && self::calCount($d1) === 0, 'Ziel ' . (self::calTime($d2) ?? '–') . ', Ursprung ' . self::calCount($d1));
        self::check('Verschieben: Nachprüfung ok', !empty($b['verify']['ok']), self::fails($b));
        PlanOps::undo($b['batch']);
        self::check('Verschieben: Rückgängig – Plan und Kalender wie vorher',
            Plan::fingerprint(Plan::get($d1, 0)) === $orig && Plan::get($d2, 0) === null && self::calTime($d1) === '17:00' && self::calCount($d2) === 0);

        // 3) Einheit löschen
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'delete_session', 'day' => $d1, 'session' => 1, 'reason' => 'Test']], 'user');
        self::check('Löschen: kein Training mehr, Kalender frei', !Plan::get($d1, 0)['train'] && self::calCount($d1) === 0);
        self::check('Löschen: Nachprüfung ok', !empty($b['verify']['ok']), self::fails($b));
        PlanOps::undo($b['batch']);
        self::check('Löschen: Rückgängig', Plan::fingerprint(Plan::get($d1, 0)) === $orig && self::calCount($d1) === 1);

        // 4) Intensität ändern
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'set_intensity', 'day' => $d1, 'session' => 1, 'intensity' => 'hart', 'minutes' => 70]], 'user');
        $p = Plan::get($d1, 0);
        self::check('Intensität: hart, 70 min, Sätze +1', $p['intensity'] === 'hart' && $p['duration_min'] === 70 && ($p['session'][0]['sets'] ?? 0) === 5,
            $p['intensity'] . ', ' . $p['duration_min'] . ' min, Squat ' . ($p['session'][0]['sets'] ?? '?') . ' Sätze');
        self::check('Intensität: Nachprüfung ok', !empty($b['verify']['ok']), self::fails($b));

        // 5) Zweite Einheit hinzufügen
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'add_session', 'day' => $d1, 'kind' => 'Yoga/Mobilität', 'focus' => 'Hüfte', 'intensity' => 'leicht', 'minutes' => 20, 'time' => '20:30',
            'items' => ['Hüftbeuger-Dehnung | 2 min je Seite', 'Taube | 2 min je Seite']]], 'user');
        $ss = Plan::sessions($d1);
        self::check('Zweite Einheit: 2 Einheiten am Tag', count($ss) === 2 && $ss[1]['plan']['kind'] === 'Yoga/Mobilität');
        self::check('Zweite Einheit: 2 Kalendereinträge (17:00 + 20:30)', self::calCount($d1) === 2 && ($ss[1]['time'] ?? '') === '20:30', 'Einträge: ' . self::calCount($d1));
        self::check('Zweite Einheit: Nachprüfung ok', !empty($b['verify']['ok']), self::fails($b));
        PlanOps::undo($b['batch']);
        self::check('Zweite Einheit: Rückgängig entfernt sie', count(Plan::sessions($d1)) === 1 && self::calCount($d1) === 1);

        // 6) Ungültige Änderung → nichts gespeichert, klare Meldung
        self::setup($d1, $d2);
        $before = (int)Db::value('SELECT COUNT(*) FROM d3_plan_changes');
        $msg = '';
        try {
            PlanOps::run([
                ['op' => 'set_intensity', 'day' => $d1, 'session' => 1, 'intensity' => 'leicht'],
                ['op' => 'swap_exercise', 'day' => $d1, 'session' => 1, 'exercise' => 'Kreuzheben am Seil', 'new' => 'Deadlift'],
            ], 'user');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
        }
        self::check('Fehler: klare Meldung statt „erledigt“', $msg !== '' && str_contains($msg, 'steht nicht im Plan'), $msg);
        self::check('Fehler: alles oder nichts (auch die gültige Änderung nicht gespeichert)',
            Plan::fingerprint(Plan::get($d1, 0)) === $orig && (int)Db::value('SELECT COUNT(*) FROM d3_plan_changes') === $before);
        $msg = '';
        try { PlanOps::run([['op' => 'set_plan', 'day' => $d1, 'kind' => 'Kraft', 'items' => []]], 'user'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        self::check('Fehler: Kraft ohne Übungen wird abgelehnt', $msg !== '', $msg);
        $msg = '';
        try { PlanOps::run([['op' => 'move_session', 'day' => $d1, 'session' => 1, 'to_day' => now()->modify('-1 day')->format('Y-m-d')]], 'user'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        self::check('Fehler: Verschieben in die Vergangenheit abgelehnt', $msg !== '', $msg);

        // 7) Vorschlag vom Coach: erst nach Bestätigung im Plan
        self::setup($d1, $d2);
        $b = PlanOps::run([['op' => 'set_intensity', 'day' => $d1, 'session' => 1, 'intensity' => 'leicht', 'reason' => 'HRV niedrig']], 'coach');
        self::check('Vorschlag: Plan bleibt bis zur Bestätigung gleich', $b['status'] === 'proposed' && Plan::fingerprint(Plan::get($d1, 0)) === $orig);
        $b = PlanOps::decide($b['id'], true);
        self::check('Vorschlag: nach Bestätigung übernommen + geprüft', Plan::get($d1, 0)['intensity'] === 'leicht' && !empty($b['verify']['ok']), self::fails($b));

        // 8) Mehrere Änderungen in einem Schritt + Startseite (heute)
        $t = today();
        self::reset($t);
        Db::run("DELETE FROM d3_calendar_events WHERE DATE(start_at) = ? AND repeat_weekly = 0 AND origin NOT IN ('plan', 'study')", [$t]);
        $late = max('21:15', Scheduler::hm((int)(ceil(((int)now()->format('G') * 60 + (int)now()->format('i') + 20) / 15) * 15)));
        $late = min($late, '22:15');
        Plan::put($t, 0, self::basePlan($late), 'ai');
        $b = PlanOps::run([
            ['op' => 'swap_exercise', 'day' => $t, 'session' => 1, 'exercise' => 'Squat', 'new' => 'Goblet Squat | 3 × 10', 'remember' => false],
            ['op' => 'set_time', 'day' => $t, 'session' => 1, 'time' => $late],
        ], 'user');
        $home = array_column(array_filter($b['verify']['checks'] ?? [], fn($c) => $c['area'] === 'startseite'), 'ok');
        self::check('Mehrere Änderungen: beide übernommen', in_array('Goblet Squat', self::names($t), true) && Plan::get($t, 0)['time_hint'] === $late);
        self::check('Startseite (heute) zeigt die Änderung', $home && !in_array(false, $home, true), self::fails($b));

        // 9) Kontextpaket für den Coach
        $ctx = CoachContext::build(true);
        $size = strlen(json_encode($ctx, JSON_UNESCAPED_UNICODE));
        self::check('Coach-Kontext: Woche, Einheiten und letzte Änderungen enthalten', isset($ctx['week'][0]['day']) && !empty($ctx['recent_changes']), round($size / 1024, 1) . ' KB');
        self::check('Coach-Kontext: klein genug (< 24 KB)', $size < 24000, round($size / 1024, 1) . ' KB');

        // 10) Freie Zeit: Puffer bleibt
        $plannable = DayPlanner::plannableMinutes($d1);
        $free = array_sum(array_map(fn($w) => $w[1] - $w[0], DayPlanner::free($d1, [], 20, false, false)));
        self::check('Freie Zeit: mind. 20 % bleiben unverplant', $free === 0 || $plannable <= $free * 0.8 + 1, "frei $free min, verplanbar $plannable min");

        // 11) Alternativen für eine Übung
        $alt = Exercises::alternatives('Bench Press', ['Squat'], 3);
        $pats = array_unique(array_column($alt, 'pattern'));
        self::check('Alternativen: 2–3 Übungen mit gleichem Bewegungsmuster', count($alt) >= 2 && count($pats) === 1, implode(', ', array_column($alt, 'name')));

        // 12) Kalender: Wiederholung, Überschneidung mit Wegzeit, Serie verschieben
        $base = (new DateTimeImmutable('today'))->modify('+400 days')->format('Y-m-d');
        $ser = Calendar::save(['title' => 'Selbsttest Serie', 'day' => $base, 'from' => '10:00', 'to' => '11:00', 'repeat_rule' => 'biweekly']);
        $in4w = (new DateTimeImmutable($base))->modify('+28 days')->format('Y-m-d');
        $occ = array_filter(Calendar::range($base, $in4w)['events'], fn($e) => $e['id'] === $ser['id']);
        self::check('Kalender: Serie alle 2 Wochen erscheint 3-mal in 4 Wochen', count($occ) === 3, count($occ) . ' Termine');
        Calendar::save(['title' => 'Selbsttest Arzt', 'day' => $base, 'from' => '11:10', 'to' => '11:40', 'travel_min' => 20]);
        $r = Calendar::range($base, $base)['events'];
        $hit = array_filter($r, fn($e) => $e['title'] === 'Selbsttest Arzt' && in_array('Selbsttest Serie', $e['conflicts'], true));
        self::check('Kalender: Wegzeit zählt bei Überschneidungen mit', count($hit) === 1);
        $second = (new DateTimeImmutable($base))->modify('+14 days')->format('Y-m-d');
        Calendar::move((int)$ser['id'], "$second 10:00:00", "$second 15:00:00", "$second 16:00:00", 'one');
        $after = Calendar::range($base, $in4w)['events'];
        $starts = array_map(fn($e) => substr($e['start_at'], 0, 16), array_filter($after, fn($e) => $e['title'] === 'Selbsttest Serie'));
        sort($starts);
        self::check('Kalender: nur ein Termin der Serie verschoben, Rest bleibt', $starts === ["$base 10:00", "$second 15:00", "$in4w 10:00"], implode(', ', $starts));

        // 13) Ernährung: eintragen, Summe, Fehler, löschen
        if (Nutrition::available()) {
            $before = Nutrition::day(today())['kcal'];
            $n = Nutrition::add(['label' => 'Selbsttest Quark', 'kcal' => 250, 'protein' => 30]);
            self::check('Ernährung: Eintrag zählt zur Tagessumme', $n['kcal'] === $before + 250);
            $err = '';
            try { Nutrition::add(['label' => 'leer']); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
            self::check('Ernährung: leerer Eintrag wird abgelehnt', $err !== '', $err);
            $id = max(array_column(array_filter($n['entries'], fn($e) => $e['label'] === 'Selbsttest Quark'), 'id'));
            self::check('Ernährung: Löschen', Nutrition::delete($id)['kcal'] === $before);
        }

        // 14) Vorlagen: CSV lesen und einplanen (läuft als Planänderung mit Prüfung)
        if (Templates::available()) {
            $csv = "Title;Date;Exercise;Weight;Reps\nSelbsttest Push;2026-01-05;Bench Press;60;8\nSelbsttest Push;2026-01-05;Bench Press;60;8\nSelbsttest Push;2026-01-05;Dips;0;10";
            $r = Templates::importCsv($csv);
            $tpl = array_values(array_filter(Templates::all(), fn($t) => $t['name'] === 'Selbsttest Push'))[0] ?? null;
            self::check('Vorlagen: CSV erkannt (2 Übungen, 2 Sätze Bankdrücken)', $tpl && $tpl['count'] === 2 && $tpl['exercises'][0]['sets'] === 2, $r['message']);
            if ($tpl) {
                $day = (new DateTimeImmutable('today'))->modify('+20 days')->format('Y-m-d');
                $res = Templates::schedule($tpl['id'], $day);
                $plan = Plan::sessions($day)[0]['plan'] ?? [];
                self::check('Vorlagen: eingeplant und geprüft', ($res['verify']['ok'] ?? false) && ($plan['focus'] ?? '') === 'Selbsttest Push', self::fails($res));
            }
        }

        // 16) Lernumbau: alter Lernbereich im Archiv, neuer Lernbereich hat seine Grunddaten
        self::check('Lernen: alter Lernbereich ist archiviert (keine d3_study_*-Tabellen mehr aktiv)', !Aggregator::hasTable('d3_study_sources') && !Aggregator::hasTable('d3_study_blocks'));
        self::check('Lernen: TMSnat hat 7 Untertests und 156 Aufgaben', count(Tms::SUBTESTS) === 7 && array_sum(array_column(Tms::SUBTESTS, 2)) === Tms::TOTAL_TASKS);

        // 17) Mobility: Programm zählt höchstens 1 Einheit pro Tag, Progressionen sind vollständig
        if (Yoga::available()) {
            Yoga::setProgram('morning7');
            $plan = Yoga::build('activation', 10, today());
            Yoga::finish($plan, [], now()->modify('-10 minutes')->format('Y-m-d H:i:s'), 600);
            Yoga::finish($plan, [], now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 400);
            $pr = Yoga::program();
            $lib = Yoga::library()['poses'];
            $chainOk = true;
            foreach (YogaPoses::PROGRESSIONS as $chain) foreach ($chain as $k) if (!isset($lib[$k])) $chainOk = false;
            self::check('Mobility: Programm zählt 1 Einheit pro Tag, alle Stufen-Posen vorhanden', $pr && $pr['done_sessions'] === 1 && $chainOk, ($pr['done_sessions'] ?? '–') . '/7');
        }

        // 15) Training-Tab: Ringe, Level, Challenge
        $wk = TrainingHub::week((new DateTimeImmutable('monday this week'))->format('Y-m-d'));
        $lv = TrainingHub::level(['minutes' => 600, 'mobility' => 0, 'prs' => 0]);
        $ch = TrainingHub::challenge();
        self::check('Training: 7 Tage, 3 Ringe, Level-Stufen, Challenge', count($wk['days']) === 7 && count($wk['rings']) === 3 && $lv['level'] === 2 && $ch['goal'] > 0,
            "Level {$lv['level']}, Challenge {$ch['label']} {$ch['goal']}");

        // 18) Statistik-Überblick: Kacheln, Ziele, Tageswerte für jeden Tag
        $e = today();
        $st = now()->modify('-13 days')->format('Y-m-d');
        $days = [];
        for ($d = new DateTimeImmutable($st); $d->format('Y-m-d') <= $e; $d = $d->modify('+1 day')) $days[] = $d->format('Y-m-d');
        $ov = StatsOverview::build($st, $e, now()->modify('-27 days')->format('Y-m-d'), now()->modify('-14 days')->format('Y-m-d'), $days, [], []);
        self::check('Statistik: Überblick mit Kacheln, Zielen und 14 Tageswerten', count($ov['daily']) === 14 && count($ov['tiles']) >= 8 && count($ov['targets']) >= 3,
            count($ov['tiles']) . ' Kacheln, ' . count($ov['targets']) . ' Ziele');

        // 19) Einstufungstest 90 min: Aufgabenbank, Ablauf, Zeit-Kaskade, Auswertung (nur wenn gerade kein echter Test läuft)
        if (PlacementTest::available() && !PlacementTest::current()) {
            PlacementTest::sync();
            $cnt = (int)Db::one('SELECT COUNT(*) AS n FROM d3_pt_tasks WHERE active = 1')['n'];
            $bank = Db::all('SELECT grp, SUM(reserve = 0) AS n FROM d3_pt_tasks WHERE active = 1 GROUP BY grp');
            $byG = array_column($bank, 'n', 'grp');
            $need = array_map(fn($g) => $g[2], PlacementTest::GROUPS);
            $okBank = true;
            foreach ($need as $g => $n) if ((int)($byG[$g] ?? 0) < $n) $okBank = false;
            self::check('Einstufung: Aufgabenbank vollständig (48 + Reserve, 5 Gruppen)', $okBank && array_sum($need) === 48 && $cnt >= 48, "$cnt Aufgaben");

            $s = PlacementTest::create();
            $id = (int)$s['id'];
            PlacementTest::start($id, false);
            $s = PlacementTest::state($id);
            $t0 = $s['tasks'][0];
            PlacementTest::answer($id, (int)$t0['id'], ['answer' => 'A', 'confidence' => 'geraten', 'add_seconds' => 30]);
            PlacementTest::answer($id, (int)$t0['id'], ['flagged' => true, 'add_seconds' => 5]);
            $a = Db::one('SELECT answer, confidence, flagged, seconds FROM d3_pt_answers WHERE run_id = ? AND task_id = ?', [$id, (int)$t0['id']]);
            self::check('Einstufung: Antwort, Sicherheit, Markierung und Zeit gespeichert', $a && $a['answer'] === 'A' && $a['confidence'] === 'geraten' && (int)$a['flagged'] === 1 && (int)$a['seconds'] === 35,
                json_encode($a));

            // Absturz/Zeitablauf simulieren: Start 46 min zurück → NW (30) und MNG (15) vorbei, QFP läuft
            $r = Db::one('SELECT groups_json FROM d3_pt_runs WHERE id = ?', [$id]);
            $g = json_decode($r['groups_json'], true);
            $g[0]['started_at'] = now()->modify('-46 minutes')->format('Y-m-d H:i:s');
            Db::run('UPDATE d3_pt_runs SET groups_json = ? WHERE id = ?', [json_encode($g), $id]);
            $s = PlacementTest::state($id);
            $rem = $s['current'] !== null ? (int)$s['groups'][$s['current']]['remaining_sec'] : -1;
            self::check('Einstufung: nach Absturz laufen die Gruppen automatisch weiter (jetzt QFP, ca. 14 min übrig)', $s['current'] === 2 && $rem > 780 && $rem <= 840, "Gruppe {$s['current']}, $rem s");

            $t1 = (int)$g[0]['task_ids'][1];
            $late = PlacementTest::answer($id, $t1, ['answer' => 'B']);
            $offline = PlacementTest::answer($id, $t1, ['answer' => 'B', 'age' => 1200]);
            self::check('Einstufung: zu späte Antwort abgelehnt, offline rechtzeitig gegebene angenommen', empty($late['saved']) && !empty($offline['saved']));

            for ($i = 0; $i < 3; $i++) PlacementTest::endGroup($id);
            $res = PlacementTest::finish($id);
            $tot = $res['result']['total'] ?? $res['total'] ?? [];
            self::check('Einstufung: Auswertung mit Bandbreite und Hochrechnung', isset($tot['correct'], $tot['k_low'], $tot['k_high']) && $tot['k_low'] <= $tot['k_high'],
                ($tot['correct'] ?? '?') . '/48');
            [$lo, $hi] = PlacementTest::band(24, 48);
            self::check('Einstufung: Bandbreite 24/48 plausibel (ca. 40–60 %)', $lo >= 38 && $lo <= 42 && $hi >= 58 && $hi <= 62, "{$lo}–{$hi} %");
            $err = (int)Db::value("SELECT COUNT(*) FROM d3_tms_mistakes WHERE source = 'einstufung' AND run_id = ?", [$id]);
            self::check('Einstufung: falsche/geratene Aufgaben landen im Fehler-Speicher', $err >= 1, "$err Einträge");
        }
        self::check('Ziel: 80 % ergeben 125 von 156 Punkten', Tms::pctToPoints(80) === 125, (string)Tms::pctToPoints(80));
        self::club();
        self::learn();
        self::scheduler();
        self::knowledge();
        self::photo();
    }

    // ------------------------------------------------------------------ Update 10: Regelwerk (keine Überschneidungen)

    private static function stud(string $day, string $time, int $min, string $title = 'Selbsttest Lernen'): int
    {
        Db::run("INSERT INTO d3_tms_sessions (day, start_time, minutes, kind, title, status, fix, plan_key) VALUES (?,?,?,'lesen',?,'geplant',0,?)",
            [$day, "$time:00", $min, $title, 'selftest-' . bin2hex(random_bytes(4))]);
        $id = (int)Db::pdo()->lastInsertId();
        TmsPlan::syncCalendar($id);
        return $id;
    }

    private static function trainAt(string $day, string $time, string $kind = 'Kraft', int $min = 60): void
    {
        $items = $kind === 'Yoga/Mobilität' ? ['Katze-Kuh | 2 min', 'Taube | 2 × 60 s'] : ['Squat | 4 × 6–8', 'Bench Press | 3 × 8–10'];
        Plan::put($day, 0, Coach::planFromFlat(['plan_kind' => $kind, 'plan_focus' => 'Test', 'plan_intensity' => 'mittel', 'plan_minutes' => $min,
            'plan_time' => $time, 'plan_items' => $items, 'reason' => 'Selbsttest']), 'ai');
        Plan::syncCalendar($day);
    }

    /** Harte Überschneidungen, an denen ein automatisch geplanter Block beteiligt ist (muss immer 0 sein) */
    private static function hardOverlaps(string $day): array
    {
        $b = Scheduler::blocks($day);
        $out = [];
        for ($i = 0; $i < count($b); $i++) for ($j = $i + 1; $j < count($b); $j++) {
            $x = $b[$i]; $y = $b[$j];
            if ($x['own'] && $y['own']) continue;
            if ($x['s'] < $y['e'] && $y['s'] < $x['e']) $out[] = $x['title'] . ' × ' . $y['title'];
        }
        return $out;
    }

    private static function clearDay(string $day): void
    {
        Db::run("DELETE FROM d3_calendar_events WHERE DATE(start_at) = ? AND repeat_weekly = 0", [$day]);
        Db::run('DELETE FROM d3_plan_extra WHERE day = ?', [$day]);
        Db::run('DELETE FROM d3_decisions WHERE day = ?', [$day]);
        Db::run('DELETE FROM d3_tms_sessions WHERE day = ?', [$day]);
        DayPlanner::clearCache();
    }

    private static function scheduler(): void
    {
        if (!Scheduler::available()) { self::check('Regelwerk: Tabelle vorhanden', false, 'Migration 10 fehlt'); return; }
        Priority::setOrder(Priority::DEFAULT);
        $mon = (new DateTimeImmutable('today'))->modify('+14 days')->modify('monday this week');   // innerhalb von 4 Wochen (weiter plant der Coach nicht)
        $d = fn(int $i) => $mon->modify("+$i days")->format('Y-m-d');
        foreach (range(0, 6) as $i) self::clearDay($d($i));

        // 1) Mehrere Pflichttermine an einem Tag
        $a = $d(0);
        Calendar::save(['title' => 'Selbsttest Schule', 'day' => $a, 'from' => '08:00', 'to' => '13:00', 'location' => 'Schule']);
        Calendar::save(['title' => 'Selbsttest Schicht', 'day' => $a, 'from' => '14:00', 'to' => '17:00', 'category' => 'arbeit']);
        Calendar::save(['title' => 'Selbsttest Fußballtraining', 'day' => $a, 'from' => '19:00', 'to' => '20:30', 'category' => 'football_training']);
        self::stud($a, '15:00', 60);
        self::trainAt($a, '', 'Kraft', 60);
        Scheduler::resolveDay($a, 'Selbsttest');
        $ov = self::hardOverlaps($a);
        self::check('Regelwerk: mehrere Pflichttermine – keine Überschneidung', !$ov, implode('; ', $ov));
        $st = Db::one("SELECT status, start_time FROM d3_tms_sessions WHERE day = ? AND title = 'Selbsttest Lernen'", [$a]);
        self::check('Regelwerk: Lernblock weicht der Schicht aus (verschoben/gekürzt oder Rückstand mit Vorschlag)', $st && ($st['status'] === 'rueckstand' || substr((string)$st['start_time'], 0, 5) !== '15:00'), json_encode($st));

        // 2) Enger Tag: kein Platz → Lernen wird NICHT still verschoben, sondern Rückstand mit Vorschlag
        $b = $d(1);
        Calendar::save(['title' => 'Selbsttest Ganztag', 'day' => $b, 'from' => '07:00', 'to' => '21:45']);
        $sid = self::stud($b, '18:00', 45);
        Scheduler::resolveDay($b, 'Selbsttest');
        $row = Db::one('SELECT status, day FROM d3_tms_sessions WHERE id = ?', [$sid]);
        $log = Db::one("SELECT * FROM d3_schedule_log WHERE uid = ? ORDER BY id DESC LIMIT 1", ['tms-' . $sid]);
        self::check('Regelwerk: enger Tag – Lernen wird Rückstand (Tag bleibt gleich, kein Kalendereintrag)', ($row['status'] ?? '') === 'rueckstand' && $row['day'] === $b
            && !Db::value("SELECT id FROM d3_calendar_events WHERE uid = ?", ['tms-' . $sid]), json_encode($row));
        self::check('Regelwerk: Rückstand hat Grund und Vorschlag', ($log['action'] ?? '') === 'rueckstand' && str_contains((string)$log['reason'], 'Ganztag'), (string)($log['reason'] ?? ''));
        self::check('Regelwerk: enger Tag – keine Überschneidung', !self::hardOverlaps($b));

        // 3) Spieltag: Yoga weicht dem Spiel (inkl. Anfahrt) aus
        $c = $d(2);
        Calendar::save(['title' => 'Selbsttest Spiel', 'day' => $c, 'from' => '15:00', 'to' => '17:00', 'category' => 'football_match']);
        self::trainAt($c, '14:45', 'Yoga/Mobilität', 30);
        $ov = self::hardOverlaps($c);
        $yt = self::calTime($c);
        self::check('Regelwerk: Spieltag – Yoga nicht im Spiel/der Anfahrt', !$ov && $yt !== null && ($yt >= '17:30' || $yt <= '13:55'), "Yoga $yt " . implode('; ', $ov));

        // 4) Kraft hat Vorrang vor Lernen (deine Prioritäten) – Lernen weicht mit Begründung
        $e = $d(3);
        $sid = self::stud($e, '17:00', 60);
        self::trainAt($e, '17:00', 'Kraft', 60);
        $st = Db::one('SELECT start_time, status FROM d3_tms_sessions WHERE id = ?', [$sid]);
        $lg = Db::one("SELECT * FROM d3_schedule_log WHERE uid = ? ORDER BY id DESC LIMIT 1", ['tms-' . $sid]);
        self::check('Regelwerk: Kraft 17:00 bleibt, Lernen weicht aus', self::calTime($e) === '17:00' && substr((string)$st['start_time'], 0, 5) !== '17:00' && !self::hardOverlaps($e), json_encode($st));
        self::check('Regelwerk: Grund steht dabei („hat Vorrang vor Lernen“)', str_contains((string)($lg['reason'] ?? ''), 'Vorrang vor Lernen'), (string)($lg['reason'] ?? ''));
        // Pause-Regel: zwischen hartem Training und langem Lernblock mind. 20 min
        $sEnd = Scheduler::toMin(substr((string)$st['start_time'], 0, 5));
        self::check('Regelwerk: mind. 20 min Pause zwischen Kraft und langem Lernblock', $sEnd >= 18 * 60 + 20 || $sEnd + 60 <= 17 * 60 - 20, substr((string)$st['start_time'], 0, 5));
        // Zurücknehmen → Lernen wieder 17:00, Überschneidung ab dann bewusst erlaubt, kein erneutes Verschieben
        Scheduler::decide((int)$lg['id'], 'undo');
        $again = Scheduler::resolveDay($e, 'Selbsttest');
        $st2 = Db::one('SELECT start_time FROM d3_tms_sessions WHERE id = ?', [$sid]);
        self::check('Regelwerk: Zurücknehmen stellt die alte Zeit her und bleibt so', substr((string)$st2['start_time'], 0, 5) === '17:00' && !$again, json_encode($again));

        // 5) Coach/du willst eine Uhrzeit, die einen Termin überschneidet → abgelehnt, nichts gespeichert
        $f = $d(4);
        Calendar::save(['title' => 'Selbsttest Zahnarzt', 'day' => $f, 'from' => '16:00', 'to' => '17:00', 'location' => 'Praxis']);
        self::trainAt($f, '', 'Kraft', 60);
        $before = self::calTime($f);
        $msg = '';
        try { PlanOps::run([['op' => 'set_time', 'day' => $f, 'session' => 1, 'time' => '16:15']], 'coach', 'Test'); } catch (InvalidArgumentException $ex) { $msg = $ex->getMessage(); }
        self::check('Regelwerk: Coach-Vorschlag über einem Termin wird abgelehnt (mit Grund)', str_contains($msg, 'Regelwerk') && str_contains($msg, 'Zahnarzt') && self::calTime($f) === $before, $msg);
        $msg = '';
        try { PlanOps::run([['op' => 'set_time', 'day' => $f, 'session' => 1, 'time' => '15:50']], 'user', 'Test'); } catch (InvalidArgumentException $ex) { $msg = $ex->getMessage(); }
        self::check('Regelwerk: Wegzeit zählt (15:50 kollidiert mit 25 min Anfahrt)', str_contains($msg, 'Regelwerk'), $msg);

        // 6) Sonntag voll: Zusatztraining hat in der Woche keinen Platz mehr → gestrichen (mit Grund)
        $g = $d(6);
        Calendar::save(['title' => 'Selbsttest Familienfest', 'day' => $g, 'from' => '08:00', 'to' => '22:30']);
        Plan::put($g, 0, Coach::planFromFlat(['plan_kind' => 'Lauf', 'plan_focus' => 'locker', 'plan_intensity' => 'leicht', 'plan_minutes' => 40, 'plan_time' => '',
            'plan_items' => ['Lauf | 40 min locker'], 'reason' => 'Selbsttest']), 'ai');
        Db::run("INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes) VALUES ('plan', ?, 'Lauf · locker', '', ?, ?, 0, 'sport', '')",
            [Plan::uid($g, 0), "$g 10:00:00", "$g 10:40:00"]);
        Scheduler::resolveDay($g, 'Selbsttest');
        $lg = Db::one("SELECT action FROM d3_schedule_log WHERE uid = ? ORDER BY id DESC LIMIT 1", [Plan::uid($g, 0)]);
        self::check('Regelwerk: Sonntag voll – Zusatztraining gestrichen statt überlappt', ($lg['action'] ?? '') === 'gestrichen' && !self::hardOverlaps($g), json_encode($lg));

        // 7) Sommerzeit- und Winterzeit-Wechsel (Tage mit 23 bzw. 25 Stunden)
        foreach (['2028-03-26', '2028-10-29'] as $dst) {
            self::clearDay($dst);
            Calendar::save(['title' => 'Selbsttest Zeitumstellung', 'day' => $dst, 'from' => '10:00', 'to' => '12:00']);
            self::stud($dst, '11:00', 50);
            Scheduler::resolveDay($dst, 'Selbsttest');
            $ov = self::hardOverlaps($dst);
            $t = (string)Db::value("SELECT start_time FROM d3_tms_sessions WHERE day = ? AND title = 'Selbsttest Lernen'", [$dst]);
            self::check("Regelwerk: Zeitumstellung $dst – keine Überschneidung, gültige Uhrzeit", !$ov && ($t === '' || $t >= '12:00:00' || $t <= '09:10:00'), $t . ' ' . implode('; ', $ov));
            self::clearDay($dst);
        }

        // 8) Änderung mitten am Tag: neuer Termin heute → Lernen weicht aus, aber nie in die Vergangenheit
        $today = today();
        $nowMin = (int)now()->format('G') * 60 + (int)now()->format('i');
        if ($nowMin < 20 * 60) {
            $at = Scheduler::hm((int)(ceil(($nowMin + 40) / 5) * 5));
            $sid = self::stud($today, $at, 30, 'Selbsttest Mitten am Tag');
            $to = Scheduler::hm(min(23 * 60 + 50, Scheduler::toMin($at) + 60));
            Calendar::save(['title' => 'Selbsttest Spontan', 'day' => $today, 'from' => $at, 'to' => $to]);
            $st = Db::one('SELECT start_time, status FROM d3_tms_sessions WHERE id = ?', [$sid]);
            $ok = $st['status'] === 'rueckstand' || Scheduler::toMin(substr((string)$st['start_time'], 0, 5)) > $nowMin;
            self::check('Regelwerk: Änderung mitten am Tag – Lernen weicht aus, nicht in die Vergangenheit', $ok && !in_array('Selbsttest Mitten am Tag × Selbsttest Spontan', self::hardOverlaps($today), true), json_encode($st));
        }

        // 9) Zwei eigene Termine dürfen sich überschneiden (hast du selbst so angelegt)
        $h = $d(5);
        Calendar::save(['title' => 'Selbsttest A', 'day' => $h, 'from' => '09:00', 'to' => '10:00']);
        Calendar::save(['title' => 'Selbsttest B', 'day' => $h, 'from' => '09:30', 'to' => '10:30']);
        self::check('Regelwerk: zwei eigene Termine – erlaubt, kein Konflikt', !Scheduler::conflicts($h));

        // 10) Massentest: 2 Durchgänge über alle Tage der nächsten 4 Wochen mit zufälligen Terminen, Schichten, Spielen,
        //     Lernen und Training → nie eine harte Überschneidung mit einem automatisch geplanten Block
        $bad = [];
        $checked = 0;
        foreach ([10, 77] as $seed) {
            mt_srand($seed);
            for ($i = 2; $i <= 27; $i++) {
                $day = (new DateTimeImmutable('today'))->modify("+$i days")->format('Y-m-d');
                self::clearDay($day);
                for ($k = 0, $n = mt_rand(0, 3); $k < $n; $k++) {
                    $s = mt_rand(8, 19) * 60 + mt_rand(0, 3) * 15;
                    $cat = ['termin', 'arbeit', 'football_training', 'termin'][mt_rand(0, 3)];
                    Calendar::save(['title' => "Selbsttest Zufall $k", 'day' => $day, 'from' => Scheduler::hm($s), 'to' => Scheduler::hm(min(22 * 60, $s + mt_rand(1, 6) * 30)), 'category' => $cat,
                        'location' => mt_rand(0, 1) ? 'Ort' : '']);
                }
                for ($k = 0, $n = mt_rand(1, 3); $k < $n; $k++) self::stud($day, Scheduler::hm(mt_rand(9, 20) * 60), [25, 30, 45, 60][mt_rand(0, 3)], "Selbsttest Lernen $k");
                if (mt_rand(0, 1)) self::trainAt($day, mt_rand(0, 1) ? Scheduler::hm(mt_rand(10, 19) * 60) : '', ['Kraft', 'Lauf', 'Yoga/Mobilität'][mt_rand(0, 2)], [30, 45, 60][mt_rand(0, 2)]);
                Scheduler::resolveDay($day, 'Selbsttest');
                $ov = self::hardOverlaps($day);
                if ($ov) $bad[] = "$day: " . implode('; ', $ov);
                $checked++;
                self::clearDay($day);
            }
        }
        self::check("Regelwerk: Massentest $checked zufällige Tage – keine einzige harte Überschneidung", !$bad, implode(' | ', array_slice($bad, 0, 3)));
        foreach (range(0, 6) as $i) self::clearDay($d($i));
    }

    /** 21) Update 9: Lernbereich – Stoff, Prioritäten, Import, SM-2, Plan, Simulation, Test, XP */
    /** Update 10: Wissensbasis – Datei gültig, jeder Buchabschnitt hat ein Thema, Import prüft, Alter-Warnung, Karten-Vorschläge */
    private static function knowledge(): void
    {
        if (!Knowledge::available()) { self::check('Wissensbasis: Tabelle vorhanden', false, 'Migration 10 fehlt'); return; }
        $f = Knowledge::file();
        $v = Knowledge::validate($f);
        self::check('Wissensbasis: mitgelieferte Datei ohne Fehler', !$v['errors'] && !$v['warnings'], implode('; ', array_merge($v['errors'], $v['warnings'])));
        $miss = [];
        foreach (Db::all("SELECT book, code FROM d3_tms_units WHERE kind = 'abschnitt'") as $u) if (Knowledge::importance($u['book'], (string)$u['code']) === null) $miss[] = $u['book'] . ' ' . $u['code'];
        self::check('Wissensbasis: jeder Buchabschnitt hat eine Wichtigkeit', !$miss, implode(', ', array_slice($miss, 0, 5)));
        $noSrc = array_filter($v['data']['topics'], fn($t) => $t[4] >= 4 && !$t[8]);
        self::check('Wissensbasis: wichtige Themen (4–5) haben Quelle und Begründung', !$noSrc && !array_filter($v['data']['topics'], fn($t) => $t[5] === ''), implode(', ', array_column($noSrc, 2)));
        $emoji = preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', json_encode($f, JSON_UNESCAPED_UNICODE));
        self::check('Wissensbasis: keine Emojis', !$emoji);
        self::check('Wissensbasis: Strategien für alle 7 Untertests', !array_diff(array_keys(Tms::SUBTESTS), array_column($v['data']['strategies'], 0)));

        // Import: fehlerhafte Datei wird abgelehnt, alte Version bleibt aktiv
        $bad = $f; $bad['topics'][0][4] = 9; $bad['meta']['date'] = 'gestern';
        $p = Knowledge::import(json_encode($bad), false);
        $rejected = false;
        try { Knowledge::import(json_encode($bad), true); } catch (InvalidArgumentException $e) { $rejected = true; }
        self::check('Wissensbasis: fehlerhafter Import wird abgelehnt', count($p['errors']) >= 2 && $rejected && Knowledge::data()['meta']['version'] === $f['meta']['version']);
        // gültiges, altes Update → aktiv, Warnung wegen Alter, Wichtigkeit wirkt
        $old = $f; $old['meta']['version'] = 'selbsttest'; $old['meta']['date'] = (new DateTimeImmutable('today'))->modify('-200 days')->format('Y-m-d');
        foreach ($old['topics'] as &$t) if ($t[0] === 'mathe' && $t[1] === 'vektor') $t[4] = 5;
        unset($t);
        $r = Knowledge::import(json_encode($old), true);
        $age = Knowledge::age();
        self::check('Wissensbasis: Update wird aktiv, Änderung erkannt, Warnung bei altem Stand', $r['applied'] && Knowledge::importance('mathe', '5.1') === 5
            && in_array('Vektoren', array_column($r['changes'], 'topic'), true) && $age['stale'] && str_contains((string)$age['warning'], 'Monate'));
        $first = (int)Db::value("SELECT id FROM d3_knowledge WHERE version = ? ORDER BY id LIMIT 1", [$f['meta']['version']]);
        Knowledge::activate($first);
        self::check('Wissensbasis: alte Version zurückholen', Knowledge::data()['meta']['version'] === $f['meta']['version'] && Knowledge::importance('mathe', '5.1') === 1);

        // Karten-Vorschläge: übernehmen legt Karten an, zweites Mal nicht doppelt
        $props = Knowledge::cardProposals(['unbedingt']);
        $keys = array_column(array_slice($props, 0, 2), 'key');
        $a = Knowledge::addCards($keys);
        $b = Knowledge::addCards($keys);
        self::check('Wissensbasis: Karten-Vorschläge übernehmen ohne Doppelte', $props && $a['added'] === count($keys) && $b['added'] === 0 && $b['duplicates'] === count($keys)
            && count(Knowledge::cardProposals(['unbedingt'])) === count($props) - count($keys));
        $cc = Knowledge::coachSummary();
        self::check('Wissensbasis: Coach bekommt Kurzfassung', !empty($cc['wichtigste_themen']) && !empty($cc['strategien']));
        Knowledge::reset();
    }

    /** Update 10: Foto-Analyse ohne KI – feste Regeln, Qualitätsprüfung an Testbildern, Sicherheit, Speichern/Melden */
    private static function photo(): void
    {
        if (!PhotoCheck::available()) { self::check('Foto-Analyse: Tabellen vorhanden', false, 'Migration 10 fehlt'); return; }
        $calc = [['2 · 3,5', 7.0], ['0,5·2·10^2', 100.0], ['10^-3 * 5', 0.005], ['4/3·π·2³', 33.51], ['sqrt(16)+1', 5.0], ['-log(10^-7)', 7.0]];
        $bad = array_filter($calc, fn($c) => abs((RuleCheck::calc($c[0]) ?? -1e9) - $c[1]) > 0.01);
        self::check('Regeln: Nachrechnen (Komma, Potenzen, π, Wurzel, log)', !$bad && RuleCheck::calc('1/0') === null && RuleCheck::calc('system()') === null, implode(', ', array_column($bad, 0)));
        self::check('Regeln: Rechenfehler wird erkannt', RuleCheck::recalc('40*3', 150)['ok'] === false && RuleCheck::recalc('40*3', 120)['ok'] === true);
        $units = [['N', 'kg m/s^2', true], ['J/(mol K)', 'J/mol/K', true], ['m/s²', 'N/kg', true], ['mmol/L', 'M', true], ['V', 'W/A', true], ['dpt', '1/m', true], ['J', 'N', false], ['m/s', 's', false]];
        $bu = array_filter($units, fn($u) => RuleCheck::sameUnit($u[0], $u[1])['ok'] !== $u[2]);
        self::check('Regeln: Einheiten vergleichen (abgeleitete Einheiten, Vorsilben)', !$bu && RuleCheck::sameUnit('xyz', 'm')['ok'] === null, implode(', ', array_map(fn($u) => "$u[0]/$u[1]", $bu)));
        $eq = [['2 H2 + O2 -> 2 H2O', true], ['H2 + O2 -> H2O', false], ['Ca(OH)2 + 2 HCl -> CaCl2 + 2 H2O', true], ['MnO4- + 8 H+ + 5 e- -> Mn2+ + 4 H2O', true],
            ['NH3 + H2O ⇌ NH4+ + OH-', true], ['Fe3+ -> Fe2+', false], ['H2SO4 -> 2 H+ + SO4^2-', true], ['N2 + H2 -> NH3', false]];
        $be = array_filter($eq, fn($e) => RuleCheck::balanced($e[0])['ok'] !== $e[1]);
        self::check('Regeln: Reaktionsgleichungen (Klammern, Ionen, Elektronen)', !$be, implode(' | ', array_column($be, 0)));
        self::check('Regeln: Lösungsschlüssel lesen', RuleCheck::answerKey('1A 2 C, 3) d 4: E 10B') === [1 => 'A', 2 => 'C', 3 => 'D', 4 => 'E', 10 => 'B']);
        if (function_exists('imagecreatetruecolor')) {
            require_once D3_PRIVATE . '/tests/PhotoEval.php';
            $q = PhotoEval::qualityOnly();
            $wrong = array_keys(array_filter($q, fn($x) => $x['accepted'] !== $x['expected']));
            self::check('Foto: Qualitätsprüfung an ' . count($q) . ' Testbildern (unscharf, dunkel, klein abgelehnt; gute durch)', !$wrong, implode(', ', $wrong));
        }
        // Sicherheit: Regelverstoß oder "falsch" in Stufe 2 drückt die Sicherheit, ohne Stufe 2 höchstens 60
        $base = ['conf_model' => 90, 'rules' => []];
        self::check('Foto: Sicherheit kombiniert Stufe 1, Stufe 2 und Regeln',
            PhotoCheck::confidence($base + ['check' => ['verdict' => 'ok']], true, true) === 100 && PhotoCheck::confidence($base + ['check' => ['verdict' => 'falsch']], true, true) <= 25
            && PhotoCheck::confidence($base + ['check' => null], false, true) <= 60 && PhotoCheck::confidence(['conf_model' => 90, 'check' => ['verdict' => 'ok'], 'rules' => [['name' => 'Nachrechnen', 'ok' => false]]], true, true) <= 15
            && PhotoCheck::confidence($base + ['check' => ['verdict' => 'ok']], true, false) <= 40);
        // Speichern ohne KI: erfundener, geprüfter Auftrag
        $unit = Db::one("SELECT id, chapter FROM d3_tms_units WHERE kind = 'abschnitt' AND book = 'physik' ORDER BY sort LIMIT 1");
        $items = [['ref' => 'q1', 'kind' => 'frage', 'typ' => 'rechnen', 'frage' => 'Selbsttest: Kraft bei 2 kg und 3 m/s²?', 'optionen' => [], 'loesung' => '6 N', 'erklaerung' => 'F = m · a',
            'formel' => 'F = m · a', 'ausdruck' => '2*3', 'wert' => 6.0, 'einheit' => 'N', 'erwartete_einheit' => 'N', 'conf_model' => 80],
            ['ref' => 'g1', 'kind' => 'gleichung', 'text' => '2 H2 + O2 -> 2 H2O', 'beschreibung' => 'Selbsttest Knallgas', 'formel' => '2 H2 + O2 -> 2 H2O', 'conf_model' => 80]];
        foreach ($items as &$it) { $it['rules'] = PhotoCheck::rules($it); $it['check'] = ['verdict' => 'ok', 'reason' => '', 'fix' => '']; $it['conf'] = PhotoCheck::confidence($it, true, true); $it['take'] = true; }
        unset($it);
        Db::run("INSERT INTO d3_photo_jobs (mode, book, unit_id, label, status, result_json) VALUES ('nat', 'physik', ?, 'Selbsttest', 'pruefen', ?)", [$unit['id'], json_encode(['readable' => true, 'items' => $items])]);
        $jid = (int)Db::pdo()->lastInsertId();
        $needConfirm = false;
        try { PhotoCheck::save($jid, [['ref' => 'q1', 'take' => true]]); } catch (InvalidArgumentException $e) { $needConfirm = str_contains($e->getMessage(), 'Formel'); }
        $r = PhotoCheck::save($jid, [['ref' => 'q1', 'take' => true, 'formel_ok' => true], ['ref' => 'g1', 'take' => true, 'formel_ok' => true]]);
        $q = Db::one("SELECT * FROM d3_tms_questions WHERE frage LIKE 'Selbsttest: Kraft%' ORDER BY id DESC LIMIT 1");
        self::check('Foto: Formel muss bestätigt werden, dann Lernfrage (KI) + Karte gespeichert', $needConfirm && $r['saved']['fragen'] === 1 && $r['saved']['karten'] === 1
            && $q && $q['origin'] === 'foto' && TmsCards::presentQuestion($q)['origin_label'] === 'Lernfrage (KI)' && $q['due'] === today());
        PhotoCheck::feedback($jid, 'q1', 'falsch', 'Selbsttest');
        self::check('Foto: Melden sperrt die gespeicherte Frage und zählt im Genauigkeitsbericht', (int)Db::value('SELECT flagged FROM d3_tms_questions WHERE id = ?', [$q['id']]) === 1
            && (PhotoCheck::report()['total']['n'] ?? 0) >= 1);
        // Probemodus speichert nie
        Db::run("INSERT INTO d3_photo_jobs (mode, book, label, trial, status, result_json) VALUES ('nat', 'physik', 'Selbsttest Probe', 1, 'pruefen', ?)", [json_encode(['readable' => true, 'items' => $items])]);
        $tid = (int)Db::pdo()->lastInsertId();
        $blocked = false;
        try { PhotoCheck::save($tid, [['ref' => 'q1', 'take' => true, 'formel_ok' => true]]); } catch (InvalidArgumentException $e) { $blocked = true; }
        self::check('Foto: Probemodus speichert nichts', $blocked);
        // Simulation: die eingetragene Lösung entscheidet, nicht die KI
        $sim = (new ReflectionMethod(PhotoCheck::class, 'itemsStrategy'));
        $sim->setAccessible(true);
        $its = $sim->invoke(null, ['aufgaben' => [['nr' => 1, 'antwort_foto' => 'B', 'richtig' => true, 'konfidenz' => 90], ['nr' => 2, 'antwort_foto' => 'C', 'richtig' => false, 'konfidenz' => 90]]], [1 => 'A', 2 => 'C', 3 => 'D']);
        $by = array_column($its, 'richtig', 'nr');
        self::check('Foto: Simulation – Lösungsschlüssel schlägt KI, fehlende Aufgabe wird gemeldet', $by[1] === false && $by[2] === true && array_key_exists(3, $by) && $by[3] === null);
    }

    private static function learn(): void
    {
        if (!TmsPlan::available()) { self::check('Lernbereich: Tabellen vorhanden', false, 'Migration 8 fehlt'); return; }
        $units = TmsStoff::all();
        $abs = array_filter($units, fn($u) => $u['kind'] === 'abschnitt');
        $sims = array_filter($units, fn($u) => $u['kind'] === 'simulation');
        self::check('Lernen: Stoff angelegt (4 Nat-Bücher, Abschnitte mit Seiten, Simulationen)', count(array_unique(array_column($abs, 'book'))) === 4 && count($abs) > 80 && count($sims) > 40,
            count($abs) . ' Abschnitte, ' . count($sims) . ' Simulationen');
        $fl = array_filter($sims, fn($u) => $u['subtest'] === 'fl');
        $res = array_filter($sims, fn($u) => $u['reserved']);
        self::check('Lernen: Fakten lernen 24× und Simulationen für Phase C reserviert', count($fl) === 24 && count($res) >= 14, count($fl) . ' FL, ' . count($res) . ' reserviert');
        $bad = array_filter($abs, fn($u) => $u['page_from'] === null || $u['page_to'] === null || $u['page_to'] < $u['page_from']);
        self::check('Lernen: jeder Abschnitt hat gültige Seiten', !$bad, $bad ? implode(', ', array_map(fn($u) => $u['book'] . ' ' . $u['code'], array_slice($bad, 0, 3))) : '');

        // Prioritäten
        $o = Priority::setOrder(['lernen', 'termine', 'arbeit', 'verein', 'kraft', 'yoga', 'zusatz', 'habits']);
        self::check('Prioritäten: Reihenfolge speichern, Lernen schlägt Training', $o[0] === 'lernen' && Priority::outranks('lernen', 'training') && !Priority::outranks('arbeit', 'lernen'));
        self::check('Prioritäten: Arbeit und Fußball zählen als fix', Priority::isFixed(['origin' => 'app', 'category' => 'arbeit', 'fixed' => 1]) && Priority::isFixed(['origin' => 'app', 'category' => 'football_match', 'fixed' => 0]));
        Priority::setOrder(Priority::DEFAULT);

        // Plan (alter TMS-Planer – Phase NW dafür kurz aus; alles wird am Ende zurückgerollt)
        $nwWas = Settings::get('nw_enabled', false);
        Settings::set('nw_enabled', false);
        $r = TmsPlan::generate(today(), 'Selbsttest');
        $first = Db::value("SELECT MIN(day) FROM d3_tms_sessions WHERE status = 'geplant'");
        self::check('Lernplan: wird erzeugt und startet frühestens am Planstart', $r['sessions'] > 200 && $first >= min(Tms::profile()['plan_start'], max(today(), Tms::profile()['plan_start'])), "{$r['sessions']} Einheiten ab $first, {$r['conflicts']} Konflikte");
        $early = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions s JOIN d3_tms_units u ON u.id = s.unit_id WHERE s.kind = 'simulation' AND u.reserved = 1 AND s.day < ? AND (s.ref_json IS NULL OR s.ref_json NOT LIKE '%gp%')", [TmsPlan::PHASE_C]);
        self::check('Lernplan: reservierte Simulationen erst in Phase C', $early === 0, "$early zu früh");
        $long = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind IN ('lesen','wiederholen','einleitung') AND (minutes < 25 OR minutes > 60)");
        self::check('Lernplan: Lerneinheiten 25–60 min', $long === 0, "$long außerhalb");
        $zt = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'zwischentest' AND day = ?", [TmsPlan::ZT_START]);
        self::check('Lernplan: erster Zwischentest am 27.12.2026', today() > TmsPlan::ZT_START || $zt === 1);
        $over = 0;
        foreach (Db::all("SELECT day, SUM(minutes) m FROM d3_tms_sessions WHERE status = 'geplant' AND kind NOT IN ('generalprobe','pause') AND (ref_json IS NULL OR ref_json NOT LIKE '%\"gp\"%') GROUP BY day") as $d) if ((int)$d['m'] > TmsPlan::availOn($d['day']) + 15) $over++;
        self::check('Lernplan: kein Tag über der eingetragenen Lernzeit', $over === 0, "$over Tage zu voll");
        // Update 10: genau die Sonntagsminuten (Ausnahmen: heute, letzte zwei Tage, Generalproben, gemeldete Konflikte)
        $test = Tms::profile()['test_date'];
        $skip = [today(), (new DateTimeImmutable($test))->modify('-1 day')->format('Y-m-d'), (new DateTimeImmutable($test))->modify('-2 days')->format('Y-m-d')];
        foreach (TmsPlan::conflicts() as $c) $skip[] = $c['day'];
        $off = [];
        foreach (Db::all("SELECT day, SUM(minutes) m, MAX(CASE WHEN kind = 'generalprobe' OR ref_json LIKE '%\"gp\"%' THEN 1 ELSE 0 END) gp FROM d3_tms_sessions WHERE day > ? AND status IN ('geplant','erledigt') GROUP BY day", [today()]) as $d) {
            if ($d['gp'] || in_array($d['day'], $skip, true)) continue;
            if ((int)$d['m'] !== TmsPlan::availOn($d['day'])) $off[] = $d['day'] . ': ' . $d['m'] . '/' . TmsPlan::availOn($d['day']);
        }
        self::check('Lernplan: jeder Tag genau mit der eingetragenen Lernzeit gefüllt', !$off, implode(', ', array_slice($off, 0, 4)));
        $drill = Db::one("SELECT ref_json FROM d3_tms_sessions WHERE kind = 'strategie' AND status = 'geplant' LIMIT 1");
        $simRef = Db::one("SELECT ref_json FROM d3_tms_sessions WHERE kind = 'simulation' AND status = 'geplant' AND ref_json NOT LIKE '%\"gp\"%' LIMIT 1");
        $readRef = Db::one("SELECT ref_json FROM d3_tms_sessions WHERE kind = 'lesen' AND ref_json LIKE '%importance%' LIMIT 1");
        $dj = $drill ? json_decode((string)$drill['ref_json'], true) : [];
        $sj = $simRef ? json_decode((string)$simRef['ref_json'], true) : [];
        self::check('Lernblöcke konkret: Strategie-Training mit Schritten, Simulation als NACHBAU, Lesen mit Wichtigkeit', !empty($dj['steps']) && ($sj['label'] ?? '') === 'NACHBAU' && $readRef !== null);
        // Freitext → Minuten/Fenster
        $p = TmsPlan::parseAvail('Mo 90, Di 17-18:30, Mi 1,5 h, Sa frei, So 2 Stunden');
        $p2 = TmsPlan::parseAvail('Mo–Fr 60, Wochenende 3h');
        self::check('Lernzeit-Text: „Mo 90, Di 17-18:30, Mi 1,5 h, Sa frei, So 2 Stunden“ verstanden', $p['avail'] === [1 => 90, 2 => 80, 3 => 90, 6 => 0, 7 => 120] && $p['windows'] === [2 => ['17:00', '18:30']] && !$p['unparsed']
            && $p2['avail'] === [1 => 60, 2 => 60, 3 => 60, 4 => 60, 5 => 60, 6 => 180, 7 => 180], json_encode($p['avail']) . ' ' . json_encode($p2['avail']));
        $pre = Coach::availPrefill('Lernzeit nächste Woche: Mo 60, Di frei');
        self::check('Coach-Chat: Lernzeiten werden als Vorschlag fürs Formular erkannt (ohne KI, nichts gespeichert)', $pre !== null && $pre['prefill']['avail'] === [1 => 60, 2 => 0] && Coach::availPrefill('Samstag 15 Uhr Spiel') === null);
        $saved = Settings::get('tms_plan', []);
        $mon = (new DateTimeImmutable('monday next week'))->format('Y-m-d');
        TmsPlan::setWeekAvail($mon, [2 => 80], [2 => ['17:00', '18:30']]);
        $tue = (new DateTimeImmutable($mon))->modify('+1 day')->format('Y-m-d');
        self::check('Lernfenster nur für eine Woche (Di 17:00–18:30), Folgewoche wieder normal', TmsPlan::windowOn($tue) === ['17:00', '18:30'] && TmsPlan::availOn($tue) === 80
            && TmsPlan::windowOn((new DateTimeImmutable($tue))->modify('+7 days')->format('Y-m-d')) === TmsPlan::settings()['windows'][2]);
        Settings::set('tms_plan', $saved);

        // Import aus dem Claude-Chat
        $lesen = Db::one("SELECT * FROM d3_tms_sessions WHERE kind = 'lesen' AND status = 'geplant' ORDER BY day, start_time LIMIT 1");
        $json = "```json\n" . json_encode(['fach' => 'Test', 'fragen' => [['typ' => 'mc', 'frage' => 'Selbsttest-Frage XY?', 'optionen' => ['A1', 'B1', 'C1', 'D1'], 'loesung' => 'B1', 'erklaerung' => 'weil']],
            'karten' => [['art' => 'begriff', 'vorne' => 'Selbsttest-Begriff XY', 'hinten' => 'Erklärung']]]) . "\n```";
        $pv = TmsCards::parse($json, $lesen['book']);
        $imp = TmsCards::import((int)$lesen['id'], $json);
        $pv2 = TmsCards::parse($json, $lesen['book']);
        self::check('Import: JSON aus dem Chat (auch mit ```), Doppelte erkannt', $pv['count']['questions'] === 1 && $pv['count']['cards'] === 1 && $imp['questions'] === 1 && $pv2['count']['dup_q'] === 1 && $pv2['count']['dup_c'] === 1);
        $err = '';
        try { TmsCards::parse('kein json', 'bio'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        self::check('Import: ungültige Antwort gibt verständliche Meldung', $err !== '', $err);

        // SM-2 und Tippfehler
        $a = TmsCards::sm2(['ef' => 2.5, 'reps' => 0, 'interval_d' => 0], 4);
        $b = TmsCards::sm2(['ef' => $a['ef'], 'reps' => $a['reps'], 'interval_d' => $a['interval_d']], 4);
        $c = TmsCards::sm2(['ef' => $b['ef'], 'reps' => $b['reps'], 'interval_d' => $b['interval_d']], 1);
        self::check('Karteikarten: SM-2 (1 Tag, 6 Tage, bei Fehler zurück auf 1)', $a['interval_d'] === 1 && $b['interval_d'] === 6 && $c['interval_d'] === 1 && $c['reps'] === 0);
        self::check('Schreiben: kleiner Tippfehler zählt als richtig', TmsCards::similar('Mitochondirum', 'Mitochondrium')['ok'] && !TmsCards::similar('Ribosom', 'Mitochondrium')['ok']);

        // Test (Übung) mit Auswertung
        $q = TmsCards::startQuiz('uebung', null, ['n' => 5]);
        $qid = $q['items'][0]['id'];
        $opt = array_search('B1', $q['items'][0]['optionen'], true);
        $ans = TmsCards::quizAnswer($q['id'], $qid, ['option' => $opt === false ? 0 : $opt]);
        $fin = TmsCards::finishQuiz($q['id']);
        self::check('Test: Antwort automatisch bewertet und ausgewertet', $fin['status'] === 'fertig' && isset($fin['result']['pct']) && ($opt === false || $ans['answer']['ok']));

        // Simulation eintragen → Ampel/Prognose
        $sim = Db::one("SELECT id FROM d3_tms_sessions WHERE kind = 'simulation' AND status = 'geplant' ORDER BY day LIMIT 1");
        if ($sim) {
            $done = TmsPlan::complete((int)$sim['id'], ['correct' => 15, 'total' => 20, 'wrong' => [2, 5, 9, 11, 19], 'used_min' => 50]);
            self::check('Simulation: Ergebnis gespeichert (15/20, falsche Nummern)', ($done['session']['result']['pct'] ?? 0) === 75 && count($done['session']['result']['wrong']) === 5);
        }
        $x1 = TmsGame::award('selbsttest', 'x1', 5);
        $x2 = TmsGame::award('selbsttest', 'x1', 5);
        self::check('XP: werden pro Anlass nur einmal vergeben', $x1 !== null && $x2 === null);
        $f = TmsScore::forecast();
        self::check('Prognose: Punkte von 156 mit Bandbreite', $f['total'] === 156 && $f['low'] <= $f['points'] && $f['points'] <= $f['high']);
        Settings::set('nw_enabled', $nwWas);
        self::nw();
        self::nwLearn();
        // Update 11: stabiler, lückenloser Plan (Regression, Stabilität, 8 Prüfregeln, Datenerhalt, Fehlerfälle, Sperre, 5 Zufallspläne)
        require_once D3_PRIVATE . '/tests/NwStabil.php';
        foreach (NwStabil::run(5) as $t) self::check('Plan U11: ' . $t['name'], $t['ok'], $t['detail']);
    }

    /** 21) Update 11: Lernphase Naturwissenschaft – freie Tage, Import, Planer */
    private static function nw(): void
    {
        if (!class_exists('NwPlan') || !NwPlan::available()) { self::check('Lernphase NW: Tabellen vorhanden', false, 'Migration 11 fehlt'); return; }
        NwImport::$noBackup = true;
        Settings::set('nw_enabled', true);
        $st0 = (array)Settings::get('nw', []);
        Settings::set('nw', array_merge($st0, ['start' => '2026-12-17', 'end' => '2027-02-14', 'phase1_end' => null, 'day_cap' => 0, 'reserve_days' => 3, 'subtest_min' => 25, 'subtest_from' => '2027-01-11', 'test_min' => 20,
            'repair_min' => 6, 'repair_cap' => 120, 'pensum_buffer' => 0.08, 'sunday_min' => 60, 'min_per_page' => 4.0, 'factors' => [], 'order' => [], 'upload_limit' => null]));
        Settings::set('nw_mpp_cal', null);
        Db::run('DELETE FROM d3_free_days');
        NwPlan::seedFreeDays();

        // Zeit (Teil 1): 17.12.–13.2. = 59 Kalendertage, 8 Sonntage, 6 freie Tage → 45 Lerntage (15 bis 9.1., 30 ab 11.1.), Abschlusstest 14.2.
        $c = NwPlan::countDays('2026-12-17');
        $before = count(array_filter($c['lern_days'], fn($d) => $d <= '2027-01-09'));
        $after = count(array_filter($c['lern_days'], fn($d) => $d >= '2027-01-11'));
        $sundays = []; for ($d = new DateTimeImmutable('2026-12-17'); $d->format('Y-m-d') <= '2027-02-13'; $d = $d->modify('+1 day')) if ($d->format('N') === '7') $sundays[] = $d->format('j.n.');
        self::check('NW Zeit: 59 Kalendertage, 8 Sonntage, 6 freie Tage → 45 Lerntage (15 bis 9.1., 30 ab 11.1.), Abschluss 14.2.',
            $c['calendar'] - $c['final'] === 59 && $c['sonntag'] === 8 && $c['frei'] === 6 && $c['lern'] === 45 && $before === 15 && $after === 30 && $c['final'] === 1
            && implode(',', $sundays) === '20.12.,27.12.,3.1.,10.1.,17.1.,24.1.,31.1.,7.2.', "{$c['lern']} / {$c['sonntag']} / {$c['frei']} · $before + $after");
        NwPlan::setFreeDay('2026-12-31', false);
        $c2 = NwPlan::countDays('2026-12-17');
        NwPlan::setFreeDay('2026-12-31', true);
        NwPlan::setFreeDay('2027-01-20', true, 'Krank');
        $c3 = NwPlan::countDays('2026-12-17');
        NwPlan::setFreeDay('2027-01-20', false);
        $c4 = NwPlan::countDays('2026-12-17');
        self::check('NW Zeit: freie Tage hinzufügen und entfernen (31.12. als Lerntag → 46, eigener freier Tag → 44, zurück → 45)', $c2['lern'] === 46 && $c3['lern'] === 44 && $c4['lern'] === 45, "{$c2['lern']} / {$c3['lern']} / {$c4['lern']}");
        self::check('NW Zeit: Tagesarten (So 20.12., frei 24.12., Abschluss 14.2., außerhalb 15.2.)', NwPlan::dayType('2026-12-20') === 'sonntag' && NwPlan::dayType('2026-12-24') === 'frei'
            && NwPlan::dayType('2027-02-14') === 'final' && NwPlan::dayType('2027-02-15') === 'aus' && NwPlan::lastNewDay() === '2027-02-13');
        $res = NwPlan::reserveDays();
        $thirds = array_map(fn($d) => min(2, intdiv(array_search($d, $c['lern_days'], true), 15)), $res);
        self::check('NW Zeit: 3 Reserve-Samstage, gleichmäßig verteilt (einer je Drittel)', count($res) === 3 && !array_filter($res, fn($d) => (new DateTimeImmutable($d))->format('N') !== '6' || NwPlan::dayType($d) !== 'lern')
            && $thirds === [0, 1, 2], implode(', ', $res));

        // Verteilung (reine Rechnung)
        $p1 = NwPlan::partition([['est' => 10], ['est' => 10], ['est' => 10], ['est' => 40]], ['a' => 50, 'b' => 50]);
        $p2 = NwPlan::partition([['est' => 90]], ['a' => 60]);
        self::check('NW Planer: Verteilung minimiert die höchste Tageslast, Reihenfolge bleibt', $p1['ok'] && $p1['days'] === ['a' => [0, 1, 2], 'b' => [3]] && abs($p1['ratio'] - 0.8) < 0.01 && !$p2['ok'],
            'Quote ' . round($p1['ratio'], 3));
        $cal = NwPlan::calibrate([4, 4, 4, 20]); $cal2 = NwPlan::calibrate([3, 5, 4, 6, 30]);
        self::check('NW Kalibrierung: Median je Fach, Ausreißer zählen nicht (4, 4, 4, 20 → 4,0; 3, 5, 4, 6, 30 → 5,0)', $cal['mpp'] === 4.0 && $cal2['mpp'] === 5.0 && NwPlan::calibrate([])['mpp'] === 4.0, json_encode([$cal, $cal2]));

        // Import: Fehler mit Zeilennummern (CSV)
        $csv = "fach;buch;kapitel_nr;kapitel_titel;kapitel_relevanz;unterkapitel_titel;seite_von;seite_bis\n"
            . "Testfach;Buch;1;Eins;;A;10;12\nTestfach;Buch;1;Eins;;B;12;14\nTestfach;Buch;1;Eins;;C;17;16\nTestfach;Buch;1;Eins;5;D;x;20\nTestfach;Buch;2;Zwei\n";
        $pv = NwImport::preview($csv);
        $all = implode(' | ', $pv['errors']);
        self::check('NW Import: Überlappung, „bis vor von“, keine Zahl, Relevanz, zu wenige Spalten – mit Zeile', !$pv['ok'] && str_contains($all, 'Zeile 3') && str_contains($all, 'überschneidet')
            && str_contains($all, 'Zeile 4') && str_contains($all, 'Zeile 5') && str_contains($all, 'Zeile 6') && str_contains($all, 'Relevanz'), mb_substr($all, 0, 160));
        $gap = NwImport::preview("fach,kapitel_nr,unterkapitel_titel,seite_von,seite_bis\nT,1,A,1,5\nT,1,B,8,9\n");
        self::check('NW Import: Seitenlücke im Kapitel wird gemeldet', !$gap['ok'] && str_contains(implode(' ', $gap['errors']), 'Seitenlücke S. 6–7'));
        $err = '';
        try { NwImport::preview($csv, true); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        self::check('NW Import: fehlerhafter Import wird nicht übernommen', $err !== '');
        // JSON-Format der Lernplan-Datei: einzelnes Fach-Objekt, lernen:false, relevanz:null, seite_bis:null, Zusatzfelder
        $j = json_encode(['fach' => 'Testfach', 'buch' => 'B', 'phase' => 'NW', 'hinweis' => 'egal', 'kapitel' => [
            ['nr' => 1, 'titel' => 'Einleitung', 'relevanz' => null, 'seite_von' => 7, 'seite_bis' => 8, 'lernen' => false, 'unterkapitel' => [['nr' => 1, 'titel' => 'Einleitung', 'seite_von' => 7, 'seite_bis' => 8]]],
            ['nr' => 2, 'titel' => 'Zelle', 'relevanz' => 3, 'seite_von' => 9, 'seite_bis' => 20, 'unterkapitel' => [['nr' => 1, 'titel' => 'Aufbau', 'seite_von' => 9, 'seite_bis' => 14, 'hinweis' => 'x'],
                ['nr' => 2, 'titel' => 'Teilung', 'seite_von' => 15, 'seite_bis' => null]]]]]);
        $jp = NwImport::preview($j);
        self::check('NW Import: JSON-Fachobjekt, „lernen: false“ nicht gezählt, fehlendes Seitenende als Hinweis mit Fach/Kapitel/Unterkapitel', $jp['ok'] && $jp['summary']['not_learned'] === 1
            && $jp['summary']['end_missing'] === 1 && $jp['summary']['units'] === 1 && $jp['summary']['pages'] === 6 && str_contains(implode(' ', $jp['warnings']), '„Testfach“ › Kapitel 2 „Zelle“ › Unterkapitel 2 „Teilung“'),
            json_encode($jp['summary']['units']) . ' / ' . mb_substr(implode(' ', $jp['warnings']), 0, 120));
        $bad = NwImport::preview(json_encode(['faecher' => [['fach' => 'T', 'kapitel' => [['nr' => 1, 'titel' => 'K', 'unterkapitel' => [['nr' => 1, 'titel' => 'U', 'seite_von' => 5, 'seite_bis' => 'x']]]]]]]));
        self::check('NW Import: Fehlermeldung nennt Fach, Kapitel und Unterkapitel', !$bad['ok'] && str_contains(implode(' ', $bad['errors']), '„T“ › Kapitel 1 „K“ › Unterkapitel 1 „U“'), implode(' ', $bad['errors']));

        // Die echte Lernplan-Datei (810 Seiten) – sonst der vorhandene Stoff
        $file = D3_PRIVATE . '/data/lernplan-naturwissenschaften.json';
        $real = is_file($file);
        $json = $real ? (string)file_get_contents($file) : NwImport::fromStoff();
        $a = NwImport::preview($json, true, $real ? 'import' : 'stoff');
        $units = NwPlan::units();
        $total = array_sum(array_map(fn($u) => $u['pages'], $units));
        if ($real) self::check('NW Import: Lernplan-Datei → 810 Seiten, 119 Unterkapitel, längstes 25 Seiten, Einleitungen nicht geplant', !empty($a['applied']) && $a['summary']['pages'] === 810 && $a['summary']['units'] === 119
            && $a['summary']['longest'] === 25 && $a['summary']['not_learned'] === 4 && count($units) === 119 && $total === 810, count($units) . " Unterkapitel, $total Seiten");
        else self::check('NW Import: vorhandener Stoff übernommen (Lernplan-Datei fehlt)', !empty($a['applied']) && $units && $total === $a['summary']['pages'], count($units) . " Unterkapitel, $total Seiten");
        $u0 = $units[0];
        $cnt = (int)Db::value('SELECT COUNT(*) FROM d3_nw_units');
        Db::run("UPDATE d3_nw_units SET status = 'teil', pages_done_to = ? WHERE id = ?", [$u0['page_from'], $u0['id']]);
        $b = NwImport::preview($json, true, $real ? 'import' : 'stoff');
        $afterU = Db::one('SELECT status, pages_done_to FROM d3_nw_units WHERE id = ?', [$u0['id']]);
        self::check('NW Import: erneuter Import behält Fortschritt, keine Dubletten', $b['summary']['new'] === 0 && $afterU['status'] === 'teil' && (int)$afterU['pages_done_to'] === (int)$u0['page_from'] && (int)Db::value('SELECT COUNT(*) FROM d3_nw_units') === $cnt);
        Db::run("UPDATE d3_nw_units SET status = 'offen', pages_done_to = NULL WHERE id = ?", [$u0['id']]);

        // Upload-Limit
        $maxP = (int)Db::value('SELECT MAX(page_to - page_from + 1) FROM d3_nw_units WHERE active = 1 AND learn = 1');
        self::check('NW Upload-Limit = längstes Unterkapitel + 3' . ($real ? ' (25 + 3 = 28)' : ''), NwPlan::uploadLimit()['limit'] === $maxP + 3 && (!$real || NwPlan::uploadLimit()['limit'] === 28), NwPlan::uploadLimit()['limit'] . ' Fotos');

        // Plan ab 17.12. mit festen Zeiten (Mo–Fr 150, Sa 180, So 90)
        $tp = Settings::get('tms_plan', []);
        $tpT = $tp; $tpT['week_avail'] = []; $tpT['avail'] = [1 => 150, 2 => 150, 3 => 150, 4 => 150, 5 => 150, 6 => 180, 7 => 90];
        Settings::set('tms_plan', $tpT);
        Db::run("DELETE FROM d3_tms_sessions WHERE day >= '2026-12-17' AND (fix = 1 OR kind LIKE 'nw\\_%')");
        NwPlan::$fresh = true; NwPlan::generate('Selbsttest', '2026-12-17'); NwPlan::$fresh = false;
        $rows = Db::all('SELECT p.*, u.sort usort, u.subject_id FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.day >= ? ORDER BY p.day, p.id', ['2026-12-17']);
        $bad = array_filter($rows, fn($x) => NwPlan::dayType($x['day']) !== 'lern' || $x['day'] > '2027-02-13');
        self::check('NW Planer: kein neuer Stoff an Sonntagen, freien Tagen oder am 14.2.', $rows && !$bad, count($bad) . ' falsch, z. B. ' . ($bad ? reset($bad)['day'] : '-'));
        $sum = array_sum(array_map(fn($x) => $x['page_to'] - $x['page_from'] + 1, $rows));
        self::check('NW Planer: Summe der Seiten im Plan = Summe im Import' . ($real ? ' (810)' : ''), $sum === $total, "$sum / $total");
        $order = array_column($rows, 'usort');
        $sorted = $order; sort($sorted);
        $subjSeq = array_values(array_unique(array_column($rows, 'subject_id')));
        self::check('NW Planer: Reihenfolge stimmt, Fächer nicht gemischt', $order === $sorted && $subjSeq === array_values(array_unique(array_map(fn($u) => $u['subject_id'], NwPlan::units()))));
        $split = (int)NwPlan::settings()['split_min'];
        $torn = array_filter($rows, function ($x) use ($split) { if ((int)$x['part_of'] === 1) return false; $u = NwPlan::unit((int)$x['unit_id']); return $u['pages'] * $u['factor'] * NwPlan::SPLIT_MPP <= $split; });
        $splitUnits = count(array_unique(array_map(fn($x) => $x['unit_id'], array_filter($rows, fn($x) => (int)$x['part_of'] > 1))));
        self::check('NW Planer: keine zerrissenen Unterkapitel (feste Regel: geteilt nur über ' . $split . ' min Grundaufwand)' . ($real ? ', bei deiner Datei genau 1' : ''), !$torn && (!$real || $splitUnits === 1), count($torn) . " unnötig geteilt, $splitUnits Unterkapitel geteilt");
        $freeSess = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind LIKE 'nw\\_%' AND day IN ('2026-12-24','2026-12-25','2026-12-26','2026-12-31','2027-01-01','2027-01-06')");
        $sun = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_sonntag' AND day >= '2026-12-20' AND day <= '2027-02-07'");
        $sunLen = (int)Db::value("SELECT MAX(minutes) FROM d3_tms_sessions WHERE kind = 'nw_sonntag' AND day >= '2026-12-20'");
        $fin = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_final' AND day = '2027-02-14'");
        self::check('NW Planer: freie Tage ohne Einheiten, 8 Sonntagstests (60 min), großer Abschlusstest am 14.2.', $freeSess === 0 && $sun === 8 && $sunLen === 60 && $fin === 1, "frei $freeSess, Sonntage $sun ($sunLen min), Abschluss $fin");
        $over = [];
        foreach (Db::all("SELECT day, SUM(minutes) m FROM d3_tms_sessions WHERE kind LIKE 'nw\\_%' AND status = 'geplant' AND day >= '2026-12-17' GROUP BY day") as $d) if ((int)$d['m'] > TmsPlan::availOn($d['day'])) $over[] = $d['day'];
        $testAfter = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions t JOIN d3_tms_sessions l ON l.day = t.day AND l.kind = 'nw_lernen' AND l.start_time > t.start_time WHERE t.kind = 'nw_test' AND t.day >= '2026-12-17'");
        $tests = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_test' AND minutes >= 20 AND day >= '2026-12-17'");
        self::check('NW Planer: kein Tag über der eingetragenen Zeit, täglich mindestens 20 min Test nach dem Lernen', !$over && $testAfter === 0 && $tests === 45, implode(', ', array_slice($over, 0, 3)) . " / $testAfter zu früh / $tests Tests");
        $sub = Db::all("SELECT day FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND day >= '2026-12-17' ORDER BY day");
        $subDays = array_column($sub, 'day');
        $wk = []; foreach (Db::all("SELECT day, subtest FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND day BETWEEN '2027-01-11' AND '2027-01-16'") as $x) $wk[] = $x['subtest'];
        self::check('NW Untertests: nur ab 11.1., an jedem Lerntag (30), 25 min, jeder Untertest einmal pro Woche', count($subDays) === 30 && min($subDays) >= '2027-01-11'
            && (int)Db::value("SELECT MIN(minutes) FROM d3_tms_sessions WHERE kind = 'nw_untertest'") >= 25 && count(array_unique($wk)) === 6, count($subDays) . ' Blöcke, Woche 11.1.: ' . implode(',', $wk));
        $resLearn = (int)Db::value('SELECT COUNT(*) FROM d3_nw_plan WHERE day IN (' . implode(',', array_map(fn($d) => "'$d'", $res)) . ')');
        $last = (array)Settings::get('nw_last', []);
        self::check('NW Planer: Reserve-Samstage bleiben frei für Reparatur, wenn die Zeit reicht', $last['ok'] && $resLearn === 0 && (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_reparatur'") === 3, "Stoff an Reserve-Tagen: $resLearn");

        // Selbst geteilter/verschobener Block wird nicht überschrieben
        $mv = Db::one("SELECT id, day, minutes, ref_json FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND day > '2026-12-20' ORDER BY day, start_time LIMIT 1");
        Db::run('UPDATE d3_tms_sessions SET fix = 1, minutes = ? WHERE id = ?', [(int)$mv['minutes'] + 15, $mv['id']]);
        NwPlan::generate('Selbsttest fix', '2026-12-17');
        $still = Db::one('SELECT minutes, fix FROM d3_tms_sessions WHERE id = ?', [$mv['id']]);
        $mvUnit = (int)json_decode((string)$mv['ref_json'], true)['unit_id'];
        $mvPart = NwPlan::partIdForRef((array)json_decode((string)$mv['ref_json'], true));
        $twice = Db::all("SELECT day FROM d3_nw_plan WHERE part_id = ? AND status = 'geplant'", [$mvPart]);
        self::check('NW Planer: deine Änderung im Kalender (länger gezogen) bleibt, Teil genau einmal im Plan (am Tag deines Blocks)', $still && (int)$still['minutes'] === (int)$mv['minutes'] + 15 && count($twice) === 1 && $twice[0]['day'] === $mv['day'], json_encode($still) . ' / ' . count($twice) . 'x');
        Db::run('DELETE FROM d3_tms_sessions WHERE id = ?', [$mv['id']]);

        // Verpasster Tag → Neuverteilung ab dem nächsten Tag
        NwPlan::generate('Selbsttest', '2026-12-17');
        $rows = Db::all('SELECT * FROM d3_nw_plan WHERE day >= ? ORDER BY day, id', ['2026-12-17']);
        $firstUnit = (int)$rows[0]['unit_id'];
        NwPlan::generate('Selbsttest verpasst', '2026-12-18');
        $rows2 = Db::all('SELECT * FROM d3_nw_plan WHERE day >= ? ORDER BY day, id', ['2026-12-18']);
        $sum2 = array_sum(array_map(fn($x) => $x['page_to'] - $x['page_from'] + 1, $rows2));
        self::check('NW Planer: verpasster Tag → Stoff wird ab dem nächsten Lerntag neu verteilt, nichts fehlt', $rows2 && (int)$rows2[0]['unit_id'] === $firstUnit && $rows2[0]['day'] >= '2026-12-18' && $sum2 === $total, "$sum2 / $total Seiten ab {$rows2[0]['day']}");

        // Unmögliche Lage → Warnung mit neuem Enddatum, kein Stoff fällt still weg
        $tp2 = $tpT; $tp2['avail'] = [1 => 75, 2 => 75, 3 => 75, 4 => 75, 5 => 75, 6 => 75, 7 => 60];
        Settings::set('tms_plan', $tp2);
        NwPlan::generate('Selbsttest zu wenig Zeit', '2026-12-17');
        $warn = array_values(array_filter(NwPlan::warnings(), fn($w) => ($w['type'] ?? '') === 'zu_voll'));
        $last = (array)Settings::get('nw_last', []);
        $planned = (int)Db::value("SELECT SUM(page_to - page_from + 1) FROM d3_nw_plan WHERE day >= '2026-12-17'");
        self::check('NW Planer: zu wenig Zeit → ehrliche Warnung mit neuem Enddatum und Optionen', $warn && !empty($last['new_end']) && $last['new_end'] > '2027-02-13' && $last['left'] > 0
            && str_contains($warn[0]['text'], 'Optionen') && str_contains($warn[0]['text'], (new DateTimeImmutable($last['new_end']))->format('j.n.Y')) && $planned < $total, ($last['new_end'] ?? '-') . ", {$last['left']} offen");
        Settings::set('tms_plan', $tp);

        // Wochenpensum (Teil 5) – Beispiel auf die Minute
        $fake = fn(int $id, int $min) => ['unit' => ['id' => $id, 'code' => "1.$id", 'title' => "U$id", 'subject' => 'Bio'], 'est' => (float)$min, 'part_no' => 1, 'part_of' => 1];
        $soll = ['days' => ['2027-01-11' => [$fake(1, 90)], '2027-01-12' => [$fake(2, 85)], '2027-01-13' => [$fake(3, 90)], '2027-01-14' => [$fake(4, 80)], '2027-01-15' => [$fake(5, 85)], '2027-01-16' => [$fake(6, 90)]]];
        $pm = NwPlan::pensum('2027-01-11', $soll, ['rot' => 6, 'gelb' => 4]);
        $bd = $pm['breakdown'];
        self::check('NW Pensum: 520 Stoff + 120 Tests + 150 Untertests + 60 Reparatur + 68 Puffer = 918 Min (15 Std 18 Min)', $bd === ['stoff' => 520, 'tests' => 120, 'untertests' => 150, 'reparatur' => 60, 'puffer' => 68]
            && $pm['total'] === 918 && array_sum($bd) === $pm['total'] && str_contains($pm['text'], '= 918 Min, etwa 15 Std 18 Min'), $pm['text']);
        $pX = NwPlan::pensum('2026-12-21', ['days' => []], ['rot' => 0, 'gelb' => 0]);
        $pY = NwPlan::pensum('2027-01-04', ['days' => []], ['rot' => 0, 'gelb' => 0]);
        $pC = NwPlan::pensum('2027-01-11', $soll, ['rot' => 40, 'gelb' => 0]);
        self::check('NW Pensum: freie Tage zählen nicht, Untertests erst ab 11.1., Reparatur gedeckelt', $pX['learn_days'] === 3 && $pX['breakdown']['tests'] === 60 && $pX['breakdown']['untertests'] === 0
            && $pY['learn_days'] === 5 && $pY['breakdown']['untertests'] === 0 && $pC['breakdown']['reparatur'] === 120, "{$pX['learn_days']} / {$pY['learn_days']} / {$pC['breakdown']['reparatur']}");
        $wk = NwPlan::week('2027-01-11', [1 => 100, 2 => 100, 3 => 100, 4 => 100, 5 => 100, 6 => 100], $soll, ['rot' => 6, 'gelb' => 4]);
        $ok = NwPlan::week('2027-01-11', [1 => 160, 2 => 160, 3 => 160, 4 => 160, 5 => 160, 6 => 160], $soll, ['rot' => 6, 'gelb' => 4]);
        self::check('NW Pensum: Defizit wird gemeldet (rutschende Unterkapitel, Enddatum), genug Zeit = grün', $wk['deficit'] === 318 && $wk['ampel'] === 'rot' && count($wk['slip']) >= 3 && $wk['end_note'] !== ''
            && $ok['ampel'] === 'gruen' && $ok['deficit'] === 0, "Defizit {$wk['deficit']}, " . count($wk['slip']) . ' rutschen');
        // Seitenprüfung beim Foto-Upload (ohne KI)
        $pg = fn($seq, $page, $st = 'ok', $sha = '') => ['seq' => $seq, 'page' => $page, 'status' => $st, 'sha1' => $sha ?: sha1("x$seq")];
        $ck = NwUpload::check(10, 15, [$pg(1, 13), $pg(2, 10), $pg(3, 11), $pg(4, 11), $pg(5, 40), $pg(6, null, 'neu_foto'), $pg(7, 15), $pg(8, 15, 'ok', sha1('x7'))]);
        self::check('NW Upload: fehlende (12, 14), doppelte, fremde, unlesbare Seiten und Reihenfolge erkannt', $ck['missing'] === [12, 14] && $ck['ranges'] === '12, 14'
            && array_column($ck['duplicates'], 'seq') === [4, 8] && $ck['foreign'] === [['seq' => 5, 'page' => 40]] && $ck['unreadable'] === [6] && !$ck['order_ok'] && !$ck['complete'], json_encode($ck));
        $ok = NwUpload::check(10, 12, [$pg(1, 10), $pg(2, 11), $pg(3, 12)]);
        $wait = NwUpload::check(10, 11, [$pg(1, 10), $pg(2, null, 'neu')]);
        self::check('NW Upload: vollständiger Satz ok, wartende Fotos zählen nicht als fehlend-geprüft', $ok['complete'] && $ok['order_ok'] && !$wait['complete'] && $wait['pending'] === [2] && NwUpload::ranges([3, 4, 5, 9]) === '3–5, 9');
        NwImport::$noBackup = false;
    }

    /** 19b) Update 11 f–k: Analyse übernehmen, Karten, Übungsfragen, Wiederholung, Tests, Wissenskarte (ohne KI) */
    private static function nwLearn(): void
    {
        if (!class_exists('NwCards') || !NwAnalysis::available()) { self::check('NW Karten: Tabellen vorhanden', false, 'Migration 12 fehlt'); return; }
        NwImport::$noBackup = true;
        Settings::set('nw_enabled', true);
        $units = NwPlan::units();
        if (count($units) < 3) { self::check('NW Karten: Testdaten vorhanden', false, count($units) . ' Unterkapitel'); return; }
        $ids = array_map(fn($u) => (int)$u['id'], array_slice($units, 0, 3));
        $in = implode(',', $ids);
        Db::run("DELETE FROM d3_nw_answers WHERE unit_id IN ($in)");
        Db::run("DELETE FROM d3_nw_questions WHERE unit_id IN ($in)");
        Db::run("DELETE FROM d3_nw_cards WHERE unit_id IN ($in)");
        Db::run("DELETE FROM d3_nw_items WHERE unit_id IN ($in)");
        Db::run("DELETE FROM d3_nw_goals WHERE unit_id IN ($in)");
        Db::run("UPDATE d3_nw_chapters SET relevance = NULL, relevance_src = 'unbekannt' WHERE id IN (SELECT chapter_id FROM d3_nw_units WHERE id IN ($in))");
        Settings::set('nw_relmap', []);
        [$uA, $uB, $uC] = $ids;
        $pA = NwPlan::unit($uA);

        // Wiederholungsabstände je Relevanz (Lerntage, ohne freie Tage)
        $gaps = function (int $rel) {
            $c = ['relevance' => $rel, 'sr_stage' => 0]; $day = '2027-01-11'; $out = [];
            for ($i = 0; $i < 6; $i++) { $n = NwCards::schedule($c, 'richtig', $day); $out[] = (int)(new DateTimeImmutable($day))->diff(new DateTimeImmutable($n['due']))->days; $day = $n['due']; $c['sr_stage'] = $n['sr_stage']; }
            return $out;
        };
        $g3 = $gaps(3); $g2 = $gaps(2); $g1 = $gaps(1);
        $capd = NwCards::schedule(['relevance' => 2, 'sr_stage' => 4], 'richtig', '2027-04-20');
        self::check('NW Wiederholung (Update 13): Abstände 1, 3, 7, 14, 30 Tage, nie nach dem 7.5.2027', array_slice($g3, 0, 5) === [1, 3, 7, 14, 30] && $g2 === $g3 && $g1 === $g3 && $capd['due'] === '2027-05-07',
            implode(',', $g3) . ' / ' . implode(',', $g2) . ' / ' . implode(',', $g1));
        $f = NwCards::schedule(['relevance' => 3, 'sr_stage' => 4], 'falsch', '2027-03-01');
        $u = NwCards::schedule(['relevance' => 3, 'sr_stage' => 4], 'unsicher', '2027-03-01');
        $hi = NwCards::schedule(['relevance' => 3, 'sr_stage' => 4], 'richtig', '2027-03-01');
        self::check('NW Wiederholung: falsch → Stufe 0, morgen wieder · richtig, aber geraten → verlängert nicht · sicher richtig → verlängert', $f === ['sr_stage' => 0, 'due' => '2027-03-02']
            && $u === ['sr_stage' => 4, 'due' => '2027-03-15'] && $hi === ['sr_stage' => 5, 'due' => '2027-03-31'], json_encode([$f, $u, $hi]));
        $rk = NwCards::score([['result' => 'richtig', 'kind' => 'q'], ['result' => 'richtig', 'kind' => 'q'], ['result' => 'falsch', 'kind' => 'q'], ['result' => 'falsch', 'kind' => 'q']]);
        $rk2 = NwCards::score([['result' => 'richtig', 'kind' => 'c'], ['result' => 'falsch', 'kind' => 'c']]);
        self::check('NW Ratekorrektur: Multiple Choice (5 Optionen) (R − F/4) / n → 2 richtig, 2 falsch = 38 %; Karten ohne Abzug', $rk['pct'] === 38 && $rk2['pct'] === 50, "{$rk['pct']} / {$rk2['pct']}");
        $fd = NwCards::schedule(['relevance' => 3, 'sr_stage' => 0], 'richtig', '2026-12-24');
        self::check('NW Wiederholung: freie Tage ohne Strafe (fällig nach 25./26.12. erst am 27.12., Überfälligkeit zählt nur Nicht-frei-Tage)', $fd['due'] === '2026-12-27'
            && NwCards::overdueDays('2026-12-24', '2026-12-27') === 1 && NwCards::overdueDays('2026-12-24', '2026-12-26') === 0, $fd['due']);

        // Priorität und Mindestanteil Relevanz 1
        $row = fn($id, $rel, $due, $lapses = 0, $goal = 0) => ['id' => $id, 'unit_id' => $uA, 'goal_id' => null, 'ctype' => 'frage', 'front' => "F$id", 'back' => 'B', 'source' => '', 'page' => null,
            'relevance' => $rel, 'difficulty' => 2, 'status' => 'aktiv', 'report_note' => '', 'sr_stage' => 1, 'due' => $due, 'lapses' => $lapses, 'unsure' => 0, 'last_result' => null, 'edited' => 0, 'goal_open' => $goal];
        $pr = [NwCards::priority($row(1, 3, '2027-03-01'), '2027-03-01'), NwCards::priority($row(2, 1, '2027-03-01'), '2027-03-01'), NwCards::priority($row(3, 1, '2027-02-25', 2), '2027-03-01'), NwCards::priority($row(4, 2, '2027-03-01', 0, 1), '2027-03-01')];
        self::check('NW Priorität: überfällig × Relevanz 3:2:1 × Schwäche + Lernziel-Bonus', $pr === [3.0, 1.0, 10.0, 4.0], implode(' / ', $pr));
        $rows = []; for ($i = 1; $i <= 20; $i++) $rows[] = $row($i, 3, '2027-03-01'); for ($i = 21; $i <= 25; $i++) $rows[] = $row($i, 1, '2027-03-01');
        $pk = NwCards::pick($rows, 10, '2027-03-01');
        $r1 = count(array_filter($pk, fn($c) => $c['relevance'] === 1));
        self::check('NW Priorität: Relevanz 1 behält einen Mindestanteil (15 %)', count($pk) === 10 && $r1 === 2 && $pk[0]['relevance'] === 3, "$r1 von 10");

        // Übungsfragen: genau 5 Antworten, genau eine richtig
        $q = ['stem' => 'Welche Aussage stimmt?', 'options' => ['a', 'b', 'c', 'd', 'e'], 'correct' => 2];
        self::check('NW Übungsfragen: Formprüfung (5 Antworten, keine doppelt/leer, eine richtig)', NwCards::validQuestion($q) === null && NwCards::validQuestion(['options' => ['a', 'b', 'c', 'd']] + $q) !== null
            && NwCards::validQuestion(['options' => ['a', 'b', 'c', 'd', 'A']] + $q) !== null && NwCards::validQuestion(['options' => ['a', 'b', '', 'd', 'e']] + $q) !== null
            && NwCards::validQuestion(['correct' => 5] + $q) !== null && NwCards::validQuestion(['correct' => '2'] + $q) !== null);

        // Durchgang 1–3 übernehmen (Daten wie von Gemini)
        $p = (int)$pA['page_from'];
        $ex = NwAnalysis::applyExtraction($uA, null, ['relevanz' => ['text' => 'Hohe Relevanz', 'punkte' => 3],
            'lernziele' => [['text' => '• Die Endosymbiontentheorie zu erläutern.', 'seite' => $p], ['text' => 'Unterschiede zwischen Pro- und Eukaryoten zu benennen.', 'seite' => $p]],
            'inhalte' => [['text' => 'Mitochondrien stammen von Bakterien ab.', 'quelle' => 'Mitochondrien gehen auf aufgenommene Bakterien zurück.', 'seite' => $p, 'lernziel' => 1, 'typ' => 'fakt'],
                ['text' => 'Prokaryoten haben keinen Zellkern.', 'quelle' => 'Prokaryoten besitzen keinen echten Zellkern.', 'seite' => $p, 'lernziel' => 2, 'typ' => 'fakt'],
                ['text' => 'Aufgabe 1: Zeichne eine Zelle.', 'quelle' => 'Aufgabe 1', 'seite' => $p, 'typ' => 'aufgabe']]]);
        $goals = NwCards::goalsOf($uA);
        $chap = Db::one('SELECT c.relevance, c.relevance_src FROM d3_nw_chapters c JOIN d3_nw_units u ON u.chapter_id = c.id WHERE u.id = ?', [$uA]);
        self::check('NW Analyse: Lernziele wörtlich mit Operator, Relevanz aus „Hohe Relevanz“/3 Punkten', count($goals) === 2 && $goals[0]['text'] === 'Die Endosymbiontentheorie zu erläutern.'
            && $goals[0]['operator'] === 'erläutern' && $goals[1]['operator'] === 'benennen' && (int)$chap['relevance'] === 3 && $chap['relevance_src'] === 'foto' && $ex['items'] === 3, json_encode($goals[0] ?? null, JSON_UNESCAPED_UNICODE));
        $again = NwAnalysis::applyGap($uA, null, ['lernziele_fehlend' => [['text' => 'Die Endosymbiontentheorie zu erläutern.']], 'fehlend' => [['text' => 'Prokaryoten haben keinen Zellkern.'], ['text' => 'Viren haben keinen Stoffwechsel.', 'seite' => $p]], 'abdeckung_prozent' => 97]);
        self::check('NW Analyse: Lückenprüfung ergänzt nur Neues (keine Doppelten), Abdeckung', $again['added'] === 1 && $again['coverage'] === 97 && count(NwCards::goalsOf($uA)) === 2);
        NwAnalysis::confirmRelevanceMap(true);
        $src = Db::value('SELECT c.relevance_src FROM d3_nw_chapters c JOIN d3_nw_units u ON u.chapter_id = c.id WHERE u.id = ?', [$uA]);
        self::check('NW Analyse: Relevanz-Zuordnung einmal bestätigt → gilt als bestätigt', $src === 'bestaetigt');

        $items = Db::all('SELECT id, typ FROM d3_nw_items WHERE unit_id = ? ORDER BY id', [$uA]);
        $task = (int)array_values(array_filter($items, fn($i) => $i['typ'] === 'aufgabe'))[0]['id'];
        $ac = NwAnalysis::applyCards($uA, ['karten' => [['vorne' => 'Woher stammen Mitochondrien?', 'hinten' => 'Von aufgenommenen Bakterien.', 'lernziel' => 1, 'inhalt' => (int)$items[0]['id']],
                ['vorne' => 'Woher stammen Mitochondrien?', 'hinten' => 'doppelt', 'lernziel' => 1],
                ['vorne' => 'Zeichne eine Zelle mit Beschriftung.', 'hinten' => 'Zellmembran, Zytoplasma, Kern.', 'inhalt' => $task]],
            'fragen' => [['frage' => 'Was fehlt Prokaryoten?', 'optionen' => ['Zellkern', 'Ribosomen', 'Zellmembran', 'DNA', 'Zytoplasma'], 'richtig' => 0, 'lernziel' => 2, 'erklaerung' => 'Kein echter Zellkern.'],
                ['frage' => 'Kaputte Frage mit vier Antworten?', 'optionen' => ['a', 'b', 'c', 'd'], 'richtig' => 0],
                ['frage' => 'Woher stammen Chloroplasten?', 'optionen' => ['Cyanobakterien', 'Viren', 'Pilzen', 'Archaeen', 'Mitochondrien'], 'richtig' => 0, 'lernziel' => 1]]]);
        $per = array_map(fn($g) => $g['cards'], NwCards::goalsOf($uA));
        $nach = Db::value("SELECT front FROM d3_nw_cards WHERE unit_id = ? AND ctype = 'nachbau'", [$uA]);
        $qs = Db::all('SELECT id, status, checked FROM d3_nw_questions WHERE unit_id = ? ORDER BY id', [$uA]);
        self::check('NW Karten: mindestens 3 je Lernziel, Doppelte erkannt, Buchaufgabe = NACHBAU', min($per) >= 3 && $ac['duplicates'] >= 1 && str_starts_with((string)$nach, 'NACHBAU: '), 'je Lernziel ' . implode('/', $per) . ', ' . $ac['duplicates'] . ' doppelt');
        self::check('NW Übungsfragen: ungültige verworfen, gültige pausiert bis zur zweiten Prüfung', $ac['questions'] === 2 && $ac['questions_rejected'] === 1 && count($qs) === 2 && $qs[0]['status'] === 'pausiert' && $qs[1]['status'] === 'pausiert');
        $nearDup = NwCards::add($uA, ['front' => 'Woher stammen die Mitochondrien?', 'back' => 'Von aufgenommenen Bakterien.']);
        self::check('NW Karten: fast gleiche Karte (gleiche Rückseite) gilt als doppelt', $nearDup === 'dup', var_export($nearDup, true));

        $cardOfItem = (int)Db::value('SELECT id FROM d3_nw_cards WHERE item_id = ? LIMIT 1', [$items[0]['id']]);
        $nachId = (int)Db::value("SELECT id FROM d3_nw_cards WHERE unit_id = ? AND ctype = 'nachbau'", [$uA]);
        $vr = NwAnalysis::applyVerify($uA, ['inhalte' => [['id' => 'i' . $items[0]['id'], 'urteil' => 'falsch', 'grund' => 'steht so nicht da']], 'karten' => [['id' => 'c' . $nachId, 'urteil' => 'falsch', 'grund' => 'Lösung unvollständig']],
            'fragen' => [['id' => 'q' . $qs[0]['id'], 'urteil' => 'ok', 'richtige_antwort' => 0], ['id' => 'q' . $qs[1]['id'], 'urteil' => 'ok', 'richtige_antwort' => 3]]]);
        $qs2 = Db::all('SELECT status, checked FROM d3_nw_questions WHERE unit_id = ? ORDER BY id', [$uA]);
        self::check('NW Prüfung (Durchgang 2): falscher Inhalt/Karte → gemeldet; Frage nur aktiv, wenn dieselbe Lösung gefunden wird',
            Db::value('SELECT status FROM d3_nw_cards WHERE id = ?', [$cardOfItem]) === 'gemeldet' && Db::value('SELECT status FROM d3_nw_cards WHERE id = ?', [$nachId]) === 'gemeldet'
            && $qs2[0]['status'] === 'aktiv' && $qs2[1]['status'] === 'pausiert' && $qs2[1]['checked'] === 'falsch' && $vr['q_ok'] === 1 && $vr['q_bad'] === 1, json_encode($qs2));
        $err = '';
        try { NwCards::release('q', (int)$qs[1]['id']); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        NwCards::save($nachId, ['front' => 'Zeichne eine Zelle.', 'back' => 'Membran, Zytoplasma, Kern, Ribosomen.']);
        self::check('NW Melden: gemeldete Frage nicht ohne zweite Prüfung freigebbar; bearbeitete Karte wieder aktiv', $err !== '' && Db::value('SELECT status FROM d3_nw_cards WHERE id = ?', [$nachId]) === 'aktiv');
        NwCards::report('c', $nachId, 'Test');
        $dueIds = array_column(NwCards::due(50, ['unit_id' => $uA]), 'id');
        self::check('NW Melden: gemeldete Karten kommen in keiner Wiederholung vor', !in_array($nachId, $dueIds, true) && !in_array($cardOfItem, $dueIds, true) && $dueIds);

        // Lernziel-Checkliste → „gelernt“ erst, wenn jedes Lernziel bestanden ist
        Db::run('UPDATE d3_nw_units SET pages_done_to = page_to WHERE id = ?', [$uA]);
        $s0 = NwCards::refreshUnit($uA);
        $gs = NwCards::goalsOf($uA);
        $c1 = (int)Db::value("SELECT id FROM d3_nw_cards WHERE goal_id = ? AND status = 'aktiv' LIMIT 1", [$gs[0]['id']]);
        NwCards::answer('c', $c1, 'falsch');
        $s1 = Db::value('SELECT status FROM d3_nw_units WHERE id = ?', [$uA]);
        NwCards::answer('c', $c1, 'richtig');
        $s2 = Db::value('SELECT status FROM d3_nw_units WHERE id = ?', [$uA]);
        NwCards::answer('q', (int)$qs[0]['id'], 'unsicher');
        $s3 = Db::value('SELECT status FROM d3_nw_units WHERE id = ?', [$uA]);
        self::check('NW Lernziele: Seiten gelesen reicht nicht – „gelernt“ erst, wenn jedes Lernziel richtig abgefragt ist', $s0 === 'teil' && $s1 === 'teil' && $s2 === 'teil' && $s3 === 'gelernt', "$s0 → $s1 → $s2 → $s3");

        // Ampel
        $sc = fn($r, $u, $f) => NwCards::score(array_merge(array_fill(0, $r, 'richtig'), array_fill(0, $u, 'unsicher'), array_fill(0, $f, 'falsch')));
        self::check('NW Ampel: ab 85 % grün, ab 60 % gelb, darunter rot; unsicher zählt halb', $sc(17, 0, 3)['ampel'] === 'gruen' && $sc(16, 0, 4)['ampel'] === 'gelb' && $sc(6, 0, 4)['ampel'] === 'gelb'
            && $sc(59, 0, 41)['ampel'] === 'rot' && $sc(0, 10, 0)['pct'] === 50 && $sc(0, 0, 0)['ampel'] === 'grau');

        // 20-Minuten-Test: 40/40/20
        $mk = fn($k, $from) => array_map(fn($i) => ['k' => 'c', 'id' => $i, 'unit_id' => 1], range($from, $from + 9));
        $mix = NwTests::compose(['heute' => $mk('h', 1), 'faellig' => $mk('f', 100), 'schwach' => $mk('s', 200)], 10);
        $cnt = array_count_values(array_column($mix, 'pool'));
        $mix2 = NwTests::compose(['heute' => array_slice($mk('h', 1), 0, 1), 'faellig' => $mk('f', 100), 'schwach' => $mk('s', 200)], 10);
        $dup = NwTests::compose(['heute' => $mk('h', 1), 'faellig' => $mk('f', 1), 'schwach' => $mk('s', 1)], 10);
        self::check('NW 20-min-Test: Mischung 40 % heute / 40 % fällig / 20 % schwach, Lücken werden aufgefüllt, nichts doppelt',
            $cnt === ['heute' => 4, 'faellig' => 4, 'schwach' => 2] && count($mix2) === 10 && count($dup) === 10 && count(array_unique(array_column($dup, 'id'))) === 10, json_encode($cnt));
        self::check('NW Testlänge: Minuten / 1,5 (20 min → 13, 90 min → 60)', NwTests::size(20) === 13 && NwTests::size(90) === 60 && NwTests::size(2) === 3);

        // Sonntagstest: rote Unterkapitel immer dabei, Rotation
        foreach ([$uB, $uC] as $k => $uid) {
            Db::run("UPDATE d3_nw_units SET pages_done_to = page_to, status = 'gelernt' WHERE id = ?", [$uid]);
            for ($i = 1; $i <= 4; $i++) NwCards::add($uid, ['front' => "Selbsttest Karte $i zu Unterkapitel $uid", 'back' => "Antwort $i", 'relevance' => 2]);
        }
        Db::run("UPDATE d3_nw_cards SET created_at = '2026-12-01' WHERE unit_id IN ($in)");
        $cB = array_map('intval', array_column(Db::all("SELECT id FROM d3_nw_cards WHERE unit_id = ? ORDER BY id", [$uB]), 'id'));
        foreach ($cB as $cid) NwCards::answer('c', $cid, 'falsch');   // B wird rot
        $map = NwCards::knowledgeMap();
        $redB = array_values(array_filter($map['units'], fn($x) => $x['id'] === $uB))[0]['ampel'] ?? '';
        $sun = NwTests::buildSunday(today(), 6);
        $units = array_column($sun, 'unit_id');
        $learnedU = array_values(array_unique(array_column(NwTests::buildSunday(today(), 200), 'unit_id')));
        $cov = NwTests::coverage($sun);
        self::check('NW Sonntagstest: deckt alle gelernten Unterkapitel ab, wenn die Zeit reicht; rote immer dabei; Abdeckung x von y', $redB === 'rot' && in_array($uB, $units, true) && in_array($uC, $units, true)
            && !array_diff($learnedU, $units) && count($sun) === 6 && $cov['units'] === count(array_unique($units)) && $cov['of'] >= $cov['units'], implode(',', $units) . " · {$cov['units']} von {$cov['of']}");
        $cC = array_map('intval', array_column(Db::all("SELECT id FROM d3_nw_cards WHERE unit_id = ? AND status = 'aktiv' ORDER BY id", [$uC]), 'id'));
        Db::run("INSERT INTO d3_nw_answers (kind, ref_id, unit_id, result, context, day) VALUES ('c', ?, ?, 'richtig', 'sonntag', ?)", [$cC[0], $uC, today()]);
        $tomorrow = (new DateTimeImmutable(today()))->modify('+1 day')->format('Y-m-d');
        $small = NwTests::buildSunday($tomorrow, count($learnedU) - 1);
        $smallU = array_column($small, 'unit_id');
        $old = (new DateTimeImmutable(today()))->modify('-15 days')->format('Y-m-d');
        Db::run("UPDATE d3_nw_answers SET day = ? WHERE context = 'sonntag' AND ref_id = ? AND unit_id = ?", [$old, $cC[0], $uC]);
        foreach (array_diff($learnedU, [$uB, $uC]) as $other) Db::run("INSERT INTO d3_nw_answers (kind, ref_id, unit_id, result, context, day) VALUES ('c', 0, ?, 'richtig', 'sonntag', ?)", [$other, today()]);
        $again = array_column(NwTests::buildSunday($tomorrow, count($learnedU) - 1), 'unit_id');
        self::check('NW Sonntagstest: Rotation bei wenig Zeit – rote immer, zuletzt gefragtes Unterkapitel wartet, nach 14 Tagen ist es wieder dran', count($learnedU) >= 3
            && in_array($uB, $smallU, true) && !in_array($uC, $smallU, true) && in_array($uC, $again, true), implode(',', $smallU) . ' / ' . implode(',', $again));

        // Test durchspielen: Antworten, Abschluss, Reparaturliste
        $t = NwTests::startFree(5);
        foreach ($t['items'] as $it) $t = NwTests::answer($t['id'], $it['i'], $it['k'] === 'q' ? ['option' => 4] : ['result' => 'falsch']);
        $r = NwTests::finish($t['id'], 5);
        $err = '';
        try { NwTests::answer($t['id'], 0, ['result' => 'richtig']); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        self::check('NW Test: Antworten, Abschluss mit Ergebnis je Unterkapitel, Reparaturliste; danach gesperrt', $r['status'] === 'fertig' && $r['result']['pct'] === 0 && $r['result']['repair'] && count($r['result']['wrong']) === $t['total'] && $err !== '',
            ($r['result']['pct'] ?? '-') . ' %');

        // 30-Tage-Simulation: Karten nur an Nicht-frei-Tagen, R3 öfter als R1, falsche Karten kommen früher
        $sim = function (int $rel, callable $res) {
            $c = ['relevance' => $rel, 'sr_stage' => 0]; $day = '2026-12-16'; $end = '2027-01-15'; $reps = []; $guard = 0;
            while ($day <= $end && $guard++ < 60) { $reps[] = $day; $n = NwCards::schedule($c, $res(count($reps)), $day); $c['sr_stage'] = $n['sr_stage']; $day = $n['due']; }
            return $reps;
        };
        $always = fn() => 'richtig';
        $s3 = $sim(3, $always); $s1 = $sim(1, $always); $sw = $sim(3, fn($i) => $i === 3 ? 'falsch' : 'richtig');
        $onFree = array_filter(array_merge($s3, $s1, $sw), fn($d) => NwPlan::isFree($d));
        self::check('NW 30-Tage-Simulation: nie an freien Tagen, gleiche Abstände für alle Relevanzen, nach „falsch“ mehr Wiederholungen', !$onFree && count($s3) === count($s1) && count($sw) > count($s3),
            count($s3) . ' / ' . count($s1) . ' / ' . count($sw) . ' Wiederholungen');

        // Wissenslandkarte: Trend zur Vorwoche, Kapitel- und Fachwerte
        $d10 = (new DateTimeImmutable(today()))->modify('-10 days')->format('Y-m-d');
        Db::run("DELETE FROM d3_nw_answers WHERE unit_id = ?", [$uC]);
        foreach ([[$d10, 'falsch'], [$d10, 'falsch'], [today(), 'richtig'], [today(), 'richtig']] as [$dd, $rr]) Db::run("INSERT INTO d3_nw_answers (kind, ref_id, unit_id, result, context, day) VALUES ('c', 0, ?, ?, 'wdh', ?)", [$uC, $rr, $dd]);
        $km = NwCards::knowledgeMap();
        $kc = array_values(array_filter($km['units'], fn($x) => $x['id'] === $uC))[0] ?? [];
        self::check('NW Wissenslandkarte: Trend zur Vorwoche, Werte je Fach und Kapitel', ($kc['trend'] ?? null) === 100 && ($kc['pct'] ?? null) === 50 && $km['chapters'] && $km['subjects'], json_encode(['trend' => $kc['trend'] ?? null, 'pct' => $kc['pct'] ?? null]));

        // Test aus einem Kalenderblock starten (Sonntag) und fortsetzen
        $sid = (int)Db::value("SELECT id FROM d3_tms_sessions WHERE kind = 'nw_sonntag' AND status = 'geplant' ORDER BY day LIMIT 1");
        if ($sid) {
            $t1 = NwTests::start($sid); $t2 = NwTests::start($sid);
            $sm = (int)Db::value('SELECT minutes FROM d3_tms_sessions WHERE id = ?', [$sid]);
            self::check('NW Sonntagstest: Start aus dem Kalender, Länge = Minuten / 1,5, erneutes Öffnen setzt fort', $t1['session_id'] === $sid && $t1['type'] === 'sonntag' && $t2['id'] === $t1['id']
                && count(json_decode((string)Db::value('SELECT items_json FROM d3_nw_tests WHERE id = ?', [$t1['id']]), true)) <= NwTests::size($sm), "Test {$t1['id']}, $sm min");
        }

        // Tagesstatus
        $ds = NwTests::dayStatus('2026-12-16');
        self::check('NW Tagesstatus: Lerntag mit drei Schritten (Seiten, Lernziele, Test)', isset($ds['steps']) ? array_keys($ds['steps']) === ['pages', 'goals', 'test'] : ($ds['learn_day'] === false), json_encode($ds));
        NwImport::$noBackup = false;
    }

    /** 20) Update 8: Vereinsplan, Abgleich, Verschieben, Trainings von Hand, Bearbeiten, Doppelte */
    private static function club(): void
    {
        ClubPlan::$off = false;
        if (!ClubPlan::available() || !Workouts::available()) { ClubPlan::$off = true; self::check('Vereinsplan: Tabellen vorhanden', false, 'Migration 6 fehlt'); return; }
        ClubPlan::$testing = true;
        try {
            // Plan anlegen (in der Zukunft, ergänzt den echten Plan nur innerhalb des Tests)
            $mon = now()->modify('monday next week')->modify('+14 days')->format('Y-m-d');
            $p = ClubPlan::builtin();
            $p['name'] = 'Selbsttest-Plan';
            $p['valid_from'] = $mon;
            $p['valid_to'] = (new DateTimeImmutable($mon))->modify('+13 days')->format('Y-m-d');
            $pv = ClubPlan::preview($p);
            $r = ClubPlan::activate($p, null, 'ergaenzen');
            $duty = (int)Db::value('SELECT SUM(duty) FROM d3_duty_units WHERE plan_id = ?', [$r['id']]);
            self::check('Vereinsplan: anlegen und aktivieren (Einheiten im Plan, Pflicht wie in der Vorschau)', $r['units'] > 0 && $duty === $pv['duty_count'], "{$r['units']} Einheiten, Pflicht $duty/{$pv['duty_count']}");
            $thu = (new DateTimeImmutable($mon))->modify('+3 days')->format('Y-m-d');
            $hsr = Db::value("SELECT id FROM d3_duty_units WHERE plan_id = ? AND unit_key = 'hsr' AND day = ?", [$r['id'], $thu]);
            $dec = $hsr ? Plan::sessions($thu) : [];
            self::check('Vereinsplan: Pflicht-Einheit steht am Donnerstag als Tagesplan', (bool)array_filter($dec, fn($s) => !empty($s['plan']['plan_unit']['duty'])), count($dec) . ' Einheit(en)');
            // Verschieben nach Faustregeln
            $u = ClubPlan::unit((int)$hsr);
            $sat = (new DateTimeImmutable($mon))->modify('+5 days')->format('Y-m-d');
            $nextWeek = (new DateTimeImmutable($mon))->modify('+8 days')->format('Y-m-d');
            $cSat = ClubPlan::check($u, $sat);
            $cNext = ClubPlan::check($u, $nextWeek);
            self::check('Vereinsplan: schneller Lauf nicht neben Beintraining, nur innerhalb der Woche', !$cSat['ok'] && !$cNext['ok'], implode(' / ', array_merge($cSat['errors'], $cNext['errors'])));
            $okDay = null;
            foreach (ClubPlan::options((int)$hsr) as $o) if ($o['ok'] && $o['day'] !== $thu) { $okDay = $o['day']; break; }
            if ($okDay) {
                $m = ClubPlan::move((int)$hsr, $okDay, 'user', 'Selbsttest');
                self::check('Vereinsplan: Verschieben auf erlaubten Tag', ClubPlan::unit((int)$hsr)['day'] === $okDay, "$thu → $okDay");
            } else {
                self::check('Vereinsplan: Verschieben auf erlaubten Tag', false, 'kein erlaubter Tag gefunden');
            }
            // Plan wechseln: zweiter Plan ersetzt ab Woche 2, Woche 1 bleibt im Archiv
            $p2 = $p;
            $p2['name'] = 'Selbsttest-Plan 2';
            $w2 = (new DateTimeImmutable($mon))->modify('+7 days')->format('Y-m-d');
            $r2 = ClubPlan::activate($p2, $w2, 'ersetzen');
            $old = Db::one('SELECT valid_to FROM d3_club_plans WHERE id = ?', [$r['id']]);
            $leftOld = (int)Db::value('SELECT COUNT(*) FROM d3_duty_units WHERE plan_id = ? AND day >= ?', [$r['id'], $w2]);
            $keptOld = (int)Db::value('SELECT COUNT(*) FROM d3_duty_units WHERE plan_id = ? AND day < ?', [$r['id'], $w2]);
            self::check('Vereinsplan: Planwechsel – alter Plan endet am Vortag, Woche 1 bleibt im Archiv', $old['valid_to'] < $w2 && $leftOld === 0 && $keptOld > 0 && $r2['from'] === $w2, "alt bis {$old['valid_to']}, $keptOld Einheiten behalten");
            // Import-Antwort → Plan (unklare Stellen blockieren das Speichern)
            $imp = ClubPlan::fromImport(['name' => 'Import-Test', 'valid_from' => $mon, 'valid_to' => $p['valid_to'], 'rest_days' => [7], 'unclear' => [['where' => 'Tempolauf', 'text' => 'Pace geschwärzt']],
                'units' => [['key' => 'dl', 'title' => 'Dauerlauf', 'kind' => 'Lauf', 'days' => [2], 'pace_from' => '5:00', 'pace_to' => '5:20', 'main_min' => 40, 'blocks' => [['block' => 'hauptteil', 'name' => 'Dauerlauf', 'minutes' => 40]]]]]);
            $blocked = false;
            try { ClubPlan::activate($imp, null, 'ergaenzen'); } catch (InvalidArgumentException $e) { $blocked = true; }
            self::check('Plan-Import: Wochenraster und Abgleich erkannt, unklare Stellen blockieren das Speichern', $imp['week'][2] === ['dl'] && ($imp['units']['dl']['match']['type'] ?? '') === 'run' && $blocked);
            // Abgleich Lauf: Dauer und Pace im Hauptteil (erster/letzter km zählen nicht)
            $sp = fn(array $ps) => json_encode(['splits' => array_map(fn($x) => ['km' => 1, 'pace_s' => $x, 'sec' => $x], $ps)]);
            $good = ClubPlan::checkRun(['source' => 'google', 'activity' => 'Laufen', 'duration_min' => 45, 'distance_km' => 9, 'details_json' => $sp([330, 290, 280, 285, 278, 282, 288, 279, 340])], ['pace' => ['4:20', '4:50'], 'main_min' => 30]);
            $slow = ClubPlan::checkRun(['source' => 'google', 'activity' => 'Laufen', 'duration_min' => 35, 'distance_km' => 6, 'details_json' => $sp([330, 310, 312, 305, 315, 340])], ['pace' => ['4:20', '4:50'], 'main_min' => 30]);
            self::check('Abgleich: 30 min in 4:20–4:50 erkannt, zu langsamer Lauf nicht', $good['ok'] && !$slow['ok']);
        } catch (Throwable $e) {
            self::check('Vereinsplan: unerwarteter Fehler', false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } finally {
            ClubPlan::$off = true;
            ClubPlan::$testing = false;
        }
        // Trainings von Hand, Bearbeiten ohne Überschreiben durch Sync, Doppelte
        try {
            $day = now()->modify('-2 days')->format('Y-m-d');
            Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, distance_km, load_score) VALUES ('google','Selbsttest Lauf','cardio',?,?,40,7.5,40)", ["$day 03:00:00", "$day 03:40:00"]);
            $g = (int)Db::pdo()->lastInsertId();
            Workouts::update($g, ['duration_min' => 55]);
            Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, distance_km, load_score) VALUES ('google','Selbsttest Lauf','cardio',?,?,41,7.6,41)
                     ON DUPLICATE KEY UPDATE duration_min = VALUES(duration_min)", ["$day 03:00:00", "$day 03:40:00"]);
            $w = Workouts::get($g);
            self::check('Bearbeiten: eigene Version bleibt nach Synchronisation, Original wird aktualisiert', $w['edited'] && $w['duration_min'] == 55 && $w['original']['duration_min'] == 41);
            $list = fn() => array_values(array_filter(Aggregator::dedupedWorkouts("$day 00:00:00", "$day 23:59:59"), fn($x) => str_starts_with((string)$x['activity'], 'Selbsttest') || ((string)$x['source'] === 'manual' && str_starts_with((string)$x['start_at'], "$day 03"))));
            $l = $list();
            self::check('Bearbeiten: Belastung aus deiner Version (55 min)', count($l) === 1 && (float)$l[0]['load_score'] == 55.0, (string)($l[0]['load_score'] ?? '-'));
            $m = Workouts::add(['type' => 'lauf', 'start' => "$day 03:05", 'duration_min' => 50]);
            self::check('Von Hand: Doppelte zur gleichen Zeit erkannt und nur einmal gezählt', count($list()) === 1 && (bool)array_filter(Workouts::duplicates(5), fn($x) => in_array($m['id'], [$x['a']['id'], $x['b']['id']], true)));
            Workouts::decidePair($g, $m['id'], false);
            self::check('Doppelte: als zwei Trainings bestätigt → beide zählen', count($list()) === 2);
            Workouts::hide($g);
            self::check('Ausblenden: zählt nicht mehr, bleibt gespeichert', count($list()) === 1 && (bool)Db::value('SELECT id FROM d3_workouts WHERE id = ?', [$g]));
            $prop = Workouts::propose(['workout_type' => 'lauf', 'start' => "$day 04:30", 'duration_min' => 30]);
            $before = (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'manual'");
            $prop = Workouts::decideProposal($prop['token'], true);
            $after = (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'manual'");
            Workouts::undoProposal($prop['token']);
            $undone = (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'manual'");
            self::check('Coach-Chat: erst nach Bestätigung gespeichert, Rückgängig entfernt es', $after === $before + 1 && $undone === $before);
        } catch (Throwable $e) {
            self::check('Trainings von Hand: unerwarteter Fehler', false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
    }

    private static function fails(array $b): string
    {
        return implode('; ', array_column(array_filter((array)($b['verify']['checks'] ?? []), fn($c) => !$c['ok']), 'text'));
    }
}
