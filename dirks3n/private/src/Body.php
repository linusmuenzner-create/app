<?php
declare(strict_types=1);

/**
 * Update 13 (A4/A5): Tageskennzahlen für den Bereich „Körper“.
 * - Normalwerte (Baselines): Median der 28 Tage VOR dem Tag, erst ab 14 Tagen mit Daten.
 * - Bereitschaft 0–100 mit Gründen; Empfehlung ändert nie den Plan (du entscheidest).
 * - Belastung (7 Tage) zu Grundbelastung (28 Tage) = Steigerung; Schlafschuld gegen 8 h; Muster Lernen/Schlaf ab 14 Punkten.
 * - Fehlende Tage zählen nie als 0: sie werden ausgelassen und als Datenlücke genannt.
 * - Fitness-Alter: Garmin-Wert, eigene Schätzung aus VO2max (Normtabelle) und zweite Formel → als Spanne. Ohne Profil: nichts.
 * Alles sind Schätzungen, keine medizinische Beratung.
 */
final class Body
{
    public const BASE_DAYS = 28;
    public const BASE_MIN = 14;
    public const SLEEP_NEED = 480;
    public const PATTERN_MIN = 14;
    public const WEIGHTS = ['hrv' => 0.35, 'sleep' => 0.30, 'rhr' => 0.20, 'load' => 0.15];
    public const DISCLAIMER = 'Schätzung aus deinen Daten, keine medizinische Beratung.';

    public static function median(array $v): ?float
    {
        $v = array_values(array_filter($v, fn($x) => $x !== null));
        $n = count($v);
        if (!$n) return null;
        sort($v);
        return $n % 2 ? (float)$v[intdiv($n, 2)] : ((float)$v[$n / 2 - 1] + (float)$v[$n / 2]) / 2;
    }

    /** Werte einer Metrik im Zeitraum [from, to] – nur Tage mit Messung */
    private static function vals(array $series, string $from, string $to): array
    {
        return array_filter($series, fn($v, $d) => $d >= $from && $d <= $to, ARRAY_FILTER_USE_BOTH);
    }

    /** Normalwerte: Median der 28 Tage vor $day, nur ab 14 Messtagen */
    public static function baselines(string $day, ?array $s = null): array
    {
        $d = new DateTimeImmutable($day);
        $from = $d->modify('-' . self::BASE_DAYS . ' days')->format('Y-m-d');
        $to = $d->modify('-1 day')->format('Y-m-d');
        $s ??= Aggregator::series($from, $day, ['hrv', 'resting_hr', 'sleep_min', 'steps', 'stress', 'training_load']);
        $out = [];
        foreach (['hrv', 'resting_hr', 'sleep_min', 'steps', 'stress'] as $m) {
            $v = self::vals($s[$m] ?? [], $from, $to);
            $out[$m] = count($v) >= self::BASE_MIN ? ['value' => round(self::median($v), 1), 'n' => count($v)] : ['value' => null, 'n' => count($v), 'note' => 'Normalwert ab ' . self::BASE_MIN . ' Tagen mit Daten (bisher ' . count($v) . ').'];
        }
        return $out;
    }

    /** Belastung: Mittel der letzten 7 und 28 Tage (Trainings-Tage ohne Training = 0, weil dort wirklich nichts war; Tage ohne jede Aufzeichnung fehlen) */
    public static function load(string $day, array $s): array
    {
        $d = new DateTimeImmutable($day);
        $known = array_flip(array_merge(array_keys($s['steps'] ?? []), array_keys($s['sleep_min'] ?? []), array_keys($s['training_load'] ?? []), array_keys($s['resting_hr'] ?? [])));
        $avg = function (int $n) use ($d, $s, $known) {
            $sum = 0.0; $c = 0;
            for ($i = 0; $i < $n; $i++) { $k = $d->modify("-$i days")->format('Y-m-d'); if (!isset($known[$k])) continue; $sum += (float)($s['training_load'][$k] ?? 0); $c++; }
            return $c ? [$sum / $c, $c] : [null, 0];
        };
        [$a, $na] = $avg(7); [$c, $nc] = $avg(28);
        $ramp = ($a !== null && $c !== null && $c > 0 && $nc >= self::BASE_MIN) ? round($a / $c, 2) : null;
        return ['acute' => $a !== null ? round($a, 1) : null, 'chronic' => $c !== null ? round($c, 1) : null, 'ramp' => $ramp, 'days7' => $na, 'days28' => $nc];
    }

