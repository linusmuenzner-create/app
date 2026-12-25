<?php
/**
 * Update 14: Tests für den Garmin-Daten-Explorer – php private/tests/explorer.php
 * Etappe 1: Registry, Garmin-Zuordnung (Registry-Felder, Tagesverläufe, Aktivitätsdetails), Tageswerte aus Verläufen, Datenkatalog.
 * Etappe 2: Verknüpfungen (Tageszeitachse, Erholungsrechnung, Muster ab 14 Punkten, Belastung), Befunde, Zeitzonen/Sommerzeit.
 * Etappe 3: Explorer-Daten (Detail, Tag, Rohdaten, Export, Vergleich) für jede Datenart – auch ohne Daten fehlerfrei.
 * Etappe 4: Startseite (Reihenfolge, Morgen/Abend, Konflikte, Leer-/Fehlerzustände).
 * Läuft in einer Transaktion auf Tagen im Jahr 2031 – danach ist alles zurückgerollt.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };
$tz = new DateTimeZone('Europe/Berlin');
$ts = fn(string $local) => (new DateTimeImmutable($local, $tz))->getTimestamp();
$clean = function () {
    Db::run("DELETE FROM d3_health_samples WHERE start_at >= '2031-01-01' AND start_at < '2032-01-01'");
    Db::run("DELETE FROM d3_intraday WHERE ts >= '2031-01-01' AND ts < '2032-01-01'");
    Db::run("DELETE FROM d3_workouts WHERE start_at >= '2031-01-01' AND start_at < '2032-01-01'");
    Db::run("DELETE FROM d3_daily_metrics WHERE day >= '2031-01-01' AND day < '2032-01-01'");
    Db::run("DELETE FROM d3_garmin_raw WHERE day >= '2031-01-01' AND day < '2032-01-01'");
    if (Aggregator::hasTable('d3_insights')) Db::run("DELETE FROM d3_insights WHERE day >= '2031-01-01' AND day < '2032-01-01'");
    if (Aggregator::hasTable('d3_tag_kennzahlen')) Db::run("DELETE FROM d3_tag_kennzahlen WHERE day >= '2031-01-01' AND day < '2032-01-01'");
};

Db::begin();
try {
    $clean();
    // ================================================================ Etappe 1: Registry
    $all_ = Metrics::all();
    $bad = [];
    foreach ($all_ as $k => $m) {
        if (!isset(Metrics::GROUPS[$m['g']])) $bad[] = "$k: Gruppe";
        if (!in_array($m['agg'], ['sum', 'avg', 'last', 'min', 'max', 'derived'], true)) $bad[] = "$k: agg";
        if (!in_array($m['fmt'], ['num', 'min', 'clock', 'sec'], true)) $bad[] = "$k: fmt";
        if (trim($m['x']) === '') $bad[] = "$k: Erklärung fehlt";
        foreach (array_merge($m['by'], $m['to']) as $l) if (!isset($all_[$l])) $bad[] = "$k: Verknüpfung $l unbekannt";
        if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $m['n'] . $m['x'])) $bad[] = "$k: Emoji";
    }
    $t('Registry: ' . count($all_) . ' Datenarten, jede mit Gruppe, Berechnung, Format, Erklärung und gültigen Verknüpfungen', !$bad, implode('; ', $bad));
    $t('Registry: Wunschliste abgedeckt (Etagen, Body Battery Min/Max, Stressanteile, SpO2, Hauttemperatur, Muskelmasse, Laktat, Prognosen, Akku)',
        !array_diff(['floors', 'bb_min', 'bb_max', 'stress_high_min', 'spo2_min', 'skin_temp', 'muscle_kg', 'lactate_hr', 'race_5k', 'device_battery', 'nap_min', 'sleep_restless'], array_keys($all_)));
    $t('Format: Minuten, Uhrzeit, Sekunden, Code', Metrics::format('sleep_min', 444) === '7 h 24 min' && Metrics::format('sleep_bedtime', 23.5) === '23:30' && Metrics::format('race_5k', 1325) === '22:05' && Metrics::format('training_status', 4) === 'Produktiv');

    // ================================================================ Etappe 1: Garmin-Zuordnung
    $d0 = $ts('2031-03-10 00:00');
    [$s, , $i] = GarminSync::map('daily', ['calendarDate' => '2031-03-10', 'startTimeInSeconds' => $d0, 'steps' => 9000, 'floorsClimbed' => 12, 'distanceInMeters' => 7020,
        'restStressDurationInSeconds' => 3600, 'bodyBatteryChargedValue' => 55, 'timeOffsetHeartRateSamples' => ['0' => 50, '15' => 52, '60' => 54, '3600' => -1]], '2031-03-10');
    $by = []; foreach ($s as $x) $by[$x['metric']] = $x['value'];
    $t('Tageszusammenfassung: Registry-Felder (Etagen, Distanz km, Ruhe-Minuten) werden übernommen', ($by['floors'] ?? null) == 12 && ($by['distance_km'] ?? null) == 7.02 && ($by['stress_rest_min'] ?? null) == 60, json_encode($by));
    $t('„Body Battery geladen“ ist kein Body-Battery-Stand (kein erfundener Tagesschnitt)', !isset($by['body_battery']) && ($by['bb_charged'] ?? null) == 55);
    $hr = array_values(array_filter($i, fn($x) => $x['metric'] === 'hr'));
    $t('Pulsverlauf: je Minute gemittelt, negative Werte (= keine Messung) verworfen', count($hr) === 2 && $hr[0]['value'] == 51.0 && $hr[0]['ts'] === '2031-03-10 00:00:00', json_encode($hr));
    // Sommerzeit: 30.3.2031 – Offsets über die Umstellung hinweg landen auf der richtigen Ortszeit
    $dst0 = $ts('2031-03-30 00:00');
    [, , $i2] = GarminSync::map('stress', ['calendarDate' => '2031-03-30', 'startTimeInSeconds' => $dst0, 'timeOffsetStressLevelValues' => ['7200' => 30, '10800' => 40], 'timeOffsetBodyBatteryValues' => ['10800' => 70]], '2031-03-30');
    $st = array_column(array_filter($i2, fn($x) => $x['metric'] === 'stress'), 'ts');
    $t('Sommerzeit: 2 h nach Mitternacht = 03:00 Sommerzeit (2:00 gibt es nicht), 3 h = 04:00', $st === ['2031-03-30 03:00:00', '2031-03-30 04:00:00'], json_encode($st));
    [$s3, , $i3] = GarminSync::map('sleep', ['calendarDate' => '2031-03-11', 'startTimeInSeconds' => $ts('2031-03-10 23:00'), 'durationInSeconds' => 25200, 'avgSleepStress' => 14,
        'restlessMomentsCount' => 31, 'naps' => [['startTimeInSeconds' => $ts('2031-03-11 14:00'), 'durationInSeconds' => 1200]], 'timeOffsetSleepSpo2' => ['0' => 96, '60' => 94]], '2031-03-11');
    $by3 = []; foreach ($s3 as $x) $by3[$x['metric']] = $x['value'];
    $t('Schlaf: Schlafstress, Unruhe, Nickerchen, SpO2-Verlauf', ($by3['sleep_stress'] ?? null) == 14 && ($by3['sleep_restless'] ?? null) == 31 && ($by3['nap_min'] ?? null) == 20 && count(array_filter($i3, fn($x) => $x['metric'] === 'spo2')) === 2);
    [$s4] = GarminSync::map('training_status', ['calendarDate' => '2031-03-10', 'trainingStatus' => 'PRODUCTIVE_3'], '2031-03-10');
    $t('Trainingszustand als Wort → Code (Produktiv = 4)', ($s4[0]['value'] ?? null) == 4);
    // Aktivität mit Details
    $st0 = $ts('2031-03-10 17:00');
    $samples = [];
    for ($k = 0; $k <= 720; $k += 5) $samples[] = ['startTimeInSeconds' => $st0 + $k, 'heartRate' => 140 + ($k > 360 ? 10 : 0), 'speedMetersPerSecond' => 3.0, 'totalDistanceInMeters' => $k * 3.0,
        'latitudeInDegree' => 48.7 + $k / 1e5, 'longitudeInDegree' => 9.1, 'stepsPerMinute' => 170];
    [, $w] = GarminSync::map('activities', ['summary' => ['startTimeInSeconds' => $st0, 'durationInSeconds' => 720, 'activityType' => 'RUNNING', 'distanceInMeters' => 2160,
        'averageHeartRateInBeatsPerMinute' => 145, 'averageSpeedInMetersPerSecond' => 3.0, 'averageRunCadenceInStepsPerMinute' => 170, 'aerobicTrainingEffect' => 3.1, 'activityTrainingLoad' => 88],
        'samples' => $samples, 'laps' => [['startTimeInSeconds' => $st0], ['startTimeInSeconds' => $st0 + 360]]], '2031-03-10');
    $det = $w[0]['details'] ?? [];
    $t('Aktivität: Name, Strecke, Details (Trainingseffekt, Last, Tempo 5:33/km)', ($w[0]['activity'] ?? '') === 'Laufen' && ($w[0]['distance_km'] ?? 0) == 2.16 && ($det['te_aerobic'] ?? 0) == 3.1 && ($det['load'] ?? 0) == 88 && ($det['pace_s'] ?? 0) == 333);
    $t('Aktivität: km-Splits aus der Strecke (2 volle km), Runden aus Startzeiten (2), Puls je Runde', count($det['splits'] ?? []) === 2 && count($det['laps'] ?? []) === 2 && ($det['laps'][1]['hr'] ?? 0) == 150, json_encode([$det['splits'] ?? null, $det['laps'] ?? null]));
    $t('Aktivität: GPS-Linie (nur Koordinaten, höchstens 500 Punkte) und Verlauf (höchstens 400 Punkte)', count($det['track'] ?? []) >= 2 && count($det['track']) <= 500 && count($det['series']['t'] ?? []) <= 400 && isset($det['series']['hr']));
    $t('Aktivität: Schrittlänge aus Tempo und Kadenz (106 cm)', ($det['stride_cm'] ?? 0) == 106);

    // ================================================================ Etappe 1: Tageswerte aus Verläufen
    $ep = ['path' => '/stressDetails', 'label' => 'Stress details'];
    $stress = []; $bb = [];
    for ($o = 0; $o < 86400; $o += 180) { $h = intdiv($o, 3600); $stress[(string)$o] = $h < 7 ? 10 : ($h < 12 ? 40 : ($h < 16 ? 60 : 80)); $bb[(string)$o] = $h < 7 ? 30 + $h * 8 : max(5, 86 - ($h - 7) * 4); }
    GarminSync::ingest($ep, [['calendarDate' => '2031-03-12', 'startTimeInSeconds' => $ts('2031-03-12 00:00'), 'timeOffsetStressLevelValues' => $stress, 'timeOffsetBodyBatteryValues' => $bb]], '{}', '2031-03-12');
    GarminSync::storeSamples([['metric' => 'sleep', 'start' => '2031-03-11 23:00:00', 'end' => '2031-03-12 06:30:00', 'value' => null, 'text' => 'asleep']]);
    Aggregator::recomputeDay('2031-03-12');
    $v = Aggregator::dayValues('2031-03-12');
    $t('Aus dem Verlauf: Stressanteile (Ruhe 7 h, niedrig 5 h, mittel 4 h, hoch 8 h)', ($v['stress_rest_min'] ?? 0) == 420 && ($v['stress_low_min'] ?? 0) == 300 && ($v['stress_med_min'] ?? 0) == 240 && ($v['stress_high_min'] ?? 0) == 480, json_encode(array_intersect_key($v, array_flip(['stress_rest_min', 'stress_low_min', 'stress_med_min', 'stress_high_min']))));
    $t('Aus dem Verlauf: Body Battery max/min und morgens (erster Wert nach dem Aufwachen 6:30)', ($v['bb_max'] ?? 0) == 86 && ($v['bb_min'] ?? 0) == 22 && ($v['bb_start'] ?? 0) == 78 && ($v['sleep_wake'] ?? 0) == 6.5, json_encode([$v['bb_max'] ?? null, $v['bb_min'] ?? null, $v['bb_start'] ?? null, $v['sleep_wake'] ?? null]));
    $t('Kein Tagesschnitt ohne Werte: Tag ohne Daten hat keine Tageswerte (keine Nullen)', !Aggregator::dayValues('2031-03-20'));

    // ================================================================ Etappe 1: Katalog
    $c = Catalog::build('2031-03-12');
    $byKey = array_column($c['items'], null, 'key');
    $t('Katalog: jede Datenart der Registry hat einen Eintrag mit Status', count($c['items']) >= count(array_filter($all_, fn($m) => empty($m['opt']))) && !array_diff(array_column($c['items'], 'status'), ['an', 'teilweise', 'nicht']));
    $none = array_filter($c['items'], fn($x) => $x['status'] === 'nicht');
    $t('Katalog: fehlende Garmin-Datenart heißt „Von Garmin nicht geliefert“, nie leer', !array_filter($none, fn($x) => $x['note'] === '') && (!isset($byKey['race_5k']) || $byKey['race_5k']['days'] > 0 || $byKey['race_5k']['note'] === 'Von Garmin nicht geliefert.'));
    $t('Katalog: Body Battery morgens (nur aus dem Verlauf) nennt die Quelle „aus dem Tagesverlauf berechnet“', ($byKey['bb_start']['days'] ?? 0) > 0 && str_contains(implode(' ', $byKey['bb_start']['sources'] ?? []), 'Tagesverlauf'), json_encode($byKey['bb_start'] ?? null));
    $old = Catalog::status(['days' => 5, 'oldest' => '2031-01-01', 'newest' => '2031-02-01', 'coverage30' => 0, 'key' => 'hrv'], Metrics::get('hrv'), '2031-03-12');
    $t('Katalog: seit über 7 Tagen nichts Neues = „teilweise“ mit Datum', $old[0] === 'teilweise' && str_contains($old[1], '1.2.2031'));
    $t('Katalog: Rohdaten-Inventar listet Felder mit „zugeordnet“', (bool)array_filter($c['raw'], fn($r) => $r['dtype'] === 'stress' && $r['fields']));

    // ================================================================ Etappe 2: Verknüpfungen mit festen Daten
    $clean();
    $put = function (string $day, array $vals) { foreach ($vals as $m => $v) Db::run('REPLACE INTO d3_daily_metrics (day, metric, value) VALUES (?,?,?)', [$day, $m, $v]); };
    $dayN = fn(int $i) => (new DateTimeImmutable('2031-05-01'))->modify("+$i days")->format('Y-m-d');
    // 30 ruhige Tage: Ruhepuls 50, HRV 60, Schlaf abwechselnd 6:45 h / 9:15 h (im Schnitt 8 h, keine Schlafschuld), Stress folgt dem Schlaf
    for ($i = 0; $i < 30; $i++) $put($dayN($i), ['resting_hr' => 50, 'hrv' => 60, 'sleep_min' => $i % 2 ? 555 : 405, 'stress' => $i % 2 ? 25 : 40, 'steps' => 8000, 'training_load' => $i % 3 ? 0 : 60]);
    $p13 = Links::pattern(Links::pairs(array_slice(Links::values($dayN(0), $dayN(12), ['sleep_min'])['sleep_min'], 0, 13, true), Links::values($dayN(0), $dayN(12), ['stress'])['stress']), 420, 'x', 'y');
    $t('Muster: unter 14 Datenpunkten kein Muster, ehrlicher Hinweis mit Anzahl', !$p13['ready'] && $p13['n'] === 13 && str_contains($p13['text'], 'bisher 13'));
    $pat = array_column(Links::patterns($dayN(29), 30)['items'], null, 'key');
    $ps = $pat['sleep_stress'];
    $t('Muster: Schlaf ≥ 7 h → Stress 25 (15 Tage), sonst 40 (15 Tage), r = −1', $ps['ready'] && $ps['hi'] == 25 && $ps['lo'] == 40 && $ps['n_hi'] === 15 && $ps['r'] == -1.0, json_encode([$ps['hi'] ?? null, $ps['lo'] ?? null, $ps['r'] ?? null]));
    $t('Muster: Text sagt „kein Beweis für Ursache und Wirkung“', str_contains($ps['text'], 'kein Beweis für Ursache und Wirkung'));
    $t('Muster: Lernen ohne Lerndaten = noch kein Muster', !$pat['sleep_learn']['ready']);
    $t('Befunde: ruhige Daten = keine Befunde', Insights::detect($dayN(29)) === [], json_encode(Insights::detect($dayN(29)), JSON_UNESCAPED_UNICODE));
    // Ruhepuls 3 Tage +6
    for ($i = 30; $i < 33; $i++) $put($dayN($i), ['resting_hr' => 56, 'hrv' => 60, 'sleep_min' => 480, 'stress' => 25, 'steps' => 8000, 'training_load' => 0]);
    $f = array_column(Insights::detect($dayN(32)), null, 'ikey');
    $t('Befund: Ruhepuls 3 Tage ≥ 5 über Normalwert = „Achtung“ mit Zahlen, Zeitraum und Link', ($f['rhr_high']['severity'] ?? '') === 'achtung' && str_contains($f['rhr_high']['text'], '(50)') && str_contains($f['rhr_high']['text'], '31.5. bis 2.6.') && $f['rhr_high']['link'] === '#/koerper/m/resting_hr', json_encode($f['rhr_high'] ?? null, JSON_UNESCAPED_UNICODE));
    $t('Befund: keine Diagnose, kein Arzt-Satz bei nur 3 Tagen', !str_contains($f['rhr_high']['text'], 'ärztlich'));
    $f2 = array_column(Insights::detect($dayN(31)), null, 'ikey');
    $t('Befund: 2 Tage erhöht = nur „Hinweis“', ($f2['rhr_high']['severity'] ?? '') === 'hinweis');
    // speichern, ausblenden, weiter bestehend = bleibt ausgeblendet, nach Unterbrechung wieder sichtbar
    Insights::compute($dayN(32));
    $row = Insights::forDay($dayN(32))[0] ?? null;
    Insights::dismiss((int)$row['id']);
    $t('„Nicht mehr zeigen“: Befund verschwindet aus der Liste', Insights::forDay($dayN(32)) === []);
    $put($dayN(33), ['resting_hr' => 57, 'hrv' => 60, 'sleep_min' => 480, 'stress' => 25, 'steps' => 8000, 'training_load' => 0]);
    Insights::compute($dayN(33));
    $t('„Nicht mehr zeigen“: besteht der Befund am nächsten Tag weiter, bleibt er ausgeblendet', Insights::forDay($dayN(33)) === [] && count(Insights::forDay($dayN(33), true)) === 1);
    $put($dayN(34), ['resting_hr' => 50, 'hrv' => 60, 'sleep_min' => 480, 'stress' => 25, 'steps' => 8000, 'training_load' => 0]);
    Insights::compute($dayN(34));
    $t('Befund verschwindet, sobald die Werte wieder normal sind', Insights::forDay($dayN(34), true) === []);
    for ($i = 35; $i < 38; $i++) $put($dayN($i), ['resting_hr' => 57, 'hrv' => 60, 'sleep_min' => 480, 'stress' => 25, 'steps' => 8000, 'training_load' => 0]);
    Insights::compute($dayN(37));
    $t('Kommt er nach einer Unterbrechung wieder, wird er wieder gezeigt', count(Insights::forDay($dayN(37))) === 1);
    for ($i = 38; $i < 42; $i++) $put($dayN($i), ['resting_hr' => 57, 'hrv' => 60, 'sleep_min' => 480, 'stress' => 25, 'steps' => 8000, 'training_load' => 0]);
    $f7 = array_column(Insights::detect($dayN(41)), null, 'ikey');
    $t('Hält es 7 Tage an: Hinweis auf ärztliche Abklärung', str_contains($f7['rhr_high']['text'] ?? '', 'ärztlich abklären'), (string)($f7['rhr_high']['text'] ?? ''));
    // Weniger als 14 Tage Normalwert: keine Befunde
    $clean();
    for ($i = 0; $i < 9; $i++) $put($dayN($i), ['resting_hr' => 50, 'hrv' => 60, 'sleep_min' => 480]);
    for ($i = 9; $i < 13; $i++) $put($dayN($i), ['resting_hr' => 70, 'hrv' => 30, 'sleep_min' => 200]);
    $t('Weniger als 14 Tage Normalwert: keine Befunde, auch bei extremen Werten', Insights::detect($dayN(12)) === [], json_encode(array_column(Insights::detect($dayN(12)), 'ikey')));
    $t('Weniger als 14 Tage: ehrlicher Text statt leerer Karte', !Insights::readiness($dayN(13))['ready'] && str_contains(Insights::readiness($dayN(13))['text'], 'Bisher: 13'));

    // Belastung: harte Tage in Folge, Verhältnis akut/chronisch
    $clean();
    for ($i = 0; $i < 28; $i++) $put($dayN($i), ['training_load' => $i % 2 ? 0 : 50, 'steps' => 8000, 'sleep_min' => 450, 'resting_hr' => 50]);
    for ($i = 28; $i < 31; $i++) $put($dayN($i), ['training_load' => 120, 'steps' => 8000, 'sleep_min' => 450, 'resting_hr' => 50]);
    $lc = Links::loadControl($dayN(30));
    $t('Belastung: 3 Tage mit ≥ 1,5 × üblicher Last = 3 harte Tage in Folge, Warnung', $lc['hard_streak'] === 3 && $lc['hard_warn'] && $lc['typical_load'] >= 50 && $lc['typical_load'] <= 60, json_encode([$lc['hard_streak'], $lc['typical_load']]));
    $t('Belastung: Verhältnis akut/chronisch über 1,3 und Wochenrampe in Prozent', $lc['acwr'] > 1.3 && $lc['ramp_pct'] !== null && in_array($lc['status'], ['hoch', 'zu_hoch'], true), json_encode([$lc['acwr'], $lc['ramp_pct']]));
    $fi = array_column(Insights::detect($dayN(30)), 'ikey');
    $t('Befunde: Belastung und harte Tage erscheinen', in_array('acwr', $fi, true) && in_array('hard_streak', $fi, true), json_encode($fi));
    $z = Links::workoutZones(['details_json' => json_encode(['series' => ['t' => [0, 60, 120, 180], 'hr' => [100, 150, 190, 190]]])], [100, 120, 140, 160, 180]);
    $t('Pulszonen aus dem Verlauf: 1 min Z1, 1 min Z3, 2 min Z5', $z === [1.0, 0.0, 1.0, 0.0, 2.0], json_encode($z));
    $t('Pulszonen: Garmin-Zonen haben Vorrang', Links::workoutZones(['details_json' => json_encode(['zones_min' => [1, 2, 3, 4, 5]])], [1, 2, 3, 4, 5]) === [1.0, 2.0, 3.0, 4.0, 5.0]);

    // Tageszeitachse: Spuren, Tage ohne Daten, Sommerzeit (Verlauf vom 12.3. neu einspielen, weil oben aufgeräumt wurde)
    GarminSync::ingest($ep, [['calendarDate' => '2031-03-12', 'startTimeInSeconds' => $ts('2031-03-12 00:00'), 'timeOffsetStressLevelValues' => $stress, 'timeOffsetBodyBatteryValues' => $bb]], '{}', '2031-03-12');
    GarminSync::storeSamples([['metric' => 'sleep', 'start' => '2031-03-11 23:00:00', 'end' => '2031-03-12 06:30:00', 'value' => null, 'text' => 'asleep']]);
    $tl = Links::dayTimeline('2031-03-12');
    $tk = array_column($tl['tracks'], null, 'key');
    $t('Zeitachse: alle 11 Spuren in fester Reihenfolge', array_column($tl['tracks'], 'key') === ['hr', 'stress', 'body_battery', 'steps', 'sleep', 'training', 'strength', 'yoga', 'learn', 'meals', 'note']);
    $t('Zeitachse: Stress und Body Battery als 5-Minuten-Werte mit Quelle', count($tk['stress']['data']) === 288 && $tk['stress']['source'] === 'Garmin Personal API' && $tk['body_battery']['data'][0] === [0, 30.0], json_encode($tk['body_battery']['data'][0] ?? null));
    $t('Zeitachse: Schlaf-Segment endet 06:30 (390 min)', ($tk['sleep']['data'][0]['b'] ?? null) === 390 && $tk['sleep']['data'][0]['a'] === 0);
    $e = Links::dayTimeline('2031-03-20');
    $t('Zeitachse: Tag ohne Daten = alle Spuren leer markiert, keine Nullwerte', !array_filter($e['tracks'], fn($x) => !$x['empty'] || $x['data']));
    $t('Zeitachse: Tageslänge 23 h am 30.3.2031, 25 h am 26.10.2031, sonst 24 h', Links::dayHours('2031-03-30') === 23 && Links::dayHours('2031-10-26') === 25 && Links::dayHours('2031-03-12') === 24);
    GarminSync::ingest($ep, [['calendarDate' => '2031-03-30', 'startTimeInSeconds' => $ts('2031-03-30 00:00'), 'timeOffsetStressLevelValues' => ['3600' => 20, '7200' => 30], 'timeOffsetBodyBatteryValues' => []]], '{}', '2031-03-30');
    $ds = array_column(array_column(Links::dayTimeline('2031-03-30')['tracks'], null, 'key')['stress']['data'], 0);
    $t('Zeitachse Sommerzeit: 1 h nach Mitternacht = 01:00 (60), 2 h = 03:00 (180)', $ds === [60, 180], json_encode($ds));

    // Erholungsrechnung
    $clean();
    for ($i = 0; $i < 20; $i++) $put($dayN($i), ['resting_hr' => 50, 'hrv' => 60, 'sleep_min' => 480]);
    Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, load_score) VALUES ('garmin', 'Laufen', 'cardio', ?, ?, 60, 80)", [$dayN(19) . ' 18:00:00', $dayN(19) . ' 19:00:00']);
    $wid = (int)Db::value('SELECT id FROM d3_workouts WHERE start_at = ?', [$dayN(19) . ' 18:00:00']);
    $r = Links::recovery($wid, $dayN(19));
    $t('Erholung: Nacht danach steht noch aus = ehrlicher Text, kein Urteil', $r['known'] === 0 && str_contains($r['summary'], 'erst nach der nächsten Nacht'));
    $put($dayN(20), ['resting_hr' => 57, 'hrv' => 48]);
    Db::run('INSERT INTO d3_intraday (metric, ts, value) VALUES (?,?,?),(?,?,?)', ['body_battery', $dayN(19) . ' 17:57:00', 70, 'body_battery', $dayN(19) . ' 19:03:00', 52]);
    $r = Links::recovery($wid, $dayN(21));
    $byI = array_column($r['items'], null, 'key');
    $t('Erholung: Body Battery 70 → 52 (−18)', ($byI['bb']['value'] ?? null) === 18 && str_contains($byI['bb']['text'], '−18'));
    $t('Erholung: Ruhepuls +7 und HRV −20 % = noch nicht erholt (2 von 2)', $r['flags'] === 2 && $r['known'] === 2 && str_contains($r['summary'], 'noch nicht ganz erholt'), $r['summary']);
    $q = Links::quality($dayN(20));
    $t('Datenqualität: fehlende Kernwerte werden genannt statt Nullen', $q['level'] === 'teilweise' && in_array('Schlaf', $q['missing'], true) && str_contains($q['text'], 'Unvollständig'));
    $t('Quelle je Wert: Trainingswerte „aus deinen Trainings“, Bereitschaft „in der App berechnet“', Links::sourceFor('run_km', []) === 'Aus deinen Trainings berechnet' && Links::sourceFor('readiness', []) === 'In der App berechnet' && Links::sourceFor('hrv', ['hrv' => 'Garmin Personal API']) === 'Garmin Personal API');

    // ---------------------------------------------------------------- Etappe 3: Drilldown
    $clean();
    for ($i = 0; $i < 30; $i++) $put($dayN($i), ['resting_hr' => 50 + ($i % 3), 'hrv' => 60 + ($i % 5), 'sleep_min' => 470 + ($i % 4) * 5]);
    $end = $dayN(29);
    $miss = [];
    foreach (Metrics::forClient() as $k => $m) {
        foreach (['woche', 'monat'] as $rg) { try { $x = Explore::metric($k, $rg, $end, null); if (!isset($x['series'])) $miss[] = "$k/$rg"; } catch (Throwable $e) { $miss[] = "$k/$rg: " . $e->getMessage(); } }
    }
    $t('Jede Datenart der Registry hat eine Detailansicht (Woche, Monat)', !$miss, implode(', ', array_slice($miss, 0, 5)));
    $nod = Explore::metric('spo2', 'monat', $end, null);
    $t('Datenart ohne Werte: Reihe nur aus null, keine Nullen erfunden', count($nod['series']) > 0 && !array_filter($nod['series'], fn($p) => $p !== null), json_encode(array_slice($nod['series'], 0, 2)));
    $h = Explore::metric('hrv', 'monat', $end, null);
    $t('Detail: Schnitt, Min, Max und Normalbereich (ab 14 Tagen)', isset($h['stats']['avg'], $h['stats']['min'], $h['stats']['max']) && !empty($h['baseline']));
    $t('Detail: Vergleich mit dem Zeitraum davor vorhanden', array_key_exists('prev', $h));
    $hc = Explore::metric('hrv', '3monate', $end, 'sleep_min');
    $t('Vergleich zweier Werte: zweite Reihe vorhanden', !empty($hc['compare']['series']));
    $csv = Explore::csv('hrv', 'monat', $end);
    $t('CSV: Semikolon, BOM, Dateiname mit Zeitraum', str_starts_with($csv['csv'], "\xEF\xBB\xBF") && str_contains($csv['csv'], 'Datum;') && str_contains($csv['filename'], '-bis-'));
    $dv = Explore::day($end);
    $t('Tagesansicht: Zeitachse, Gruppen, Vor/Zurück', isset($dv['timeline'], $dv['groups']) && $dv['prev'] === $dayN(28));
    $t('Auffällig: Werte im Normalbereich sind nicht auffällig', Explore::unusual(62.0, ['value' => 62, 'low' => 60, 'high' => 64, 'n' => 28]) === null && Explore::unusual(90.0, ['value' => 62, 'low' => 60, 'high' => 64, 'n' => 28]) !== null);
    $t('Auffällig: Tagessummen von heute werden nie als auffällig markiert', !Explore::canBeUnusual('steps'));
    Explore::prefs(['favs' => ['hrv', 'gibtsnicht', 'sleep_min']]);
    $t('Favoriten: unbekannte Datenarten werden verworfen', Explore::prefs()['favs'] === ['hrv', 'sleep_min']);
    Explore::prefs(['views' => [['a' => 'hrv', 'b' => 'sleep_min', 'range' => 'quatsch', 'name' => 'Test'], ['a' => 'x', 'b' => 'y']]]);
    $v = Explore::prefs()['views'];
    $t('Gespeicherte Ansicht: ungültige verworfen, Zeitraum auf Monat korrigiert', count($v) === 1 && $v[0]['range'] === 'monat');

    // ---------------------------------------------------------------- Etappe 4: Startseite
    $L = Explore::cleanLayout(['hidden' => ['woche', 'zustand', 'kopf'], 'mini' => ['hrv', 'quatsch'], 'week' => 'gibtsnicht']);
    $t('Heute bearbeiten: Blöcke 1–4 lassen sich nicht ausblenden', $L['hidden'] === ['woche']);
    $t('Heute bearbeiten: immer genau 3 Mini-Kennzahlen, Woche fällt auf Schlaf zurück', count($L['mini']) === 3 && $L['mini'][0] === 'hrv' && $L['week'] === 'sleep_min');
    $t('Sync-Punkt: grün bis 2 h, gelb bis 12 h, rot danach, grau ohne Daten',
        Explore::syncState('2031-01-01 10:00:00', '2031-01-01 11:00:00')['level'] === 'gruen' && Explore::syncState('2031-01-01 10:00:00', '2031-01-01 15:00:00')['level'] === 'gelb'
        && Explore::syncState('2031-01-01 10:00:00', '2031-01-02 10:00:00')['level'] === 'rot' && Explore::syncState(null)['level'] === 'grau');
    $ag = Explore::agenda([
        ['all_day' => false, 'start' => '18:00', 'end' => '19:30', 'title' => 'Fußball', 'category' => 'football_training', 'location' => ''],
        ['all_day' => true, 'start' => '00:00', 'end' => '23:59', 'title' => 'Geburtstag', 'category' => 'termin', 'location' => ''],
    ], [['id' => 1, 'kind' => 'lernblock', 'kind_name' => 'Lernblock', 'title' => 'Biologie', 'time' => '19:00', 'minutes' => 45, 'status' => 'geplant']],
       [['id' => 9, 'activity' => 'Laufen', 'start' => '07:00', 'duration_min' => 40]]);
    $t('Heute dran: nach Uhrzeit sortiert, Ganztägiges getrennt', array_column($ag['items'], 'start') === ['07:00', '18:00', '19:00'] && count($ag['all_day']) === 1);
    $t('Heute dran: Überschneidung Fußball/Lernblock erkannt, Erledigtes nicht', $ag['conflicts'] === 2 && !$ag['items'][0]['conflict']);
    $a1 = Explore::trainingAdvice(80, false, true); $a2 = Explore::trainingAdvice(60, false, true); $a3 = Explore::trainingAdvice(40, true, true);
    $t('Training heute: Wie geplant / Reduzieren / Erholung nach Bereitschaft', $a1['key'] === 'wie_geplant' && $a2['key'] === 'reduzieren' && $a3['key'] === 'erholung');
    $t('Training heute: Pflichteinheit bleibt, nur Hinweis', str_contains($a3['text'], 'bleibt unverändert'));
    $t('Training heute: ohne Bereitschaft keine erfundene Empfehlung', Explore::trainingAdvice(null, false, true)['key'] === null);
    $hh = Explore::heute($end, [], [], [], null, null);
    $t('Startseite: ein Aufruf liefert Mini-Werte, Woche (7 Tage), Befunde (max. 3), Sync', count($hh['mini']) === 3 && count($hh['week']['days']) === 7 && count($hh['insights']) <= 3 && isset($hh['sync']['level']));
    $t('Startseite: ohne Plan keine Trainingsempfehlung', $hh['advice'] === null);
} finally {
    Db::rollBack();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
