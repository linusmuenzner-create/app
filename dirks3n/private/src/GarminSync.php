<?php
declare(strict_types=1);

/**
 * Update 13 (A3): regelmäßiger Garmin-Abruf über die offizielle API (nur mit deinem API-Schlüssel, nie mit Passwort).
 *
 * - Zeitplan: tagsüber (6–23 Uhr) alle 15 min, nachts stündlich (Einstellbar in Garmin › Abfragen).
 * - Inkrementell: je Abfrage merkt sich die App den letzten vollständig geholten Tag und holt ab 2 Tage davor neu
 *   (Garmin ergänzt Schlaf und HRV oft erst später). Wiederholte Abrufe ändern nichts doppelt (idempotent).
 * - 429 und 5xx: Garmin::get wiederholt höchstens 3-mal (1, 2, 4 s). Danach Pause mit wachsendem Abstand (15 min … 6 h).
 * - Sperrdatei gegen gleichzeitige Läufe. Rohantworten in d3_garmin_raw (Zeitstempel UTC), Messwerte in d3_health_samples
 *   (Ortszeit Europe/Berlin wie alle anderen Quellen). Schlaf zählt zum Aufwach-Tag (Aggregator).
 */
final class GarminSync
{
    public const FIRST_DAYS = 30;
    public const OVERLAP_DAYS = 2;
    public const SOURCE = 'garmin';
    private static $lockFile = null;

    /** Ist ein Abruf fällig? (tagsüber 15 min, nachts 60 min) */
    public static function due(?DateTimeImmutable $now = null): bool
    {
        $now ??= now();
        $st = self::state();
        if (!empty($st['backoff_until']) && strtotime((string)$st['backoff_until']) > $now->getTimestamp()) return false;
        $c = Garmin::config();
        $h = (int)$now->format('G');
        $iv = ($h >= 6 && $h < 23) ? (int)$c['interval_day_min'] : (int)$c['interval_night_min'];
        $last = $st['last_try'] ?? null;
        return !$last || strtotime((string)$last) <= $now->getTimestamp() - max(5, $iv) * 60 + 30;
    }

    public static function configured(): bool
    {
        $k = Garmin::keyStatus();
        $c = Garmin::config();
        return !empty($k['has_key']) && $c['base_url'] !== '' && (bool)array_filter($c['endpoints'], fn($e) => !empty($e['enabled']) && empty($e['binary']));
    }

    public static function state(): array
    {
        return (array)Settings::get('garmin_sync_state', []) + ['endpoints' => [], 'fails' => 0];
    }

    /** Ampel: grün = letzter Erfolg vor < 2 h, gelb = < 24 h oder Pause, rot = älter, Fehler oder nie */
    public static function light(?array $st = null): array
    {
        $st ??= self::state();
        if (!self::configured()) return ['color' => 'grau', 'text' => 'Garmin ist noch nicht eingerichtet.'];
        $ok = !empty($st['last_ok']) ? strtotime((string)$st['last_ok']) : 0;
        $age = $ok ? time() - $ok : PHP_INT_MAX;
        if (!empty($st['backoff_until']) && strtotime((string)$st['backoff_until']) > time()) return ['color' => 'gelb', 'text' => 'Garmin ist gerade überlastet. Nächster Versuch ab ' . date('H:i', strtotime((string)$st['backoff_until'])) . '.'];
        if ($age < 7200) return ['color' => 'gruen', 'text' => 'Zuletzt geholt ' . date('H:i', $ok) . '.'];
        if ($age < 86400) return ['color' => 'gelb', 'text' => 'Letzter erfolgreicher Abruf ' . date('j.n. H:i', $ok) . '.' . (!empty($st['last_error']) ? ' ' . $st['last_error'] : '')];
        return ['color' => 'rot', 'text' => $ok ? 'Seit ' . date('j.n. H:i', $ok) . ' keine neuen Daten. ' . ($st['last_error'] ?? '') : 'Noch kein erfolgreicher Abruf. ' . ($st['last_error'] ?? '')];
    }

