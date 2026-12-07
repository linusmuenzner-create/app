<?php
declare(strict_types=1);

/**
 * Das kompakte, immer aktuelle Kontextpaket für den Coach (und andere KI-Aufrufe).
 * Nur Zahlen, Übungs-/Themennamen und kurze Stichworte – keine Namen, keine Inhalte, keine Orte.
 * Bewusst klein gehalten (Gemini-Limits): Wochenüberblick, Trends statt Rohdaten, letzte Änderungen.
 * Wird pro Anfrage aus der Datenbank gebaut (schnell) und 10 Minuten zwischengespeichert.
 */
final class CoachContext
{
    private const TTL = 600;

    public static function build(bool $fresh = false): array
    {
        $cacheKey = 'coach_ctx_cache';
        if (!$fresh) {
            $c = Settings::get($cacheKey);
            if (is_array($c) && ($c['t'] ?? 0) > time() - self::TTL && ($c['day'] ?? '') === today()) return $c['data'];
        }
        $data = self::compute();
        Settings::set($cacheKey, ['t' => time(), 'day' => today(), 'data' => $data]);
        return $data;
    }

    /** Nach jeder Änderung (Plan, Kalender, Lernen) neu bauen */
    public static function invalidate(): void
    {
        Settings::set('coach_ctx_cache', null);
    }

    private static function compute(): array
    {
        $safe = function (callable $f, $fallback = null) {
            try { return $f(); } catch (Throwable $e) { app_log('Coach-Kontext: ' . $e->getMessage()); return $fallback; }
        };
        $today = today();
        $r = $safe(fn() => Readiness::forDay($today), []);
        return array_filter([
            'me' => array_filter([
                'profile' => Ai::profileForPrompt(),
                'athlete' => self::athlete() ?: null,
                'goals' => $safe(fn() => Goals::forPrompt(), []),
                'constraints' => $safe(fn() => array_filter(Goals::constraints(), fn($v) => $v !== null && $v !== '' && $v !== 0), []),
                'sports' => 'Kraft (Lyfta), Plyometrik, Calisthenics, Laufen, Boxen zu Hause, Yoga/Mobility; Fußballer im Verein (Training/Spiele im Kalender)',
                'exercise_prefs' => Exercises::forPrompt() ?: null,
            ]),
            'readiness_today' => array_filter(['score' => $r['score'] ?? null, 'label' => $r['label'] ?? null, 'facts' => $r['facts'] ?? null]),
            'trends' => $safe(fn() => self::trends(), []),
            'training' => $safe(fn() => self::training(), []),
            'study' => $safe(fn() => self::study(), null),
            'ernaehrung' => $safe(fn() => Nutrition::forPrompt(), null),
            'week' => $safe(fn() => self::week(), []),
            'recent_changes' => $safe(fn() => PlanOps::forPrompt(), []),
        ], fn($v) => $v !== null && $v !== []);
    }

    /** Trainingsorte, Geräte, Verletzungen, Notizen (Profil → Training & Coach merkt sich Dinge) */
    public static function athlete(): array
    {
        $a = (array)Settings::get('athlete', []);
        return array_filter([
            'equipment' => array_map(fn($e) => Exercises::EQUIPMENT[$e] ?? $e, (array)($a['equipment'] ?? [])) ?: null,
            'locations' => $a['locations'] ?? null,
            'injuries' => array_values((array)($a['injuries'] ?? [])) ?: null,
            'facts' => array_slice(array_values((array)($a['facts'] ?? [])), -10) ?: null,
        ]);
    }

    public static function remember(string $kind, string $text): void
    {
        $text = mb_substr(trim($text), 0, 160);
        if ($text === '') return;
        $a = (array)Settings::get('athlete', []);
        $key = ['injury' => 'injuries', 'fact' => 'facts', 'location' => 'facts'][$kind] ?? 'facts';
        $list = array_values((array)($a[$key] ?? []));
        if (!in_array($text, $list, true)) $list[] = $text;
        $a[$key] = array_slice($list, -20);
        Settings::set('athlete', $a);
    }

    /** 7-Tage-Schnitt vs. 28-Tage-Schnitt */
    private static function trends(): array
    {
        $to = today();
        $from = now()->modify('-28 days')->format('Y-m-d');
        $s = Aggregator::series($from, $to, ['sleep_min', 'hrv', 'resting_hr', 'steps', 'active_kcal', 'weight', 'training_load']);
        $from7 = now()->modify('-7 days')->format('Y-m-d');
        $out = [];
        foreach ($s as $m => $vals) {
            $all = array_values(array_filter($vals, fn($v) => $v !== null));
            $last = array_values(array_filter($vals, fn($v, $d) => $v !== null && $d >= $from7, ARRAY_FILTER_USE_BOTH));
            if (!$all) continue;
            $avg = fn($a) => $a ? round(array_sum($a) / count($a), $m === 'weight' ? 1 : 0) : null;
            $out[$m] = ['7d' => $avg($last), '28d' => $avg($all)];
        }
        return $out;
    }

