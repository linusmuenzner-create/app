<?php
declare(strict_types=1);

/**
 * Update 16: „Training heute“ – was ansteht und was davon schon erledigt ist.
 *
 * Geplant sind: Tagesplan (Coach), Zusatz-Einheiten, Pflicht-Einheiten aus dem Vereinsplan, Fußball-Termine im Kalender.
 * Erledigt wird automatisch erkannt, sobald ein passendes Training vom selben Tag da ist (Garmin, Strava, Lyfta, von Hand):
 *  - passende Art (Lauf zu Lauf, Kraft zu Kraft, Mobility zu Yoga …)
 *  - Dauer mindestens die Hälfte der geplanten Dauer
 *  - Zeitfenster: mit Uhrzeit höchstens 3 Stunden daneben, sonst ganzer Tag
 *  - jedes Training zählt höchstens für eine Einheit (keine Doppelerkennung)
 * Du kannst jede Zuordnung ändern oder lösen. Die Wahl steht in Settings 'tt_overrides' und gilt vor der Automatik.
 * Pflicht-Einheiten selbst werden dabei nie verändert, nur ihr Erledigt-Status (wie bisher im Vereinsplan).
 */
final class TrainToday
{
    public const TOL_MIN = 180;      // Zeitfenster in Minuten
    public const DUR_SHARE = 0.5;    // Mindestanteil der geplanten Dauer

    public static function forDay(string $day): array
    {
        $units = self::planned($day);
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $workouts = array_values(array_filter(Analysis::trainings($day, $next), fn($w) => ($w['category'] ?? '') !== 'walk' || (float)$w['duration_min'] >= 30));
        $byId = [];
        foreach ($workouts as $w) $byId[(int)$w['id']] = $w;
        $ov = (array)(Settings::get('tt_overrides', [])[$day] ?? []);
        $used = [];
        // 1. deine eigenen Zuordnungen und bestätigte Vereinsplan-Zuordnungen zuerst
        foreach ($units as &$u) {
            $u['workout_id'] = null; $u['how'] = null;
            if (array_key_exists($u['uid'], $ov)) {
                $wid = (int)$ov[$u['uid']];
                if ($wid > 0 && isset($byId[$wid]) && !isset($used[$wid])) { $u['workout_id'] = $wid; $u['how'] = 'du'; $used[$wid] = true; }
                elseif ($wid === 0) { $u['how'] = 'gelöst'; }
                continue;
            }
            if (!empty($u['plan_unit_id']) && class_exists('ClubPlan') && ClubPlan::available()) {
                $row = Db::one('SELECT workout_id, confirmed, match_json FROM d3_duty_units WHERE id = ?', [$u['plan_unit_id']]);
                $wid = $row ? (int)($row['workout_id'] ?: (json_decode((string)$row['match_json'], true)['workout_id'] ?? 0)) : 0;
                if ($wid > 0 && isset($byId[$wid]) && !isset($used[$wid])) { $u['workout_id'] = $wid; $u['how'] = !empty($row['confirmed']) ? 'bestätigt' : 'automatisch'; $used[$wid] = true; }
            }
        }
        unset($u);
        // 2. Automatik für den Rest: beste Kombination nach Art, Dauer, Uhrzeit
        foreach ($units as &$u) {
            if ($u['workout_id'] !== null || $u['how'] === 'gelöst') continue;
            $best = null; $bestScore = -1;
            foreach ($workouts as $w) {
                $wid = (int)$w['id'];
                if (isset($used[$wid])) continue;
                $s = self::fit($u, $w);
                if ($s !== null && $s > $bestScore) { $best = $wid; $bestScore = $s; }
            }
            if ($best !== null) { $u['workout_id'] = $best; $u['how'] = 'automatisch'; $used[$best] = true; }
        }
        unset($u);
        // 3. Auswertung für erledigte Einheiten
        foreach ($units as &$u) {
            $u['done'] = $u['workout_id'] !== null;
            $u['result'] = $u['done'] ? self::result($byId[$u['workout_id']]) : null;
            $u['match_text'] = $u['done'] ? self::matchText($u, $byId[$u['workout_id']]) : null;
        }
        unset($u);
        $extra = array_values(array_map(fn($w) => self::result($w), array_filter($workouts, fn($w) => !isset($used[(int)$w['id']]))));
        return ['day' => $day, 'units' => $units, 'extra' => $extra,
            'choices' => array_map(fn($w) => ['id' => (int)$w['id'], 'text' => $w['activity'] . ' · ' . $w['start'] . ' · ' . round((float)$w['duration_min']) . ' min'], $workouts),
            'done' => count(array_filter($units, fn($u) => $u['done'])), 'total' => count($units)];
    }

