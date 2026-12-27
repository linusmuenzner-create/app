<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 2.3: Trainingsbereitschaft 0–100 – das Kernstück.
 * - Eingaben: HRV (Nacht und 7-Tage-Trend), Ruhepuls, Schlafdauer, Schlafqualität, Body Battery morgens, Stress am Vortag,
 *   Belastung akut zu chronisch (EWMA 7 zu 28 Tage), Tage seit hartem Training, Muskelbelastung aus Lyfta (72 h),
 *   Krankheitssignal (SpO2, Atemfrequenz, Hauttemperatur), Schnell-Check (Energie, Muskelkater, Stimmung).
 * - Jede Eingabe wird gegen DEINE Baseline (28 Tage, ab 14 Tagen) bewertet. Fehlt eine Eingabe, wird ihr Gewicht auf die anderen verteilt.
 * - Fehlen Kernwerte (Schlaf und HRV oder Ruhepuls mit Baseline): „Unvollständig“, kein Score.
 * - Statuszeile über Readiness::statusLevel: widerspricht nie den Kennzahlen.
 * - Gewichte: Startwerte aus private/data/bereitschaft-gewichte.json, lernen ab 8 Wochen vorsichtig dazu (Protokoll, zurücksetzbar).
 * - Teilbereitschaft: Ausdauer, Kraft je Muskelgruppe, Beweglichkeit/Verletzungsrisiko.
 * - Warnsignale: mehrere Abweichungen gleichzeitig → „Mögliche Erkrankung oder Überlastung“ (keine Diagnose).
 * - Vorschläge: wie geplant, Intensität senken, Erholung, zusätzliches Training – als Entwurf im Kalender. Pflicht-Einheiten bleiben unverändert.
 */
final class Bereitschaft
{
    public const NAMES = [
        'hrv_night' => 'HRV letzte Nacht', 'hrv_trend' => 'HRV 7-Tage-Trend', 'rhr' => 'Ruhepuls', 'sleep_dur' => 'Schlafdauer', 'sleep_quality' => 'Schlafqualität',
        'bb_morning' => 'Body Battery morgens', 'stress_prev' => 'Stress gestern', 'load' => 'Belastung 7 zu 28 Tage', 'hard' => 'Tage seit hartem Training',
        'muscle' => 'Muskelbelastung (Lyfta, 72 h)', 'illness' => 'Krankheitszeichen', 'check' => 'Dein Schnell-Check',
    ];
    public const DISCLAIMER = 'Schätzung aus deinen Daten, keine medizinische Beratung.';
    public const GROUPS = ['beine' => 'Beine', 'ruecken' => 'Rücken', 'brust' => 'Brust', 'schultern' => 'Schultern', 'arme' => 'Arme', 'rumpf' => 'Rumpf'];

    private static ?array $cfg = null;

    // ================================================================== Gewichte
    public static function config(): array
    {
        if (self::$cfg === null) {
            $j = json_decode((string)@file_get_contents(D3_PRIVATE . '/data/bereitschaft-gewichte.json'), true);
            self::$cfg = is_array($j) && !empty($j['weights']) ? $j : ['weights' => array_fill_keys(array_keys(self::NAMES), 1 / count(self::NAMES)), 'step_max' => 0.02, 'min_weight' => 0.01, 'learn_after_days' => 56, 'learn_min_sessions' => 12];
        }
        return self::$cfg;
    }

    public static function defaults(): array
    {
        return self::config()['weights'];
    }

    /** Aktuelle Gewichte (gelernt oder Startwerte) */
    public static function weights(): array
    {
        $w = (array)(Settings::get('readiness_weights')['weights'] ?? []);
        $def = self::defaults();
        $w = array_intersect_key($w + $def, $def);
        return self::normalize($w);
    }

    public static function normalize(array $w): array
    {
        $s = array_sum($w);
        return $s > 0 ? array_map(fn($v) => round($v / $s, 4), $w) : $w;
    }

