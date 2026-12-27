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
            'ziele_update16' => $safe(fn() => Zielbild::forPrompt(), null),
            'readiness_today' => array_filter(['score' => $r['score'] ?? null, 'label' => $r['label'] ?? null, 'facts' => $r['facts'] ?? null]),
            'trends' => $safe(fn() => self::trends(), []),
            'training' => $safe(fn() => self::training(), []),
            'study' => $safe(fn() => self::study(), null),
            'ernaehrung' => $safe(fn() => Nutrition::forPrompt(), null),
            'week' => $safe(fn() => self::week(), []),
            'recent_changes' => $safe(fn() => PlanOps::forPrompt(), []),
            // Update 10: Das Regelwerk prüft jede Änderung – Vorschläge mit Uhrzeit, die etwas Wichtigeres überschneiden, werden abgelehnt
            'planning_rules' => $safe(fn() => ['priorities_high_to_low' => array_map(fn($g) => Priority::GROUPS[$g], Priority::order()),
                'rules' => 'Keine Überschneidungen. Eigene Termine/Schichten nie verschieben. Wegzeiten, Schlaf, Essen frei lassen. Zwischen hartem Training und langem Lernblock mind. 20 min Pause. Uhrzeit lieber offen lassen – dann sucht der Planer die Lücke.',
                'open_conflicts' => array_slice(array_column(Scheduler::openConflicts(today(), (new DateTimeImmutable())->modify('+6 days')->format('Y-m-d')), 'text'), 0, 5)], null),
            // Update 10: TMSnat-Wissensbasis (Wichtigkeiten, Strategien) – Grundlage für Lern-Tipps des Coaches
            'tms_wissen' => $safe(fn() => TmsPlan::available() ? Knowledge::coachSummary() : null, null),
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

    /** Lernen: Einstufungstest, Testtag, Lernplan-Stand (ohne Inhalte der Lernkarten) */
    private static function study(): ?array
    {
        $pt = PlacementTest::overview();
        if (!$pt['available']) return null;
        $out = ['test_date' => Tms::profile()['test_date'], 'einstufung_fertig' => (bool)$pt['done_id']];
        if (TmsPlan::available()) {
            $track = TmsPlan::onTrack();
            $out['lernplan'] = today() < Tms::profile()['plan_start'] ? 'startet ' . Tms::profile()['plan_start'] : 'aktiv, Phase ' . TmsPlan::phaseOf(today());
            $out['auf_kurs'] = $track['status'] ?? null;
            $out['heute_lernen_min'] = (int)array_sum(array_column(TmsPlan::day(today()), 'minutes'));
            $out['hinweis'] = 'Lerneinheiten plant die App selbst. Nicht verschieben, nur bei Konflikten auf Lernen-Tab verweisen.';
        }
        return $out;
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
            $study = array_map(fn($x) => trim(($x['time'] ?? '') . ' ' . $x['kind_name'] . ' ' . $x['minutes'] . ' min'), array_filter(TmsPlan::day($d), fn($x) => $x['status'] === 'geplant'));
            $study = array_values($study);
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
