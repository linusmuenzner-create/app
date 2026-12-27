<?php
declare(strict_types=1);

/**
 * Bereitschafts-Score (0–100) – wird ohne KI berechnet, damit die KI nur noch
 * fertige Zahlen bekommt (spart Kosten) und es auch ohne KI funktioniert.
 */
final class Readiness
{
    private const WEIGHTS = ['hrv' => 0.35, 'sleep' => 0.30, 'rhr' => 0.20, 'load' => 0.15];

    public static function forDay(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $from28 = $d->modify('-28 days')->format('Y-m-d');
        $yesterday = $d->modify('-1 day')->format('Y-m-d');
        $s = Aggregator::series($from28, $day, ['hrv', 'resting_hr', 'sleep_min', 'sleep_deep_min', 'sleep_rem_min', 'training_load', 'training_min', 'strength_min', 'steps']);
        $profile = Settings::profile();

        $components = [];
        $facts = [];

        // --- HRV: heute vs. Schnitt der letzten 7 Tage
        $hrvToday = $s['hrv'][$day] ?? null;
        $hrvBase = self::avgBetween($s['hrv'], $d->modify('-7 days')->format('Y-m-d'), $yesterday);
        if ($hrvToday !== null && $hrvBase !== null) {
            $ratio = $hrvToday / max(1, $hrvBase);
            $components['hrv'] = self::clamp(50 + ($ratio - 1) * 250);
            $facts['hrv'] = ['today' => round($hrvToday), 'baseline7' => round($hrvBase), 'change_pct' => round(($ratio - 1) * 100)];
        } elseif ($hrvToday !== null) {
            $facts['hrv'] = ['today' => round($hrvToday), 'baseline7' => null, 'note' => 'zu wenig Verlauf'];
        }

        // --- Ruhepuls: heute vs. Schnitt 7 Tage (höher = schlechter)
        $rhrToday = $s['resting_hr'][$day] ?? ($s['resting_hr'][$yesterday] ?? null);
        $rhrBase = self::avgBetween($s['resting_hr'], $d->modify('-8 days')->format('Y-m-d'), $d->modify('-1 day')->format('Y-m-d'));
        if ($rhrToday !== null && $rhrBase !== null) {
            $diff = $rhrToday - $rhrBase;
            $components['rhr'] = self::clamp(70 - $diff * 10);
            $facts['resting_hr'] = ['today' => round($rhrToday), 'baseline7' => round($rhrBase), 'diff_bpm' => round($diff, 1)];
        } elseif ($rhrToday !== null) {
            $facts['resting_hr'] = ['today' => round($rhrToday), 'baseline7' => null];
        }

        // --- Schlaf letzte Nacht vs. Ziel
        $sleepMin = $s['sleep_min'][$day] ?? null;
        $target = (float)($profile['sleep_target_h'] ?: 7.5) * 60;
        if ($sleepMin !== null) {
            $components['sleep'] = self::clamp($sleepMin / $target * 100);
            $facts['sleep'] = [
                'hours' => round($sleepMin / 60, 1),
                'minutes' => (int)round($sleepMin),
                'target_h' => round($target / 60, 1),
                'deep_min' => (int)($s['sleep_deep_min'][$day] ?? 0),
                'rem_min' => (int)($s['sleep_rem_min'][$day] ?? 0),
                'avg7_h' => ($a = self::avgBetween($s['sleep_min'], $d->modify('-7 days')->format('Y-m-d'), $yesterday)) ? round($a / 60, 1) : null,
            ];
        }

        // --- Belastung: akut (7 Tage) vs. chronisch (28 Tage)
        $acute = self::sumBetween($s['training_load'], $d->modify('-7 days')->format('Y-m-d'), $yesterday) / 7;
        $chronic = self::sumBetween($s['training_load'], $from28, $yesterday) / 28;
        $acwr = $chronic > 0 ? $acute / $chronic : ($acute > 0 ? 1.5 : 1.0);
        $loadScore = $acwr <= 1.0 ? 90 : ($acwr <= 1.3 ? 75 : ($acwr <= 1.5 ? 50 : 25));
        $yLoad = $s['training_load'][$yesterday] ?? 0;
        if ($yLoad > 70) {
            $loadScore -= 10;
        }
        $components['load'] = self::clamp($loadScore);

        // Trainingstage am Stück und Tage seit letztem Krafttraining
        $streak = 0;
        for ($i = 1; $i <= 14; $i++) {
            $dd = $d->modify("-$i days")->format('Y-m-d');
            if (($s['training_min'][$dd] ?? 0) >= 20) {
                $streak++;
            } else {
                break;
            }
        }
        $daysSinceStrength = null;
        for ($i = 1; $i <= 28; $i++) {
            $dd = $d->modify("-$i days")->format('Y-m-d');
            if (($s['strength_min'][$dd] ?? 0) >= 15) {
                $daysSinceStrength = $i;
                break;
            }
        }
        $facts['load'] = [
            'acute_per_day' => round($acute, 1),
            'chronic_per_day' => round($chronic, 1),
            'acwr' => round($acwr, 2),
            'yesterday_load' => round($yLoad),
            'training_days_in_row' => $streak,
            'days_since_strength' => $daysSinceStrength,
            'training_min_7d' => round(self::sumBetween($s['training_min'], $d->modify('-7 days')->format('Y-m-d'), $yesterday)),
        ];

        // --- Gesamt-Score (fehlende Teile werden herausgerechnet)
        $sum = 0;
        $wsum = 0;
        foreach ($components as $k => $v) {
            $sum += $v * self::WEIGHTS[$k];
            $wsum += self::WEIGHTS[$k];
        }
        $hasBodyData = isset($components['hrv']) || isset($components['sleep']) || isset($components['rhr']);
        $score = ($hasBodyData && $wsum > 0) ? (int)round($sum / $wsum) : null;

        $card = self::present($score, $facts, array_map('intval', $components));
        // Update 15: Score, Status und Karte kommen aus dem neuen Rechenkern (28-Tage-Baseline, alle Eingaben, Teilbereitschaft).
        // Die alten Fakten bleiben für Coach und Tagesentscheidung erhalten.
        if (class_exists('Bereitschaft')) {
            try {
                $b = Bereitschaft::forDay($day);
                $card = self::cardFrom($b);
                $score = $b['score'];
                $components = [];
                foreach ($b['components'] as $c) if ($c['level'] !== null) $components[$c['key']] = $c['score'];
                $facts['bereitschaft'] = ['score' => $b['score'], 'status' => $b['status']['text'], 'missing' => $b['missing'], 'warning' => $b['warning']['title'] ?? null,
                    'teil' => array_filter(['ausdauer' => $b['partial']['ausdauer']['score'] ?? null, 'beweglichkeit' => $b['partial']['beweglichkeit']['score'] ?? null,
                        'kraft' => array_column($b['partial']['kraft']['groups'] ?? [], 'score', 'name')], fn($v) => $v !== null && $v !== [])];
            } catch (Throwable $e) { error_log('Bereitschaft: ' . $e->getMessage()); }
        }
        return [
            'day' => $day,
            'score' => $score,
            // Update 14: die Statuszeile kommt aus allen Kennzahlen und widerspricht ihnen nie
            'label' => $card['status']['text'],
            'components' => array_map('intval', $components),
            'facts' => $facts,
            'card' => $card,
        ];
    }

