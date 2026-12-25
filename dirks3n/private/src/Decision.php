<?php
declare(strict_types=1);

/**
 * Tägliche Trainingsentscheidung: OB, WAS und WIE INTENSIV – plus Yoga-Einheit des Tages.
 * 1. Kennzahlen werden ohne KI berechnet (Readiness, Belastung, Fußball-Rhythmus).
 * 2. Ein einziger kurzer KI-Aufruf trifft die Entscheidung (falls verfügbar).
 * 3. Ohne KI (kein Schlüssel / Limit / Fehler) entscheiden feste Regeln.
 * Gewichte rechnet die App selbst aus deinem Lyfta-Verlauf (keine KI nötig).
 */
final class Decision
{
    public const KINDS = ['Kraft', 'Plyometrik', 'Calisthenics', 'Lauf', 'Intervalle', 'Boxen', 'Fußball', 'Yoga/Mobilität', 'Aktive Erholung', 'Ruhetag'];
    public const INTENSITIES = ['leicht', 'mittel', 'hart'];
    public const BLOCKS = ['uebung', 'aufwaermen', 'lauf', 'intervall', 'runde', 'cooldown', 'info'];

    /** Welche Trainingsart zählt als welche Kategorie (Belastung, Icons) */
    public const KIND_CATEGORY = [
        'Kraft' => 'strength', 'Plyometrik' => 'hiit', 'Calisthenics' => 'strength', 'Lauf' => 'cardio', 'Intervalle' => 'hiit',
        'Boxen' => 'hiit', 'Fußball' => 'cardio', 'Yoga/Mobilität' => 'mobility', 'Aktive Erholung' => 'walk', 'Ruhetag' => 'other',
    ];

    public static function get(string $day): ?array
    {
        $row = Db::one('SELECT * FROM d3_decisions WHERE day = ?', [$day]);
        if (!$row) {
            return null;
        }
        $row['train'] = (bool)$row['train'];
        $row['readiness'] = $row['readiness'] !== null ? (int)$row['readiness'] : null;
        $row['duration_min'] = (int)$row['duration_min'];
        $row['revisions'] = (int)$row['revisions'];
        $row['details'] = $row['details_json'] ? json_decode($row['details_json'], true) : [];
        unset($row['details_json']);
        return $row;
    }

    /** Entscheidung erzeugen (oder bestehende zurückgeben) */
    public static function make(string $day, bool $force = false, string $userNote = ''): array
    {
        $existing = self::get($day);
        if ($existing && !$force) {
            return $existing;
        }
        [$result, $engine, $ctx] = self::compute($day, $userNote);
        $result['session'] = Exercises::applySwaps($result['session']);
        if ($existing) {
            // „Neu planen“ überschreibt – im Protokoll festhalten (rückgängig machbar)
            PlanOps::logReplace($day, self::summary($existing), Plan::normalize($result), 'user', $userNote !== '' ? 'Neu geplant: ' . $userNote : 'Neu geplant');
        }
        self::store($day, $result, $engine, $ctx, $userNote);
        if (Plan::available()) {
            // Zweite Einheit vom Tagesplan (z. B. Yoga am Abend) – nur die der KI ersetzen, deine/Coach-Einheiten bleiben
            Db::run("DELETE FROM d3_plan_extra WHERE day = ? AND origin IN ('ai','duty')", [$day]);
            foreach ($result['extras'] ?? [] as $x) Plan::put($day, -1, $x, 'duty');   // weitere Einheit aus dem Vereinsplan
            if (!empty($result['second'])) Plan::put($day, -1, $result['second'], 'ai');
            try { Plan::syncCalendar($day); } catch (Throwable $e) { app_log('Kalender Training: ' . $e->getMessage()); }
        }
        return self::get($day);
    }

    /** Zweite Einheit aus der KI-Antwort (flach: second_kind …) */
    private static function second(array $d): ?array
    {
        $kind = (string)($d['second_kind'] ?? 'keine');
        if (!in_array($kind, self::KINDS, true) || in_array($kind, ['Ruhetag', 'Fußball'], true) || (int)($d['second_minutes'] ?? 0) < 10) return null;
        $p = Coach::planFromFlat(['plan_kind' => $kind, 'plan_focus' => $d['second_focus'] ?? '', 'plan_intensity' => 'leicht', 'plan_minutes' => (int)$d['second_minutes'],
            'plan_time' => $d['second_time'] ?? '', 'plan_items' => (array)($d['second_items'] ?? []), 'reason' => $d['second_reason'] ?? '']);
        return $p['session'] || in_array($kind, ['Yoga/Mobilität', 'Aktive Erholung'], true) ? $p : null;
    }

    /** Plan berechnen, ohne zu speichern (auch für Vorschläge des Coachs) */
    public static function compute(string $day, string $userNote = ''): array
    {
        $ctx = self::context($day);
        if (class_exists('ClubPlan') && ClubPlan::activeOn($day)) return self::computeClub($day, $ctx, $userNote);
        $result = null;
        $engine = 'rules';
        $aiError = null;
        if (Ai::available()) {
            $ai = self::askAi($ctx, $userNote);
            if ($ai['ok']) {
                $result = self::sanitize($ai['data']);
                $result['second'] = self::second((array)$ai['data']);
                $engine = 'ai';
            } else {
                $aiError = $ai['error'];
                app_log("Entscheidung $day: KI nicht genutzt: $aiError");
            }
        }
        if ($result === null) {
            $result = self::rules($ctx);
            $why = $aiError ?: Ai::unavailableReason();
            if ($why !== '') {
                $result['reasoning'] .= " (Regel-Modus: $why)";
            }
        }
        $result['session'] = self::withWeights($result['session']);
        return [$result, $engine, $ctx];
    }

    public static function store(string $day, array $result, string $engine, ?array $ctx = null, string $userNote = ''): void
    {
        $prev = self::get($day);
        $details = [
            'session' => $result['session'],
            'warnings' => $result['warnings'] ?? [],
            'yoga' => $result['yoga'] ?? null,
            'readiness' => $ctx['readiness'] ?? ($prev['details']['readiness'] ?? null),
            'free_windows' => $ctx['calendar']['free_windows'] ?? ($prev['details']['free_windows'] ?? []),
            'football' => $ctx['football'] ?? ($prev['details']['football'] ?? []),
            'user_note' => $userNote,
            'plan_unit' => $result['plan_unit'] ?? null,
            'health' => $result['health'] ?? null,
        ];
        $score = $ctx['readiness']['score'] ?? ($prev['readiness'] ?? null);
        Db::run(
            'INSERT INTO d3_decisions (day, readiness, train, kind, focus, intensity, duration_min, time_hint, reasoning, details_json, engine, revisions)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,0)
             ON DUPLICATE KEY UPDATE readiness = VALUES(readiness), train = VALUES(train), kind = VALUES(kind), focus = VALUES(focus),
               intensity = VALUES(intensity), duration_min = VALUES(duration_min), time_hint = VALUES(time_hint),
               reasoning = VALUES(reasoning), details_json = VALUES(details_json), engine = VALUES(engine), revisions = revisions + 1',
            [$day, $score, $result['train'] ? 1 : 0, $result['kind'], $result['focus'], $result['intensity'],
             $result['duration_min'], $result['time_hint'], $result['reasoning'],
             json_encode($details, JSON_UNESCAPED_UNICODE), $engine]
        );
    }

