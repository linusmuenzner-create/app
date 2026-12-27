<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 4: Läufe analysieren (Garmin und Strava).
 * - Zusammenführen: gleicher Lauf aus beiden Quellen → eine Aktivität (Garmin hat Vorrang, Strava-Daten bleiben verknüpft).
 * - Pro Lauf: Splits, Höhenprofil, GAP (Minetti), Entkopplung, Effizienzfaktor, Puls- und Tempozonen, Kadenz, Schrittlänge, Temperatur, Vergleich.
 * - Über die Zeit: Puls bei festem Tempo, Tempo bei festem Puls, EF-Trend, Wochenkilometer, Verteilung, VO2max, Prognosen, Wochenrampe.
 * Alles deterministisch, ohne KI. Fehlt ein Messwert, steht „nicht geliefert“ da.
 */
final class Laeufe
{
    public const VERSION = 4;          // Rechenweg-Version: höher = Kennzahlen neu berechnen

    // ================================================================== Zusammenführen
    /** Strava-Läufe, die zeitlich mit einem Garmin-Training übereinstimmen, zusammenführen (Garmin bleibt) */
    public static function autoMerge(string $sinceDay): int
    {
        if (!Workouts::available()) return 0;
        $dec = Workouts::pairDecisions();
        $n = 0;
        $rows = Workouts::apply(Db::all('SELECT * FROM d3_workouts WHERE start_at >= ? ORDER BY start_at', [$sinceDay . ' 00:00:00']));
        $strava = array_filter($rows, fn($w) => $w['source'] === 'strava' && $w['merged_into'] === null && !$w['hidden']);
        $others = array_values(array_filter($rows, fn($w) => $w['source'] !== 'strava' && $w['merged_into'] === null && !$w['hidden']));
        foreach ($strava as $s) {
            foreach ($others as $g) {
                if (abs(strtotime($g['start_at']) - strtotime($s['start_at'])) > 3 * 3600) continue;
                $k = min((int)$s['id'], (int)$g['id']) . '-' . max((int)$s['id'], (int)$g['id']);
                if (array_key_exists($k, $dec)) continue;  // du hast schon entschieden
                if (!self::sameActivity($g, $s)) continue;
                Workouts::decidePair((int)$g['id'], (int)$s['id'], true, (int)$g['id']);
                $n++;
                break;
            }
        }
        return $n;
    }

    /** Gleiche Aktivität? Start und Dauer überlappen (≥ 60 % der kürzeren), Distanz ähnlich (± 15 %, falls beide vorhanden) */
    public static function sameActivity(array $a, array $b): bool
    {
        $s = max(strtotime($a['start_at']), strtotime($b['start_at']));
        $e = min(strtotime($a['end_at']), strtotime($b['end_at']));
        $shorter = max(60, min(strtotime($a['end_at']) - strtotime($a['start_at']), strtotime($b['end_at']) - strtotime($b['start_at'])));
        if ($e - $s < 0.6 * $shorter) return false;
        $da = (float)($a['distance_km'] ?? 0); $db = (float)($b['distance_km'] ?? 0);
        if ($da > 0 && $db > 0 && abs($da - $db) / max($da, $db) > 0.15) return false;
        return true;
    }