    /** Schlafschuld der letzten 14 Nächte gegen 8 h (nur Nächte mit Daten; Überschuss gleicht höchstens aus, nie ins Plus) */
    public static function sleepDebt(string $day, array $s): array
    {
        $d = new DateTimeImmutable($day);
        $debt = 0.0; $n = 0; $missing = 0;
        for ($i = 0; $i < 14; $i++) {
            $k = $d->modify("-$i days")->format('Y-m-d');
            if (!isset($s['sleep_min'][$k])) { $missing++; continue; }
            $debt += self::SLEEP_NEED - (float)$s['sleep_min'][$k]; $n++;
        }
        return ['minutes' => $n ? (int)round(max(0, $debt)) : null, 'nights' => $n, 'missing' => $missing,
            'text' => $n ? ($debt > 30 ? 'Etwa ' . self::hm((int)round($debt)) . ' Schlaf fehlen in den letzten ' . ($n + $missing) . ' Nächten (Ziel 8 h).' : 'Keine nennenswerte Schlafschuld.') . ($missing ? " $missing Nächte ohne Daten sind nicht mitgerechnet." : '') : 'Keine Schlafdaten in den letzten 14 Nächten.'];
    }

    public static function hm(int $min): string
    {
        return intdiv($min, 60) . ' h ' . str_pad((string)($min % 60), 2, '0', STR_PAD_LEFT) . ' min';
    }

    /** Bereitschaft 0–100 mit Gründen */
    public static function readiness(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $s = Aggregator::series($d->modify('-' . (self::BASE_DAYS + 1) . ' days')->format('Y-m-d'), $day, ['hrv', 'resting_hr', 'sleep_min', 'steps', 'stress', 'training_load', 'garmin_readiness', 'sleep_score']);
        $base = self::baselines($day, $s);
        $comp = []; $why = [];
        $hrv = $s['hrv'][$day] ?? null;
        if ($hrv !== null && $base['hrv']['value']) {
            $r = $hrv / $base['hrv']['value'];
            $comp['hrv'] = self::clamp(50 + ($r - 1) * 250);
            $pct = (int)round(($r - 1) * 100);
            $why[] = ['k' => 'hrv', 'text' => 'HRV ' . round($hrv) . ' ms, ' . ($pct === 0 ? 'wie dein Normalwert' : abs($pct) . ' % ' . ($pct > 0 ? 'über' : 'unter') . ' deinem Normalwert') . ' (' . round($base['hrv']['value']) . ' ms).', 'good' => $pct >= -5, 'sev' => $pct <= -15 ? 'bad' : ($pct < -5 ? 'warn' : null)];
        }
        $rhr = $s['resting_hr'][$day] ?? null;
        if ($rhr !== null && $base['resting_hr']['value']) {
            $diff = $rhr - $base['resting_hr']['value'];
            $comp['rhr'] = self::clamp(75 - $diff * 8);
            $why[] = ['k' => 'rhr', 'text' => 'Ruhepuls ' . round($rhr) . ', ' . (abs($diff) < 1 ? 'normal' : round(abs($diff)) . ' Schläge ' . ($diff > 0 ? 'höher' : 'niedriger') . ' als sonst') . '.', 'good' => $diff <= 3, 'sev' => $diff >= 5 ? 'bad' : ($diff > 3 ? 'warn' : null)];
        }
        $sl = $s['sleep_min'][$day] ?? null;
        if ($sl !== null) {
            $comp['sleep'] = self::clamp($sl / self::SLEEP_NEED * 100 - (($s['sleep_score'][$day] ?? null) !== null && $s['sleep_score'][$day] < 50 ? 10 : 0));
            $why[] = ['k' => 'sleep', 'text' => 'Schlaf ' . self::hm((int)$sl) . ' (Ziel 8 h).', 'good' => $sl >= 420, 'sev' => $sl < 360 ? 'bad' : ($sl < 420 ? 'warn' : null)];
        }
        $ld = self::load($day, $s);
        if ($ld['ramp'] !== null) {
            $r = $ld['ramp'];
            $comp['load'] = $r <= 0.8 ? 85 : ($r <= 1.3 ? 80 : ($r <= 1.5 ? 55 : 30));
            $why[] = ['k' => 'load', 'text' => 'Belastung der letzten 7 Tage ' . ($r > 1.3 ? 'deutlich höher als' : ($r < 0.8 ? 'niedriger als' : 'ähnlich wie')) . ' im 4-Wochen-Schnitt (Faktor ' . str_replace('.', ',', (string)$r) . ').', 'good' => $r <= 1.3, 'sev' => $r > 1.5 ? 'bad' : ($r > 1.3 ? 'warn' : null)];
        }
        $debt = self::sleepDebt($day, $s);
        if (!isset($comp['sleep']) && !isset($comp['hrv']) || count($comp) < 2) {
            return ['day' => $day, 'score' => null, 'label' => 'zu wenig Daten', 'reasons' => $why, 'recommendation' => null, 'baselines' => $base, 'load' => $ld, 'sleep_debt' => $debt,
                'garmin' => $s['garmin_readiness'][$day] ?? null, 'note' => 'Für die Bereitschaft brauche ich heute Schlaf oder HRV und mindestens einen weiteren Wert mit Normalwert (ab ' . self::BASE_MIN . ' Tagen).', 'disclaimer' => self::DISCLAIMER];
        }
        $w = array_intersect_key(self::WEIGHTS, $comp);
        $score = (int)round(array_sum(array_map(fn($k) => $comp[$k] * $w[$k], array_keys($w))) / array_sum($w));
        if ($debt['minutes'] !== null && $debt['minutes'] > 300) { $score = max(0, $score - 5); $why[] = ['k' => 'debt', 'text' => $debt['text'], 'good' => false, 'sev' => 'warn']; }
        return ['day' => $day, 'score' => $score, 'label' => self::label($score, $why), 'components' => $comp, 'reasons' => $why,
            'recommendation' => self::recommend($score), 'baselines' => $base, 'load' => $ld, 'sleep_debt' => $debt, 'garmin' => $s['garmin_readiness'][$day] ?? null, 'disclaimer' => self::DISCLAIMER];
    }