    // ================================================================== Bereitschaft
    /**
     * @param array|null $in Testeingaben: ['series' => [...], 'check' => [...], 'workouts' => [...], 'muscle' => [...], 'profile' => [...]]
     */
    public static function compute(string $day, ?array $in = null): array
    {
        $from = Kern::addDays($day, -60);
        $keys = ['hrv', 'resting_hr', 'sleep_min', 'sleep_score', 'sleep_deep_min', 'sleep_rem_min', 'bb_start', 'stress', 'training_load', 'spo2', 'sleep_spo2', 'resp_rate', 'sleep_resp', 'skin_temp', 'steps'];
        $s = $in['series'] ?? Aggregator::series($from, $day, $keys);
        $profile = $in['profile'] ?? Settings::profile();
        $check = array_key_exists('check', (array)$in) ? $in['check'] : self::checkFor($day);
        $workouts = $in['workouts'] ?? Db::all('SELECT id, activity, category, start_at, duration_min, load_score, avg_hr, distance_km FROM d3_workouts WHERE start_at >= ? AND start_at < ? ORDER BY start_at', [$from, $day]);
        $muscle = array_key_exists('muscle', (array)$in) ? $in['muscle'] : (class_exists('Kraft') ? Kraft::fatigue($day) : null);
        $yest = Kern::addDays($day, -1);
        $c = [];
        $val = fn(string $m, string $d) => isset($s[$m][$d]) ? (float)$s[$m][$d] : null;
        $b = fn(string $m) => Kern::baseline($s[$m] ?? [], $day);
        $de = fn($v, $d = 1) => str_replace('.', ',', (string)round((float)$v, $d));

        // HRV letzte Nacht
        $hb = $b('hrv'); $h = $val('hrv', $day);
        if ($h !== null) $c['hrv_night'] = self::fromZ(Kern::z($h, $hb), +1, round($h) . ' ms', $hb, 'ms', $de);
        // HRV 7-Tage-Trend (Mittel der letzten 7 Tage gegen Baseline)
        $last7 = array_values(array_filter(array_map(fn($i) => $val('hrv', Kern::addDays($day, -$i)), range(0, 6)), fn($v) => $v !== null));
        if (count($last7) >= 4 && $hb['ready']) {
            $mean = array_sum($last7) / count($last7);
            $c['hrv_trend'] = self::fromZ(round(($mean - $hb['median']) / $hb['spread'], 2), +1, round($mean) . ' ms im Schnitt (' . count($last7) . ' Tage)', $hb, 'ms', $de);
        }
        // Ruhepuls
        $rb = $b('resting_hr'); $r = $val('resting_hr', $day);
        if ($r !== null) $c['rhr'] = self::fromZ(Kern::z($r, $rb), -1, round($r) . ' bpm', $rb, 'bpm', $de);
        // Schlafdauer gegen Ziel
        $target = (float)($profile['sleep_target_h'] ?? 7.5) * 60;
        $sl = $val('sleep_min', $day);
        if ($sl !== null) $c['sleep_dur'] = ['score' => self::clamp($sl / $target * 100), 'level' => $sl < $target - 90 ? 'bad' : ($sl < $target - 30 ? 'warn' : 'good'),
            'value_text' => Body::hm((int)$sl), 'cmp' => 'Ziel ' . $de($target / 60) . ' h'];
        // Schlafqualität
        $sq = $val('sleep_score', $day);
        if ($sq !== null) $c['sleep_quality'] = ['score' => self::clamp($sq), 'level' => $sq < 50 ? 'bad' : ($sq < 65 ? 'warn' : 'good'), 'value_text' => 'Schlafwert ' . round($sq), 'cmp' => 'von Garmin, 0 bis 100'];
        else {
            $dr = []; foreach ($s['sleep_deep_min'] ?? [] as $d => $v) if (isset($s['sleep_rem_min'][$d])) $dr[$d] = (float)$v + (float)$s['sleep_rem_min'][$d];
            if (isset($dr[$day])) $c['sleep_quality'] = self::fromZ(Kern::z($dr[$day], Kern::baseline($dr, $day)), +1, Body::hm((int)$dr[$day]) . ' Tief- und REM-Schlaf', Kern::baseline($dr, $day), 'min', $de);
        }
        // Body Battery morgens
        $bb = $val('bb_start', $day);
        if ($bb !== null) $c['bb_morning'] = ['score' => self::clamp($bb), 'level' => $bb < 30 ? 'bad' : ($bb < 50 ? 'warn' : 'good'), 'value_text' => (string)round($bb), 'cmp' => 'beim Aufwachen, 0 bis 100'];
        // Stress gestern
        $st = $val('stress', $yest);
        if ($st !== null) $c['stress_prev'] = self::fromZ(Kern::z($st, Kern::baseline($s['stress'] ?? [], $yest)), -1, 'Stress ' . round($st), Kern::baseline($s['stress'] ?? [], $yest), '', $de);
        // Belastung (EWMA 7 zu 28 Tage; Tage mit Aufzeichnung ohne Training zählen als 0)
        $known = array_flip(array_merge(array_keys($s['steps'] ?? []), array_keys($s['sleep_min'] ?? []), array_keys($s['training_load'] ?? [])));
        $knownBefore = array_filter($known, fn($d) => $d < $day, ARRAY_FILTER_USE_KEY);
        $acwr = null;
        if (count(array_filter(array_keys($knownBefore), fn($d) => $d >= Kern::addDays($day, -28))) >= 21) {
            $acute = Kern::ewma($s['training_load'] ?? [], Kern::addDays($day, -60), $yest, 7, $known);
            $chronic = Kern::ewma($s['training_load'] ?? [], Kern::addDays($day, -60), $yest, 28, $known);
            if ($chronic !== null && $chronic > 1) {
                $acwr = round($acute / $chronic, 2);
                $c['load'] = ['score' => $acwr <= 0.8 ? 80 : ($acwr <= 1.3 ? 85 : ($acwr <= 1.5 ? 55 : 30)), 'level' => $acwr > 1.5 ? 'bad' : ($acwr > 1.3 ? 'warn' : 'good'),
                    'value_text' => 'Faktor ' . $de($acwr, 2), 'cmp' => $acwr > 1.3 ? 'deutlich mehr als sonst' : ($acwr < 0.8 ? 'weniger als sonst' : 'im üblichen Bereich'), 'acwr' => $acwr];
            }
        }
        // Tage seit hartem Training
        $hard = self::hardDays($workouts, $day);
        if ($hard['threshold'] !== null) {
            $dh = $hard['days_since'];
            $c['hard'] = ['score' => $dh === null ? 85 : ($dh <= 1 ? 55 : ($dh === 2 ? 75 : 85)), 'level' => $dh !== null && $dh <= 1 ? 'warn' : 'good',
                'value_text' => $dh === null ? 'über 28 Tage' : ($dh === 1 ? 'gestern' : "vor $dh Tagen"), 'cmp' => 'hart = Belastung ab ' . round($hard['threshold']) . ' Punkten'];
        }
        // Muskelbelastung (Lyfta, 72 h)
        if (is_array($muscle) && !empty($muscle['has_data'])) {
            $f = (float)max(array_values($muscle['groups'] ?: [0]));
            $top = $muscle['groups'] ? array_search($f, $muscle['groups'], true) : null;
            $c['muscle'] = ['score' => self::clamp(90 - 60 * $f), 'level' => $f >= 0.7 ? 'bad' : ($f >= 0.4 ? 'warn' : 'good'),
                'value_text' => $f <= 0.05 ? 'erholt' : (self::GROUPS[$top] ?? $top) . ' ' . round($f * 100) . ' % belastet', 'cmp' => 'harte Sätze der letzten 72 Stunden'];
        }
        // Krankheitszeichen
        $ill = self::illness($s, $day);
        if ($ill['checked']) $c['illness'] = ['score' => max(10, 90 - 30 * count($ill['flags'])), 'level' => count($ill['flags']) >= 2 ? 'bad' : (count($ill['flags']) === 1 ? 'warn' : 'good'),
            'value_text' => $ill['flags'] ? implode(', ', array_column($ill['flags'], 'text')) : 'unauffällig', 'cmp' => 'SpO2, Atemfrequenz, Hauttemperatur gegen deine Baseline'];
        // Schnell-Check
        if ($check) {
            $parts = [];
            if (isset($check['energy'])) $parts[] = ((int)$check['energy'] - 1) * 25;
            if (isset($check['soreness'])) $parts[] = (5 - (int)$check['soreness']) * 25;
            if (isset($check['mood'])) $parts[] = ((int)$check['mood'] - 1) * 25;
            if ($parts) { $v = array_sum($parts) / count($parts); $c['check'] = ['score' => self::clamp($v), 'level' => $v < 35 ? 'bad' : ($v < 55 ? 'warn' : 'good'), 'value_text' => self::checkText($check), 'cmp' => 'deine Angabe heute']; }
        }
        foreach ($c as $k => &$x) { $x['key'] = $k; $x['name'] = self::NAMES[$k]; $x['score'] = (int)round($x['score']); }
        unset($x);

        // Kernwerte
        $missing = [];
        if (!isset($c['sleep_dur'])) $missing[] = 'Schlaf letzte Nacht';
        $hrvOk = isset($c['hrv_night']) && $c['hrv_night']['level'] !== null; $rhrOk = isset($c['rhr']) && $c['rhr']['level'] !== null;
        if (!$hrvOk && !$rhrOk) $missing[] = $hb['ready'] || $rb['ready'] ? 'HRV oder Ruhepuls von heute' : 'HRV- oder Ruhepuls-Baseline (' . max($hb['n'], $rb['n']) . ' von ' . Kern::BASE_MIN . ' Tagen)';
        // nur bewertbare Eingaben zählen (ohne Baseline: anzeigen, aber nicht einrechnen)
        $usable = array_filter($c, fn($x) => $x['level'] !== null);
        $w = array_intersect_key(self::weights(), $usable);
        $wn = self::normalize($w);
        $score = null;
        if (!$missing && $wn) $score = (int)round(array_sum(array_map(fn($k) => $usable[$k]['score'] * $wn[$k], array_keys($wn))));
        $warnN = count(array_filter($usable, fn($x) => $x['level'] === 'warn'));
        $badN = count(array_filter($usable, fn($x) => $x['level'] === 'bad'));
        $lvl = $score === null ? 0 : Readiness::statusLevel($score, $warnN, $badN);
        [$stText, $stCls] = Readiness::STATUS[$lvl];
        $parts = [];
        foreach ($wn as $k => $wt) $parts[] = ['key' => $k, 'name' => self::NAMES[$k], 'points' => $usable[$k]['score'], 'weight' => round($wt * 100, 1), 'contrib' => round($usable[$k]['score'] * $wt, 1)];
        usort($parts, fn($a, $b) => $b['weight'] <=> $a['weight']);
        $warning = self::warning($ill, $c);
        $out = ['day' => $day, 'score' => $score, 'incomplete' => $score === null, 'missing' => $missing,
            'status' => ['level' => $lvl, 'text' => $stText, 'cls' => $stCls], 'components' => array_values($c), 'parts' => $parts,
            'acwr' => $acwr, 'hard' => $hard, 'illness' => $ill, 'warning' => $warning, 'check' => $check,
            'summary' => $score === null ? 'Unvollständig. Es fehlt: ' . implode(', ', $missing) . '. Ohne diese Werte gibt es keine Zahl.' : self::summary($usable),
            'weights_version' => (int)(Settings::get('readiness_weights')['version'] ?? 0), 'disclaimer' => self::DISCLAIMER];
        $out['partial'] = self::partial($out, $c, $workouts, $muscle, $day, $check);
        return $out;
    }

