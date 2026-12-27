<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 2: Rechenkern. Alles deterministisch, ohne KI.
 * - Statistik: Median, robuste Streuung (MAD), Rangkorrelation (Spearman), Konfidenz, EWMA.
 * - Baselines: 28 Tage vor dem Tag, Median und robuste Streuung, erst ab 14 Tagen mit Daten („Baseline im Aufbau“).
 *   Fehlende Tage zählen nie als 0.
 * - Korrelations-Maschine: feste Paare, Zeitversatz 0/+1/+2 Tage, mindestens 21 Punkte, Prüfung mit zwei Hälften,
 *   Korrektur für viele Tests (Benjamini-Hochberg). Angezeigt werden nur die stärksten, mit Beleg.
 * - Persönliche Wirkung von Training: HRV, Ruhepuls und Body Battery am Morgen danach, eigene Erholungszeit je Trainingsart.
 * Ergebnisse sind Muster in deinen Daten, kein Beweis für Ursache und Wirkung.
 */
final class Kern
{
    public const BASE_DAYS = 28;
    public const BASE_MIN = 14;
    public const CORR_MIN = 21;
    public const CORR_MIN_RHO = 0.3;
    public const FDR_Q = 0.10;
    public const LAGS = [0, 1, 2];
    public const SHOW_MAX = 6;

    // ================================================================== Statistik
    public static function median(array $v): ?float
    {
        $v = array_values(array_filter($v, fn($x) => $x !== null && is_finite((float)$x)));
        $n = count($v);
        if (!$n) return null;
        sort($v);
        return $n % 2 ? (float)$v[intdiv($n, 2)] : ((float)$v[$n / 2 - 1] + (float)$v[$n / 2]) / 2;
    }

    /** Robuste Streuung: Median der Abweichungen vom Median × 1,4826 (entspricht bei Normalverteilung der Standardabweichung) */
    public static function mad(array $v): ?float
    {
        $m = self::median($v);
        if ($m === null) return null;
        return self::median(array_map(fn($x) => abs((float)$x - $m), array_filter($v, fn($x) => $x !== null))) * 1.4826;
    }

