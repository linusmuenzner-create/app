<?php
declare(strict_types=1);

/**
 * Sonntags-Planung (für die ganze App):
 *  1. Du schreibst frei, was nächste Woche ansteht → KI macht daraus Termine (1 Gemini-Aufruf).
 *  2. Lernstunden festlegen (Vorschlag aus dem Lernplan).
 *  3. Entwurf: Termine + Lernblöcke zu sinnvollen Zeiten + Trainingsart pro Tag (nach Terminen & Lernlast) + Yoga + Habits.
 *  4. Du bestätigst → alles kommt in den Kalender. Konflikte werden angezeigt statt geraten.
 * Das tägliche Training entscheidet weiterhin jeden Morgen die KI nach Schlaf und Gesundheitsdaten.
 */
final class WeekPlan
{
    public static function nextMonday(): string
    {
        return (int)now()->format('N') === 7 || (int)now()->format('N') >= 5
            ? (new DateTimeImmutable('monday next week'))->format('Y-m-d')
            : (new DateTimeImmutable('monday this week'))->format('Y-m-d');
    }

    public static function get(?string $monday = null): array
    {
        Study::ensureTables();
        $monday ??= self::nextMonday();
        $row = Db::one('SELECT * FROM d3_week_plans WHERE week_start = ?', [$monday]);
        $draft = $row && $row['draft_json'] ? (array)json_decode((string)$row['draft_json'], true) : [];
        $prof = Study::profile();
        $suggest = $prof['onboarding_done'] ? (float)(Db::value('SELECT goal_hours FROM d3_study_weeks WHERE week_start = ?', [$monday]) ?? $prof['weekly_hours']) : 0;
        return [
            'week_start' => $monday, 'status' => $row['status'] ?? 'neu', 'study_hours' => $row ? (float)$row['study_hours'] : $suggest,
            'suggested_hours' => $suggest, 'study_active' => (bool)$prof['onboarding_done'], 'text' => $row['notes'] ?? '',
            'events' => $draft['events'] ?? [], 'warnings' => $draft['warnings'] ?? [], 'questions' => $draft['questions'] ?? [],
            'days' => $row ? self::preview($monday) : [], 'categories' => Calendar::CATEGORIES,
        ];
    }