    /** z-Wert in Punkte und Bewertung. $dir +1: höher ist besser, -1: niedriger ist besser */
    public static function fromZ(?float $z, int $dir, string $valueText, array $base, string $unit, callable $de): array
    {
        if ($z === null) return ['score' => 75, 'level' => null, 'value_text' => $valueText, 'cmp' => $base['note'] ?? 'Baseline im Aufbau', 'z' => null];
        $e = $z * $dir; // positiv = gut
        $pct = $base['median'] ? (int)round(($e * $dir * $base['spread']) / abs($base['median']) * 100) : 0;
        return ['score' => self::clamp(75 + 15 * $e), 'level' => $e <= -1.5 ? 'bad' : ($e <= -0.75 ? 'warn' : 'good'), 'value_text' => $valueText,
            'cmp' => ($pct === 0 ? 'wie deine Baseline' : ($pct > 0 ? '+' : '−') . abs($pct) . ' % zur Baseline') . ' (' . $de($base['median'], $unit === 'ms' || $unit === 'bpm' ? 0 : 1) . ($unit ? " $unit" : '') . ')', 'z' => $z];
    }

    public static function clamp(float $v): float
    {
        return max(0.0, min(100.0, $v));
    }

    private static function summary(array $c): string
    {
        $bad = array_filter($c, fn($x) => $x['level'] === 'bad'); $warn = array_filter($c, fn($x) => $x['level'] === 'warn');
        if (!$bad && !$warn) return 'Alle Werte liegen im Bereich deiner Baseline.';
        return 'Auffällig: ' . implode(', ', array_map(fn($x) => $x['name'] . ' (' . $x['value_text'] . ')', array_merge($bad, $warn))) . '.';
    }

    /** Harte Trainings: Belastung ab dem 75. Perzentil deiner Trainings der letzten 60 Tage (mindestens 50 Punkte) */
    public static function hardDays(array $workouts, string $day, ?callable $filter = null): array
    {
        $loads = array_values(array_filter(array_map(fn($w) => (float)$w['load_score'], $workouts), fn($v) => $v > 0));
        if (count($loads) < 4) return ['threshold' => null, 'days_since' => null, 'n' => count($loads)];
        sort($loads);
        $thr = max(50.0, $loads[(int)floor(0.75 * (count($loads) - 1))]);
        $last = null;
        foreach ($workouts as $w) if ((float)$w['load_score'] >= $thr && substr($w['start_at'], 0, 10) < $day && (!$filter || $filter($w))) $last = substr($w['start_at'], 0, 10);
        $days = $last ? (int)(new DateTimeImmutable($last))->diff(new DateTimeImmutable($day))->days : null;
        return ['threshold' => $thr, 'days_since' => $days !== null && $days <= 28 ? $days : null, 'last' => $last, 'n' => count($loads)];
    }

    /** Krankheitszeichen gegen die Baseline */
    public static function illness(array $s, string $day): array
    {
        $flags = []; $checked = false;
        $one = function (array $keys, string $dir, float $thr, string $label, string $unit) use ($s, $day, &$flags, &$checked) {
            foreach ($keys as $k) {
                $v = isset($s[$k][$day]) ? (float)$s[$k][$day] : null;
                $b = Kern::baseline($s[$k] ?? [], $day);
                if ($v === null || !$b['ready']) continue;
                $checked = true;
                $d = $v - $b['median'];
                if (($dir === 'up' && $d >= $thr) || ($dir === 'down' && $d <= -$thr)) $flags[] = ['key' => $k, 'text' => $label . ' ' . ($d > 0 ? '+' : '−') . str_replace('.', ',', (string)round(abs($d), 1)) . " $unit", 'diff' => round($d, 2)];
                return;
            }
        };
        $one(['skin_temp'], 'up', 0.5, 'Hauttemperatur', '°C');
        $one(['sleep_spo2', 'spo2'], 'down', 2.0, 'SpO2', '%');
        $one(['sleep_resp', 'resp_rate'], 'up', 1.5, 'Atemfrequenz', '/min');
        return ['checked' => $checked, 'flags' => $flags];
    }

