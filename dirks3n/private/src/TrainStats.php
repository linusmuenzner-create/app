<?php
/**
 * Update 16: Training-Tab – Wochenring, Belastung & Erholung (CTL/ATL/TSB), Wochenberichte.
 * Reine Rechnung aus vorhandenen Werten (Tageslast aus d3_daily_metrics, Trainings, Plan). Nichts wird geschätzt,
 * was nicht da ist: fehlt eine Grundlage, steht „keine Daten“ beziehungsweise ein Hinweis, wie viele Tage fehlen.
 */
declare(strict_types=1);

final class TrainStats
{
    public const CTL_DAYS = 42;   // Fitness: Last der letzten 6 Wochen (gleitend)
    public const ATL_DAYS = 7;    // Ermüdung: Last der letzten Woche (gleitend)

    /** Montag der Woche */
    public static function monday(string $day): string
    {
        return date('Y-m-d', strtotime($day) - ((int)date('N', strtotime($day)) - 1) * 86400);
    }

    /** Tageslast (Punkte) von bis, fehlende Tage = 0 ab dem ersten Tag mit Wert */
    public static function dailyLoad(string $from, string $to): array
    {
        $s = Aggregator::series($from, $to, ['training_load'])['training_load'] ?? [];
        $out = []; $started = false;
        for ($d = $from; $d <= $to; $d = Kern::addDays($d, 1)) {
            if (isset($s[$d])) $started = true;
            $out[$d] = $started ? (float)($s[$d] ?? 0) : null;
        }
        return $out;
    }

    /**
     * CTL/ATL/TSB nach dem bekannten Modell (exponentiell gleitende Mittel).
     * @param array $load [day => Last|null] aufsteigend
     * @return array [day => ['ctl','atl','tsb','load']]
     */
    public static function pmc(array $load): array
    {
        $ctl = 0.0; $atl = 0.0; $out = []; $seen = false;
        foreach ($load as $d => $l) {
            if ($l === null && !$seen) continue;
            $seen = true;
            $tsb = $ctl - $atl;                        // Form am Morgen: aus dem Stand von gestern
            $ctl += ((float)$l - $ctl) / self::CTL_DAYS;
            $atl += ((float)$l - $atl) / self::ATL_DAYS;
            $out[$d] = ['load' => (float)$l, 'ctl' => round($ctl, 1), 'atl' => round($atl, 1), 'tsb' => round($tsb, 1)];
        }
        return $out;
    }

    public static function tsbLabel(?float $tsb): array
    {
        if ($tsb === null) return ['level' => null, 'text' => 'keine Daten'];
        if ($tsb > 15) return ['level' => 'warn', 'text' => 'sehr frisch – Form sinkt, wenn das lange so bleibt'];
        if ($tsb > 5) return ['level' => 'ok', 'text' => 'frisch – gut für ein Spiel oder einen Test'];
        if ($tsb >= -10) return ['level' => 'ok', 'text' => 'ausgeglichen'];
        if ($tsb >= -30) return ['level' => 'ok', 'text' => 'produktive Belastung – Erholung im Blick behalten'];
        return ['level' => 'bad', 'text' => 'sehr hohe Ermüdung – Überlastungsgefahr'];
    }