    /** Schritt 1: Freitext → Termine (Entwurf, noch nicht im Kalender) */
    public static function parseEvents(string $monday, string $text): array
    {
        Study::ensureTables();
        $text = trim(mb_substr($text, 0, 2000));
        $events = [];
        $questions = [];
        if ($text !== '') {
            if (!Ai::available()) throw new InvalidArgumentException('Die KI ist gerade nicht verfügbar (' . Ai::unavailableReason() . '). Trag die Termine bitte unten einzeln ein.');
            $days = [];
            for ($i = 0; $i < 7; $i++) {
                $d = (new DateTimeImmutable($monday))->modify("+$i days");
                $days[] = Calendar::WEEKDAYS[$i + 1] . ' ' . $d->format('Y-m-d');
            }
            $schema = ['type' => 'object', 'properties' => [
                'events' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'day' => ['type' => 'string'], 'from' => ['type' => 'string'], 'to' => ['type' => 'string'], 'title' => ['type' => 'string'],
                    'category' => ['type' => 'string', 'enum' => array_keys(Calendar::CATEGORIES)], 'all_day' => ['type' => 'boolean']], 'required' => ['day', 'title', 'category']]],
                'questions' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], 'required' => ['events', 'questions']];
            $sys = 'Du machst aus einer freien Beschreibung Termine für die Woche ' . implode(', ', $days) . '. '
                . 'Jeder Termin: day (YYYY-MM-DD), from/to (HH:MM, leer wenn unbekannt), kurzer title, category (football_match = Fußballspiel, football_training = Fußballtraining, '
                . 'sport, termin = Schule/Uni/Arzt/Privat, other). Unklare Angaben (fehlende Uhrzeit bei wichtigen Terminen, mehrdeutige Tage) als kurze Rückfrage in questions. Nichts erfinden.';
            $res = Ai::structured('week_plan', $sys, [['type' => 'text', 'text' => $text]], $schema, 2500);
            if (!$res['ok']) throw new InvalidArgumentException('Termine konnten nicht gelesen werden: ' . $res['error']);
            foreach (array_slice((array)$res['data']['events'], 0, 40) as $e) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($e['day'] ?? ''))) continue;
                $events[] = self::cleanEvent($e);
            }
            $questions = array_slice(array_map(fn($q) => mb_substr((string)$q, 0, 200), (array)$res['data']['questions']), 0, 5);
        }
        self::saveDraft($monday, ['notes' => $text, 'events' => $events, 'questions' => $questions]);
        return self::get($monday);
    }

    private static function cleanEvent(array $e): array
    {
        $from = preg_match('/^\d{2}:\d{2}$/', (string)($e['from'] ?? '')) ? $e['from'] : '';
        $to = preg_match('/^\d{2}:\d{2}$/', (string)($e['to'] ?? '')) ? $e['to'] : '';
        return ['day' => (string)$e['day'], 'from' => $from, 'to' => $to, 'title' => mb_substr(trim((string)($e['title'] ?? 'Termin')), 0, 120),
            'category' => isset(Calendar::CATEGORIES[$e['category'] ?? '']) ? $e['category'] : 'termin', 'all_day' => !empty($e['all_day']) || $from === ''];
    }

    /** Termine im Entwurf ändern (hinzufügen/entfernen) */
    public static function setEvents(string $monday, array $events): array
    {
        self::saveDraft($monday, ['events' => array_map([self::class, 'cleanEvent'], array_slice($events, 0, 40)), 'questions' => []]);
        return self::get($monday);
    }

    private static function saveDraft(string $monday, array $patch): void
    {
        $row = Db::one('SELECT * FROM d3_week_plans WHERE week_start = ?', [$monday]);
        $draft = $row && $row['draft_json'] ? (array)json_decode((string)$row['draft_json'], true) : [];
        $notes = $patch['notes'] ?? ($row['notes'] ?? '');
        unset($patch['notes']);
        $draft = array_merge($draft, $patch);
        Db::run("INSERT INTO d3_week_plans (week_start, status, study_hours, notes, draft_json) VALUES (?, 'entwurf', ?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = 'entwurf', notes = VALUES(notes), draft_json = VALUES(draft_json)",
            [$monday, $row ? (float)$row['study_hours'] : (float)Study::profile()['weekly_hours'], $notes, json_encode($draft, JSON_UNESCAPED_UNICODE)]);
    }

    /** Schritt 2+3: Lernstunden setzen und Entwurf bauen (Lernblöcke in die freie Zeit neben den Terminen) */
    public static function build(string $monday, float $hours): array
    {
        $plan = self::get($monday);
        $hours = max(0, min(60, $hours));
        Db::run('UPDATE d3_week_plans SET study_hours = ? WHERE week_start = ?', [$hours, $monday]);
        $warnings = [];
        if ($plan['study_active'] && $hours > 0 && !StudyTest::placementDone()) {
            $warnings[] = 'Lernblöcke kommen erst nach dem Einstufungstest (ca. 1 h, im Lernen-Tab).';
        } elseif ($plan['study_active'] && $hours > 0) {
            StudyPlan::$extraBusy = array_map(fn($e) => $e['all_day'] ? ["{$e['day']} 00:00:00", "{$e['day']} 00:00:01"]
                : ["{$e['day']} {$e['from']}:00", "{$e['day']} " . ($e['to'] ?: date('H:i', strtotime("{$e['day']} {$e['from']}") + 90 * 60)) . ':00'], $plan['events']);
            try {
                StudyPlan::generateWeek($monday, $hours, true);
            } finally {
                StudyPlan::$extraBusy = [];
            }
            $warnings = (array)Settings::get('study_place_warnings_' . $monday, []);
            $free = 0;
            for ($i = 0; $i < 7; $i++) $free += StudyPlan::freeMinutes((new DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d'));
            if ($hours * 60 > $free + 30) $warnings[] = 'Konflikt: ' . $hours . ' h Lernen passen nicht ganz in deine freien Lernfenster (' . round($free / 60, 1) . ' h frei). Weniger Stunden oder mehr Lernzeit-Fenster (Lernen → Einstellungen)?';
        }
        self::saveDraft($monday, ['warnings' => $warnings]);
        return self::get($monday);
    }

    /** Vorschau pro Tag: Termine, Lernblöcke, Trainingsart (vorläufig), Yoga, Habits */
    public static function preview(string $monday): array
    {
        $row = Db::one('SELECT * FROM d3_week_plans WHERE week_start = ?', [$monday]);
        $draft = $row && $row['draft_json'] ? (array)json_decode((string)$row['draft_json'], true) : [];
        $out = [];
        for ($i = 0; $i < 7; $i++) {
            $d = (new DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d');
            $events = array_values(array_filter($draft['events'] ?? [], fn($e) => $e['day'] === $d));
            $existing = array_values(array_filter(Calendar::eventsForDay($d), fn($e) => !in_array($e['origin'], ['study'], true)));
            // Schon im Kalender (z. B. nach erneutem Bestätigen) → nicht doppelt als „neu“ zeigen
            $have = array_map(fn($e) => substr($e['start_at'], 11, 5) . '|' . $e['category'], $existing);
            $events = array_values(array_filter($events, fn($e) => $e['from'] === '' || !in_array($e['from'] . '|' . $e['category'], $have, true)));
            $blocks = StudyPlan::day($d);
            $studyMin = array_sum(array_column($blocks, 'minutes'));
            $habits = Habits::available() ? count(Habits::today($d)['items']) : 0;
            $out[] = ['day' => $d, 'weekday' => Calendar::WEEKDAYS[$i + 1], 'new_events' => $events,
                'events' => array_map(fn($e) => ['title' => $e['title'], 'from' => substr($e['start_at'], 11, 5), 'category' => $e['category']], $existing),
                'study' => $blocks, 'study_min' => $studyMin, 'training' => self::trainingHint($d, $events, $studyMin), 'habits' => $habits];
        }
        return $out;
    }

    /** Vorläufige Trainingsart pro Tag aus Terminen und Lernlast (die echte Entscheidung fällt morgens nach Schlaf & HRV) */
    public static function trainingHint(string $day, array $newEvents, int $studyMin): array
    {
        $cats = array_column($newEvents, 'category');
        $fb = Calendar::footballContext($day);
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $matchTomorrow = ($fb['phase'] ?? '') === 'MD-1' || (bool)array_filter($newEvents, fn($e) => $e['category'] === 'football_match' && $e['day'] === $next);
        if (in_array('football_match', $cats, true) || ($fb['phase'] ?? '') === 'MD') return ['kind' => 'Fußball', 'text' => 'Spieltag – nur Aktivierung (10 min Yoga)', 'yoga' => 10];
        if (($fb['phase'] ?? '') === 'MD+1') return ['kind' => 'Aktive Erholung', 'text' => 'Nach dem Spiel: locker + 35 min Yoga', 'yoga' => 35];
        if (in_array('football_training', $cats, true) || !empty($fb['training_today'])) return ['kind' => 'Fußball', 'text' => 'Mannschaftstraining – höchstens kurze Ergänzung, 15 min Yoga', 'yoga' => 15];
        if ($matchTomorrow) return ['kind' => 'leicht', 'text' => 'Morgen Spiel – Oberkörper locker oder Mobility', 'yoga' => 15];
        if ($studyMin >= 180) return ['kind' => 'kurz', 'text' => 'Viel Lernen – 30–40 min moderat (z. B. Lauf locker) als Ausgleich', 'yoga' => 15];
        if (count($newEvents) >= 3) return ['kind' => 'kurz', 'text' => 'Voller Tag – kurze Einheit oder Ruhetag', 'yoga' => 15];
        return ['kind' => 'normal', 'text' => 'Training nach Tagesform (Kraft, Lauf, Boxen …)', 'yoga' => 30];
    }

    /** Schritt 4: Bestätigen → Termine und Lernblöcke in den Kalender */
    public static function confirm(string $monday): array
    {
        $plan = self::get($monday);
        Coach::$applying = true; // keine Neuplanung pro Termin – der Plan steht ja gerade
        try {
            foreach ($plan['events'] as $e) {
                $exists = $e['from'] !== '' && Db::value("SELECT id FROM d3_calendar_events WHERE origin IN ('app','coach') AND start_at = ? AND category = ?", ["{$e['day']} {$e['from']}:00", $e['category']]);
                if ($exists) continue;
                Calendar::save(['day' => $e['day'], 'from' => $e['from'] ?: '00:00', 'to' => $e['to'], 'title' => $e['title'], 'category' => $e['category'], 'all_day' => $e['all_day']], 'coach');
            }
        } finally {
            Coach::$applying = false;
        }
        Db::run("UPDATE d3_week_plans SET status = 'bestaetigt', confirmed_at = NOW() WHERE week_start = ?", [$monday]);
        $sun = (new DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        foreach (Db::all("SELECT id FROM d3_study_blocks WHERE day >= ? AND day <= ? AND status = 'geplant'", [$monday, $sun]) as $b) {
            StudyPlan::syncCalendar((int)$b['id']);
        }
        Notify::add('info', 'Woche geplant', count($plan['events']) . ' Termine und deine Lernblöcke stehen im Kalender.', '#/kalender');
        return self::get($monday);
    }

    /** Cron: Sonntag ab 17 Uhr erinnern, Montag früh eine Woche ohne Sonntags-Planung automatisch planen */
    public static function cron(): array
    {
        Study::ensureTables();
        $log = [];
        $wd = (int)now()->format('N');
        $h = (int)now()->format('G');
        if ($wd === 7 && $h >= 17) {
            $mon = (new DateTimeImmutable('monday next week'))->format('Y-m-d');
            $key = 'sunday-plan-' . $mon;
            if (!Db::one('SELECT week_start FROM d3_week_plans WHERE week_start = ?', [$mon]) && !Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', [$key])) {
                Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', [$key]);
                Notify::add('info', 'Sonntag: Woche planen', 'Was steht nächste Woche an? 5 Minuten – dann plant dirks3n Lernen, Training und Termine.', '#/wochenplanung', true);
                $log[] = 'Sonntags-Erinnerung gesendet';
            }
        }
        if ($wd === 1 && $h >= 5 && Study::profile()['onboarding_done'] && StudyTest::placementDone()) {
            $mon = today();
            if (!(int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day >= ? AND day <= ? AND kind NOT IN ('test','minimum','zusatz')", [$mon, (new DateTimeImmutable($mon))->modify('+6 days')->format('Y-m-d')])) {
                $wp = Db::one('SELECT status FROM d3_week_plans WHERE week_start = ?', [$mon]);
                if (!$wp || $wp['status'] !== 'entwurf') {
                    StudyPlan::generateWeek($mon);
                    $log[] = 'Lernwoche automatisch geplant';
                }
            }
        }
        return $log;
    }
}
