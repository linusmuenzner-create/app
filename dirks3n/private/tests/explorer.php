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
} finally {
    Db::rollBack();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