    /** Belastung & Erholung: 12 Wochen CTL/ATL/TSB, Rampe, Erholungszeit */
    public static function load(string $to): array
    {
        $from = Kern::addDays($to, -84 + 1);
        $calcFrom = Kern::addDays($from, -120);
        $load = self::dailyLoad($calcFrom, $to);
        $firstData = null;
        foreach ($load as $d => $l) if ($l !== null) { $firstData = $d; break; }
        $pmc = self::pmc($load);
        $show = array_filter($pmc, fn($k) => $k >= $from, ARRAY_FILTER_USE_KEY);
        $now = $pmc[$to] ?? null;
        $week = $pmc[Kern::addDays($to, -7)] ?? null;
        $histDays = $firstData ? (int)round((strtotime($to) - strtotime($firstData)) / 86400) + 1 : 0;
        $ramp = null;
        if ($now && $week && $histDays >= 28) {
            $diff = round($now['ctl'] - $week['ctl'], 1);
            $pct = $week['ctl'] > 1 ? round($diff / $week['ctl'] * 100) : null;
            $lv = $pct === null ? 'ok' : ($pct > 15 ? 'bad' : ($pct > 8 ? 'warn' : 'ok'));
            $ramp = ['diff' => $diff, 'pct' => $pct, 'level' => $lv,
                'text' => $pct === null ? 'Fitnesswert noch sehr niedrig, Rampe nicht bewertet.'
                    : ($lv === 'bad' ? "Fitnesswert in 7 Tagen um $pct % gestiegen. Faustregel: über 15 % pro Woche ist zu schnell. Diese Woche eher halten."
                    : ($lv === 'warn' ? "Fitnesswert in 7 Tagen um $pct % gestiegen. Noch vertretbar, aber nicht weiter steigern."
                    : ($pct < -10 ? "Fitnesswert in 7 Tagen um " . abs($pct) . ' % gesunken (weniger Training als sonst).' : "Gleichmäßig ($pct % in 7 Tagen)."))) ];
        }
        $rec = self::recovery($to);
        $warm = $histDays < self::CTL_DAYS;
        return [
            'to' => $to, 'from' => $from, 'history_days' => $histDays, 'warmup' => $warm,
            'now' => $now ? $now + ['label' => self::tsbLabel($now['tsb'])] : null,
            'days' => array_map(fn($d, $v) => ['day' => $d] + $v, array_keys($show), array_values($show)),
            'ramp' => $ramp ?? ['level' => null, 'text' => $histDays ? "Erst $histDays Tage Lastdaten, Rampe braucht mindestens 28." : 'Keine Lastdaten.'],
            'recovery' => $rec,
            'how' => "Fitness (CTL) = gleitender Schnitt deiner Tageslast über etwa " . self::CTL_DAYS . " Tage, Ermüdung (ATL) über " . self::ATL_DAYS . " Tage. Form (TSB) = Fitness minus Ermüdung vom Vortag.\nTageslast = Summe der Trainingslast deiner Einheiten (Garmin, sonst aus Dauer und Puls geschätzt).\nOhne mindestens " . self::CTL_DAYS . " Tage Vorlauf ist der Fitnesswert zu niedrig.",
        ];
    }

    /** Erholungszeit: Garmins Angabe der letzten Einheit minus vergangene Zeit. Ohne Angabe: nicht geliefert. */
    public static function recovery(string $day): array
    {
        $rows = Db::all("SELECT id, activity, end_at, details_json FROM d3_workouts WHERE end_at <= ? AND end_at >= ? ORDER BY end_at DESC LIMIT 20",
            [$day . ' 23:59:59', Kern::addDays($day, -4) . ' 00:00:00']);
        $nowTs = $day === date('Y-m-d') ? time() : strtotime($day . ' 23:59:59');
        foreach ($rows as $r) {
            $det = json_decode((string)$r['details_json'], true) ?: [];
            if (!isset($det['recovery_h']) || !is_numeric($det['recovery_h'])) continue;
            $left = (float)$det['recovery_h'] - ($nowTs - strtotime($r['end_at'])) / 3600;
            return ['have' => true, 'hours_left' => max(0, (int)round($left)), 'total_h' => (int)round((float)$det['recovery_h']), 'after' => $r['activity'], 'workout_id' => (int)$r['id'],
                'text' => $left > 0 ? 'Noch etwa ' . (int)round($left) . ' Stunden Erholung nach „' . $r['activity'] . '“ (Garmin).' : 'Erholungszeit nach „' . $r['activity'] . '“ ist abgelaufen (Garmin).'];
        }
        return ['have' => false, 'text' => 'Erholungszeit: nicht geliefert (Garmin hat für die letzten Einheiten keine Angabe geschickt).'];
    }

