<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 5: Lauf-Zonen, die sich selbst anpassen.
 * Basiswerte: HFmax, LTHR (Laktatschwellenpuls), Schwellentempo, Ruhepuls.
 * - Schätzung deterministisch aus deinen Läufen (Belege je Wert), Garmin-Werte zum Vergleich.
 * - Übernahme nur stabil: zwei aufeinanderfolgende Schätzungen mit unterschiedlichen neuesten Läufen stimmen überein (± 1,5 %),
 *   Änderung höchstens 3 % und höchstens einmal pro Woche. Sonst Vorschlag mit „Übernehmen“.
 * - Änderungsprotokoll, manuelle Überschreibung (sperrt den Wert), Zurücksetzen.
 * Die App ändert in Garmin nichts.
 */
final class Zonen
{
    public const HR_NAMES = ['Regeneration', 'Grundlage', 'Tempo', 'Schwelle', 'VO2max'];
    /** Zonen in % der LTHR (Untergrenzen Z1..Z5) */
    public const LTHR_PCT = [0.0, 0.80, 0.90, 0.95, 1.00];
    /** Karvonen: % der Herzfrequenzreserve (Untergrenzen Z1..Z5) */
    public const HRR_PCT = [0.50, 0.60, 0.70, 0.80, 0.90];
    /** Tempozonen in % der Schwellengeschwindigkeit (Untergrenzen Z1..Z5) */
    public const PACE_PCT = [0.0, 0.78, 0.88, 0.95, 1.02];
    public const MAX_STEP = 0.03;
    public const CONFIRM_TOL = 0.015;
    public const FIELDS = ['hfmax' => 'HFmax', 'lthr' => 'Laktatschwellenpuls (LTHR)', 'tp' => 'Schwellentempo', 'rest' => 'Ruhepuls'];

    public static function birthYear(): int
    {
        return (int)(Settings::profile()['birth_year'] ?? 0) ?: 2007;
    }

    public static function ageBound(?string $day = null): array
    {
        $age = (int)substr($day ?? today(), 0, 4) - self::birthYear();
        return ['age' => $age, 'fox' => 220 - $age, 'tanaka' => (int)round(208 - 0.7 * $age)];
    }

    // ================================================================== Zonen berechnen
    /** Zonen aus Basiswerten */
    public static function build(array $b, string $model = 'lthr'): array
    {
        $hr = [];
        $hfmax = (int)($b['hfmax'] ?? 0); $lthr = (int)($b['lthr'] ?? 0); $rest = (int)($b['rest'] ?? 0);
        if ($model === 'karvonen' && $hfmax && $rest) {
            foreach (self::HRR_PCT as $i => $p) $hr[] = ['z' => $i + 1, 'name' => self::HR_NAMES[$i], 'from' => (int)round($rest + $p * ($hfmax - $rest))];
        } elseif ($lthr) {
            foreach (self::LTHR_PCT as $i => $p) $hr[] = ['z' => $i + 1, 'name' => self::HR_NAMES[$i], 'from' => $i === 0 ? (int)round($hfmax ? $hfmax * 0.5 : $lthr * 0.6) : (int)round($p * $lthr)];
            $model = 'lthr';
        } elseif ($hfmax) {
            foreach ([0.5, 0.6, 0.7, 0.8, 0.9] as $i => $p) $hr[] = ['z' => $i + 1, 'name' => self::HR_NAMES[$i], 'from' => (int)round($p * $hfmax)];
            $model = 'hfmax';
        }
        foreach ($hr as $i => &$z) { $z['to'] = isset($hr[$i + 1]) ? $hr[$i + 1]['from'] - 1 : ($hfmax ?: null); $z['range'] = $z['from'] . '–' . ($z['to'] ?? ''); }
        unset($z);
        $pace = [];
        if (!empty($b['tp'])) {
            $vt = 1000 / (float)$b['tp'];
            foreach (self::PACE_PCT as $i => $p) {
                $slow = $p > 0 ? (int)round(1000 / ($vt * $p)) : 9999;
                $fast = isset(self::PACE_PCT[$i + 1]) ? (int)round(1000 / ($vt * self::PACE_PCT[$i + 1])) : 0;
                $pace[] = ['z' => $i + 1, 'name' => self::HR_NAMES[$i], 'slow_s' => $slow, 'fast_s' => $fast,
                    'range' => $i === 0 ? 'langsamer als ' . Laeufe::paceStr($fast) : ($fast ? Laeufe::paceStr($fast) . '–' . Laeufe::paceStr($slow) : 'schneller als ' . Laeufe::paceStr($slow))];
            }
        }
        return ['hr' => $hr, 'pace' => $pace, 'model' => $model];
    }