    /** Warnsignal: mehrere Abweichungen gleichzeitig */
    public static function warning(array $ill, array $c): ?array
    {
        $sig = array_column($ill['flags'], 'text');
        if (($c['hrv_night']['z'] ?? null) !== null && $c['hrv_night']['z'] <= -1.5) $sig[] = 'HRV deutlich unter Baseline';
        if (($c['rhr']['z'] ?? null) !== null && $c['rhr']['z'] >= 1.5) $sig[] = 'Ruhepuls deutlich über Baseline';
        if (count($sig) < 2) return null;
        return ['title' => 'Mögliche Erkrankung oder Überlastung, heute locker', 'signals' => $sig,
            'text' => 'Mehrere Werte weichen gleichzeitig ab: ' . implode(', ', $sig) . '. Heute besser nur locker bewegen oder ganz frei. Wenn du dich krank fühlst oder Beschwerden hast, frag einen Arzt. Das ist keine Diagnose.'];
    }

    // ================================================================== Schnell-Check
    public static function checkFor(string $day): ?array
    {
        if (!Aggregator::hasTable('d3_day_log')) return null;
        $r = Db::one('SELECT * FROM d3_day_log WHERE day = ?', [$day]);
        if (!$r) return null;
        $o = [];
        foreach (['energy', 'mood', 'soreness'] as $k) if (isset($r[$k]) && $r[$k] !== null) $o[$k] = (int)$r[$k];
        if (!empty($r['sore_where'])) $o['sore_where'] = (string)$r['sore_where'];
        return $o ?: null;
    }

    public static function checkText(array $c): string
    {
        $t = [];
        if (isset($c['energy'])) $t[] = 'Energie ' . $c['energy'] . '/5';
        if (isset($c['soreness'])) $t[] = 'Muskelkater ' . $c['soreness'] . '/5' . (!empty($c['sore_where']) ? ' (' . (self::GROUPS[$c['sore_where']] ?? $c['sore_where']) . ')' : '');
        if (isset($c['mood'])) $t[] = 'Stimmung ' . $c['mood'] . '/5';
        return implode(', ', $t);
    }

    // ================================================================== Teilbereitschaft
    public static function partial(array $r, array $c, array $workouts, ?array $muscle, string $day, ?array $check): array
    {
        $w = self::weights();
        $mix = function (array $keys) use ($c, $w): ?int {
            $u = array_filter(array_intersect_key($c, array_flip($keys)), fn($x) => $x['level'] !== null);
            if (!$u) return null;
            $ww = self::normalize(array_intersect_key($w, $u));
            return (int)round(array_sum(array_map(fn($k) => $u[$k]['score'] * $ww[$k], array_keys($ww))));
        };
        $out = [];
        if ($r['incomplete']) {
            return ['ausdauer' => ['score' => null, 'text' => 'Unvollständig'], 'kraft' => ['score' => null, 'groups' => [], 'text' => 'Unvollständig'], 'beweglichkeit' => ['score' => null, 'text' => 'Unvollständig']];
        }
        // Ausdauer: Herz und Schlaf, Belastung, harte Ausdauereinheiten
        $cardio = self::hardDays($workouts, $day, fn($x) => in_array(Kern::kindOf($x), ['lauf', 'fussball', 'rad'], true));
        $cc = $c;
        if ($cardio['threshold'] !== null) {
            $dh = $cardio['days_since'];
            $cc['hard'] = ['score' => $dh === null ? 85 : ($dh <= 1 ? 50 : ($dh === 2 ? 72 : 85)), 'level' => $dh !== null && $dh <= 1 ? 'warn' : 'good'];
        }
        $w2 = $w; $c2 = $cc;
        $u = array_filter(array_intersect_key($c2, array_flip(['hrv_night', 'hrv_trend', 'rhr', 'sleep_dur', 'load', 'hard', 'illness', 'check', 'bb_morning'])), fn($x) => $x['level'] !== null);
        $ww = self::normalize(array_intersect_key($w2, $u));
        $aus = $ww ? (int)round(array_sum(array_map(fn($k) => $u[$k]['score'] * $ww[$k], array_keys($ww)))) : null;
        $out['ausdauer'] = ['score' => $aus, 'text' => $cardio['days_since'] !== null ? 'Letzte harte Ausdauereinheit ' . ($cardio['days_since'] === 1 ? 'gestern' : 'vor ' . $cardio['days_since'] . ' Tagen') . '.' : 'Keine harte Ausdauereinheit in den letzten 28 Tagen.'];
        // Kraft je Muskelgruppe: allgemeiner Zustand, begrenzt durch die Belastung der Gruppe
        $sys = $mix(['hrv_night', 'rhr', 'sleep_dur', 'sleep_quality', 'illness', 'check']);
        $legs = self::legLoad($workouts, $day);
        $groups = [];
        foreach (self::GROUPS as $g => $name) {
            $f = (float)($muscle['groups'][$g] ?? 0);
            if ($g === 'beine') $f = min(1.0, $f + $legs['fatigue']);
            if ($check && ($check['soreness'] ?? 0) >= 4 && (($check['sore_where'] ?? '') === $g || ($check['sore_where'] ?? '') === 'ganz')) $f = max($f, 0.5);
            $sc = $sys === null ? null : (int)round(min($sys, 100 - 60 * $f));
            $groups[] = ['key' => $g, 'name' => $name, 'score' => $sc, 'fatigue' => round($f, 2), 'hard_sets_72h' => $muscle['sets'][$g] ?? 0,
                'text' => $f <= 0.05 ? 'erholt' : round($f * 100) . ' % belastet' . ($g === 'beine' && $legs['fatigue'] > 0 ? ' (inkl. Laufen/Fußball)' : '')];
        }
        $out['kraft'] = ['score' => $groups ? min(array_column($groups, 'score')) : null, 'groups' => $groups,
            'text' => !empty($muscle['has_data']) ? 'Aus deinen harten Sätzen der letzten 72 Stunden (Lyfta) und dem allgemeinen Zustand.' : 'Noch keine Kraftdaten aus Lyfta: nur allgemeiner Zustand und Laufbelastung.'];
        // Beweglichkeit / Verletzungsrisiko
        $sc = 90; $why = [];
        $acwr = $r['acwr'];
        if ($acwr !== null && $acwr > 1.5) { $sc -= 30; $why[] = 'Belastung stark gestiegen (Faktor ' . str_replace('.', ',', (string)$acwr) . ')'; }
        elseif ($acwr !== null && $acwr > 1.3) { $sc -= 15; $why[] = 'Belastung gestiegen (Faktor ' . str_replace('.', ',', (string)$acwr) . ')'; }
        $streak = 0;
        $byDay = []; foreach ($workouts as $x) $byDay[substr($x['start_at'], 0, 10)] = true;
        for ($i = 1; $i <= 14 && isset($byDay[Kern::addDays($day, -$i)]); $i++) $streak++;
        if ($streak >= 6) { $sc -= 20; $why[] = "$streak Trainingstage am Stück"; } elseif ($streak >= 4) { $sc -= 10; $why[] = "$streak Trainingstage am Stück"; }
        if ($check && ($check['soreness'] ?? 0) >= 4) { $sc -= 15; $why[] = 'starker Muskelkater'; }
        $lastMob = null;
        foreach ($workouts as $x) if (Kern::kindOf($x) === 'yoga') $lastMob = substr($x['start_at'], 0, 10);
        $sinceMob = $lastMob ? (int)(new DateTimeImmutable($lastMob))->diff(new DateTimeImmutable($day))->days : null;
        if ($sinceMob === null || $sinceMob >= 7) { $sc -= 10; $why[] = $sinceMob === null ? 'keine Mobility-Einheit erfasst' : "letzte Mobility vor $sinceMob Tagen"; }
        $legF = $groups[0]['fatigue'] ?? 0;
        if ($legF >= 0.6) { $sc -= 10; $why[] = 'Beine stark belastet'; }
        $sc = max(10, $sc);
        $out['beweglichkeit'] = ['score' => $sc, 'risk' => $sc >= 75 ? 'niedrig' : ($sc >= 55 ? 'mittel' : 'erhöht'), 'reasons' => $why,
            'text' => 'Verletzungsrisiko ' . ($sc >= 75 ? 'niedrig' : ($sc >= 55 ? 'mittel' : 'erhöht')) . ($why ? ': ' . implode(', ', $why) . '.' : '.')];
        return $out;
    }