    private static function lock(): bool
    {
        $f = D3_PRIVATE . '/cache/garmin-sync.lock';
        $h = @fopen($f, 'c');
        if (!$h) return true; // ohne Sperrdatei trotzdem laufen (die DB-Sperre des Crons gilt weiter)
        if (!flock($h, LOCK_EX | LOCK_NB)) { fclose($h); return false; }
        self::$lockFile = $h;
        return true;
    }

    private static function unlock(): void
    {
        if (self::$lockFile) { flock(self::$lockFile, LOCK_UN); fclose(self::$lockFile); self::$lockFile = null; }
    }

    /** Ein Abruf-Durchgang. $budget = Sekunden, die höchstens gebraucht werden dürfen. */
    public static function run(int $budget = 40, ?string $today = null): array
    {
        $today ??= today();
        if (!self::configured()) return ['ok' => false, 'message' => 'Garmin nicht eingerichtet', 'requests' => 0];
        if (!self::lock()) return ['ok' => false, 'message' => 'Garmin-Abruf läuft bereits', 'requests' => 0];
        $started = microtime(true);
        $st = self::state();
        $st['last_try'] = now()->format('Y-m-d H:i:s');
        $req = 0; $saved = 0; $days = []; $err = null; $overloaded = false;
        try {
            foreach (Garmin::config()['endpoints'] as $ep) {
                if (empty($ep['enabled']) || !empty($ep['binary'])) continue;
                if (microtime(true) - $started > $budget) break;
                $id = $ep['id'] ?? md5($ep['path']);
                $last = $st['endpoints'][$id]['last_day'] ?? null;
                $from = $last ? max((new DateTimeImmutable($last))->modify('-' . self::OVERLAP_DAYS . ' days')->format('Y-m-d'), (new DateTimeImmutable($today))->modify('-' . self::FIRST_DAYS . ' days')->format('Y-m-d'))
                    : (new DateTimeImmutable($today))->modify('-' . (self::FIRST_DAYS - 1) . ' days')->format('Y-m-d');
                $chunk = max(1, min(30, (int)($ep['max_days'] ?? 1) ?: 1));
                $type = $ep['range']['type'] ?? 'none';
                if ($type === 'path_date' || $type === 'date') $chunk = 1;
                $done = $last;
                for ($f = $from; $f <= $today; $f = (new DateTimeImmutable($f))->modify("+$chunk days")->format('Y-m-d')) {
                    if (microtime(true) - $started > $budget) break;
                    $t = min($today, (new DateTimeImmutable($f))->modify('+' . ($chunk - 1) . ' days')->format('Y-m-d'));
                    $r = Garmin::get(Garmin::fillPath($ep['path'], $ep['range'] ?? [], $f), Garmin::rangeQuery($ep['range'] ?? [], $f, $t));
                    $req += $r['attempts'];
                    if ($r['status'] === 429 || $r['status'] >= 500 || $r['status'] === 0) { $overloaded = true; $err = 'Garmin antwortet mit ' . ($r['status'] ?: 'keiner Verbindung') . '.'; break 2; }
                    if ($r['status'] < 200 || $r['status'] >= 300) { $err = 'Abfrage „' . $ep['label'] . '“: HTTP ' . $r['status']; break; }
                    $res = self::ingest($ep, $r['json'], $r['body'], $f);
                    $saved += $res['saved']; $days = array_merge($days, $res['days']);
                    $done = $t < $today ? $t : (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
                    if ($type === 'none') break;
                }
                if ($done) $st['endpoints'][$id] = ['last_day' => $done, 'at' => now()->format('Y-m-d H:i:s')];
            }
        } catch (Throwable $e) {
            $err = $e->getMessage();
        } finally {
            self::unlock();
        }
        if ($overloaded) {
            $st['fails'] = (int)$st['fails'] + 1;
            $st['backoff_until'] = now()->modify('+' . min(360, 15 * 2 ** ($st['fails'] - 1)) . ' minutes')->format('Y-m-d H:i:s');
        } elseif (!$err) {
            $st['fails'] = 0; $st['backoff_until'] = null; $st['last_ok'] = now()->format('Y-m-d H:i:s');
        }
        $st['last_error'] = $err;
        $st['last_saved'] = $saved;
        Settings::set('garmin_sync_state', $st);
        $days = array_values(array_unique($days));
        if ($days) { Aggregator::recomputeDays($days); if (class_exists('Body')) foreach ($days as $d) Body::refreshDay($d); }
        return ['ok' => !$err, 'message' => $err ?? ($saved . ' Werte aus Garmin gespeichert'), 'requests' => $req, 'saved' => $saved, 'days' => $days];
    }

    /** Antwort speichern (roh, je Tag) und in Messwerte/Trainings übersetzen */
    public static function ingest(array $ep, $json, string $body, string $fallbackDay): array
    {
        $cat = Garmin::categoryOf($ep['path'] . ' ' . ($ep['label'] ?? '')) ?? 'other';
        $byDay = [];
        foreach (Garmin::recordList($json) as $rec) { $d = Garmin::recordDate($rec) ?? $fallbackDay; $byDay[$d][] = $rec; }
        $saved = 0;
        foreach ($byDay as $d => $recs) {
            Garmin::storeRaw($ep, $d, json_encode($recs, JSON_UNESCAPED_UNICODE));
            foreach ($recs as $rec) {
                [$samples, $workouts, $intra] = self::map($cat, $rec, $d);
                $saved += self::storeSamples($samples) + self::storeWorkouts($workouts) + self::storeIntraday($intra);
            }
        }
        return ['saved' => $saved, 'days' => array_keys($byDay)];
    }

    /** Erstes vorhandenes Feld (auch verschachtelt mit Punkt, z. B. overallSleepScore.value) */
    public static function pickField(array $rec, array $names)
    {
        foreach ($names as $n) {
            $v = $rec;
            foreach (explode('.', $n) as $part) { if (!is_array($v) || !array_key_exists($part, $v)) { $v = null; break; } $v = $v[$part]; }
            if ($v !== null && $v !== '' && !is_array($v)) return $v;
        }
        return null;
    }

    private static function local(int $ts): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s');
    }