    /** Aktuell gültige Zonen (übernommen, manuell oder vorläufig aus der Altersformel) */
    public static function current(): array
    {
        $st = self::state();
        $b = $st['basis'];
        $src = $b ? 'übernommen' : 'vorläufig';
        if (!$b) { $ab = self::ageBound(); $b = ['hfmax' => $ab['tanaka'], 'lthr' => null, 'tp' => null, 'rest' => null]; }
        $z = self::build($b, $st['model']);
        return $z + ['basis' => $b, 'source' => $src, 'manual' => $st['manual'], 'set_at' => $st['set_at']];
    }

    public static function state(): array
    {
        $s = (array)Settings::get('run_zones', []);
        return ['basis' => $s['basis'] ?? null, 'model' => $s['model'] ?? 'lthr', 'manual' => (array)($s['manual'] ?? []), 'set_at' => $s['set_at'] ?? [], 'pending' => $s['pending'] ?? null,
            'last_est' => $s['last_est'] ?? null, 'hist' => (array)($s['hist'] ?? [])];
    }

    private static function save(array $st): void
    {
        $old = (array)Settings::get('run_zones', []);
        // Zonen geändert: zwischengespeicherte Lauf-Kennzahlen (Zeit in Zonen) neu berechnen lassen
        if (json_encode($old['basis'] ?? null) !== json_encode($st['basis'] ?? null) || ($old['model'] ?? 'lthr') !== ($st['model'] ?? 'lthr')) {
            if (Aggregator::hasTable('d3_run_metrics')) Db::run('DELETE FROM d3_run_metrics');
        }
        Settings::set('run_zones', $st);
    }

    public static function log(array $e): void
    {
        $log = (array)Settings::get('run_zones_log', []);
        array_unshift($log, $e + ['at' => now()->format('Y-m-d H:i')]);
        Settings::set('run_zones_log', array_slice($log, 0, 100));
    }

    // ================================================================== Schätzung
    /**
     * Basiswerte aus Daten schätzen.
     * @param array|null $given Test: ['runs' => [['id','day','samples'=>rows]], 'garmin' => ['hfmax'=>,'lthr'=>,'tp'=>], 'rest' => float]
     */
    public static function estimate(string $to, ?array $given = null): array
    {
        $from = Kern::addDays($to, -89);
        if ($given === null) {
            $runs = [];
            foreach (Laeufe::runs($from, $to) as $w) { $s = Laeufe::samples((int)$w['id']); if ($s['rows']) $runs[] = ['id' => (int)$w['id'], 'day' => substr($w['start_at'], 0, 10), 'p' => Laeufe::prepare($s['rows'])]; }
            $ser = Aggregator::series(Kern::addDays($to, -13), $to, ['resting_hr', 'lactate_hr', 'lactate_pace', 'race_hm']);
            $rest = ($r = array_values($ser['resting_hr'] ?? [])) ? Kern::median($r) : null;
            $garmin = ['lthr' => ($x = $ser['lactate_hr'] ?? []) ? (int)end($x) : null, 'tp' => ($x = $ser['lactate_pace'] ?? []) ? (int)end($x) : null,
                'hm' => ($x = $ser['race_hm'] ?? []) ? (int)end($x) : null];
            $gl = Aggregator::series(Kern::addDays($to, -89), $to, ['lactate_hr', 'lactate_pace']);
            if (!$garmin['lthr'] && ($x = $gl['lactate_hr'] ?? [])) $garmin['lthr'] = (int)end($x);
            if (!$garmin['tp'] && ($x = $gl['lactate_pace'] ?? [])) $garmin['tp'] = (int)end($x);
        } else {
            $runs = array_map(fn($r) => ['id' => $r['id'], 'day' => $r['day'], 'p' => Laeufe::prepare($r['samples'])], $given['runs']);
            $rest = $given['rest'] ?? null; $garmin = ($given['garmin'] ?? []) + ['lthr' => null, 'tp' => null, 'hm' => null];
        }
        $hf = self::hfmax($runs, $to);
        $lt = self::lthr($runs, $hf['value'], $garmin);
        $tp = self::thresholdPace($runs, $lt, $garmin);
        $latest = $runs ? max(array_column($runs, 'day')) . '#' . max(array_column($runs, 'id')) : null;
        $n = count($runs);
        return ['basis' => ['hfmax' => $hf['value'], 'lthr' => $lt['value'], 'tp' => $tp['value'], 'rest' => $rest !== null ? (int)round($rest) : null],
            'detail' => ['hfmax' => $hf, 'lthr' => $lt, 'tp' => $tp, 'rest' => ['value' => $rest !== null ? (int)round($rest) : null, 'how' => 'Median deines Ruhepulses der letzten 14 Tage.']],
            'runs' => $n, 'latest' => $latest, 'day' => $to,
            'confidence' => $hf['conf'] === 'hoch' && $lt['conf'] !== 'niedrig' ? 'hoch' : ($n >= 4 && $lt['value'] ? 'mittel' : 'niedrig')];
    }