    /**
     * Update 14: Statuswort, das den Gründen nie widerspricht.
     * „gut erholt“ nur ohne auffälligen Wert, „eher erschöpft“ nur mit mindestens einem deutlich auffälligen Wert.
     */
    public static function label(int $score, array $why): string
    {
        $bad = count(array_filter($why, fn($w) => ($w['sev'] ?? null) === 'bad'));
        $warn = count(array_filter($why, fn($w) => ($w['sev'] ?? null) === 'warn'));
        $lvl = $score >= 70 ? 3 : ($score >= 50 ? 2 : 1);
        if ($bad >= 2) $lvl = 1; elseif ($bad === 1 || $warn > 0) $lvl = min($lvl, 2);
        if ($bad === 0 && $warn === 0) $lvl = 3; elseif ($bad === 0) $lvl = max($lvl, 2);
        return [1 => 'eher erschöpft', 2 => 'mittel', 3 => 'gut erholt'][$lvl];
    }

    /** Empfehlung – nur ein Vorschlag, der Plan bleibt, wie er ist */
    public static function recommend(int $score): array
    {
        if ($score >= 70) return ['level' => 'normal', 'text' => 'Training wie geplant.'];
        if ($score >= 50) return ['level' => 'locker', 'text' => 'Training wie geplant, Intensität eher locker halten.'];
        return ['level' => 'leicht', 'text' => 'Heute lieber locker oder Mobility. Der Plan bleibt unverändert – du entscheidest.'];
    }

    private static function clamp(float $v): int
    {
        return (int)max(0, min(100, round($v)));
    }

