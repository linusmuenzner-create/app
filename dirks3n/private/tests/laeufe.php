<?php
/**
 * Update 15: Tests für Strava, Lauf-Analyse (Etappe 4) und Lauf-Zonen (Etappe 5).
 * Aufruf: php private/tests/laeufe.php – alles in einer Transaktion, wird zurückgerollt. Kein echter Strava-Zugriff (Mock).
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();
Db::begin();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL; };
mt_srand(7);
$rnd = fn(float $sd) => (mt_rand() / mt_getrandmax() - 0.5) * 2 * $sd;
/** Synthetischer Lauf: Sekundenwerte; $hr fn(t), $v fn(t) m/s, $elev fn(dist) */
$run = function (int $sec, callable $v, callable $hr, ?callable $elev = null, int $step = 1) use ($rnd) {
    $rows = []; $d = 0.0;
    for ($t = 0; $t <= $sec; $t += $step) { $sp = $v($t); if ($t) $d += $sp * $step; $rows[] = ['t' => $t, 'hr' => $hr($t), 'speed' => $sp, 'dist' => $d, 'elev' => $elev ? $elev($d) : 100.0, 'cad' => 170, 'temp' => 12.0]; }
    return $rows;
};

try {
    // ================================================================ Rechenbausteine
    $t('Minetti: flach = Faktor 1, 10 % bergauf ≈ 1,66, 10 % bergab < 1', abs(Laeufe::gapFactor(0) - 1) < 1e-9 && abs(Laeufe::gapFactor(0.1) - 1.658) < 0.01 && Laeufe::gapFactor(-0.1) < 1);
    $flat = Laeufe::compute(['id' => 0, 'start_at' => '2031-03-01 08:00:00', 'activity' => 'Laufen', 'source' => 'garmin', 'distance_km' => null, 'duration_min' => 25, 'avg_hr' => null, 'details_json' => null],
        $run(1500, fn($t) => 1000 / 300, fn($t) => 150), Zonen::build(['hfmax' => 200, 'lthr' => 175, 'tp' => 270]));
    $t('5 km in 25:00 flach: Tempo 5:00, GAP 5:00, 5 Splits à 5:00', $flat['pace'] === '5:00' && $flat['gap'] === '5:00' && count($flat['splits']) === 5 && count(array_filter($flat['splits'], fn($x) => abs($x['pace_s'] - 300) <= 1)) === 5, json_encode([$flat['pace'], $flat['gap'], array_column($flat['splits'], 'pace')]));
    $t('Effizienzfaktor = m/min ÷ Puls (200 ÷ 150 = 1,333)', abs($flat['ef'] - 1.333) < 0.01, (string)$flat['ef']);
    $t('Schrittlänge aus Tempo und Kadenz (3,33 m/s, 170 Schritte → 118 cm)', $flat['stride_cm'] === 118, (string)$flat['stride_cm']);
    $hill = Laeufe::compute(['id' => 0, 'start_at' => '2031-03-01 08:00:00', 'activity' => 'Laufen', 'source' => 'garmin', 'distance_km' => null, 'duration_min' => 20, 'avg_hr' => null, 'details_json' => null],
        $run(1200, fn($t) => 2.5, fn($t) => 160, fn($d) => 100 + 0.05 * $d), Zonen::build(['hfmax' => 200, 'lthr' => 175, 'tp' => 270]));
    $t('Bergauf (5 %): GAP schneller als echtes Tempo, Höhenmeter ≈ 150', $hill['gap_s'] < $hill['pace_s'] - 40 && abs($hill['elev_up'] - 150) <= 6, $hill['pace'] . ' / ' . $hill['gap'] . ' / ' . $hill['elev_up']);
    // Entkopplung: 60 min gleichmäßig, Puls steigt von 140 auf 154 → ~ 5 %
    $dec = Laeufe::compute(['id' => 0, 'start_at' => '2031-03-01 08:00:00', 'activity' => 'Laufen', 'source' => 'garmin', 'distance_km' => null, 'duration_min' => 60, 'avg_hr' => null, 'details_json' => null],
        $run(3600, fn($t) => 3.0, fn($t) => 140 + 14 * $t / 3600), Zonen::build(['hfmax' => 200, 'lthr' => 175, 'tp' => 270]))['decoupling'];
    $t('Aerobe Entkopplung: Puls-Drift erkannt (ca. 4 bis 6 %), Einlaufen übersprungen', $dec && $dec['pct'] > 3.5 && $dec['pct'] < 6.5 && $dec['warmup_skipped'] && $dec['steady'], json_encode($dec));
    $dec0 = Laeufe::decoupling(Laeufe::prepare($run(3600, fn($t) => 3.0, fn($t) => 145)));
    $t('Konstanter Puls: Entkopplung ≈ 0, Bewertung gut', $dec0 && abs($dec0['pct']) < 0.5 && $dec0['rating'] === 'gut');
    $t('Unter 20 Minuten: keine Entkopplung (null)', Laeufe::decoupling(Laeufe::prepare($run(900, fn($t) => 3.0, fn($t) => 145))) === null);
    $z = Laeufe::zoneTimes(Laeufe::prepare($run(1200, fn($t) => 3.0, fn($t) => $t < 600 ? 140 : 170)), Zonen::build(['hfmax' => 200, 'lthr' => 175, 'tp' => 270]));
    $t('Zeit in Pulszonen: 10 min Zone 2, 10 min Zone 4 (LTHR 175: Z2 ab 140, Z4 ab 166)', abs($z['hr'][1] - 600) <= 2 && abs($z['hr'][3] - 600) <= 2, json_encode($z['hr']));
    $miss = Laeufe::compute(['id' => 0, 'start_at' => '2031-03-01 08:00:00', 'activity' => 'Laufen', 'source' => 'strava', 'distance_km' => 5, 'duration_min' => 25, 'avg_hr' => null, 'details_json' => null], [], Zonen::build(['hfmax' => 200]));
    $t('Ohne Sekundenwerte: „nicht geliefert“ statt erfundener Werte', $miss['decoupling'] === null && $miss['avg_hr'] === null && str_contains($miss['missing_text'], 'Puls') && str_contains($miss['missing_text'], 'nicht geliefert') && $miss['pace'] === '5:00');

    // ================================================================ Trends
    $fx = Laeufe::fixedFrom(Laeufe::prepare($run(1800, fn($t) => 1000 / 330, fn($t) => 148)), 330, 148);
    $t('Puls bei festem Tempo (5:30) und Tempo bei festem Puls (148)', $fx['hr_at_pace'] === 148 && $fx['pace_at_hr'] === 330, json_encode($fx));
    $wk = []; foreach ([20, 20, 20, 20, 30] as $i => $km) $wk[] = ['week' => "W$i", 'from' => Kern::addDays('2031-03-03', 7 * $i), 'km' => $km];
    $r = Laeufe::ramp($wk, '2031-04-06');
    $t('Wochenrampe: +50 % → Warnung Verletzungsrisiko', $r['level'] === 'bad' && $r['pct'] == 50 && str_contains($r['text'], 'Verletzungsrisiko'), json_encode($r));
    $t('Wochenrampe: unter 5 Wochen keine Bewertung', Laeufe::ramp(array_slice($wk, 0, 3), '2031-04-06')['level'] === null);
    $d = Laeufe::distribution([3000, 12000, 10000, 2000, 500]);
    $t('Verteilung: Typ und Hinweis „zu viel mittlere Intensität“', $d['pct']['locker'] < 75 && $d['type'] === 'pyramidal' && str_contains($d['text'], 'mittlere Intensität'), json_encode($d));
    $pr = Laeufe::predictions([['day' => '2031-03-20', 'km' => 5.0, 'min' => 25.0, 'moving_min' => 25.0]], '2031-03-31', []);
    $t('Eigene Prognose (Riegel): 5 km in 25:00 → 10 km 52:07, Garmin „nicht geliefert“', $pr['list'][1]['own_text'] === '52:07' && $pr['list'][1]['garmin_text'] === 'nicht geliefert' && str_contains($pr['basis'], 'Riegel'), json_encode($pr['list'][1]));
    $given = [];
    foreach (range(0, 8) as $i) $given[] = ['day' => Kern::addDays('2031-01-05', 7 * $i), 'km' => 8, 'min' => 44, 'pace_s' => 330, 'gap_s' => 330, 'avg_hr' => 150, 'ef' => 1.2 + 0.02 * $i, 'zones' => null, 'temp' => null,
        'samples' => $run(1800, fn($t) => 1000 / 330, fn($t) => 152 - $i)];
    $tr = Laeufe::trends('2031-03-10', 90, 330, 145, $given);
    $t('Trend: Puls bei 5:30 sinkt → „besser“; EF steigt → „besser“', $tr['fix_pace']['trend']['verdict'] === 'besser' && $tr['ef']['trend']['verdict'] === 'besser', json_encode([$tr['fix_pace']['trend'], $tr['ef']['trend']]));
    $t('Temperatur-Einfluss: unter 21 Läufen ehrlich „zu wenige“', str_contains($tr['temperature']['text'], 'Zu wenige'));

    // ================================================================ Zusammenführen Garmin + Strava
    $ins = function ($src, $start, $min, $km) { Db::run('INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, distance_km, avg_hr) VALUES (?,?,?,?,?,?,?,?)',
        [$src, 'Laufen', 'cardio', $start, date('Y-m-d H:i:s', strtotime($start) + (int)($min * 60)), $min, $km, 150]); return (int)Db::pdo()->lastInsertId(); };
    $g = $ins('garmin', '2031-03-05 18:00:00', 40, 8.0); $s = $ins('strava', '2031-03-05 18:00:20', 39.5, 8.05);
    $g2 = $ins('garmin', '2031-03-06 18:00:00', 40, 8.0); $s2 = $ins('strava', '2031-03-06 18:00:05', 40, 12.0);
    $n = Laeufe::autoMerge('2031-03-01');
    $mergedInto = fn($id) => Db::value('SELECT merged_into FROM d3_workout_overrides WHERE workout_id = ?', [$id]);
    $t('Gleicher Lauf aus Garmin und Strava → eine Aktivität, Garmin bleibt', $n === 1 && (int)$mergedInto($s) === $g);
    $t('Gleiche Zeit, aber Distanz 50 % anders → nicht zusammengeführt', $mergedInto($s2) === null);
    $src = Laeufe::sources($g);
    $t('Quelle sichtbar: Garmin (Haupt) und Strava (verknüpft)', count($src) === 2 && $src[0]['source'] === 'garmin' && $src[1]['source'] === 'strava');
    Workouts::split($s);
    $t('Trennen respektiert: autoMerge führt nicht erneut zusammen', Laeufe::autoMerge('2031-03-01') === 0 && $mergedInto($s) === null);

    // ================================================================ Strava OAuth (Mock)
    Settings::set('strava_client_id', '12345'); Settings::set('strava_secret_enc', Crypto::encrypt(str_repeat('ab', 20)));
    $calls = [];
    Strava::$transport = function ($m, $url, $h, $body) use (&$calls) {
        $calls[] = [$m, $url, $h, $body];
        if (str_contains($url, '/oauth/token')) return [200, json_encode(['access_token' => 'AT-geheim-123', 'refresh_token' => 'RT-geheim-456', 'expires_at' => time() + 21600, 'athlete' => ['id' => 99]]), []];
        if (str_contains($url, '/athlete/activities') && str_contains($url, 'after=')) return [200, json_encode([
            ['id' => 501, 'name' => 'Abendlauf', 'sport_type' => 'Run', 'start_date' => '2031-03-07T17:00:00Z', 'start_date_local' => '2031-03-07T18:00:00Z', 'elapsed_time' => 1800, 'moving_time' => 1750, 'distance' => 6000, 'average_heartrate' => 151, 'total_elevation_gain' => 40, 'map' => ['summary_polyline' => 'abc']],
            ['id' => 502, 'name' => 'Rad', 'sport_type' => 'Ride', 'start_date' => '2031-03-08T09:00:00Z', 'start_date_local' => '2031-03-08T10:00:00Z', 'elapsed_time' => 3600, 'distance' => 25000]]), []];
        if (str_contains($url, '/athlete/activities')) return [200, '[]', []];
        if (str_contains($url, '/streams')) return [200, json_encode(['time' => ['data' => range(0, 1800, 10)], 'heartrate' => ['data' => array_fill(0, 181, 150)], 'velocity_smooth' => ['data' => array_fill(0, 181, 3.33)],
            'distance' => ['data' => array_map(fn($t) => $t * 3.33, range(0, 1800, 10))], 'cadence' => ['data' => array_fill(0, 181, 85)]]), []];
        return [404, '{}', []];
    };
    $url = Strava::authorizationUrl();
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    $t('Anmelde-Adresse: offizielles Strava-OAuth, nur Lesen, mit Einmal-Code', str_starts_with($url, 'https://www.strava.com/oauth/authorize') && $q['scope'] === 'read,activity:read_all' && strlen($q['state']) === 64 && !str_contains($url, 'client_secret'));
    try { Strava::handleCallback(str_repeat('0', 64), 'code'); $t('Fremder Einmal-Code abgelehnt', false); } catch (RuntimeException) { $t('Fremder Einmal-Code abgelehnt', true); }
    Strava::handleCallback($q['state'], 'code-xyz', 'read,activity:read_all');
    $row = Db::one("SELECT access_token, refresh_token FROM d3_oauth_tokens WHERE provider = 'strava'");
    $t('Tokens verschlüsselt gespeichert (kein Klartext in der Datenbank)', $row && !str_contains($row['access_token'], 'AT-geheim') && !str_contains($row['refresh_token'], 'RT-geheim') && Crypto::decrypt($row['access_token']) === 'AT-geheim-123');
    try { Strava::handleCallback($q['state'], 'code-xyz'); $t('Einmal-Code nur einmal gültig', false); } catch (RuntimeException) { $t('Einmal-Code nur einmal gültig', true); }
    $st = Strava::status();
    $t('Status ohne Geheimnisse (kein Token, kein Secret im Status)', $st['connected'] && $st['secret_set'] && !str_contains(json_encode($st), 'geheim') && !str_contains(json_encode($st), str_repeat('ab', 20)));
    $sy = Strava::sync(8);
    $w = Db::one("SELECT w.* FROM d3_strava_activities s JOIN d3_workouts w ON w.id = s.workout_id WHERE s.strava_id = '501'");
    $t('Abruf: Lauf und Rad gespeichert, Lauf als Training (Quelle Strava, 6 km, Puls 151)', $sy['ok'] && $sy['saved'] === 2 && $w && $w['source'] === 'strava' && (float)$w['distance_km'] === 6.0 && (int)$w['avg_hr'] === 151, json_encode($sy));
    $t('Sekundenwerte (Streams) für den Strava-Lauf geladen, Kadenz verdoppelt (85 → 170)', (int)Db::value('SELECT COUNT(*) FROM d3_activity_samples WHERE workout_id = ?', [$w['id']]) === 181 && Laeufe::compute($w)['cadence'] === 170);
    $t('Bearer-Token nur im Header, nie in der Adresse', !array_filter($calls, fn($c) => str_contains($c[1], 'AT-geheim')) && (bool)array_filter($calls, fn($c) => in_array('Authorization: Bearer AT-geheim-123', $c[2], true)));
    Strava::storeActivity(['id' => 501, 'name' => 'Abendlauf', 'sport_type' => 'Run', 'start_date' => '2031-03-07T17:00:00Z', 'elapsed_time' => 1800, 'distance' => 6000]);
    $t('Erneuter Abruf: keine Dublette', (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE source = 'strava' AND start_at LIKE '2031-03-07%'") === 1);
    try { Strava::saveApp('abc', ''); $t('Falsche Client-ID abgelehnt', false); } catch (InvalidArgumentException) { $t('Falsche Client-ID abgelehnt', true); }
    Strava::disconnect();
    $t('Trennen löscht die Tokens', !Strava::isConnected() && !Db::value("SELECT 1 FROM d3_oauth_tokens WHERE provider = 'strava'"));
    Strava::$transport = null;

    // ================================================================ Lauf-Zonen
    $mk = function (int $peak, int $hard20 = 0, int $id = 1, string $day = '2031-03-01') use ($run, $rnd) {
        // 40 min locker 145, kurz Spitze, optional 25 min gleichmäßig hart
        $hr = function ($t) use ($peak, $hard20) { if ($hard20 && $t >= 600 && $t < 2100) return $hard20 + (($t % 7) - 3) * 0.3; if ($t >= 2300 && $t < 2330) return $peak; return 145 + (($t % 5) - 2); };
        $v = fn($t) => $hard20 && $t >= 600 && $t < 2100 ? 1000 / 260 : 1000 / 340;
        return ['id' => $id, 'day' => $day, 'samples' => $run(2400, $v, $hr)];
    };
    $runs = [$mk(192, 0, 1, '2031-02-01'), $mk(195, 176, 2, '2031-02-10'), $mk(194, 0, 3, '2031-02-20'), $mk(193, 0, 4, '2031-03-01')];
    $spike = $mk(150, 0, 5, '2031-03-02'); foreach ($spike['samples'] as &$x) if ($x['t'] >= 1000 && $x['t'] < 1003) $x['hr'] = 239; unset($x);
    $runs[] = $spike;
    $est = Zonen::estimate('2031-03-05', ['runs' => $runs, 'rest' => 48]);
    $t('HFmax: 99. Perzentil der 5-s-Spitzen (≈ 195), Sensorspitze 239 ignoriert', $est['basis']['hfmax'] >= 193 && $est['basis']['hfmax'] <= 195, json_encode($est['detail']['hfmax']['from']));
    $t('HFmax mit Altersformel als Grenze (Jahrgang 2007) und Belegen (Läufe)', $est['detail']['hfmax']['age']['age'] === 24 && count($est['detail']['hfmax']['from']) >= 3 && str_contains($est['detail']['hfmax']['how'], '2007'));
    $t('LTHR: 95 % der härtesten gleichmäßigen 20 min (176 → 167)', $est['basis']['lthr'] === 167, json_encode($est['detail']['lthr']['methods']));
    $t('Schwellentempo aus 20 min (4:20 → ca. 4:34)', abs($est['basis']['tp'] - 274) <= 3, (string)$est['basis']['tp']);
    $est2 = Zonen::estimate('2031-03-05', ['runs' => $runs, 'rest' => 48, 'garmin' => ['lthr' => 171]]);
    $t('Garmin-Laktatschwelle fließt ein (Median der Wege)', $est2['basis']['lthr'] === 169 && isset($est2['detail']['lthr']['methods']['garmin']));
    $zb = Zonen::build(['hfmax' => 195, 'lthr' => 170, 'tp' => 270, 'rest' => 48]);
    $t('Zonen nach % LTHR: Z2 ab 136, Z4 ab 162, Z5 ab 170; Tempozonen vorhanden', $zb['hr'][1]['from'] === 136 && $zb['hr'][3]['from'] === 162 && $zb['hr'][4]['from'] === 170 && count($zb['pace']) === 5);
    $zk = Zonen::build(['hfmax' => 195, 'lthr' => 170, 'rest' => 48], 'karvonen');
    $t('Karvonen (Herzfrequenzreserve): Z1 ab 122 (48 + 0,5 × 147)', $zk['model'] === 'karvonen' && $zk['hr'][0]['from'] === 122);
    Settings::set('run_zones', null);
    $t('Bisher keine Läufe: Altersformel, als „vorläufig“ gekennzeichnet', Zonen::current()['source'] === 'vorläufig');

    // Stabilität
    Settings::set('run_zones', null); Settings::set('run_zones_log', null);
    $E = fn(int $lthr, string $latest, int $hf = 195, int $tp = 270) => ['basis' => ['hfmax' => $hf, 'lthr' => $lthr, 'tp' => $tp, 'rest' => 48], 'latest' => $latest, 'runs' => 6, 'confidence' => 'mittel'];
    Zonen::update('2031-03-01', $E(170, 'a'));
    $t('Erste Schätzung wird übernommen und protokolliert', Zonen::current()['basis']['lthr'] === 170 && Settings::get('run_zones_log')[0]['kind'] === 'erste Schätzung');
    $u1 = Zonen::update('2031-03-09', $E(173, 'b'));
    $t('Änderung +1,8 %, aber noch nicht bestätigt → Vorschlag, nicht übernommen', Zonen::current()['basis']['lthr'] === 170 && isset($u1['pending']['fields']['lthr']) && str_contains($u1['pending']['fields']['lthr']['why'], 'bestätigt'));
    $u2 = Zonen::update('2031-03-10', $E(173, 'c'));
    $t('Durch zweiten Lauf bestätigt, ≤ 3 %, letzte Änderung > 7 Tage → automatisch übernommen', Zonen::current()['basis']['lthr'] === 173 && $u2['applied'][0]['field'] === 'lthr');
    $log = Settings::get('run_zones_log')[0];
    $t('Protokoll: „Zone 2 geändert von 136–152 auf 138–155“ mit Grund', $log['kind'] === 'automatisch' && in_array('Zone 2 geändert von 136–152 auf 138–155 bpm', $log['zones'], true) && str_contains($log['reason'], '3 %'), json_encode($log['zones']));
    Zonen::update('2031-03-12', $E(175, 'x')); $uw = Zonen::update('2031-03-13', $E(175, 'y'));
    $t('Höchstens einmal pro Woche: bestätigte kleine Änderung binnen 7 Tagen wartet als Vorschlag', Zonen::current()['basis']['lthr'] === 173 && str_contains($uw['pending']['fields']['lthr']['why'] ?? '', '7 Tagen'), json_encode($uw['pending']));
    Zonen::update('2031-03-20', $E(183, 'd')); $u3 = Zonen::update('2031-03-21', $E(183, 'e'));
    $t('Sprung über 3 % (+5,8 %) → nur Vorschlag mit Begründung', Zonen::current()['basis']['lthr'] === 173 && str_contains($u3['pending']['fields']['lthr']['why'], 'über 3 %'));
    Zonen::update('2031-03-24', $E(183, 'h'));
    Zonen::accept('lthr');
    $t('„Übernehmen“ setzt den Vorschlag', Zonen::current()['basis']['lthr'] === 183 && Settings::get('run_zones_log')[0]['kind'] === 'übernommen');
    Zonen::setManual(['hfmax' => 198]);
    Zonen::update('2031-04-10', $E(183, 'i', 190)); Zonen::update('2031-04-11', $E(183, 'j', 191));
    $t('Manuell eingetragener Wert wird nicht automatisch geändert', Zonen::current()['basis']['hfmax'] === 198 && in_array('hfmax', Zonen::current()['manual'], true));
    try { Zonen::setManual(['lthr' => 300]); $t('Unsinnige Eingabe abgelehnt', false); } catch (InvalidArgumentException) { $t('Unsinnige Eingabe abgelehnt', true); }
    $cg = Zonen::compareGarmin(Zonen::current()['hr']);
    $t('Garmin-Zonen: ehrlich „nicht geliefert“, abtippen möglich', !$cg['have'] && str_contains($cg['text'], 'nicht geliefert'));
    Zonen::saveGarmin([100, 130, 145, 160, 175]);
    $cg = Zonen::compareGarmin(Zonen::current()['hr']);
    $t('Vergleich mit Garmin-Zonen zeigt Abweichung je Zone', $cg['have'] && count($cg['rows']) === 5 && $cg['rows'][1]['diff'] === Zonen::current()['hr'][1]['from'] - 130);
    Settings::set('run_zones', ['model' => 'lthr', 'basis' => ['hfmax' => 198, 'lthr' => 183, 'tp' => 270, 'rest' => 48], 'manual' => ['hfmax']]);
    Zonen::reset();
    $t('Zurücksetzen: manuelle Sperre weg, protokolliert', Zonen::current()['manual'] === [] && in_array('zurückgesetzt', array_column(Settings::get('run_zones_log'), 'kind'), true));
} catch (Throwable $e) { $t('Unerwarteter Fehler', false, get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    Strava::$transport = null;
    Db::rollBack();
    Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