    /** HFmax: 5-s-Spitzen je Lauf (ohne Sensorsprünge), Ausreißer entfernt, 99. Perzentil; Altersformel nur als Grenze */
    public static function hfmax(array $runs, string $to): array
    {
        $ab = self::ageBound($to);
        $peaks = [];
        foreach ($runs as $r) {
            $p = $r['p']; $best = null;
            $buf = [];
            foreach ($p as $i => $x) {
                if ($x['hr'] === null) { $buf = []; continue; }
                $prev = $p[$i - 1]['hr'] ?? null;
                if ($prev !== null && $x['dt'] > 0 && abs($x['hr'] - $prev) / $x['dt'] > 20) { $buf = []; continue; }   // Sprung = Sensorfehler
                if ($x['hr'] > $ab['fox'] + 15) { $buf = []; continue; }
                $buf[] = [$x['t'], $x['hr']];
                while ($buf && $x['t'] - $buf[0][0] > 5) array_shift($buf);
                if ($x['t'] - $buf[0][0] >= 4 || count($buf) >= 5) { $m = array_sum(array_column($buf, 1)) / count($buf); if ($best === null || $m > $best) $best = $m; }
            }
            if ($best !== null) $peaks[] = ['id' => $r['id'], 'day' => $r['day'], 'v' => round($best)];
        }
        if (!$peaks) return ['value' => $ab['tanaka'], 'conf' => 'niedrig', 'from' => [], 'method' => 'Altersformel (keine Läufe mit Puls)', 'how' => self::hfHow($ab), 'age' => $ab, 'note' => 'Nur Altersformel: kann deutlich daneben liegen.'];
        $vals = array_column($peaks, 'v');
        $med = Kern::median($vals); $mad = max(2.0, Kern::mad($vals) ?? 2.0);
        $clean = array_values(array_filter($peaks, fn($pk) => $pk['v'] <= $med + 4 * $mad || count($peaks) < 4));
        $cv = array_column($clean, 'v'); sort($cv);
        $p99 = self::percentile($cv, 0.99);
        $v = (int)round($p99);
        $note = '';
        $measured = $v;
        if ($v < $ab['tanaka'] - 15) {
            // Gemessene Spitzen deutlich unter der Altersformel: wahrscheinlich nie am Limit gelaufen. Untergrenze aus der Altersformel, damit die Zonen nicht zu niedrig werden.
            $v = $ab['tanaka'] - 15;
            $note = 'Deine höchste gemessene Spitze (' . $measured . ' bpm) liegt deutlich unter der Altersformel. Wahrscheinlich warst du in den letzten 90 Tagen nie ganz am Limit. Verwendet wird deshalb die Plausibilitätsgrenze ' . $v . ' bpm (Altersformel minus 15). Ein harter Lauf mit Endspurt verbessert die Schätzung.';
        }
        if ($v > $ab['fox'] + 12) $note = 'Ungewöhnlich hoch gegenüber der Altersformel: Bitte prüfen, ob der Brustgurt/Sensor sauber gemessen hat.';
        $near = count(array_filter($cv, fn($x) => $x >= 0.97 * $v));
        usort($clean, fn($a, $b) => $b['v'] <=> $a['v']);
        return ['value' => $v, 'measured' => $measured, 'conf' => $note ? 'niedrig' : ($near >= 3 ? 'hoch' : ($near >= 2 ? 'mittel' : 'niedrig')), 'from' => array_slice($clean, 0, 5), 'removed' => count($peaks) - count($clean),
            'method' => '99. Perzentil der 5-Sekunden-Spitzen aus ' . count($clean) . ' Läufen (90 Tage)', 'how' => self::hfHow($ab), 'age' => $ab, 'note' => $note];
    }

    private static function hfHow(array $ab): string
    {
        return 'Je Lauf der höchste 5-Sekunden-Mittelwert des Pulses. Sprünge über 20 Schläge pro Sekunde und Werte über ' . ($ab['fox'] + 15) . ' gelten als Sensorfehler. Ausreißer (mehr als 4 robuste Streuungen über dem Median) werden entfernt, dann das 99. Perzentil. Altersformel (Jahrgang ' . self::birthYear() . ': ' . $ab['tanaka'] . ' nach Tanaka, ' . $ab['fox'] . ' nach 220 minus Alter) dient nur als Plausibilitätsgrenze.';
    }

    public static function percentile(array $sorted, float $q): float
    {
        $n = count($sorted);
        if ($n === 1) return (float)$sorted[0];
        $pos = ($n - 1) * $q; $lo = (int)floor($pos); $hi = (int)ceil($pos);
        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($pos - $lo);
    }