    /** Muster Lernen und Schlaf: Quote richtiger Antworten an Tagen mit ≥ 7 h gegenüber < 7 h – erst ab 14 Tagen mit beidem */
    public static function learnSleepPattern(string $day): array
    {
        if (!Aggregator::hasTable('d3_nw_answers')) return ['ready' => false, 'n' => 0, 'text' => 'Noch keine Lerndaten.'];
        $from = (new DateTimeImmutable($day))->modify('-90 days')->format('Y-m-d');
        $rows = Db::all("SELECT day, SUM(result = 'richtig') ok, COUNT(*) n FROM d3_nw_answers WHERE day BETWEEN ? AND ? GROUP BY day HAVING n >= 5", [$from, $day]);
        $sleep = Aggregator::series($from, $day, ['sleep_min'])['sleep_min'] ?? [];
        $pts = [];
        foreach ($rows as $r) if (isset($sleep[$r['day']])) $pts[] = [(float)$sleep[$r['day']], (int)$r['ok'] / (int)$r['n']];
        if (count($pts) < self::PATTERN_MIN) return ['ready' => false, 'n' => count($pts), 'text' => 'Muster erst ab ' . self::PATTERN_MIN . ' Tagen mit Schlaf- und Lerndaten (bisher ' . count($pts) . ').'];
        $hi = array_filter($pts, fn($p) => $p[0] >= 420); $lo = array_filter($pts, fn($p) => $p[0] < 420);
        $avg = fn($a) => $a ? (int)round(array_sum(array_column($a, 1)) / count($a) * 100) : null;
        $r = self::pearson($pts);
        $text = ($hi && $lo) ? 'An Tagen nach mindestens 7 h Schlaf: ' . $avg($hi) . ' % richtig (' . count($hi) . ' Tage), sonst ' . $avg($lo) . ' % (' . count($lo) . ' Tage).' : 'Fast alle Tage liegen auf einer Seite von 7 h, ein Vergleich ist noch nicht möglich.';
        return ['ready' => true, 'n' => count($pts), 'hi' => $avg($hi), 'lo' => $avg($lo), 'r' => $r, 'text' => $text . ' Das ist ein Zusammenhang, kein Beweis für Ursache und Wirkung.'];
    }

    public static function pearson(array $pts): ?float
    {
        $n = count($pts);
        if ($n < 3) return null;
        $mx = array_sum(array_column($pts, 0)) / $n; $my = array_sum(array_column($pts, 1)) / $n;
        $sxy = $sxx = $syy = 0.0;
        foreach ($pts as [$x, $y]) { $sxy += ($x - $mx) * ($y - $my); $sxx += ($x - $mx) ** 2; $syy += ($y - $my) ** 2; }
        return $sxx > 0 && $syy > 0 ? round($sxy / sqrt($sxx * $syy), 2) : null;
    }

    /** Datenqualität der letzten 14 Tage: Lücken, Quellen */
    public static function quality(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $from = $d->modify('-13 days')->format('Y-m-d');
        $s = Aggregator::series($from, $day, ['sleep_min', 'hrv', 'resting_hr', 'steps']);
        $notes = [];
        foreach (['sleep_min' => 'Schlaf', 'hrv' => 'HRV', 'resting_hr' => 'Ruhepuls', 'steps' => 'Schritte'] as $m => $l) {
            $n = count($s[$m] ?? []);
            if ($n < 14) $notes[] = "$l: an " . (14 - $n) . ' von 14 Tagen keine Daten' . ($n === 0 ? ' (Quelle verbunden?)' : '') . '.';
        }
        $src = Db::all('SELECT source, COUNT(*) n, MAX(end_at) last FROM d3_health_samples WHERE start_at >= ? GROUP BY source ORDER BY n DESC', [$from . ' 00:00:00']);
        return ['notes' => $notes, 'sources' => array_map(fn($r) => ['source' => $r['source'] ?: 'unbekannt', 'n' => (int)$r['n'], 'last' => $r['last']], $src)];
    }

    // ------------------------------------------------------------------ Fitness-Alter (A5)
    public static function norms(): array
    {
        static $n = null;
        return $n ??= (array)json_decode((string)file_get_contents(D3_PRIVATE . '/data/vo2max-normen.json'), true);
    }

    /** Alter, bei dem der Norm-Mittelwert der VO2max entspricht (linear zwischen den Altersgruppen) */
    public static function ageForVo2(float $vo2, string $sex): array
    {
        $n = self::norms();
        $ages = $n['alter_mitte']; $vals = $n[$sex === 'w' ? 'w' : 'm'];
        if ($vo2 >= $vals[0]) return ['age' => $ages[0], 'bound' => 'unter'];
        if ($vo2 <= end($vals)) return ['age' => end($ages), 'bound' => 'ueber'];
        for ($i = 0; $i < count($vals) - 1; $i++) {
            if ($vo2 <= $vals[$i] && $vo2 >= $vals[$i + 1]) {
                $t = ($vals[$i] - $vo2) / max(0.001, $vals[$i] - $vals[$i + 1]);
                return ['age' => (int)round($ages[$i] + $t * ($ages[$i + 1] - $ages[$i])), 'bound' => null];
            }
        }
        return ['age' => null, 'bound' => null];
    }