    /** Ein Garmin-Datensatz → [Messwerte, Trainings]. Feldnamen nach der Garmin-Health-API; unbekannte Felder werden ignoriert. */
    public static function map(string $cat, array $rec, string $day): array
    {
        $s = []; $w = [];
        $start = self::pickField($rec, ['startTimeInSeconds', 'measurementTimeInSeconds']);
        $startTs = is_numeric($start) ? (int)$start : strtotime($day . ' 12:00:00');
        $dayStart = $day . ' 00:00:00'; $dayEnd = $day . ' 23:59:00';
        $num = function (string $metric, array $fields, float $factor = 1.0, bool $point = false) use (&$s, $rec, $dayStart, $dayEnd, $startTs) {
            $v = self::pickField($rec, $fields);
            if (!is_numeric($v)) return;
            $v = round((float)$v * $factor, 2);
            $at = $point ? self::local($startTs) : $dayStart;
            $s[] = ['metric' => $metric, 'start' => $at, 'end' => $point ? $at : $dayEnd, 'value' => $v, 'text' => ''];
        };
        if ($cat === 'daily' || $cat === 'other') {
            $num('steps', ['steps', 'totalSteps']);
            $num('active_kcal', ['activeKilocalories']);
            $num('basal_kcal', ['bmrKilocalories']);
            $num('resting_hr', ['restingHeartRateInBeatsPerMinute', 'restingHeartRate']);
            $num('stress', ['averageStressLevel']);
            $mod = self::pickField($rec, ['moderateIntensityDurationInSeconds']); $vig = self::pickField($rec, ['vigorousIntensityDurationInSeconds']);
            if (is_numeric($mod) || is_numeric($vig)) $s[] = ['metric' => 'exercise_min', 'start' => $dayStart, 'end' => $dayEnd, 'value' => round(((float)$mod + 2 * (float)$vig) / 60, 1), 'text' => ''];
            $bb = self::pickField($rec, ['bodyBatteryMostRecentValue']); // Update 14: „geladen“ ist kein Body-Battery-Stand (eigene Datenart bb_charged)
            if (is_numeric($bb)) $s[] = ['metric' => 'body_battery', 'start' => $dayStart, 'end' => $dayEnd, 'value' => (float)$bb, 'text' => ''];
        }
        if ($cat === 'resting_hr') $num('resting_hr', ['restingHeartRateInBeatsPerMinute', 'restingHeartRate', 'value']);
        if ($cat === 'stress') $num('stress', ['averageStressLevel', 'overallStressLevel']);
        if ($cat === 'body_battery') $num('body_battery', ['bodyBatteryMostRecentValue', 'averageBodyBattery', 'value']);
        if ($cat === 'hrv') $num('hrv', ['lastNightAvg', 'hrvValue', 'weeklyAvg']);
        if ($cat === 'spo2') $num('spo2', ['averageSpO2', 'avgSpo2', 'spo2Value']);
        if ($cat === 'respiration') $num('resp_rate', ['avgWakingRespirationValue', 'avgSleepRespirationValue', 'respirationValue']);
        if ($cat === 'vo2max' || $cat === 'fitness_age') { $num('vo2max', ['vo2Max', 'vo2MaxPreciseValue', 'vo2max']); $num('fitness_age', ['fitnessAge']); }
        if ($cat === 'readiness') $num('garmin_readiness', ['score', 'trainingReadinessScore', 'value']);
        if ($cat === 'weight') { $num('weight', ['weightInGrams'], 0.001, true); $num('body_fat', ['bodyFatInPercent'], 1, true); }
        if ($cat === 'sleep') {
            $num('sleep_score', ['overallSleepScore.value', 'sleepScore', 'sleepScores.overall.value']);
            $map = is_array($rec['sleepLevelsMap'] ?? null) ? $rec['sleepLevelsMap'] : null;
            $stage = ['deep' => 'deep', 'light' => 'core', 'rem' => 'rem', 'awake' => 'awake'];
            $any = false;
            if ($map) foreach ($map as $lvl => $list) {
                if (!isset($stage[$lvl]) || !is_array($list)) continue;
                foreach ($list as $iv) {
                    if (!isset($iv['startTimeInSeconds'], $iv['endTimeInSeconds'])) continue;
                    $s[] = ['metric' => 'sleep', 'start' => self::local((int)$iv['startTimeInSeconds']), 'end' => self::local((int)$iv['endTimeInSeconds']), 'value' => null, 'text' => $stage[$lvl]];
                    $any = true;
                }
            }
            $dur = self::pickField($rec, ['durationInSeconds', 'sleepTimeSeconds']);
            if (!$any && is_numeric($dur) && is_numeric($start)) {
                $s[] = ['metric' => 'sleep', 'start' => self::local((int)$start), 'end' => self::local((int)$start + (int)$dur), 'value' => null, 'text' => 'asleep'];
            }
        }
        if ($cat === 'activities') {
            // Update 14: Aktivitätsdetails haben die Kennzahlen unter „summary“, dazu „samples“ (Verlauf, GPS) und „laps“
            $sum = isset($rec['summary']) && is_array($rec['summary']) ? $rec['summary'] : $rec;
            $start = self::pickField($sum, ['startTimeInSeconds']);
            $dur = self::pickField($sum, ['durationInSeconds', 'elapsedDurationInSeconds']);
            $type = (string)(self::pickField($sum, ['activityType', 'activityName']) ?? 'Training');
            if (is_numeric($dur) && is_numeric($start) && (float)$dur >= 60) {
                $w[] = ['activity' => self::activityName($type), 'start' => self::local((int)$start), 'end' => self::local((int)$start + (int)$dur), 'duration_min' => round((float)$dur / 60, 1),
                    'energy_kcal' => is_numeric($x = self::pickField($sum, ['activeKilocalories', 'calories'])) ? (float)$x : null,
                    'distance_km' => is_numeric($x = self::pickField($sum, ['distanceInMeters'])) ? round((float)$x / 1000, 2) : null,
                    'avg_hr' => is_numeric($x = self::pickField($sum, ['averageHeartRateInBeatsPerMinute', 'averageHR'])) ? (float)$x : null, 'type' => $type,
                    'details' => self::activityDetails($sum, (array)($rec['samples'] ?? []), (array)($rec['laps'] ?? []), (int)$start, (int)$dur)];
            }
        }
        if ($cat === 'sleep') {
            foreach ((array)($rec['naps'] ?? []) as $nap) {
                $ns = self::pickField((array)$nap, ['startTimeInSeconds']); $nd = self::pickField((array)$nap, ['durationInSeconds', 'napDurationInSeconds']);
                if (is_numeric($ns) && is_numeric($nd) && $nd > 0) $s[] = ['metric' => 'nap_min', 'start' => self::local((int)$ns), 'end' => self::local((int)$ns + (int)$nd), 'value' => round((float)$nd / 60, 1), 'text' => ''];
            }
        }

        // Update 14: alle weiteren Datenarten aus der Registry (Metrics). Neue Datenart = ein Eintrag dort, hier nichts ändern.
        $have = array_flip(array_column($s, 'metric'));
        $srcRec = ($cat === 'activities' && isset($rec['summary']) && is_array($rec['summary'])) ? $rec['summary'] : $rec;
        $point = in_array($cat, ['weight', 'activities', 'hydration'], true);
        $recTs = self::pickField($srcRec, ['startTimeInSeconds', 'measurementTimeInSeconds']);
        $recTs = is_numeric($recTs) ? (int)$recTs : $startTs;
        $maps = Metrics::garminMap();
        foreach (array_merge($maps[$cat] ?? [], $cat === 'other' ? ($maps['daily'] ?? []) : []) as [$key, $fields, $factor]) {
            if (isset($have[$key])) continue;
            $v = self::pickField($srcRec, $fields);
            if ($key === 'training_status' && is_string($v)) $v = self::TRAINING_STATUS[strtoupper(preg_replace('/_\d+$/', '', $v))] ?? null;
            if (!is_numeric($v)) continue;
            $at = $point ? self::local($recTs) : $dayStart;
            $s[] = ['metric' => $key, 'start' => $at, 'end' => $point ? $at : $dayEnd, 'value' => round((float)$v * $factor, 2), 'text' => ''];
            $have[$key] = true;
        }

        // Update 14: Tagesverläufe (je Minute) → d3_intraday
        $base = is_numeric($start) ? (int)$start : (is_numeric(self::pickField($rec, ['startTimeInSeconds'])) ? (int)self::pickField($rec, ['startTimeInSeconds']) : null);
        $i = [];
        $off = function (string $metric, $map) use (&$i, $base) {
            if (!is_array($map) || $base === null) return;
            foreach ($map as $o => $v) {
                if (!is_numeric($v) || (float)$v < 0 || !is_numeric($o)) continue; // negative Werte = „keine Messung“ bei Garmin
                $m = intdiv($base + (int)$o, 60) * 60;
                $i[$metric][$m][] = (float)$v;
            }
        };
        if ($cat === 'daily' || $cat === 'other') $off('hr', $rec['timeOffsetHeartRateSamples'] ?? null);
        if ($cat === 'stress' || $cat === 'body_battery') { $off('stress', $rec['timeOffsetStressLevelValues'] ?? null); $off('body_battery', $rec['timeOffsetBodyBatteryValues'] ?? null); }
        if ($cat === 'spo2') $off('spo2', $rec['timeOffsetSpo2Values'] ?? null);
        if ($cat === 'respiration') $off('resp_rate', $rec['timeOffsetEpochToBreaths'] ?? null);
        if ($cat === 'hrv') $off('hrv', $rec['hrvValues'] ?? null);
        if ($cat === 'sleep') { $off('spo2', $rec['timeOffsetSleepSpo2'] ?? null); $off('resp_rate', $rec['timeOffsetSleepRespiration'] ?? null); }
        if ($cat === 'epochs' && $base !== null) {
            $q = intdiv($base, 900) * 900;
            if (is_numeric($x = self::pickField($rec, ['steps']))) $i['steps_15'][$q][] = (float)$x;
            if (is_numeric($x = self::pickField($rec, ['meanHeartRateInBeatsPerMinute']))) $i['hr'][$q][] = (float)$x;
        }
        $intra = [];
        foreach ($i as $metric => $byTs) foreach ($byTs as $ts => $vals) {
            $intra[] = ['metric' => $metric, 'ts' => self::local((int)$ts), 'value' => round($metric === 'steps_15' ? array_sum($vals) : array_sum($vals) / count($vals), 1)];
        }
        return [$s, $w, $intra];
    }