    /** Härteste gleichmäßige 20 Minuten je Lauf: mittlere GAP-Geschwindigkeit und mittlerer Puls */
    public static function best20(array $p): ?array
    {
        $win = 1200; $best = null; $j = 0; $sv = 0.0; $sh = 0.0; $st = 0.0; $vals = [];
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {
            $x = $p[$i];
            if ($x['dt'] <= 0 || $x['hr'] === null || ($x['gap'] ?? $x['speed']) === null) continue;
            $v = $x['gap'] ?? $x['speed'];
            $sv += $v * $x['dt']; $sh += $x['hr'] * $x['dt']; $st += $x['dt']; $vals[] = [$x['t'], $v, $x['hr'], $x['dt']];
            while ($vals && $x['t'] - $vals[0][0] > $win) { [$t0, $v0, $h0, $d0] = array_shift($vals); $sv -= $v0 * $d0; $sh -= $h0 * $d0; $st -= $d0; }
            if ($st >= $win * 0.9) {
                $vs = array_column($vals, 1);
                $cv = (Kern::mad($vs) ?? 0) / max(0.1, Kern::median($vs));
                if ($cv > 0.12) continue;  // nicht gleichmäßig (Intervalle, Stopps)
                $hr = $sh / $st;
                if ($best === null || $hr > $best['hr']) $best = ['hr' => $hr, 'v' => $sv / $st, 'from' => (int)$vals[0][0]];
            }
        }
        return $best;
    }

    /** LTHR: 95 % des Pulses der härtesten gleichmäßigen 20 Minuten, Garmin-Laktatschwelle, Knick der Puls-Tempo-Effizienz → Median */
    public static function lthr(array $runs, ?int $hfmax, array $garmin): array
    {
        $cands = [];
        foreach ($runs as $r) if ($b = self::best20($r['p'])) $cands[] = ['id' => $r['id'], 'day' => $r['day'], 'hr' => round($b['hr']), 'v' => $b['v']];
        usort($cands, fn($a, $b) => $b['hr'] <=> $a['hr']);
        $m = [];
        $top = $cands[0] ?? null;
        // Nur echte Anstrengungen: härteste 20 min mit Puls ≥ 85 % HFmax
        if ($top && (!$hfmax || $top['hr'] >= 0.85 * $hfmax)) $m['20min'] = ['value' => (int)round($top['hr'] * 0.95), 'text' => '95 % von ' . (int)$top['hr'] . ' bpm (härteste gleichmäßige 20 Minuten am ' . date('d.m.', strtotime($top['day'])) . ')'];
        if (!empty($garmin['lthr'])) $m['garmin'] = ['value' => (int)$garmin['lthr'], 'text' => 'Laktatschwelle laut Garmin'];
        $knee = self::knee($runs);
        if ($knee) $m['knee'] = ['value' => $knee['hr'], 'text' => 'Knick der Puls-Tempo-Kurve aus ' . $knee['n'] . ' Minuten-Abschnitten'];
        if (!$m) return ['value' => null, 'conf' => 'niedrig', 'methods' => [], 'from' => array_slice($cands, 0, 5), 'knee' => null,
            'how' => 'Fehlt noch: ein gleichmäßiger, harter Lauf über mindestens 20 Minuten (z. B. Tempodauerlauf) oder ein Garmin-Laktatwert.'];
        $vals = array_column($m, 'value');
        $v = (int)round(Kern::median($vals));
        $spread = max($vals) - min($vals);
        return ['value' => $v, 'conf' => count($m) >= 2 && $spread <= 8 ? 'hoch' : (count($m) >= 2 || isset($m['garmin']) ? 'mittel' : 'niedrig'), 'methods' => $m, 'from' => array_slice($cands, 0, 5), 'knee' => $knee,
            'how' => 'Median der verfügbaren Wege: 95 % des mittleren Pulses deiner härtesten gleichmäßigen 20 Minuten, Garmins Laktatschwelle (falls geliefert) und der Punkt, ab dem der Puls bei mehr Tempo schneller steigt.'];
    }