    /** Stufen der Statuszeile (4 = bestes) */
    public const STATUS = [0 => ['Unvollständig', 'none'], 1 => ['Erholung nötig', 'critical'], 2 => ['Mittel', 'warning'], 3 => ['Gut', 'ok'], 4 => ['Top erholt', 'good']];

    /**
     * Update 14: Anzeige der Bereitschaft. Reine Funktion (ohne Datenbank), damit sie testbar ist.
     * Jede Kennzahl: Name, Wert mit Einheit, Vergleich zu DEINER Baseline, Position auf einer Skala
     * (Baseline in der Mitte, -1 … +1) und eine Bewertung good/warn/bad.
     * Statuszeile: aus dem Score, aber begrenzt durch die Kennzahlen:
     *   Top erholt nur ohne warn/bad · Gut nur ohne bad · Mittel nur mit mindestens einem warn/bad · Erholung nötig nur mit mindestens einem bad.
     * Fehlen Kernwerte (Schlaf und HRV oder Ruhepuls mit Baseline), heißt es „Unvollständig“ und es gibt keinen Score.
     */
    public static function present(?int $score, array $facts, array $components = []): array
    {
        $de = fn(float $v, int $d = 1) => str_replace('.', ',', (string)round($v, $d));
        $pos = fn(float $v) => round(max(-1.0, min(1.0, $v)), 2);
        $m = [];
        // HRV
        $h = $facts['hrv'] ?? null;
        if ($h && isset($h['today'])) {
            $b = $h['baseline7'] ?? null;
            $row = ['key' => 'hrv', 'name' => 'HRV', 'value' => (float)$h['today'], 'value_text' => round((float)$h['today']) . ' ms', 'baseline' => $b, 'level' => null, 'pos' => null];
            if ($b) {
                $pct = (int)round(($h['today'] - $b) / max(1, $b) * 100);
                $row['level'] = $pct <= -15 ? 'bad' : ($pct < -5 ? 'warn' : 'good');
                $row['cmp'] = $pct === 0 ? 'genau dein Schnitt (' . round($b) . ' ms)' : ($pct > 0 ? '+' : '−') . abs($pct) . ' % ' . ($pct > 0 ? 'über' : 'unter') . ' deinem Schnitt (' . round($b) . ' ms)';
                $row['pos'] = $pos($pct / 30);
            } else {
                $row['cmp'] = 'Dein Schnitt steht nach 3 Tagen mit Messwerten fest.';
            }
            $m[] = $row;
        } else {
            $m[] = ['key' => 'hrv', 'name' => 'HRV', 'value' => null, 'value_text' => 'fehlt', 'level' => null, 'pos' => null, 'cmp' => 'Kein Messwert für letzte Nacht.'];
        }
        // Ruhepuls
        $r = $facts['resting_hr'] ?? null;
        if ($r && isset($r['today'])) {
            $b = $r['baseline7'] ?? null;
            $row = ['key' => 'rhr', 'name' => 'Ruhepuls', 'value' => (float)$r['today'], 'value_text' => round((float)$r['today']) . ' bpm', 'baseline' => $b, 'level' => null, 'pos' => null];
            if ($b) {
                $diff = (int)round($r['today'] - $b);
                $row['level'] = $diff >= 5 ? 'bad' : ($diff >= 3 ? 'warn' : 'good');
                $row['cmp'] = $diff === 0 ? 'genau dein Schnitt (' . round($b) . ' bpm)' : ($diff > 0 ? '+' : '−') . abs($diff) . ' ' . ($diff > 0 ? 'über' : 'unter') . ' deinem Schnitt (' . round($b) . ' bpm)';
                $row['pos'] = $pos($diff / 8);
            } else {
                $row['cmp'] = 'Dein Schnitt steht nach 3 Tagen mit Messwerten fest.';
            }
            $m[] = $row;
        } else {
            $m[] = ['key' => 'rhr', 'name' => 'Ruhepuls', 'value' => null, 'value_text' => 'fehlt', 'level' => null, 'pos' => null, 'cmp' => 'Kein Messwert für heute.'];
        }
        // Schlaf
        $s = $facts['sleep'] ?? null;
        if ($s && isset($s['hours'])) {
            $hrs = (float)$s['hours'];
            $target = (float)($s['target_h'] ?? 7.5);
            $avg = $s['avg7_h'] ?? null;
            $min = isset($s['minutes']) ? (int)$s['minutes'] : (int)round($hrs * 60); // exakte Minuten, damit es zur Schlaf-Karte passt
            $row = ['key' => 'sleep', 'name' => 'Schlaf', 'value' => $hrs, 'value_text' => intdiv($min, 60) . ' h ' . str_pad((string)($min % 60), 2, '0', STR_PAD_LEFT) . ' min', 'baseline' => $avg, 'target' => $target];
            $row['level'] = $hrs < $target - 1.5 ? 'bad' : ($hrs < $target - 0.5 ? 'warn' : 'good');
            if ($avg) {
                $d = round($hrs - (float)$avg, 1);
                $row['cmp'] = (abs($d) < 0.1 ? 'genau dein Schnitt (' . $de((float)$avg) . ' h)' : ($d > 0 ? '+' : '−') . $de(abs($d)) . ' h ' . ($d > 0 ? 'über' : 'unter') . ' deinem Schnitt (' . $de((float)$avg) . ' h)') . ' · Ziel ' . $de($target) . ' h';
                $row['pos'] = $pos($d / 2);
            } else {
                $row['cmp'] = 'Ziel ' . $de($target) . ' h · dein Schnitt steht nach 3 Nächten fest.';
                $row['pos'] = $pos(($hrs - $target) / 2);
            }
            $m[] = $row;
        } else {
            $m[] = ['key' => 'sleep', 'name' => 'Schlaf', 'value' => null, 'value_text' => 'fehlt', 'level' => null, 'pos' => null, 'cmp' => 'Keine Schlafdaten für letzte Nacht.'];
        }
        // Trainingslast gestern
        $l = $facts['load'] ?? null;
        if ($l) {
            $y = (float)($l['yesterday_load'] ?? 0);
            $chr = (float)($l['chronic_per_day'] ?? 0);
            $acwr = (float)($l['acwr'] ?? 1);
            $none = $y <= 0 && $chr <= 0 && (float)($l['acute_per_day'] ?? 0) <= 0;
            $word = $y <= 0 ? 'keine' : ($y > max(40, $chr * 1.5) ? 'hoch' : ($y < $chr * 0.6 ? 'niedrig' : 'mittel'));
            $row = ['key' => 'load', 'name' => 'Trainingslast gestern', 'value' => $y, 'value_text' => $word . ($y > 0 ? ' · ' . round($y) . ' Punkte' : ''), 'baseline' => $chr ?: null];
            if ($none) {
                $row += ['level' => null, 'pos' => null, 'cmp' => 'Noch keine Trainings mit Belastungswert erfasst.'];
            } else {
                $row['level'] = $acwr > 1.5 ? 'bad' : (($word === 'hoch' || $acwr > 1.3) ? 'warn' : 'good');
                $row['cmp'] = 'Dein Tagesschnitt: ' . round($chr) . ' Punkte · letzte 7 Tage ' . ($acwr > 1.3 ? 'deutlich mehr als' : ($acwr < 0.8 ? 'weniger als' : 'ähnlich wie')) . ' sonst (Faktor ' . $de($acwr, 2) . ')';
                $row['pos'] = $pos(($y - $chr) / max($chr, 30));
            }
            $m[] = $row;
        }
        foreach ($m as &$x) { $x += ['cmp' => '', 'level' => null, 'pos' => null]; }
        unset($x);

        $by = array_column($m, null, 'key');
        $hasBase = fn($k) => isset($by[$k]) && $by[$k]['value'] !== null && $by[$k]['level'] !== null;
        $missing = [];
        if (!isset($by['sleep']) || $by['sleep']['value'] === null) $missing[] = 'Schlaf';
        if (!$hasBase('hrv') && !$hasBase('rhr')) $missing[] = 'HRV oder Ruhepuls (mit 3 Tagen Verlauf)';
        $bad = array_values(array_filter($m, fn($x) => $x['level'] === 'bad'));
        $warn = array_values(array_filter($m, fn($x) => $x['level'] === 'warn'));
        $incomplete = $missing || $score === null;
        $lvl = $incomplete ? 0 : self::statusLevel($score, count($warn), count($bad));
        [$text, $cls] = self::STATUS[$lvl];
        $nameOf = fn($x) => $x['name'] . ' ' . ($x['key'] === 'rhr' ? 'erhöht' : ($x['key'] === 'load' ? 'hoch' : 'niedrig'));
        if ($incomplete) $summary = 'Es fehlt: ' . implode(', ', $missing ?: ['Messwerte']) . '. Ohne diese Werte gibt es keinen Score.';
        elseif ($bad || $warn) $summary = implode(' · ', array_map($nameOf, array_merge($bad, $warn))) . '.';
        else $summary = 'Alle Werte liegen im Bereich deines Schnitts.';
        $parts = [];
        foreach (self::WEIGHTS as $k => $w) {
            if (isset($components[$k])) $parts[] = ['key' => $k, 'name' => ['hrv' => 'HRV', 'sleep' => 'Schlaf', 'rhr' => 'Ruhepuls', 'load' => 'Trainingslast'][$k], 'points' => (int)$components[$k], 'weight' => (int)round($w * 100)];
        }
        return ['score' => $incomplete ? null : $score, 'status' => ['level' => $lvl, 'text' => $text, 'cls' => $cls], 'summary' => $summary,
            'incomplete' => (bool)$incomplete, 'missing' => $missing, 'metrics' => $m, 'parts' => $parts];
    }