    /** VO2max ohne Belastungstest (Jackson 1990, mit BMI) */
    public static function vo2Formula(int $age, string $sex, float $bmi, float $trainMinWeek): float
    {
        $par = 1;
        foreach (self::norms()['zweite_formel']['pa_r_aus_training_min_woche'] as [$min, $v]) if ($trainMinWeek >= $min) $par = $v;
        return round(56.363 + 1.921 * $par - 0.381 * $age - 0.754 * $bmi + 10.987 * ($sex === 'w' ? 0 : 1), 1);
    }

    public static function fitnessAge(string $day): array
    {
        $p = Settings::profile();
        $by = (int)($p['birth_year'] ?? 0); $sex = (string)($p['sex'] ?? ''); $h = (float)($p['height_cm'] ?? 0);
        if (!$by || !in_array($sex, ['m', 'w'], true) || $h < 100) return ['ready' => false, 'text' => 'Für das Fitness-Alter brauche ich Geburtsjahr, Geschlecht und Größe (Einstellungen › Profil).'];
        $age = (int)(new DateTimeImmutable($day))->format('Y') - $by;
        $from60 = (new DateTimeImmutable($day))->modify('-60 days')->format('Y-m-d');
        $s = Aggregator::series($from60, $day, ['fitness_age', 'vo2max', 'weight', 'training_min']);
        $last = fn(string $m) => ($s[$m] ?? []) ? [end($s[$m]), array_key_last($s[$m])] : [null, null];
        [$gAge, $gDay] = $last('fitness_age');
        [$vo2, $vDay] = $last('vo2max');
        [$wt] = $last('weight');
        $wt = $wt ?: (float)($p['weight_kg'] ?? 0);
        $est = [];
        if ($gAge !== null) $est[] = ['method' => 'Garmin', 'age' => (int)round($gAge), 'detail' => 'Wert deiner Uhr vom ' . (new DateTimeImmutable($gDay))->format('j.n.')];
        if ($vo2 !== null) { $a = self::ageForVo2((float)$vo2, $sex); $est[] = ['method' => 'VO2max-Normtabelle', 'age' => $a['age'], 'bound' => $a['bound'], 'detail' => 'VO2max ' . round($vo2, 1) . ' vom ' . (new DateTimeImmutable($vDay))->format('j.n.') . ' gegen Referenzwerte (Loe 2013)']; }
        if ($wt > 30) {
            $trainWeek = array_sum(array_slice($s['training_min'] ?? [], -28)) / 4;
            $f = self::vo2Formula($age, $sex, $wt / (($h / 100) ** 2), $trainWeek);
            $a = self::ageForVo2($f, $sex);
            $est[] = ['method' => 'Formel ohne Test', 'age' => $a['age'], 'bound' => $a['bound'], 'detail' => 'Geschätzte VO2max ' . $f . ' aus Alter, BMI und ' . round($trainWeek) . ' Trainingsminuten je Woche (Jackson 1990)'];
        }
        $ages = array_values(array_filter(array_column($est, 'age'), fn($x) => $x !== null));
        if (!$ages) return ['ready' => false, 'age' => $age, 'text' => 'Noch keine VO2max und kein Gewicht vorhanden.'];
        $lo = min($ages); $hi = max($ages);
        $bound = array_filter(array_column($est, 'bound'));
        return ['ready' => true, 'age' => $age, 'low' => $lo, 'high' => $hi, 'estimates' => $est,
            'text' => ($lo === $hi ? "etwa $lo Jahre" : "etwa $lo bis $hi Jahre") . ($bound ? ' (Die Referenztabelle beginnt bei 25 und endet bei 75 Jahren; Werte außerhalb werden an den Rand gesetzt.)' : ''),
            'disclaimer' => self::DISCLAIMER];
    }

