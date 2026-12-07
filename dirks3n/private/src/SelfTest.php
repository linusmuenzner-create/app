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

    public static function run(): array
    {
        Migrate::run();
        self::$results = [];
        PlanOps::$quiet = true;
        ClubPlan::$off = true;   // Grundprüfungen ohne Vereinsplan; der Vereinsplan hat eigene Prüfungen
        $d1 = now()->modify('+2 days')->format('Y-m-d');
        $d2 = now()->modify('+3 days')->format('Y-m-d');
        $started = microtime(true);
        Db::begin();
        try {
            self::scenarios($d1, $d2);
        } catch (Throwable $e) {
            self::check('Unerwarteter Fehler', false, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } finally {
            Db::rollBack(); // nichts bleibt gespeichert
            PlanOps::$quiet = false;
            ClubPlan::$off = false;
            DayPlanner::clearCache();
            CoachContext::invalidate();
        }
        $ok = !in_array(false, array_column(self::$results, 'ok'), true);
        return ['ok' => $ok, 'passed' => count(array_filter(self::$results, fn($r) => $r['ok'])), 'total' => count(self::$results),
            'seconds' => round(microtime(true) - $started, 2), 'results' => self::$results, 'note' => 'Testdaten wurden nach dem Test vollständig zurückgesetzt.'];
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
        Plan::put($t, 0, self::basePlan('23:30'), 'ai');
        $b = PlanOps::run([
            ['op' => 'swap_exercise', 'day' => $t, 'session' => 1, 'exercise' => 'Squat', 'new' => 'Goblet Squat | 3 × 10', 'remember' => false],
            ['op' => 'set_time', 'day' => $t, 'session' => 1, 'time' => '23:45'],
        ], 'user');
        $home = array_column(array_filter($b['verify']['checks'] ?? [], fn($c) => $c['area'] === 'startseite'), 'ok');
        self::check('Mehrere Änderungen: beide übernommen', in_array('Goblet Squat', self::names($t), true) && Plan::get($t, 0)['time_hint'] === '23:45');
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

        // 16) Lernen: ohne Einstufung kein Lernplan; kurze Einstufung hat alle 7 Untertests und ca. 1 h
        if (Aggregator::hasTable('d3_study_tests')) {
            $blocked = false;
            if (!StudyTest::placementDone()) {
                try { StudyPlan::generateWeek((new DateTimeImmutable('monday this week'))->format('Y-m-d')); } catch (InvalidArgumentException $e) { $blocked = true; }
            }
            $plan = StudyTest::PLANS['einstufung1h'];
            $min = array_sum(array_map(fn($k, $n) => $k === 'fl' ? 13 : $n * Study::SUBTESTS[$k][3] / Study::SUBTESTS[$k][2], array_keys($plan), $plan));
            self::check('Lernen: Lernplan erst nach der Einstufung, Einstufung ca. 1 h (7 Untertests)', (StudyTest::placementDone() || $blocked) && count($plan) === 7 && $min >= 50 && $min <= 70, round($min) . ' min');
        }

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
            $err = (int)(Db::one("SELECT COUNT(*) AS n FROM d3_study_errors WHERE note LIKE ?", ["pt:%:$id %"])['n'] ?? 0);
            self::check('Einstufung: falsche/geratene Aufgaben landen im Fehler-Speicher', $err >= 1, "$err Einträge");
        }
        self::check('Ziel: 80 % ergeben 125 von 156 Punkten', Study::pctToPoints(80) === 125, (string)Study::pctToPoints(80));
    }

    private static function fails(array $b): string
    {
        return implode('; ', array_column(array_filter((array)($b['verify']['checks'] ?? []), fn($c) => !$c['ok']), 'text'));
    }
}