    /** Alle geplanten Einheiten des Tages (Pflicht zuerst) */
    public static function planned(string $day): array
    {
        $out = [];
        foreach (Plan::sessions($day) as $s) {
            $p = (array)($s['plan'] ?? []);
            if (empty($p['train'])) continue;
            $pu = (array)($p['plan_unit'] ?? []);
            if (!empty($pu['skipped'])) continue;
            $out[] = ['uid' => (string)$s['uid'], 'kind' => (string)($p['kind'] ?? 'Training'), 'title' => trim(($pu['title'] ?? '') ?: (($p['kind'] ?? 'Training') . (!empty($p['focus']) ? ' · ' . $p['focus'] : ''))),
                'time' => $s['time'] ?? null, 'end' => $s['end'] ?? null, 'duration_min' => (int)($p['duration_min'] ?? 0), 'intensity' => (string)($p['intensity'] ?? ''),
                'duty' => !empty($pu['duty']), 'plan_unit_id' => !empty($pu['id']) ? (int)$pu['id'] : null, 'origin' => $s['origin'] ?? null];
        }
        foreach (Calendar::eventsForDay($day) as $e) {
            $cat = (string)($e['category'] ?? '');
            if (!in_array($cat, ['football_training', 'football_match'], true)) continue;
            $min = (int)round((strtotime($e['end_at']) - strtotime($e['start_at'])) / 60);
            $out[] = ['uid' => 'ev-' . $e['id'], 'kind' => 'Fußball', 'title' => $e['title'] ?: ($cat === 'football_match' ? 'Fußballspiel' : 'Fußballtraining'),
                'time' => substr($e['start_at'], 11, 5), 'end' => substr($e['end_at'], 11, 5), 'duration_min' => max(0, $min), 'intensity' => $cat === 'football_match' ? 'hart' : 'mittel',
                'duty' => false, 'plan_unit_id' => null, 'origin' => 'kalender', 'match' => $cat === 'football_match'];
        }
        usort($out, fn($a, $b) => [$a['duty'] ? 0 : 1, $a['time'] ?? '99'] <=> [$b['duty'] ? 0 : 1, $b['time'] ?? '99']);
        return $out;
    }

    /** Passt dieses Training zur Einheit? null = nein, sonst Punkte (höher = besser) */
    public static function fit(array $u, array $w): ?float
    {
        if (!self::sameKind($u['kind'], $w)) return null;
        $dur = (float)($w['duration_min'] ?? 0);
        $plan = (int)($u['duration_min'] ?? 0);
        if ($plan > 0 && $dur < self::DUR_SHARE * $plan) return null;
        $score = 10.0;
        if ($plan > 0) $score += 5 * (1 - min(1, abs($dur - $plan) / $plan));
        if (!empty($u['time']) && !empty($w['start'])) {
            $diff = abs(self::mins($w['start']) - self::mins($u['time']));
            if ($diff > self::TOL_MIN) return null;
            $score += 5 * (1 - $diff / self::TOL_MIN);
        }
        return $score;
    }

    public static function sameKind(string $kind, array $w): bool
    {
        $k = mb_strtolower($kind);
        $cat = (string)($w['category'] ?? '');
        $type = Workouts::typeOf($w + ['category' => $cat, 'activity' => $w['activity'] ?? '']);
        $isRun = ($w['type'] ?? '') === 'run' || $type === 'lauf';
        return match (true) {
            str_contains($k, 'kraft'), str_contains($k, 'calisthenics') => $cat === 'strength',
            str_contains($k, 'lauf'), str_contains($k, 'intervall'), str_contains($k, 'tempo') => $isRun || $cat === 'hiit' || in_array($type, ['sprints', 'hsr'], true),
            str_contains($k, 'sprint'), str_contains($k, 'plyo') => $isRun || $cat === 'hiit' || in_array($type, ['sprints', 'hsr'], true) || $cat === 'strength',
            str_contains($k, 'yoga'), str_contains($k, 'mobil') => in_array($cat, ['mobility', 'yoga'], true) || $type === 'yoga' || !empty($w['yoga_id']),
            str_contains($k, 'fußball'), str_contains($k, 'fussball') => in_array($type, ['fussball', 'spiel'], true),
            str_contains($k, 'box') => str_contains(mb_strtolower((string)($w['activity'] ?? '')), 'box') || $cat === 'hiit',
            str_contains($k, 'erholung') => in_array($cat, ['walk', 'mobility', 'yoga', 'cardio'], true),
            default => $cat !== 'walk',
        };
    }

