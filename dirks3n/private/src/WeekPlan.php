<?php
declare(strict_types=1);

/**
 * Sonntags-Planung (für die ganze App):
 *  1. Du schreibst frei, was nächste Woche ansteht → KI macht daraus Termine (1 Gemini-Aufruf).
 *  2. Entwurf: Termine + Trainingsart pro Tag (nach Terminen) + Yoga + Habits.
 *  3. Du bestätigst → alles kommt in den Kalender. Konflikte werden angezeigt statt geraten.
 * Der neue Lernplan (ab 14.12.2026) hängt sich später als eigener Schritt (Sonntags-Check-in) hier an.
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
        $monday ??= self::nextMonday();
        $row = Db::one('SELECT * FROM d3_week_plans WHERE week_start = ?', [$monday]);
        $draft = $row && $row['draft_json'] ? (array)json_decode((string)$row['draft_json'], true) : [];
        return [
            'week_start' => $monday, 'status' => $row['status'] ?? 'neu', 'text' => $row['notes'] ?? '',
            'events' => $draft['events'] ?? [], 'warnings' => $draft['warnings'] ?? [], 'questions' => $draft['questions'] ?? [],
            'days' => $row ? self::preview($monday) : [], 'categories' => Calendar::CATEGORIES,
        ];
    }

    /** Schritt 1: Freitext → Termine (Entwurf, noch nicht im Kalender) */
    public static function parseEvents(string $monday, string $text): array
    {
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
            [$monday, $row ? (float)$row['study_hours'] : 0.0, $notes, json_encode($draft, JSON_UNESCAPED_UNICODE)]);
    }

    /** Schritt 2: Entwurf bauen (Vorschau pro Tag) */
    public static function build(string $monday): array
    {
        self::get($monday);
        self::saveDraft($monday, ['warnings' => []]);
        return self::get($monday);
    }

    /** Vorschau pro Tag: Termine, Trainingsart (vorläufig), Yoga, Habits */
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
            $tms = TmsPlan::day($d);
            $studyMin = (int)array_sum(array_map(fn($x) => $x['kind'] === 'pause' ? 0 : $x['minutes'], array_filter($tms, fn($x) => $x['status'] !== 'verpasst')));
            $habits = Habits::available() ? count(Habits::today($d)['items']) : 0;
            $out[] = ['day' => $d, 'weekday' => Calendar::WEEKDAYS[$i + 1], 'new_events' => $events,
                'events' => array_map(fn($e) => ['title' => $e['title'], 'from' => substr($e['start_at'], 11, 5), 'category' => $e['category']], $existing),
                'study' => array_map(fn($x) => ['id' => $x['id'], 'time' => $x['time'], 'title' => $x['title'], 'minutes' => $x['minutes'], 'kind' => $x['kind'], 'status' => $x['status']], $tms),
                'study_min' => $studyMin, 'training' => self::trainingHint($d, $events, $studyMin), 'habits' => $habits];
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

    /** Schritt 3: Bestätigen → Termine in den Kalender */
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
        Notify::add('info', 'Woche geplant', count($plan['events']) . ' Termine stehen im Kalender.', '#/kalender');
        return self::get($monday);
    }

    /** Cron: Sonntag ab 17 Uhr erinnern */
    public static function cron(): array
    {
        $log = [];
        $wd = (int)now()->format('N');
        $h = (int)now()->format('G');
        // Update 17 Lernphase: keine Sonntagsnachricht in der lernfreien Woche (31.12.–3.1.)
        if ($wd === 7 && $h >= 17 && class_exists('NwPlan') && NwPlan::available() && NwPlan::isPause(today()) && (NwPlan::newRules() || LernPhase::applied())) return $log;
        if ($wd === 7 && $h >= 17) {
            $mon = (new DateTimeImmutable('monday next week'))->format('Y-m-d');
            $key = 'sunday-plan-' . $mon;
            if (!Db::one('SELECT week_start FROM d3_week_plans WHERE week_start = ?', [$mon]) && !Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', [$key])) {
                Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', [$key]);
                Notify::add('info', 'Sonntag: Woche planen', 'Was steht nächste Woche an? 5 Minuten – dann plant dirks3n Training und Termine.', '#/wochenplanung', true);
                $log[] = 'Sonntags-Erinnerung gesendet';
            }
        }
        return $log;
    }
}