    private static function training(): array
    {
        $list = Analysis::trainings(now()->modify('-14 days')->format('Y-m-d'), now()->modify('+1 day')->format('Y-m-d'));
        return array_filter([
            'last_14d' => array_map(fn($t) => array_filter(['id' => $t['id'], 'day' => $t['day'], 'activity' => $t['activity'], 'min' => (int)round((float)$t['duration_min']),
                'km' => $t['distance_km'] ?? null, 'score' => $t['score'] ?? null, 'rpe' => $t['rpe'] ?? null,
                'von_hand' => !empty($t['manual']) ?: null, 'bearbeitet' => !empty($t['edited']) ?: null], fn($v) => $v !== null), array_slice($list, 0, 14)),
            'records_30d' => array_map(fn($r) => $r['name'] . ' e1RM ' . $r['e1rm'] . ' kg (vorher ' . $r['before'] . ')', Analysis::recentRecords(30)) ?: null,
            'run_zones' => Analysis::zonesForPrompt() ?: null,
        ]);
    }

    private static function study(): ?array
    {
        if (!Aggregator::hasTable('d3_study_sources') || !Study::profile()['onboarding_done']) return null;
        $f = StudyTrack::forecast();
        $mon = now()->modify('monday this week')->format('Y-m-d');
        $sun = now()->modify('sunday this week')->format('Y-m-d');
        $plan = (int)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_study_blocks WHERE day BETWEEN ? AND ? AND status <> 'ausgelassen'", [$mon, $sun]);
        $done = (int)Db::value('SELECT COALESCE(SUM(minutes),0) FROM d3_study_sessions WHERE DATE(started_at) BETWEEN ? AND ?', [$mon, $sun]);
        return [
            'test_date' => Study::profile()['test_date'], 'forecast' => "{$f['low']}–{$f['high']} von {$f['total']}", 'target' => $f['target'], 'status' => $f['status'],
            'week_min' => ['planned' => $plan, 'done' => $done],
            'einstufung_fertig' => StudyTest::placementDone(), // ohne Einstufung: keine Lernblöcke planen, auf den Test hinweisen
            'open_blocks_7d' => (int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day BETWEEN ? AND ? AND status = 'geplant'", [today(), now()->modify('+7 days')->format('Y-m-d')]),
            'backlog' => (int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day < ? AND day >= ? AND status = 'geplant'", [today(), now()->modify('-7 days')->format('Y-m-d')]),
        ];
    }

    /** Woche ab heute: Termine (datensparsam), Einheiten, Lernblöcke, Fußball-Phase, freie Zeit */
    private static function week(): array
    {
        $out = [];
        $events = Calendar::between(today() . ' 00:00:00', now()->modify('+8 days')->format('Y-m-d 00:00:00'));
        for ($i = 0; $i < 8; $i++) {
            $d = now()->modify("+$i days")->format('Y-m-d');
            $list = [];
            foreach ($events as $e) {
                if (substr($e['start_at'], 0, 10) !== $d || in_array($e['origin'], ['plan', 'study'], true)) continue;
                $list[] = array_filter([
                    'id' => $e['editable'] ? $e['id'] : null,
                    'title' => $e['category'] === 'termin' ? Decision::eventLabel($e['title']) : Calendar::CATEGORIES[$e['category']],
                    'time' => $e['all_day'] ? 'ganztägig' : substr($e['start_at'], 11, 5) . '–' . substr($e['end_at'], 11, 5),
                    'category' => $e['category'], 'with_travel' => trim((string)$e['location']) !== '' ? true : null,
                ], fn($v) => $v !== null && $v !== '');
            }
            $study = Aggregator::hasTable('d3_study_blocks') ? array_map(fn($b) => array_filter(['id' => $b['id'], 'time' => $b['time'], 'min' => $b['minutes'], 'what' => $b['kind_name'] . ' ' . $b['short'], 'status' => $b['status'] !== 'geplant' ? $b['status'] : null]), StudyPlan::day($d)) : [];
            $free = DayPlanner::forPrompt($d);
            $out[] = array_filter([
                'day' => $d, 'weekday' => Calendar::WEEKDAYS[(int)(new DateTimeImmutable($d))->format('N')],
                'football' => Calendar::footballContext($d)['phase'] ?? null,
                'events' => $list ?: null,
                'sessions' => Plan::forPrompt($d) ?: null,
                'study' => $study ?: null,
                'free' => $i < 3 ? $free : ['max_planned_min' => $free['max_planned_min']],
            ], fn($v) => $v !== null && $v !== '');
        }
        return $out;
    }
}