    /** Kurze Auswertung eines Trainings (Dauer, Puls, Belastung, Bewertung in einem Satz) */
    public static function result(array $w): array
    {
        $r = null;
        try { $r = Rating::forWorkout((int)$w['id']); } catch (Throwable $e) { $r = null; }
        $sentence = null;
        if ($r) {
            $good = $r['good'][0] ?? null; $imp = $r['improve'][0] ?? null;
            $g = is_array($good) ? ($good['text'] ?? '') : (string)$good;
            $i = is_array($imp) ? ($imp['text'] ?? '') : (string)$imp;
            $sentence = trim(($r['label'] ?? '') . ($g !== '' ? ': ' . $g : '') . ($i !== '' ? '. ' . $i : ''));
        }
        return ['id' => (int)$w['id'], 'activity' => $w['activity'], 'start' => $w['start'] ?? null, 'duration_min' => (int)round((float)$w['duration_min']),
            'avg_hr' => $w['avg_hr'] ?? null, 'load' => $w['load'] ?? null, 'distance_km' => $w['distance_km'] ?? null, 'pace' => $w['pace'] ?? null,
            'source' => Workouts::sourceLabel((string)$w['source']), 'score' => $r['score'] ?? ($w['score'] ?? null), 'label' => $r['label'] ?? null, 'sentence' => $sentence];
    }

    private static function matchText(array $u, array $w): string
    {
        $how = ['du' => 'von dir zugeordnet', 'bestätigt' => 'im Vereinsplan bestätigt', 'automatisch' => 'automatisch erkannt'][$u['how']] ?? 'zugeordnet';
        return $w['activity'] . ' um ' . ($w['start'] ?? '?') . ', ' . round((float)$w['duration_min']) . ' min (' . Workouts::sourceLabel((string)$w['source']) . '), ' . $how . '.';
    }

    /** Zuordnung ändern: $workoutId > 0 = dieses Training, 0 = keins (nicht erledigt), -1 = wieder automatisch */
    public static function assign(string $day, string $uid, int $workoutId): array
    {
        if (!preg_match('/^[a-z0-9\-]{1,40}$/i', $uid)) throw new InvalidArgumentException('Unbekannte Einheit');
        $units = self::planned($day);
        $unit = null;
        foreach ($units as $u) if ($u['uid'] === $uid) $unit = $u;
        if (!$unit) throw new InvalidArgumentException('Einheit nicht gefunden');
        if ($workoutId > 0) {
            $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
            $ids = array_map(fn($w) => (int)$w['id'], Analysis::trainings($day, $next));
            if (!in_array($workoutId, $ids, true)) throw new InvalidArgumentException('Training gehört nicht zu diesem Tag');
        }
        $all = (array)Settings::get('tt_overrides', []);
        // alte Tage aufräumen (älter als 60 Tage)
        $cut = (new DateTimeImmutable($day))->modify('-60 days')->format('Y-m-d');
        foreach (array_keys($all) as $d) if ($d < $cut) unset($all[$d]);
        $o = (array)($all[$day] ?? []);
        if ($workoutId === -1) unset($o[$uid]);
        else {
            // ein Training nur für eine Einheit
            foreach ($o as $k => $v) if ((int)$v === $workoutId && $workoutId > 0 && $k !== $uid) $o[$k] = 0;
            $o[$uid] = $workoutId;
        }
        $all[$day] = $o;
        Settings::set('tt_overrides', $all);
        if (!empty($unit['plan_unit_id']) && class_exists('ClubPlan') && ClubPlan::available() && $workoutId >= 0) {
            try { ClubPlan::assign((int)$unit['plan_unit_id'], $workoutId, $workoutId > 0); } catch (Throwable $e) { app_log('TrainToday: ' . $e->getMessage()); }
        }
        return self::forDay($day);
    }

    private static function mins(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5)) + [0, 0]);
        return $h * 60 + $m;
    }
}
