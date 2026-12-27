<?php
/**
 * Update 16: Ziele (Mehr > Coach > Ziele) – VO2max, Gewicht, Körperfett, Fußball-Rückrunde, TMSnat.
 * Ehrlich: Ziele bleiben als Wunsch gespeichert, die Einordnung sagt klar, was realistisch ist.
 * Rechnet nur mit gemessenen Werten (Garmin, Waage, Profil). Fehlt ein Wert, steht „keine Daten“ da.
 * Für die KI (Coach) nur zusammengefasst und Gesundheitswerte nur mit Freigabe „KI darf meine Gesundheitskennzahlen sehen“.
 */
declare(strict_types=1);

final class Zielbild
{
    public const DEFAULTS = ['vo2max' => 80.0, 'weight' => 85.0, 'body_fat' => 11.0, 'tms_date' => '2027-05-08'];
    /** Jährliche VO2max-Steigerung in Prozent bei bereits trainierten Menschen (vorsichtig, wahrscheinlich, ehrgeizig) */
    public const VO2_PATHS = ['vorsichtig' => 3.0, 'wahrscheinlich' => 6.0, 'ehrgeizig' => 10.0];
    /** Zunahme fettfreie Masse in kg pro Monat (fortgeschrittener Anfänger): vorsichtig, wahrscheinlich, ehrgeizig */
    public const LEAN_PATHS = ['vorsichtig' => 0.25, 'wahrscheinlich' => 0.4, 'ehrgeizig' => 0.6];

    public static function targets(): array
    {
        $t = Settings::get('goals16', []);
        $t = is_array($t) ? $t : [];
        return ['vo2max' => isset($t['vo2max']) ? (float)$t['vo2max'] : self::DEFAULTS['vo2max'], 'weight' => isset($t['weight']) ? (float)$t['weight'] : self::DEFAULTS['weight'],
            'body_fat' => isset($t['body_fat']) ? (float)$t['body_fat'] : self::DEFAULTS['body_fat'], 'tms_date' => (string)($t['tms_date'] ?? self::DEFAULTS['tms_date']),
            'football_restart' => $t['football_restart'] ?? null];
    }

