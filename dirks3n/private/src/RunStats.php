<?php
/**
 * Update 16: Läufe – Zeitraum mit Vergleich zum Vorzeitraum, Kennzahlen, Lauftyp-Erkennung (korrigierbar),
 * Easy-Check, Bestzeiten 1/5/10 km, Verbesserungs-Bilanz, Verläufe für Kadenz, Schrittlänge, Höhe, Tempo locker gegen hart.
 * Grundlage: Laeufe::metrics (zwischengespeichert). Was fehlt, steht als „keine Daten“ da.
 */
declare(strict_types=1);

final class RunStats
{
    public const TYPES = ['locker' => 'Locker', 'dauerlauf' => 'Dauerlauf', 'tempo' => 'Tempo', 'intervall' => 'Intervall', 'lang' => 'Langer Lauf', 'wettkampf' => 'Wettkampf/Spiel'];
    public const PERIODS = ['7t' => 7, '4w' => 28, '3m' => 91, '6m' => 182, 'jahr' => 365, 'alles' => 3650];

    public static function overrides(): array
    {
        $o = Settings::get('run_types', []);
        return is_array($o) ? $o : [];
    }

    public static function setType(int $id, string $type): array
    {
        if ($type !== '' && !isset(self::TYPES[$type])) throw new InvalidArgumentException('Unbekannter Lauftyp');
        if (!Workouts::get($id)) throw new InvalidArgumentException('Lauf nicht gefunden');
        $o = self::overrides();
        if ($type === '') unset($o[(string)$id]); else $o[(string)$id] = $type;
        Settings::set('run_types', $o);
        return ['id' => $id, 'type' => $type ?: null];
    }

    /**
     * Lauftyp aus den Kennzahlen. Reihenfolge: Titel (Wettkampf, Intervall), Länge, Pulszonen-Anteile, sonst mittlerer Puls.
     * @return array ['type'|null, 'label', 'auto' => true, 'why']
     */
    public static function classify(array $m, array $zones): array
    {
        $t = mb_strtolower((string)($m['title'] ?? ''));
        $res = fn(?string $type, string $why) => ['type' => $type, 'label' => $type ? self::TYPES[$type] : 'nicht erkennbar', 'auto' => true, 'why' => $why];
        if (preg_match('/wettkampf|rennen|\brace\b|parkrun|marathon|fußball|fussball|spiel|match|10 ?k\b|5 ?k\b/u', $t)) return $res('wettkampf', 'Titel deutet auf Wettkampf oder Spiel.');
        if (preg_match('/intervall|interval|fahrtspiel|fartlek|\d+ ?x ?\d+/u', $t)) return $res('intervall', 'Titel deutet auf Intervalle.');
        $km = (float)($m['km'] ?? 0); $min = (float)($m['min'] ?? 0);
        $z = $m['zones']['hr'] ?? null; $tot = $z ? array_sum($z) : 0;
        if ($tot >= 600) {
            $lo = ($z[0] + $z[1]) / $tot; $mid = $z[2] / $tot; $hi = ($z[3] + $z[4]) / $tot;
            $unsteady = isset($m['decoupling']['steady']) && $m['decoupling']['steady'] === false;
            if ($hi >= 0.15 && $unsteady) return $res('intervall', sprintf('Wechselndes Tempo und %d %% der Zeit in Zone 4 und 5.', round($hi * 100)));
            if ($km >= 16 || $min >= 90) return $res('lang', 'Ab 16 km oder 90 Minuten.');
            if ($mid + $hi >= 0.5) return $res('tempo', sprintf('%d %% der Zeit in Zone 3 bis 5.', round(($mid + $hi) * 100)));
            if ($lo >= 0.75) return $min >= 50 ? $res('dauerlauf', sprintf('%d %% locker, ab 50 Minuten.', round($lo * 100))) : $res('locker', sprintf('%d %% der Zeit in Zone 1 und 2.', round($lo * 100)));
            return $res('dauerlauf', sprintf('Gemischt: %d %% locker, %d %% mittel.', round($lo * 100), round($mid * 100)));
        }
        if ($km >= 16 || $min >= 90) return $res('lang', 'Ab 16 km oder 90 Minuten.');
        $hr = $m['avg_hr'] ?? null;
        if ($hr && ($zones['hr'] ?? null)) {
            $zi = Laeufe::zoneIdx((float)$hr, array_column($zones['hr'], 'from'));
            if ($zi <= 1) return $min >= 50 ? $res('dauerlauf', 'Mittlerer Puls in Zone ' . max(1, $zi + 1) . ', ab 50 Minuten (kein Pulsverlauf).') : $res('locker', 'Mittlerer Puls in Zone ' . max(1, $zi + 1) . ' (kein Pulsverlauf).');
            if ($zi === 2) return $res('dauerlauf', 'Mittlerer Puls in Zone 3 (kein Pulsverlauf).');
            return $res('tempo', 'Mittlerer Puls in Zone ' . ($zi + 1) . ' (kein Pulsverlauf).');
        }
        return $res(null, 'Kein Puls geliefert, Typ nicht erkennbar. Du kannst ihn selbst setzen.');
    }

