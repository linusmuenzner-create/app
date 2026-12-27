<?php
/**
 * Update 15: Tests für Rechenkern (Etappe 2) und Kraft-Analyse (Etappe 3).
 * Aufruf: php private/tests/kern.php – alles in einer Transaktion, wird zurückgerollt.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();
Db::begin();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL; };
mt_srand(42);
$noise = fn(float $sd) => (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 2 * $sd;
$days = function (string $from, int $n) { $o = []; for ($i = 0; $i < $n; $i++) $o[] = Kern::addDays($from, $i); return $o; };

try {
    // ================================================================ Statistik
    $t('Spearman: perfekt steigend = 1, fallend = −1', abs(Kern::spearman([1, 2, 3, 4, 5], [2, 4, 6, 8, 100]) - 1) < 1e-9 && abs(Kern::spearman([1, 2, 3, 4], [4, 3, 2, 1]) + 1) < 1e-9);
    $t('Spearman: Gleichstände bekommen mittleren Rang', Kern::ranks([10, 20, 20, 30]) === [1.0, 2.5, 2.5, 4.0]);
    $t('Robuste Streuung: Ausreißer verzerren sie kaum', abs(Kern::mad([10, 11, 9, 10, 10, 11, 9, 1000]) - Kern::mad([10, 11, 9, 10, 10, 11, 9, 10])) < 0.8);
    $bh = Kern::bh([0.01, 0.04, 0.03, 0.2]);
    $t('Benjamini-Hochberg: angepasste p-Werte', abs($bh[0] - 0.04) < 1e-9 && abs($bh[1] - 0.0533333) < 1e-6 && abs($bh[3] - 0.2) < 1e-9);

    // ================================================================ Baselines
    $s = [];
    foreach ($days('2031-01-01', 28) as $i => $d) if ($i % 3 !== 0) $s[$d] = 50 + ($i % 5);   // jeder 3. Tag fehlt
    $b = Kern::baseline($s, '2031-01-29');
    $t('Baseline: fehlende Tage zählen nicht als 0 (Median bleibt bei ~52)', $b['ready'] && $b['median'] >= 51 && $b['median'] <= 53 && $b['n'] === 18, json_encode($b));
    $few = array_slice($s, 0, 10, true);
    $b2 = Kern::baseline($few, '2031-01-29');
    $t('Baseline unter 14 Tagen: „Baseline im Aufbau“, kein Wert', !$b2['ready'] && $b2['median'] === null && str_contains($b2['note'], 'im Aufbau'));
    $t('Baseline: der Tag selbst zählt nicht mit', Kern::baseline(['2031-01-29' => 999] + $s, '2031-01-29')['median'] === $b['median']);

    // ================================================================ Korrelations-Maschine
    // Künstlich: HRV am nächsten Tag hängt vom Schlaf ab (Versatz +1), am selben Tag nicht
    $sleep = []; $hrv = [];
    $D = $days('2031-01-01', 120);
    foreach ($D as $d) $sleep[$d] = 420 + $noise(45);
    foreach ($D as $i => $d) { $prev = $D[$i - 1] ?? null; $hrv[$d] = $prev ? 40 + ($sleep[$prev] - 420) * 0.12 + $noise(3) : 40; }
    $t0 = Kern::test(Kern::lagPairs($sleep, $hrv, 0)); $t1 = Kern::test(Kern::lagPairs($sleep, $hrv, 1)); $t2 = Kern::test(Kern::lagPairs($sleep, $hrv, 2));
    $t('Bekannter Zusammenhang mit Versatz +1 wird gefunden (stark, stabil)', $t1['rho'] > 0.6 && $t1['stable'] && $t1['p'] < 0.001, json_encode($t1));
    $t('Zeitversatz richtig: am selben Tag und +2 kein Zusammenhang', abs($t0['rho']) < 0.25 && abs($t2['rho']) < 0.25, $t0['rho'] . ' / ' . $t2['rho']);
    $t('Versatz: x am Tag d gehört zu y am Tag d+1', Kern::lagPairs(['2031-01-01' => 1.0], ['2031-01-02' => 5.0], 1) === ['2031-01-01' => [1.0, 5.0]]);
    // Zufallsdaten über alle Paare: kein Muster
    $rand = [];
    foreach (['sleep_min', 'hrv', 'resting_hr', 'training_load', 'stress', 'sleep_score', 'steps', 'bb_start', 'learn_min', 'learn_pct', 'sleep_bedtime', 'int_vig_min'] as $k) foreach ($D as $d) $rand[$k][$d] = 50 + $noise(10);
    $pr = Kern::patterns('2031-04-30', 120, $rand);
    $t('Zufallsdaten: keine Muster-Karte (Korrektur für viele Tests)', $pr['tested'] >= 15 && count($pr['cards']) === 0, $pr['tested'] . ' getestet, ' . count($pr['cards']) . ' Karten');
    $rand['sleep_min'] = $sleep; $rand['hrv'] = $hrv;
    $pr2 = Kern::patterns('2031-04-30', 120, $rand);
    $card = $pr2['cards'][0] ?? null;
    $t('Echtes Muster unter Zufall: genau diese Karte, mit Versatz +1', $card && $card['key'] === 'sleep_hrv' && $card['lag'] === 1 && count($pr2['cards']) === 1, json_encode(array_column($pr2['cards'], 'key')));
    $t('Karte mit Beleg: Satz mit Prozent und Nächten, Streudiagramm-Punkte, Gruppen', $card && preg_match('/Nach Nächten unter .* ist HRV.* am nächsten Tag im Schnitt \d+ Prozent niedriger \(\d+ Tage/u', $card['text']) && count($card['points']) >= 100 && $card['groups']['lo']['n'] > 0, $card['text'] ?? '');
    $t('Unter 21 Punkten: nicht bewertet', Kern::test(array_slice(Kern::lagPairs($sleep, $hrv, 1), 0, 20, true))['rho'] === null);
    Kern::hidePattern('sleep_hrv');
    $t('„Nicht mehr zeigen“: Karte verschwindet', count(Kern::patterns('2031-04-30', 120, $rand)['cards']) === 0);
    Kern::hidePattern('sleep_hrv', false);

    // ================================================================ Bereitschaft mit festen Eingaben
    $mk = function (array $today, int $n = 30) use ($days) {
        $s = [];
        foreach ($days('2031-05-01', $n) as $i => $d) {
            $s['hrv'][$d] = 60 + ($i % 3) - 1; $s['resting_hr'][$d] = 50 + ($i % 3) - 1; $s['sleep_min'][$d] = 450; $s['sleep_score'][$d] = 75; $s['bb_start'][$d] = 70;
            $s['stress'][$d] = 30 + ($i % 3); $s['training_load'][$d] = $i % 2 ? 60 : 0; $s['steps'][$d] = 9000; $s['skin_temp'][$d] = 0.0 + (($i % 3) - 1) * 0.1; $s['sleep_spo2'][$d] = 96; $s['sleep_resp'][$d] = 14;
        }
        $day = Kern::addDays('2031-05-01', $n);
        foreach ($today as $k => $v) { if ($v === null) unset($s[$k][$day]); else $s[$k][$day] = $v; }
        return [$day, $s];
    };
    $prof = ['sleep_target_h' => 7.5];
    [$day, $s] = $mk(['hrv' => 60, 'resting_hr' => 50, 'sleep_min' => 460, 'sleep_score' => 80, 'bb_start' => 75, 'skin_temp' => 0, 'sleep_spo2' => 96, 'sleep_resp' => 14]);
    $r = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => null, 'workouts' => [], 'muscle' => null]);
    $t('Normale Werte: Score 75–95, Status „Gut“ oder „Top erholt“', $r['score'] >= 75 && $r['score'] <= 95 && in_array($r['status']['text'], ['Gut', 'Top erholt'], true), $r['score'] . ' ' . $r['status']['text']);
    $t('Gewichte transparent: Anteile summieren sich auf 100 %', abs(array_sum(array_column($r['parts'], 'weight')) - 100) < 0.5);
    $t('Jede Eingabe mit Wert, Vergleich zur Baseline und Bewertung', (bool)array_filter($r['components'], fn($c) => $c['key'] === 'hrv_night' && str_contains($c['cmp'], 'Baseline')));
    [$day, $s] = $mk(['hrv' => 42, 'resting_hr' => 58, 'sleep_min' => 300, 'sleep_score' => 40, 'bb_start' => 20, 'skin_temp' => 0.8, 'sleep_spo2' => 92, 'sleep_resp' => 17]);
    $r2 = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => ['energy' => 1, 'soreness' => 5, 'mood' => 2], 'workouts' => [], 'muscle' => null]);
    $t('Schlechte Werte: Score unter 45, Status „Erholung nötig“', $r2['score'] < 45 && $r2['status']['text'] === 'Erholung nötig', $r2['score'] . ' ' . $r2['status']['text']);
    $t('Warnsignal: mehrere Abweichungen → „Mögliche Erkrankung oder Überlastung“ mit Arzt-Hinweis, keine Diagnose', $r2['warning'] && str_contains($r2['warning']['title'], 'Mögliche Erkrankung') && str_contains($r2['warning']['text'], 'Arzt') && str_contains($r2['warning']['text'], 'keine Diagnose'));
    [$day, $s] = $mk(['sleep_min' => null, 'hrv' => 60]);
    $r3 = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => null, 'workouts' => [], 'muscle' => null]);
    $t('Unvollständig: kein Schlaf → keine Zahl, fehlende Werte genannt', $r3['score'] === null && $r3['status']['text'] === 'Unvollständig' && in_array('Schlaf letzte Nacht', $r3['missing'], true));
    [$day, $s] = $mk(['hrv' => 60, 'sleep_min' => 450], 10);
    $r4 = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => null, 'workouts' => [], 'muscle' => null]);
    $t('Unvollständig: Baseline unter 14 Tagen → keine Zahl', $r4['score'] === null && str_contains(implode(' ', $r4['missing']), 'Baseline'), implode(' ', $r4['missing']));
    // Property-Test: Statuszeile widerspricht nie den Kennzahlen
    $viol = 0;
    for ($i = 0; $i < 400; $i++) {
        [$day, $s] = $mk(['hrv' => 40 + mt_rand(0, 40), 'resting_hr' => 44 + mt_rand(0, 16), 'sleep_min' => 240 + mt_rand(0, 300), 'sleep_score' => mt_rand(20, 95), 'bb_start' => mt_rand(5, 100),
            'skin_temp' => mt_rand(-5, 10) / 10, 'sleep_spo2' => mt_rand(90, 98), 'sleep_resp' => mt_rand(12, 18)]);
        $x = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => mt_rand(0, 1) ? ['energy' => mt_rand(1, 5), 'soreness' => mt_rand(1, 5), 'mood' => mt_rand(1, 5)] : null, 'workouts' => [], 'muscle' => null]);
        $bad = count(array_filter($x['components'], fn($c) => $c['level'] === 'bad')); $warn = count(array_filter($x['components'], fn($c) => $c['level'] === 'warn'));
        $lv = $x['status']['level'];
        if ($x['score'] === null) { if ($lv !== 0) $viol++; continue; }
        if ($lv === 4 && ($bad || $warn)) $viol++;            // „Top erholt“ nur ohne Auffälligkeit
        if ($lv >= 3 && $bad) $viol++;                         // „Gut“ nie mit deutlich schlechtem Wert
        if ($lv === 1 && !$bad) $viol++;                       // „Erholung nötig“ nur mit deutlich schlechtem Wert
        if ($lv === 2 && !$bad && !$warn) $viol++;             // „Mittel“ nur mit Auffälligkeit
    }
    $t('Property-Test (400 Zufallstage): Statuszeile widerspricht nie den Kennzahlen', $viol === 0, "$viol Verstöße");

    // Teilbereitschaft
    [$day, $s] = $mk(['hrv' => 60, 'resting_hr' => 50, 'sleep_min' => 460, 'sleep_score' => 80, 'bb_start' => 75]);
    $musc = ['has_data' => true, 'groups' => ['beine' => 0.8, 'ruecken' => 0, 'brust' => 0.1, 'schultern' => 0, 'arme' => 0, 'rumpf' => 0], 'sets' => ['beine' => 10]];
    $r5 = Bereitschaft::compute($day, ['series' => $s, 'profile' => $prof, 'check' => null, 'workouts' => [], 'muscle' => $musc]);
    $g = array_column($r5['partial']['kraft']['groups'], null, 'key');
    $t('Teilbereitschaft Kraft: Beine nach Beintag niedrig, Oberkörper hoch („Beine: 62, Oberkörper: 91“)', $g['beine']['score'] < 60 && $g['ruecken']['score'] >= 80, $g['beine']['score'] . ' / ' . $g['ruecken']['score']);
    $t('Teilbereitschaft Ausdauer und Beweglichkeit vorhanden', $r5['partial']['ausdauer']['score'] !== null && $r5['partial']['beweglichkeit']['score'] !== null && str_contains($r5['partial']['beweglichkeit']['text'], 'Verletzungsrisiko'));

    // ================================================================ Lernende Gewichte
    Settings::set('readiness_weights', null); Settings::set('readiness_weight_log', null);
    $snap = []; $qual = [];
    foreach ($days('2031-01-01', 70) as $i => $d) {
        $snap[$d] = ['hrv_night' => 40 + ($i * 7) % 60, 'rhr' => 50 + ($i * 13) % 40, 'sleep_dur' => 60 + ($i * 11) % 40];
        if ($i % 3 === 0) $qual[$d] = ($snap[$d]['hrv_night'] - 70) / 10;  // Qualität hängt nur an der HRV
    }
    $l = Bereitschaft::learn('2031-03-15', true, $snap, $qual);
    $wNew = Bereitschaft::weights(); $def = Bereitschaft::normalize(Bereitschaft::defaults());
    $maxStep = max(array_map(fn($k) => abs($wNew[$k] - $def[$k]), array_keys($def)));
    $t('Gewichte lernen: HRV-Gewicht steigt, wenn HRV die Trainingsqualität vorhersagt', $l['done'] && $wNew['hrv_night'] > $def['hrv_night'], json_encode($l['rhos'] ?? $l));
    $t('Gewichtsanpassung begrenzt (höchstens 0,02 + Rundung je Schritt)', $maxStep <= 0.025, (string)$maxStep);
    $t('Änderungsprotokoll mit Grund (ρ, Anzahl)', !empty(Settings::get('readiness_weight_log')[0]['changes'][0]['rho']));
    $t('Lernen erst nach 7 Tagen wieder', Bereitschaft::learn('2031-03-17', false, $snap, $qual)['done'] === false);
    $t('Unter 56 Tagen: kein Lernen', Bereitschaft::learn('2031-04-01', true, array_slice($snap, 0, 40, true), $qual)['done'] === false);
    Bereitschaft::reset();
    $t('Zurücksetzen stellt die Startwerte her', Bereitschaft::weights() == $def && Settings::get('readiness_weight_log')[0]['kind'] === 'zurückgesetzt');

    // ================================================================ Vorschläge
    $good = ['score' => 85, 'warning' => null, 'acwr' => 1.0]; $mid = ['score' => 55, 'warning' => null, 'acwr' => 1.0]; $low = ['score' => 35, 'warning' => null, 'acwr' => 1.0];
    $duty = [['title' => 'Lauf 30 Min', 'minutes' => 60, 'duty' => true]];
    $own = [['title' => 'Lauf', 'minutes' => 60, 'duty' => false]];
    $ctx = ['week_load' => 200, 'week_target' => 400, 'long_run_10d' => true, 'hard_run_7d' => false];
    $a1 = Bereitschaft::advise($low, $duty, [], $ctx);
    $t('Pflicht-Einheit bleibt unverändert, auch bei schlechten Werten (kein Entwurf)', $a1['mode'] === 'pflicht' && $a1['draft'] === null && str_contains($a1['text'], 'unverändert'));
    $a2 = Bereitschaft::advise($mid, $own, [], $ctx);
    $t('Mittlere Bereitschaft: „Intensität senken (40 statt 60 Minuten, Zone 2)“', $a2['mode'] === 'senken' && str_contains($a2['text'], '40 statt 60 Minuten') && str_contains($a2['text'], 'Zone 2'), $a2['text']);
    $a3 = Bereitschaft::advise($good, [], [], $ctx);
    $t('Hohe Bereitschaft, Woche unter Ziel: zusätzliches Training (Intervalle, weil keine harte Einheit)', $a3['mode'] === 'zusatz' && $a3['draft']['kind'] === 'intervalle', json_encode($a3['draft']));
    $a4 = Bereitschaft::advise($good, [], $duty, $ctx);
    $t('Pflicht morgen: keine Intervalle heute, Hinweis auf Wechselwirkung', $a4['draft']['kind'] !== 'intervalle' && str_contains(implode(' ', $a4['notes']), 'Pflicht-Einheit'), json_encode($a4['draft']));
    $a5 = Bereitschaft::advise($good, [], $duty, $ctx + ['hard_run_7d' => true, 'weak_group' => 'beine', 'weak_sets' => 2]);
    $t('Pflicht morgen: kein harter Beintag', $a5['draft']['kind'] !== 'kraft' || ($a5['draft']['group'] ?? '') !== 'beine', json_encode($a5['draft']));
    $a6 = Bereitschaft::advise(['score' => null, 'warning' => null], $own, [], $ctx);
    $t('Ohne Bereitschaft keine erfundene Empfehlung', $a6['mode'] === 'offen' && $a6['draft'] === null);
    $slot = Bereitschaft::freeSlot('2031-06-01', 45, [[strtotime('2031-06-01 16:30'), strtotime('2031-06-01 19:00')]]);
    $t('Entwurf im Kalender: freier Platz, nicht über Terminen', $slot && (strtotime($slot[0]) >= strtotime('2031-06-01 19:00') || strtotime($slot[1]) <= strtotime('2031-06-01 16:30')), json_encode($slot));
    // annehmen/ablehnen
    Db::run("INSERT INTO d3_suggestions (day, kind, title, start_at, end_at, reason) VALUES ('2031-06-01','mobility','Mobility (Vorschlag)','2031-06-01 18:00:00','2031-06-01 18:20:00','Test')");
    $sid = (int)Db::pdo()->lastInsertId();
    $acc = Bereitschaft::decide($sid, true);
    $ev = Db::one('SELECT origin, title, category FROM d3_calendar_events WHERE id = ?', [$acc['event_id']]);
    $t('Annehmen: Termin im Kalender (vom Coach, verschiebbar), Titel ohne „Vorschlag“', $ev && $ev['origin'] === 'coach' && $ev['title'] === 'Mobility' && $ev['category'] === 'sport', json_encode($ev));
    try { Bereitschaft::decide($sid, false); $t('Doppelte Entscheidung abgelehnt', false); } catch (InvalidArgumentException) { $t('Doppelte Entscheidung abgelehnt', true); }

    // ================================================================ Kraft (Etappe 3)
    $e = Kraft::e1rm(100, 5);
    $t('1RM: 100 kg × 5 → Brzycki 112,5, Epley 116,7, Methode Brzycki', $e['value'] === 112.5 && $e['epley'] === 116.7 && $e['method'] === 'Brzycki', json_encode($e));
    $e2 = Kraft::e1rm(60, 12);
    $t('1RM: 60 kg × 12 → Epley 84 (über 10 Wdh.)', $e2['value'] === 84.0 && $e2['method'] === 'Epley', json_encode($e2));
    $t('1RM: 1 Wiederholung = Gewicht; über 20 keine Schätzung', Kraft::e1rm(80, 1)['value'] === 80.0 && Kraft::e1rm(20, 25) === null);
    $mkSet = fn($w, $d, $name, $no, $kg, $reps, $rir = null, $parts = '') => ['workout_id' => $w, 'ex_order' => 1, 'exercise_id' => 0, 'exercise_name' => $name, 'set_no' => $no, 'set_type' => 0,
        'weight' => $kg, 'reps' => $reps, 'rir' => $rir, 'performed_at' => $d, 'duration_min' => 50, 'body_parts' => $parts, 'target_muscles' => ''];
    $sets = [$mkSet(1, '2031-06-02 18:00:00', 'Bench Press', 1, 80, 8, 2), $mkSet(1, '2031-06-02 18:00:00', 'Bench Press', 2, 80, 8, 2), $mkSet(1, '2031-06-02 18:00:00', 'Bench Press', 3, 80, 7, 1),
        $mkSet(1, '2031-06-02 18:00:00', 'Bench Press', 3, 80, 7, 1), // doppelt
        $mkSet(1, '2031-06-02 18:00:00', 'Bench Press', 4, 40, 15, 8), // leicht
        $mkSet(1, '2031-06-02 18:00:00', 'Zottel-Maschine', 1, 30, 10, 2, 'Upper Arms, Forearms')];
    $en = Kraft::enrich(Kraft::dedupe($sets), []);
    $h = Kraft::hardSetsByMuscle($en);
    $t('Doppelte Sätze zählen nur einmal', count(Kraft::dedupe($sets)) === 5);
    $t('Harte Sätze je Muskel: Brust 3, Trizeps 1,5 (Nebenmuskel halb), leichter Satz zählt nicht', $h['muscles']['brust'] == 3 && $h['muscles']['trizeps'] == 1.5, json_encode(array_filter($h['muscles'])));
    $unk = array_values(array_filter($en, fn($x) => $x['exercise_name'] === 'Zottel-Maschine'))[0]['map'];
    $t('Unbekannte Übung: Vorschlag aus Lyfta-Angaben, zählt aber erst nach Bestätigung', !$unk['confirmed'] && $unk['source'] === 'vorschlag' && in_array('unterarme', $unk['primary'], true) && $h['muscles']['unterarme'] == 0, json_encode($unk));
    Kraft::saveMapping('Zottel-Maschine', ['bizeps'], ['unterarme'], 'zug');
    $h2 = Kraft::hardSetsByMuscle(Kraft::enrich(Kraft::dedupe($sets)));
    $t('Nach Bestätigung zählt die Übung (Bizeps 1)', $h2['muscles']['bizeps'] == 1);
    $t('Volumen: Sätze × Wiederholungen × Gewicht', array_sum(array_column($en, 'volume')) == 80 * 8 * 2 + 80 * 7 + 40 * 15 + 30 * 10);
    // Plateau
    $mkSess = fn($d, $e1) => ['day' => $d, 'e1rm' => $e1, 'top_weight' => 80.0, 'reps_at_top' => 8, 'sets' => 3, 'hard' => 3, 'volume' => 1000.0, 'method' => 'Brzycki', 'reps' => 24];
    $flat = []; $up = [];
    foreach ($days('2031-04-01', 70) as $i => $d) if ($i % 4 === 0) { $flat[] = $mkSess($d, 100 + ($i % 8 ? 0.3 : 0)); $up[] = $mkSess($d, 90 + $i * 0.3); }
    $p1 = Kraft::plateau($flat, '2031-06-09'); $p2 = Kraft::plateau($up, '2031-06-09');
    $t('Plateau erkannt: 1RM seit Wochen gleich', $p1['is'] && $p1['checked'], $p1['text']);
    $t('Kein Plateau bei steigendem 1RM', !$p2['is'] && $p2['checked'], $p2['text']);
    $adv = Kraft::advice($up, $p2, 'Bench Press');
    $t('Empfehlung mit sichtbarer Regel (doppelte Progression)', $adv['action'] === 'wdh' && str_contains($adv['rule'], 'doppelte Progression'));
    $adv2 = Kraft::advice(array_merge($up, [['day' => '2031-06-10', 'e1rm' => 120.0, 'top_weight' => 80.0, 'reps_at_top' => 12] + $mkSess('2031-06-10', 120)]), $p2, 'Bench Press');
    $t('12 Wiederholungen erreicht → Gewicht erhöhen', $adv2['action'] === 'gewicht' && str_contains($adv2['text'], '82,5 kg'), $adv2['text']);
    $rec = Kraft::records([$mkSess('2031-06-01', 100), $mkSess('2031-06-05', 104)]);
    $t('Rekord (PR) erkannt', count($rec) === 1 && str_contains($rec[0]['what'][0], '1RM'));
    // Zeitzone: Satz kurz vor Mitternacht zählt zum richtigen Tag
    $late = Kraft::enrich([$mkSet(9, '2031-06-02 23:40:00', 'Bench Press', 1, 80, 8, 2)]);
    $t('Zeitzonen: Satz um 23:40 zählt zum selben Tag', $late[0]['day'] === '2031-06-02');
    // Belastung 72 h → Teilbereitschaft
    $fat = Kraft::fatigue('2031-06-03', [$mkSet(1, '2031-06-02 18:00:00', 'Back Squat', 1, 100, 5, 1), $mkSet(1, '2031-06-02 18:00:00', 'Back Squat', 2, 100, 5, 1), $mkSet(1, '2031-06-02 18:00:00', 'Back Squat', 3, 100, 5, 1),
        $mkSet(1, '2031-06-02 18:00:00', 'Romanian Deadlift', 1, 90, 8, 2), $mkSet(1, '2031-06-02 18:00:00', 'Romanian Deadlift', 2, 90, 8, 2), $mkSet(1, '2031-06-02 18:00:00', 'Romanian Deadlift', 3, 90, 8, 2)]);
    $t('Muskelbelastung 72 h: Beine belastet, Brust frei', $fat['groups']['beine'] > 0.3 && $fat['groups']['brust'] == 0, json_encode($fat['groups']));
    $bal = Kraft::balance(['muscles' => ['brust' => 12, 'schulter_vorn' => 6, 'trizeps' => 6, 'latissimus' => 3, 'oberer_ruecken' => 3, 'bizeps' => 2] + array_fill_keys(array_keys(Kraft::MUSCLES), 0)], ['beinbeuger' => ['Fußball']]);
    $t('Balance: zu viel Druck gegenüber Zug erkannt, Ziel-Muskel Beinbeuger „zu wenig“', $bal['push_pull'] > 1.3 && str_contains(implode(' ', $bal['notes']), 'Druck') && str_contains(implode(' ', $bal['notes']), 'Beinbeuger'), json_encode($bal['notes']));
    $wr = Kraft::weekReport('2035-01-10');
    $t('Kraft-Wochenbericht ohne Daten: keine erfundene Empfehlung', !$wr['weak'] && str_contains(implode(' ', $wr['next']), 'keine Empfehlung'), json_encode($wr['next'], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) { $t('Unerwarteter Fehler', false, get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    Db::rollBack();
    Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