    /** Knick: Puls gegen Geschwindigkeit in Minuten-Abschnitten, zweiteilige Gerade mit bestem Knickpunkt */
    public static function knee(array $runs): ?array
    {
        $pts = [];
        foreach ($runs as $r) {
            $bins = [];
            foreach ($r['p'] as $x) if ($x['dt'] > 0 && $x['hr'] !== null && ($x['gap'] ?? $x['speed']) > 1.5) $bins[(int)floor($x['t'] / 60)][] = $x;
            foreach ($bins as $b => $xs) if ($b >= 5 && count($xs) >= 3) $pts[] = [array_sum(array_map(fn($x) => $x['gap'] ?? $x['speed'], $xs)) / count($xs), array_sum(array_column($xs, 'hr')) / count($xs)];
        }
        if (count($pts) < 40 || count($runs) < 4) return null;
        usort($pts, fn($a, $b) => $a[1] <=> $b[1]);
        $hrs = array_column($pts, 1);
        if (max($hrs) - min($hrs) < 25) return null;   // zu wenig Spannweite
        $buckets = array_count_values(array_map(fn($h) => (int)floor($h / 5), $hrs));
        if (count(array_filter($buckets, fn($c) => $c >= 3)) < 5) return null;   // Puls nur in wenigen Bereichen: kein echter Verlauf
        $fit = function (array $s) { $n = count($s); if ($n < 5) return [INF, 0]; $mx = array_sum(array_column($s, 1)) / $n; $my = array_sum(array_column($s, 0)) / $n; $sxx = 0; $sxy = 0;
            foreach ($s as [$y, $x]) { $sxx += ($x - $mx) ** 2; $sxy += ($x - $mx) * ($y - $my); } $b = $sxx > 0 ? $sxy / $sxx : 0; $sse = 0; foreach ($s as [$y, $x]) $sse += ($y - $my - $b * ($x - $mx)) ** 2; return [$sse, $b]; };
        [$sse0] = $fit($pts);
        $best = null;
        for ($k = (int)(count($pts) * 0.3); $k < (int)(count($pts) * 0.9); $k++) {
            [$s1, $b1] = $fit(array_slice($pts, 0, $k)); [$s2, $b2] = $fit(array_slice($pts, $k));
            if ($best === null || $s1 + $s2 < $best['sse']) $best = ['sse' => $s1 + $s2, 'k' => $k, 'b1' => $b1, 'b2' => $b2];
        }
        // Knick nur, wenn die Geschwindigkeit oberhalb deutlich langsamer mit dem Puls steigt und der Fit klar besser ist
        if (!$best || $best['b2'] >= $best['b1'] * 0.7 || $best['sse'] > $sse0 * 0.85) return null;
        return ['hr' => (int)round($pts[$best['k']][1]), 'n' => count($pts), 'points' => array_map(fn($p) => [round(1000 / $p[0]), round($p[1])], array_slice($pts, 0, 400))];
    }

    /** Schwellentempo: aus den 20 Minuten (Geschwindigkeit × 0,95), kritischer Geschwindigkeit, Garmin, Prognose Halbmarathon → Median */
    public static function thresholdPace(array $runs, array $lt, array $garmin): array
    {
        $m = [];
        $top = $lt['from'][0] ?? null;
        if ($top && isset($lt['methods']['20min'])) $m['20min'] = ['value' => (int)round(1000 / ($top['v'] * 0.95)), 'text' => '20-Minuten-Tempo ' . Laeufe::paceStr(1000 / $top['v']) . ' um 5 % langsamer (ca. 60 Minuten Dauer)'];
        $cs = self::criticalSpeed($runs);
        if ($cs) $m['cs'] = ['value' => (int)round(1000 / ($cs['cs'] * 0.97)), 'text' => 'Kritische Geschwindigkeit ' . Laeufe::paceStr(1000 / $cs['cs']) . ' aus deinen Bestleistungen über ' . implode(', ', array_map(fn($d) => $d / 60 . ' min', array_keys($cs['best']))) . ', um 3 % langsamer'];
        if (!empty($garmin['tp'])) $m['garmin'] = ['value' => (int)$garmin['tp'], 'text' => 'Laktatschwellen-Tempo laut Garmin'];
        if (!empty($garmin['hm'])) $m['race'] = ['value' => (int)round($garmin['hm'] / 21.0975), 'text' => 'Halbmarathon-Prognose von Garmin (entspricht etwa dem Schwellentempo)'];
        if (!$m) return ['value' => null, 'conf' => 'niedrig', 'methods' => [], 'cs' => null, 'how' => 'Fehlt noch: ein gleichmäßiger, harter Lauf über mindestens 20 Minuten oder Bestleistungen über mehrere Dauern.'];
        $v = (int)round(Kern::median(array_column($m, 'value')));
        return ['value' => $v, 'pace' => Laeufe::paceStr($v), 'conf' => count($m) >= 2 ? 'mittel' : 'niedrig', 'methods' => $m, 'cs' => $cs,
            'how' => 'Median der verfügbaren Wege (steigungsbereinigt): Tempo der härtesten 20 Minuten minus 5 %, kritische Geschwindigkeit minus 3 %, Garmin-Laktatschwelle und Halbmarathon-Prognose.'];
    }

