<?php
declare(strict_types=1);

/**
 * Update 14 (Etappe 1): Datenkatalog – „Was kommt wirklich an?“
 *
 * Grundlage sind nur echte Daten: Tageswerte (d3_daily_metrics), Einzelwerte mit Quelle (d3_health_samples),
 * Minutenverläufe (d3_intraday), berechnete Tageskennzahlen (d3_tag_kennzahlen) und die Garmin-Rohantworten (d3_garmin_raw).
 * Für jede Datenart der Registry: Zahl der Tage, ältester/neuester Tag, letzte Aktualisierung, Quellen, Status.
 * Dazu die Liste der Garmin-Felder, die ankommen, aber (noch) keiner Datenart zugeordnet sind.
 */
final class Catalog
{
    public const SOURCE_LABEL = [
        'garmin' => 'Garmin Personal API', 'garmin_csv' => 'Datei-Import (CSV)', 'garmin_fit' => 'Datei-Import (FIT)', 'google' => 'Fitbit / Google Health',
        'lyfta' => 'Lyfta', 'dirks3n' => 'dirks3n (Yoga)', 'manual' => 'von dir eingetragen', 'manuell' => 'von dir eingetragen', 'strava' => 'Strava',
        'app' => 'Berechnet in der App', 'learn' => 'Lern-Tab',
    ];

    /** Felder, die GarminSync fest (ohne Registry) auswertet – damit sie nicht als „nicht zugeordnet“ erscheinen */
    private const HANDLED = [
        'steps', 'totalSteps', 'activeKilocalories', 'bmrKilocalories', 'restingHeartRateInBeatsPerMinute', 'restingHeartRate', 'averageStressLevel', 'overallStressLevel',
        'moderateIntensityDurationInSeconds', 'vigorousIntensityDurationInSeconds', 'bodyBatteryMostRecentValue', 'lastNightAvg', 'hrvValue', 'averageSpO2', 'avgSpo2', 'spo2Value',
        'avgWakingRespirationValue', 'avgSleepRespirationValue', 'respirationValue', 'vo2Max', 'vo2MaxPreciseValue', 'vo2max', 'fitnessAge', 'score', 'trainingReadinessScore',
        'weightInGrams', 'bodyFatInPercent', 'overallSleepScore.value', 'sleepScore', 'durationInSeconds', 'startTimeInSeconds', 'startTimeOffsetInSeconds',
        'distanceInMeters', 'averageHeartRateInBeatsPerMinute', 'averageHR', 'calories', 'measurementTimeInSeconds', 'elapsedDurationInSeconds',
        'deepSleepDurationInSeconds', 'lightSleepDurationInSeconds', 'remSleepInSeconds', 'awakeDurationInSeconds', 'value',
        // Aktivitätsdetails (GarminSync::activityDetails) und Nickerchen
        'activityId', 'summaryId', 'activityType', 'activityName', 'activityTrainingLoad', 'trainingLoad', 'aerobicTrainingEffect', 'totalTrainingEffect', 'anaerobicTrainingEffect',
        'averageRunCadenceInStepsPerMinute', 'averageBikeCadenceInRoundsPerMinute', 'averageSwimCadenceInStrokesPerMinute', 'averageSpeedInMetersPerSecond', 'maxSpeedInMetersPerSecond',
        'recoveryTimeInHours', 'recoveryTimeInMinutes', 'totalElevationGainInMeters', 'totalElevationLossInMeters', 'averagePowerInWatts', 'maxPowerInWatts', 'avgPower', 'maxPower',
        'maxHeartRateInBeatsPerMinute', 'maxHR', 'vO2MaxValue', 'naps[].durationInSeconds', 'naps[].startTimeInSeconds', 'naps[].napDurationInSeconds',
    ];

    public static function sourceLabel(string $src): string
    {
        if (isset(self::SOURCE_LABEL[$src])) return self::SOURCE_LABEL[$src];
        return 'Apple Health' . ($src !== '' ? ' (' . mb_substr($src, 0, 40) . ')' : '');
    }