    /** Garmin „trainingStatus“ als Zahl (Bedeutung: Metrics::CODES) */
    public const TRAINING_STATUS = ['NO_STATUS' => 0, 'DETRAINING' => 1, 'RECOVERY' => 2, 'MAINTAINING' => 3, 'PRODUCTIVE' => 4, 'PEAKING' => 5, 'OVERREACHING' => 6, 'UNPRODUCTIVE' => 7, 'STRAINED' => 8];

    /**
     * Update 14: Details einer Aktivität für die Aktivitätsseite (in d3_workouts.details_json, gleiches Format wie bei Google Health,
     * dazu Verlauf „series“, GPS-Linie „track“ und Trainingseffekt). Nur was Garmin liefert, nichts geschätzt außer klar Abgeleitetem
     * (km-Splits und Schrittlänge werden aus Strecke, Zeit und Kadenz gerechnet).
     */
    public static function activityDetails(array $sum, array $samples, array $laps, int $start, int $dur): ?array
    {
        $f = fn(array $names, float $k = 1.0) => is_numeric($v = self::pickField($sum, $names)) ? round((float)$v * $k, 2) : null;
        $out = [
            'max_hr' => $f(['maxHeartRateInBeatsPerMinute', 'maxHR']),
            'avg_speed' => $f(['averageSpeedInMetersPerSecond']), 'max_speed' => $f(['maxSpeedInMetersPerSecond']),
            'elev_m' => $f(['totalElevationGainInMeters', 'elevationGain']), 'elev_loss_m' => $f(['totalElevationLossInMeters', 'elevationLoss']),
            'cadence' => $f(['averageRunCadenceInStepsPerMinute', 'averageBikeCadenceInRoundsPerMinute', 'averageSwimCadenceInStrokesPerMinute']),
            'power_avg' => $f(['averagePowerInWatts', 'avgPower']), 'power_max' => $f(['maxPowerInWatts', 'maxPower']),
            'steps' => $f(['steps']), 'te_aerobic' => $f(['aerobicTrainingEffect', 'totalTrainingEffect']), 'te_anaerobic' => $f(['anaerobicTrainingEffect']),
            'load' => $f(['activityTrainingLoad', 'trainingLoad']), 'recovery_h' => $f(['recoveryTimeInHours']) ?? (($x = $f(['recoveryTimeInMinutes'])) !== null ? round($x / 60, 1) : null),
            'vo2max' => $f(['vo2Max', 'vO2MaxValue']), 'device' => is_string($x = self::pickField($sum, ['deviceName'])) ? mb_substr($x, 0, 60) : null,
            'te_label' => is_string($x = self::pickField($sum, ['trainingEffectLabel'])) ? mb_substr($x, 0, 40) : null,
        ];
        if ($out['avg_speed'] > 0) $out['pace_s'] = round(1000 / $out['avg_speed']);
        if ($out['avg_speed'] > 0 && $out['cadence'] > 60) $out['stride_cm'] = round($out['avg_speed'] * 60 / $out['cadence'] * 100);
        // Verlauf (höchstens 400 Punkte) und GPS-Linie (höchstens 500 Punkte)
        $pts = [];
        foreach ($samples as $p) {
            if (!is_array($p) || !is_numeric($p['startTimeInSeconds'] ?? null)) continue;
            $pts[] = $p;
        }
        usort($pts, fn($a, $b) => $a['startTimeInSeconds'] <=> $b['startTimeInSeconds']);
        if ($pts) {
            $step = max(1, (int)ceil(count($pts) / 400));
            $ser = ['t' => [], 'hr' => [], 'speed' => [], 'elev' => [], 'cad' => [], 'power' => [], 'dist' => []];
            foreach ($pts as $k => $p) {
                if ($k % $step) continue;
                $ser['t'][] = (int)$p['startTimeInSeconds'] - $start;
                $ser['hr'][] = is_numeric($p['heartRate'] ?? null) ? (int)$p['heartRate'] : null;
                $ser['speed'][] = is_numeric($p['speedMetersPerSecond'] ?? null) ? round((float)$p['speedMetersPerSecond'], 2) : null;
                $ser['elev'][] = is_numeric($p['elevationInMeters'] ?? null) ? round((float)$p['elevationInMeters'], 1) : null;
                $ser['cad'][] = is_numeric($x = $p['stepsPerMinute'] ?? $p['bikeCadenceInRPM'] ?? null) ? (int)$x : null;
                $ser['power'][] = is_numeric($p['powerInWatts'] ?? null) ? (int)$p['powerInWatts'] : null;
                $ser['dist'][] = is_numeric($p['totalDistanceInMeters'] ?? null) ? round((float)$p['totalDistanceInMeters']) : null;
            }
            $out['series'] = array_filter($ser, fn($col, $k) => $k === 't' || count(array_filter($col, fn($v) => $v !== null)) > 0, ARRAY_FILTER_USE_BOTH);
            $geo = array_values(array_filter($pts, fn($p) => is_numeric($p['latitudeInDegree'] ?? null) && is_numeric($p['longitudeInDegree'] ?? null)));
            if (count($geo) >= 2) {
                $gs = max(1, (int)ceil(count($geo) / 500));
                $track = [];
                foreach ($geo as $k => $p) if ($k % $gs === 0 || $k === count($geo) - 1) $track[] = [round((float)$p['latitudeInDegree'], 5), round((float)$p['longitudeInDegree'], 5)];
                $out['track'] = $track;
                $out['gps'] = true;
            }
            // km-Splits aus der Gesamtstrecke
            $splits = []; $km = 1; $prevT = $start; $prevI = 0;
            foreach ($pts as $k => $p) {
                $d = $p['totalDistanceInMeters'] ?? null;
                if (!is_numeric($d) || $d < $km * 1000) continue;
                $seg = array_slice($pts, $prevI, $k - $prevI + 1);
                $hrs = array_filter(array_map(fn($x) => $x['heartRate'] ?? null, $seg), 'is_numeric');
                $sec = (int)$p['startTimeInSeconds'] - $prevT;
                $splits[] = array_filter(['start' => self::local($prevT), 'end' => self::local((int)$p['startTimeInSeconds']), 'sec' => $sec, 'km' => 1.0, 'pace_s' => $sec,
                    'hr' => $hrs ? (int)round(array_sum($hrs) / count($hrs)) : null], fn($v) => $v !== null);
                $prevT = (int)$p['startTimeInSeconds']; $prevI = $k; $km++;
            }
            if ($splits) $out['splits'] = $splits;
        }
        // Runden: Garmin liefert nur die Startzeiten, Werte je Runde kommen aus dem Verlauf
        $lapStarts = array_values(array_filter(array_map(fn($l) => is_array($l) && is_numeric($l['startTimeInSeconds'] ?? null) ? (int)$l['startTimeInSeconds'] : null, $laps)));
        if (count($lapStarts) >= 2 && $pts) {
            sort($lapStarts); $lapStarts[] = $start + $dur; $L = [];
            for ($k = 0; $k < count($lapStarts) - 1; $k++) {
                [$a, $b] = [$lapStarts[$k], $lapStarts[$k + 1]];
                $seg = array_values(array_filter($pts, fn($p) => $p['startTimeInSeconds'] >= $a && $p['startTimeInSeconds'] < $b));
                $hrs = array_filter(array_map(fn($x) => $x['heartRate'] ?? null, $seg), 'is_numeric');
                $d0 = $seg[0]['totalDistanceInMeters'] ?? null; $d1 = $seg ? (end($seg)['totalDistanceInMeters'] ?? null) : null;
                $kmL = is_numeric($d0) && is_numeric($d1) ? round(((float)$d1 - (float)$d0) / 1000, 3) : null;
                $L[] = array_filter(['start' => self::local($a), 'end' => self::local($b), 'sec' => $b - $a, 'km' => $kmL, 'pace_s' => $kmL > 0.02 ? (int)round(($b - $a) / $kmL) : null,
                    'hr' => $hrs ? (int)round(array_sum($hrs) / count($hrs)) : null], fn($v) => $v !== null);
            }
            $out['laps'] = $L;
        }
        $out = array_filter($out, fn($v) => $v !== null);
        return $out ?: null;
    }