    /** Beinbelastung aus Läufen und Fußball der letzten 48 Stunden (0 bis 0,5) */
    public static function legLoad(array $workouts, string $day): array
    {
        $sum = 0.0;
        $from = (new DateTimeImmutable($day))->modify('-48 hours');
        foreach ($workouts as $w) {
            if (!in_array(Kern::kindOf($w), ['lauf', 'fussball'], true)) continue;
            $t = new DateTimeImmutable($w['start_at']);
            if ($t < $from || substr($w['start_at'], 0, 10) >= $day) continue;
            $hours = ((new DateTimeImmutable($day . ' 07:00'))->getTimestamp() - $t->getTimestamp()) / 3600;
            $sum += (float)$w['load_score'] * exp(-max(0, $hours) / 36);
        }
        return ['fatigue' => round(min(0.5, $sum / 200), 2), 'load' => round($sum)];
    }

    // ================================================================== Speichern, Verlauf
    public static function snapshot(string $day, array $r): void
    {
        if (!Aggregator::hasTable('d3_readiness_days')) return;
        $comp = [];
        foreach ($r['components'] as $x) if ($x['level'] !== null) $comp[$x['key']] = $x['score'];
        Db::run('INSERT INTO d3_readiness_days (day, score, comp_json, weights_ver) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE score = VALUES(score), comp_json = VALUES(comp_json), weights_ver = VALUES(weights_ver)',
            [$day, $r['score'], json_encode($comp), $r['weights_version']]);
    }

    public static function forDay(string $day): array
    {
        $r = self::compute($day);
        if ($day <= today()) { try { self::snapshot($day, $r); } catch (Throwable) {} }
        return $r;
    }

    /** Fehlende Tage der letzten $days Tage nachrechnen (höchstens $max pro Aufruf, für den Cronjob) */
    public static function backfill(string $to, int $days = 180, int $max = 20): int
    {
        if (!Aggregator::hasTable('d3_readiness_days')) return 0;
        $have = array_flip(array_column(Db::all('SELECT day FROM d3_readiness_days WHERE day > ? - INTERVAL ? DAY', [$to, $days]), 'day'));
        $n = 0;
        for ($i = 1; $i <= $days && $n < $max; $i++) {
            $d = Kern::addDays($to, -$i);
            if (isset($have[$d])) continue;
            self::snapshot($d, self::compute($d)); $n++;
        }
        return $n;
    }

    public static function history(string $to, int $days = 90): array
    {
        if (!Aggregator::hasTable('d3_readiness_days')) return [];
        return array_map(fn($x) => ['day' => $x['day'], 'score' => $x['score'] !== null ? (int)$x['score'] : null], Db::all('SELECT day, score FROM d3_readiness_days WHERE day > ? - INTERVAL ? DAY AND day <= ? ORDER BY day', [$to, $days, $to]));
    }

    // ================================================================== Lernende Gewichte
    /** Qualität einer Trainingseinheit: Läufe über den Effizienzfaktor (Tempo je Pulsschlag), Kraft über das geschätzte 1RM, jeweils gegen deine eigene Baseline */
    public static function sessionQuality(string $from, string $to): array
    {
        $q = [];
        $runs = Db::all("SELECT start_at, duration_min, distance_km, avg_hr, activity, category FROM d3_workouts WHERE start_at >= ? AND start_at < ? + INTERVAL 1 DAY AND distance_km > 0.5 AND avg_hr > 60 ORDER BY start_at", [$from, $to]);
        $ef = [];
        foreach ($runs as $w) if (Kern::kindOf($w) === 'lauf' && (float)$w['duration_min'] > 0) $ef[substr($w['start_at'], 0, 10)] = (float)$w['distance_km'] * 1000 / (float)$w['duration_min'] / (float)$w['avg_hr'];
        if (count($ef) >= 6) { $m = Kern::median($ef); $sd = max(1e-6, (float)Kern::mad($ef)); foreach ($ef as $d => $v) $q[$d] = ($v - $m) / $sd; }
        if (class_exists('Kraft')) foreach (Kraft::sessionQuality($from, $to) as $d => $v) $q[$d] ??= $v;
        ksort($q);
        return $q;
    }