    /** Update 15: Karte aus dem neuen Rechenkern (gleiches Format wie present(), plus Teilbereitschaft, Warnung, Gewichte) */
    public static function cardFrom(array $b): array
    {
        $by = array_column($b['components'], null, 'key');
        $pos = fn(?float $v) => $v === null ? null : round(max(-1.0, min(1.0, $v)), 2);
        $m = [];
        foreach (['hrv_night' => ['hrv', 'HRV', 1], 'rhr' => ['rhr', 'Ruhepuls', -1], 'sleep_dur' => ['sleep', 'Schlaf', 0], 'load' => ['load', 'Belastung', 0], 'bb_morning' => ['bb', 'Body Battery', 0]] as $k => [$key, $name, $dir]) {
            $c = $by[$k] ?? null;
            if (!$c) { if ($k !== 'bb_morning' && $k !== 'load') $m[] = ['key' => $key, 'name' => $name, 'value' => null, 'value_text' => 'fehlt', 'level' => null, 'pos' => null, 'cmp' => 'Kein Messwert.']; continue; }
            $p = match ($k) {
                'hrv_night', 'rhr' => $c['z'] !== null ? $pos($c['z'] / 2) : null,
                'sleep_dur' => $pos(($c['score'] - 100) / 25),
                'load' => isset($c['acwr']) ? $pos(($c['acwr'] - 1) / 0.5) : null,
                default => $pos(($c['score'] - 60) / 40),
            };
            $m[] = ['key' => $key, 'name' => $name, 'value' => $c['score'], 'value_text' => $c['value_text'], 'level' => $c['level'], 'pos' => $p, 'cmp' => $c['cmp']];
        }
        $teil = [];
        if (($b['partial']['ausdauer']['score'] ?? null) !== null) $teil[] = ['key' => 'ausdauer', 'name' => 'Ausdauer', 'score' => $b['partial']['ausdauer']['score'], 'text' => $b['partial']['ausdauer']['text']];
        foreach ($b['partial']['kraft']['groups'] ?? [] as $g) if ($g['score'] !== null && in_array($g['key'], ['beine', 'ruecken', 'brust', 'schultern'], true)) $teil[] = ['key' => 'kraft_' . $g['key'], 'name' => $g['name'], 'score' => $g['score'], 'text' => $g['text']];
        if (($b['partial']['beweglichkeit']['score'] ?? null) !== null) $teil[] = ['key' => 'beweglichkeit', 'name' => 'Beweglichkeit', 'score' => $b['partial']['beweglichkeit']['score'], 'text' => $b['partial']['beweglichkeit']['text']];
        return ['score' => $b['score'], 'status' => $b['status'], 'summary' => $b['summary'], 'incomplete' => $b['incomplete'], 'missing' => $b['missing'], 'metrics' => $m,
            'parts' => $b['parts'], 'all' => $b['components'], 'partial' => $teil, 'partial_full' => $b['partial'], 'warning' => $b['warning'], 'weights_version' => $b['weights_version'],
            'how' => 'Jede Eingabe wird mit deiner Baseline verglichen (Median der 28 Tage davor, ab 14 Tagen mit Daten). Fehlende Eingaben werden herausgerechnet, ihr Gewicht verteilt sich auf die anderen.'];
    }