    /** Typ mit deiner Korrektur */
    public static function typeOf(array $m, array $zones, ?array $ov = null): array
    {
        $ov ??= self::overrides();
        $auto = self::classify($m, $zones);
        $mine = $ov[(string)$m['id']] ?? null;
        if ($mine && isset(self::TYPES[$mine])) return ['type' => $mine, 'label' => self::TYPES[$mine], 'auto' => false, 'why' => 'Von dir gesetzt. Automatisch wäre: ' . $auto['label'] . '.', 'auto_type' => $auto['type']];
        return $auto + ['auto_type' => $auto['type']];
    }

    /** Zeitraum aus Kürzel oder freiem Bereich */
    public static function period(string $key, string $to, ?string $from = null): array
    {
        if ($key === 'frei' && $from) {
            if ($from > $to) [$from, $to] = [$to, $from];
            $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
            return ['key' => 'frei', 'from' => $from, 'to' => $to, 'days' => min(3650, $days)];
        }
        $days = self::PERIODS[$key] ?? 91;
        return ['key' => isset(self::PERIODS[$key]) ? $key : '3m', 'from' => Kern::addDays($to, -$days + 1), 'to' => $to, 'days' => $days];
    }

    private static function list(string $from, string $to): array
    {
        return array_map(fn($w) => Laeufe::metrics($w), Laeufe::runs($from, $to));
    }

    /** Kennzahlen eines Zeitraums */
    public static function kpis(array $ms, int $days): array
    {
        $med = fn($k) => ($v = array_values(array_filter(array_map(fn($m) => $m[$k] ?? null, $ms), fn($x) => $x !== null))) ? Kern::median($v) : null;
        $km = array_sum(array_map(fn($m) => (float)$m['km'], $ms));
        $sec = array_sum(array_map(fn($m) => (float)($m['moving_min'] ?? $m['min']) * 60, $ms));
        $dec = array_values(array_filter(array_map(fn($m) => $m['decoupling']['pct'] ?? null, array_filter($ms, fn($m) => (float)$m['min'] >= 40)), fn($x) => $x !== null));
        $elev = array_sum(array_map(fn($m) => (float)($m['elev_up'] ?? 0), $ms));
        return ['n' => count($ms), 'km' => round($km, 1), 'hours' => round($sec / 3600, 1), 'km_week' => round($km / max(1, $days) * 7, 1),
            'pace_s' => $km > 0 ? (int)round($sec / $km) : null, 'avg_hr' => ($h = $med('avg_hr')) ? (int)round($h) : null, 'ef' => ($e = $med('ef')) ? round($e, 3) : null,
            'decoupling' => $dec ? round(Kern::median($dec), 1) : null, 'elev' => (int)round($elev), 'cadence' => ($c = $med('cadence')) ? (int)round($c) : null];
    }

    /** Bestzeiten im Zeitraum */
    public static function bests(array $ms): array
    {
        $out = [];
        foreach (['1k' => '1 km', '5k' => '5 km', '10k' => '10 km'] as $k => $name) {
            $b = null;
            foreach ($ms as $m) if (isset($m['best'][$k]) && ($b === null || $m['best'][$k] < $b['sec'])) $b = ['sec' => (int)$m['best'][$k], 'id' => $m['id'], 'day' => $m['day']];
            $out[] = ['key' => $k, 'name' => $name] + ($b ? $b + ['time' => Laeufe::timeStr($b['sec'])] : ['sec' => null, 'time' => null]);
        }
        return $out;
    }