    /**
     * Ein vorsichtiger Lernschritt. Höchstens einmal pro Woche. Ab 8 Wochen Bereitschaftsdaten und 12 bewertbaren Trainings.
     * Für jede Eingabe: Rangkorrelation ihres Morgenwerts mit der Qualität der Einheit am selben Tag.
     * Zielgewicht = Startgewicht × (1 + 2 × ρ), mindestens 30 % des Startgewichts. Schritt höchstens ±0,02.
     */
    public static function learn(string $today, bool $force = false, ?array $snap = null, ?array $quality = null): array
    {
        $cfg = self::config();
        $state = (array)Settings::get('readiness_weights', []);
        if (!$force && !empty($state['learned_at']) && $state['learned_at'] > Kern::addDays($today, -7)) return ['done' => false, 'reason' => 'Letzter Lernschritt vor weniger als 7 Tagen.'];
        if ($snap === null) {
            $snap = [];
            if (Aggregator::hasTable('d3_readiness_days')) foreach (Db::all('SELECT day, comp_json FROM d3_readiness_days WHERE score IS NOT NULL AND day > ? - INTERVAL 180 DAY AND day <= ?', [$today, $today]) as $x) $snap[$x['day']] = json_decode((string)$x['comp_json'], true) ?: [];
        }
        $need = (int)$cfg['learn_after_days'];
        if (count($snap) < $need) return ['done' => false, 'reason' => 'Lernen startet ab ' . $need . ' Tagen mit Bereitschaft (bisher ' . count($snap) . ').'];
        $quality ??= self::sessionQuality(Kern::addDays($today, -180), $today);
        $days = array_values(array_intersect(array_keys($quality), array_keys($snap)));
        if (count($days) < (int)$cfg['learn_min_sessions']) return ['done' => false, 'reason' => 'Lernen braucht ' . $cfg['learn_min_sessions'] . ' bewertbare Trainings mit Bereitschaft am Morgen (bisher ' . count($days) . ').'];
        $def = self::defaults(); $cur = self::weights(); $step = (float)$cfg['step_max']; $minW = (float)$cfg['min_weight'];
        $rhos = []; $targets = $cur;
        foreach ($def as $k => $d0) {
            $xs = []; $ys = [];
            foreach ($days as $d) if (isset($snap[$d][$k])) { $xs[] = (float)$snap[$d][$k]; $ys[] = (float)$quality[$d]; }
            if (count($xs) < 10) continue;
            $rho = Kern::spearman($xs, $ys);
            if ($rho === null) continue;
            $rhos[$k] = ['rho' => round($rho, 3), 'n' => count($xs)];
            $targets[$k] = max(0.3 * $d0, $d0 * (1 + 2 * $rho));
        }
        if (!$rhos) return ['done' => false, 'reason' => 'Keine Eingabe hat genug gemeinsame Tage mit bewerteten Trainings.'];
        // Ziele auf dieselbe Summe bringen wie die aktuellen Gewichte der geprüften Eingaben
        $sumCur = array_sum(array_intersect_key($cur, $rhos)); $sumT = array_sum(array_intersect_key($targets, $rhos));
        $new = $cur; $changes = [];
        foreach ($rhos as $k => $info) {
            $t = $targets[$k] * ($sumT > 0 ? $sumCur / $sumT : 1);
            $new[$k] = max($minW, $cur[$k] + max(-$step, min($step, $t - $cur[$k])));
        }
        $new = self::normalize($new);
        foreach ($new as $k => $v) if (abs($v - $cur[$k]) >= 0.001) $changes[] = ['key' => $k, 'name' => self::NAMES[$k], 'from' => $cur[$k], 'to' => $v, 'rho' => $rhos[$k]['rho'] ?? null, 'n' => $rhos[$k]['n'] ?? null];
        $ver = (int)($state['version'] ?? 0) + 1;
        Settings::set('readiness_weights', ['weights' => $new, 'version' => $ver, 'learned_at' => $today]);
        self::log(['at' => $today, 'kind' => 'gelernt', 'version' => $ver, 'sessions' => count($days), 'changes' => $changes,
            'text' => $changes ? count($changes) . ' Gewichte angepasst (aus ' . count($days) . ' Trainings).' : 'Keine Änderung nötig.']);
        return ['done' => true, 'version' => $ver, 'changes' => $changes, 'weights' => $new, 'rhos' => $rhos];
    }

    public static function reset(): array
    {
        $ver = (int)(Settings::get('readiness_weights')['version'] ?? 0) + 1;
        Settings::set('readiness_weights', ['weights' => self::defaults(), 'version' => $ver, 'learned_at' => null]);
        self::log(['at' => today(), 'kind' => 'zurückgesetzt', 'version' => $ver, 'changes' => [], 'text' => 'Gewichte auf die Startwerte zurückgesetzt.']);
        return self::weightsInfo();
    }

    private static function log(array $e): void
    {
        $l = (array)Settings::get('readiness_weight_log', []);
        array_unshift($l, $e);
        Settings::set('readiness_weight_log', array_slice($l, 0, 60));
    }

    public static function weightsInfo(): array
    {
        $cur = self::weights(); $def = self::normalize(self::defaults()); $st = (array)Settings::get('readiness_weights', []);
        $rows = [];
        foreach ($def as $k => $d) $rows[] = ['key' => $k, 'name' => self::NAMES[$k], 'default' => round($d * 100, 1), 'current' => round($cur[$k] * 100, 1)];
        return ['rows' => $rows, 'version' => (int)($st['version'] ?? 0), 'learned_at' => $st['learned_at'] ?? null, 'log' => (array)Settings::get('readiness_weight_log', []),
            'rules' => 'Startwerte stehen in private/data/bereitschaft-gewichte.json. Ab ' . self::config()['learn_after_days'] . ' Tagen prüft die App einmal pro Woche, welche Eingaben bei dir die Qualität der folgenden Einheit am besten vorhersagen (Läufe: Tempo je Pulsschlag; Kraft: geschätztes 1RM). Jedes Gewicht ändert sich dann um höchstens ' . str_replace('.', ',', (string)(self::config()['step_max'] * 100)) . ' Prozentpunkte.'];
    }

    // ================================================================== Trainingsvorschläge
    public const MODES = ['wie_geplant' => 'Wie geplant', 'senken' => 'Intensität senken', 'erholung' => 'Erholung oder Mobility', 'zusatz' => 'Zusätzliches Training', 'pflicht' => 'Pflicht-Einheit wie geplant', 'frei' => 'Kein Training geplant', 'offen' => 'Ohne Bereitschaft keine Empfehlung'];