    /** Update 14: Verlaufswerte speichern (Minute für Minute, idempotent) */
    public static function storeIntraday(array $rows): int
    {
        if (!$rows || !Aggregator::hasTable('d3_intraday')) return 0;
        foreach (array_chunk($rows, 400) as $chunk) {
            $place = implode(',', array_fill(0, count($chunk), '(?,?,?)'));
            $args = [];
            foreach ($chunk as $r) array_push($args, $r['metric'], $r['ts'], $r['value']);
            Db::run("INSERT INTO d3_intraday (metric, ts, value) VALUES $place ON DUPLICATE KEY UPDATE value = VALUES(value)", $args);
        }
        return count($rows);
    }

    public static function activityName(string $t): string
    {
        $k = strtoupper(str_replace([' ', '-'], '_', $t));
        $names = ['RUNNING' => 'Laufen', 'TREADMILL_RUNNING' => 'Laufband', 'TRAIL_RUNNING' => 'Trailrunning', 'CYCLING' => 'Radfahren', 'INDOOR_CYCLING' => 'Indoor-Radfahren',
            'STRENGTH_TRAINING' => 'Krafttraining', 'WALKING' => 'Gehen', 'HIKING' => 'Wandern', 'YOGA' => 'Yoga', 'LAP_SWIMMING' => 'Schwimmen', 'SWIMMING' => 'Schwimmen',
            'HIIT' => 'HIIT', 'CARDIO' => 'Cardio', 'SOCCER' => 'Fußball', 'BASKETBALL' => 'Basketball', 'ELLIPTICAL' => 'Crosstrainer', 'ROWING' => 'Rudern', 'INDOOR_ROWING' => 'Rudergerät'];
        return $names[$k] ?? ucfirst(strtolower(str_replace('_', ' ', $t)));
    }