    /** Statusstufe aus Score, begrenzt durch die Bewertungen der Kennzahlen */
    public static function statusLevel(int $score, int $warn, int $bad): int
    {
        $lvl = $score >= 75 ? 4 : ($score >= 60 ? 3 : ($score >= 45 ? 2 : 1));
        if ($bad >= 2) $lvl = min($lvl, 1);
        elseif ($bad === 1) $lvl = min($lvl, 2);
        elseif ($warn > 0) $lvl = min($lvl, 3);
        if ($bad === 0 && $warn === 0) $lvl = max($lvl, 3);
        elseif ($bad === 0) $lvl = max($lvl, 2);
        return $lvl;
    }

    public static function label(?int $score): string
    {
        if ($score === null) {
            return 'Keine Daten';
        }
        return $score >= 75 ? 'Top erholt' : ($score >= 60 ? 'Gut' : ($score >= 45 ? 'Mittel' : 'Erholung nötig'));
    }

    private static function clamp(float $v): float
    {
        return max(0, min(100, $v));
    }

    private static function avgBetween(array $series, string $from, string $to): ?float
    {
        $vals = [];
        foreach ($series as $day => $v) {
            if ($day >= $from && $day <= $to) {
                $vals[] = $v;
            }
        }
        return count($vals) >= 3 ? array_sum($vals) / count($vals) : null;
    }

    private static function sumBetween(array $series, string $from, string $to): float
    {
        $sum = 0.0;
        foreach ($series as $day => $v) {
            if ($day >= $from && $day <= $to) {
                $sum += $v;
            }
        }
        return $sum;
    }
}