    /**
     * Vorschlag für den Tag. $plan: geplante Einheiten heute (title, minutes, duty, hard, legs), $tomorrow: Pflicht morgen?
     * Rein, damit testbar: alle Eingaben kommen von außen.
     */
    public static function advise(array $r, array $plan, array $tomorrow, array $ctx): array
    {
        $score = $r['score'];
        $duty = array_values(array_filter($plan, fn($p) => !empty($p['duty'])));
        $own = array_values(array_filter($plan, fn($p) => empty($p['duty'])));
        $tDuty = array_values(array_filter($tomorrow, fn($p) => !empty($p['duty'])));
        $notes = [];
        if ($tDuty) $notes[] = 'Morgen steht eine Pflicht-Einheit an (' . $tDuty[0]['title'] . '). Heute deshalb kein harter Beintag und keine Intervalle.';
        if ($score === null) return ['mode' => 'offen', 'label' => self::MODES['offen'], 'text' => 'Es fehlen Kernwerte. Trainiere nach Gefühl. Pflicht-Einheiten bleiben wie geplant.', 'notes' => $notes, 'draft' => null];
        $warn = $r['warning'];
        if ($duty) {
            $text = 'Die Pflicht-Einheit aus dem Vereinsplan bleibt unverändert.';
            if ($warn || $score < 45) $text .= ' Deine Werte sind heute schwach: Hör auf deinen Körper und sag dem Trainer Bescheid, wenn es dir nicht gut geht.';
            return ['mode' => 'pflicht', 'label' => self::MODES['pflicht'], 'text' => $text, 'notes' => $notes, 'draft' => null];
        }
        if ($warn || $score < 45) {
            return ['mode' => 'erholung', 'label' => self::MODES['erholung'], 'text' => ($warn ? $warn['title'] . '. ' : '') . 'Heute locker: 20 Minuten Mobility oder ein Spaziergang.' . ($own ? ' Das geplante „' . $own[0]['title'] . '“ besser verschieben.' : ''),
                'notes' => $notes, 'draft' => ['kind' => 'mobility', 'title' => 'Mobility (Vorschlag)', 'minutes' => 20, 'reason' => 'Bereitschaft ' . $score . ($warn ? ', mehrere Warnsignale' : '')]];
        }
        if ($own && ($score < 60 || ($r['acwr'] ?? 0) > 1.5)) {
            $p = $own[0]; $min = (int)($p['minutes'] ?? 60); $new = max(20, (int)(round($min * 0.67 / 5) * 5));
            return ['mode' => 'senken', 'label' => self::MODES['senken'], 'text' => "Vorschlag: $new statt $min Minuten, locker in Zone 2.", 'notes' => $notes,
                'draft' => ['kind' => 'locker', 'title' => $p['title'] . ' locker (Vorschlag)', 'minutes' => $new, 'reason' => 'Bereitschaft ' . $score . (($r['acwr'] ?? 0) > 1.5 ? ', Belastung stark gestiegen' : ''), 'replaces' => $p['title']]];
        }
        if ($own) return ['mode' => 'wie_geplant', 'label' => self::MODES['wie_geplant'], 'text' => 'Deine Werte passen zum Plan.', 'notes' => $notes, 'draft' => null];
        // Zusatz nur bei hoher Bereitschaft und Wochenbelastung unter Ziel
        $week = (float)($ctx['week_load'] ?? 0); $target = (float)($ctx['week_target'] ?? 0);
        if ($score >= 75 && $target > 0 && $week < $target * 0.9) {
            $pick = self::pickExtra($ctx, (bool)$tDuty);
            return ['mode' => 'zusatz', 'label' => self::MODES['zusatz'], 'text' => 'Du bist gut erholt und liegst diese Woche unter deinem Ziel (' . round($week) . ' von ' . round($target) . ' Punkten). Vorschlag: ' . $pick['title'] . '. ' . $pick['why'],
                'notes' => $notes, 'draft' => $pick + ['reason' => 'Bereitschaft ' . $score . ', Wochenbelastung ' . round($week) . ' von ' . round($target)]];
        }
        return ['mode' => 'frei', 'label' => self::MODES['frei'], 'text' => $score >= 60 ? 'Kein Training geplant. Lockere Bewegung tut gut.' : 'Kein Training geplant, und das passt zu deinen Werten.', 'notes' => $notes, 'draft' => null];
    }

    /** Welche Art fehlt? lange Ausdauer, Intervalle, Kraft für zu wenig trainierte Muskelgruppe, Mobility */
    public static function pickExtra(array $ctx, bool $dutyTomorrow): array
    {
        if (empty($ctx['long_run_10d'])) return ['kind' => 'lang', 'title' => 'Langer lockerer Lauf (60 Minuten, Zone 2)', 'minutes' => 60, 'why' => 'In den letzten 10 Tagen war kein Lauf über 60 Minuten dabei.'];
        if (empty($ctx['hard_run_7d']) && !$dutyTomorrow) return ['kind' => 'intervalle', 'title' => 'Intervalle (6 × 3 Minuten Zone 4, 45 Minuten gesamt)', 'minutes' => 45, 'why' => 'Diese Woche gab es noch keine harte Laufeinheit.'];
        $weak = $ctx['weak_group'] ?? null;
        if ($weak && !($dutyTomorrow && $weak === 'beine')) return ['kind' => 'kraft', 'group' => $weak, 'title' => 'Kraft ' . (self::GROUPS[$weak] ?? $weak) . ' (45 Minuten)', 'minutes' => 45, 'why' => (self::GROUPS[$weak] ?? $weak) . ' hat diese Woche die wenigsten harten Sätze (' . (int)($ctx['weak_sets'] ?? 0) . ').'];
        return ['kind' => 'mobility', 'title' => 'Mobility (25 Minuten)', 'minutes' => 25, 'why' => 'Ausdauer und Kraft sind diese Woche abgedeckt.'];
    }

    /** Vorschlag für heute mit allen Daten aus der App, Entwurf im Kalender anlegen (einmal pro Tag und Art) */
    public static function suggestion(string $day, ?array $r = null): array
    {
        $r ??= self::forDay($day);
        $plan = self::planned($day); $tomorrow = self::planned(Kern::addDays($day, 1));
        $ctx = self::weekContext($day);
        $a = self::advise($r, $plan, $tomorrow, $ctx);
        $a['plan'] = $plan; $a['ctx'] = $ctx;
        $a['drafts'] = self::drafts($day);
        if ($a['draft'] && $day >= today() && Aggregator::hasTable('d3_suggestions')) {
            $exists = Db::value('SELECT id FROM d3_suggestions WHERE day = ? AND kind = ?', [$day, $a['draft']['kind']]);
            if (!$exists) {
                $slot = self::freeSlot($day, (int)$a['draft']['minutes']);
                if ($slot) {
                    Db::run('INSERT INTO d3_suggestions (day, kind, title, start_at, end_at, reason, mode) VALUES (?,?,?,?,?,?,?)',
                        [$day, $a['draft']['kind'], mb_substr($a['draft']['title'], 0, 160), $slot[0], $slot[1], mb_substr($a['draft']['reason'] . '. ' . $a['text'], 0, 500), $a['mode']]);
                    $a['drafts'] = self::drafts($day);
                } else $a['notes'][] = 'Kein freier Platz im Kalender für den Vorschlag.';
            }
        }
        return $a;
    }

