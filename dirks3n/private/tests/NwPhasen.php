<?php
declare(strict_types=1);

/**
 * Update 13 – Phasenplan: feste Beispiele, Randfälle und Property-Tests für die 8 Invarianten aus B10
 * (zusätzlich zur Planprüfung aus Update 11). Läuft nur in einer Transaktion (siehe tests/phasen.php).
 */
final class NwPhasen
{
    private static array $r = [];

    private static function ok(string $name, bool $pass, string $detail = ''): void
    {
        self::$r[] = [$name, $pass, $detail];
    }

    private static function avail(array $a): void
    {
        $tp = (array)Settings::get('tms_plan', []);
        $tp['week_avail'] = []; $tp['avail'] = $a;
        Settings::set('tms_plan', $tp);
    }

    private static function gen(string $from): array
    {
        Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\\\_%' AND status = 'geplant'", [$from]);
        NwPlan::$fresh = true;
        try { return NwPlan::generate('Phasentest', $from); } finally { NwPlan::$fresh = false; }
    }

    /** Unabhängig gerechnete Invarianten (B10) – gibt Liste der Verstöße zurück */
    public static function invariants(string $from): array
    {
        $st = NwPlan::settings();
        $bad = [];
        $rows = Db::all("SELECT p.*, u.subject_id FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.day >= ? AND p.status = 'geplant' ORDER BY p.day, p.id", [$from]);
        $units = []; foreach (NwPlan::units() as $u) $units[$u['id']] = $u;
        $open = NwPlan::openParts();
        $last = (array)Settings::get('nw_last', []);
        $left = array_flip(array_map('intval', (array)($last['left_parts'] ?? [])));
        // 1) jede offene Einheit genau einmal (oder ausdrücklich „noch nicht geplant“)
        $cnt = []; foreach ($rows as $r) $cnt[(int)$r['part_id']] = ($cnt[(int)$r['part_id']] ?? 0) + 1;
        foreach ($open as $p) { $n = $cnt[$p['part_id']] ?? 0; if ($n > 1 || ($n === 0 && !isset($left[$p['part_id']]))) $bad[] = "I1 Teil {$p['part_id']} {$n}x"; }
        foreach ($rows as $r) if (isset($left[(int)$r['part_id']])) $bad[] = "I1 Teil {$r['part_id']} geplant und gemeldet";
        // 2) kein Lernblock an freien Tagen, kein neuer Stoff an Sonntagen
        foreach ($rows as $r) if (NwPlan::dayType($r['day']) !== 'lern') $bad[] = "I2 Stoff am {$r['day']}";
        foreach (Db::all("SELECT day, kind FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\\\_%' AND status = 'geplant'", [$from]) as $x) if (NwPlan::isFree($x['day'])) $bad[] = "I2 Block {$x['kind']} am freien {$x['day']}";
        // 3) Phase 1 nur Chemie; übrige Fächer erst ab Phase 2, und bis zum letzten Stofftag
        foreach ($rows as $r) {
            $u = $units[(int)$r['unit_id']] ?? null; if (!$u) continue;
            if (NwPlan::phaseOfUnit($u) === 2 && NwPlan::phaseOfDay($r['day']) === 1) $bad[] = "I3 {$u['subject']} am {$r['day']}";
            if ($r['day'] > NwPlan::lastNewDay()) $bad[] = "I3 Stoff nach Phasenende {$r['day']}";
        }
        foreach (Db::all("SELECT day FROM d3_tms_sessions WHERE day >= ? AND kind = 'nw_untertest' AND status = 'geplant'", [$from]) as $x) if ($x['day'] < $st['subtest_from']) $bad[] = "I3 Untertest vor {$st['subtest_from']}: {$x['day']}";
        // 4) Seitensumme: erledigt + geplant + gemeldet = Lernplan (ohne lernen:false)
        $total = array_sum(array_map(fn($u) => $u['pages'], $units));
        $done = 0; foreach ($units as $u) $done += $u['status'] === 'gelernt' ? $u['pages'] : ($u['pages_done_to'] !== null ? max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1) : 0);
        $planned = array_sum(array_map(fn($r) => $r['page_to'] - $r['page_from'] + 1, $rows));
        $rep = 0; foreach ($open as $p) if (isset($left[$p['part_id']])) $rep += $p['page_to'] - $p['page_from'] + 1;
        if ($done + $planned + $rep !== $total) $bad[] = "I4 Seiten $done + $planned + $rep ≠ $total";
        // 5) Reihenfolge innerhalb eines Fachs (Teil 1 vor Teil 2)
        $pos = []; foreach ($open as $i => $p) $pos[$p['part_id']] = $i;
        $lastBySub = [];
        foreach ($rows as $r) { if (($r['slot'] ?? '') === 'puffer') continue;   // Update 17: Verpasstes im Pufferblock ist bewusst außer der Reihe
            $s = (int)$r['subject_id']; $i = $pos[(int)$r['part_id']] ?? -1; if ($i < ($lastBySub[$s] ?? -1)) $bad[] = "I5 Reihenfolge Fach $s am {$r['day']}"; $lastBySub[$s] = max($lastBySub[$s] ?? -1, $i); }
        // 7) jeder Lernblock verweist auf eine gültige Planzeile/Einheit
        $ids = array_flip(array_map(fn($r) => (int)$r['id'], $rows));
        foreach (Db::all("SELECT id, ref_json FROM d3_tms_sessions WHERE day >= ? AND kind = 'nw_lernen' AND status = 'geplant'", [$from]) as $x) {
            $ref = (array)json_decode((string)$x['ref_json'], true);
            if (empty($ref['plan_id']) || !isset($ids[(int)$ref['plan_id']]) || !isset($units[(int)($ref['unit_id'] ?? 0)])) $bad[] = "I7 Block {$x['id']} ohne gültige Einheit";
        }
        // 8) Wochensumme ≤ Obergrenze (Tageslimit × Lerntage), nichts davon selbst bestätigt
        if ((int)$st['day_cap'] > 0) {
            $wk = [];
            foreach (Db::all("SELECT day, SUM(minutes) m FROM d3_tms_sessions WHERE day >= ? AND fix = 0 AND status = 'geplant' AND kind IN ('nw_lernen','nw_test','nw_untertest','nw_reserve','nw_reparatur') GROUP BY day", [$from]) as $x) {
                $w = (new DateTimeImmutable($x['day']))->modify('monday this week')->format('Y-m-d');
                $wk[$w][0] = ($wk[$w][0] ?? 0) + (int)$x['m']; $wk[$w][1] = ($wk[$w][1] ?? 0) + 1;
                if ((int)$x['m'] > (int)$st['day_cap'] + NwPlan::TOLERANCE) $bad[] = "I8 {$x['day']} {$x['m']} min";
            }
            foreach ($wk as $w => [$m, $n]) if ($m > $n * ((int)$st['day_cap'] + NwPlan::TOLERANCE)) $bad[] = "I8 Woche $w $m min";
        }
        return $bad;
    }

    private static function snap(string $from): string
    {
        return md5(json_encode(Db::all("SELECT day, unit_id, part_id, page_from, page_to, est_min FROM d3_nw_plan WHERE day >= ? AND status = 'geplant' ORDER BY day, id", [$from])));
    }

    private static function markDone(int $n): void
    {
        foreach (array_slice(NwPlan::units(), 0, $n) as $u) Db::run("UPDATE d3_nw_units SET status = 'gelernt', learned_at = NOW() WHERE id = ?", [$u['id']]);
        NwPlan::syncParts();
    }

    public static function run(int $props = 40): array
    {
        self::$r = [];
        Db::begin();
        try {
            $st0 = (array)Settings::get('nw', []);
            $base = array_diff_key($st0, array_flip(['phase1_end', 'day_cap', 'end', 'subtest_from', 'reserve_days', 'order', 'factors']));
            Settings::set('nw', array_merge($base, ['start' => '2026-12-17', 'end' => '2027-03-14', 'phase1_end' => '2027-01-16', 'phase1_skeys' => ['chem'], 'day_cap' => 150,
                'subtest_from' => '2027-01-18', 'subtest_min' => 25, 'test_min' => 20, 'reserve_days' => 0, 'min_per_page' => 4.0, 'split_min' => 75, 'order' => [], 'factors' => []]));
            Settings::set('nw_mpp_cal', null);
            Db::run('DELETE FROM d3_free_days'); NwPlan::seedFreeDays();
            Db::run("UPDATE d3_nw_units SET status = 'offen', pages_done_to = NULL, learned_at = NULL");
            Db::run("UPDATE d3_nw_parts SET status = 'offen', done_at = NULL WHERE status = 'erledigt'");
            Db::run("DELETE FROM d3_tms_sessions WHERE kind LIKE 'nw\\\\_%'");
            Db::run('DELETE FROM d3_nw_plan');
            NwPlan::ensureParts();

            // Feste Zahlen aus dem Auftrag (Rechenbeispiel B2)
            $c = NwPlan::countDays('2026-12-28');
            $p1 = count(array_filter($c['lern_days'], fn($d) => $d <= '2027-01-16'));
            $p2 = count(array_filter($c['lern_days'], fn($d) => $d >= '2027-01-18' && $d <= '2027-03-13'));
            $sun1 = 0; $sun2 = 0;
            for ($d = new DateTimeImmutable('2026-12-28'); $d->format('Y-m-d') <= '2027-03-13'; $d = $d->modify('+1 day')) if ($d->format('N') === '7') { if ($d->format('Y-m-d') <= '2027-01-16') $sun1++; elseif ($d->format('Y-m-d') >= '2027-01-18') $sun2++; }
            self::ok('Phasen: 28.12.–16.1. = 15 Lerntage und 2 Sonntage, 18.1.–13.3. = 48 Lerntage und 7 Sonntage', $p1 === 15 && $p2 === 48 && $sun1 === 2 && $sun2 === 7, "P1 $p1/$sun1, P2 $p2/$sun2");
            self::ok('Freie Tage: Weihnachten, Silvester, Neujahr, 6.1., Karfreitag 26.3., Ostermontag 29.3., 1.5.', NwPlan::isFree('2027-03-26') && NwPlan::isFree('2027-03-29') && NwPlan::isFree('2027-05-01')
                && NwPlan::isFree('2026-12-24') && NwPlan::isFree('2027-01-06') && !NwPlan::isFree('2027-01-07'));
            self::ok('Phase eines Tages: 16.1. = 1, 18.1. = 2; Stoff endet Sa 13.3., Abschlusstest So 14.3.', NwPlan::phaseOfDay('2027-01-16') === 1 && NwPlan::phaseOfDay('2027-01-18') === 2
                && NwPlan::lastNewDay() === '2027-03-13' && NwPlan::dayType('2027-03-14') === 'final' && NwPlan::dayType('2027-03-15') === 'aus');
            $chem = array_filter(NwPlan::units(), fn($u) => NwPlan::phaseOfUnit($u) === 1);
            $chemPages = array_sum(array_map(fn($u) => $u['pages'], $chem));
            $real = (int)(Settings::get('nw_import', [])['pages'] ?? 0) === 810;
            self::ok('Phase 1 = nur Chemie' . ($real ? ' (207 Seiten, 29 Einheiten)' : ''), $chem && (!$real || ($chemPages === 207 && count($chem) === 29)), count($chem) . " Einheiten, $chemPages Seiten");

            // Standardfall ab 28.12. mit 150 min Mo–Sa
            self::avail([1 => 150, 2 => 150, 3 => 150, 4 => 150, 5 => 150, 6 => 150, 7 => 60]);
            self::gen('2026-12-28');
            $v = self::invariants('2026-12-28');
            $chk = NwPlan::check(false, '2026-12-28');
            self::ok('Standardplan ab 28.12.: alle 8 Invarianten (B10) erfüllt', !$v, implode('; ', array_slice($v, 0, 4)));
            self::ok('Standardplan: Planprüfung (10 Prüfungen) ohne Befund', $chk['status'] === 'ok', $chk['summary']);
            $lastChem = Db::value("SELECT MAX(p.day) FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE s.skey LIKE 'chem%' AND p.status = 'geplant'");
            $firstOther = Db::value("SELECT MIN(p.day) FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE s.skey NOT LIKE 'chem%' AND p.status = 'geplant'");
            self::ok('Chemie fertig bis 16.1., Rest beginnt 18.1.', $lastChem <= '2027-01-16' && $firstOther >= '2027-01-18', "Chemie bis $lastChem, Rest ab $firstOther");
            $h1 = self::snap('2026-12-28'); self::gen('2026-12-28'); $h2 = self::snap('2026-12-28');
            self::ok('Gleiche Eingabe → gleicher Plan (deterministisch)', $h1 === $h2);
            $subMin = (int)Db::value("SELECT MIN(day) FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND status = 'geplant'") ;
            self::ok('Andere Untertests erst ab 18.1., 25 min', (string)Db::value("SELECT MIN(day) FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND status = 'geplant'") >= '2027-01-18'
                && (int)Db::value("SELECT MAX(minutes) FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND status = 'geplant'") <= 25);

            // Randfall: Fortschritt 100 % → nichts mehr zu lernen, Prüfung ok
            Db::begin();
            self::markDone(1000); self::gen('2027-01-04');
            self::ok('Randfall 100 % Fortschritt: kein neuer Stoff, Invarianten ok', (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE status = 'geplant' AND day >= '2027-01-04'") === 0 && !self::invariants('2027-01-04'));
            Db::rollBack();
            // Randfall: Erledigtes bleibt erledigt (I6)
            Db::begin();
            self::markDone(5); $before = (int)Db::value("SELECT COUNT(*) FROM d3_nw_units WHERE status = 'gelernt'");
            self::gen('2027-01-05'); self::gen('2027-01-07');
            self::ok('Erledigte Einheiten bleiben nach Neuberechnung erledigt (I6) und werden nicht neu geplant', (int)Db::value("SELECT COUNT(*) FROM d3_nw_units WHERE status = 'gelernt'") === $before
                && (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id WHERE u.status = 'gelernt' AND p.status = 'geplant' AND p.day >= '2027-01-07'") === 0);
            Db::rollBack();
            // Randfall: Phasenwechsel mit offener Chemie → wird in Phase 2 zuerst nachgeholt, nie Bio in Phase 1
            Db::begin();
            self::gen('2027-01-18');
            $firstDay = Db::one("SELECT p.day, s.skey FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.status = 'geplant' AND p.day >= '2027-01-18' ORDER BY p.day, p.id LIMIT 1");
            self::ok('Randfall Phasenwechsel: offene Chemie wird ab 18.1. zuerst nachgeholt', $firstDay && str_starts_with((string)$firstDay['skey'], 'chem') && !self::invariants('2027-01-18'), json_encode($firstDay));
            Db::rollBack();
            // Randfall: Ziel nicht erreichbar (30 min am Tag) → ehrliche Warnung mit neuem Ende, Rest als „noch nicht geplant“ gemeldet
            Db::begin();
            self::avail([1 => 60, 2 => 60, 3 => 60, 4 => 60, 5 => 60, 6 => 60, 7 => 30]);
            self::gen('2026-12-28');
            $last = (array)Settings::get('nw_last', []);
            $w = array_column((array)Settings::get('tms_conflicts', []), 'type');
            self::ok('Randfall nicht erreichbar: Warnung, neues Enddatum, Chemie-Hinweis, Invarianten ok', !empty($last['left']) && !empty($last['new_end']) && in_array('zu_voll', $w, true) && in_array('phase1', $w, true) && !self::invariants('2026-12-28'),
                json_encode(['left' => $last['left'] ?? null, 'end' => $last['new_end'] ?? null, 'w' => $w]));
            Db::rollBack();
            // Randfall: Sonntag ist Feiertag (eigener freier Tag) und Start mitten in der Woche
            Db::begin();
            NwPlan::setFreeDay('2027-01-24', true, 'Test-Sonntagsfeiertag'); NwPlan::setFreeDay('2027-01-27', true, 'Test');
            self::gen('2027-01-20');
            self::ok('Randfall Start Mittwoch + Sonntagsfeiertag + freier Werktag: keine Blöcke dort, Invarianten ok', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day IN ('2027-01-24','2027-01-27') AND kind LIKE 'nw\\\\_%'") === 0 && !self::invariants('2027-01-20'));
            Db::rollBack();
            // Randfall: 5 Einheiten selbst verschieben (fix) → bleiben, Rest stimmt
            Db::begin();
            self::gen('2027-01-04');
            $five = Db::all("SELECT id FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND day >= '2027-01-04' ORDER BY day, id LIMIT 5");
            foreach ($five as $x) Db::run('UPDATE d3_tms_sessions SET fix = 1 WHERE id = ?', [$x['id']]);
            NwPlan::generate('Phasentest verschieben', '2027-01-04');
            $still = (int)Db::value('SELECT COUNT(*) FROM d3_tms_sessions WHERE fix = 1 AND id IN (' . implode(',', array_map(fn($x) => (int)$x['id'], $five)) . ')');
            $chk = NwPlan::check(false, '2027-01-04');
            self::ok('Randfall 5 Einheiten verschoben: bleiben fest, Planprüfung ok', $still === 5 && $chk['status'] === 'ok', $chk['summary']);
            Db::rollBack();

            // Property-Tests: zufällige Starttage, freie Tage, Fortschritt, Tempo, Tageszeiten
            mt_srand(1307);
            $fails = [];
            for ($k = 0; $k < $props; $k++) {
                Db::begin();
                try {
                    $from = (new DateTimeImmutable('2026-12-28'))->modify('+' . mt_rand(0, 60) . ' days')->format('Y-m-d');
                    $a = []; for ($wd = 1; $wd <= 7; $wd++) $a[$wd] = mt_rand(0, 1) ? mt_rand(40, 200) : 150;
                    self::avail($a);
                    for ($f = mt_rand(0, 3); $f > 0; $f--) NwPlan::setFreeDay((new DateTimeImmutable($from))->modify('+' . mt_rand(0, 40) . ' days')->format('Y-m-d'), true, 'Zufall');
                    self::markDone(mt_rand(0, 60));
                    if (mt_rand(0, 2) === 0) NwPlan::addSample(['chemie', 'biologie', 'physik'][mt_rand(0, 2)], mt_rand(20, 80) / 10);
                    self::gen($from);
                    $v = self::invariants($from);
                    $chk = NwPlan::check(false, $from);
                    $badChk = array_values(array_filter($chk['checks'], fn($c) => !$c['ok'] && $c['id'] !== 4));   // 4 prüft auch echte Kalendertermine – im Test nicht relevant
                    if ($v || $badChk) $fails[] = "#$k ab $from: " . implode('; ', array_slice(array_merge($v, array_map(fn($c) => $c['name'] . ': ' . $c['detail'], $badChk)), 0, 2));
                } finally { Db::rollBack(); }
            }
            self::ok("Property-Tests: $props Zufallspläne erfüllen alle Invarianten (B10 + Update 11)", !$fails, implode(' | ', array_slice($fails, 0, 3)));
        } finally {
            Db::rollBack();
        }
        return self::$r;
    }
}