    /** Easy-Check: lockere Läufe mit Puls über Zone 2 */
    public static function easyCheck(array $ms, array $types, array $zones): array
    {
        $z2top = isset($zones['hr'][2]['from']) ? (int)$zones['hr'][2]['from'] - 1 : null;
        $easy = array_values(array_filter($ms, fn($m) => in_array($types[$m['id']]['type'] ?? null, ['locker', 'dauerlauf'], true)));
        if (!$easy) return ['n' => 0, 'text' => 'Keine lockeren Läufe im Zeitraum.', 'too_hard' => []];
        if (!$z2top) return ['n' => count($easy), 'text' => 'Zonen fehlen noch, Easy-Check nicht möglich.', 'too_hard' => []];
        $hard = [];
        $checked = 0;
        foreach ($easy as $m) {
            $z = $m['zones']['hr'] ?? null; $tot = $z ? array_sum($z) : 0;
            if ($tot >= 600) { $checked++; $lo = ($z[0] + $z[1]) / $tot; if ($lo < 0.7) $hard[] = ['id' => $m['id'], 'day' => $m['day'], 'why' => sprintf('nur %d %% in Zone 1 und 2', round($lo * 100))]; }
            elseif ($m['avg_hr']) { $checked++; if ($m['avg_hr'] > $z2top) $hard[] = ['id' => $m['id'], 'day' => $m['day'], 'why' => 'Ø Puls ' . $m['avg_hr'] . ' über ' . $z2top]; }
        }
        if (!$checked) return ['n' => count($easy), 'text' => 'Kein Puls zu den lockeren Läufen geliefert.', 'too_hard' => []];
        $ok = $checked - count($hard);
        return ['n' => $checked, 'ok' => $ok, 'pct' => (int)round($ok / $checked * 100), 'z2_top' => $z2top, 'too_hard' => $hard,
            'text' => $hard ? sprintf('%d von %d lockeren Läufen waren wirklich locker. %d zu hart: Tempo rausnehmen, Puls unter %d halten.', $ok, $checked, count($hard), $z2top)
                : sprintf('Alle %d lockeren Läufe waren wirklich locker (Puls bis %d). Gut so.', $checked, $z2top)];
    }

    /** Verbesserungs-Bilanz: je Merkmal verbessert / stagniert / verschlechtert / zu wenige Daten */
    public static function balance(array $tr, array $cur, array $prev, array $bestNow, array $bestPrev, array $vo2): array
    {
        $map = ['besser' => 'verbessert', 'gleich' => 'stagniert', 'schlechter' => 'verschlechtert'];
        $items = [];
        $items[] = ['name' => 'Puls bei festem Tempo', 'verdict' => $tr['fix_pace']['trend'] ? $map[$tr['fix_pace']['trend']['verdict']] : null];
        $items[] = ['name' => 'Tempo bei festem Puls', 'verdict' => $tr['fix_hr']['trend'] ? $map[$tr['fix_hr']['trend']['verdict']] : null];
        $items[] = ['name' => 'Effizienz (EF)', 'verdict' => $tr['ef']['trend'] ? $map[$tr['ef']['trend']['verdict']] : null];
        $cmp = function ($a, $b, bool $lowerBetter, float $tol) use ($map) {
            if ($a === null || $b === null) return null;
            $d = $lowerBetter ? $b - $a : $a - $b;
            return $d > $tol ? 'verbessert' : ($d < -$tol ? 'verschlechtert' : 'stagniert');
        };
        $items[] = ['name' => 'Entkopplung lange Läufe', 'verdict' => $cmp($cur['decoupling'], $prev['decoupling'], true, 1.0)];
        $b5 = fn($l) => ($x = array_values(array_filter($l, fn($b) => $b['key'] === '5k'))) ? $x[0]['sec'] : null;
        $items[] = ['name' => 'Bestzeit 5 km', 'verdict' => $cmp($b5($bestNow), $b5($bestPrev), true, 5)];
        $items[] = ['name' => 'Wochenumfang', 'verdict' => $prev['n'] ? $cmp($cur['km_week'], $prev['km_week'], false, max(1.0, 0.1 * $prev['km_week'])) : null];
        $items[] = ['name' => 'VO2max (Garmin)', 'verdict' => count($vo2) >= 2 ? $cmp(end($vo2)['v'], $vo2[0]['v'], false, 0.5) : null];
        foreach ($items as &$i) $i['verdict'] ??= 'zu wenige Daten';
        unset($i);
        $cnt = array_count_values(array_column($items, 'verdict'));
        return ['items' => $items, 'count' => $cnt,
            'text' => sprintf('%d verbessert, %d stagniert, %d verschlechtert, %d ohne genug Daten.', $cnt['verbessert'] ?? 0, $cnt['stagniert'] ?? 0, $cnt['verschlechtert'] ?? 0, $cnt['zu wenige Daten'] ?? 0)];
    }

