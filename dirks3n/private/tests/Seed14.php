<?php
/**
 * Update 14: Testdaten-Generator (NUR für die lokale Testdatenbank).
 *
 * Erzeugt 120 Tage Garmin-Antworten im Format der Garmin-Health-API (Tageszusammenfassung, Schlaf, HRV, Stress/Body Battery,
 * SpO2, Atmung, Hauttemperatur, Gewicht, VO2max, 15-Minuten-Abschnitte, Aktivitäten mit Verlauf und GPS-Linie) und schickt sie
 * durch GarminSync::ingest – also durch genau die Verarbeitung, die auch echte Daten durchlaufen.
 * Dazu Lernblöcke und Antworten, damit die Verknüpfungen (Schlaf zu Lernleistung) prüfbar sind.
 *
 * Die Werte sind ausgedacht (fester Zufall, mt_srand(14)) und stehen nur in der Testdatenbank.
 * Aufruf: php private/tests/Seed14.php [tage]      – bricht ab, wenn die Datenbank nicht „test“ im Namen hat.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

final class Seed14
{
    public static function run(int $days = 120, ?string $today = null, bool $learn = true): array
    {
        if (!preg_match('/test/i', (string)cfg('db')['name'])) throw new RuntimeException('Nur für Testdatenbanken (Name mit „test“).');
        mt_srand(14);
        $today ??= today();
        $tz = new DateTimeZone('Europe/Berlin');
        $ts = fn(string $local) => (new DateTimeImmutable($local, $tz))->getTimestamp();
        $r = fn(float $a, float $b) => $a + (mt_rand() / mt_getrandmax()) * ($b - $a);
        $gauss = function (float $sd) { $u = max(1e-9, mt_rand() / mt_getrandmax()); $v = mt_rand() / mt_getrandmax(); return sqrt(-2 * log($u)) * cos(2 * M_PI * $v) * $sd; };

        $eps = ['daily' => ['path' => '/dailies', 'label' => 'Daily summaries'], 'sleep' => ['path' => '/sleeps', 'label' => 'Sleep'], 'hrv' => ['path' => '/hrv', 'label' => 'HRV'],
            'stress' => ['path' => '/stressDetails', 'label' => 'Stress details'], 'spo2' => ['path' => '/pulseOx', 'label' => 'Pulse Ox'], 'respiration' => ['path' => '/respiration', 'label' => 'Respiration'],
            'skin' => ['path' => '/skinTemp', 'label' => 'Skin temperature'], 'weight' => ['path' => '/bodyComps', 'label' => 'Body composition (weight)'], 'vo2' => ['path' => '/userMetrics', 'label' => 'User metrics vo2Max fitnessAge'],
            'epochs' => ['path' => '/epochs', 'label' => 'Epochs'], 'act' => ['path' => '/activityDetails', 'label' => 'Activity details'], 'ready' => ['path' => '/trainingReadiness', 'label' => 'Training readiness']];
        $bufs = array_fill_keys(array_keys($eps), []);
        $loadY = 0.0; $acute = []; $weight = 74.5; $vo2 = 51.0; $allDays = [];
        $start = (new DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days');
        for ($k = 0; $k < $days; $k++) {
            $D = $start->modify("+$k days"); $day = $D->format('Y-m-d'); $prev = $D->modify('-1 day')->format('Y-m-d'); $allDays[] = $day;
            $dow = (int)$D->format('N');
            // ---- Nacht vor $day
            $bed = $ts("$prev 22:40") + (int)$r(-30, 70) * 60;
            $sleepMin = max(300, min(560, 430 + $gauss(40) - $loadY * 0.15));
            if ($dow === 6 || $dow === 7) $sleepMin += 30;
            $wake = $bed + (int)$sleepMin * 60 + (int)$r(10, 30) * 60;
            $levels = ['deep' => [], 'light' => [], 'rem' => [], 'awake' => []];
            for ($t = $bed; $t < $wake;) {
                foreach ([['light', 25], ['deep', 18], ['light', 20], ['rem', 22], ['awake', 3]] as [$lvl, $m]) {
                    $len = (int)max(2, $m + $gauss($m * 0.3)) * 60; $e = min($wake, $t + $len);
                    if ($e > $t) $levels[$lvl][] = ['startTimeInSeconds' => $t, 'endTimeInSeconds' => $e];
                    $t = $e; if ($t >= $wake) break;
                }
            }
            $hrvBase = 56 + 4 * sin($k / 20);
            $hrv = round($hrvBase + ($sleepMin - 430) * 0.05 - $loadY * 0.06 + $gauss(4));
            $rhr = round(51 - ($sleepMin - 430) * 0.01 + $loadY * 0.025 + $gauss(1.2));
            if ($k === $days - 3) { $hrv -= 14; $rhr += 6; } // eine auffällige Nacht für die Befunde
            $spo2 = []; $resp = []; $hrvVals = [];
            for ($t = $bed; $t < $wake; $t += 300) {
                $spo2[(string)($t - $bed)] = (int)round(95.5 + $gauss(1.2));
                $resp[(string)($t - $bed)] = round(14.2 + $gauss(0.6), 1);
                $hrvVals[(string)($t - $bed)] = (int)max(15, round($hrv + $gauss(9)));
            }
            $sleepRec = ['calendarDate' => $day, 'startTimeInSeconds' => $bed, 'durationInSeconds' => $wake - $bed, 'sleepLevelsMap' => $levels,
                'overallSleepScore' => ['value' => (int)max(35, min(98, round(55 + ($sleepMin - 360) * 0.25 + $gauss(5))))],
                'avgSleepStress' => round(max(5, 18 + $loadY * 0.05 + $gauss(5))), 'restlessMomentsCount' => (int)round(max(5, 38 + $gauss(12))),
                'sleepNeed' => ['actual' => 450 + (int)round($loadY * 0.2)], 'avgSleepRespirationValue' => 14.2, 'timeOffsetSleepSpo2' => $spo2, 'timeOffsetSleepRespiration' => $resp];
            if ($k % 9 === 4) $sleepRec['naps'] = [['startTimeInSeconds' => $ts("$day 14:20"), 'durationInSeconds' => 1500]];
            $bufs['sleep'][] = $sleepRec;
            $bufs['hrv'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $bed, 'lastNightAvg' => $hrv, 'lastNight5MinHigh' => $hrv + 18, 'weeklyAvg' => round($hrvBase), 'hrvValues' => $hrvVals,
                'baseline' => ['balancedLow' => 48, 'balancedUpper' => 66]];
            // ---- Training des Tages
            $acts = [];
            $plan = [1 => ['RUNNING', 45, 'Lauf'], 2 => ['STRENGTH_TRAINING', 50, null], 3 => ['RUNNING', 35, 'Intervalle'], 4 => null, 5 => ['RUNNING', 50, 'Lauf'], 6 => ['SOCCER', 90, null], 7 => ($k % 2 ? ['WALKING', 60, null] : null)];
            $p = $plan[$dow] ?? null;
            if ($p && mt_rand(1, 10) > 1) {
                [$type, $min] = $p; $min = (int)round($min + $gauss(5));
                $st = $ts("$day 17:" . sprintf('%02d', mt_rand(0, 40)));
                $avgHr = ['RUNNING' => 150, 'STRENGTH_TRAINING' => 118, 'SOCCER' => 158, 'WALKING' => 102][$type] + (int)$gauss(5);
                $sum = ['activityId' => 900000 + $k, 'activityType' => $type, 'activityName' => $type, 'startTimeInSeconds' => $st, 'durationInSeconds' => $min * 60, 'averageHeartRateInBeatsPerMinute' => $avgHr,
                    'maxHeartRateInBeatsPerMinute' => $avgHr + 22, 'activeKilocalories' => (int)round($min * ($avgHr - 40) / 10), 'deviceName' => 'Testuhr',
                    'aerobicTrainingEffect' => round(min(5, 1.5 + $min / 30 + $gauss(0.3)), 1), 'anaerobicTrainingEffect' => round(max(0, ($p[2] === 'Intervalle' ? 2.4 : 0.8) + $gauss(0.4)), 1),
                    'activityTrainingLoad' => round($min * ($avgHr - 60) / 30), 'recoveryTimeInHours' => (int)round($min / 3)];
                $samples = [];
                if ($type === 'RUNNING' || $type === 'WALKING') {
                    $speed = $type === 'RUNNING' ? ($p[2] === 'Intervalle' ? 3.2 : 2.9) : 1.4;
                    $sum['averageSpeedInMetersPerSecond'] = $speed; $sum['distanceInMeters'] = round($speed * $min * 60);
                    $sum['averageRunCadenceInStepsPerMinute'] = $type === 'RUNNING' ? 168 : 110; $sum['totalElevationGainInMeters'] = 42;
                    $lat0 = 48.7100; $lon0 = 9.1200; $dist = 0;
                    for ($s = 0; $s < $min * 60; $s += 5) {
                        $iv = $p[2] === 'Intervalle' && intdiv($s, 120) % 2 === 1 ? 1.25 : 1.0;
                        $v = $speed * $iv + $gauss(0.12); $dist += $v * 5; $ang = $dist / 1600 * 2 * M_PI;
                        $samples[] = ['startTimeInSeconds' => $st + $s, 'heartRate' => (int)round($avgHr - 25 * exp(-$s / 300) + ($iv > 1 ? 12 : 0) + $gauss(2)),
                            'speedMetersPerSecond' => round($v, 2), 'totalDistanceInMeters' => round($dist), 'elevationInMeters' => round(250 + 12 * sin($ang * 2), 1),
                            'stepsPerMinute' => $type === 'RUNNING' ? (int)round(166 + $gauss(3)) : 108,
                            'latitudeInDegree' => round($lat0 + 0.0045 * sin($ang), 6), 'longitudeInDegree' => round($lon0 + 0.007 * cos($ang) - 0.007, 6)];
                    }
                } else {
                    for ($s = 0; $s < $min * 60; $s += 15) $samples[] = ['startTimeInSeconds' => $st + $s, 'heartRate' => (int)round($avgHr + 15 * sin($s / 90) + $gauss(3))];
                }
                $laps = [];
                for ($s = 0; $s < $min * 60; $s += 600) $laps[] = ['startTimeInSeconds' => $st + $s];
                $bufs['act'][] = ['summary' => $sum, 'samples' => $samples, 'laps' => $laps];
                $acts[] = [$st, $st + $min * 60, $avgHr];
                $loadToday = $min * max(0.5, min(2.0, ($avgHr - 60) / 70));
            } else { $loadToday = 0; }
            // ---- Tagesverlauf: Puls (2 min), Stress und Body Battery (3 min), Schritte (15 min)
            $d0 = $ts("$day 00:00"); $hr = []; $stress = []; $bb = []; $epochs = [];
            // Body Battery: um Mitternacht niedrig, lädt im Schlaf bis zu einem Morgenwert, der von der Schlafdauer abhängt
            $level = max(5, 12 + $gauss(4)); $bbMorning = max($level + 10, min(98, 8 + $sleepMin / 6.5 + $gauss(6)));
            $bbRate = ($bbMorning - $level) / max(1, ($wake - $d0) / 180); $stepsDay = 0; $stressSum = 0; $stressN = 0; $durs = [0, 0, 0, 0];
            for ($t = $d0; $t < $d0 + 86400; $t += 60) {
                $inSleep = $t < $wake; $inAct = false; $actHr = 0;
                foreach ($acts as [$a, $b, $h]) if ($t >= $a && $t < $b) { $inAct = true; $actHr = $h; }
                $hour = (int)date('G', $t);
                $bpm = $inSleep ? $rhr + 3 + $gauss(2) : ($inAct ? $actHr + $gauss(6) : $rhr + 22 + 8 * sin($hour / 3) + $gauss(5));
                if (($t - $d0) % 120 === 0) $hr[(string)($t - $d0)] = (int)round($bpm);
                if (($t - $d0) % 180 === 0) {
                    $sv = $inAct ? -1 : (int)round(max(0, min(99, $inSleep ? 12 + $gauss(5) : 32 + 12 * sin(($hour - 9) / 2.5) + ($dow <= 5 ? 6 : -4) + $gauss(9))));
                    if ($k === $days - 3 && !$inSleep && $hour >= 10 && $hour <= 16) $sv = min(99, $sv + 25);
                    $stress[(string)($t - $d0)] = $sv;
                    if ($sv >= 0) { $stressSum += $sv; $stressN++; $durs[$sv <= 25 ? 0 : ($sv <= 50 ? 1 : ($sv <= 75 ? 2 : 3))] += 180; }
                    $level += $inSleep ? $bbRate : ($inAct ? -1.6 : -0.12 - max(0, $sv - 25) * 0.012);
                    $level = max(5, min(100, $level));
                    $bb[(string)($t - $d0)] = (int)round($level);
                }
                if (($t - $d0) % 900 === 0) {
                    $st = $inSleep ? 0 : ($inAct ? 1500 + mt_rand(0, 600) : (int)max(0, 120 + 200 * sin(($hour - 7) / 4) + $gauss(80)));
                    if ($hour < 7 || $hour >= 23) $st = $inAct ? $st : (int)max(0, $st * 0.1);
                    $stepsDay += $st;
                    $epochs[] = ['startTimeInSeconds' => $t, 'durationInSeconds' => 900, 'steps' => $st];
                }
            }
            $bufs['epochs'] = array_merge($bufs['epochs'], $epochs);
            $bufs['stress'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $d0, 'timeOffsetStressLevelValues' => $stress, 'timeOffsetBodyBatteryValues' => $bb];
            $bufs['daily'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $d0, 'steps' => $stepsDay, 'distanceInMeters' => round($stepsDay * 0.78), 'floorsClimbed' => mt_rand(3, 18),
                'activeKilocalories' => (int)round($stepsDay * 0.04 + $loadToday * 4), 'bmrKilocalories' => 1780, 'restingHeartRateInBeatsPerMinute' => $rhr,
                'minHeartRateInBeatsPerMinute' => $rhr - 2, 'maxHeartRateInBeatsPerMinute' => max($hr), 'averageHeartRateInBeatsPerMinute' => (int)round(array_sum($hr) / count($hr)),
                'averageStressLevel' => $stressN ? (int)round($stressSum / $stressN) : null, 'maxStressLevel' => max($stress),
                'restStressDurationInSeconds' => $durs[0], 'lowStressDurationInSeconds' => $durs[1], 'mediumStressDurationInSeconds' => $durs[2], 'highStressDurationInSeconds' => $durs[3],
                'moderateIntensityDurationInSeconds' => (int)(($loadToday > 0 ? 25 : 10) * 60), 'vigorousIntensityDurationInSeconds' => (int)(($loadToday > 60 ? 30 : 0) * 60),
                'bodyBatteryChargedValue' => (int)round($sleepMin / 6), 'bodyBatteryDrainedValue' => (int)round(60 + $loadToday * 0.3), 'stepsGoal' => 9000, 'floorsClimbedGoal' => 10,
                'wellnessWearTimeInSeconds' => 86400 - mt_rand(600, 3600), 'timeOffsetHeartRateSamples' => $hr];
            $spoVals = []; for ($t = $bed; $t < $wake; $t += 3600) $spoVals[(string)($t - $bed)] = (int)round(95 + $gauss(1.3));
            $bufs['spo2'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $bed, 'averageSpO2' => (int)round(array_sum($spoVals) / max(1, count($spoVals))), 'lowestSpO2' => min($spoVals), 'timeOffsetSpo2Values' => $spoVals];
            $br = []; for ($t = 0; $t < 86400; $t += 600) $br[(string)$t] = round((($t < $wake - $d0) ? 14 : 16.5) + $gauss(0.7), 1);
            $bufs['respiration'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $d0, 'timeOffsetEpochToBreaths' => $br];
            $bufs['skin'][] = ['calendarDate' => $day, 'startTimeInSeconds' => $bed, 'avgDeviationCelsius' => round($gauss(0.25) + ($k === $days - 3 ? 0.9 : 0), 1)];
            if ($dow === 1 || $dow === 4) {
                $weight += $gauss(0.25);
                $bufs['weight'][] = ['measurementTimeInSeconds' => $ts("$day 07:10"), 'weightInGrams' => (int)round($weight * 1000), 'bodyFatInPercent' => round(14.5 + $gauss(0.6), 1),
                    'muscleMassInGrams' => (int)round(35800 + $gauss(300)), 'bmi' => round($weight / (1.83 ** 2), 1), 'bodyWaterInPercent' => round(60 + $gauss(0.8), 1)];
            }
            if ($k % 3 === 0) { $vo2 += $gauss(0.15) + 0.01; $bufs['vo2'][] = ['calendarDate' => $day, 'vo2Max' => round($vo2, 1), 'fitnessAge' => 17]; }
            $bufs['ready'][] = ['calendarDate' => $day, 'score' => (int)max(10, min(100, round(70 + ($hrv - $hrvBase) * 1.5 - $loadY * 0.1 + ($sleepMin - 430) * 0.08)))];
            $acute[] = $loadToday; $loadY = $loadToday;
        }
        // ---- durch die echte Verarbeitung schicken
        $saved = 0; $daysTouched = [];
        $catEp = ['skin' => 'skin', 'vo2' => 'vo2', 'act' => 'act', 'ready' => 'ready'];
        foreach ($bufs as $key => $recs) {
            $ep = $eps[$key];
            foreach (array_chunk($recs, 40) as $chunk) {
                $res = GarminSync::ingest($ep, $chunk, json_encode($chunk), $today);
                $saved += $res['saved']; $daysTouched = array_merge($daysTouched, $res['days']);
            }
        }
        $daysTouched = array_values(array_unique($daysTouched));
        sort($daysTouched);
        Aggregator::recomputeDays($daysTouched);
        foreach ($daysTouched as $d) Body::refreshDay($d);
        if ($learn) self::learn($allDays);
        return ['saved' => $saved, 'days' => count($daysTouched)];
    }

    /** Lernblöcke (erledigt) und Antworten – Trefferquote hängt leicht vom Schlaf ab (damit die Muster-Erkennung etwas findet) */
    private static function learn(array $days): void
    {
        if (!Aggregator::hasTable('d3_tms_sessions') || !Aggregator::hasTable('d3_nw_answers')) return;
        $sleep = Aggregator::series($days[0], end($days), ['sleep_min'])['sleep_min'];
        Db::run("DELETE FROM d3_tms_sessions WHERE plan_key LIKE 'seed14-%'");
        Db::run("DELETE FROM d3_nw_answers WHERE context = 'seed14'");
        foreach (array_slice($days, -80) as $i => $d) {
            // nur vor dem 14.12. (Start des echten Lernplans), damit die Lernplan-Tests nicht gestört werden
            if ((int)date('N', strtotime($d)) === 7 || $d >= '2026-12-14' || $d >= today()) continue;
            Db::run("INSERT INTO d3_tms_sessions (day, start_time, minutes, kind, title, status, used_min, done_at, phase, plan_key, fix) VALUES (?, '15:00:00', 60, 'lesen', 'Seed14 Lernblock', 'erledigt', ?, ?, '1', ?, 0)",
                [$d, mt_rand(40, 75), "$d 16:00:00", 'seed14-' . $d]);
            $p = min(0.95, max(0.35, 0.68 + ((($sleep[$d] ?? 430) - 430) / 600)));
            for ($q = 0; $q < 12; $q++) Db::run("INSERT INTO d3_nw_answers (kind, ref_id, unit_id, goal_id, result, context, day) VALUES ('q', ?, 0, 0, ?, 'seed14', ?)", [$q, (mt_rand() / mt_getrandmax()) < $p ? 'richtig' : 'falsch', $d]);
        }
    }
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $t0 = microtime(true);
    $res = Seed14::run((int)($argv[1] ?? 120));
    echo "Testdaten: {$res['saved']} Werte für {$res['days']} Tage gespeichert (" . round(microtime(true) - $t0, 1) . " s).\n";
}