    public static function build(?string $today = null): array
    {
        $today ??= today();
        $from30 = (new DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        $daily = [];
        foreach (Db::all('SELECT metric, COUNT(*) n, MIN(day) a, MAX(day) b, SUM(day >= ?) n30 FROM d3_daily_metrics GROUP BY metric', [$from30]) as $r) $daily[$r['metric']] = $r;
        $srcBy = [];
        foreach (Db::all('SELECT metric, source, COUNT(*) n, MAX(created_at) last FROM d3_health_samples GROUP BY metric, source') as $r) $srcBy[$r['metric']][] = $r;
        $intra = [];
        if (Aggregator::hasTable('d3_intraday')) foreach (Db::all('SELECT metric, COUNT(*) n, MIN(ts) a, MAX(ts) b FROM d3_intraday GROUP BY metric') as $r) $intra[$r['metric']] = $r;
        $tk = [];
        if (Aggregator::hasTable('d3_tag_kennzahlen')) {
            foreach (['readiness', 'ramp', 'load_acute', 'load_chronic', 'sleep_debt_min'] as $c) {
                $tk[$c] = Db::one("SELECT COUNT($c) n, MIN(CASE WHEN $c IS NOT NULL THEN day END) a, MAX(CASE WHEN $c IS NOT NULL THEN day END) b, SUM($c IS NOT NULL AND day >= ?) n30, MAX(updated_at) last FROM d3_tag_kennzahlen", [$from30]);
            }
        }
        $wSrc = Db::all('SELECT source, COUNT(*) n, MAX(created_at) last FROM d3_workouts GROUP BY source');
        $learn = self::learnStats($from30);
        $showOpt = (array)Settings::get('explore_opt', []);

        $items = [];
        foreach (Metrics::all() as $k => $m) {
            if (!empty($m['opt']) && empty($showOpt[$m['opt']])) continue;
            $row = ['key' => $k, 'name' => $m['n'], 'unit' => $m['u'], 'group' => $m['g'], 'garmin' => !empty($m['garmin']) || isset($srcBy[$k]),
                'days' => 0, 'oldest' => null, 'newest' => null, 'last_update' => null, 'sources' => [], 'coverage30' => 0, 'intraday' => null];
            if (str_starts_with($m['src'], 'tk:')) {
                $t = $tk[substr($m['src'], 3)] ?? null;
                if ($t && (int)$t['n'] > 0) $row = array_merge($row, ['days' => (int)$t['n'], 'oldest' => $t['a'], 'newest' => $t['b'], 'last_update' => $t['last'], 'coverage30' => (int)$t['n30'], 'sources' => [self::SOURCE_LABEL['app']]]);
            } elseif ($m['src'] === 'learn') {
                $t = $learn[$k] ?? null;
                if ($t && $t['n'] > 0) $row = array_merge($row, ['days' => $t['n'], 'oldest' => $t['a'], 'newest' => $t['b'], 'last_update' => $t['b'], 'coverage30' => $t['n30'], 'sources' => [self::SOURCE_LABEL['learn']]]);
            } elseif (isset($daily[$k])) {
                $d = $daily[$k];
                $row = array_merge($row, ['days' => (int)$d['n'], 'oldest' => $d['a'], 'newest' => $d['b'], 'coverage30' => (int)$d['n30']]);
                $base = self::sampleMetricFor($k);
                $s = $srcBy[$base] ?? [];
                if (in_array($k, ['training_min', 'training_load', 'workouts', 'run_km', 'strength_min', 'yoga_min'], true)) $s = array_map(fn($w) => ['source' => $w['source'], 'n' => $w['n'], 'last' => $w['last']], $wSrc);
                $row['sources'] = array_values(array_unique(array_map(fn($x) => self::sourceLabel((string)$x['source']), $s)));
                $row['last_update'] = $s ? max(array_column($s, 'last')) : null;
                if (!$s && ((!empty($m['intra']) && isset($intra[$m['intra']])) || in_array($k, ['bb_start', 'bb_max', 'bb_min', 'spo2_min', 'stress_rest_min', 'stress_low_min', 'stress_med_min', 'stress_high_min', 'stress_max', 'hr_avg', 'hr_min', 'hr_max'], true))) {
                    $row['sources'] = [self::SOURCE_LABEL['garmin'] . ' (aus dem Tagesverlauf berechnet)'];
                }
            }
            if (!empty($m['intra']) && isset($intra[$m['intra']])) {
                $i = $intra[$m['intra']];
                $row['intraday'] = ['points' => (int)$i['n'], 'from' => substr((string)$i['a'], 0, 10), 'to' => substr((string)$i['b'], 0, 10)];
            }
            [$row['status'], $row['note']] = self::status($row, $m, $today);
            $items[] = $row;
        }
        $counts = array_count_values(array_column($items, 'status'));
        return [
            'today' => $today,
            'items' => $items,
            'groups' => Metrics::GROUPS,
            'counts' => ['an' => $counts['an'] ?? 0, 'teilweise' => $counts['teilweise'] ?? 0, 'nicht' => $counts['nicht'] ?? 0],
            'raw' => self::rawInventory(),
            'workouts' => array_map(fn($w) => ['source' => self::sourceLabel((string)$w['source']), 'n' => (int)$w['n'], 'last' => $w['last']], $wSrc),
            'garmin' => ['configured' => GarminSync::configured(), 'light' => GarminSync::light()],
        ];
    }

    /** Status: an | teilweise | nicht, mit kurzem Grund */
    public static function status(array $row, array $m, string $today): array
    {
        if ($row['days'] === 0) {
            if ($m['src'] === 'learn') return ['nicht', 'Noch keine erledigten Lernblöcke oder Tests.'];
            if (str_starts_with($m['src'], 'tk:') || $m['agg'] === 'derived') return ['nicht', 'Noch keine Daten, aus denen die App das berechnen kann.'];
            return ['nicht', 'Von Garmin nicht geliefert.'];
        }
        $age = (int)((strtotime($today) - strtotime((string)$row['newest'])) / 86400);
        if ($age > 7) return ['teilweise', 'Seit ' . date('j.n.Y', strtotime((string)$row['newest'])) . ' keine neuen Werte.'];
        $span = max(1, min(30, (int)((strtotime($today) - strtotime((string)$row['oldest'])) / 86400) + 1));
        if (!in_array($m['g'], ['koerper', 'leistung'], true) && empty($m['learn']) && $row['coverage30'] < 0.5 * $span && !in_array($row['key'], ['nap_min', 'workouts', 'training_min', 'training_load', 'run_km', 'strength_min', 'yoga_min', 'hydration_ml'], true)) {
            return ['teilweise', 'Nur an ' . $row['coverage30'] . ' von ' . $span . ' Tagen.'];
        }
        return ['an', ''];
    }

    /** Aus welchen Einzelwerten entsteht ein Tageswert? (für die Quellenangabe) */
    private static function sampleMetricFor(string $k): string
    {
        if (str_starts_with($k, 'sleep_') && !in_array($k, ['sleep_score', 'sleep_stress', 'sleep_restless', 'sleep_need_min', 'sleep_resp', 'sleep_spo2'], true)) return 'sleep';
        return $k;
    }

    /** Lernzeit und Testergebnisse je Tag (für Verknüpfungen) – Zählung für den Katalog */
    private static function learnStats(string $from30): array
    {
        $out = [];
        if (Aggregator::hasTable('d3_tms_sessions')) {
            $r = Db::one("SELECT COUNT(DISTINCT day) n, MIN(day) a, MAX(day) b, COUNT(DISTINCT CASE WHEN day >= ? THEN day END) n30 FROM d3_tms_sessions WHERE status = 'erledigt'", [$from30]);
            if ($r) $out['learn_min'] = ['n' => (int)$r['n'], 'a' => $r['a'], 'b' => $r['b'], 'n30' => (int)$r['n30']];
        }
        if (Aggregator::hasTable('d3_nw_answers')) {
            $r = Db::one("SELECT COUNT(*) n, MIN(day) a, MAX(day) b, SUM(day >= ?) n30 FROM (SELECT day FROM d3_nw_answers GROUP BY day HAVING COUNT(*) >= 5) x", [$from30]);
            if ($r) $out['learn_pct'] = ['n' => (int)$r['n'], 'a' => $r['a'], 'b' => $r['b'], 'n30' => (int)$r['n30']];
        }
        return $out;
    }

    /**
     * Garmin-Rohdaten: je Datentyp die Zahlenfelder, die wirklich Werte haben, mit Zahl der Tage.
     * „zugeordnet“ = eine Datenart der Registry (oder die feste Auswertung) nutzt das Feld.
     */
    public static function rawInventory(): array
    {
        if (!Aggregator::hasTable('d3_garmin_raw')) return [];
        $known = array_flip(self::HANDLED);
        foreach (Metrics::all() as $m) foreach ((array)($m['garmin'][1] ?? []) as $f) $known[$f] = true;
        $out = [];
        foreach (Db::all('SELECT dtype, COUNT(DISTINCT day) days, MIN(day) a, MAX(day) b, MAX(fetched_at) last FROM d3_garmin_raw GROUP BY dtype ORDER BY dtype') as $t) {
            $fields = [];
            foreach (Db::all('SELECT day, json FROM d3_garmin_raw WHERE dtype = ? ORDER BY day DESC LIMIT 30', [$t['dtype']]) as $r) {
                $recs = json_decode((string)$r['json'], true);
                if (!is_array($recs)) continue;
                $seen = [];
                foreach (array_slice(array_is_list($recs) ? $recs : [$recs], 0, 20) as $rec) self::numericLeaves($rec, '', $seen);
                foreach (array_keys($seen) as $f) $fields[$f] = ($fields[$f] ?? 0) + 1;
            }
            ksort($fields);
            $list = [];
            foreach ($fields as $f => $n) {
                $short = preg_replace('/^summary\./', '', $f);
                $list[] = ['field' => $f, 'days' => $n, 'mapped' => isset($known[$f]) || isset($known[$short]) || str_starts_with($f, 'timeOffset') || str_starts_with($f, 'samples') || str_starts_with($f, 'laps') || str_starts_with($f, 'sleepLevelsMap') || $f === 'hrvValues'];
            }
            $out[] = ['dtype' => $t['dtype'], 'label' => Garmin::CATEGORIES[$t['dtype']][0] ?? $t['dtype'], 'days' => (int)$t['days'], 'oldest' => $t['a'], 'newest' => $t['b'], 'last' => $t['last'],
                'fields' => $list, 'unmapped' => count(array_filter($list, fn($x) => !$x['mapped']))];
        }
        return $out;
    }

    /** Zahlenfelder mit Wert (Listen werden als „feld[]“ zusammengefasst, Zeit-Tabellen „timeOffset…“ als ein Feld) */
    private static function numericLeaves($v, string $prefix, array &$seen, int $depth = 0): void
    {
        if (!is_array($v) || $depth > 3) return;
        if (array_is_list($v)) { foreach (array_slice($v, 0, 3) as $x) self::numericLeaves($x, $prefix . '[]', $seen, $depth + 1); return; }
        foreach ($v as $k => $x) {
            $name = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            if (is_numeric($k)) { $seen[$prefix] = true; return; }          // Zeit-Tabelle {offset: wert}
            if (is_int($x) || is_float($x)) $seen[$name] = true;
            elseif (is_array($x)) self::numericLeaves($x, $name, $seen, $depth + 1);
        }
    }
}
