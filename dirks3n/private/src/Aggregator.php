<?php
declare(strict_types=1);

/** Berechnet aus den Rohdaten die Tageswerte (d3_daily_metrics). */
final class Aggregator
{
    /** Summen pro Tag (bei mehreren Quellen zählt die Quelle mit dem höchsten Wert → keine Doppelzählung) */
    private const SUM = ['steps', 'active_kcal', 'basal_kcal', 'exercise_min'];
    /** Durchschnitt pro Tag */
    private const AVG = ['hrv', 'resting_hr', 'spo2', 'skin_temp', 'resp_rate', 'stress', 'body_battery'];
    /** Letzter Wert des Tages */
    private const LAST = ['weight', 'body_fat', 'vo2max', 'fitness_age', 'garmin_readiness', 'sleep_score'];

    /** Diese Quelle hat Vorrang, wenn sie für einen Tag Daten hat (Fitbit über Google Health) */
    public const PRIMARY_SOURCE = 'google';

    private static array $tables = [];

    /** Prüft, ob eine Tabelle existiert (falls Update 002 noch nicht eingespielt wurde) */
    public static function resetTableCache(): void
    {
        self::$tables = [];
    }

    public static function hasTable(string $name): bool
    {
        if (!array_key_exists($name, self::$tables)) {
            self::$tables[$name] = Db::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$name]) > 0;
        }
        return self::$tables[$name];
    }

    /** Alle Tagesmetriken, die hier berechnet werden (zum Aufräumen alter Werte) */
    private const COMPUTED = [
        'steps', 'active_kcal', 'basal_kcal', 'exercise_min', 'hrv', 'resting_hr', 'spo2', 'skin_temp', 'resp_rate', 'weight', 'body_fat', 'vo2max',
        'stress', 'body_battery', 'fitness_age', 'garmin_readiness', 'sleep_score',
        'hr_avg', 'hr_min', 'hr_max',
        'sleep_min', 'sleep_deep_min', 'sleep_rem_min', 'sleep_core_min', 'sleep_awake_min', 'sleep_inbed_min', 'sleep_bedtime',
        'training_min', 'training_load', 'strength_min', 'workouts', 'yoga_min', 'run_km',
    ];

    /**
     * Vorrang bei Überschneidungen (dasselbe Training aus mehreren Quellen):
     * Lyfta (Sätze) und dirks3n-Yoga (Posen) haben die meisten Details, dann Fitbit, dann Apple Health.
     * Puls kommt ohnehin aus den Minutenwerten der Uhr – egal welche Quelle gewinnt.
     */
    public const SOURCE_RANK = ['lyfta' => 0, 'dirks3n' => 1, 'garmin' => 2, 'google' => 3, 'strava' => 4, 'manual' => 5, 'manuell' => 5];

    /** Update 13 (A3): Rangfolge der Quellen für Messwerte (Schlaf, HRV, Ruhepuls, Schritte): Garmin-Uhr vor Fitbit/Google vor Apple Health/Rest */
    public const SAMPLE_RANK = ['garmin', 'google'];

    /** Beste vorhandene Quelle nach SAMPLE_RANK, sonst null */
    public static function bestSource(array $sources): ?string
    {
        foreach (self::SAMPLE_RANK as $src) if (in_array($src, $sources, true)) return $src;
        return null;
    }

    /** Zu welchem Tag gehört ein Messwert? Schlaf zählt zum Aufwach-Tag. */
    public static function daysForSample(string $metric, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        if ($metric === 'sleep') {
            return [self::sleepDay($end)];
        }
        return [$start->format('Y-m-d')];
    }

    /** Schlaf, der nach 20 Uhr endet, zählt zum nächsten Tag (Nacht), sonst zum selben Tag. */
    public static function sleepDay(DateTimeImmutable $end): string
    {
        return (int)$end->format('G') >= 20 ? $end->modify('+1 day')->format('Y-m-d') : $end->format('Y-m-d');
    }

    public static function recomputeDays(array $days): void
    {
        foreach (array_unique($days) as $day) {
            self::recomputeDay($day);
        }
    }

    public static function recomputeDay(string $day): void
    {
        $from = $day . ' 00:00:00';
        $to = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $vals = [];

        foreach (self::SUM as $m) {
            $rows = Db::all('SELECT source, SUM(value) AS s FROM d3_health_samples WHERE metric = ? AND start_at >= ? AND start_at < ? GROUP BY source', [$m, $from, $to]);
            if ($rows) {
                // Fitbit (Google Health) hat Vorrang; sonst die Quelle mit dem höchsten Wert
                $best = self::bestSource(array_column($rows, 'source'));
                $hit = $best ? array_values(array_filter($rows, fn($r) => $r['source'] === $best)) : [];
                $vals[$m] = $hit ? (float)$hit[0]['s'] : max(array_map(fn($r) => (float)$r['s'], $rows));
            }
        }
        foreach (self::AVG as $m) {
            $v = null;
            foreach (self::SAMPLE_RANK as $src) {
                $v = Db::value('SELECT AVG(value) FROM d3_health_samples WHERE metric = ? AND source = ? AND start_at >= ? AND start_at < ?', [$m, $src, $from, $to]);
                if ($v !== null) break;
            }
            if ($v === null) {
                $v = Db::value('SELECT AVG(value) FROM d3_health_samples WHERE metric = ? AND start_at >= ? AND start_at < ?', [$m, $from, $to]);
            }
            if ($v !== null) {
                $vals[$m] = round((float)$v, 1);
            }
        }
        foreach (self::LAST as $m) {
            $v = Db::value('SELECT value FROM d3_health_samples WHERE metric = ? AND start_at >= ? AND start_at < ? ORDER BY start_at DESC LIMIT 1', [$m, $from, $to]);
            if ($v !== null) {
                $vals[$m] = round((float)$v, 2);
            }
        }
        // Herzfrequenz: zuerst Fitbit-5-Minuten-Werte, sonst Einzelwerte aus Apple Health
        $hr = self::hasTable('d3_heart_rate')
            ? Db::one('SELECT AVG(bpm_avg) a, MIN(bpm_min) mi, MAX(bpm_max) ma, COUNT(*) c FROM d3_heart_rate WHERE ts >= ? AND ts < ?', [$from, $to])
            : null;
        if (!$hr || (int)$hr['c'] === 0) {
            $hr = Db::one('SELECT AVG(value) a, MIN(value) mi, MAX(value) ma, COUNT(*) c FROM d3_health_samples WHERE metric = ? AND start_at >= ? AND start_at < ?', ['heart_rate', $from, $to]);
        }
        if ($hr && (int)$hr['c'] > 0) {
            $vals['hr_avg'] = round((float)$hr['a'], 1);
            $vals['hr_min'] = (float)$hr['mi'];
            $vals['hr_max'] = (float)$hr['ma'];
        }

        $vals = array_merge($vals, self::sleepFor($day), self::trainingFor($day, $from, $to));

        Db::begin();
        try {
            $place = implode(',', array_fill(0, count(self::COMPUTED), '?'));
            Db::run("DELETE FROM d3_daily_metrics WHERE day = ? AND metric IN ($place)", array_merge([$day], self::COMPUTED));
            foreach ($vals as $metric => $value) {
                Db::run('INSERT INTO d3_daily_metrics (day, metric, value) VALUES (?, ?, ?)', [$day, $metric, $value]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
    }

    /** Schlaf der Nacht vor $day (Nachtfenster: Vortag 20:00 bis $day 20:00, nach Ende) */
    private static function sleepFor(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $winFrom = $d->modify('-1 day')->format('Y-m-d') . ' 20:00:00';
        $winTo = $day . ' 20:00:00';
        $rows = Db::all('SELECT start_at, end_at, text_value, source FROM d3_health_samples WHERE metric = ? AND end_at >= ? AND end_at < ?', ['sleep', $winFrom, $winTo]);
        if (!$rows) {
            return [];
        }
        // Gibt es Fitbit-Schlaf für diese Nacht, zählt nur dieser (keine Vermischung mit Apple-Health-Kopien)
        $best = self::bestSource(array_column($rows, 'source'));
        if ($best) {
            $rows = array_values(array_filter($rows, fn($r) => $r['source'] === $best));
        }
        $byStage = [];
        foreach ($rows as $r) {
            $byStage[$r['text_value']][] = [strtotime($r['start_at']), strtotime($r['end_at'])];
        }
        $asleepIntervals = array_merge($byStage['asleep'] ?? [], $byStage['core'] ?? [], $byStage['deep'] ?? [], $byStage['rem'] ?? []);
        $asleep = self::unionMinutes($asleepIntervals);
        $out = [];
        if ($asleep > 0) {
            $out['sleep_min'] = $asleep;
            $out['sleep_deep_min'] = self::unionMinutes($byStage['deep'] ?? []);
            $out['sleep_rem_min'] = self::unionMinutes($byStage['rem'] ?? []);
            $out['sleep_core_min'] = max(0, $asleep - $out['sleep_deep_min'] - $out['sleep_rem_min']);
            $out['sleep_awake_min'] = self::unionMinutes($byStage['awake'] ?? []);
            $all = array_merge($asleepIntervals, $byStage['inbed'] ?? [], $byStage['awake'] ?? []);
            $out['sleep_inbed_min'] = isset($byStage['inbed']) ? self::unionMinutes($byStage['inbed']) : self::unionMinutes($all);
            // Einschlafzeit als Stunde (23.5 = 23:30, 24.5 = 00:30)
            $firstStart = min(array_column($asleepIntervals, 0));
            $h = (int)date('G', $firstStart) + (int)date('i', $firstStart) / 60;
            $out['sleep_bedtime'] = round($h < 15 ? $h + 24 : $h, 2);
        }
        return $out;
    }

    /** Vereinigung von Zeitintervallen in Minuten (überlappende Quellen werden nicht doppelt gezählt) */
    public static function unionMinutes(array $intervals): float
    {
        if (!$intervals) {
            return 0.0;
        }
        usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
        $total = 0;
        [$cs, $ce] = $intervals[0];
        foreach ($intervals as [$s, $e]) {
            if ($s > $ce) {
                $total += $ce - $cs;
                [$cs, $ce] = [$s, $e];
            } else {
                $ce = max($ce, $e);
            }
        }
        $total += $ce - $cs;
        return round($total / 60, 1);
    }

    /** Trainings eines Tages, Überschneidungen (gleiches Training aus zwei Apps) werden entfernt */
    private static function trainingFor(string $day, string $from, string $to): array
    {
        $list = self::dedupedWorkouts($from, $to);
        if (!$list) {
            return [];
        }
        $out = ['training_min' => 0, 'training_load' => 0, 'strength_min' => 0, 'workouts' => count($list), 'yoga_min' => 0, 'run_km' => 0];
        foreach ($list as $w) {
            $out['training_min'] += (float)$w['duration_min'];
            $out['training_load'] += (float)$w['load_score'];
            if ($w['category'] === 'strength') {
                $out['strength_min'] += (float)$w['duration_min'];
            }
            if ($w['category'] === 'mobility') {
                $out['yoga_min'] += (float)$w['duration_min'];
            }
            if (self::isRun($w)) {
                $out['run_km'] += (float)$w['distance_km'];
            }
        }
        return array_map(fn($v) => round($v, 1), $out);
    }

    public static function isRun(array $w): bool
    {
        return $w['category'] === 'cardio' && (float)($w['distance_km'] ?? 0) > 0.3
            && preg_match('/lauf|run|jog|trail|laufband|treadmill/i', (string)$w['activity']) === 1;
    }

    public static function dedupedWorkouts(string $from, string $to): array
    {
        // Update 8: deine Version (bearbeitet) gilt, ausgeblendete und zusammengeführte zählen nicht.
        // Etwas weiter gefasst laden, weil eine geänderte Startzeit das Training in den Zeitraum schieben kann.
        $rows = Db::all('SELECT * FROM d3_workouts WHERE start_at >= ? AND start_at < ?', [date('Y-m-d H:i:s', strtotime($from) - 2 * 86400), date('Y-m-d H:i:s', strtotime($to) + 2 * 86400)]);
        $pairs = [];
        if (class_exists('Workouts') && Workouts::available()) {
            $rows = array_values(array_filter(Workouts::apply($rows), fn($w) => !$w['hidden'] && $w['merged_into'] === null));
            $pairs = Workouts::pairDecisions();
        }
        $rows = array_values(array_filter($rows, fn($w) => $w['start_at'] >= $from && $w['start_at'] < $to));
        usort($rows, function ($a, $b) {
            $ra = self::SOURCE_RANK[$a['source']] ?? 9;
            $rb = self::SOURCE_RANK[$b['source']] ?? 9;
            return $ra <=> $rb ?: (float)$b['duration_min'] <=> (float)$a['duration_min'];
        });
        $kept = [];
        foreach ($rows as $w) {
            $s = strtotime($w['start_at']);
            $e = strtotime($w['end_at']);
            $dup = false;
            foreach ($kept as &$k) {
                $overlap = min($e, strtotime($k['end_at'])) - max($s, strtotime($k['start_at']));
                $shorter = max(1, min($e - $s, strtotime($k['end_at']) - strtotime($k['start_at'])));
                $pk = min((int)$w['id'], (int)$k['id']) . '-' . max((int)$w['id'], (int)$k['id']);
                if (($pairs[$pk] ?? null) === false) continue; // von dir als verschiedene Trainings bestätigt
                if ($overlap > 0 && $overlap >= 0.5 * $shorter) {
                    // Fehlende Werte (Kalorien, Distanz, Ø-Puls) aus der doppelten Quelle übernehmen
                    foreach (['energy_kcal', 'distance_km', 'avg_hr'] as $f) {
                        if (($k[$f] ?? null) === null && ($w[$f] ?? null) !== null) {
                            $k[$f] = $w[$f];
                        }
                    }
                    $k['merged_sources'][] = $w['source'];
                    $dup = true;
                    break;
                }
            }
            unset($k);
            if (!$dup) {
                $w['merged_sources'] = [];
                $kept[] = $w;
            }
        }
        usort($kept, fn($a, $b) => strcmp($a['start_at'], $b['start_at']));
        return $kept;
    }

    /** Tageswerte für einen Zeitraum: [metric => [day => value]] */
    public static function series(string $fromDay, string $toDay, array $metrics): array
    {
        $place = implode(',', array_fill(0, count($metrics), '?'));
        $rows = Db::all(
            "SELECT day, metric, value FROM d3_daily_metrics WHERE day >= ? AND day <= ? AND metric IN ($place) ORDER BY day",
            array_merge([$fromDay, $toDay], $metrics)
        );
        $out = array_fill_keys($metrics, []);
        foreach ($rows as $r) {
            $out[$r['metric']][$r['day']] = (float)$r['value'];
        }
        return $out;
    }

    public static function dayValues(string $day): array
    {
        $out = [];
        foreach (Db::all('SELECT metric, value FROM d3_daily_metrics WHERE day = ?', [$day]) as $r) {
            $out[$r['metric']] = (float)$r['value'];
        }
        return $out;
    }
}