    /** Quellen eines (zusammengeführten) Laufs */
    public static function sources(int $id): array
    {
        $w = Db::one('SELECT id, source FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) return [];
        $out = [['id' => (int)$w['id'], 'source' => $w['source'], 'label' => Workouts::sourceLabel((string)$w['source']), 'main' => true]];
        foreach (Db::all('SELECT w.id, w.source FROM d3_workout_overrides o JOIN d3_workouts w ON w.id = o.workout_id WHERE o.merged_into = ?', [$id]) as $m)
            $out[] = ['id' => (int)$m['id'], 'source' => $m['source'], 'label' => Workouts::sourceLabel((string)$m['source']), 'main' => false];
        return $out;
    }

    // ================================================================== Sekundenwerte
    public static function storeSamples(int $workoutId, array $rows): int
    {
        Db::run('DELETE FROM d3_activity_samples WHERE workout_id = ?', [$workoutId]);
        $seen = [];
        foreach ($rows as $r) $seen[(int)$r['t']] = [$workoutId, (int)$r['t'], $r['hr'] ?? null, $r['speed'] ?? null, $r['dist'] ?? null, $r['elev'] ?? null, $r['cad'] ?? null, $r['power'] ?? null, $r['temp'] ?? null, $r['lat'] ?? null, $r['lon'] ?? null];
        foreach (array_chunk(array_values($seen), 500) as $chunk) {
            $args = [];
            foreach ($chunk as $r) array_push($args, ...$r);
            Db::run('INSERT INTO d3_activity_samples (workout_id, t, hr, speed, dist, elev, cad, power, temp, lat, lon) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?)')), $args);
        }
        Db::run('DELETE FROM d3_run_metrics WHERE workout_id = ?', [$workoutId]);
        return count($seen);
    }

    /** Zeitreihe eines Laufs: zuerst eigene Sekundenwerte (FIT/Strava), dann die von verknüpften Quellen, dann Garmins Verlauf */
    public static function samples(int $id): array
    {
        $ids = array_column(self::sources($id), 'id') ?: [$id];
        foreach ($ids as $wid) {
            $rows = Db::all('SELECT t, hr, speed, dist, elev, cad, temp FROM d3_activity_samples WHERE workout_id = ? ORDER BY t', [$wid]);
            if (count($rows) >= 10) return ['rows' => array_map(fn($r) => array_map(fn($v) => $v === null ? null : (float)$v, $r), $rows), 'source' => Workouts::sourceLabel((string)Db::value('SELECT source FROM d3_workouts WHERE id = ?', [$wid]))];
        }
        foreach ($ids as $wid) {
            $det = json_decode((string)Db::value('SELECT details_json FROM d3_workouts WHERE id = ?', [$wid]), true) ?: [];
            $s = $det['series'] ?? null;
            if (!$s || count($s['t'] ?? []) < 10) continue;
            $rows = [];
            foreach ($s['t'] as $i => $t) $rows[] = ['t' => (float)$t, 'hr' => $s['hr'][$i] ?? null, 'speed' => $s['speed'][$i] ?? null, 'dist' => $s['dist'][$i] ?? null, 'elev' => $s['elev'][$i] ?? null, 'cad' => $s['cad'][$i] ?? null, 'temp' => null];
            return ['rows' => $rows, 'source' => 'Garmin-Verlauf (gröber)'];
        }
        return ['rows' => [], 'source' => null];
    }

    // ================================================================== Rechenbausteine
    /** Minetti (2002): Energiekosten des Laufens bei Steigung i (Anteil), J/kg/m. Flach = 3,6. */
    public static function minetti(float $i): float
    {
        $i = max(-0.3, min(0.3, $i));
        return 155.4 * $i ** 5 - 30.4 * $i ** 4 - 43.3 * $i ** 3 + 46.3 * $i ** 2 + 19.5 * $i + 3.6;
    }

    /** Faktor fürs steigungsbereinigte Tempo (GAP): Geschwindigkeit × Faktor = gleichwertige Geschwindigkeit in der Ebene */
    public static function gapFactor(float $grade): float
    {
        return self::minetti($grade) / 3.6;
    }

    public static function paceStr(?float $secPerKm): ?string
    {
        if ($secPerKm === null || $secPerKm <= 0 || $secPerKm > 3600) return null;
        $s = (int)round($secPerKm);
        return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Zeitreihe bereinigen und ergänzen: Ausreißer weg, Distanz aus Tempo falls nötig, Steigung über ~ 50 m geglättet.
     * @return array<int,array{t:float,dt:float,hr:?float,speed:?float,dist:float,elev:?float,cad:?float,temp:?float,grade:float,gap:?float}>
     */
    public static function prepare(array $rows): array
    {
        usort($rows, fn($a, $b) => $a['t'] <=> $b['t']);
        $out = []; $dist = 0.0; $prevT = null;
        foreach ($rows as $r) {
            $t = (float)$r['t'];
            $dt = $prevT === null ? 0.0 : min(30.0, max(0.0, $t - $prevT));
            $prevT = $t;
            $hr = $r['hr'] !== null && $r['hr'] >= 40 && $r['hr'] <= 230 ? (float)$r['hr'] : null;
            $sp = $r['speed'] !== null && $r['speed'] >= 0 && $r['speed'] <= 8 ? (float)$r['speed'] : null;
            if ($r['dist'] !== null && (float)$r['dist'] >= $dist) $dist = (float)$r['dist'];
            elseif ($sp !== null) $dist += $sp * $dt;
            if ($sp === null && $out && $dt > 0) { $d = $dist - end($out)['dist']; $sp = $d >= 0 && $d / $dt <= 8 ? $d / $dt : null; }
            $cad = $r['cad'] !== null && $r['cad'] > 0 ? (float)$r['cad'] : null;
            if ($cad !== null && $cad < 120) $cad *= 2;  // Strava/manche Geräte: Schritte je Bein
            $out[] = ['t' => $t, 'dt' => $dt, 'hr' => $hr, 'speed' => $sp, 'dist' => $dist, 'elev' => $r['elev'] !== null ? (float)$r['elev'] : null, 'cad' => $cad, 'temp' => $r['temp'] ?? null, 'grade' => 0.0, 'gap' => null];
        }
        // Steigung: Höhenänderung über ±25 m Strecke
        $n = count($out); $j0 = 0; $j1 = 0;
        for ($i = 0; $i < $n; $i++) {
            while ($j0 < $i && $out[$i]['dist'] - $out[$j0]['dist'] > 25) $j0++;
            if ($j1 < $i) $j1 = $i;
            while ($j1 < $n - 1 && $out[$j1]['dist'] - $out[$i]['dist'] < 25) $j1++;
            $dd = $out[$j1]['dist'] - $out[$j0]['dist'];
            if ($dd >= 20 && $out[$j1]['elev'] !== null && $out[$j0]['elev'] !== null) $out[$i]['grade'] = max(-0.3, min(0.3, ($out[$j1]['elev'] - $out[$j0]['elev']) / $dd));
            if ($out[$i]['speed'] !== null) $out[$i]['gap'] = $out[$i]['speed'] * self::gapFactor($out[$i]['grade']);
        }
        return $out;
    }

    /** Entkopplung (Pa:HR): EF erste gegen zweite Hälfte der Laufzeit. Positiv = Puls driftet nach oben. */
    public static function decoupling(array $p): ?array
    {
        $mov = array_values(array_filter($p, fn($x) => $x['speed'] !== null && $x['speed'] > 1.2 && $x['hr'] !== null && $x['dt'] > 0));
        $total = array_sum(array_column($mov, 'dt'));
        if ($total < 20 * 60) return null;
        $warm = $total >= 40 * 60 ? 600.0 : 0.0;   // 10 Minuten Einlaufen weglassen, wenn lang genug
        $acc = 0.0; $h = [[0, 0, 0], [0, 0, 0]];
        $rest = $total - $warm;
        foreach ($mov as $x) {
            $acc += $x['dt'];
            if ($acc <= $warm) continue;
            $k = ($acc - $warm) <= $rest / 2 ? 0 : 1;
            $h[$k][0] += ($x['gap'] ?? $x['speed']) * $x['dt']; $h[$k][1] += $x['hr'] * $x['dt']; $h[$k][2] += $x['dt'];
        }
        if ($h[0][2] < 300 || $h[1][2] < 300) return null;
        $ef1 = ($h[0][0] / $h[0][2]) / ($h[0][1] / $h[0][2]); $ef2 = ($h[1][0] / $h[1][2]) / ($h[1][1] / $h[1][2]);
        $pct = round(($ef1 - $ef2) / $ef1 * 100, 1);
        $speeds = array_map(fn($x) => $x['gap'] ?? $x['speed'], $mov);
        $cv = Kern::mad($speeds) / max(0.1, Kern::median($speeds));
        $steady = $cv <= 0.12;
        return ['pct' => $pct, 'ef1' => round($ef1 * 60, 3), 'ef2' => round($ef2 * 60, 3), 'steady' => $steady, 'warmup_skipped' => $warm > 0,
            'rating' => $pct < 5 ? 'gut' : ($pct <= 8 ? 'mittel' : 'deutlich'),
            'text' => ($steady ? '' : 'Der Lauf war nicht gleichmäßig, die Entkopplung ist nur eingeschränkt aussagekräftig. ')
                . ($pct < 5 ? 'Puls und Tempo bleiben gut gekoppelt (unter 5 %): Die Grundlagenausdauer trägt diese Dauer.'
                : ($pct <= 8 ? 'Leichte Drift (5 bis 8 %): Die Dauer liegt an der Grenze deiner aktuellen Grundlage.' : 'Deutliche Drift (über 8 %): Puls steigt bei gleichem Tempo spürbar, z. B. durch Wärme, Müdigkeit, zu wenig Trinken oder zu schnellen Beginn.'))];
    }

    /**
     * Schnellste Abschnitte über 1, 5 und 10 km innerhalb eines Laufs (Sekunden), aus der Zeitreihe.
     * Zwei-Zeiger-Verfahren über die Distanz; nur wenn der Lauf lang genug ist. Ohne Zeitreihe: leer (nichts geschätzt).
     */
    public static function bestEfforts(array $p): array
    {
        $out = [];
        $n = count($p);
        if ($n < 10) return $out;
        foreach ([1000 => '1k', 5000 => '5k', 10000 => '10k'] as $m => $key) {
            if (end($p)['dist'] < $m) continue;
            $best = null; $j = 0;
            for ($i = 0; $i < $n; $i++) {
                while ($j < $n && $p[$j]['dist'] - $p[$i]['dist'] < $m) $j++;
                if ($j >= $n) break;
                $d = $p[$j]['dist'] - $p[$i]['dist'];
                $sec = ($p[$j]['t'] - $p[$i]['t']) * $m / max(1.0, $d);
                if ($sec > 0 && ($best === null || $sec < $best)) $best = $sec;
            }
            if ($best !== null && $best >= $m / 8) $out[$key] = (int)round($best);   // schneller als 8 m/s = Messfehler
        }
        return $out;
    }

    /** Kilometer-Splits aus der Zeitreihe */
    public static function splits(array $p): array
    {
        $out = []; $k = 1; $startT = $p[0]['t'] ?? 0; $startElev = $p[0]['elev'] ?? null; $acc = ['hr' => [], 'cad' => [], 'gap' => [0.0, 0.0]];
        $last = end($p);
        foreach ($p as $x) {
            if ($x['hr'] !== null) $acc['hr'][] = $x['hr'];
            if ($x['cad'] !== null) $acc['cad'][] = $x['cad'];
            if ($x['gap'] !== null && $x['dt'] > 0) { $acc['gap'][0] += $x['gap'] * $x['dt']; $acc['gap'][1] += $x['dt']; }
            $isEnd = $x === $last;
            if ($x['dist'] >= $k * 1000 || ($isEnd && $x['dist'] - ($k - 1) * 1000 >= 200)) {
                $km = $isEnd && $x['dist'] < $k * 1000 ? ($x['dist'] - ($k - 1) * 1000) / 1000 : 1.0;
                $sec = $x['t'] - $startT;
                $gapPace = $acc['gap'][1] > 0 ? 1000 / ($acc['gap'][0] / $acc['gap'][1]) : null;
                $out[] = ['km' => $k, 'len' => round($km, 2), 'sec' => (int)round($sec), 'pace_s' => (int)round($sec / $km), 'pace' => self::paceStr($sec / $km),
                    'gap_s' => $gapPace ? (int)round($gapPace) : null, 'gap' => self::paceStr($gapPace), 'hr' => $acc['hr'] ? (int)round(array_sum($acc['hr']) / count($acc['hr'])) : null,
                    'cad' => $acc['cad'] ? (int)round(array_sum($acc['cad']) / count($acc['cad'])) : null, 'elev' => $startElev !== null && $x['elev'] !== null ? (int)round($x['elev'] - $startElev) : null];
                $k++; $startT = $x['t']; $startElev = $x['elev']; $acc = ['hr' => [], 'cad' => [], 'gap' => [0.0, 0.0]];
            }
        }
        return $out;
    }

    /** Zeit je Pulszone und Tempozone (Sekunden) mit den aktuellen Zonen */
    public static function zoneTimes(array $p, array $zones): array
    {
        $hr = array_fill(0, 5, 0); $pace = array_fill(0, 5, 0);
        foreach ($p as $x) {
            if ($x['dt'] <= 0) continue;
            if ($x['hr'] !== null && ($zones['hr'] ?? null)) { $z = self::zoneIdx($x['hr'], array_column($zones['hr'], 'from')); if ($z >= 0) $hr[$z] += $x['dt']; }
            $v = $x['gap'] ?? $x['speed'];
            if ($v !== null && $v > 1.2 && ($zones['pace'] ?? null)) {
                $ps = 1000 / $v; $z = 0;
                foreach ($zones['pace'] as $i => $pz) if ($ps <= $pz['slow_s']) $z = $i;
                $pace[$z] += $x['dt'];
            }
        }
        return ['hr' => array_map('intval', $hr), 'pace' => array_map('intval', $pace)];
    }

    public static function zoneIdx(float $v, array $from): int
    {
        $z = -1;
        foreach ($from as $i => $b) if ($v >= $b) $z = $i;
        return $z;
    }

    // ================================================================== Pro Lauf
    /** Läufe im Zeitraum (zusammengeführt, deine Änderungen gelten) */
    public static function runs(string $fromDay, string $toDay): array
    {
        $rows = Aggregator::dedupedWorkouts($fromDay . ' 00:00:00', Kern::addDays($toDay, 1) . ' 00:00:00');
        return array_values(array_filter($rows, fn($w) => Aggregator::isRun($w)));
    }

    /** Kennzahlen eines Laufs (zwischengespeichert in d3_run_metrics) */
    public static function metrics(array $w, bool $force = false): array
    {
        $id = (int)$w['id'];
        if (!$force && Aggregator::hasTable('d3_run_metrics')) {
            $c = Db::one('SELECT json, version FROM d3_run_metrics WHERE workout_id = ?', [$id]);
            if ($c && (int)$c['version'] === self::VERSION) return json_decode((string)$c['json'], true) ?: [];
        }
        $m = self::compute($w);
        unset($m['series'], $m['splits']);
        if (Aggregator::hasTable('d3_run_metrics'))
            Db::run('INSERT INTO d3_run_metrics (workout_id, day, version, json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE day = VALUES(day), version = VALUES(version), json = VALUES(json)',
                [$id, substr((string)$w['start_at'], 0, 10), self::VERSION, json_encode($m, JSON_UNESCAPED_UNICODE)]);
        return $m;
    }

    /** Volle Analyse eines Laufs */
    public static function compute(array $w, ?array $samples = null, ?array $zones = null): array
    {
        $det = is_array($w['details_json'] ?? null) ? $w['details_json'] : (json_decode((string)($w['details_json'] ?? ''), true) ?: []);
        $sm = $samples !== null ? ['rows' => $samples, 'source' => 'Test'] : self::samples((int)$w['id']);
        $zones ??= Zonen::current();
        $p = self::prepare($sm['rows']);
        $km = (float)($w['distance_km'] ?? 0);
        $min = (float)($w['duration_min'] ?? 0);
        $out = ['id' => (int)$w['id'], 'day' => substr((string)$w['start_at'], 0, 10), 'start' => $w['start_at'], 'title' => $w['activity'], 'km' => round($km, 2), 'min' => round($min, 1),
            'source' => Workouts::sourceLabel((string)$w['source']), 'samples_source' => $sm['source'], 'has_samples' => count($p) >= 10];
        $nd = 'nicht geliefert';
        if (count($p) >= 10) {
            $mov = array_filter($p, fn($x) => $x['speed'] !== null && $x['speed'] > 1.2 && $x['dt'] > 0);
            $movT = array_sum(array_column($mov, 'dt'));
            $distM = end($p)['dist'];
            if ($km <= 0 && $distM > 0) $out['km'] = $km = round($distM / 1000, 2);
            $gapV = $movT > 0 ? array_sum(array_map(fn($x) => ($x['gap'] ?? $x['speed']) * $x['dt'], $mov)) / $movT : null;
            $hrM = array_filter($mov, fn($x) => $x['hr'] !== null);
            $hrT = array_sum(array_column($hrM, 'dt'));
            $avgHr = $hrT > 0 ? array_sum(array_map(fn($x) => $x['hr'] * $x['dt'], $hrM)) / $hrT : null;
            $spV = $movT > 0 ? array_sum(array_map(fn($x) => $x['speed'] * $x['dt'], $mov)) / $movT : null;
            $elevs = array_values(array_filter(array_column($p, 'elev'), fn($v) => $v !== null));
            [$up, $down] = self::elevGain($elevs);
            $cads = array_values(array_filter(array_map(fn($x) => $x['speed'] !== null && $x['speed'] > 1.2 ? $x['cad'] : null, $p), fn($v) => $v !== null));
            $temps = array_values(array_filter(array_column($p, 'temp'), fn($v) => $v !== null));
            $cad = $cads ? Kern::median($cads) : null;
            $out += [
                'moving_min' => round($movT / 60, 1),
                'pace_s' => $spV ? (int)round(1000 / $spV) : null, 'gap_s' => $gapV ? (int)round(1000 / $gapV) : null,
                'avg_hr' => $avgHr ? (int)round($avgHr) : null, 'max_hr' => ($h = array_filter(array_column($p, 'hr'))) ? (int)max($h) : null,
                'ef' => $gapV && $avgHr ? round($gapV * 60 / $avgHr, 3) : null,
                'elev_up' => $elevs ? (int)round($up) : null, 'elev_down' => $elevs ? (int)round($down) : null,
                'cadence' => $cad ? (int)round($cad) : null, 'stride_cm' => $cad && $spV ? (int)round($spV * 60 / $cad * 100) : null,
                'temp' => $temps ? round(Kern::median($temps), 1) : (isset($det['strava']['avg_temp']) ? (float)$det['strava']['avg_temp'] : null),
                'decoupling' => self::decoupling($p),
                'zones' => self::zoneTimes($p, $zones),
                'splits' => self::splits($p),
                'series' => self::series($p),
                'best' => self::bestEfforts($p),
            ];
        } else {
            $out += ['moving_min' => null, 'pace_s' => $km > 0 ? (int)round($min * 60 / $km) : null, 'gap_s' => null, 'avg_hr' => $w['avg_hr'] !== null ? (int)round((float)$w['avg_hr']) : null,
                'max_hr' => $det['max_hr'] ?? null, 'ef' => $km > 0 && $w['avg_hr'] ? round($km * 1000 / max(1, $min) / (float)$w['avg_hr'], 3) : null, 'elev_up' => $det['elev_m'] ?? null, 'elev_down' => $det['elev_loss_m'] ?? null,
                'cadence' => $det['cadence'] ?? null, 'stride_cm' => $det['stride_cm'] ?? null, 'temp' => $det['strava']['avg_temp'] ?? null, 'decoupling' => null, 'zones' => null,
                'splits' => array_map(fn($s) => ['km' => $s['km'] ?? null, 'pace_s' => $s['pace_s'] ?? null, 'pace' => self::paceStr($s['pace_s'] ?? null), 'hr' => $s['hr'] ?? null], (array)($det['splits'] ?? [])), 'series' => null, 'best' => []];
        }
        $out['pace'] = self::paceStr($out['pace_s']); $out['gap'] = self::paceStr($out['gap_s']);
        $out['te_aerobic'] = $det['te_aerobic'] ?? null; $out['te_anaerobic'] = $det['te_anaerobic'] ?? null; $out['recovery_h'] = $det['recovery_h'] ?? null;
        $out['missing'] = array_keys(array_filter(['Puls' => $out['avg_hr'] === null, 'Höhe' => $out['elev_up'] === null, 'Kadenz' => $out['cadence'] === null, 'Temperatur' => $out['temp'] === null,
            'Sekundenwerte' => !$out['has_samples'], 'Trainingseffekt' => $out['te_aerobic'] === null]));
        $out['missing_text'] = $out['missing'] ? implode(', ', $out['missing']) . ': ' . $nd : '';
        return $out;
    }

    private static function elevGain(array $e): array
    {
        if (count($e) < 2) return [0.0, 0.0];
        $up = 0.0; $down = 0.0; $ref = $e[0];
        foreach ($e as $v) {   // 3-m-Schwelle gegen Messrauschen
            if ($v - $ref >= 3) { $up += $v - $ref; $ref = $v; }
            elseif ($ref - $v >= 3) { $down += $ref - $v; $ref = $v; }
        }
        return [$up, $down];
    }

    /** Verlauf für die Diagramme (höchstens 300 Punkte): Zeit, Puls, Tempo, GAP, Höhe */
    private static function series(array $p): array
    {
        $step = max(1, (int)ceil(count($p) / 300));
        $s = ['t' => [], 'hr' => [], 'pace' => [], 'gap' => [], 'elev' => [], 'dist' => []];
        for ($i = 0; $i < count($p); $i += $step) {
            $win = array_slice($p, $i, $step);
            $sp = array_filter(array_column($win, 'speed'), fn($v) => $v !== null && $v > 1.2);
            $gp = array_filter(array_column($win, 'gap'), fn($v) => $v !== null && $v > 1.2);
            $hr = array_filter(array_column($win, 'hr'));
            $s['t'][] = (int)$p[$i]['t'];
            $s['hr'][] = $hr ? (int)round(array_sum($hr) / count($hr)) : null;
            $s['pace'][] = $sp ? (int)round(1000 / (array_sum($sp) / count($sp))) : null;
            $s['gap'][] = $gp ? (int)round(1000 / (array_sum($gp) / count($gp))) : null;
            $s['elev'][] = $p[$i]['elev'] !== null ? round($p[$i]['elev'], 1) : null;
            $s['dist'][] = round($p[$i]['dist'] / 1000, 2);
        }
        return $s;
    }

    /** Detailseite eines Laufs: Analyse, Quellen, Vergleich mit ähnlichen Läufen */
    public static function detail(int $id): array
    {
        $w = Workouts::get($id);
        if (!$w) throw new InvalidArgumentException('Lauf nicht gefunden');
        $a = self::compute($w);
        $a['sources'] = self::sources($id);
        $strava = Db::one('SELECT strava_id FROM d3_strava_activities WHERE workout_id IN (' . implode(',', array_map('intval', array_column($a['sources'], 'id') ?: [$id])) . ') LIMIT 1');
        $a['strava_id'] = $strava['strava_id'] ?? null;
        $a['similar'] = self::similar($w, $a);
        $a['zones_used'] = Zonen::current();
        return $a;
    }

    /** Vergleich mit ähnlichen Läufen (Distanz ± 25 %, 120 Tage davor) */
    public static function similar(array $w, array $a): array
    {
        $day = substr((string)$w['start_at'], 0, 10);
        $km = (float)$a['km'];
        if ($km <= 0) return ['n' => 0, 'text' => 'Keine Distanz, kein Vergleich möglich.'];
        $rows = array_filter(self::runs(Kern::addDays($day, -120), Kern::addDays($day, -1)), fn($r) => abs((float)$r['distance_km'] - $km) <= 0.25 * $km);
        $ms = array_map(fn($r) => self::metrics($r), array_values($rows));
        if (count($ms) < 2) return ['n' => count($ms), 'text' => 'Zu wenige ähnliche Läufe (mindestens 2 nötig).'];
        $med = fn($k) => ($v = array_values(array_filter(array_column($ms, $k), fn($x) => $x !== null))) ? Kern::median($v) : null;
        $p = $med('gap_s') ?? $med('pace_s'); $hr = $med('avg_hr'); $ef = $med('ef');
        $parts = [];
        $myP = $a['gap_s'] ?? $a['pace_s'];
        if ($p && $myP) $parts[] = 'Tempo ' . ($myP < $p ? (int)round($p - $myP) . ' s/km schneller' : (int)round($myP - $p) . ' s/km langsamer');
        if ($hr && $a['avg_hr']) $parts[] = 'Puls ' . ($a['avg_hr'] <= $hr ? (int)round($hr - $a['avg_hr']) . ' niedriger' : (int)round($a['avg_hr'] - $hr) . ' höher');
        if ($ef && $a['ef']) $parts[] = 'Effizienz ' . ($a['ef'] >= $ef ? '+' : '') . round(($a['ef'] - $ef) / $ef * 100, 1) . ' %';
        return ['n' => count($ms), 'pace' => self::paceStr($p), 'hr' => $hr ? (int)round($hr) : null, 'ef' => $ef ? round($ef, 3) : null,
            'text' => 'Gegenüber ' . count($ms) . ' ähnlichen Läufen (Median): ' . ($parts ? implode(', ', $parts) : 'kein vergleichbarer Wert') . '.'];
    }

    // ================================================================== Über die Zeit
    /**
     * Trends über die letzten $days Tage.
     * @param array|null $given Test: [ ['day','km','min','pace_s','gap_s','avg_hr','ef','zones','temp','samples'=>rows] ]
     */
    public static function trends(string $to, int $days = 180, ?float $fixPace = null, ?int $fixHr = null, ?array $given = null): array
    {
        $from = Kern::addDays($to, -$days + 1);
        $zones = Zonen::current();
        $fixPace ??= (float)(Settings::get('run_fix_pace_s', 330));
        $fixHr ??= (int)(Settings::get('run_fix_hr', 0)) ?: (int)round(($zones['hr'][1]['from'] ?? 135) + 5);
        if ($given === null) {
            $list = [];
            foreach (self::runs($from, $to) as $w) {
                $m = self::metrics($w);
                $m['fix'] = self::fixedPoints((int)$w['id'], $fixPace, $fixHr);
                $list[] = $m;
            }
        } else {
            $list = [];
            foreach ($given as $g) { $p = isset($g['samples']) ? self::prepare($g['samples']) : []; $g['fix'] = $p ? self::fixedFrom($p, $fixPace, $fixHr) : ($g['fix'] ?? null); $list[] = $g; }
        }
        usort($list, fn($a, $b) => strcmp($a['day'], $b['day']));
        $pt = fn($k) => array_values(array_filter(array_map(fn($m) => isset($m[$k]) && $m[$k] !== null ? ['day' => $m['day'], 'v' => $m[$k]] : null, $list)));
        $hrAtPace = array_values(array_filter(array_map(fn($m) => ($m['fix']['hr_at_pace'] ?? null) !== null ? ['day' => $m['day'], 'v' => $m['fix']['hr_at_pace']] : null, $list)));
        $paceAtHr = array_values(array_filter(array_map(fn($m) => ($m['fix']['pace_at_hr'] ?? null) !== null ? ['day' => $m['day'], 'v' => $m['fix']['pace_at_hr']] : null, $list)));
        $ef = $pt('ef');

        // Wochenkilometer und Rampe
        $weeks = [];
        foreach ($list as $m) { $wk = date('o-\WW', strtotime($m['day'])); $weeks[$wk] = ($weeks[$wk] ?? 0) + (float)$m['km']; }
        $wkList = [];
        for ($d = date('Y-m-d', strtotime('monday this week', strtotime($from))); $d <= $to; $d = Kern::addDays($d, 7)) { $wk = date('o-\WW', strtotime($d)); $wkList[] = ['week' => $wk, 'from' => $d, 'km' => round($weeks[$wk] ?? 0, 1)]; }
        $ramp = self::ramp($wkList, $to);

        // Verteilung über Pulszonen (Minuten)
        $zt = array_fill(0, 5, 0);
        foreach ($list as $m) if ($m['zones']['hr'] ?? null) foreach ($m['zones']['hr'] as $i => $s) $zt[$i] += $s;
        $dist = self::distribution($zt);

        // Temperatur als Einflussgröße
        $tp = array_values(array_filter($list, fn($m) => ($m['temp'] ?? null) !== null && ($m['ef'] ?? null) !== null));
        $temp = null;
        if (count($tp) >= 21) {
            $r = Kern::test(array_combine(array_map(fn($m, $i) => $m['day'] . '#' . $i, $tp, array_keys($tp)), array_map(fn($m) => [(float)$m['temp'], (float)$m['ef']], $tp)));
            $temp = ['n' => count($tp), 'rho' => $r['rho'], 'p' => $r['p'], 'text' => $r['p'] < 0.05 && abs((float)$r['rho']) >= 0.3
                ? 'Bei höherer Temperatur ist deine Effizienz ' . ($r['rho'] < 0 ? 'niedriger' : 'höher') . ' (ρ ' . number_format((float)$r['rho'], 2, ',', '') . ', ' . count($tp) . ' Läufe). Warme Läufe also nicht mit kühlen gleichsetzen.'
                : 'Kein klarer Einfluss der Temperatur auf deine Effizienz (' . count($tp) . ' Läufe).'];
        } else $temp = ['n' => count($tp), 'text' => 'Zu wenige Läufe mit Temperatur (' . count($tp) . ' von mindestens 21).'];

        // VO2max und Prognosen
        $vo2 = []; $garminRace = [];
        if ($given === null) {
            $ser = Aggregator::series($from, $to, ['vo2max', 'race_5k', 'race_10k', 'race_hm']);
            foreach ($ser['vo2max'] ?? [] as $d => $v) $vo2[] = ['day' => $d, 'v' => $v];
            foreach (['race_5k' => 5.0, 'race_10k' => 10.0, 'race_hm' => 21.0975] as $k => $dkm) if (!empty($ser[$k])) $garminRace[$dkm] = (int)end($ser[$k]);
        }
        $pred = self::predictions($list, $to, $garminRace);

        return [
            'from' => $from, 'to' => $to, 'n' => count($list),
            'runs' => array_map(fn($m) => array_intersect_key($m, array_flip(['id', 'day', 'title', 'km', 'min', 'pace', 'gap', 'avg_hr', 'ef', 'decoupling', 'temp', 'source'])), array_reverse($list)),
            'fix_pace' => ['pace_s' => (int)$fixPace, 'pace' => self::paceStr($fixPace), 'points' => $hrAtPace, 'trend' => self::trend($hrAtPace, 'down'),
                'how' => 'Je Lauf der mittlere Puls in allen Minuten-Abschnitten, in denen dein steigungsbereinigtes Tempo höchstens 10 s/km von ' . self::paceStr($fixPace) . ' abweicht (mindestens 3 Minuten).'],
            'fix_hr' => ['hr' => $fixHr, 'points' => $paceAtHr, 'trend' => self::trend($paceAtHr, 'down'),
                'how' => 'Je Lauf das mittlere steigungsbereinigte Tempo in allen Minuten-Abschnitten mit Puls ' . ($fixHr - 3) . ' bis ' . ($fixHr + 3) . ' (mindestens 3 Minuten).'],
            'ef' => ['points' => $ef, 'trend' => self::trend($ef, 'up'), 'how' => 'Effizienzfaktor = steigungsbereinigte Geschwindigkeit (m/min) geteilt durch den mittleren Puls. Steigt er, läufst du bei gleichem Puls schneller.'],
            'weeks' => $wkList, 'ramp' => $ramp, 'distribution' => $dist, 'temperature' => $temp, 'vo2max' => $vo2, 'predictions' => $pred,
        ];
    }

    /** Puls bei festem Tempo und Tempo bei festem Puls aus Minuten-Abschnitten */
    public static function fixedPoints(int $id, float $pace, int $hr): ?array
    {
        $s = self::samples($id);
        return $s['rows'] ? self::fixedFrom(self::prepare($s['rows']), $pace, $hr) : null;
    }

    public static function fixedFrom(array $p, float $pace, int $hr): array
    {
        $bins = [];
        foreach ($p as $x) { if ($x['dt'] <= 0) continue; $b = (int)floor($x['t'] / 60); $bins[$b][] = $x; }
        $hp = []; $ph = [];
        foreach ($bins as $b => $xs) {
            if ($b < 5) continue;   // Einlaufen
            $v = array_filter(array_map(fn($x) => $x['gap'] ?? $x['speed'], $xs), fn($v) => $v !== null && $v > 1.2);
            $h = array_filter(array_column($xs, 'hr'));
            if (count($v) < count($xs) * 0.7 || !$h) continue;
            $ps = 1000 / (array_sum($v) / count($v)); $hm = array_sum($h) / count($h);
            if (abs($ps - $pace) <= 10) $hp[] = $hm;
            if (abs($hm - $hr) <= 3) $ph[] = $ps;
        }
        return ['hr_at_pace' => count($hp) >= 3 ? (int)round(Kern::median($hp)) : null, 'pace_at_hr' => count($ph) >= 3 ? (int)round(Kern::median($ph)) : null, 'n_pace' => count($hp), 'n_hr' => count($ph)];
    }

    /** Trend: Veränderung zwischen erstem und letztem Drittel (Median), in Prozent; „besser“ nach Richtung */
    public static function trend(array $pts, string $better): ?array
    {
        if (count($pts) < 6) return null;
        $n = intdiv(count($pts), 3);
        $a = Kern::median(array_column(array_slice($pts, 0, $n), 'v')); $b = Kern::median(array_column(array_slice($pts, -$n), 'v'));
        if (!$a) return null;
        $pct = round(($b - $a) / $a * 100, 1);
        $good = $better === 'up' ? $pct > 1 : $pct < -1;
        $bad = $better === 'up' ? $pct < -1 : $pct > 1;
        return ['pct' => $pct, 'from' => $a, 'to' => $b, 'verdict' => $good ? 'besser' : ($bad ? 'schlechter' : 'gleich'), 'n' => count($pts)];
    }

    /** Wochenrampe: aktuelle (letzte volle) Woche gegen den Schnitt der 4 Wochen davor */
    public static function ramp(array $weeks, string $to): array
    {
        $full = array_values(array_filter($weeks, fn($w) => Kern::addDays($w['from'], 6) <= $to));
        if (count($full) < 5) return ['level' => null, 'text' => 'Zu wenige Wochen für die Rampe (mindestens 5 volle Wochen).'];
        $cur = end($full)['km'];
        $prev = array_slice($full, -5, 4);
        $avg = array_sum(array_column($prev, 'km')) / 4;
        if ($avg < 3) return ['level' => 'ok', 'cur' => $cur, 'avg' => round($avg, 1), 'pct' => null, 'text' => 'Sehr geringer Umfang davor, Rampe nicht bewertet. Langsam steigern (etwa 10 % pro Woche).'];
        $pct = round(($cur - $avg) / $avg * 100);
        $f = fn($x) => number_format((float)$x, 1, ',', '');
        $lv = $pct > 30 ? 'bad' : ($pct > 15 ? 'warn' : 'ok');
        return ['level' => $lv, 'cur' => $cur, 'avg' => round($avg, 1), 'pct' => $pct,
            'text' => match ($lv) { 'bad' => 'Letzte Woche ' . $f($cur) . " km, das sind $pct % mehr als dein Schnitt der 4 Wochen davor (" . $f($avg) . ' km). Sprünge über 30 % erhöhen das Verletzungsrisiko. Diese Woche eher halten.',
                'warn' => 'Letzte Woche ' . $f($cur) . " km, $pct % über deinem Schnitt (" . $f($avg) . ' km). Noch vertretbar, aber nicht weiter steigern.',
                default => 'Letzte Woche ' . $f($cur) . ' km bei einem Schnitt von ' . $f($avg) . ' km. ' . ($pct < -30 ? 'Deutlich weniger als sonst.' : 'Gleichmäßige Steigerung.') }];
    }

    /** Verteilung locker / mittel / hart und Typ (polarisiert, pyramidal, Schwelle) */
    public static function distribution(array $zoneSec): array
    {
        $t = array_sum($zoneSec);
        if ($t < 600) return ['pct' => null, 'type' => null, 'text' => 'Noch zu wenig Laufzeit mit Puls für eine Verteilung.'];
        $lo = ($zoneSec[0] + $zoneSec[1]) / $t * 100; $mid = $zoneSec[2] / $t * 100; $hi = ($zoneSec[3] + $zoneSec[4]) / $t * 100;
        $type = $lo > $mid && $hi > $mid ? 'polarisiert' : ($lo > $mid && $mid > $hi ? 'pyramidal' : ($mid >= $lo ? 'schwellenlastig' : 'gemischt'));
        $target = (int)Settings::get('run_easy_target', 80);
        $txt = $lo < $target - 10 ? sprintf('Nur %d %% locker (Ziel %d %%). ', round($lo), $target) . ($mid > 20 ? 'Zu viel mittlere Intensität: Lockere Läufe wirklich locker laufen, harte gezielt hart.' : 'Mehr lockere Minuten einplanen.')
            : ($hi < 3 && $t > 7200 ? 'Fast alles locker. Eine gezielte harte Einheit pro Woche setzt neue Reize.' : sprintf('%d %% locker, Ziel %d %%: passt.', round($lo), $target));
        return ['pct' => ['locker' => (int)round($lo), 'mittel' => (int)round($mid), 'hart' => (int)round($hi)], 'zones_min' => array_map(fn($s) => (int)round($s / 60), $zoneSec), 'type' => $type, 'target' => $target, 'text' => $txt];
    }

    /** Renn-Prognosen: Garmin falls geliefert, sonst eigene Schätzung (Riegel aus deiner besten Leistung der letzten 90 Tage) */
    public static function predictions(array $list, string $to, array $garmin = []): array
    {
        $best = null;
        foreach ($list as $m) {
            if ($m['day'] < Kern::addDays($to, -90) || (float)$m['km'] < 3 || empty($m['min'])) continue;
            $sec = (float)($m['moving_min'] ?? $m['min']) * 60;
            $five = $sec * (5 / (float)$m['km']) ** 1.06;
            if ($best === null || $five < $best['five']) $best = ['five' => $five, 'km' => (float)$m['km'], 'sec' => $sec, 'day' => $m['day']];
        }
        $out = [];
        foreach ([5.0 => '5 km', 10.0 => '10 km', 21.0975 => 'Halbmarathon'] as $dkm => $name) {
            $own = $best ? (int)round($best['sec'] * ($dkm / $best['km']) ** 1.06) : null;
            $out[] = ['name' => $name, 'km' => $dkm, 'garmin' => $garmin[(string)$dkm] ?? $garmin[$dkm] ?? null, 'own' => $own, 'own_text' => $own ? self::timeStr($own) : null, 'garmin_text' => isset($garmin[$dkm]) ? self::timeStr((int)$garmin[$dkm]) : 'nicht geliefert'];
        }
        return ['list' => $out, 'basis' => $best ? 'Riegel-Formel (t2 = t1 × (d2/d1)^1,06) aus deinem Lauf am ' . date('d.m.', strtotime($best['day'])) . ' (' . number_format($best['km'], 1, ',', '') . ' km). Gilt nur, wenn dieser Lauf eine echte Anstrengung war.' : 'Kein Lauf über 3 km in den letzten 90 Tagen.'];
    }

    public static function timeStr(int $s): string
    {
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}