    // ------------------------------------------------------------------ Gespeicherte Tageskennzahlen
    public static function refreshDay(string $day): void
    {
        if (!Aggregator::hasTable('d3_tag_kennzahlen')) return;
        try {
            $r = self::readiness($day);
            Db::run('INSERT INTO d3_tag_kennzahlen (day, readiness, sleep_debt_min, load_acute, load_chronic, ramp, data_json, updated_at) VALUES (?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE readiness = VALUES(readiness), sleep_debt_min = VALUES(sleep_debt_min), load_acute = VALUES(load_acute), load_chronic = VALUES(load_chronic), ramp = VALUES(ramp), data_json = VALUES(data_json), updated_at = NOW()',
                [$day, $r['score'], $r['sleep_debt']['minutes'], $r['load']['acute'], $r['load']['chronic'], $r['load']['ramp'], json_encode(['reasons' => $r['reasons'], 'baselines' => $r['baselines']], JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) { app_log('Tageskennzahlen ' . $day . ': ' . $e->getMessage()); }
    }

    /** Alles für die Körper-Seite */
    public static function overview(?string $day = null): array
    {
        $day ??= today();
        $from = (new DateTimeImmutable($day))->modify('-29 days')->format('Y-m-d');
        $trend = Aggregator::series($from, $day, ['hrv', 'resting_hr', 'sleep_min', 'steps', 'training_load', 'weight']);
        // Update 14: Bereitschaft auf „Körper“ und „Heute“ aus EINER Quelle (Readiness::present), damit keine zwei Werte nebeneinanderstehen
        $card = Readiness::forDay($day)['card'];
        $card['recommendation'] = $card['score'] !== null ? self::recommend((int)$card['score']) : null;
        return ['day' => $day, 'readiness' => self::readiness($day), 'readiness_card' => $card, 'fitness_age' => self::fitnessAge($day), 'pattern' => self::learnSleepPattern($day),
            'quality' => self::quality($day), 'trend' => $trend, 'garmin' => GarminSync::light(), 'ingest' => HealthImport::ingestTokenStatus(),
            // Update 14: Favoriten, Befunde und Belastung für die Körper-Übersicht (ein Aufruf)
            'explore' => class_exists('Explore') ? Explore::overview($day) : null];
    }

    // ------------------------------------------------------------------ KI-Freigabe (aggregiert, nicht identifizierend)
    public static function aiAllowed(): bool
    {
        return (bool)Settings::get('ai_health_ok', false);
    }

    /**
     * Vor jedem KI-Aufruf (Tagesentscheidung, Coach): Gesundheitswerte entfernen, wenn nicht freigegeben;
     * sonst durch die gerundeten Wochenwerte aus aiPayload() ersetzen. Die Regel-Logik ohne KI sieht weiter alles (bleibt auf dem Server).
     */
    public static function filterForAi(array $ctx): array
    {
        $allowed = self::aiAllowed();
        $health = $allowed ? self::aiPayload() : 'nicht freigegeben – entscheide ohne Gesundheitswerte (Plan, Kalender, Trainings, Bewertungen)';
        foreach (['readiness', 'readiness_today'] as $k) if (array_key_exists($k, $ctx)) $ctx[$k] = $health;
        unset($ctx['trends'], $ctx['yesterday']);
        if (!$allowed) {
            $strip = function (array $list) { return array_map(function ($w) { if (is_array($w)) unset($w['avg_hr'], $w['hr'], $w['max_hr']); return $w; }, $list); };
            foreach (['recent_workouts', 'recent_runs'] as $k) if (isset($ctx[$k]) && is_array($ctx[$k])) $ctx[$k] = $strip($ctx[$k]);
            if (isset($ctx['training']['last_14d'])) $ctx['training']['last_14d'] = $strip($ctx['training']['last_14d']);
            unset($ctx['run_zones'], $ctx['training']['run_zones']);
        }
        $ctx['gesundheit_freigabe'] = $allowed ? 'ja (nur gerundete Wochenwerte)' : 'nein';
        return $ctx;
    }

    /** Genau das, was an die KI ginge – nur gerundete Wochenwerte, keine Namen, keine Rohdaten, keine Zeitstempel */
    public static function aiPayload(?string $day = null): array
    {
        $day ??= today();
        $r = self::readiness($day);
        $from = (new DateTimeImmutable($day))->modify('-6 days')->format('Y-m-d');
        $s = Aggregator::series($from, $day, ['sleep_min', 'hrv', 'resting_hr', 'steps', 'training_min']);
        $m = fn(string $k, int $dec = 0) => ($s[$k] ?? []) ? round(array_sum($s[$k]) / count($s[$k]), $dec) : null;
        return ['bereitschaft_heute' => $r['score'], 'schlaf_7t_mittel_h' => ($x = $m('sleep_min')) !== null ? round($x / 60, 1) : null, 'hrv_7t_mittel' => $m('hrv'),
            'ruhepuls_7t_mittel' => $m('resting_hr'), 'schritte_7t_mittel' => ($x = $m('steps')) !== null ? (int)(round($x / 500) * 500) : null,
            'training_min_7t' => array_sum($s['training_min'] ?? []), 'belastung_faktor' => $r['load']['ramp'], 'schlafschuld_h' => $r['sleep_debt']['minutes'] !== null ? round($r['sleep_debt']['minutes'] / 60, 1) : null];
    }
}