    /** Kritische Geschwindigkeit: Strecke = CS × Zeit + D′ über die besten Leistungen bei 3, 6, 12 und 20 Minuten */
    public static function criticalSpeed(array $runs): ?array
    {
        $durs = [180, 360, 720, 1200]; $best = [];
        foreach ($runs as $r) {
            $p = $r['p'];
            foreach ($durs as $d) {
                $j = 0;
                for ($i = 0; $i < count($p); $i++) {
                    while ($j < count($p) && $p[$j]['t'] - $p[$i]['t'] < $d) $j++;
                    if ($j >= count($p)) break;
                    $dist = $p[$j]['dist'] - $p[$i]['dist'];
                    $v = $dist / ($p[$j]['t'] - $p[$i]['t']);
                    if ($v < 8 && (!isset($best[$d]) || $v > $best[$d])) $best[$d] = $v;
                }
            }
        }
        if (count($best) < 3) return null;
        $xs = []; $ys = [];
        foreach ($best as $d => $v) { $xs[] = $d; $ys[] = $v * $d; }
        $n = count($xs); $mx = array_sum($xs) / $n; $my = array_sum($ys) / $n; $sxx = 0; $sxy = 0;
        for ($i = 0; $i < $n; $i++) { $sxx += ($xs[$i] - $mx) ** 2; $sxy += ($xs[$i] - $mx) * ($ys[$i] - $my); }
        $cs = $sxy / $sxx; $dp = $my - $cs * $mx;
        if ($cs < 1.5 || $cs > 7 || $dp < 0) return null;
        return ['cs' => round($cs, 3), 'd_prime' => (int)round($dp), 'best' => array_map(fn($v) => round($v, 3), $best)];
    }

    // ================================================================== Übernahme mit Stabilität
    /**
     * Neu schätzen und stabil übernehmen. Wird nach jedem Sync (neuer Lauf) und wöchentlich aufgerufen.
     * @return array ['applied'=>[], 'pending'=>?array]
     */
    public static function update(string $to, ?array $est = null): array
    {
        $st = self::state();
        $est ??= self::estimate($to);
        $nb = $est['basis'];
        $applied = []; $pending = [];
        $prev = $st['last_est'];
        $newRun = !$prev || ($prev['latest'] ?? null) !== $est['latest'];
        if (!$st['basis']) {
            // Erste Schätzung: direkt übernehmen (vorher gab es nur die Altersformel)
            if ($nb['hfmax'] || $nb['lthr']) {
                $st['basis'] = $nb;
                foreach ($nb as $k => $v) if ($v !== null) { $st['set_at'][$k] = $to; $applied[] = ['field' => $k, 'from' => null, 'to' => $v]; }
                self::log(['kind' => 'erste Schätzung', 'changes' => $applied, 'reason' => 'Erste Schätzung aus ' . $est['runs'] . ' Läufen (Konfidenz ' . $est['confidence'] . ').', 'zones' => self::diffText(null, $nb, $st['model'])]);
            }
        } else {
            $old = $st['basis'];
            foreach (array_keys(self::FIELDS) as $k) {
                if (in_array($k, $st['manual'], true) || $nb[$k] === null) continue;
                $cur = $old[$k] ?? null;
                if ($cur === null) { $st['basis'][$k] = $nb[$k]; $st['set_at'][$k] = $to; $applied[] = ['field' => $k, 'from' => null, 'to' => $nb[$k]]; continue; }
                $d = ($nb[$k] - $cur) / $cur;
                if (abs($d) < 0.005) continue;   // praktisch gleich
                $confirmed = $prev && isset($prev['basis'][$k]) && $prev['basis'][$k] && abs($nb[$k] - $prev['basis'][$k]) / $prev['basis'][$k] <= self::CONFIRM_TOL && ($prev['latest'] ?? null) !== $est['latest'];
                $weekOk = empty($st['set_at'][$k]) || $st['set_at'][$k] <= Kern::addDays($to, -7);
                if ($confirmed && $weekOk && abs($d) <= self::MAX_STEP) {
                    $st['basis'][$k] = $nb[$k]; $st['set_at'][$k] = $to; $applied[] = ['field' => $k, 'from' => $cur, 'to' => $nb[$k]];
                } else {
                    $why = !$confirmed ? 'noch nicht durch einen weiteren Lauf bestätigt' : (!$weekOk ? 'in den letzten 7 Tagen schon angepasst' : 'Änderung über 3 % (' . round($d * 100, 1) . ' %)');
                    $pending[$k] = ['from' => $cur, 'to' => $nb[$k], 'pct' => round($d * 100, 1), 'why' => $why];
                }
            }
            if ($applied) self::log(['kind' => 'automatisch', 'changes' => $applied, 'reason' => 'Stabil: in zwei Schätzungen nach neuen Läufen bestätigt, Änderung höchstens 3 %.', 'zones' => self::diffText($old, $st['basis'], $st['model'])]);
        }
        $st['pending'] = $pending ? ['day' => $to, 'fields' => $pending, 'basis' => $nb] : null;
        if ($newRun || !$prev) $st['last_est'] = ['basis' => $nb, 'latest' => $est['latest'], 'day' => $to];
        $st['hist'][substr($to, 0, 7)] = $nb + ['day' => $to];
        ksort($st['hist']); $st['hist'] = array_slice($st['hist'], -24, null, true);
        self::save($st);
        return ['applied' => $applied, 'pending' => $st['pending']];
    }