    /** Ränge (bei Gleichstand: mittlerer Rang) */
    public static function ranks(array $v): array
    {
        $v = array_values($v);
        $idx = array_keys($v);
        usort($idx, fn($a, $b) => $v[$a] <=> $v[$b]);
        $r = array_fill(0, count($v), 0.0);
        $n = count($idx);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $v[$idx[$j + 1]] == $v[$idx[$i]]) $j++;
            $avg = ($i + $j) / 2 + 1.0;
            for ($k = $i; $k <= $j; $k++) $r[$idx[$k]] = $avg;
            $i = $j + 1;
        }
        return $r;
    }

    public static function pearson(array $x, array $y): ?float
    {
        $x = array_values($x); $y = array_values($y);
        $n = count($x);
        if ($n < 3 || $n !== count($y)) return null;
        $mx = array_sum($x) / $n; $my = array_sum($y) / $n;
        $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) { $dx = $x[$i] - $mx; $dy = $y[$i] - $my; $sxy += $dx * $dy; $sxx += $dx * $dx; $syy += $dy * $dy; }
        if ($sxx <= 1e-12 || $syy <= 1e-12) return null;
        return $sxy / sqrt($sxx * $syy);
    }

    /** Spearman-Rangkorrelation (Pearson auf Rängen) */
    public static function spearman(array $x, array $y): ?float
    {
        if (count($x) < 3) return null;
        return self::pearson(self::ranks($x), self::ranks($y));
    }

    /** Standardnormalverteilung (Abramowitz/Stegun 7.1.26) */
    public static function phi(float $z): float
    {
        $t = 1 / (1 + 0.3275911 * abs($z) / M_SQRT2);
        $erf = 1 - ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$z * $z / 2);
        return $z >= 0 ? 0.5 * (1 + $erf) : 0.5 * (1 - $erf);
    }

    /** p-Wert (zweiseitig) und 95-%-Bereich über die Fisher-Transformation */
    public static function confidence(float $r, int $n): array
    {
        if ($n < 4) return ['p' => 1.0, 'lo' => -1.0, 'hi' => 1.0];
        $r = max(-0.9999, min(0.9999, $r));
        $z = atanh($r); $se = 1 / sqrt($n - 3);
        return ['p' => 2 * (1 - self::phi(abs($z) / $se)), 'lo' => tanh($z - 1.96 * $se), 'hi' => tanh($z + 1.96 * $se)];
    }

    /** Benjamini-Hochberg: angepasste p-Werte (gleiche Reihenfolge wie Eingabe) */
    public static function bh(array $p): array
    {
        $m = count($p);
        if (!$m) return [];
        $idx = array_keys($p);
        usort($idx, fn($a, $b) => $p[$a] <=> $p[$b]);
        $adj = []; $min = 1.0;
        for ($i = $m - 1; $i >= 0; $i--) {
            $k = $idx[$i];
            $min = min($min, $p[$k] * $m / ($i + 1));
            $adj[$k] = min(1.0, $min);
        }
        return $adj;
    }

    /**
     * EWMA einer Tagesreihe bis $to. Fehlende Tage: $missingAsZero (z. B. Trainingslast an Tagen ohne Training, aber mit Aufzeichnung)
     * oder werden übersprungen. Rückgabe null, wenn kein Tag Daten hat.
     */
    public static function ewma(array $series, string $from, string $to, int $span, ?array $knownDays = null): ?float
    {
        $a = 2 / ($span + 1);
        $v = null;
        for ($d = $from; $d <= $to; $d = self::addDays($d, 1)) {
            if (isset($series[$d])) $x = (float)$series[$d];
            elseif ($knownDays !== null && isset($knownDays[$d])) $x = 0.0;
            else continue;
            $v = $v === null ? $x : $a * $x + (1 - $a) * $v;
        }
        return $v;
    }

    public static function addDays(string $d, int $n): string
    {
        return (new DateTimeImmutable($d))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    }

    // ================================================================== Baselines
    /** Baseline einer Reihe für $day: die 28 Tage davor (ohne $day), Median und robuste Streuung, ab 14 Tagen */
    public static function baseline(array $series, string $day, int $days = self::BASE_DAYS, int $min = self::BASE_MIN): array
    {
        $from = self::addDays($day, -$days); $to = self::addDays($day, -1);
        $v = array_values(array_filter($series, fn($x, $d) => $d >= $from && $d <= $to && $x !== null, ARRAY_FILTER_USE_BOTH));
        $n = count($v);
        if ($n < $min) return ['ready' => false, 'n' => $n, 'median' => null, 'spread' => null, 'note' => "Baseline im Aufbau ($n von $min Tagen)"];
        $med = self::median($v);
        $mad = self::mad($v);
        // Mindeststreuung, damit sehr gleichförmige Reihen nicht jede Kleinigkeit als Ausreißer werten
        $spread = max((float)$mad, abs($med) * 0.03, 0.5);
        return ['ready' => true, 'n' => $n, 'median' => round($med, 2), 'spread' => round($spread, 3), 'low' => round($med - $spread, 2), 'high' => round($med + $spread, 2)];
    }

    /** z-Wert gegen eine Baseline (null, wenn die Baseline noch im Aufbau ist) */
    public static function z(?float $v, array $b): ?float
    {
        if ($v === null || empty($b['ready'])) return null;
        return round(($v - $b['median']) / $b['spread'], 2);
    }

    /** Baselines für alle Tageskennzahlen an einem Tag */
    public static function baselines(string $day, ?array $keys = null): array
    {
        $keys ??= array_keys(array_filter(Metrics::all(), fn($m) => ($m['src'] ?? 'daily') === 'daily' && empty($m['custom']) && ($m['agg'] ?? '') !== 'text'));
        $s = Aggregator::series(self::addDays($day, -self::BASE_DAYS), $day, $keys);
        $out = [];
        foreach ($keys as $k) $out[$k] = self::baseline($s[$k] ?? [], $day) + ['today' => isset($s[$k][$day]) ? (float)$s[$k][$day] : null];
        return $out;
    }

    // ================================================================== Korrelations-Maschine
    /**
     * Paare: x am Tag d, y am Tag d + Versatz.
     * Schlaf und HRV einer Nacht stehen beim Aufwachtag. Versatz 0 bei Schlaf → HRV heißt also: dieselbe Nacht.
     * 'cut': feste Grenze für den Gruppenvergleich (sonst dein Median), 'lead': Satzanfang für die Gruppe unter der Grenze.
     */
    public const PAIRS = [
        ['key' => 'sleep_hrv', 'x' => 'sleep_min', 'y' => 'hrv', 'cut' => 390, 'lead' => 'Nach Nächten unter %s Schlaf', 'lags' => [0, 1]],
        ['key' => 'sleep_rhr', 'x' => 'sleep_min', 'y' => 'resting_hr', 'cut' => 390, 'lead' => 'Nach Nächten unter %s Schlaf', 'lags' => [0, 1]],
        ['key' => 'load_rhr', 'x' => 'training_load', 'y' => 'resting_hr', 'lead' => 'An Tagen mit Trainingslast unter %s', 'lags' => [1, 2], 'only_positive_x' => true],
        ['key' => 'load_hrv', 'x' => 'training_load', 'y' => 'hrv', 'lead' => 'An Tagen mit Trainingslast unter %s', 'lags' => [1, 2], 'only_positive_x' => true],
        ['key' => 'stress_sleepq', 'x' => 'stress', 'y' => 'sleep_score', 'lead' => 'An Tagen mit Stress unter %s', 'lags' => [1]],
        ['key' => 'stress_sleep', 'x' => 'stress', 'y' => 'sleep_min', 'lead' => 'An Tagen mit Stress unter %s', 'lags' => [1]],
        ['key' => 'steps_bb', 'x' => 'steps', 'y' => 'bb_start', 'lead' => 'An Tagen mit weniger als %s', 'lags' => [1]],
        ['key' => 'steps_sleep', 'x' => 'steps', 'y' => 'sleep_min', 'lead' => 'An Tagen mit weniger als %s', 'lags' => [1]],
        ['key' => 'sleep_bb', 'x' => 'sleep_min', 'y' => 'bb_start', 'cut' => 390, 'lead' => 'Nach Nächten unter %s Schlaf', 'lags' => [0]],
        ['key' => 'learn_sleep', 'x' => 'learn_min', 'y' => 'sleep_min', 'lead' => 'An Tagen mit weniger als %s Lernzeit', 'lags' => [1]],
        ['key' => 'sleep_learnpct', 'x' => 'sleep_min', 'y' => 'learn_pct', 'cut' => 390, 'lead' => 'Nach Nächten unter %s Schlaf', 'lags' => [0]],
        ['key' => 'hrv_stress', 'x' => 'hrv', 'y' => 'stress', 'lead' => 'An Tagen mit HRV unter %s', 'lags' => [0]],
        ['key' => 'bedtime_sleepq', 'x' => 'sleep_bedtime', 'y' => 'sleep_score', 'lead' => 'Wenn du vor %s ins Bett gehst', 'lags' => [0]],
        ['key' => 'vig_sleepq', 'x' => 'int_vig_min', 'y' => 'sleep_score', 'lead' => 'An Tagen mit weniger als %s intensiver Bewegung', 'lags' => [1]],
    ];
    public const LAG_TEXT = [0 => 'am selben Tag', 1 => 'am nächsten Tag', 2 => 'zwei Tage später'];

    /** Paare [x, y] mit Versatz: x am Tag d, y am Tag d + lag */
    public static function lagPairs(array $x, array $y, int $lag): array
    {
        $p = [];
        foreach ($x as $d => $v) {
            if ($v === null) continue;
            $dy = $lag ? self::addDays((string)$d, $lag) : (string)$d;
            if (isset($y[$dy]) && $y[$dy] !== null) $p[(string)$d] = [(float)$v, (float)$y[$dy]];
        }
        ksort($p);
        return $p;
    }

    /** Eine Paarung prüfen: Spearman, Konfidenz, Stabilität (beide Hälften gleiche Richtung) */
    public static function test(array $pairs): array
    {
        $n = count($pairs);
        if ($n < self::CORR_MIN) return ['n' => $n, 'rho' => null, 'p' => 1.0, 'stable' => false, 'ready' => false];
        $xs = array_column(array_values($pairs), 0); $ys = array_column(array_values($pairs), 1);
        $rho = self::spearman($xs, $ys);
        if ($rho === null) return ['n' => $n, 'rho' => null, 'p' => 1.0, 'stable' => false, 'ready' => true];
        $c = self::confidence($rho, $n);
        $h = intdiv($n, 2);
        $r1 = self::spearman(array_slice($xs, 0, $h), array_slice($ys, 0, $h));
        $r2 = self::spearman(array_slice($xs, $h), array_slice($ys, $h));
        $stable = $r1 !== null && $r2 !== null && $r1 * $rho > 0 && $r2 * $rho > 0 && abs($r1) >= 0.15 && abs($r2) >= 0.15;
        return ['n' => $n, 'rho' => round($rho, 3), 'p' => $c['p'], 'lo' => round($c['lo'], 2), 'hi' => round($c['hi'], 2), 'half' => [$r1 !== null ? round($r1, 2) : null, $r2 !== null ? round($r2, 2) : null], 'stable' => $stable, 'ready' => true];
    }

    /** Gruppenvergleich für den Kartentext: unter der Grenze gegen darüber */
    public static function groups(array $pairs, ?float $cut): array
    {
        $xs = array_column(array_values($pairs), 0);
        $useCut = $cut;
        $lo = array_filter($pairs, fn($p) => $p[0] < $useCut);
        $hi = array_filter($pairs, fn($p) => $p[0] >= $useCut);
        if ($cut === null || count($lo) < 7 || count($hi) < 7) {
            $useCut = self::median($xs);
            $lo = array_filter($pairs, fn($p) => $p[0] < $useCut);
            $hi = array_filter($pairs, fn($p) => $p[0] >= $useCut);
        }
        $avg = fn($a) => $a ? array_sum(array_column($a, 1)) / count($a) : null;
        return ['cut' => $useCut, 'lo' => ['n' => count($lo), 'mean' => $avg($lo)], 'hi' => ['n' => count($hi), 'mean' => $avg($hi)], 'own_median' => $useCut !== $cut];
    }

    /**
     * Alle Paare testen und die stärksten stabilen Muster als Karten liefern.
     * @return array{tested:int, cards:array, candidates:array, from:string, to:string}
     */
    public static function patterns(string $to, int $days = 180, ?array $series = null): array
    {
        $from = self::addDays($to, -($days - 1));
        $keys = array_values(array_unique(array_merge(array_column(self::PAIRS, 'x'), array_column(self::PAIRS, 'y'))));
        $s = $series ?? self::seriesWithLearn($from, $to, $keys);
        $tests = [];
        foreach (self::PAIRS as $def) {
            $x = $s[$def['x']] ?? [];
            if (!empty($def['only_positive_x'])) $x = array_filter($x, fn($v) => $v > 0);
            foreach ($def['lags'] as $lag) {
                $t = self::test(self::lagPairs($x, $s[$def['y']] ?? [], $lag));
                $tests[] = ['def' => $def, 'lag' => $lag] + $t;
            }
        }
        $ready = array_values(array_filter($tests, fn($t) => $t['rho'] !== null));
        $adj = self::bh(array_column($ready, 'p'));
        foreach ($ready as $i => &$t) $t['p_adj'] = $adj[$i];
        unset($t);
        $hidden = (array)Settings::get('kern_hidden', []);
        $cand = array_values(array_filter($ready, fn($t) => abs($t['rho']) >= self::CORR_MIN_RHO && $t['p_adj'] <= self::FDR_Q && $t['stable']));
        // je Paar nur der stärkste Versatz
        $best = [];
        foreach ($cand as $t) { $k = $t['def']['key']; if (!isset($best[$k]) || abs($t['rho']) > abs($best[$k]['rho'])) $best[$k] = $t; }
        usort($best, fn($a, $b) => abs($b['rho']) <=> abs($a['rho']));
        $cards = [];
        foreach ($best as $t) {
            if (in_array($t['def']['key'], $hidden, true)) continue;
            $x = $s[$t['def']['x']] ?? [];
            if (!empty($t['def']['only_positive_x'])) $x = array_filter($x, fn($v) => $v > 0);
            $cards[] = self::card($t, self::lagPairs($x, $s[$t['def']['y']] ?? [], $t['lag']));
            if (count($cards) >= self::SHOW_MAX) break;
        }
        return ['from' => $from, 'to' => $to, 'tested' => count($ready), 'not_enough' => count($tests) - count($ready), 'cards' => $cards,
            'candidates' => array_map(fn($t) => ['key' => $t['def']['key'], 'lag' => $t['lag'], 'n' => $t['n'], 'rho' => $t['rho'], 'p_adj' => round($t['p_adj'], 4), 'stable' => $t['stable']], $ready),
            'hidden' => $hidden,
            'note' => 'Geprüft wurden ' . count($ready) . ' Paarungen mit je mindestens ' . self::CORR_MIN . ' Tagen. Gezeigt werden nur starke Muster, die in beiden Hälften des Zeitraums in dieselbe Richtung zeigen. Vorsicht: Das sind Muster, keine Ursachen.'];
    }

    /** Lernwerte zusätzlich (die stehen nicht in den Tageskennzahlen) */
    private static function seriesWithLearn(string $from, string $to, array $keys): array
    {
        $daily = array_values(array_filter($keys, fn($k) => (Metrics::get($k)['src'] ?? 'daily') === 'daily'));
        $s = Aggregator::series($from, $to, $daily);
        if (array_intersect(['learn_min', 'learn_pct'], $keys)) $s += Links::learnValues($from, $to);
        return $s;
    }

    /** Muster-Karte mit Beleg */
    public static function card(array $t, array $pairs): array
    {
        $def = $t['def'];
        $g = self::groups($pairs, isset($def['cut']) ? (float)$def['cut'] : null);
        $xm = Metrics::get($def['x']) ?? ['n' => $def['x']]; $ym = Metrics::get($def['y']) ?? ['n' => $def['y']];
        $fx = fn($v) => Metrics::get($def['x']) ? Metrics::format($def['x'], $v) : (string)round($v);
        $fy = fn($v) => Metrics::get($def['y']) ? Metrics::format($def['y'], $v) : (string)round($v, 1);
        $lo = $g['lo']['mean']; $hi = $g['hi']['mean'];
        $text = '';
        if ($lo !== null && $hi !== null && abs($hi) > 1e-9) {
            $pct = (int)round(($lo - $hi) / abs($hi) * 100);
            $dir = $pct < 0 ? 'niedriger' : 'höher';
            $lead = sprintf($def['lead'], $fx($g['cut']) . ($g['own_median'] ? ' (dein Median)' : ''));
            $text = $pct === 0
                ? "$lead ist {$ym['n']} " . self::LAG_TEXT[$t['lag']] . ' im Schnitt etwa gleich (' . $g['lo']['n'] . ' Tage).'
                : "$lead ist {$ym['n']} " . self::LAG_TEXT[$t['lag']] . ' im Schnitt ' . abs($pct) . " Prozent $dir ({$g['lo']['n']} Tage: " . $fy($lo) . ', sonst ' . $fy($hi) . ').';
        }
        $conf = $t['p_adj'] <= 0.01 && $t['n'] >= 42 ? 'hoch' : ($t['p_adj'] <= 0.05 ? 'mittel' : 'niedrig');
        return ['key' => $def['key'], 'x' => $def['x'], 'y' => $def['y'], 'x_name' => $xm['n'], 'y_name' => $ym['n'], 'lag' => $t['lag'], 'lag_text' => self::LAG_TEXT[$t['lag']],
            'n' => $t['n'], 'rho' => $t['rho'], 'ci' => [$t['lo'], $t['hi']], 'p_adj' => round($t['p_adj'], 4), 'half' => $t['half'], 'confidence' => $conf,
            'text' => $text, 'groups' => $g, 'points' => array_map(fn($d, $p) => [$d, $p[0], $p[1]], array_keys($pairs), $pairs),
            'how' => 'Rangkorrelation nach Spearman: ρ = ' . str_replace('.', ',', (string)$t['rho']) . ', 95-%-Bereich ' . str_replace('.', ',', (string)$t['lo']) . ' bis ' . str_replace('.', ',', (string)$t['hi'])
                . ', ' . $t['n'] . ' Tage, erste Hälfte ρ = ' . str_replace('.', ',', (string)$t['half'][0]) . ', zweite Hälfte ρ = ' . str_replace('.', ',', (string)$t['half'][1]) . '. Muster, keine Ursache.'];
    }

    public static function hidePattern(string $key, bool $hide = true): array
    {
        $h = (array)Settings::get('kern_hidden', []);
        $h = $hide ? array_values(array_unique(array_merge($h, [$key]))) : array_values(array_diff($h, [$key]));
        Settings::set('kern_hidden', $h);
        return $h;
    }

    // ================================================================== Persönliche Wirkung von Training
    public const KINDS = ['lauf' => 'Lauf', 'kraft' => 'Kraft', 'yoga' => 'Yoga und Mobility', 'fussball' => 'Fußball', 'rad' => 'Rad', 'sonst' => 'Sonstiges'];
    public const EFFECT_MIN = 5;

    /** Trainingsart aus Aktivität und Kategorie */
    public static function kindOf(array $w): string
    {
        $a = mb_strtolower((string)($w['activity'] ?? '')); $c = (string)($w['category'] ?? '');
        return match (true) {
            (bool)preg_match('/fu(ß|ss)ball|soccer|football/u', $a) => 'fussball',
            (bool)preg_match('/lauf|run|jog|trail/u', $a) => 'lauf',
            $c === 'strength' || (bool)preg_match('/kraft|strength|gym|lyfta|weight/u', $a) => 'kraft',
            $c === 'mobility' || (bool)preg_match('/yoga|mobil|stretch|dehn|pilates/u', $a) => 'yoga',
            (bool)preg_match('/rad|bike|cycl/u', $a) => 'rad',
            default => 'sonst',
        };
    }

    /**
     * Wie reagieren HRV, Ruhepuls und Body Battery am Morgen nach einem Training, und wie lange dauert die Erholung?
     * Erholt = HRV nicht mehr als 0,5 Streuungen unter der Baseline und Ruhepuls nicht mehr als 0,5 darüber.
     * Gezählt werden nur Trainings ohne weiteres Training am Folgetag (sonst wäre die Wirkung vermischt).
     */
    public static function trainingEffects(string $to, int $days = 180): array
    {
        $from = self::addDays($to, -($days - 1));
        $s = Aggregator::series(self::addDays($from, -self::BASE_DAYS), self::addDays($to, 1), ['hrv', 'resting_hr', 'bb_start']);
        $ws = Db::all('SELECT id, activity, category, start_at, duration_min, load_score FROM d3_workouts WHERE start_at >= ? AND start_at < ? + INTERVAL 1 DAY ORDER BY start_at', [$from, $to]);
        $byDay = [];
        foreach ($ws as $w) $byDay[substr($w['start_at'], 0, 10)][] = $w;
        $acc = [];
        foreach ($ws as $w) {
            $d = substr($w['start_at'], 0, 10);
            $k = self::kindOf($w);
            $next = self::addDays($d, 1);
            if (!empty($byDay[$next]) || count($byDay[$d]) > 1) { $acc[$k]['skipped'] = ($acc[$k]['skipped'] ?? 0) + 1; continue; }
            $row = ['day' => $d, 'id' => (int)$w['id']];
            foreach (['hrv', 'resting_hr', 'bb_start'] as $m) {
                $b = self::baseline($s[$m] ?? [], $next);
                $v = $s[$m][$next] ?? null;
                $row[$m] = $v !== null && $b['ready'] ? ['pct' => ($v - $b['median']) / max(1e-9, abs($b['median'])) * 100, 'diff' => $v - $b['median'], 'z' => self::z((float)$v, $b)] : null;
            }
            // Erholungszeit
            $rec = null;
            for ($k2 = 1; $k2 <= 4; $k2++) {
                $dd = self::addDays($d, $k2);
                if ($k2 > 1 && !empty($byDay[self::addDays($d, $k2 - 1)])) break; // neues Training dazwischen
                $bh = self::baseline($s['hrv'] ?? [], $dd); $br = self::baseline($s['resting_hr'] ?? [], $dd);
                $zh = self::z(isset($s['hrv'][$dd]) ? (float)$s['hrv'][$dd] : null, $bh); $zr = self::z(isset($s['resting_hr'][$dd]) ? (float)$s['resting_hr'][$dd] : null, $br);
                if ($zh === null && $zr === null) break;
                if (($zh === null || $zh >= -0.5) && ($zr === null || $zr <= 0.5)) { $rec = $k2; break; }
            }
            $row['recovery_days'] = $rec;
            $acc[$k]['rows'][] = $row;
        }
        $out = [];
        foreach (self::KINDS as $k => $name) {
            $rows = $acc[$k]['rows'] ?? [];
            $n = count($rows);
            $item = ['kind' => $k, 'name' => $name, 'n' => $n, 'skipped' => $acc[$k]['skipped'] ?? 0, 'ready' => $n >= self::EFFECT_MIN];
            if (!$n && !$item['skipped']) continue;
            if ($n >= self::EFFECT_MIN) {
                foreach (['hrv' => 'pct', 'resting_hr' => 'diff', 'bb_start' => 'diff'] as $m => $f) {
                    $vals = array_values(array_filter(array_map(fn($r) => $r[$m][$f] ?? null, $rows), fn($v) => $v !== null));
                    $item[$m] = count($vals) >= self::EFFECT_MIN ? ['median' => round(self::median($vals), 1), 'n' => count($vals)] : null;
                }
                $recs = array_values(array_filter(array_column($rows, 'recovery_days'), fn($v) => $v !== null));
                $item['recovery'] = count($recs) >= self::EFFECT_MIN ? ['median' => self::median($recs), 'n' => count($recs)] : null;
                $parts = [];
                if ($item['hrv']) $parts[] = 'HRV am Morgen danach ' . ($item['hrv']['median'] >= 0 ? '+' : '−') . str_replace('.', ',', (string)abs($item['hrv']['median'])) . ' % zur Baseline';
                if ($item['resting_hr']) $parts[] = 'Ruhepuls ' . ($item['resting_hr']['median'] >= 0 ? '+' : '−') . str_replace('.', ',', (string)abs($item['resting_hr']['median'])) . ' Schläge';
                if ($item['bb_start']) $parts[] = 'Body Battery morgens ' . ($item['bb_start']['median'] >= 0 ? '+' : '−') . abs((int)round($item['bb_start']['median']));
                $item['text'] = $parts ? implode(', ', $parts) . " (Median aus $n Trainings)." : 'Keine Morgenwerte mit Baseline nach diesen Trainings.';
                $item['recovery_text'] = $item['recovery'] ? 'Deine Erholung: meist ' . self::daysTxt($item['recovery']['median']) . ' (' . $item['recovery']['n'] . ' Trainings).' : 'Erholungszeit: zu wenig auswertbare Trainings.';
            } else {
                $item['text'] = "Noch zu wenig Daten ($n von " . self::EFFECT_MIN . ' Trainings ohne Training am Folgetag).';
            }
            $out[] = $item;
        }
        return ['from' => $from, 'to' => $to, 'items' => $out, 'note' => 'Aus deinen eigenen Daten, nicht aus Standardtabellen. Trainings mit einem weiteren Training am Folgetag zählen nicht mit, weil sich die Wirkung sonst vermischt.'];
    }

    private static function daysTxt(float $d): string
    {
        $d = round($d, 1);
        return $d <= 1 ? 'nach 1 Tag' : 'nach ' . str_replace('.', ',', (string)$d) . ' Tagen';
    }
}