    /** Kompakte Darstellung (für Planänderungen alt/neu) */
    public static function summary(?array $d): ?array
    {
        if (!$d) return null;
        $session = $d['session'] ?? ($d['details']['session'] ?? []);
        $yoga = $d['yoga'] ?? ($d['details']['yoga'] ?? null);
        return [
            'train' => (bool)$d['train'], 'kind' => $d['kind'], 'focus' => $d['focus'], 'intensity' => $d['intensity'],
            'duration_min' => (int)$d['duration_min'], 'time_hint' => $d['time_hint'], 'reasoning' => $d['reasoning'] ?? '',
            'session' => $session, 'yoga' => $yoga, 'warnings' => $d['warnings'] ?? ($d['details']['warnings'] ?? []),
        ] + array_filter(['plan_unit' => $d['plan_unit'] ?? ($d['details']['plan_unit'] ?? null), 'health' => $d['health'] ?? ($d['details']['health'] ?? null)]);
    }

    /** Alle Infos, die für die Entscheidung relevant sind – kompakt gehalten (= wenige Tokens) */
    public static function context(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $readiness = Readiness::forDay($day);
        $events = array_values(array_filter(Calendar::eventsForDay($day), fn($e) => $e['origin'] !== 'plan'));
        $free = Ics::freeWindows($day, $events);

        $workouts = [];
        foreach (Aggregator::dedupedWorkouts($d->modify('-10 days')->format('Y-m-d 00:00:00'), $day . ' 00:00:00') as $w) {
            $workouts[] = array_filter([
                'date' => substr($w['start_at'], 0, 10),
                'activity' => $w['activity'],
                'category' => $w['category'],
                'min' => (int)round((float)$w['duration_min']),
                'km' => $w['distance_km'] !== null ? round((float)$w['distance_km'], 1) : null,
                'avg_hr' => $w['avg_hr'] !== null ? (int)$w['avg_hr'] : null,
                'von_hand' => Workouts::isManual((string)$w['source']) ?: null,
                'bearbeitet' => !empty($w['edited']) ?: null,
            ], fn($v) => $v !== null);
        }
        $recent = Db::all(
            'SELECT day, train, kind, focus, intensity, duration_min FROM d3_decisions WHERE day < ? AND day >= ? ORDER BY day DESC',
            [$day, $d->modify('-7 days')->format('Y-m-d')]
        );
        $yesterday = Aggregator::dayValues($d->modify('-1 day')->format('Y-m-d'));
        $tomorrowEvents = Calendar::eventsForDay($d->modify('+1 day')->format('Y-m-d'));

        return [
            'day' => $day,
            'weekday' => Calendar::WEEKDAYS[(int)$d->format('N')],
            'profile' => Ai::profileForPrompt(),
            'goals' => Goals::forPrompt(),
            'constraints' => array_filter(Goals::constraints(), fn($v) => $v !== null && $v !== '' && $v !== 0),
            'readiness' => $readiness,
            'yesterday' => [
                'steps' => isset($yesterday['steps']) ? (int)$yesterday['steps'] : null,
                'active_kcal' => isset($yesterday['active_kcal']) ? (int)$yesterday['active_kcal'] : null,
            ],
            'recent_workouts' => $workouts,
            'recent_runs' => Analysis::recentRuns(6, $day),
            'recent_ratings' => Rating::recentForPrompt($day),
            'study' => self::studyLoad($day),
            'run_zones' => Analysis::zonesForPrompt(),
            'recent_plans' => array_map(fn($r) => [
                'day' => $r['day'], 'train' => (bool)$r['train'], 'kind' => $r['kind'], 'focus' => $r['focus'], 'intensity' => $r['intensity'],
            ], $recent),
            'football' => Calendar::footballContext($day),
            'yoga' => Yoga::contextForPrompt($day),
            'calendar' => [
                'events' => array_map(fn($e) => self::eventForPrompt($e), $events),
                'tomorrow' => array_map(fn($e) => self::eventForPrompt($e), $tomorrowEvents),
                'free_windows' => $free,
            ],
            'day_time' => DayPlanner::forPrompt($day),
            'exercise_prefs' => Exercises::forPrompt(),
            'club_plan' => class_exists('ClubPlan') ? ClubPlan::forPrompt($day) : null,
        ];
    }

    /** Lernlast für die Trainingsplanung (nur Minuten, keine Inhalte) */
    public static function studyLoad(string $day): array
    {
        if (!Aggregator::hasTable('d3_tms_sessions')) return [];
        $q = fn($d) => (int)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_tms_sessions WHERE day = ? AND status IN ('geplant','erledigt') AND kind <> 'pause'", [$d]);
        $tomorrow = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        return array_filter(['minutes_today' => $q($day), 'minutes_tomorrow' => $q($tomorrow),
            'test_today' => (bool)Db::value("SELECT id FROM d3_tms_sessions WHERE day = ? AND kind IN ('simulation','zwischentest','boss') AND status = 'geplant' LIMIT 1", [$day])], fn($v) => $v !== 0 && $v !== false);
    }

    private static function eventForPrompt(array $e): array
    {
        return [
            'title' => in_array($e['category'] ?? '', ['football_match', 'football_training', 'lernen'], true)
                ? Calendar::CATEGORIES[$e['category']] : self::eventLabel((string)$e['title']),
            'from' => (int)$e['all_day'] ? 'ganztägig' : substr($e['start_at'], 11, 5),
            'to' => (int)$e['all_day'] ? '' : substr($e['end_at'], 11, 5),
        ];
    }