    /** „Zone 2 geändert von 128–142 auf 130–144“ */
    public static function diffText(?array $old, array $new, string $model): array
    {
        $a = $old ? self::build($old, $model)['hr'] : []; $b = self::build($new, $model)['hr'];
        $out = [];
        foreach ($b as $i => $z) {
            $o = $a[$i] ?? null;
            if (!$o) { $out[] = 'Zone ' . $z['z'] . ': ' . $z['range'] . ' bpm'; continue; }
            if ($o['range'] !== $z['range']) $out[] = 'Zone ' . $z['z'] . ' geändert von ' . $o['range'] . ' auf ' . $z['range'] . ' bpm';
        }
        $pa = $old ? self::build($old, $model)['pace'] : []; $pb = self::build($new, $model)['pace'];
        foreach ($pb as $i => $z) if (($pa[$i]['range'] ?? null) !== null && $pa[$i]['range'] !== $z['range']) $out[] = 'Tempozone ' . $z['z'] . ' geändert von ' . $pa[$i]['range'] . ' auf ' . $z['range'] . ' min/km';
        return $out;
    }

    /** Vorschlag übernehmen (ganz oder ein Feld) */
    public static function accept(?string $field = null): array
    {
        $st = self::state();
        if (!$st['pending']) throw new InvalidArgumentException('Es gibt keinen offenen Vorschlag.');
        $old = $st['basis'] ?? [];
        $ch = [];
        foreach ($st['pending']['fields'] as $k => $p) {
            if ($field !== null && $k !== $field) continue;
            $st['basis'][$k] = $p['to']; $st['set_at'][$k] = today(); $st['manual'] = array_values(array_diff($st['manual'], [$k]));
            $ch[] = ['field' => $k, 'from' => $p['from'], 'to' => $p['to']];
            unset($st['pending']['fields'][$k]);
        }
        if (!$st['pending']['fields']) $st['pending'] = null;
        self::save($st);
        self::log(['kind' => 'übernommen', 'changes' => $ch, 'reason' => 'Von dir übernommen.', 'zones' => self::diffText($old ?: null, $st['basis'], $st['model'])]);
        return self::view();
    }

    /** Manuelle Überschreibung: Wert festsetzen (wird dann nicht mehr automatisch geändert) */
    public static function setManual(array $in): array
    {
        $st = self::state();
        $old = $st['basis'] ?? ['hfmax' => null, 'lthr' => null, 'tp' => null, 'rest' => null];
        $st['basis'] ??= $old;
        $lim = ['hfmax' => [140, 230], 'lthr' => [120, 210], 'tp' => [150, 600], 'rest' => [30, 100]];
        $ch = [];
        foreach ($lim as $k => [$lo, $hi]) {
            if (!array_key_exists($k, $in) || $in[$k] === '' || $in[$k] === null) continue;
            $v = $k === 'tp' && is_string($in[$k]) && str_contains($in[$k], ':') ? (int)explode(':', $in[$k])[0] * 60 + (int)explode(':', $in[$k])[1] : (int)$in[$k];
            if ($v < $lo || $v > $hi) throw new InvalidArgumentException(self::FIELDS[$k] . ': Wert außerhalb ' . ($k === 'tp' ? Laeufe::paceStr($lo) . ' bis ' . Laeufe::paceStr($hi) : "$lo bis $hi") . '.');
            $ch[] = ['field' => $k, 'from' => $st['basis'][$k] ?? null, 'to' => $v];
            $st['basis'][$k] = $v; $st['set_at'][$k] = today(); $st['manual'] = array_values(array_unique([...$st['manual'], $k]));
        }
        if (isset($in['model'])) { if (!in_array($in['model'], ['lthr', 'karvonen'], true)) throw new InvalidArgumentException('Modell unbekannt.'); $st['model'] = $in['model']; }
        self::save($st);
        if ($ch) self::log(['kind' => 'manuell', 'changes' => $ch, 'reason' => 'Von dir eingetragen. Diese Werte ändert die App nicht mehr automatisch.', 'zones' => self::diffText($old['hfmax'] || $old['lthr'] ? $old : null, $st['basis'], $st['model'])]);
        return self::view();
    }

    public static function reset(): array
    {
        self::save(['model' => self::state()['model']]);
        self::log(['kind' => 'zurückgesetzt', 'changes' => [], 'reason' => 'Alle Werte zurückgesetzt, neue Schätzung aus deinen Läufen.', 'zones' => []]);
        self::update(today());
        return self::view();
    }

    /** Garmin-Zonen zum Vergleich (von dir aus der Uhr abgetippt, weil Garmin sie über die Schnittstelle nicht liefert) */
    public static function saveGarmin(array $from): array
    {
        $v = array_values(array_map('intval', array_slice($from, 0, 5)));
        if (count($v) !== 5 || $v !== array_values(array_unique($v)) || min($v) < 60 || max($v) > 230) throw new InvalidArgumentException('Bitte 5 aufsteigende Untergrenzen (Zone 1 bis 5) in bpm eintragen.');
        $s = $v; sort($s);
        if ($s !== $v) throw new InvalidArgumentException('Die Untergrenzen müssen aufsteigen.');
        Settings::set('garmin_hr_zones', $v);
        return self::view();
    }