    public static function save(array $in): array
    {
        $t = self::targets();
        $num = function ($v, float $min, float $max, string $what) {
            if ($v === null || $v === '') return null;
            $f = (float)str_replace(',', '.', (string)$v);
            if ($f < $min || $f > $max) throw new InvalidArgumentException("$what muss zwischen $min und $max liegen.");
            return round($f, 1);
        };
        if (array_key_exists('vo2max', $in)) $t['vo2max'] = $num($in['vo2max'], 20, 95, 'VO2max-Ziel') ?? $t['vo2max'];
        if (array_key_exists('weight', $in)) $t['weight'] = $num($in['weight'], 40, 160, 'Zielgewicht') ?? $t['weight'];
        if (array_key_exists('body_fat', $in)) $t['body_fat'] = $num($in['body_fat'], 4, 40, 'Körperfett-Ziel') ?? $t['body_fat'];
        if (array_key_exists('football_restart', $in)) {
            $r = (string)($in['football_restart'] ?? '');
            if ($r !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $r) || !strtotime($r))) throw new InvalidArgumentException('Rückrundenstart: Datum ungültig.');
            $t['football_restart'] = $r ?: null;
        }
        if (array_key_exists('tms_date', $in) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['tms_date'])) $t['tms_date'] = (string)$in['tms_date'];
        Settings::set('goals16', $t);
        if (class_exists('CoachContext')) CoachContext::invalidate();
        return $t;
    }

    private static function latest(string $metric, string $day, int $days = 120): ?array
    {
        $s = Aggregator::series(Kern::addDays($day, -$days), $day, [$metric])[$metric] ?? [];
        if (!$s) return null;
        $d = array_key_last($s);
        return ['value' => (float)$s[$d], 'day' => $d, 'series' => $s];
    }

    /** VO2max: Stand, Einordnung, drei Wege für 12 Monate */
    public static function vo2(array $t, string $day): array
    {
        $cur = self::latest('vo2max', $day, 180);
        $target = $t['vo2max'];
        $out = ['target' => $target, 'now' => $cur['value'] ?? null, 'now_day' => $cur['day'] ?? null,
            'class' => self::vo2Class($target),
            'honest' => $target >= 75 ? "VO2max $target liegt im Bereich von Weltklasse-Ausdauersportlern (Langstrecke, Langlauf). Für fast alle Menschen ist das auch mit perfektem Training nicht erreichbar, weil die Obergrenze zu großen Teilen genetisch ist. Dein Wunsch bleibt gespeichert, der Coach plant aber mit dem realistischen Weg."
                : ($target >= 65 ? "VO2max $target ist ein sehr hoher Wert (gut trainierte Leistungssportler). Möglich, aber nur mit Jahren gezielten Ausdauertrainings." : "VO2max $target ist ein erreichbares Ziel.")];
        if (!$cur) return $out + ['paths' => [], 'trend' => null, 'text' => 'VO2max: nicht geliefert. Garmin schickt den Wert nach Läufen mit Puls und GPS.'];
        $now = $cur['value'];
        $paths = [];
        foreach (self::VO2_PATHS as $k => $pct) {
            $v12 = round($now * (1 + $pct / 100), 1);
            $years = $target > $now ? log($target / $now) / log(1 + $pct / 100) : 0;
            $paths[] = ['name' => $k, 'pct_year' => $pct, 'in_12m' => $v12, 'years_to_target' => $target > $now ? round($years, 1) : 0,
                'text' => $target > $now ? sprintf('%s (%s %% pro Jahr): in 12 Monaten etwa %s. Rechnerisch %s Jahre bis %s, in der Praxis flacht die Kurve vorher ab.', ucfirst($k), number_format($pct, 0), number_format($v12, 1, ',', ''), number_format($years, 1, ',', ''), number_format($target, 0)) : 'Ziel schon erreicht.'];
        }
        // eigener Trend: Veränderung der letzten 90 Tage (erstes gegen letztes Drittel)
        $pts = array_map(fn($d, $v) => ['day' => $d, 'v' => $v], array_keys($cur['series']), array_values($cur['series']));
        $tr = Laeufe::trend(array_values(array_filter($pts, fn($p) => $p['day'] >= Kern::addDays($day, -90))), 'up');
        return $out + ['paths' => $paths, 'trend' => $tr, 'realistic_12m' => $paths[1]['in_12m'],
            'text' => sprintf('Aktuell %s (Garmin, %s). Wahrscheinlich in 12 Monaten: etwa %s.', number_format($now, 1, ',', ''), date('d.m.', strtotime($cur['day'])), number_format($paths[1]['in_12m'], 1, ',', ''))];
    }

    public static function vo2Class(float $v): string
    {
        return $v >= 75 ? 'Weltklasse' : ($v >= 65 ? 'Leistungssport' : ($v >= 55 ? 'sehr gut' : ($v >= 45 ? 'gut' : ($v >= 38 ? 'durchschnittlich' : 'unterdurchschnittlich'))));
    }

    /** Körper: Gewicht, Körperfett, fettfreie Masse, Monate bis zum Ziel */
    public static function body(array $t, string $day): array
    {
        $w = self::latest('weight', $day, 60);
        $bf = self::latest('body_fat', $day, 60);
        $prof = (array)Settings::get('profile', []);
        $weight = $w['value'] ?? (isset($prof['weight_kg']) && $prof['weight_kg'] ? (float)$prof['weight_kg'] : null);
        $wSrc = $w ? 'Waage, ' . date('d.m.', strtotime($w['day'])) : ($weight !== null ? 'Profil (keine Messung)' : null);
        $leanTarget = round($t['weight'] * (1 - $t['body_fat'] / 100), 1);
        $fatTarget = round($t['weight'] * $t['body_fat'] / 100, 1);
        $out = ['weight' => $weight, 'weight_source' => $wSrc, 'body_fat' => $bf['value'] ?? null, 'body_fat_day' => $bf['day'] ?? null,
            'target_weight' => $t['weight'], 'target_bf' => $t['body_fat'], 'target_lean' => $leanTarget, 'target_fat' => $fatTarget,
            'warning' => 'Körperfett-Messungen mit Waagen (Bioimpedanz) schwanken um 3 bis 5 Prozentpunkte, je nach Wasserhaushalt, Uhrzeit und Essen. Immer unter gleichen Bedingungen messen (morgens, nüchtern, nach der Toilette) und nur den Trend über Wochen ansehen.'];
        if ($weight === null) return $out + ['lean' => null, 'text' => 'Gewicht: keine Daten. Trag es im Profil ein oder verbinde eine Waage.', 'paths' => []];
        if ($bf === null) return $out + ['lean' => null, 'paths' => [],
            'text' => sprintf('Gewicht %s kg (%s). Körperfett: keine Daten. Ohne Körperfett lässt sich die fettfreie Masse nicht berechnen. Für %s kg bei %s %% bräuchtest du %s kg fettfreie Masse.', self::n($weight), $wSrc, self::n($t['weight']), self::n($t['body_fat']), self::n($leanTarget))];
        $lean = round($weight * (1 - $bf['value'] / 100), 1);
        $need = round($leanTarget - $lean, 1);
        $fatNow = round($weight - $lean, 1);
        $paths = [];
        foreach (self::LEAN_PATHS as $k => $perMonth) $paths[] = ['name' => $k, 'kg_month' => $perMonth, 'months' => $need > 0 ? (int)ceil($need / $perMonth) : 0];
        $realism = $need <= 0 ? 'Fettfreie Masse reicht schon, es geht nur um Fett.' : ($need <= 4 ? 'realistisch in etwa einem Jahr' : ($need <= 8 ? 'ehrgeizig, eher zwei Jahre oder mehr' : 'sehr ehrgeizig, mehrere Jahre und nicht für jeden erreichbar'));
        return $out + ['lean' => $lean, 'fat_now' => $fatNow, 'lean_needed' => $need, 'fat_change' => round($fatTarget - $fatNow, 1), 'paths' => $paths, 'realism' => $realism,
            'text' => sprintf('Jetzt: %s kg, %s %% Körperfett, also etwa %s kg fettfreie Masse und %s kg Fett. Ziel: %s kg bei %s %% heißt %s kg fettfreie Masse und %s kg Fett. Dafür %s kg mehr fettfreie Masse und %s kg %s Fett: %s.',
                self::n($weight), self::n($bf['value']), self::n($lean), self::n($fatNow), self::n($t['weight']), self::n($t['body_fat']), self::n($leanTarget), self::n($fatTarget),
                self::n(max(0, $need)), self::n(abs($fatTarget - $fatNow)), $fatTarget < $fatNow ? 'weniger' : 'mehr', $realism)];
    }

    private static function n(float $v): string { return number_format($v, 1, ',', ''); }

    /** Fußball: Rückrundenstart, Trainingstage, Spieltag, Phasen rückwärts vom Start */
    public static function football(array $t, string $day): array
    {
        $f = Calendar::football() ?? [];
        $wd = Calendar::WEEKDAYS ?? [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
        $trainings = array_map(fn($x) => ($wd[$x['weekday']] ?? $x['weekday']) . ' ' . $x['from'] . ($x['to'] ? '–' . $x['to'] : ''), (array)($f['trainings'] ?? []));
        $match = !empty($f['match']) ? ($wd[$f['match']['weekday']] ?? '') . ' ' . $f['match']['from'] : null;
        $restart = $t['football_restart'];
        $open = array_values(array_filter([!$restart ? 'Rückrundenstart' : null, !$trainings ? 'Trainingstage' : null, !$match ? 'Spieltag' : null]));
        $out = ['plays' => $f['plays'] ?? null, 'restart' => $restart, 'trainings' => $trainings, 'match' => $match, 'open' => $open];
        if (!$restart) return $out + ['phase' => null, 'days_left' => null, 'phases' => [], 'text' => 'Rückrundenstart noch nicht eingetragen. Ohne Datum plant der Coach keine Vorbereitungsphase.'];
        $days = (int)round((strtotime($restart) - strtotime($day)) / 86400);
        $phases = self::phases($restart);
        $cur = null;
        foreach ($phases as $p) if ($day >= $p['from'] && $day <= $p['to']) $cur = $p;
        if ($days < 0) $cur = ['key' => 'saison', 'name' => 'Rückrunde läuft', 'focus' => 'Vor Spielen entlasten: Tag vor dem Spiel locker oder frei, zwei Tage davor keine harte Einheit, Tag nach dem Spiel Erholung.', 'from' => $restart, 'to' => null];
        return $out + ['days_left' => $days, 'phase' => $cur, 'phases' => $phases,
            'text' => $days >= 0 ? "Noch $days Tage bis zum Rückrundenstart." . ($cur ? ' Phase: ' . $cur['name'] . '.' : ' Vorbereitung beginnt ' . date('d.m.', strtotime($phases[0]['from'])) . '.') : 'Rückrunde läuft seit ' . (-$days) . ' Tagen.'];
    }

    /** Vorbereitungsphasen rückwärts vom Starttermin */
    public static function phases(string $restart): array
    {
        $def = [['grundlage', 'Grundlage', 12, 6, 'Lockere Ausdauer, Kraft, Beweglichkeit. Umfang langsam steigern.'],
            ['aufbau', 'Aufbau', 6, 2, 'Intervalle, Schnelligkeit, Sprungkraft. Kraft wird schneller und spezifischer.'],
            ['vorbereitung', 'Wettkampfnah', 2, 0, 'Spielformen, Sprints, kurze harte Reize. In der letzten Woche Umfang deutlich senken (Entlastung).']];
        return array_map(fn($p) => ['key' => $p[0], 'name' => $p[1], 'from' => Kern::addDays($restart, -7 * $p[2]), 'to' => Kern::addDays($restart, -7 * $p[3] - 1), 'focus' => $p[4]], $def);
    }

    public static function tms(array $t, string $day): array
    {
        $d = (int)round((strtotime($t['tms_date']) - strtotime($day)) / 86400);
        return ['date' => $t['tms_date'], 'days_left' => $d, 'weeks_left' => (int)floor(max(0, $d) / 7), 'text' => $d >= 0 ? "Noch $d Tage bis zum TMSnat (" . date('d.m.Y', strtotime($t['tms_date'])) . ').' : 'TMSnat ist vorbei.'];
    }

    /** Ein Satz Wochenfokus nach Regeln (wichtigste zuerst) */
    public static function focus(array $v, string $day): array
    {
        $r = null;
        try { $r = Readiness::forDay($day); } catch (Throwable $e) { $r = null; }
        $score = $r['score'] ?? null;
        $fb = $v['football']; $tms = $v['tms']; $b = $v['body'];
        if ($score !== null && $score < 40) return ['rule' => 'erholung', 'text' => 'Diese Woche zuerst Erholung: Bereitschaft ist niedrig, harte Einheiten nur nach Gefühl, Pflicht-Termine bleiben.'];
        if ($fb['phase'] && ($fb['phase']['key'] ?? '') === 'vorbereitung') return ['rule' => 'fussball', 'text' => 'Fußball-Vorbereitung, wettkampfnah: Sprints und Spielformen, kein neuer Umfang, letzte Woche vor dem Start entlasten.'];
        if ($tms['days_left'] >= 0 && $tms['days_left'] <= 42) return ['rule' => 'tms', 'text' => 'TMSnat in ' . $tms['days_left'] . ' Tagen: Lernen hat Vorrang, Training kurz und locker halten.'];
        if ($fb['phase'] && ($fb['phase']['key'] ?? '') === 'aufbau') return ['rule' => 'fussball', 'text' => 'Fußball-Aufbau: ein bis zwei Intervall-Einheiten, Kraft schneller ausführen, Erholung zwischen harten Tagen.'];
        if (($b['lean_needed'] ?? 0) > 0) return ['rule' => 'kraft', 'text' => 'Muskelaufbau: drei Krafteinheiten mit harten Sätzen, genug Eiweiß und Schlaf. Läufe überwiegend locker.'];
        return ['rule' => 'grundlage', 'text' => 'Grundlage festigen: überwiegend locker laufen, zwei Krafteinheiten, eine gezielte harte Einheit.'];
    }

    public static function view(?string $day = null): array
    {
        $day ??= today();
        $t = self::targets();
        $v = ['targets' => $t, 'vo2' => self::vo2($t, $day), 'body' => self::body($t, $day), 'football' => self::football($t, $day), 'tms' => self::tms($t, $day)];
        $v['focus'] = self::focus($v, $day);
        $v['rules'] = ['Pflicht-Einheiten des Vereins werden nie verändert.', 'Bei niedriger Bereitschaft wird die Intensität gesenkt, nicht die Pflicht.', 'Zusätzliche Einheiten kommen nur als Entwurf, du entscheidest.', 'Keine Ratschläge, die schaden können (kein Training trotz Schmerz, keine Crash-Diät).'];
        return $v;
    }

    /** Für den Coach-Kontext: kurz, Gesundheitswerte nur mit Freigabe */
    public static function forPrompt(): array
    {
        $v = self::view();
        $health = class_exists('Body') && Body::aiAllowed();
        return array_filter([
            'wochenfokus' => $v['focus']['text'],
            'vo2max' => ['wunsch' => $v['vo2']['target'], 'einordnung' => $v['vo2']['class'], 'jetzt' => $health ? $v['vo2']['now'] : null, 'realistisch_12_monate' => $health ? ($v['vo2']['realistic_12m'] ?? null) : null, 'hinweis' => 'Wunsch bleibt, geplant wird mit dem realistischen Weg.'],
            'koerper' => ['zielgewicht' => $v['body']['target_weight'], 'ziel_koerperfett' => $v['body']['target_bf'], 'jetzt_gewicht' => $health ? $v['body']['weight'] : null, 'jetzt_koerperfett' => $health ? $v['body']['body_fat'] : null],
            'fussball' => ['rueckrundenstart' => $v['football']['restart'], 'phase' => $v['football']['phase']['name'] ?? null, 'trainingstage' => $v['football']['trainings'], 'spieltag' => $v['football']['match'], 'offen' => $v['football']['open']],
            'tmsnat' => ['datum' => $v['tms']['date'], 'tage' => $v['tms']['days_left']],
            'regeln' => $v['rules'],
        ]);
    }
}