    /** Wochenring für Training > Heute: erledigt gegen geplant, Last gegen Zielkorridor, 7 Mini-Balken */
    public static function weekRing(string $day): array
    {
        $mon = self::monday($day);
        $load = self::dailyLoad(Kern::addDays($mon, -28), Kern::addDays($mon, 6));
        $days = []; $planned = 0; $done = 0; $sum = 0.0;
        for ($i = 0; $i < 7; $i++) {
            $d = Kern::addDays($mon, $i);
            $tt = $d <= $day ? TrainToday::forDay($d) : ['units' => array_map(fn($u) => $u + ['done' => false], TrainToday::planned($d))];
            $p = count($tt['units']); $k = count(array_filter($tt['units'], fn($u) => !empty($u['done'])));
            $planned += $p; $done += $k;
            $l = $d <= $day ? $load[$d] : null;
            if ($l !== null) $sum += $l;
            $days[] = ['day' => $d, 'wd' => ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][$i], 'planned' => $p, 'done' => $k, 'load' => $l, 'future' => $d > $day, 'today' => $d === $day];
        }
        $prev = [];
        for ($w = 1; $w <= 4; $w++) {
            $vals = []; for ($i = 0; $i < 7; $i++) { $v = $load[Kern::addDays($mon, -7 * $w + $i)] ?? null; if ($v !== null) $vals[] = $v; }
            if (count($vals) >= 5) $prev[] = array_sum($vals);
        }
        $goal = count($prev) >= 2 ? (int)round(array_sum($prev) / count($prev)) : null;
        return ['monday' => $mon, 'days' => $days, 'planned' => $planned, 'done' => $done, 'pct' => $planned ? (int)round($done / $planned * 100) : null,
            'load' => (int)round($sum), 'load_goal' => $goal, 'load_pct' => $goal ? (int)round($sum / max(1, $goal) * 100) : null,
            'load_text' => $goal ? 'Ziel: etwa dein Schnitt der letzten ' . count($prev) . ' Wochen (' . $goal . ' Punkte).' : 'Zielwert fehlt: braucht mindestens 2 Wochen mit Lastdaten.'];
    }

    /** Wochenberichte: die letzten $n vollen oder laufenden Wochen bis $to, neueste zuerst */
    public static function weeks(string $to, int $n = 8): array
    {
        $mon = self::monday($to);
        $first = Kern::addDays($mon, -7 * ($n + 3));
        $load = self::dailyLoad($first, $to);
        $ser = Aggregator::series($first, $to, ['sleep_min', 'hrv', 'resting_hr']);
        $zones = Zonen::current();
        $out = [];
        $weekLoad = [];
        for ($w = $n + 3; $w >= 0; $w--) {
            $m = Kern::addDays($mon, -7 * $w);
            $vals = []; for ($i = 0; $i < 7; $i++) { $v = $load[Kern::addDays($m, $i)] ?? null; if ($v !== null) $vals[] = $v; }
            $weekLoad[$m] = $vals ? array_sum($vals) : null;
        }
        for ($w = 0; $w < $n; $w++) {
            $m = Kern::addDays($mon, -7 * $w);
            $end = min(Kern::addDays($m, 6), $to);
            $list = Aggregator::dedupedWorkouts($m . ' 00:00:00', Kern::addDays($end, 1) . ' 00:00:00');
            $sess = array_values(array_filter($list, fn($x) => (float)$x['duration_min'] >= 15 && $x['category'] !== 'walk' && !preg_match('/gehen|spazier|walk/i', (string)$x['activity'])));
            $min = array_sum(array_map(fn($x) => (float)$x['duration_min'], $sess));
            $runs = array_values(array_filter($list, fn($x) => Aggregator::isRun($x)));
            $km = array_sum(array_map(fn($x) => (float)$x['distance_km'], $runs));
            $zt = array_fill(0, 5, 0);
            foreach ($runs as $r) { $mm = Laeufe::metrics($r); foreach (($mm['zones']['hr'] ?? []) as $i => $s) $zt[$i] += $s; }
            $dist = Laeufe::distribution($zt);
            $planned = 0; $doneDays = 0;
            for ($d = $m; $d <= $end; $d = Kern::addDays($d, 1)) {
                $p = count(TrainToday::planned($d));
                $planned += $p;
                $have = count(array_filter($sess, fn($x) => substr((string)$x['start_at'], 0, 10) === $d));
                $doneDays += min($p, $have);
            }
            $avg = fn($k) => ($v = array_values(array_filter(array_intersect_key($ser[$k] ?? [], array_flip(self::range($m, $end)))))) ? array_sum($v) / count($v) : null;
            $sleep = $avg('sleep_min'); $hrv = $avg('hrv'); $rhr = $avg('resting_hr');
            $prevLoads = array_values(array_filter([$weekLoad[Kern::addDays($m, -7)] ?? null, $weekLoad[Kern::addDays($m, -14)] ?? null, $weekLoad[Kern::addDays($m, -21)] ?? null, $weekLoad[Kern::addDays($m, -28)] ?? null], fn($v) => $v !== null));
            $prevAvg = count($prevLoads) >= 2 ? array_sum($prevLoads) / count($prevLoads) : null;
            $ld = $weekLoad[$m];
            $partial = $end < Kern::addDays($m, 6);
            $facts = ['sessions' => count($sess), 'minutes' => (int)round($min), 'km' => round($km, 1), 'load' => $ld !== null ? (int)round($ld) : null, 'load_prev_avg' => $prevAvg !== null ? (int)round($prevAvg) : null,
                'planned' => $planned, 'planned_done' => $doneDays, 'easy_pct' => $dist['pct']['locker'] ?? null, 'run_min' => (int)round(array_sum($zt) / 60),
                'sleep_h' => $sleep !== null ? round($sleep / 60, 1) : null, 'hrv' => $hrv !== null ? (int)round($hrv) : null, 'resting_hr' => $rhr !== null ? (int)round($rhr) : null];
            $out[] = ['monday' => $m, 'end' => $end, 'partial' => $partial, 'kw' => (int)date('W', strtotime($m)), 'facts' => $facts, 'distribution' => $dist,
                'recommendation' => self::recommend($facts, $partial)];
        }
        return ['to' => $to, 'weeks' => $out];
    }

    private static function range(string $a, string $b): array
    {
        $o = []; for ($d = $a; $d <= $b; $d = Kern::addDays($d, 1)) $o[] = $d; return $o;
    }

    /** Regelbasierte Empfehlung aus den Wochenwerten (keine KI). Gibt Text und die ausgelöste Regel zurück. */
    public static function recommend(array $f, bool $partial = false): array
    {
        if (!$f['sessions'] && !$f['planned']) return ['rule' => 'leer', 'text' => 'Keine Trainings und nichts geplant. Ruhewoche oder fehlende Daten.'];
        $r = [];
        if ($f['load'] !== null && $f['load_prev_avg'] && !$partial && $f['load'] > 1.3 * $f['load_prev_avg'])
            $r[] = ['last_hoch', 'Last ' . round(($f['load'] / $f['load_prev_avg'] - 1) * 100) . ' % über deinem Schnitt der Wochen davor. Nächste Woche halten, nicht weiter steigern.'];
        if ($f['planned'] >= 2 && !$partial && $f['planned_done'] / $f['planned'] < 0.6)
            $r[] = ['plan_voll', $f['planned_done'] . ' von ' . $f['planned'] . ' geplanten Einheiten erledigt. Nächste Woche eine Einheit weniger planen, Pflicht-Termine zuerst.'];
        if ($f['easy_pct'] !== null && $f['run_min'] >= 60 && $f['easy_pct'] < 70)
            $r[] = ['zu_hart', 'Nur ' . $f['easy_pct'] . ' % der Laufzeit locker (Ziel etwa 80 %). Lockere Läufe langsamer laufen.'];
        if ($f['sleep_h'] !== null && $f['sleep_h'] < 7)
            $r[] = ['schlaf', 'Im Schnitt ' . number_format($f['sleep_h'], 1, ',', '') . ' Stunden Schlaf. Schlaf geht vor einer Zusatzeinheit.'];
        if ($f['load'] !== null && $f['load_prev_avg'] && !$partial && $f['load'] < 0.6 * $f['load_prev_avg'] && !$r)
            $r[] = ['last_tief', 'Deutlich weniger Last als sonst. Wenn du dich erholt fühlst, nächste Woche wieder auf dein normales Niveau.'];
        if (!$r) $r[] = ['gleich', $partial ? 'Woche läuft noch. Bisher im Rahmen.' : 'Gleichmäßige Woche. So weitermachen.'];
        return ['rule' => $r[0][0], 'text' => $r[0][1], 'more' => array_map(fn($x) => $x[1], array_slice($r, 1))];
    }

    /**
     * Plan Woche/Monat: je Tag Einheiten (mit Pflicht, Nummer für Verschieben), Last (erledigt), Konflikte; je Woche Summen.
     * Konflikte (Regeln): Zeiten überschneiden sich; harte Einheit am Vortag eines Spiels; drei harte Tage hintereinander.
     */
    public static function planRange(string $from, string $to): array
    {
        $load = self::dailyLoad($from, $to);
        $days = [];
        $today = today();
        for ($d = $from; $d <= $to; $d = Kern::addDays($d, 1)) {
            $units = [];
            $nr = 0;
            foreach (Plan::sessions($d) as $s) {
                if (($s['plan'] ?? null) === null) continue;
                $nr++;
                $p = (array)$s['plan'];
                if (empty($p['train'])) continue;
                $pu = (array)($p['plan_unit'] ?? []);
                if (!empty($pu['skipped'])) continue;
                $units[] = ['nr' => $nr, 'uid' => $s['uid'], 'kind' => (string)($p['kind'] ?? 'Training'), 'title' => trim(($pu['title'] ?? '') ?: (($p['kind'] ?? 'Training') . (!empty($p['focus']) ? ' · ' . $p['focus'] : ''))),
                    'time' => $s['time'] ?? null, 'end' => $s['end'] ?? null, 'duration_min' => (int)($p['duration_min'] ?? 0), 'intensity' => (string)($p['intensity'] ?? ''),
                    'duty' => !empty($pu['duty']) || (int)$s['slot'] < 0, 'movable' => (int)$s['slot'] >= 0 && $d >= $today, 'origin' => $s['origin'] ?? null];
            }
            foreach (TrainToday::planned($d) as $u) if (str_starts_with($u['uid'], 'ev-')) $units[] = $u + ['nr' => null, 'movable' => false];
            $days[$d] = ['day' => $d, 'units' => $units, 'load' => $d <= $today ? $load[$d] : null, 'conflicts' => [], 'match' => (bool)array_filter($units, fn($u) => !empty($u['match']))];
        }
        $hard = fn(array $u) => $u['intensity'] === 'hart' || in_array($u['kind'], ['Intervalle', 'Plyometrik'], true) || !empty($u['match']);
        $keys = array_keys($days);
        foreach ($keys as $i => $d) {
            $us = array_values(array_filter($days[$d]['units'], fn($u) => $u['time'] && $u['end']));
            for ($a = 0; $a < count($us); $a++) for ($b = $a + 1; $b < count($us); $b++)
                if ($us[$a]['time'] < $us[$b]['end'] && $us[$b]['time'] < $us[$a]['end']) $days[$d]['conflicts'][] = '„' . $us[$a]['title'] . '“ und „' . $us[$b]['title'] . '“ überschneiden sich.';
            $next = $keys[$i + 1] ?? null;
            if ($next && $days[$next]['match'] && array_filter($days[$d]['units'], fn($u) => $hard($u) && empty($u['match']) && !$u['duty']))
                $days[$d]['conflicts'][] = 'Harte Einheit am Tag vor dem Spiel. Besser locker oder Ruhe.';
            if ($i >= 2 && array_filter($days[$d]['units'], $hard) && array_filter($days[$keys[$i - 1]]['units'], $hard) && array_filter($days[$keys[$i - 2]]['units'], $hard))
                $days[$d]['conflicts'][] = 'Dritter harter Tag hintereinander.';
        }
        $weeks = [];
        foreach ($days as $d => $x) {
            $m = self::monday($d);
            $weeks[$m] ??= ['monday' => $m, 'load' => 0.0, 'has_load' => false, 'planned' => 0, 'planned_min' => 0, 'duty' => 0];
            if ($x['load'] !== null) { $weeks[$m]['load'] += $x['load']; $weeks[$m]['has_load'] = true; }
            $weeks[$m]['planned'] += count($x['units']);
            $weeks[$m]['planned_min'] += array_sum(array_column($x['units'], 'duration_min'));
            $weeks[$m]['duty'] += count(array_filter($x['units'], fn($u) => $u['duty']));
        }
        $weeks = array_values(array_map(fn($w) => ['load' => $w['has_load'] ? (int)round($w['load']) : null] + $w, $weeks));
        $vals = array_values(array_filter(array_column($days, 'load'), fn($v) => $v !== null && $v > 0));
        $q = $vals ? (function ($v) { sort($v); return [Zonen::percentile($v, 0.33), Zonen::percentile($v, 0.66)]; })($vals) : null;
        foreach ($days as &$x) $x['level'] = $x['load'] === null || $x['load'] <= 0 ? 0 : ($x['load'] <= $q[0] ? 1 : ($x['load'] <= $q[1] ? 2 : 3));
        unset($x);
        $wl = array_values(array_filter(array_column($weeks, 'load'), fn($v) => $v !== null));
        $trend = count($wl) >= 3 ? (end($wl) > 1.1 * $wl[0] ? 'steigend' : (end($wl) < 0.9 * $wl[0] ? 'fallend' : 'gleich')) : null;
        return ['from' => $from, 'to' => $to, 'days' => array_values($days), 'weeks' => $weeks, 'trend' => $trend,
            'drafts' => class_exists('Coach') ? Coach::pendingChanges() : []];
    }
}