    /** Geplante Einheiten des Tags: Pflicht-Einheiten (Vereinsplan) und eigene Trainings im Kalender */
    public static function planned(string $day): array
    {
        $out = [];
        if (class_exists('ClubPlan') && ClubPlan::available()) foreach (ClubPlan::unitsForDay($day) as $u) {
            $out[] = ['title' => $u['def']['title'] ?? 'Einheit', 'minutes' => (int)($u['def']['minutes'] ?? 60), 'duty' => !empty($u['duty']), 'hard' => !empty($u['def']['hard']), 'source' => 'verein'];
        }
        foreach (Calendar::eventsForDay($day) as $e) {
            if (in_array($e['origin'], ['duty', 'study'], true) || !empty($e['all_day'])) continue;
            if (!in_array($e['category'], ['football_training', 'football_match', 'sport'], true)) continue;
            $min = (int)round((strtotime($e['end_at']) - strtotime($e['start_at'])) / 60);
            $out[] = ['title' => $e['title'], 'minutes' => $min, 'duty' => str_starts_with($e['category'], 'football'), 'hard' => $e['category'] === 'football_match', 'source' => 'kalender'];
        }
        return $out;
    }

    /** Wochenbelastung (letzte 7 Tage) gegen Ziel (chronische Belastung × 7) und welche Trainingsart fehlt */
    public static function weekContext(string $day): array
    {
        $s = Aggregator::series(Kern::addDays($day, -60), Kern::addDays($day, -1), ['training_load', 'steps', 'sleep_min']);
        $known = array_flip(array_merge(array_keys($s['steps'] ?? []), array_keys($s['sleep_min'] ?? []), array_keys($s['training_load'] ?? [])));
        $chronic = Kern::ewma($s['training_load'] ?? [], Kern::addDays($day, -60), Kern::addDays($day, -1), 28, $known);
        $week = 0.0; for ($i = 1; $i <= 7; $i++) $week += (float)($s['training_load'][Kern::addDays($day, -$i)] ?? 0);
        $ws = Db::all('SELECT activity, category, start_at, duration_min, load_score, avg_hr FROM d3_workouts WHERE start_at >= ? AND start_at < ?', [Kern::addDays($day, -10), $day]);
        $runs = array_filter($ws, fn($w) => Kern::kindOf($w) === 'lauf');
        $hard = self::hardDays(Db::all('SELECT activity, category, start_at, load_score FROM d3_workouts WHERE start_at >= ? AND start_at < ?', [Kern::addDays($day, -60), $day]), $day, fn($w) => Kern::kindOf($w) === 'lauf');
        $ctx = ['week_load' => round($week), 'week_target' => $chronic !== null ? round($chronic * 7) : 0,
            'long_run_10d' => (bool)array_filter($runs, fn($w) => (float)$w['duration_min'] >= 60),
            'hard_run_7d' => $hard['days_since'] !== null && $hard['days_since'] <= 7];
        if (class_exists('Kraft')) {
            $sets = Kraft::weekHardSets($day);
            if ($sets['has_data']) { asort($sets['groups']); $k = array_key_first($sets['groups']); $ctx['weak_group'] = $k; $ctx['weak_sets'] = $sets['groups'][$k]; }
        }
        return $ctx;
    }

    /** Freier Platz zwischen 7 und 21 Uhr, bevorzugt ab 17 Uhr, nicht über Termine und Lernblöcke */
    public static function freeSlot(string $day, int $minutes, ?array $busy = null): ?array
    {
        if ($busy === null) {
            $busy = [];
            foreach (Calendar::eventsForDay($day) as $e) if (empty($e['all_day'])) $busy[] = [strtotime($e['start_at']) - 15 * 60, strtotime($e['end_at']) + 15 * 60];
            if (class_exists('TmsPlan')) foreach ((array)TmsPlan::day($day) as $s) if (!empty($s['time'])) { $t = strtotime("$day {$s['time']}"); $busy[] = [$t, $t + 60 * (int)$s['minutes']]; }
        }
        $now = time();
        $prefs = [17, 18, 16, 19, 15, 12, 10, 8, 20, 7, 9, 11, 13, 14];
        foreach ($prefs as $h) {
            foreach ([0, 30] as $m) {
                $a = strtotime(sprintf('%s %02d:%02d', $day, $h, $m)); $b = $a + $minutes * 60;
                if ($b > strtotime("$day 21:30") || $a < $now) continue;
                $free = true;
                foreach ($busy as [$x, $y]) if ($a < $y && $b > $x) { $free = false; break; }
                if ($free) return [date('Y-m-d H:i:s', $a), date('Y-m-d H:i:s', $b)];
            }
        }
        return null;
    }

    public static function drafts(string $day): array
    {
        if (!Aggregator::hasTable('d3_suggestions')) return [];
        return array_map(fn($x) => ['id' => (int)$x['id'], 'kind' => $x['kind'], 'title' => $x['title'], 'start_at' => $x['start_at'], 'end_at' => $x['end_at'], 'reason' => $x['reason'], 'status' => $x['status'], 'event_id' => $x['event_id'] !== null ? (int)$x['event_id'] : null],
            Db::all('SELECT * FROM d3_suggestions WHERE day = ? ORDER BY id', [$day]));
    }

    /** Entwurf annehmen (→ Termin im Kalender, verschiebbar) oder ablehnen. Pflicht-Einheiten werden nie angefasst. */
    public static function decide(int $id, bool $accept): array
    {
        $s = Db::one('SELECT * FROM d3_suggestions WHERE id = ?', [$id]);
        if (!$s) throw new InvalidArgumentException('Vorschlag nicht gefunden.');
        if ($s['status'] !== 'entwurf') throw new InvalidArgumentException('Über diesen Vorschlag wurde schon entschieden.');
        $eventId = null;
        if ($accept) {
            $ev = Calendar::save(['title' => preg_replace('/\s*\(Vorschlag\)$/u', '', (string)$s['title']), 'day' => substr($s['start_at'], 0, 10), 'from' => substr($s['start_at'], 11, 5), 'to' => substr($s['end_at'], 11, 5),
                'category' => 'sport', 'fixed' => 0, 'notes' => mb_substr((string)$s['reason'], 0, 480)], 'coach');
            $eventId = (int)($ev['id'] ?? 0) ?: null;
        }
        Db::run('UPDATE d3_suggestions SET status = ?, event_id = ?, decided_at = NOW() WHERE id = ?', [$accept ? 'angenommen' : 'abgelehnt', $eventId, $id]);
        return ['id' => $id, 'status' => $accept ? 'angenommen' : 'abgelehnt', 'event_id' => $eventId];
    }
}