    /** Gesamtansicht für den Läufe-Tab */
    public static function view(string $key, string $to, ?string $from = null, ?string $type = null): array
    {
        $p = self::period($key, $to, $from);
        $zones = Zonen::current();
        $ov = self::overrides();
        $ms = self::list($p['from'], $p['to']);
        $prevTo = Kern::addDays($p['from'], -1);
        $prevFrom = Kern::addDays($prevTo, -$p['days'] + 1);
        $pms = $p['key'] === 'alles' ? [] : self::list($prevFrom, $prevTo);
        $types = [];
        foreach (array_merge($ms, $pms) as $m) $types[$m['id']] = self::typeOf($m, $zones, $ov);
        $cur = self::kpis($ms, $p['days']); $prev = self::kpis($pms, $p['days']);
        $tr = Laeufe::trends($p['to'], max(7, $p['days']));
        $bestNow = self::bests($ms); $bestPrev = self::bests($pms);
        $allBest = self::bests(self::list(Kern::addDays($to, -730), $to));
        // Wochen: Tempo locker gegen Tempo hart (Median), Kadenz, Schrittlänge, Höhe
        $wk = [];
        foreach ($ms as $m) {
            $w = TrainStats::monday($m['day']);
            $ty = $types[$m['id']]['type'];
            $pace = $m['gap_s'] ?? $m['pace_s'];
            if ($pace) { if (in_array($ty, ['locker', 'dauerlauf'], true)) $wk[$w]['easy'][] = $pace; elseif (in_array($ty, ['tempo', 'intervall'], true)) $wk[$w]['hard'][] = $pace; }
        }
        ksort($wk);
        $paceWeeks = array_map(fn($w, $v) => ['week' => $w, 'easy' => isset($v['easy']) ? (int)round(Kern::median($v['easy'])) : null, 'hard' => isset($v['hard']) ? (int)round(Kern::median($v['hard'])) : null], array_keys($wk), array_values($wk));
        $pts = fn($k) => array_values(array_filter(array_map(fn($m) => ($m[$k] ?? null) !== null ? ['day' => $m['day'], 'v' => $m[$k], 'id' => $m['id']] : null, array_reverse($ms))));
        $filtered = $type ? array_values(array_filter($ms, fn($m) => ($types[$m['id']]['type'] ?? null) === $type)) : $ms;
        $count = array_count_values(array_map(fn($m) => $types[$m['id']]['type'] ?? 'unbekannt', $ms));
        return [
            'period' => $p, 'prev' => ['from' => $prevFrom, 'to' => $prevTo, 'kpis' => $prev], 'kpis' => $cur,
            'vo2max' => $tr['vo2max'] ? ['now' => end($tr['vo2max'])['v'], 'first' => $tr['vo2max'][0]['v']] : null,
            'trends' => $tr, 'best' => $bestNow, 'best_prev' => $bestPrev, 'best_all' => $allBest,
            'easy' => self::easyCheck($ms, $types, $zones),
            'balance' => self::balance($tr, $cur, $prev, $bestNow, $bestPrev, $tr['vo2max']),
            'pace_weeks' => $paceWeeks, 'cadence' => $pts('cadence'), 'stride' => $pts('stride_cm'), 'elev' => $pts('elev_up'),
            'shoes' => ['have' => false, 'text' => 'Kilometer je Schuh: nicht geliefert. Weder Garmin noch Strava schicken der App bisher die Schuh-Zuordnung.'],
            'types' => self::TYPES, 'type_count' => $count, 'filter' => $type,
            'runs' => array_map(fn($m) => array_intersect_key($m, array_flip(['id', 'day', 'title', 'km', 'min', 'pace', 'gap', 'avg_hr', 'ef', 'decoupling', 'source', 'cadence', 'elev_up'])) + ['rtype' => $types[$m['id']]], array_reverse($filtered)),
        ];
    }

    /** Anteil der Laufzeit je Pulszone in den letzten $days Tagen */
    public static function zoneShare(string $to, int $days = 28): array
    {
        $z = array_fill(0, 5, 0); $n = 0;
        foreach (self::list(Kern::addDays($to, -$days + 1), $to) as $m) {
            if (!($m['zones']['hr'] ?? null)) continue;
            $n++;
            foreach ($m['zones']['hr'] as $i => $sec) $z[$i] += $sec;
        }
        $t = array_sum($z);
        return ['days' => $days, 'runs' => $n, 'min' => array_map(fn($s) => (int)round($s / 60), $z), 'pct' => $t >= 600 ? array_map(fn($s) => (int)round($s / $t * 100), $z) : null,
            'target' => ['10–20', '60–70', 'bis 10', '5–10', 'bis 5'],
            'target_note' => 'Richtwert nach der 80/20-Regel: etwa 80 % der Laufzeit in Zone 1 und 2. Kein fester Wert, eine Orientierung.'];
    }
}