    /** Messwerte idempotent speichern (gleiche Messung = gleiche Zeile) */
    public static function storeSamples(array $rows, string $source = self::SOURCE): int
    {
        $n = 0;
        foreach ($rows as $r) {
            Db::run('INSERT INTO d3_health_samples (metric, source, start_at, end_at, value, text_value) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$r['metric'], $source, $r['start'], $r['end'], $r['value'], $r['text'] ?? '']);
            $n++;
        }
        return $n;
    }

    public static function storeWorkouts(array $rows, string $source = self::SOURCE): int
    {
        $n = 0;
        foreach ($rows as $w) {
            $cat = HealthIngest::workoutCategory($w['type'] ?? $w['activity']);
            $load = round((float)$w['duration_min'] * (($w['avg_hr'] ?? 0) > 0 ? max(0.5, min(2.0, ((float)$w['avg_hr'] - 60) / 70)) : 1.0), 1);
            $det = !empty($w['details']) ? json_encode($w['details'], JSON_UNESCAPED_UNICODE) : null;
            Db::run('INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, energy_kcal, distance_km, avg_hr, details_json, load_score) VALUES (?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE end_at = VALUES(end_at), duration_min = VALUES(duration_min), energy_kcal = COALESCE(VALUES(energy_kcal), energy_kcal),
                distance_km = COALESCE(VALUES(distance_km), distance_km), avg_hr = COALESCE(VALUES(avg_hr), avg_hr), details_json = COALESCE(VALUES(details_json), details_json)',
                [$source, mb_substr($w['activity'], 0, 80), $cat, $w['start'], $w['end'], $w['duration_min'], $w['energy_kcal'] ?? null, $w['distance_km'] ?? null, $w['avg_hr'] ?? null, $det, $load]);
            $n++;
        }
        return $n;
    }
}