    public static function compareGarmin(array $hr): array
    {
        $g = Settings::get('garmin_hr_zones');
        if (!$g) return ['have' => false, 'text' => 'Garmin liefert die in der Uhr eingestellten Zonen nicht über die Schnittstelle (nicht geliefert). Du kannst sie aus der Uhr oder Garmin Connect abtippen, dann siehst du hier die Abweichung.'];
        $rows = [];
        foreach ($hr as $i => $z) $rows[] = ['z' => $z['z'], 'mine' => $z['from'], 'garmin' => $g[$i] ?? null, 'diff' => isset($g[$i]) ? $z['from'] - $g[$i] : null];
        $max = max(array_map(fn($r) => abs((int)$r['diff']), $rows));
        return ['have' => true, 'rows' => $rows, 'text' => $max <= 3 ? 'Deine Zonen und die Garmin-Zonen stimmen fast überein.' : 'Größte Abweichung: ' . $max . ' bpm. Die App ändert Garmin nicht. Wenn du willst, trägst du die Werte selbst in Garmin Connect ein.'];
    }

    // ================================================================== Auswertung
    /** Verteilung je Woche/Monat und Zone-2-Tempo-Entwicklung */
    public static function usage(string $to, int $days = 120): array
    {
        $z = self::current();
        $byWeek = []; $byMonth = []; $z2 = [];
        foreach (Laeufe::runs(Kern::addDays($to, -$days + 1), $to) as $w) {
            $m = Laeufe::metrics($w);
            if (!($m['zones']['hr'] ?? null)) continue;
            $wk = date('o-\WW', strtotime($m['day'])); $mo = substr($m['day'], 0, 7);
            foreach ($m['zones']['hr'] as $i => $s) { $byWeek[$wk][$i] = ($byWeek[$wk][$i] ?? 0) + $s; $byMonth[$mo][$i] = ($byMonth[$mo][$i] ?? 0) + $s; }
            $s = Laeufe::samples((int)$w['id']);
            if ($s['rows'] && isset($z['hr'][1])) {
                $p = Laeufe::prepare($s['rows']);
                $v = []; foreach ($p as $x) if ($x['hr'] !== null && $x['hr'] >= $z['hr'][1]['from'] && $x['hr'] <= $z['hr'][1]['to'] && ($x['gap'] ?? 0) > 1.2 && $x['t'] > 300) $v[] = 1000 / $x['gap'];
                if (count($v) >= 180) $z2[] = ['day' => $m['day'], 'v' => (int)round(Kern::median($v))];
            }
        }
        $fmt = function ($a) { $out = []; foreach ($a as $k => $s) { $s += array_fill(0, 5, 0); ksort($s); $out[] = ['key' => $k] + Laeufe::distribution(array_values($s)); } return $out; };
        ksort($byWeek); ksort($byMonth);
        return ['weeks' => array_slice($fmt($byWeek), -12), 'months' => $fmt($byMonth), 'zone2_pace' => ['points' => $z2, 'trend' => Laeufe::trend($z2, 'down'),
            'how' => 'Je Lauf der Median deines steigungsbereinigten Tempos in allen Sekunden mit Puls in Zone 2 (ab Minute 5, mindestens 3 Minuten). Wird es schneller, bist du bei gleichem Puls fitter.']];
    }

    /** Alles für die Seite Training › Lauf-Zonen */
    public static function view(): array
    {
        $st = self::state();
        $cur = self::current();
        $est = $st['last_est'] ? self::estimate(today()) : null;
        return ['current' => $cur, 'estimate' => $est, 'pending' => $st['pending'], 'manual' => $st['manual'], 'model' => $st['model'], 'log' => (array)Settings::get('run_zones_log', []),
            'history' => array_values(array_map(fn($k, $v) => ['month' => $k] + $v, array_keys($st['hist']), $st['hist'])), 'garmin' => self::compareGarmin($cur['hr']),
            'garmin_values' => ['lthr' => $est['detail']['lthr']['methods']['garmin']['value'] ?? null, 'tp' => $est['detail']['tp']['methods']['garmin']['value'] ?? null],
            'confidence' => $est['confidence'] ?? 'niedrig', 'runs' => $est['runs'] ?? 0,
            'rules' => ['Neu berechnet nach jedem Sync mit neuem Lauf und mindestens einmal pro Woche.', 'Automatisch übernommen nur, wenn zwei Schätzungen nach verschiedenen Läufen übereinstimmen (höchstens 1,5 % Unterschied), die Änderung höchstens 3 % beträgt und der Wert in den letzten 7 Tagen nicht schon geändert wurde.', 'Sonst steht die Änderung als Vorschlag mit „Übernehmen“ da.', 'Von dir eingetragene Werte ändert die App nicht mehr, bis du zurücksetzt.']];
    }
}