    // ------------------------------------------------------------------ KI

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'train' => ['type' => 'boolean'],
                'kind' => ['type' => 'string', 'enum' => self::KINDS],
                'focus' => ['type' => 'string'],
                'intensity' => ['type' => 'string', 'enum' => self::INTENSITIES],
                'duration_min' => ['type' => 'integer'],
                'time_hint' => ['type' => 'string'],
                'reasoning' => ['type' => 'string'],
                'session' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'block' => ['type' => 'string', 'enum' => self::BLOCKS],
                            'name' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                            'lyfta_id' => ['type' => 'integer'],
                            'sets' => ['type' => 'integer'],
                            'reps_min' => ['type' => 'integer'],
                            'reps_max' => ['type' => 'integer'],
                            'rest_s' => ['type' => 'integer'],
                            'minutes' => ['type' => 'number'],
                            'pace' => ['type' => 'string'],
                        ],
                        'required' => ['block', 'name', 'detail', 'lyfta_id', 'sets', 'reps_min', 'reps_max', 'rest_s', 'minutes', 'pace'],
                        'additionalProperties' => false,
                    ],
                ],
                'yoga' => [
                    'type' => 'object',
                    'properties' => [
                        'minutes' => ['type' => 'integer'],
                        'focus' => ['type' => 'string', 'enum' => array_keys(Yoga::FOCUS)],
                        'note' => ['type' => 'string'],
                    ],
                    'required' => ['minutes', 'focus', 'note'],
                    'additionalProperties' => false,
                ],
                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                'second_kind' => ['type' => 'string', 'enum' => array_merge(['keine'], self::KINDS)],
                'second_focus' => ['type' => 'string'],
                'second_minutes' => ['type' => 'integer'],
                'second_time' => ['type' => 'string'],
                'second_items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'second_reason' => ['type' => 'string'],
            ],
            'required' => ['train', 'kind', 'focus', 'intensity', 'duration_min', 'time_hint', 'reasoning', 'session', 'yoga', 'warnings', 'second_kind', 'second_focus', 'second_minutes', 'second_time', 'second_items', 'second_reason'],
            'additionalProperties' => false,
        ];
    }

    public static function systemPrompt(): string
    {
        return <<<TXT
Du bist der Trainingscoach der persönlichen Fitness-App "dirks3n". Du entscheidest jeden Tag, ob, was und wie intensiv trainiert wird – und wie lang die Yoga-Einheit ist.
Sportarten: Krafttraining (Übungen aus Lyfta), Plyometrik, Calisthenics, Laufen inkl. Tempo-/Intervalltraining, Boxen zu Hause (Sandsack, Handschuhe, Springseil, Pratzen, Spiegel vorhanden), Yoga/Mobilität. Dazu Fußball im Verein (Training und Spiele stehen im Kalender).
Grundlagen: Erholung (HRV, Ruhepuls, Schlaf), Belastung (acwr = akut/chronisch; >1,3 erhöht, >1,5 hoch), bisherige Trainings, Ziele (goals, prio 1 = wichtigstes), constraints, Kalender inkl. morgen.
Fußball hat Vorrang (football.phase): MD = Spieltag → kein zusätzliches Training, nur kurze Aktivierung; MD-1 → keine schweren Beine, keine Plyometrik, höchstens locker/Oberkörper/Mobilität; MD-2 → moderat, Beine nur wenig Volumen; MD+1 → Erholung (locker, Yoga); Mannschaftstraining heute (training_today) zählt als Belastung → höchstens kurze Ergänzung (z. B. Oberkörper, Core, Yoga); training_tomorrow → heute keine harte Beinbelastung.
Regeln:
- Häufigkeit nicht vorgegeben; jeden Tag passend zu Zielen und Erholung entscheiden. Abwechslung zwischen den Sportarten, Muskelgruppen ca. 48 h Pause.
- Niedrige Bereitschaft oder deutlich erhöhter Ruhepuls/gesenkte HRV: leicht, Yoga/Mobilität oder Ruhetag.
- Dauer passt in ein freies Zeitfenster und überschreitet session_max_min nicht; schlage eine passende Uhrzeit vor.
- reasoning: höchstens 3 kurze Sätze auf Deutsch, du-Form, mit den entscheidenden Zahlen.
- session: konkrete Blöcke. block "uebung" = Kraft-/Plyo-/Calisthenics-Übung: lyfta_id aus lyfta_exercises (bevorzugt liked), sonst lyfta_id 0 und ein gängiger englischer Übungsname wie in Lyfta (z. B. "Box Jump", "Pull Up"); sets, reps_min, reps_max, rest_s angeben; KEIN Gewicht (rechnet die App). Lauf: Blöcke "aufwaermen", "lauf", "intervall", "cooldown" mit minutes und pace ("m:ss" pro km aus recent_runs abgeleitet – km_paces und laps sind echte Split-/Rundenzeiten der Uhr; Intervalle schneller, locker langsamer; bei Intervallen im detail „auf der Uhr Runde drücken“ erwähnen); bei Intervallen sets = Wiederholungen und rest_s = Trabpause. Boxen: "runde" mit sets = Runden, minutes = Rundenlänge, rest_s. Sonst block "info". Nicht genutzte Felder: 0 bzw. "". detail = kurze Anzeige, z. B. "4 × 6–8" oder "6 × 400 m in 1:40, 90 s Trabpause".
- yoga: tägliche Yoga-Einheit (Fußballer: Beinbeuger, Hüftbeuger, Waden, Sprunggelenke, unterer Rücken, Hüfte). Normal ca. 30 min; an harten Tagen 10–15 min; Ruhetag/MD+1 bis 40 min "recovery"; MD/vor dem Training "activation" 8–12 min. focus passend zur Vorbelastung (nach Lauf/Fußball: hamstrings oder calves_ankles, nach Kraft Beine: hips). minutes 0 nur wenn yoga.done_today.
- recent_ratings = Bewertungen der letzten Trainings (score 1–100, rpe = gefühlte Anstrengung 1–10, flag, issues, next): War etwas zu hart empfunden, schlecht bewertet oder sind Intervalle misslungen, passe die nächsten Einheiten an (etwas leichter, langsamer, weniger Wiederholungen); lief es sehr gut und leicht, steigere vorsichtig. Erwähne das kurz im reasoning.
- run_zones = deine Lauf-Zonen (pace_zones mit Puls) und intensity_mix_28d (easy/moderate/hard in %): Lauftempos IMMER aus pace_zones nehmen (lockere Läufe = easy, Tempo = threshold, Intervalle = interval). Ziel ca. 80 % locker; ist easy deutlich unter 75 %, plane mehr lockere Läufe.
- study = Lernlast (TMSnat-Vorbereitung hat Priorität): minutes_today/minutes_tomorrow, test_today. Viel Lernen (≥ 150 min) oder Lerntest heute → Training kürzer/leichter und nicht direkt davor, Zeitfenster neben den Lernblöcken wählen; Bewegung zwischen Lernblöcken (Yoga, lockeres Laufen) ist erwünscht.
- Bei Ruhetag: 1–3 Erholungs-Tipps als block "info".
- warnings: nur echte Warnhinweise (z. B. Krankheitsanzeichen), sonst leere Liste.
- day_time (freie Zeit nach Terminen, Wegzeiten, Essen, Puffer): time_hint = konkrete Uhrzeit "HH:MM" in einem free_window; nicht direkt vor Lernblöcken, Lerntests oder Fußball. Insgesamt (Training + Lernen) höchstens max_planned_min verplanen – Puffer lassen.
- Zweite Einheit am Tag (second_*): nur wenn Bereitschaft gut, Belastung im Rahmen und genug freie Zeit – z. B. Yoga/Mobilität am Abend, lockerer Lauf, kurze Core-Einheit. second_items wie "Name | Detail". Sonst second_kind "keine", second_minutes 0, Rest leer. second_reason: ein kurzer Satz.
- exercise_prefs: dislike-Übungen nie einplanen; swapped zeigt deine gewählten Ersatzübungen – diese verwenden.
- club_plan (falls vorhanden) = Vereinsplan mit Pflicht-Einheiten (pflicht: true). fixed_main ist die heutige Einheit und steht fest: gib sie als Haupteinheit genau so zurück (kind, focus, intensity, duration_min wie fixed_main, session leer). Du entscheidest nur über yoga und eine optionale zweite Einheit (second_*): nur bei guten Werten (Bereitschaft ab ca. 70, Ruhepuls normal) und genug freier Zeit, sonst second_kind "keine". Keine Plyometrie, keine zusätzliche Kraft für die Beine, nichts Hartes in den 48 h vor schnellen Läufen (hart: true). Ruhetag (rest_days) bleibt frei – höchstens Yoga/Mobilität. Überlastung vermeiden hat Vorrang vor mehr. reasoning: 1–2 Sätze, warum du zusätzlich etwas planst oder bewusst nicht.
- Trainings mit von_hand: true hast du selbst eingetragen (keine Sensordaten), bearbeitet: true wurde von dir korrigiert. Werte darin vorsichtiger gewichten (Belastung eher etwas höher annehmen als zu niedrig).
TXT;
    }

    private static function askAi(array $ctx, string $userNote): array
    {
        $payload = Body::filterForAi($ctx);
        if (Lyfta::available()) {
            $payload['lyfta_exercises'] = Lyfta::catalogForPrompt(80);
            $payload['disliked_exercises'] = Lyfta::dislikedForPrompt();
        }
        if ($userNote !== '') {
            $payload['user_note'] = mb_substr($userNote, 0, 300);
        }
        $content = [['type' => 'text', 'text' => "Daten für heute (JSON):\n" . json_encode($payload, JSON_UNESCAPED_UNICODE)]];
        return Ai::structured('decision', self::systemPrompt(), $content, self::schema(), 5000);
    }

    /**
     * Datensparsam: Termintitel nur weitergeben, wenn sie mit Sport zu tun haben.
     * Alles andere wird zu "Termin" (keine Namen, Orte oder privaten Details an die KI).
     */
    public static function eventLabel(string $title): string
    {
        $t = mb_strtolower($title);
        foreach (['fußball', 'fussball', 'training', 'spiel', 'match', 'turnier', 'lauf', 'run', 'gym', 'fitness', 'boxen', 'workout', 'sport', 'wettkampf', 'testspiel', 'pokal', 'yoga'] as $k) {
            if (str_contains($t, $k)) {
                return mb_substr($title, 0, 50);
            }
        }
        return 'Termin';
    }

    // ------------------------------------------------------------------ Vereinsplan (Update 8)

    /**
     * Tag mit aktivem Vereinsplan: Die Einheit des Plans steht fest (Pflicht darf nicht wegfallen).
     * Der Coach entscheidet nur über Zusätze (zweite Einheit, Yoga) und sagt bei schlechten Werten klar, was ihm auffällt.
     */
    private static function computeClub(string $day, array $ctx, string $userNote): array
    {
        $club = ClubPlan::activeOn($day);
        $units = ClubPlan::unitsForDay($day);
        $health = self::dutyHealth($ctx, $userNote);
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        $rest = in_array($wd, $club['plan']['rest_days'] ?? [], true);
        $extras = [];
        if ($units) {
            $main = null;
            foreach ($units as $i => $u) {
                $p = ClubPlan::planFor($u);
                if (!$u['duty']) {
                    // Eigene Kraft-Routine (keine Pflicht): der Coach passt sie an deine Erholung an
                    if ($health['level'] === 'ruhe') {
                        $p = self::result(true, 'Yoga/Mobilität', 'Erholung statt ' . $u['def']['title'], 'leicht', 30, '', ['Deine Kraft-Routine ist keine Pflicht – heute lieber Erholung.'], [],
                            [['block' => 'info', 'name' => 'Spaziergang', 'detail' => '20–30 min locker', 'minutes' => 25]]) + ['plan_unit' => $p['plan_unit'] + ['skipped' => true]];
                    } elseif ($health['level'] === 'leicht') {
                        $p = ClubPlan::planFor($u, 'leicht');
                        $p['reasoning'] .= ' Wegen deiner Werte mit weniger Sätzen; die Gewichte rechnet die App aus deinem Lyfta-Verlauf.';
                    }
                }
                if ($u['duty'] && $health['flags']) {
                    $p['warnings'][] = $health['text'];
                    $p['health'] = ['flags' => $health['flags'], 'level' => $health['level'], 'unit_id' => $u['id'], 'variant' => $u['variant']];
                }
                if ($main === null) $main = $p; else $extras[] = $p;
            }
            $hard = (bool)array_filter($units, fn($u) => !empty($u['def']['hard']));
            $kinds = array_map(fn($u) => $u['def']['kind'], $units);
            $main['yoga'] = self::clubYoga($ctx, $hard ? 'hamstrings' : (in_array('Kraft', $kinds, true) ? (array_filter($units, fn($u) => !empty($u['def']['legs'])) ? 'hips' : 'football') : 'hamstrings'), $hard ? 12 : 15);
            $fixed = ['kind' => $main['kind'], 'focus' => $main['focus'], 'intensity' => $main['intensity'], 'duration_min' => $main['duration_min'], 'pflicht' => (bool)($main['plan_unit']['duty'] ?? false)];
        } elseif ($rest) {
            $main = self::result(false, 'Ruhetag', 'Ruhetag laut Vereinsplan', 'leicht', 0, '', ['Heute ist Ruhetag im Vereinsplan – Pause zählt zum Plan.'], [], [
                ['block' => 'info', 'name' => 'Spaziergang', 'detail' => '20–30 min locker an der frischen Luft'],
                ['block' => 'info', 'name' => 'Früh schlafen', 'detail' => 'Erholung für die neue Woche'],
            ], self::clubYoga($ctx, 'recovery', 30));
            $fixed = ['kind' => 'Ruhetag', 'focus' => 'Ruhetag laut Vereinsplan', 'intensity' => 'leicht', 'duration_min' => 0, 'pflicht' => false];
        } else {
            // Tag ohne Einheit (z. B. weil eine Einheit verschoben wurde): locker bleiben, damit die Pflicht frisch gelingt
            $main = self::result(true, 'Aktive Erholung', 'Freier Tag im Vereinsplan', 'leicht', 30, '', ['Heute steht keine Einheit aus dem Vereinsplan an – locker bewegen, damit die nächsten Pflicht-Einheiten frisch gelingen.'], [], [
                ['block' => 'info', 'name' => 'Lockeres Gehen oder Radfahren', 'detail' => '20–30 min ganz locker', 'minutes' => 25],
            ], self::clubYoga($ctx, 'football', 20));
            $fixed = ['kind' => 'Aktive Erholung', 'focus' => 'Freier Tag im Vereinsplan', 'intensity' => 'leicht', 'duration_min' => 30, 'pflicht' => false];
        }
        if ($health['flags'] && !$units) $main['warnings'][] = $health['text'];

        $engine = 'rules';
        $second = null;
        if (Ai::available()) {
            $ai = self::askAi($ctx + ['fixed_main' => $fixed], $userNote);
            if ($ai['ok']) {
                $engine = 'ai';
                $d = (array)$ai['data'];
                $second = self::second($d);
                if ($second && !self::extraAllowed($second, $ctx, $health, $units, $rest)) $second = null;
                if (isset($d['yoga']) && is_array($d['yoga']) && (int)($d['yoga']['minutes'] ?? 0) > 0 && empty($ctx['yoga']['done_today'])) {
                    $main['yoga'] = self::sanitize(['yoga' => $d['yoga']])['yoga'] ?? $main['yoga'];
                }
                $why = trim((string)($d['reasoning'] ?? ''));
                if ($why !== '') $main['reasoning'] .= ' Coach: ' . mb_substr($why, 0, 300);
                foreach (array_slice((array)($d['warnings'] ?? []), 0, 2) as $w) {
                    $w = mb_substr((string)$w, 0, 200);
                    if ($w !== '' && !in_array($w, $main['warnings'], true)) $main['warnings'][] = $w;
                }
            } else {
                app_log("Entscheidung $day (Vereinsplan): KI nicht genutzt: {$ai['error']}");
            }
        }
        if ($engine === 'rules') $main['reasoning'] .= ' Zusatztraining heute: keins (ohne KI plant die App nur die Einheiten des Vereinsplans und Yoga).';
        if ($health['flags'] && $units) $main['reasoning'] .= ' ' . $health['short'];
        $main['session'] = self::withWeights($main['session']);
        foreach ($extras as &$x) $x['session'] = self::withWeights($x['session']);
        unset($x);
        $main['extras'] = $extras;
        $main['second'] = $second;
        $main['time_hint'] = $main['time_hint'] ?? '';
        return [$main, $engine, $ctx];
    }

    /** Was fällt bei Erholung, Schlaf, Ruhepuls, Belastung oder deiner Notiz auf? */
    public static function dutyHealth(array $ctx, string $userNote = ''): array
    {
        $r = $ctx['readiness'] ?? [];
        $f = $r['facts'] ?? [];
        $flags = [];
        $level = 'normal';
        $score = $r['score'] ?? null;
        if ($score !== null && $score < 45) { $flags[] = "Erholung nur $score/100"; $level = $score < 35 ? 'ruhe' : 'leicht'; }
        $rhr = $f['resting_hr']['diff_bpm'] ?? 0;
        if ($rhr >= 7) { $flags[] = "Ruhepuls $rhr Schläge über deinem Schnitt (möglicher Infekt)"; $level = 'ruhe'; }
        elseif ($rhr >= 5) { $flags[] = "Ruhepuls $rhr Schläge erhöht"; $level = $level === 'ruhe' ? 'ruhe' : 'leicht'; }
        if (isset($f['sleep']['hours']) && (float)$f['sleep']['hours'] < 5) { $flags[] = 'nur ' . self::de((float)$f['sleep']['hours']) . ' h Schlaf'; $level = $level === 'ruhe' ? 'ruhe' : 'leicht'; }
        if (($f['load']['acwr'] ?? 0) > 1.5) { $flags[] = 'Belastung deutlich höher als üblich'; $level = $level === 'ruhe' ? 'ruhe' : 'leicht'; }
        $note = mb_strtolower($userNote);   // nur deine aktuelle Notiz (dauerhafte Hinweise aus den Zielen wären sonst jeden Tag „krank“)
        if (preg_match('/krank|erkält|fieber|grippe|infekt|halsweh|husten/u', $note)) { $flags[] = 'du hast dich krank gemeldet'; $level = 'ruhe'; }
        if (preg_match('/schmerz|verletz|zerr|tut weh|umgeknickt|knie|sehne|wade zieht/u', $note)) { $flags[] = 'du hast Schmerzen oder eine Verletzung erwähnt'; $level = 'ruhe'; }
        if (!$flags) return ['flags' => [], 'level' => 'normal', 'text' => '', 'short' => ''];
        $text = 'Mir fällt auf: ' . implode(', ', $flags) . '. Die Pflicht-Einheit bleibt im Plan. Vorschlag: '
            . ($level === 'ruhe' ? 'heute nicht hart trainieren – nimm die leichtere Variante oder verschiebe innerhalb der Woche, und sprich mit deinem Trainer.' : 'die leichtere Variante, und bei Zweifeln kurz mit deinem Trainer sprechen.')
            . ' Du entscheidest.';
        return ['flags' => $flags, 'level' => $level, 'text' => $text, 'short' => 'Achtung: ' . implode(', ', $flags) . ' – Vorschlag steht in den Hinweisen, du entscheidest.'];
    }

    /** Zusatz nur bei guten Werten, genug Zeit und ohne Risiko für die Pflicht */
    private static function extraAllowed(array $second, array $ctx, array $health, array $units, bool $rest): bool
    {
        $soft = in_array($second['kind'], ['Yoga/Mobilität', 'Aktive Erholung'], true);
        if ($soft) return true;
        if ($rest || $health['flags']) return false;
        if (in_array($second['kind'], ['Plyometrik', 'Intervalle', 'Kraft', 'Boxen', 'Fußball'], true)) return false;
        if (($ctx['readiness']['score'] ?? 0) < 70) return false;
        if (array_filter($units, fn($u) => !empty($u['def']['hard']))) return false;
        // morgen schnelle Läufe → heute nichts Zusätzliches
        $tomorrow = (new DateTimeImmutable($ctx['day']))->modify('+1 day')->format('Y-m-d');
        foreach (ClubPlan::unitsForDay($tomorrow) as $u) if (!empty($u['def']['hard'])) return false;
        return (int)$second['duration_min'] <= 45;
    }

    private static function clubYoga(array $ctx, string $focus, int $min): ?array
    {
        if (!empty($ctx['yoga']['done_today'])) return null;
        return ['minutes' => $min, 'focus' => isset(Yoga::FOCUS[$focus]) ? $focus : 'football', 'note' => ''];
    }

    public static function sanitize(array $r): array
    {
        $kind = in_array($r['kind'] ?? '', self::KINDS, true) ? $r['kind'] : 'Aktive Erholung';
        $session = [];
        foreach (array_slice((array)($r['session'] ?? []), 0, 14) as $s) {
            if (!is_array($s)) continue;
            $block = in_array($s['block'] ?? '', self::BLOCKS, true) ? $s['block'] : 'info';
            $item = [
                'block' => $block,
                'name' => mb_substr(trim((string)($s['name'] ?? '')), 0, 80),
                'detail' => mb_substr((string)($s['detail'] ?? ''), 0, 160),
            ];
            foreach (['sets' => [0, 30], 'reps_min' => [0, 300], 'reps_max' => [0, 300], 'rest_s' => [0, 900]] as $k => [$lo, $hi]) {
                $v = (int)($s[$k] ?? 0);
                if ($v > 0) $item[$k] = max($lo, min($hi, $v));
            }
            if (isset($item['reps_min']) && !isset($item['reps_max'])) $item['reps_max'] = $item['reps_min'];
            if (isset($item['reps_max'], $item['reps_min']) && $item['reps_max'] < $item['reps_min']) $item['reps_max'] = $item['reps_min'];
            if ((float)($s['minutes'] ?? 0) > 0) $item['minutes'] = round(min(180, (float)$s['minutes']), 1);
            if (preg_match('/^\d{1,2}:\d{2}$/', trim((string)($s['pace'] ?? '')))) $item['pace'] = trim((string)$s['pace']);
            if ($block === 'uebung') {
                $id = (int)($s['lyfta_id'] ?? 0);
                if ($id > 0 && Lyfta::available() && Db::value('SELECT id FROM d3_lyfta_exercises WHERE id = ?', [$id])) {
                    $item['lyfta_id'] = $id;
                    $item['name'] = (string)Db::value('SELECT name FROM d3_lyfta_exercises WHERE id = ?', [$id]);
                } elseif ($item['name'] !== '') {
                    $item['lyfta_name'] = $item['name']; // wird beim Übertragen im Lyfta-Katalog gesucht
                }
            }
            if ($item['name'] !== '') $session[] = $item;
        }
        $yoga = null;
        if (isset($r['yoga']) && is_array($r['yoga']) && (int)($r['yoga']['minutes'] ?? 0) > 0) {
            $yoga = [
                'minutes' => max(5, min(60, (int)$r['yoga']['minutes'])),
                'focus' => isset(Yoga::FOCUS[$r['yoga']['focus'] ?? '']) ? $r['yoga']['focus'] : 'football',
                'note' => mb_substr((string)($r['yoga']['note'] ?? ''), 0, 200),
            ];
        }
        return [
            'train' => (bool)($r['train'] ?? false) && $kind !== 'Ruhetag',
            'kind' => $kind,
            'focus' => mb_substr((string)($r['focus'] ?? ''), 0, 160),
            'intensity' => in_array($r['intensity'] ?? '', self::INTENSITIES, true) ? $r['intensity'] : 'leicht',
            'duration_min' => max(0, min(240, (int)($r['duration_min'] ?? 0))),
            'time_hint' => mb_substr((string)($r['time_hint'] ?? ''), 0, 120),
            'reasoning' => mb_substr((string)($r['reasoning'] ?? ''), 0, 900),
            'session' => $session,
            'yoga' => $yoga,
            'warnings' => array_map(fn($w) => mb_substr((string)$w, 0, 200), array_slice((array)($r['warnings'] ?? []), 0, 5)),
        ];
    }

    /** Gewichtsvorgaben aus dem Lyfta-Verlauf ergänzen (ohne KI) */
    private static function withWeights(array $session): array
    {
        foreach ($session as &$it) {
            if (($it['block'] ?? '') !== 'uebung') continue;
            $min = (int)($it['reps_min'] ?? 0);
            $max = (int)($it['reps_max'] ?? $min);
            if (!empty($it['lyfta_id']) && Lyfta::available() && $min > 0) {
                $sug = Lyfta::suggest((int)$it['lyfta_id'], $min, $max);
                $it['weight'] = $sug['weight'];
                $it['last'] = $sug['last'];
            }
            if (!empty($it['sets']) && $min > 0) {
                $it['detail'] = $it['sets'] . ' × ' . ($min === $max ? $min : "{$min}–{$max}")
                    . (isset($it['weight']) && $it['weight'] > 0 ? ' · ' . str_replace('.', ',', (string)$it['weight']) . ' kg' : '')
                    . (!empty($it['rest_s']) ? ' · ' . self::restLabel((int)$it['rest_s']) . ' Pause' : '');
            }
        }
        unset($it);
        return $session;
    }

    private static function restLabel(int $s): string
    {
        return $s >= 60 ? (intdiv($s, 60) . ($s % 60 ? ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT) : '') . ' min') : "$s s";
    }

    // ------------------------------------------------------------------ Regeln (ohne KI)

    public static function rules(array $ctx): array
    {
        $r = $ctx['readiness'];
        $score = $r['score'];
        $f = $r['facts'];
        $fb = $ctx['football'] ?? [];
        $phase = $fb['phase'] ?? '';
        $profile = $ctx['profile'];
        $maxMin = (int)(($ctx['constraints']['minutes_per_day'] ?? 0) ?: ($profile['session_max_min'] ?? 75) ?: 75);
        $bestWindow = 0;
        $bestFrom = '';
        foreach ($ctx['calendar']['free_windows'] as $w) {
            if ($w['minutes'] > $bestWindow) {
                $bestWindow = $w['minutes'];
                $bestFrom = $w['from'];
            }
        }
        $timeHint = $bestFrom !== '' ? "ab $bestFrom (größtes freies Fenster: {$bestWindow} min)" : 'wenn es dir passt';
        $rhrDiff = $f['resting_hr']['diff_bpm'] ?? 0;
        $acwr = $f['load']['acwr'] ?? 1.0;
        $streak = $f['load']['training_days_in_row'] ?? 0;
        $sinceStrength = $f['load']['days_since_strength'] ?? null;
        $reasons = [];
        $warnings = [];
        $yogaDone = !empty($ctx['yoga']['done_today']);
        $yoga = fn(int $min, string $focus, string $note = '') => $yogaDone ? null : ['minutes' => $min, 'focus' => $focus, 'note' => $note];

        if ($score === null) {
            $reasons[] = 'Noch keine Erholungsdaten (Schlaf/HRV/Ruhepuls) für heute – ich plane vorsichtig mittel.';
            $level = 'mittel';
        } else {
            $reasons[] = "Bereitschaft $score/100 ({$r['label']}).";
            $level = $score >= 75 ? 'hart' : ($score >= 60 ? 'mittel' : ($score >= 45 ? 'leicht' : 'ruhe'));
        }
        if (isset($f['sleep']['hours'])) {
            $h = (float)$f['sleep']['hours'];
            $reasons[] = 'Schlaf ' . self::de($h) . ' h (Ziel ' . self::de((float)$f['sleep']['target_h']) . ' h).';
            if ($h < 5 && in_array($level, ['hart', 'mittel'], true)) {
                $level = 'leicht';
                $reasons[] = 'Mit so wenig Schlaf heute nur locker.';
            } elseif ($h < 6 && $level === 'hart') {
                $level = 'mittel';
                $reasons[] = 'Wegen des kurzen Schlafs nur mittlere Intensität.';
            }
        }
        // Lernlast: viel Lernen oder Lerntest heute → höchstens mittel und kürzer
        $study = $ctx['study'] ?? [];
        if ((($study['minutes_today'] ?? 0) >= 150 || !empty($study['test_today'])) && $level === 'hart') {
            $level = 'mittel';
            $reasons[] = !empty($study['test_today']) ? 'Heute ist ein Lerntest – Training nur moderat.' : 'Heute stehen ' . $study['minutes_today'] . ' min Lernen an – Training moderat.';
        }
        // Letzte Bewertungen: zu hart empfunden oder schwach bewertet → heute eine Stufe vorsichtiger
        foreach (array_slice($ctx['recent_ratings'] ?? [], 0, 2) as $rt) {
            if (($rt['flag'] ?? '') === 'zu hart empfunden' || (($rt['score'] ?? 100) < 50)) {
                $down = ['hart' => 'mittel', 'mittel' => 'leicht', 'leicht' => 'leicht', 'ruhe' => 'ruhe'];
                if ($level !== $down[$level]) {
                    $level = $down[$level];
                    $reasons[] = 'Dein letztes Training (' . $rt['activity'] . ') war ' . (($rt['flag'] ?? '') ? 'gefühlt zu hart' : 'schwach bewertet') . ' – heute etwas vorsichtiger.';
                }
                break;
            }
        }
        if ($rhrDiff >= 7) {
            $level = 'ruhe';
            $warnings[] = "Ruhepuls {$rhrDiff} Schläge über deinem Schnitt – möglicher Infekt oder Stress. Achte auf dich.";
        }
        if ($acwr > 1.5 && $level !== 'ruhe') {
            $level = 'leicht';
            $reasons[] = 'Deine Belastung der letzten Woche ist deutlich höher als üblich.';
        }
        if ($streak >= 4 && in_array($level, ['hart', 'mittel'], true)) {
            $level = 'leicht';
            $reasons[] = "$streak Trainingstage am Stück – heute etwas Entlastung.";
        }

        // ---- Fußball hat Vorrang
        if ($phase === 'MD') {
            $reasons[] = 'Heute ist Spieltag – volle Energie fürs Spiel.';
            return self::result(true, 'Fußball', 'Spieltag', $level === 'ruhe' ? 'leicht' : 'hart', 0, '', $reasons, $warnings, [
                ['block' => 'info', 'name' => 'Aktivierung vor dem Spiel', 'detail' => 'Kurze Yoga-Aktivierung (unten) ca. 2–3 h vorher'],
                ['block' => 'info', 'name' => 'Nach dem Spiel', 'detail' => 'Auslaufen 5 min, viel trinken, Kohlenhydrate + Eiweiß'],
            ], $yoga(10, 'activation', 'Vor dem Spiel, nichts Statisches lange halten'));
        }
        if ($phase === 'MD+1') {
            $reasons[] = 'Gestern war Spiel – heute Erholung.';
            return self::result(true, 'Aktive Erholung', 'Regeneration nach dem Spiel', 'leicht', 30, $timeHint, $reasons, $warnings, [
                ['block' => 'info', 'name' => 'Lockeres Radfahren oder Spaziergang', 'detail' => '20–30 min ganz locker', 'minutes' => 25],
            ], $yoga(35, 'recovery', 'Ruhig atmen, lange halten'));
        }
        if (!empty($fb['training_today'])) {
            $reasons[] = 'Heute ist Mannschaftstraining (' . implode(', ', $fb['training_today']) . ') – das ist dein Haupttraining.';
            $extra = in_array($level, ['hart', 'mittel'], true) && $phase !== 'MD-1'
                ? [['block' => 'info', 'name' => 'Optional: Core & Oberkörper', 'detail' => '15 min, z. B. Liegestütze, Rudern mit Band, Plank']]
                : [];
            return self::result(true, 'Fußball', 'Mannschaftstraining', $level === 'ruhe' ? 'leicht' : 'mittel', 0, '', $reasons, $warnings,
                $extra, $yoga(15, 'football', 'Nach dem Training oder am Abend'));
        }
        if ($level === 'ruhe') {
            return self::result(false, 'Ruhetag', 'Regeneration', 'leicht', 0, '', $reasons, $warnings, [
                ['block' => 'info', 'name' => 'Spaziergang', 'detail' => '20–30 min locker an der frischen Luft'],
                ['block' => 'info', 'name' => 'Früh schlafen', 'detail' => 'Heute 30 min früher ins Bett'],
            ], $yoga(30, 'recovery'));
        }
        if ($bestWindow > 0 && $bestWindow < 30) {
            $reasons[] = 'Dein Kalender ist heute voll.';
            return self::result(false, 'Ruhetag', 'Voller Tag', 'leicht', 0, '', $reasons, $warnings, [], $yoga(15, 'football'));
        }
        if ($level === 'leicht') {
            return self::result(true, 'Yoga/Mobilität', 'Beweglichkeit & lockere Bewegung', 'leicht', 40, $timeHint, $reasons, $warnings, [
                ['block' => 'info', 'name' => 'Lockeres Cardio (Rad, Spaziergang, lockerer Lauf)', 'detail' => '20 min in Zone 2 – du kannst dich unterhalten', 'minutes' => 20],
            ], $yoga(30, 'football'));
        }
        if ($phase === 'MD-1' || !empty($fb['training_tomorrow'])) {
            $reasons[] = $phase === 'MD-1' ? 'Morgen ist Spiel – heute keine schweren Beine.' : 'Morgen ist Mannschaftstraining – Beine schonen.';
            return self::result(true, 'Kraft', 'Oberkörper locker', 'leicht', min(40, $maxMin), $timeHint, $reasons, $warnings,
                self::strengthSession('upper', 'leicht'), $yoga(15, 'activation'));
        }

        $duration = min($maxMin, max(25, $bestWindow > 0 ? $bestWindow - 15 : $maxMin));
        $recentKinds = array_column($ctx['recent_plans'], 'kind');
        $last3 = array_slice($recentKinds, 0, 3);
        $runs = $ctx['recent_runs'] ?? [];

        // Kraft, wenn letzte Krafteinheit ≥ 2 Tage her (oder nie)
        if (($sinceStrength === null || $sinceStrength >= 2) && !in_array($recentKinds[0] ?? '', ['Kraft', 'Calisthenics'], true)) {
            $lastFocus = '';
            foreach ($ctx['recent_plans'] as $p) {
                if ($p['kind'] === 'Kraft') { $lastFocus = $p['focus']; break; }
            }
            $variant = str_ends_with(trim($lastFocus), ' A') ? 'B' : 'A';
            $legs = $phase !== 'MD-2';
            $reasons[] = $sinceStrength === null ? 'Kein Krafttraining in den letzten Wochen erfasst.' : "Letztes Krafttraining vor $sinceStrength Tagen.";
            if (!$legs) $reasons[] = 'Übermorgen ist Spiel – Beine nur mit wenig Volumen.';
            return self::result(true, 'Kraft', ($legs ? 'Ganzkörper ' : 'Oberkörper-Fokus ') . $variant, $level, min($duration, 70), $timeHint, $reasons, $warnings,
                self::strengthSession($legs ? "full$variant" : 'upper', $level), $yoga(15, 'hips'));
        }
        // Sonst Abwechslung: Intervalle / Boxen / Lauf / Plyometrik / Calisthenics
        $options = $level === 'hart' && $phase !== 'MD-2' ? ['Intervalle', 'Boxen', 'Plyometrik', 'Lauf', 'Calisthenics'] : ['Lauf', 'Boxen', 'Calisthenics', 'Intervalle'];
        $kind = 'Lauf';
        foreach ($options as $o) {
            if (!in_array($o, $last3, true)) { $kind = $o; break; }
        }
        $reasons[] = 'Gestern bzw. vorgestern war Kraft dran – heute etwas anderes für Abwechslung.';
        switch ($kind) {
            case 'Intervalle':
                return self::result(true, 'Intervalle', 'Tempo-Intervalle', $level, min($duration, 50), $timeHint, $reasons, $warnings, self::runSession('interval', $runs), $yoga(12, 'hamstrings'));
            case 'Boxen':
                return self::result(true, 'Boxen', 'Sandsack & Seil', $level, min($duration, 45), $timeHint, $reasons, $warnings, self::boxingSession($level), $yoga(12, 'back'));
            case 'Plyometrik':
                return self::result(true, 'Plyometrik', 'Sprungkraft', $level, min($duration, 40), $timeHint, $reasons, $warnings, self::strengthSession('plyo', $level), $yoga(15, 'calves_ankles'));
            case 'Calisthenics':
                return self::result(true, 'Calisthenics', 'Körpergewicht', $level, min($duration, 45), $timeHint, $reasons, $warnings, self::strengthSession('cali', $level), $yoga(15, 'football'));
            default:
                return self::result(true, 'Lauf', 'Lockerer Dauerlauf (Zone 2)', $level, min($duration, 50), $timeHint, $reasons, $warnings, self::runSession('easy', $runs), $yoga(15, 'hamstrings'));
        }
    }

    /** Kraft-Einheit aus deinen Lyfta-Lieblingsübungen (sonst Standardübungen, die in Lyfta gesucht werden) */
    private static function strengthSession(string $type, string $level): array
    {
        $scheme = $level === 'hart' ? [4, 6, 8, 150] : ($level === 'mittel' ? [3, 8, 10, 120] : [2, 10, 12, 90]);
        $groups = [
            'fullA' => [['Quadrizeps', 'Oberschenkel'], ['Brust'], ['Rücken'], ['Schultern'], ['Rumpf']],
            'fullB' => [['Beinbeuger', 'Hüfte'], ['Rücken'], ['Brust', 'Schultern'], ['Oberschenkel', 'Quadrizeps'], ['Bizeps', 'Trizeps', 'Oberarme']],
            'upper' => [['Brust'], ['Rücken'], ['Schultern'], ['Bizeps', 'Trizeps', 'Oberarme'], ['Rumpf']],
        ];
        $fallback = [
            'fullA' => ['Barbell Squat', 'Bench Press', 'Bent Over Row', 'Overhead Press', 'Plank'],
            'fullB' => ['Romanian Deadlift', 'Lat Pulldown', 'Incline Dumbbell Press', 'Bulgarian Split Squat', 'Dumbbell Curl'],
            'upper' => ['Dumbbell Bench Press', 'Seated Cable Row', 'Lateral Raise', 'Triceps Pushdown', 'Plank'],
            'plyo' => [['Box Jump', 4, 5, 5, 90], ['Broad Jump', 4, 4, 4, 90], ['Lateral Bound', 3, 6, 6, 75], ['Pogo Jumps', 3, 15, 20, 60], ['Tuck Jump', 3, 6, 6, 75]],
            'cali' => [['Pull Up', 4, 5, 8, 120], ['Push Up', 4, 10, 15, 90], ['Dips', 3, 6, 10, 90], ['Pistol Squat', 3, 4, 6, 90], ['Hollow Body Hold', 3, 20, 30, 60]],
        ];
        $session = [['block' => 'aufwaermen', 'name' => 'Aufwärmen', 'detail' => '5–8 min: Seilspringen + dynamische Mobilität', 'minutes' => 6]];
        if (in_array($type, ['plyo', 'cali'], true)) {
            foreach ($fallback[$type] as [$n, $sets, $rmin, $rmax, $rest]) {
                $sets = $level === 'leicht' ? max(2, $sets - 1) : $sets;
                $session[] = ['block' => 'uebung', 'name' => $n, 'lyfta_name' => $n, 'sets' => $sets, 'reps_min' => $rmin, 'reps_max' => $rmax, 'rest_s' => $rest, 'detail' => ''];
            }
            return $session;
        }
        $stats = Lyfta::available() ? Lyfta::exerciseStats(300) : [];
        $used = [];
        foreach ($groups[$type] as $i => $parts) {
            $pick = null;
            foreach ($stats as $e) {
                if ($e['disliked'] || isset($used[$e['id']]) || $e['type'] === 'cardio') continue;
                foreach ($parts as $p) {
                    if (str_contains((string)$e['body_parts'], $p) || str_contains((string)$e['muscles'], $p)) { $pick = $e; break 2; }
                }
            }
            $last = $i === count($groups[$type]) - 1;
            $item = ['block' => 'uebung', 'sets' => $last ? 3 : $scheme[0], 'reps_min' => $last ? 10 : $scheme[1], 'reps_max' => $last ? 15 : $scheme[2], 'rest_s' => $last ? 75 : $scheme[3], 'detail' => ''];
            if ($pick) {
                $used[$pick['id']] = true;
                $session[] = $item + ['name' => $pick['name'], 'lyfta_id' => $pick['id']];
            } else {
                $n = $fallback[$type][$i];
                $session[] = $item + ['name' => $n, 'lyfta_name' => $n];
            }
        }
        return $session;
    }

    private static function runSession(string $type, array $runs): array
    {
        $p = fn(float $s) => intdiv((int)round($s), 60) . ':' . str_pad((string)((int)round($s) % 60), 2, '0', STR_PAD_LEFT);
        // Tempo aus deinen Laufzonen (Referenz ≈ 5-km-Tempo), sonst aus dem Schnitt der letzten Läufe
        $ref = null;
        $z = Analysis::runZones();
        if (!empty($z['reference_pace'])) {
            [$m, $sec] = array_map('intval', explode(':', $z['reference_pace']));
            $ref = $m * 60 + $sec;
        }
        $paces = array_filter(array_column($runs, 'pace_s'));
        $avg = $paces ? array_sum($paces) / count($paces) : 360;
        $easy = $ref ? $ref * 1.30 : $avg + 45;
        $interval = $ref ? $ref * 0.99 : max(180, $avg - 40);
        $hr = $z['hr']['bounds'] ?? null;
        $easyHr = $hr ? ', Puls bis ' . ($hr[2] - 1) : '';
        if ($type === 'interval') {
            return [
                ['block' => 'aufwaermen', 'name' => 'Einlaufen', 'detail' => '10 min locker + 3 Steigerungen', 'minutes' => 10, 'pace' => $p($easy)],
                ['block' => 'intervall', 'name' => 'Intervalle', 'detail' => '6 × 2 min schnell, 2 min Trabpause – auf der Uhr Runde drücken', 'sets' => 6, 'minutes' => 2, 'rest_s' => 120, 'pace' => $p($interval)],
                ['block' => 'cooldown', 'name' => 'Auslaufen', 'detail' => '8 min ganz locker', 'minutes' => 8, 'pace' => $p($easy * 1.05)],
            ];
        }
        return [
            ['block' => 'lauf', 'name' => 'Lockerer Dauerlauf', 'detail' => '35–40 min gleichmäßig, Unterhaltungstempo' . $easyHr, 'minutes' => 38, 'pace' => $p($easy)],
            ['block' => 'info', 'name' => 'Optional', 'detail' => '4 × 20 s Steigerungen am Ende'],
        ];
    }

    private static function boxingSession(string $level): array
    {
        $rounds = $level === 'hart' ? 8 : 6;
        return [
            ['block' => 'aufwaermen', 'name' => 'Seilspringen', 'detail' => '3 × 2 min, 30 s Pause', 'sets' => 3, 'minutes' => 2, 'rest_s' => 30],
            ['block' => 'runde', 'name' => 'Schattenboxen vor dem Spiegel', 'detail' => '2 × 3 min – Technik, Deckung oben', 'sets' => 2, 'minutes' => 3, 'rest_s' => 60],
            ['block' => 'runde', 'name' => 'Sandsack', 'detail' => "$rounds × 3 min, 1 min Pause – Kombinationen + Beinarbeit", 'sets' => $rounds, 'minutes' => 3, 'rest_s' => 60],
            ['block' => 'uebung', 'name' => 'Plank', 'lyfta_name' => 'Plank', 'sets' => 3, 'reps_min' => 30, 'reps_max' => 45, 'rest_s' => 45, 'detail' => '3 × 30–45 s'],
        ];
    }

    private static function de(float $n): string
    {
        return str_replace('.', ',', (string)round($n, 1));
    }

    private static function result(bool $train, string $kind, string $focus, string $intensity, int $duration, string $time, array $reasons, array $warnings, array $session, ?array $yoga = null): array
    {
        if ($duration === 0 && $train) {
            $duration = (int)round(array_sum(array_map(fn($s) => ($s['minutes'] ?? 0) * max(1, $s['sets'] ?? 1), $session)));
        }
        return [
            'train' => $train, 'kind' => $kind, 'focus' => $focus, 'intensity' => $intensity, 'duration_min' => $duration,
            'time_hint' => $time, 'reasoning' => implode(' ', $reasons), 'session' => $session, 'warnings' => $warnings, 'yoga' => $yoga,
        ];
    }
}
