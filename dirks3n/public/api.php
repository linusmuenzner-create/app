<?php
/**
 * dirks3n – API für die App (nur nach Login).
 * Aufruf: api.php?a=<aktion>
 */
declare(strict_types=1);

require dirname(__DIR__) . '/private/src/bootstrap.php';

Http::requireHttps();
Http::securityHeaders();

$action = (string)($_GET['a'] ?? '');
$method = Http::method();

try {
    // ---------------------------------------------------------------- ohne Login
    if ($action === 'session') {
        $uid = Auth::userId();
        Http::json(['loggedIn' => $uid !== null, 'csrf' => Auth::csrfToken(), 'hasUser' => Auth::hasUser(),
            'needsGoals' => $uid !== null && Goals::needsSetup(), 'v' => D3_APP_VERSION,
            'ui' => $uid !== null ? uiPrefsV16() : null]);
    }
    if ($action === 'login' && $method === 'POST') {
        $b = Http::body();
        $err = Auth::login(trim((string)($b['username'] ?? '')), (string)($b['password'] ?? ''));
        if ($err) {
            Http::error($err, 401);
        }
        Http::json(['ok' => true, 'csrf' => Auth::csrfToken()]);
    }

    // ---------------------------------------------------------------- ab hier Login nötig
    Auth::requireLogin();
    Migrate::run();
    if ($method !== 'GET') {
        Auth::requireCsrf();
    }
    if (in_array($action, ['coach_send', 'goal_chat', 'decide', 'ai_test', 'event_save', 'refresh', 'backup_create', 'selftest', 'tms_home', 'tms_regenerate', 'tms_checkin', 'tms_quiz_finish', 'tms_session_skip', 'tms_move_undo', 'nw', 'nw_import', 'nw_regenerate', 'nw_week_accept', 'nw_settings', 'nw_free_day', 'nw_upload_finish', 'nw_upload_page', 'nw_upload_confirm', 'nw_analyse_retry', 'nw_recheck', 'nw_korpus', 'nw_check'], true)) {
        @set_time_limit(120); // KI-Anfragen können bei Überlastung länger dauern (falls der Server es erlaubt)
    }
    $post = function () use ($method): array {
        if ($method !== 'POST') Http::error('POST erwartet', 405);
        return Http::body();
    };

    switch ($action) {
        case 'logout':
            Auth::logout();
            Http::json(['ok' => true]);

        case 'password_change':
            $b = $post();
            Auth::changePassword(Auth::requireLogin(), (string)($b['current'] ?? ''), (string)($b['new'] ?? ''));
            Http::json(['ok' => true, 'csrf' => Auth::csrfToken()]);

        // ------------------------------------------------------------ Heute
        case 'today':
            $day = validDay($_GET['day'] ?? today());
            if ($day === today()) Habits::autoComplete($day);
            Http::json(todayPayload($day));

        // Update 16: neue Startseite in fünf Blöcken
        case 'home':
            $day = validDay($_GET['day'] ?? today());
            if ($day === today()) Habits::autoComplete($day);
            Http::json(Home::get($day));

        case 'laeufe16':
            header('Cache-Control: private, no-store');
            $ty = (string)($_GET['type'] ?? '');
            Http::json(RunStats::view((string)($_GET['p'] ?? '3m'), validDay($_GET['to'] ?? today()), isset($_GET['from']) ? validDay($_GET['from']) : null, $ty !== '' && isset(RunStats::TYPES[$ty]) ? $ty : null));

        case 'run_type':
            $b = $post(); Http::json(RunStats::setType((int)($b['id'] ?? 0), (string)($b['type'] ?? '')));

        case 'train_load':
            Http::json(TrainStats::load(validDay($_GET['to'] ?? today())));

        case 'train_weeks':
            Http::json(TrainStats::weeks(validDay($_GET['to'] ?? today()), max(1, min(26, (int)($_GET['n'] ?? 8)))));

        case 'train_ring':
            Http::json(TrainStats::weekRing(validDay($_GET['day'] ?? today())) + ['today' => TrainToday::forDay(validDay($_GET['day'] ?? today()))]);

        case 'train_plan':
            $f = validDay($_GET['from'] ?? today()); $t = validDay($_GET['to'] ?? $f);
            if ($t < $f || (strtotime($t) - strtotime($f)) > 45 * 86400) Http::error('Zeitraum höchstens 6 Wochen', 400);
            Http::json(TrainStats::planRange($f, $t));

        case 'body_theme':
            header('Cache-Control: private, no-store');
            Http::json(BodyTheme::view((string)($_GET['theme'] ?? ''), (string)($_GET['range'] ?? 'monat'), !empty($_GET['end']) ? validDay($_GET['end']) : null));

        case 'nw_questions':
            $qf = array_intersect_key($_GET, array_flip(['subject', 'chapter', 'unit', 'rel', 'diff', 'type', 'hit', 'reported', 'marked']));
            Http::json(NwQuestions::view(array_map('strval', $qf)));

        case 'nw_q_session':
            $b = $post();
            Http::json(NwQuestions::session((string)($b['mode'] ?? 'ueben'), array_map('strval', array_intersect_key((array)($b['filter'] ?? []), array_flip(['subject', 'chapter', 'unit', 'rel', 'diff', 'type', 'hit', 'marked']))), (int)($b['n'] ?? 10)));

        case 'nw_q_mark':
            $b = $post();
            Http::json(NwQuestions::mark((int)($b['id'] ?? 0), !empty($b['on'])));

        case 'zielbild':
            header('Cache-Control: private, no-store');
            Http::json(Zielbild::view());

        case 'zielbild_save':
            $b = $post();
            Zielbild::save($b);
            Http::json(Zielbild::view());

        case 'tt_assign':
            $b = $post();
            Http::json(TrainToday::assign(validDay($b['day'] ?? today()), (string)($b['uid'] ?? ''), (int)($b['workout_id'] ?? -1)));

        case 'refresh':
            // „Jetzt aktualisieren“ / nach unten ziehen – höchstens alle 60 Sekunden
            $post();
            $last = Settings::get('manual_refresh_at');
            $msg = [];
            if ($last && strtotime((string)$last) > time() - 60) {
                $msg[] = 'Gerade erst aktualisiert';
            } else {
                Settings::set('manual_refresh_at', now()->format('Y-m-d H:i:s'));
                if (GoogleAuth::configured() && GoogleAuth::isConnected()) {
                    $r = GoogleHealth::syncFast(20);
                    $msg[] = $r['reauth'] ? 'Fitbit: neu verbinden' : ($r['ok'] ? 'Fitbit aktuell' : 'Fitbit: ' . $r['message']);
                }
                $ls = Settings::get('lyfta_last_sync');
                if (Lyfta::configured() && (!$ls || strtotime((string)$ls) < time() - 300)) {
                    try {
                        $r = Lyfta::sync(!$ls);
                        $msg[] = 'Lyfta: ' . $r['message'];
                    } catch (Throwable $e) {
                        $msg[] = 'Lyfta: ' . $e->getMessage();
                    }
                }
                if (Decision::get(today()) === null && (int)now()->format('G') >= 4 && (Aggregator::dayValues(today())['sleep_min'] ?? 0) > 0) {
                    Decision::make(today());
                    $msg[] = 'Plan erstellt';
                }
                Habits::autoComplete(today());
            }
            Http::json(todayPayload(today()) + ['message' => implode(' · ', $msg) ?: 'Aktuell']);

        case 'decide':
            $b = $post();
            $day = validDay($b['day'] ?? today());
            $existing = Decision::get($day);
            $max = (int)cfg('max_regenerations_per_day', 3);
            if ($existing && $existing['revisions'] >= $max) {
                Http::error("Heute schon {$max}× neu geplant – Limit erreicht (spart KI-Anfragen).", 429);
            }
            Decision::make($day, true, trim((string)($b['note'] ?? '')));
            Http::json(todayPayload($day));

        case 'day_detail':
            $dd = validDay($_GET['day'] ?? today());
            $out = Analysis::dayDetail($dd);
            $out['study_min'] = null; // kommt mit dem neuen Lernbereich zurück
            $out['nutrition'] = Nutrition::available() ? array_intersect_key(Nutrition::day($dd), array_flip(['kcal', 'protein', 'targets', 'entries'])) : null;
            Http::json($out);

        // ------------------------------------------------------------ Statistik
        case 'stats':
            if (isset($_GET['start'])) {
                $start = validDay($_GET['start']);
                $end = validDay($_GET['end'] ?? today());
                if ($end < $start) [$start, $end] = [$end, $start];
                $range = (int)(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
                if ($range > 731) Http::error('Höchstens 2 Jahre auf einmal');
            } else {
                $range = max(1, min(731, (int)($_GET['range'] ?? 30)));
                $end = validDay($_GET['end'] ?? today());
            }
            Http::json(statsPayload($end, $range));

        // ------------------------------------------------------------ Training (alle Quellen)
        case 'trainings':
            Http::json(Analysis::overview(max(7, min(365, (int)($_GET['days'] ?? 28)))));

        case 'workout':
            $w = Analysis::workoutDetail((int)($_GET['id'] ?? 0));
            if (!$w) Http::error('Training nicht gefunden', 404);
            Http::json($w);

        case 'workout_rpe':
            $b = $post();
            $rpe = isset($b['rpe']) && $b['rpe'] !== null && $b['rpe'] !== '' ? (int)$b['rpe'] : null;
            Http::json(['rating' => Rating::setRpe((int)($b['id'] ?? 0), $rpe, (string)($b['note'] ?? ''))]);

        case 'run_zones':
            Http::json(Analysis::runZones());

        case 'exercise_progress':
            Http::json(Lyfta::exerciseProgress((int)($_GET['id'] ?? 0)));

        case 'exercise_pref':
            $b = $post();
            Lyfta::setPreference((int)($b['id'] ?? 0), (int)($b['preference'] ?? 0));
            Http::json(['ok' => true]);

        case 'lyfta_sync':
            $post();
            if (!Lyfta::configured()) Http::error('Kein Lyfta-API-Schlüssel in config.php (docs/LYFTA.md)');
            Http::json(Lyfta::sync(!empty(Http::body()['full'])));

        case 'lyfta_push':
            $b = $post();
            if (!Lyfta::configured()) Http::error('Kein Lyfta-API-Schlüssel in config.php (docs/LYFTA.md)');
            Http::json(Lyfta::pushPlan(validDay($b['day'] ?? today())));

        // ------------------------------------------------------------ Training-Tab (Update 5)
        case 'training_hub':
            $view = (string)($_GET['view'] ?? 'today');
            if ($view === 'week') {
                $monday = (new DateTimeImmutable(validDay($_GET['monday'] ?? today())))->modify('monday this week')->format('Y-m-d');
                Http::json(TrainingHub::week($monday));
            }
            if ($view === 'plan') Http::json(TrainingHub::plan());
            if ($view === 'exercises') Http::json(TrainingHub::exercises());
            Http::json(TrainingHub::today());

        case 'train_targets':
            Http::json(['targets' => TrainingHub::setTargets($post())]);

        case 'templates_refresh':
            $b = $post();
            $h = Templates::fromHistory();
            $l = !empty($b['lyfta']) ? Templates::fetchLyfta() : null;
            Http::json(['history' => $h['count'], 'lyfta' => $l, 'templates' => Templates::all()]);

        case 'templates_csv':
            $b = $post();
            $text = (string)($b['text'] ?? '');
            if (strlen($text) > 3_000_000) Http::error('Datei zu groß (max. 3 MB)');
            Http::json(Templates::importCsv($text) + ['templates' => Templates::all()]);

        case 'template_schedule':
            $b = $post();
            Http::json(Templates::schedule((int)($b['id'] ?? 0), validDay($b['day'] ?? today()), !empty($b['extra'])));

        case 'template_delete':
            Templates::delete((int)($post()['id'] ?? 0));
            Http::json(['templates' => Templates::all()]);

        // ------------------------------------------------------------ Ernährung
        case 'nutrition':
            Http::json(Nutrition::day(validDay($_GET['day'] ?? today())) + ['history' => Nutrition::history(14)]);

        case 'nutrition_add':
            Http::json(Nutrition::add($post()));

        case 'nutrition_delete':
            Http::json(Nutrition::delete((int)($post()['id'] ?? 0)));

        case 'nutrition_targets':
            Http::json(['targets' => Nutrition::setTargets($post())]);

        case 'nutrition_photo':
            $b = $post();
            Http::json(Nutrition::estimatePhoto((string)($b['mime'] ?? ''), (string)($b['data'] ?? ''), (string)($b['hint'] ?? '')));

        // ------------------------------------------------------------ Kalender & Fußball
        case 'calendar_week':
            $monday = (new DateTimeImmutable(validDay($_GET['day'] ?? today())))->modify('monday this week')->format('Y-m-d');
            Http::json(Calendar::week($monday));

        case 'calendar_range':
            $from = validDay($_GET['from'] ?? today());
            $to = validDay($_GET['to'] ?? $from);
            if ($to < $from) [$from, $to] = [$to, $from];
            if ((new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days > 400) Http::error('Zeitraum zu groß');
            Http::json(Calendar::range($from, $to) + ($_GET['pending'] ?? '' ? ['pending' => Coach::pendingChanges()] : []));

        case 'event_move':
            $b = $post();
            $ok = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', (string)$v) === 1;
            if (!$ok($b['start'] ?? '') || !$ok($b['end'] ?? '') || !$ok($b['occ_start'] ?? '')) Http::error('Zeit fehlt');
            Http::json(Calendar::move((int)($b['id'] ?? 0), str_replace('T', ' ', (string)$b['occ_start']), str_replace('T', ' ', (string)$b['start']),
                str_replace('T', ' ', (string)$b['end']), ($b['scope'] ?? 'one') === 'all' ? 'all' : 'one') + ['pending' => Coach::pendingChanges()]);

        case 'ical_feed':
            // Abo für Apple Kalender ein/aus; neuer Schlüssel = alter Link ungültig
            if ($method === 'POST') {
                $b = Http::body();
                Settings::set('ical_feed_key', !empty($b['on']) ? bin2hex(random_bytes(24)) : '');
            }
            $k = (string)Settings::get('ical_feed_key', '');
            $base = rtrim((string)cfg('base_url'), '/');
            Http::json(['on' => $k !== '', 'url' => $k !== '' ? preg_replace('#^https?://#', 'webcal://', $base) . '/kalender.ics.php?k=' . $k : null,
                'import_urls' => count(Settings::calendarUrls())]);

        // ------------------------------------------------------------ Regelwerk (Update 10)
        case 'schedule':
            $from = today();
            $to = (new DateTimeImmutable($from))->modify('+6 days')->format('Y-m-d');
            Http::json(['log' => Scheduler::recent(), 'conflicts' => Scheduler::openConflicts($from, $to), 'backlog' => TmsPlan::backlog(),
                'priorities' => Priority::order(), 'groups' => Priority::GROUPS]);

        case 'schedule_decide':
            $b = $post();
            Http::json(['entry' => Scheduler::decide((int)($b['id'] ?? 0), (string)($b['decision'] ?? '')), 'conflicts' => Scheduler::openConflicts(today(), (new DateTimeImmutable())->modify('+6 days')->format('Y-m-d'))]);

        case 'schedule_run':
            $post();
            $ch = Scheduler::resolveRange(today(), (new DateTimeImmutable())->modify('+6 days')->format('Y-m-d'), 'Von dir angestoßen');
            Http::json(['changes' => $ch, 'log' => Scheduler::recent(), 'conflicts' => Scheduler::openConflicts(today(), (new DateTimeImmutable())->modify('+6 days')->format('Y-m-d'))]);

        case 'backlog_place':
            // Rückstand selbst auf einen Tag/eine Uhrzeit legen (das Regelwerk prüft danach den Tag)
            $b = $post();
            $day = validDay($b['day'] ?? '');
            $t = (string)($b['time'] ?? '');
            if (!preg_match('/^\d{2}:\d{2}$/', $t)) Http::error('Uhrzeit bitte als HH:MM');
            $s = TmsPlan::session((int)($b['id'] ?? 0));
            $bad = Scheduler::wouldBlock($day, $t, (int)$s['minutes'], 'lernen', ['tms-' . (int)$s['id']]);
            if ($bad) Http::error('Da ist schon etwas: ' . implode(', ', array_slice($bad, 0, 2)));
            TmsPlan::fromBacklog((int)$s['id'], $day, $t);
            Db::run("UPDATE d3_schedule_log SET status = 'ok' WHERE uid = ? AND action = 'rueckstand' AND status = 'neu'", ['tms-' . (int)$s['id']]);
            Scheduler::resolveDay($day, 'Rückstand eingeplant');
            Http::json(['ok' => true, 'backlog' => TmsPlan::backlog(), 'kb' => Knowledge::age()]);

        case 'event_save':
            $b = $post();
            Http::json(['event' => Calendar::save($b), 'pending' => Coach::pendingChanges()]);

        case 'event_delete':
            $b = $post();
            Calendar::delete((int)($b['id'] ?? 0), isset($b['only_day']) && $b['only_day'] ? validDay($b['only_day']) : null);
            Http::json(['ok' => true, 'pending' => Coach::pendingChanges()]);

        // ------------------------------------------------------------ Kalender (Update 12): Erledigt, KI-Rückfall der Schnelleingabe, Gedanken
        case 'event_done':
            $b = $post();
            Http::json(Calendar::setDone((int)($b['id'] ?? 0), validDay($b['day'] ?? ''), !empty($b['done'])));

        case 'event_parse':
            // Nur wenn der Parser im Browser den Satz nicht versteht. An die KI geht nur der Satz selbst – keine Gesundheitsdaten.
            $b = $post();
            $text = trim(mb_substr((string)($b['text'] ?? ''), 0, 300));
            if ($text === '') Http::error('Bitte einen Satz eingeben');
            if (!Ai::available()) Http::error('Die KI ist gerade nicht verfügbar. Bitte Tag und Uhrzeit im Satz nennen, z. B. „Zahnarzt Dienstag 16 Uhr“.');
            Http::json(['event' => parseEventAi($text)]);

        case 'cal_inbox':
            // "Gedanken ausleeren": Einträge ohne Termin (nur Text, max. 100)
            if ($method === 'POST') {
                $b = $post();
                $items = [];
                foreach (array_slice((array)($b['items'] ?? []), 0, 100) as $it) {
                    $t = trim(mb_substr((string)($it['text'] ?? ''), 0, 200));
                    if ($t === '') continue;
                    $bucket = in_array($it['bucket'] ?? '', ['woche', 'spaeter'], true) ? $it['bucket'] : 'spaeter';
                    $items[] = ['id' => preg_match('/^[a-z0-9]{6,16}$/', (string)($it['id'] ?? '')) ? $it['id'] : bin2hex(random_bytes(5)), 'text' => $t, 'bucket' => $bucket];
                }
                Settings::set('cal_inbox', $items);
            }
            Http::json(['items' => (array)Settings::get('cal_inbox', [])]);

        case 'calendar_sync':
            $post();
            Http::json(Ics::syncAll());

        case 'football':
            if ($method === 'POST') {
                $b = Http::body();
                if (!empty($b['skip'])) {
                    Settings::set('football_skipped', true);
                    Http::json(['football' => null]);
                }
                if (!empty($b['later'])) {
                    // Update 14: „Später“ – Frage 7 Tage nicht mehr zeigen
                    Settings::set('football_later', now()->modify('+7 days')->format('Y-m-d'));
                    Http::json(['football' => null]);
                }
                Http::json(['football' => Calendar::saveFootball($b)]);
            }
            Http::json(['football' => Calendar::football(), 'seasons' => Calendar::SEASONS, 'weekdays' => Calendar::WEEKDAYS]);

        // ------------------------------------------------------------ Coach
        case 'coach':
            $msgs = Coach::messages();
            Http::json(['messages' => $msgs ?: [['id' => 0, 'role' => 'assistant', 'content' => Coach::greeting(), 'at' => null, 'events' => [], 'changes' => []]],
                'pending' => Coach::pendingChanges(), 'ai' => Ai::available(), 'ai_reason' => Ai::unavailableReason()]);

        case 'coach_send':
            $b = $post();
            Http::json(['messages' => Coach::send((string)($b['message'] ?? '')), 'pending' => Coach::pendingChanges()]);

        case 'coach_reset':
            $post();
            Coach::reset();
            Http::json(['ok' => true]);

        case 'plan_change':
            $b = $post();
            Http::json(['change' => Coach::decide((int)($b['id'] ?? 0), !empty($b['accept'])), 'pending' => Coach::pendingChanges()]);

        case 'plan_undo':
            $b = $post();
            Http::json(['change' => PlanOps::undo((string)($b['batch'] ?? '')), 'pending' => Coach::pendingChanges()]);

        case 'plan_ops':
            // Direkte Änderungen aus der App (Übung tauschen, verschieben, …) – sofort übernommen, mit Rückgängig
            $b = $post();
            Http::json(['change' => PlanOps::run((array)($b['ops'] ?? []), 'user', mb_substr((string)($b['reason'] ?? ''), 0, 200)), 'sessions' => Plan::forDay(validDay($b['day'] ?? today()))]);

        case 'plan_day':
            Http::json(['day' => validDay($_GET['day'] ?? today()), 'sessions' => Plan::forDay(validDay($_GET['day'] ?? today()))]);

        case 'plan_alternatives':
            $day = validDay($_GET['day'] ?? today());
            $s = Plan::sessions($day)[max(0, (int)($_GET['session'] ?? 1) - 1)] ?? null;
            if (!$s) Http::error('Einheit nicht gefunden');
            Http::json(['options' => Exercises::alternatives((string)($_GET['exercise'] ?? ''), array_column($s['plan']['session'], 'name'), 3)]);

        case 'plan_log':
            Http::json(['changes' => PlanOps::recent(30)]);

        case 'exercise_choice':
            $b = $post();
            Exercises::setPreference(mb_substr(trim((string)($b['name'] ?? '')), 0, 160), (int)($b['pref'] ?? 0));
            Http::json(['prefs' => Exercises::prefs()]);

        case 'athlete':
            if ($method === 'POST') {
                $b = Http::body();
                $a = (array)Settings::get('athlete', []);
                if (isset($b['equipment'])) $a['equipment'] = array_values(array_intersect(array_keys(Exercises::EQUIPMENT), (array)$b['equipment']));
                if (isset($b['locations'])) $a['locations'] = mb_substr(trim((string)$b['locations']), 0, 200);
                if (isset($b['injuries'])) $a['injuries'] = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 160), (array)$b['injuries'])));
                if (isset($b['facts'])) $a['facts'] = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 160), (array)$b['facts'])));
                Settings::set('athlete', $a);
                CoachContext::invalidate();
            }
            Http::json(['athlete' => (array)Settings::get('athlete', []) + ['equipment' => [], 'locations' => '', 'injuries' => [], 'facts' => []],
                'equipment_options' => Exercises::EQUIPMENT, 'prefs' => Exercises::prefs()]);

        // ------------------------------------------------------------ Sicherung & Selbsttest
        case 'backups':
            Http::json(['backups' => Backup::list(), 'schema_version' => (int)Settings::get('schema_version', 0)]);

        case 'backup_create':
            $post();
            $name = Backup::create('manuell');
            Http::json(['name' => $name, 'backups' => Backup::list()]);

        case 'backup_download':
            $path = Backup::path((string)($_GET['name'] ?? ''));
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . basename($path) . '"');
            header('Content-Length: ' . filesize($path));
            header('Cache-Control: no-store');
            readfile($path);
            exit;

        case 'selftest':
            $post();
            @set_time_limit(120);
            Http::json(SelfTest::run());

        // ------------------------------------------------------------ Yoga
        case 'yoga':
            $focus = isset($_GET['focus']) && isset(Yoga::FOCUS[$_GET['focus']]) ? (string)$_GET['focus'] : null;
            $min = isset($_GET['minutes']) ? max(5, min(60, (int)$_GET['minutes'])) : null;
            Http::json(['plan' => Yoga::today($focus, $min), 'stats' => Yoga::stats(), 'tests' => Yoga::tests(),
                'focus_options' => array_map(fn($f) => $f[0], Yoga::FOCUS), 'program' => Yoga::program(), 'programs' => Yoga::programs()]);

        case 'yoga_library':
            Http::json(Yoga::library());

        case 'yoga_program':
            $b = $post();
            Http::json(['program' => Yoga::setProgram(isset($b['key']) ? (string)$b['key'] : null), 'programs' => Yoga::programs()]);

        case 'yoga_poses':
            header('Cache-Control: private, max-age=86400');
            Http::json(['poses' => YogaPoses::all(), 'targets' => YogaPoses::TARGETS]);

        case 'yoga_finish':
            $b = $post();
            Http::json(Yoga::finish((array)($b['plan'] ?? []), (array)($b['done'] ?? []), (string)($b['started_at'] ?? ''), (int)($b['actual_sec'] ?? 0)));

        case 'yoga_session':
            $s = Yoga::session((int)($_GET['id'] ?? 0));
            if (!$s) Http::error('Nicht gefunden', 404);
            Http::json($s);

        case 'mobility_test':
            $b = $post();
            if (!empty($b['delete'])) {
                Yoga::deleteTest((int)$b['delete']);
            } else {
                Yoga::saveTest((string)($b['key'] ?? ''), (float)str_replace(',', '.', (string)($b['value'] ?? '0')), validDay($b['day'] ?? today()), (string)($b['note'] ?? ''));
            }
            Http::json(['tests' => Yoga::tests()]);

        // ------------------------------------------------------------ Gewohnheiten
        case 'habits':
            Http::json(['habits' => Habits::all(true), 'parts' => Habits::PARTS, 'auto' => array_map(fn($a) => ['label' => $a[0], 'default' => $a[1], 'unit' => $a[2]], Habits::AUTO),
                'colors' => Habits::COLORS, 'reports' => Habits::reports(), 'push' => pushInfo()]);

        case 'habit_save':
            Http::json(['habit' => Habits::save($post())]);

        case 'habit_archive':
            $b = $post();
            Habits::archive((int)($b['id'] ?? 0), !empty($b['archived']));
            Http::json(['ok' => true]);

        case 'habit_delete':
            $b = $post();
            Habits::delete((int)($b['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'habit_reorder':
            $b = $post();
            Habits::reorder((array)($b['ids'] ?? []));
            Http::json(['ok' => true]);

        case 'habit_log':
            $b = $post();
            $day = validDay($b['day'] ?? today());
            $value = isset($b['value']) && $b['value'] !== null && $b['value'] !== '' ? (float)str_replace(',', '.', (string)$b['value']) : null;
            Http::json(Habits::log((int)($b['id'] ?? 0), $day, $value, isset($b['done']) ? (bool)$b['done'] : null));

        case 'habit_detail':
            Http::json(Habits::detail((int)($_GET['id'] ?? 0)));

        case 'habit_report':
            $month = (string)($_GET['month'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}$/', $month)) Http::error('Monat fehlt');
            if ($method === 'POST') {
                $r = Habits::createReport($month, true);
                if (!$r) Http::error('Keine Gewohnheiten in diesem Monat');
                Http::json($r);
            }
            $r = Habits::report($month) ?? ['month' => $month, 'label' => Habits::monthLabel($month), 'stats' => Habits::monthStats($month), 'summary' => null, 'preview' => true];
            Http::json($r);

        // ------------------------------------------------------------ Mitteilungen & Push
        case 'notifications':
            if ($method === 'POST') {
                $b = Http::body();
                Notify::markRead(isset($b['id']) ? (int)$b['id'] : null);
            }
            Http::json(['items' => Notify::list(), 'unread' => Notify::unread()]);

        case 'push_subscribe':
            $b = $post();
            WebPush::subscribe((array)($b['subscription'] ?? []));
            Http::json(['ok' => true, 'push' => pushInfo()]);

        case 'push_unsubscribe':
            $b = $post();
            WebPush::unsubscribe((string)($b['endpoint'] ?? ''));
            Http::json(['ok' => true, 'push' => pushInfo()]);

        case 'push_test':
            $post();
            $n = WebPush::sendAll('dirks3n', 'Mitteilungen funktionieren.', '#/heute', 'test');
            Http::json(['ok' => $n > 0, 'message' => $n > 0 ? "An $n Gerät(e) gesendet" : 'Kein Gerät erreicht – Mitteilungen im Profil aktivieren']);

        // ------------------------------------------------------------ Lern-Import aus dem Claude-Chat (Update 13, B6)
        case 'lern_auftrag':
            Http::json(['text' => LernImport::auftrag((int)($_GET['unit'] ?? 0))]);

        case 'lern_import_check':   // prüft eine oder mehrere Dateien, speichert nichts
            $b = $post();
            $files = isset($b['files']) && is_array($b['files']) ? array_slice($b['files'], 0, 40) : [['text' => (string)($b['text'] ?? ''), 'name' => (string)($b['name'] ?? 'eingefügt')]];
            Http::json(['results' => array_map(function ($f) { $r = LernImport::check((string)($f['text'] ?? ''), mb_substr((string)($f['name'] ?? ''), 0, 160)); unset($r['data']); return $r; }, $files)]);

        case 'lern_import_apply':
            $b = $post();
            Http::json(LernImport::apply((string)($b['text'] ?? ''), (string)($b['mode'] ?? 'neu'), mb_substr((string)($b['name'] ?? ''), 0, 160)));

        case 'lern_import_undo':
            $b = $post();
            Http::json(LernImport::undo((int)($b['id'] ?? 0)));

        case 'lern_import_overview':
            Http::json(LernImport::overview((string)($_GET['filter'] ?? '')) + ['log' => LernImport::log(30)]);

        case 'lern_report':
            $b = $post();
            LernImport::report((string)($b['kind'] ?? 'c'), (int)($b['id'] ?? 0), (string)($b['reason'] ?? ''), mb_substr(trim((string)($b['note'] ?? '')), 0, 300));
            Http::json(['ok' => true]);

        case 'lern_report_export':
            Http::json(['text' => LernImport::reportExport()]);

        case 'lern_phases':
            Http::json(NwPlan::phases());

        // ------------------------------------------------------------ Update 17 Lernphase: Planwechsel ab 4.1., Machbarkeit, Wochenübersicht, Probetests
        case 'lern_switch_status':
            Http::json(LernPhase::status());

        case 'lern_switch_preview':   // rechnet den Wechsel in einer Transaktion und rollt sie zurück – ändert nichts
            Http::json(LernPhase::preview());

        case 'lern_switch_apply':
            $b = $post();
            Http::json(LernPhase::apply(!empty($b['confirm'])));

        case 'lern_switch_rollback':
            $b = $post();
            if (empty($b['confirm'])) Http::json(['error' => 'Bitte bestätigen.'], 400);
            Http::json(LernPhase::rollback());

        case 'lern_switch_confirm':
            $b = $post();
            if (empty($b['confirm'])) Http::json(['error' => 'Bitte bestätigen.'], 400);
            Http::json(LernPhase::confirm());

        case 'lern_plan17':
            Http::json(LernPhase::plan17());

        case 'lern_probe_list':
            Http::json(Probetest::overview());

        case 'lern_probe_start':
            $b = $post();
            Http::json(Probetest::start((int)($b['session_id'] ?? 0)));

        case 'lern_probe_get':
            Http::json(Probetest::get((int)($_GET['id'] ?? 0)));

        case 'lern_probe_answer':
            $b = $post();
            Http::json(Probetest::answer((int)($b['id'] ?? 0), (string)($b['key'] ?? ''), $b));

        case 'lern_probe_finish':
            $b = $post();
            Http::json(Probetest::finish((int)($b['id'] ?? 0), isset($b['used_min']) ? (int)$b['used_min'] : null));

        case 'lern_home':
            Http::json(Lern::home());

        case 'lern_deck':
            Http::json(Lern::deck((string)($_GET['mode'] ?? 'flip'), ['subject_id' => (int)($_GET['subject'] ?? 0), 'unit_id' => (int)($_GET['unit'] ?? 0), 'relevance' => (int)($_GET['rel'] ?? 0),
                'only_due' => !empty($_GET['due']), 'n' => (int)($_GET['n'] ?? 0)]) + ['subjects' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name']], NwPlan::subjects())]);

        case 'lern_check_start':
            $b = $post();
            Http::json(Lern::startCheck((int)($b['unit'] ?? 0)));

        case 'lern_stats':
            Http::json(Lern::stats());

        case 'lern_unit':
            $uid = (int)($_GET['id'] ?? 0);
            Http::json(NwCards::unitDetail($uid) + ['import' => LernImport::unitStatus($uid), 'auftrag' => LernImport::auftrag($uid), 'stage' => Lern::refreshStages()[$uid] ?? '']);

        // ------------------------------------------------------------ Garmin (Update 13, A0): Schlüssel nur verschlüsselt, nie im Klartext zurück
        // ---------------------------------------------------------------- Update 13: Körper (Kennzahlen, Import, Kurzbefehl, KI-Freigabe)
        case 'body':
            header('Cache-Control: private, no-store');
            Http::json(Body::overview(isset($_GET['day']) && $_GET['day'] !== '' ? validDay($_GET['day']) : null));

        // ---------------------------------------------------------------- Update 14: Datenkatalog und Explorer (Gesundheitsdaten: nie zwischenspeichern)
        // ------------------------------------------------------------ Update 14: Explorer (nur nach Anmeldung, nie zwischengespeichert)
        case 'explore':
            header('Cache-Control: private, no-store');
            Http::json(Explore::overview(!empty($_GET['day']) ? validDay($_GET['day']) : null));

        case 'explore_metric':
            header('Cache-Control: private, no-store');
            $key = (string)($_GET['key'] ?? '');
            if (!Metrics::get($key)) Http::error('Unbekannte Datenart', 404);
            Http::json(Explore::metric($key, (string)($_GET['range'] ?? 'monat'), !empty($_GET['end']) ? validDay($_GET['end']) : null, isset($_GET['cmp']) && Metrics::get((string)$_GET['cmp']) ? (string)$_GET['cmp'] : null));

        case 'explore_day':
            header('Cache-Control: private, no-store');
            Http::json(Explore::day(validDay($_GET['day'] ?? today())));

        case 'explore_raw':
            header('Cache-Control: private, no-store');
            $dt = isset($_GET['typ']) && isset(Garmin::CATEGORIES[(string)$_GET['typ']]) ? (string)$_GET['typ'] : null;
            Http::json(Explore::raw(validDay($_GET['day'] ?? today()), $dt));

        case 'explore_csv':
            header('Cache-Control: private, no-store');
            $key = (string)($_GET['key'] ?? '');
            if (!Metrics::get($key)) Http::error('Unbekannte Datenart', 404);
            Http::json(Explore::csv($key, (string)($_GET['range'] ?? 'monat'), !empty($_GET['end']) ? validDay($_GET['end']) : null, isset($_GET['cmp']) && Metrics::get((string)$_GET['cmp']) ? (string)$_GET['cmp'] : null));

        case 'explore_patterns':
            header('Cache-Control: private, no-store');
            Http::json(['patterns' => Links::patterns(today()), 'load' => Links::loadControl(today())]);

        case 'explore_prefs':
            header('Cache-Control: private, no-store');
            Http::json(Explore::prefs($_SERVER['REQUEST_METHOD'] === 'POST' ? $post() : null));

        case 'insight_dismiss':
            $b = $post();
            Insights::dismiss((int)($b['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'workout_extra':
            header('Cache-Control: private, no-store');
            $x = Explore::workoutExtra((int)($_GET['id'] ?? 0));
            if (!$x) Http::error('Training nicht gefunden', 404);
            Http::json($x);

        case 'catalog':
            header('Cache-Control: private, no-store');
            Http::json(Catalog::build());

        case 'body_ai':
            header('Cache-Control: private, no-store');
            if ($method === 'POST') { $b = $post(); Settings::set('ai_health_ok', !empty($b['allowed'])); }
            Http::json(['allowed' => Body::aiAllowed(), 'preview' => Body::aiPayload()]);

        case 'garmin_sync':
            $post();
            @set_time_limit(90);
            Http::json(GarminSync::run(60) + ['light' => GarminSync::light()]);

        case 'health_import':
            $b = $post();
            $out = []; $errs = [];
            foreach (array_slice((array)($b['files'] ?? []), 0, 20) as $f) {
                $name = mb_substr((string)($f['name'] ?? 'datei'), 0, 120);
                try {
                    $bin = isset($f['b64']) ? base64_decode((string)$f['b64'], true) : (string)($f['text'] ?? '');
                    if ($bin === false || $bin === '') throw new InvalidArgumentException("$name: leer oder nicht lesbar.");
                    // Update 13: nur FIT und CSV/Text, höchstens 15 MB je Datei
                    if (strlen($bin) > HealthImport::MAX_BYTES) throw new InvalidArgumentException("$name: zu groß (höchstens 15 MB).");
                    $isFit = substr($bin, 8, 4) === '.FIT' || preg_match('/\.fit$/i', $name);   // falsche .fit-Datei: FitParser meldet es verständlich
                    if (!$isFit && !preg_match('/\.(csv|txt)$/i', $name)) throw new InvalidArgumentException("$name: nur .fit- oder .csv-Dateien.");
                    if (!$isFit && preg_match('/[\x00-\x08\x0E-\x1F]/', substr($bin, 0, 4096)) && !preg_match('/^\xEF\xBB\xBF|^\xFF\xFE|^\xFE\xFF/', $bin)) throw new InvalidArgumentException("$name: keine Textdatei.");
                    $out[] = $isFit ? HealthImport::importFit($bin, $name) : HealthImport::importCsv($bin, $name);
                } catch (InvalidArgumentException $e) { $errs[] = $e->getMessage(); }
            }
            Http::json(['results' => $out, 'errors' => $errs]);

        case 'ingest_token':
            header('Cache-Control: private, no-store');
            if ($method === 'POST') {
                $b = $post();
                if (!empty($b['delete'])) { HealthImport::deleteIngestToken(); Http::json(HealthImport::ingestTokenStatus()); }
                Http::json(HealthImport::newIngestToken() + HealthImport::ingestTokenStatus());   // Token wird nur dieses eine Mal gezeigt
            }
            Http::json(HealthImport::ingestTokenStatus());

        case 'garmin_status':
            Http::json(Garmin::status() + ['light' => GarminSync::light()]);

        case 'garmin_key':
            $b = $post();
            if (!empty($b['delete'])) { Garmin::deleteKey(); Http::json(Garmin::status()); }
            $saved = Garmin::saveKey(isset($b['key']) ? (string)$b['key'] : null, isset($b['expires']) ? (string)$b['expires'] : null);
            Http::json(Garmin::status() + ['cleaned' => $saved['cleaned'] ?? []]);

        case 'garmin_cfg':
            Garmin::saveConfig($post());
            Http::json(Garmin::status());

        case 'garmin_spec':
            $b = $post();
            $txt = (string)($b['spec'] ?? '');
            if (strlen($txt) > 3 * 1024 * 1024) Http::error('Die Datei ist zu groß (höchstens 3 MB).', 413);
            Http::json(['import' => Garmin::importSpec($txt, (string)($b['name'] ?? 'openapi.json'))] + Garmin::status());

        // ------------------------------------------------------------ Update 15: Vollständigkeit, Lücken, neue Felder, Abweichungen, Diagnose
        case 'garmin_full':
            header('Cache-Control: private, no-store');
            Http::json(GarminStatus::overview());

        case 'garmin_repair':
            $b = $post();
            @set_time_limit(90);
            $q = GarminStatus::queueRepair(isset($b['days']) ? (array)$b['days'] : null);
            $r = GarminSync::run(50, null, 'luecken');
            Http::json(['queued' => count($q), 'run' => $r] + GarminStatus::overview());

        case 'garmin_run':
            $b = $post();
            @set_time_limit(90);
            $pass = (string)($b['pass'] ?? '');
            if ($pass !== '' && !isset(GarminSync::PASS_NAMES[$pass])) Http::error('Unbekannter Durchgang');
            $r = GarminSync::run(50, null, $pass !== '' ? $pass : null);
            Http::json(['run' => $r] + GarminStatus::overview());

        case 'garmin_field':
            $b = $post();
            $dt = (string)($b['dtype'] ?? ''); $path = (string)($b['path'] ?? '');
            if (($b['do'] ?? '') === 'ignore') GarminSync::ignoreField($dt, $path);
            else GarminSync::releaseField($dt, $path, (string)($b['name'] ?? ''), (string)($b['unit'] ?? ''));
            Http::json(GarminStatus::overview());

        case 'garmin_compare':
            header('Cache-Control: private, no-store');
            Http::json(GarminStatus::compareDay(validDay($_GET['day'] ?? today())));

        case 'garmin_report':
            $b = $post();
            Http::json(GarminStatus::report(validDay($b['day'] ?? ''), (string)($b['metric'] ?? ''), (string)($b['note'] ?? '')));

        // ------------------------------------------------------------ Update 15: Bereitschaft, Muster, Kraft, Läufe, Zonen, Strava
        case 'bereitschaft':
            header('Cache-Control: private, no-store');
            $day = validDay($_GET['day'] ?? today());
            $r = Bereitschaft::forDay($day);
            Http::json(['day' => $day, 'r' => $r, 'card' => Readiness::cardFrom($r), 'suggestion' => $day === today() ? Bereitschaft::suggestion($day, $r) : null,
                'drafts' => Bereitschaft::drafts($day), 'history' => Bereitschaft::history($day, (int)($_GET['days'] ?? 90)), 'weights' => Bereitschaft::weightsInfo(), 'check' => DayLog::get($day)]);

        case 'bereitschaft_weights':
            $b = $post();
            $op = (string)($b['op'] ?? '');
            if ($op === 'reset') Bereitschaft::reset();
            elseif ($op === 'learn') Http::json(['learn' => Bereitschaft::learn(today(), true), 'weights' => Bereitschaft::weightsInfo()]);
            else Http::error('Unbekannte Aktion', 400);
            Http::json(['weights' => Bereitschaft::weightsInfo()]);

        case 'vorschlag':
            $b = $post();
            Http::json(Bereitschaft::decide((int)($b['id'] ?? 0), !empty($b['accept'])));

        case 'muster':
            header('Cache-Control: private, no-store');
            $to = validDay($_GET['to'] ?? today());
            Http::json(['patterns' => Kern::patterns($to, max(60, min(365, (int)($_GET['days'] ?? 180)))), 'effects' => Kern::trainingEffects($to)]);

        case 'muster_hide':
            $b = $post();
            Http::json(Kern::hidePattern((string)($b['key'] ?? ''), ($b['hide'] ?? true) !== false));

        case 'kraft':
            header('Cache-Control: private, no-store');
            Http::json(Kraft::overview(validDay($_GET['to'] ?? today())));

        case 'kraft_map':
            $b = $post();
            if (($b['op'] ?? '') === 'reset') { Kraft::resetMapping((string)($b['name'] ?? '')); Http::json(['ok' => true]); }
            Http::json(Kraft::saveMapping((string)($b['name'] ?? ''), (array)($b['primary'] ?? []), (array)($b['secondary'] ?? []), (string)($b['movement'] ?? '')));

        case 'laeufe':
            header('Cache-Control: private, no-store');
            $days = max(28, min(730, (int)($_GET['days'] ?? 180)));
            $fp = isset($_GET['pace']) ? (float)$_GET['pace'] : null; $fh = isset($_GET['hr']) ? (int)$_GET['hr'] : null;
            if ($fp !== null && ($fp < 150 || $fp > 600)) Http::error('Tempo außerhalb 2:30 bis 10:00', 400);
            if ($fh !== null && ($fh < 90 || $fh > 210)) Http::error('Puls außerhalb 90 bis 210', 400);
            if ($fp) Settings::set('run_fix_pace_s', (int)$fp);
            if ($fh) Settings::set('run_fix_hr', $fh);
            Http::json(Laeufe::trends(validDay($_GET['to'] ?? today()), $days, $fp, $fh));

        case 'lauf':
            header('Cache-Control: private, no-store');
            $la = Laeufe::detail((int)($_GET['id'] ?? 0));
            $la['rtype'] = RunStats::typeOf($la, $la['zones_used']); $la['rtypes'] = RunStats::TYPES;
            Http::json($la);

        case 'zonen':
            header('Cache-Control: private, no-store');
            Http::json(Zonen::view() + ['usage' => Zonen::usage(today()), 'share28' => RunStats::zoneShare(today(), 28)]);

        case 'zonen_save':
            $b = $post();
            $op = (string)($b['op'] ?? '');
            Http::json(match ($op) {
                'accept' => Zonen::accept(isset($b['field']) ? (string)$b['field'] : null),
                'manual' => Zonen::setManual((array)($b['values'] ?? [])),
                'reset' => Zonen::reset(),
                'garmin' => Zonen::saveGarmin((array)($b['from'] ?? [])),
                'recalc' => (function () { Zonen::update(today()); return Zonen::view(); })(),
                default => Http::error('Unbekannte Aktion', 400),
            });

        case 'strava':
            header('Cache-Control: private, no-store');
            Http::json(Strava::status());

        case 'strava_save':
            $b = $post();
            $op = (string)($b['op'] ?? '');
            if ($op === 'app') Http::json(Strava::saveApp((string)($b['client_id'] ?? ''), (string)($b['client_secret'] ?? '')));
            if ($op === 'disconnect') { Strava::disconnect(); Http::json(Strava::status()); }
            if ($op === 'sync') { @set_time_limit(60); $r = Strava::sync(8); Http::json(['sync' => $r] + Strava::status()); }
            Http::error('Unbekannte Aktion', 400);

        case 'garmin_diagnosis':
            header('Cache-Control: private, no-store');
            Http::json(GarminStatus::diagnosisText());

        case 'garmin_test':
            $post();
            @set_time_limit(150);
            try { $r = Garmin::discover(30, 100); }
            catch (GarminAuthError $e) { Http::json(['fail' => $e->getMessage(), 'fail_info' => $e->info] + Garmin::status()); }
            catch (Throwable $e) { Http::json(['fail' => $e->getMessage(), 'fail_info' => ['title' => 'Test nicht möglich', 'text' => $e->getMessage(), 'action' => '']] + Garmin::status()); }
            Http::json(['run' => $r] + Garmin::status());

        // ------------------------------------------------------------ Tageswerte (Update 12): Wasser, Stimmung, Energie, Tageszeile
        case 'day_log':
            if ($method === 'POST') {
                $b = $post();
                Http::json(['log' => DayLog::save(validDay($b['day'] ?? today()), $b)]);
            }
            Http::json(['log' => DayLog::get(validDay($_GET['day'] ?? today()))]);

        case 'water_goal':
            $b = $post();
            Settings::set('water_goal_ml', max(500, min(6000, (int)($b['ml'] ?? DayLog::DEFAULT_GOAL_ML))));
            Http::json(['log' => DayLog::get(today())]);

        // ------------------------------------------------------------ Darstellung (Update 12): Theme, Farbstil, Animationen, Dichte, Startseiten-Karten
        case 'ui_prefs':
            if ($method === 'POST') {
                $post();
                Settings::set('ui_prefs', uiPrefs(Http::body(), (array)Settings::get('ui_prefs', [])));
            }
            Http::json(['ui' => Settings::get('ui_prefs', null)]);

        // ------------------------------------------------------------ Profil & Einstellungen
        case 'settings':
            if ($method === 'POST') {
                $b = Http::body();
                $profile = Settings::profile();
                foreach (Settings::DEFAULT_PROFILE as $k => $def) {
                    if (array_key_exists($k, (array)($b['profile'] ?? []))) {
                        $v = $b['profile'][$k];
                        $profile[$k] = is_numeric($def) || in_array($k, ['birth_year', 'height_cm'], true)
                            ? ($v === '' || $v === null ? null : (float)$v)
                            : mb_substr(trim((string)$v), 0, 500);
                    }
                }
                Settings::set('profile', $profile);
                if (isset($b['calendar_urls'])) {
                    $urls = [];
                    foreach ((array)$b['calendar_urls'] as $u) {
                        $u = trim((string)$u);
                        if ($u !== '' && preg_match('#^(https|webcals?)://#i', $u)) {
                            $urls[] = mb_substr($u, 0, 1000);
                        }
                    }
                    Settings::set('calendar_urls', array_slice($urls, 0, 5));
                }
            }
            Http::json([
                'profile' => Settings::profile(),
                'calendar_urls' => Settings::calendarUrls(),
                'ingest_url' => rtrim((string)cfg('base_url'), '/') . '/ingest.php',
                'ingest_token' => (string)cfg('ingest_token'),
                'ai' => Ai::info(),
                'google' => googleInfo(),
                'goals' => Goals::active(),
                'football' => Calendar::football(),
                'lyfta' => ['configured' => Lyfta::configured(), 'last_sync' => Settings::get('lyfta_last_sync'),
                    'workouts' => (int)Db::value('SELECT COUNT(*) FROM d3_lyfta_workouts'), 'exercises' => (int)Db::value('SELECT COUNT(*) FROM d3_lyfta_exercises WHERE performed = 1')],
                'push' => pushInfo(),
                'cron' => ['last_run' => Settings::get('cron_last_run'), 'webhook_last' => Settings::get('google_webhook_last'), 'webhook' => (string)cfg('google_webhook_secret', '') !== ''],
                'server' => [
                    'php' => PHP_VERSION,
                    'max_execution_time' => (int)ini_get('max_execution_time'),
                    'memory_limit' => (string)ini_get('memory_limit'),
                    'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
                    'post_max_size' => (string)ini_get('post_max_size'),
                    'https' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                ],
            ]);

        case 'google_sync':
            $post();
            if (!GoogleAuth::configured() || !GoogleAuth::isConnected()) Http::error('Fitbit ist nicht verbunden', 400);
            $r = GoogleHealth::sync(25);
            if (!$r['reauth'] && Decision::get(today()) === null && (int)now()->format('G') >= 4
                && (Aggregator::dayValues(today())['sleep_min'] ?? 0) > 0) {
                Decision::make(today());
                $r['message'] .= ' · Trainingsentscheidung erstellt';
            }
            Http::json($r + ['google' => GoogleHealth::statusInfo()]);

        case 'google_disconnect':
            $post();
            if (GoogleAuth::configured()) GoogleAuth::disconnect();
            Http::json(['ok' => true, 'google' => GoogleHealth::statusInfo()]);

        case 'ai_test':
            $post();
            Http::json(Ai::test() + ['ai' => Ai::info()]);

        case 'ai_photo_consent':
            $b = $post();
            Ai::setPhotoConsent((string)($b['purpose'] ?? ''), !empty($b['allowed']));
            Http::json(['ai' => Ai::info()]);

        // ------------------------------------------------------------ Ziele (Ziel-Chat)
        case 'goals':
            $msgs = Goals::messages();
            Http::json(['goals' => Goals::active(), 'constraints' => Goals::constraints(), 'categories' => Goals::CATEGORIES,
                'messages' => $msgs ?: [['id' => 0, 'role' => 'assistant', 'content' => Goals::greeting(), 'proposal' => null, 'at' => null]],
                'ai' => Ai::available(), 'ai_reason' => Ai::unavailableReason()]);

        case 'goal_chat':
            $b = $post();
            Http::json(['messages' => Goals::send((string)($b['message'] ?? ''))]);

        case 'goal_confirm':
            $b = $post();
            $goals = Goals::confirm((int)($b['message_id'] ?? 0));
            Http::json(['goals' => $goals, 'messages' => Goals::messages()]);

        case 'goals_reset':
            $post();
            Goals::reset();
            Http::json(['ok' => true]);

        case 'goals_skip':
            $post();
            Settings::set('goals_skipped', true);
            Http::json(['ok' => true]);

        // ------------------------------------------------------------ Lernen (TMSnat)
        case 'tms':
            Http::json(['profile' => Tms::profile(), 'format' => Tms::SUBTESTS, 'pt' => PlacementTest::overview(),
                'mistakes' => Aggregator::hasTable('d3_tms_mistakes') ? (int)Db::value('SELECT COUNT(*) FROM d3_tms_mistakes') : 0]);

        case 'tms_profile':
            Http::json(['profile' => $method === 'POST' ? Tms::saveProfile(Http::body()) : Tms::profile()]);

        case 'tms_mistakes':
            Http::json(['mistakes' => Tms::mistakes(), 'causes' => Tms::CAUSES]);

        case 'tms_home':
            $fresh = null;
            try { $fresh = TmsPlan::ensureFresh(); } catch (Throwable $e) { app_log('Lernplan neu verteilen: ' . $e->getMessage()); }
            $mon = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
            $sc = TmsScore::compute();
            Http::json(['profile' => Tms::profile(), 'pt' => PlacementTest::overview(), 'today' => TmsPlan::day(today()), 'tomorrow' => TmsPlan::day(now()->modify('+1 day')->format('Y-m-d')),
                'week' => TmsPlan::week($mon), 'game' => TmsGame::status(), 'on_track' => TmsPlan::onTrack(), 'conflicts' => TmsPlan::conflicts(),
                'moves' => array_values(array_filter(TmsPlan::moves(10), fn($m) => !$m['undone'])), 'cards' => TmsCards::counts(), 'progress' => TmsStoff::progress(),
                'top' => array_slice($sc['top'], 0, 3), 'placement_done' => $sc['placement_done'], 'open_imports' => (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'lesen' AND status = 'erledigt' AND import_done = 0"),
                'mistakes' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_mistakes'), 'regenerated' => $fresh, 'phase' => TmsPlan::phaseOf(max(today(), Tms::profile()['plan_start'])), 'backlog' => TmsPlan::backlog(), 'kb' => Knowledge::age(), 'nw' => ['enabled' => class_exists('NwPlan') && NwPlan::enabled()]]);

        case 'tms_week':
            $mon = isset($_GET['week']) ? validDay($_GET['week']) : (new DateTimeImmutable('monday this week'))->format('Y-m-d');
            $mon = (new DateTimeImmutable($mon))->modify('monday this week')->format('Y-m-d');
            Http::json(TmsPlan::week($mon) + ['phase' => TmsPlan::phaseOf($mon), 'conflicts' => TmsPlan::conflicts()]);

        case 'tms_session':
            Http::json(['session' => TmsPlan::session((int)($_GET['id'] ?? 0)), 'kinds' => TmsPlan::KINDS]);
        case 'tms_session_start':
            Http::json(['session' => TmsPlan::start((int)($post()['id'] ?? 0))]);
        case 'tms_session_done':
            $b = $post();
            Http::json(TmsPlan::complete((int)($b['id'] ?? 0), $b));
        case 'tms_session_move':
            $b = $post();
            Http::json(['session' => TmsPlan::move((int)($b['id'] ?? 0), validDay($b['day'] ?? ''), ($b['time'] ?? '') !== '' ? (string)$b['time'] : null)]);
        case 'tms_session_skip':
            Http::json(TmsPlan::skip((int)($post()['id'] ?? 0)));

        case 'tms_prompt':
            Http::json(['prompt' => TmsCards::promptFor((int)($_GET['session'] ?? 0))]);
        case 'tms_prompt_template':
            if ($method === 'POST') Http::json(['template' => TmsCards::setPromptTemplate((string)(Http::body()['template'] ?? '')), 'default' => TmsCards::DEFAULT_PROMPT]);
            Http::json(['template' => TmsCards::promptTemplate(), 'default' => TmsCards::DEFAULT_PROMPT]);
        case 'tms_import_preview':
            $b = $post();
            $s = TmsPlan::session((int)($b['session'] ?? 0));
            Http::json(TmsCards::parse((string)($b['text'] ?? ''), $s['book']));
        case 'tms_import':
            $b = $post();
            Http::json(TmsCards::import((int)($b['session'] ?? 0), (string)($b['text'] ?? ''), !empty($b['with_dups'])));

        case 'tms_cards':
            $f = array_intersect_key($_GET, array_flip(['book', 'chapter', 'due', 'difficult', 'flagged', 'unit_id']));
            Http::json(['cards' => TmsCards::cards($f), 'counts' => TmsCards::counts(), 'chapters' => TmsStoff::chapters()]);
        case 'tms_questions':
            $f = array_intersect_key($_GET, array_flip(['book', 'chapter', 'due', 'difficult', 'flagged', 'unit_id', 'wrong']));
            Http::json(['questions' => TmsCards::questions($f), 'counts' => TmsCards::counts()]);
        case 'tms_deck':
            $f = array_intersect_key($_GET, array_flip(['book', 'chapter', 'due', 'difficult']));
            Http::json(['cards' => TmsCards::deck($f, (int)($_GET['n'] ?? 20)), 'best' => TmsCards::matchBest((string)($_GET['key'] ?? 'alle'))['best']]);
        case 'tms_card_save':
            Http::json(['card' => TmsCards::saveCard($post())]);
        case 'tms_question_save':
            Http::json(['question' => TmsCards::saveQuestion($post())]);
        case 'tms_item_delete':
            $b = $post();
            TmsCards::delete(($b['type'] ?? '') === 'q' ? 'q' : 'c', (int)($b['id'] ?? 0), !empty($b['confirmed']));
            Http::json(['ok' => true]);
        case 'tms_answer':
            $b = $post();
            Http::json(TmsCards::answer(($b['type'] ?? '') === 'q' ? 'q' : 'c', (int)($b['id'] ?? 0), !empty($b['correct']), isset($b['grade']) ? (int)$b['grade'] : null,
                (string)($b['mode'] ?? ''), isset($b['ms']) ? (int)$b['ms'] : null));
        case 'tms_match_best':
            $b = $post();
            Http::json(TmsCards::matchBest(mb_substr((string)($b['key'] ?? 'alle'), 0, 40), (int)($b['ms'] ?? 0)));

        case 'tms_quiz_start':
            $b = $post();
            Http::json(TmsCards::startQuiz((string)($b['kind'] ?? 'uebung'), isset($b['session']) && $b['session'] ? (int)$b['session'] : null,
                array_intersect_key($b, array_flip(['book', 'chapter', 'difficult', 'wrong', 'n']))));
        case 'tms_quiz':
            Http::json(TmsCards::quiz((int)($_GET['id'] ?? 0)));
        case 'tms_quiz_answer':
            $b = $post();
            Http::json(TmsCards::quizAnswer((int)($b['quiz'] ?? 0), (int)($b['qid'] ?? 0), $b));
        case 'tms_quiz_finish':
            Http::json(TmsCards::finishQuiz((int)($post()['quiz'] ?? 0)));

        case 'tms_stoff':
            Http::json(['units' => TmsStoff::all(), 'progress' => TmsStoff::progress(), 'subtests' => Tms::SUBTESTS, 'books' => TmsStoff::BOOKS]);
        case 'tms_stoff_save':
            $u = TmsStoff::save($post());
            TmsPlan::markDirty('Stoff geändert');
            Http::json(['unit' => $u]);

        case 'tms_score':
            Http::json(TmsScore::compute() + ['forecast' => TmsScore::forecast(), 'units' => array_map(fn($c) => ['key' => $c['key'], 'title' => $c['book'] . ' ' . $c['chapter']], TmsStoff::chapters())]);
        case 'tms_map_set':
            $b = $post();
            TmsScore::setMap((string)($b['code'] ?? ''), (string)($b['target'] ?? ''));
            TmsPlan::markDirty('Zuordnung geändert');
            Http::json(['ok' => true, 'unclear' => TmsScore::unclear()]);
        case 'tms_ampel_set':
            $b = $post();
            TmsScore::setAmpel((string)($b['key'] ?? ''), isset($b['color']) && $b['color'] !== '' ? (string)$b['color'] : null);
            TmsPlan::markDirty('Ampel geändert');
            Http::json(['ok' => true]);

        // Update 10: Foto-Analyse (nur Gemini)
        case 'photo_new':
            $b = $post();
            @set_time_limit(120);
            Http::json(['job' => PhotoCheck::create($b, array_slice((array)($b['images'] ?? []), 0, PhotoCheck::MAX_IMAGES + 1))]);
        case 'photo_job':
            Http::json(['job' => PhotoCheck::get((int)($_GET['id'] ?? 0))]);
        case 'photo_jobs':
            Http::json(['jobs' => PhotoCheck::list(), 'report' => PhotoCheck::report(), 'consent' => Ai::photosAllowed('study_photo'),
                'gemini' => ['configured' => Gemini::configured(), 'available' => Gemini::available(), 'reason' => Gemini::unavailableReason(),
                    'requests_today' => Gemini::configured() ? Gemini::requestsToday() : 0, 'daily_limit' => Gemini::dailyLimit()],
                'subtests' => array_map(fn($s) => $s[1], array_diff_key(Tms::SUBTESTS, ['nw' => 1])), 'books' => TmsStoff::BOOKS]);
        case 'photo_retry':
            @set_time_limit(120);
            Http::json(['job' => PhotoCheck::analyse((int)($post()['id'] ?? 0))]);
        case 'photo_save':
            $b = $post();
            Http::json(PhotoCheck::save((int)($b['id'] ?? 0), (array)($b['items'] ?? [])));
        case 'photo_discard':
            Http::json(['job' => PhotoCheck::discard((int)($post()['id'] ?? 0))]);
        case 'photo_feedback':
            $b = $post();
            Http::json(PhotoCheck::feedback((int)($b['id'] ?? 0), (string)($b['ref'] ?? ''), (string)($b['verdict'] ?? ''), (string)($b['note'] ?? '')));
        case 'photo_trial_done':
            Http::json(['report' => PhotoCheck::finishTrial((int)($post()['id'] ?? 0))]);
        case 'photo_eval':
            $post();
            @set_time_limit(300);
            require_once D3_PRIVATE . '/tests/PhotoEval.php';
            Http::json(PhotoEval::run());
        case 'photo_image':
            $f = PhotoCheck::imagePath((int)($_GET['id'] ?? 0), (int)($_GET['n'] ?? 0));
            if (!$f) Http::json(['error' => 'Foto bereits gelöscht'], 404);
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($f);
            exit;

        // Update 10: TMSnat-Wissensbasis
        case 'kb':
            Http::json(Knowledge::present());
        case 'kb_proposals':
            Http::json(['proposals' => Knowledge::cardProposals(isset($_GET['all']) ? array_keys(Knowledge::RATINGS) : ['unbedingt', 'lohnt'])]);
        case 'kb_cards':
            $b = $post();
            Http::json(Knowledge::addCards(array_slice((array)($b['keys'] ?? []), 0, 300)));
        case 'kb_import':
            $b = $post();
            if (!empty($b['apply'])) Backup::create('vor-wissensbasis-update');
            Http::json(Knowledge::import((string)($b['json'] ?? ''), !empty($b['apply'])));
        case 'kb_activate':
            $b = $post();
            Knowledge::activate((int)($b['id'] ?? 0));
            Http::json(['ok' => true, 'age' => Knowledge::age()]);
        // ---------------------------------------------------------- Update 11: Lernphase Naturwissenschaft
        case 'nw':
            try { TmsPlan::ensureFresh(); } catch (Throwable $e) { app_log('Lernphase neu verteilen: ' . $e->getMessage()); }
            $extra = [];
            if (class_exists('NwAnalysis') && NwAnalysis::available()) {
                $rm = (array)Settings::get('nw_relmap', []);
                $extra = ['day_status' => NwTests::dayStatus(today()), 'cards' => NwCards::counts(), 'relmap_pending' => empty($rm['answered']) && !empty($rm['last']) ? $rm['last'] : null,
                    'analysing' => (int)Db::value("SELECT COUNT(*) FROM d3_nw_uploads WHERE status = 'analyse'"), 'map' => NwCards::knowledgeMap()['counts'], 'korpus_last' => Settings::get('nw_korpus_last')];
            }
            Http::json(NwPlan::overview() + $extra + ['today_sessions' => TmsPlan::day(today()), 'tomorrow_sessions' => TmsPlan::day(now()->modify('+1 day')->format('Y-m-d'))]);
        case 'nw_units':
            Http::json(['units' => NwPlan::units(false), 'subjects' => NwPlan::subjects(), 'chapters' => Db::all('SELECT * FROM d3_nw_chapters ORDER BY subject_id, sort')]);
        case 'nw_import':
            $b = $post();
            Http::json(NwImport::preview(mb_substr((string)($b['text'] ?? ''), 0, 600000), !empty($b['apply']), ($b['origin'] ?? '') === 'stoff' ? 'stoff' : 'import'));
        case 'nw_from_stoff':
            Http::json(['text' => NwImport::fromStoff()]);
        case 'nw_export':
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="lernplan_' . today() . '.json"');
            echo NwImport::export();
            exit;
        case 'nw_settings':
            Http::json(['settings' => NwPlan::saveSettings($post())]);
        case 'nw_free_day':
            $b = $post();
            Http::json(['free_days' => array_values(NwPlan::setFreeDay(validDay($b['day'] ?? ''), !empty($b['free']), (string)($b['reason'] ?? '')))]);
        case 'nw_compact':
            $b = $post();
            if (empty($b['confirm'])) throw new InvalidArgumentException('Kompaktmodus nur mit Bestätigung.');
            NwPlan::setCompact((int)($b['unit_id'] ?? 0), !empty($b['on']));
            Http::json(['ok' => true]);
        case 'nw_relevance':
            $b = $post();
            NwPlan::setChapterRelevance((int)($b['chapter_id'] ?? 0), isset($b['relevance']) && $b['relevance'] !== '' ? (int)$b['relevance'] : null);
            Http::json(['ok' => true]);
        case 'nw_week':
            Http::json(NwPlan::week(isset($_GET['monday']) && $_GET['monday'] !== '' ? validDay($_GET['monday']) : null));
        case 'nw_week_check':
            $b = $post();
            Http::json(NwPlan::week(validDay($b['monday'] ?? ''), array_map('intval', (array)($b['minutes'] ?? []))));
        case 'nw_week_accept':
            $b = $post();
            $w = NwPlan::acceptWeek(validDay($b['monday'] ?? ''), array_map('intval', (array)($b['minutes'] ?? [])));
            $g = TmsPlan::generate(today(), 'Wochenpensum übernommen');
            Http::json($w + ['generate' => $g]);
        case 'nw_unit_end':
            $b = $post();
            $u = NwPlan::setUnitEnd((int)($b['unit_id'] ?? 0), (int)($b['page_to'] ?? 0));
            Http::json(['unit' => $u]);
        case 'nw_regenerate':
            $post();
            NwPlan::$fresh = true;   // „Neu verteilen“: bewusst komplett neu (mit Änderungsprotokoll)
            Http::json(TmsPlan::generate(today(), 'Von dir neu verteilt'));
        // Update 11 Hotfix: Planprüfung, Planversionen (Änderungsprotokoll), Vollständigkeit
        case 'nw_check':
            if ($method === 'POST') { $post(); Http::json(['check' => NwPlan::check(true)]); }
            Http::json(['check' => Settings::get('nw_check_last', null)]);
        case 'nw_versions':
            Http::json(['versions' => NwPlan::versions(min(100, max(1, (int)($_GET['limit'] ?? 20))))]);
        case 'nw_completeness':
            Http::json(NwPlan::completeness() + ['check' => Settings::get('nw_check_last', null)]);

        // Update 11 (e): Fotos je Unterkapitel
        case 'nw_upload_start':
            $b = $post();
            Http::json(NwUpload::start((int)($b['unit_id'] ?? 0), isset($b['from']) ? (int)$b['from'] : null, isset($b['to']) ? (int)$b['to'] : null));

        case 'nw_upload':
            Http::json(NwUpload::get((int)($_GET['id'] ?? 0)));

        case 'nw_uploads':
            Http::json(['uploads' => NwUpload::list(20), 'gemini' => NwUpload::geminiState()]);

        case 'nw_upload_page':
            $b = $post();
            Http::json(NwUpload::addPage((int)($b['id'] ?? 0), (string)($b['mime'] ?? ''), (string)($b['data'] ?? ''), (string)($b['src_sha1'] ?? '')));

        case 'nw_upload_page_delete':
            $b = $post();
            Http::json(NwUpload::deletePage((int)($b['page_id'] ?? 0)));

        case 'nw_upload_page_set':
            $b = $post();
            Http::json(NwUpload::setPage((int)($b['page_id'] ?? 0), isset($b['page']) && $b['page'] !== '' && $b['page'] !== null ? (int)$b['page'] : null));

        case 'nw_upload_finish':
            $b = $post();
            Http::json(NwUpload::finish((int)($b['id'] ?? 0)));

        case 'nw_upload_confirm':
            $b = $post();
            Http::json(NwUpload::confirm((int)($b['id'] ?? 0), !empty($b['accept_incomplete'])));

        // Update 11 (f–k): Analyse, Karten, Wiederholung, Tests, Wissenskarte
        case 'nw_unit':
            Http::json(NwCards::unitDetail((int)($_GET['id'] ?? 0)));

        case 'nw_analyse_retry':
            $b = $post();
            Http::json(NwAnalysis::retry((int)($b['upload_id'] ?? 0)));

        case 'nw_relmap':
            $b = $post();
            Http::json(NwAnalysis::confirmRelevanceMap(!empty($b['ok'])));

        case 'nw_cards':
            Http::json(NwCards::list(['status' => (string)($_GET['status'] ?? ''), 'subject_id' => (int)($_GET['subject'] ?? 0), 'relevance' => (int)($_GET['rel'] ?? 0)]));

        case 'nw_card':
            Http::json(NwCards::card((int)($_GET['id'] ?? 0)));

        case 'nw_card_save':
            $b = $post();
            Http::json(NwCards::save((int)($b['id'] ?? 0), $b));

        case 'nw_card_delete':
            $b = $post();
            NwCards::delete((int)($b['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'nw_report':
            $b = $post();
            NwCards::report((string)($b['kind'] ?? 'c'), (int)($b['id'] ?? 0), (string)($b['note'] ?? ''));
            Http::json(['ok' => true]);

        case 'nw_release':
            $b = $post();
            NwCards::release((string)($b['kind'] ?? 'c'), (int)($b['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'nw_recheck':
            $b = $post();
            Http::json(NwCards::recheck((string)($b['kind'] ?? 'c'), (int)($b['id'] ?? 0)));

        case 'nw_review':
            Http::json(['cards' => NwCards::due(min(50, max(1, (int)($_GET['n'] ?? 20))), ['subject_id' => (int)($_GET['subject'] ?? 0), 'relevance' => (int)($_GET['rel'] ?? 0)]),
                'counts' => NwCards::counts(), 'subjects' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name']], NwPlan::subjects())]);

        case 'nw_answer':
            $b = $post();
            Http::json(NwCards::answer((string)($b['kind'] ?? 'c'), (int)($b['id'] ?? 0), (string)($b['result'] ?? ''), in_array($b['context'] ?? '', ['blitz', 'karten', 'test'], true) ? (string)$b['context'] : 'wdh'));

        case 'nw_test_start':
            $b = $post();
            Http::json(!empty($b['session_id']) ? NwTests::start((int)$b['session_id']) : NwTests::startFree((int)($b['n'] ?? 10)));

        case 'nw_test':
            Http::json(NwTests::get((int)($_GET['id'] ?? 0)));

        case 'nw_test_answer':
            $b = $post();
            Http::json(NwTests::answer((int)($b['id'] ?? 0), (int)($b['i'] ?? -1), $b));

        case 'nw_test_finish':
            $b = $post();
            Http::json(NwTests::finish((int)($b['id'] ?? 0), isset($b['used_min']) ? (int)$b['used_min'] : null));

        case 'nw_map':
            Http::json(NwCards::knowledgeMap() + ['tests' => array_map(fn($t) => ['id' => (int)$t['id'], 'type' => $t['type'], 'day' => $t['day']],
                Db::all("SELECT id, type, day FROM d3_nw_tests WHERE status = 'fertig' AND type IN ('sonntag','final','abschluss20') ORDER BY id DESC LIMIT 10"))]);

        case 'nw_korpus':
            $b = $post();
            require_once D3_PRIVATE . '/tests/NwKorpus.php';
            @set_time_limit(120);
            Http::json(NwKorpus::run(!empty($b['live'])));

        case 'nw_page_image':
            $f = NwUpload::imagePath((int)($_GET['id'] ?? 0));
            if (!$f) Http::json(['error' => 'Foto bereits gelöscht'], 404);
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($f);
            exit;

        case 'kb_export':
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="tms_wissen_' . Knowledge::data()['meta']['version'] . '.json"');
            echo Knowledge::export();
            exit;

        case 'tms_stats':
            Http::json(TmsStats::all());
        case 'tms_game':
            Http::json(TmsGame::status());

        case 'tms_plan_settings':
            if ($method === 'POST') { Auth::requireCsrf(); Http::json(['settings' => TmsPlan::saveSettings(Http::body()), 'priorities' => Priority::order()]); }
            Http::json(['settings' => TmsPlan::settings(), 'priorities' => Priority::order(), 'groups' => Priority::GROUPS, 'profile' => Tms::profile()]);
        case 'tms_regenerate':
            $post();
            NwPlan::$fresh = true;   // „Neu verteilen“: bewusst komplett neu (mit Änderungsprotokoll)
            Http::json(TmsPlan::generate(today(), 'Von dir neu verteilt'));
        case 'tms_moves':
            Http::json(['moves' => TmsPlan::moves(30), 'conflicts' => TmsPlan::conflicts()]);
        case 'tms_move_undo':
            Http::json(TmsPlan::undoMove((int)($post()['id'] ?? 0)));
        case 'tms_checkin':
            $b = $post();
            $mon = validDay($b['week'] ?? WeekPlan::nextMonday());
            TmsPlan::setWeekAvail($mon, (array)($b['avail'] ?? []), isset($b['windows']) ? (array)$b['windows'] : null);
            foreach (array_slice((array)($b['hard'] ?? []), 0, 30) as $unitId) Db::run('UPDATE d3_tms_units SET hard = 1 WHERE id = ?', [(int)$unitId]);
            $ci = (array)Settings::get('tms_checkins', []);
            $ci[$mon] = ['rating' => max(1, min(5, (int)($b['rating'] ?? 3))), 'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 500), 'at' => now()->format('Y-m-d H:i:s')];
            Settings::set('tms_checkins', array_slice($ci, -20, null, true));
            TmsScore::reset();
            $r = TmsPlan::generate(today(), 'Sonntags-Check-in');
            TmsGame::award('checkin', $mon, 10);
            Http::json($r + ['week' => TmsPlan::week($mon)]);
        case 'tms_checkin_parse':
            // Update 10: „Mo 90, Di 17–18:30, Sa frei“ → Formularwerte (nur Vorschlag, nichts wird gespeichert)
            Http::json(TmsPlan::parseAvail(mb_substr((string)($post()['text'] ?? ''), 0, 800)));
        case 'tms_checkin_data':
            $mon = isset($_GET['week']) ? validDay($_GET['week']) : WeekPlan::nextMonday();
            $last = (new DateTimeImmutable($mon))->modify('-7 days')->format('Y-m-d');
            $done = array_values(array_filter(TmsPlan::range($last, (new DateTimeImmutable($mon))->modify('-1 day')->format('Y-m-d')), fn($s) => $s['kind'] === 'lesen' && $s['status'] === 'erledigt'));
            $units = [];
            foreach ($done as $s) foreach ((array)($s['ref']['parts'] ?? []) as $p) { $u = TmsStoff::get((int)$p['unit_id']); if ($u) $units[$u['id']] = ['id' => $u['id'], 'label' => $u['book_name'] . ' ' . $u['code'] . ' ' . $u['title'], 'hard' => $u['hard']]; }
            $wkLast = TmsPlan::week($last);
            $avail = [];
            for ($i = 1; $i <= 7; $i++) $avail[$i] = TmsPlan::availOn((new DateTimeImmutable($mon))->modify('+' . ($i - 1) . ' days')->format('Y-m-d'));
            $set = (array)(TmsPlan::settings()['week_windows'][$mon] ?? []);
            $wins = [];
            for ($i = 1; $i <= 7; $i++) $wins[$i] = ['set' => isset($set[$i]), 'win' => TmsPlan::windowOn((new DateTimeImmutable($mon))->modify('+' . ($i - 1) . ' days')->format('Y-m-d'))];
            Http::json(['week' => $mon, 'last' => ['planned' => $wkLast['planned_min'], 'done' => $wkLast['done_min']], 'units' => array_values($units), 'avail' => $avail, 'windows' => $wins,
                'checkin' => ((array)Settings::get('tms_checkins', []))[$mon] ?? null, 'active' => TmsPlan::available()]);

        case 'priorities':
            if ($method === 'POST') { Auth::requireCsrf(); $o = Priority::setOrder((array)(Http::body()['order'] ?? [])); TmsPlan::markDirty('Prioritäten geändert');
                Scheduler::resolveRange(today(), (new DateTimeImmutable())->modify('+6 days')->format('Y-m-d'), 'Prioritäten geändert'); Http::json(['order' => $o]); }
            Http::json(['order' => Priority::order(), 'groups' => Priority::GROUPS]);

        // ------------------------------------------------------------ Einstufungstest 90 min (Update 7)
        case 'pt':
            $c = PlacementTest::current();
            Http::json(['overview' => PlacementTest::overview(), 'state' => $c ? PlacementTest::state((int)$c['id']) : null]);
        case 'pt_create':
            Http::json(PlacementTest::create());
        case 'pt_state':
            Http::json(PlacementTest::state((int)($_GET['id'] ?? 0)));
        case 'pt_known':
            $b = $post();
            Http::json(PlacementTest::known((int)($b['id'] ?? 0), (int)($b['task_id'] ?? 0)));
        case 'pt_start':
            Http::json(PlacementTest::start((int)($post()['id'] ?? 0)));
        case 'pt_next':
            Http::json(PlacementTest::nextGroup((int)($post()['id'] ?? 0)));
        case 'pt_end_group':
            Http::json(PlacementTest::endGroup((int)($post()['id'] ?? 0)));
        case 'pt_answer':
            $b = $post();
            Http::json(PlacementTest::answer((int)($b['id'] ?? 0), (int)($b['task_id'] ?? 0), $b));
        case 'pt_finish':
            Http::json(PlacementTest::finish((int)($post()['id'] ?? 0)));
        case 'pt_result':
            Http::json(PlacementTest::result((int)($_GET['id'] ?? 0)));
        case 'pt_error_type':
            $b = $post();
            Http::json(PlacementTest::setErrorType((int)($b['id'] ?? 0), (int)($b['task_id'] ?? 0), (string)($b['type'] ?? '')));
        case 'pt_export':
            Http::json(PlacementTest::export((int)($_GET['id'] ?? 0)));
        case 'pt_task':
            Http::json(PlacementTest::taskByCode((string)($_GET['code'] ?? '')));

        // ---------------- Vereinsplan (Update 8)
        case 'club':
            ClubPlan::rebalance();
            try { ClubPlan::matchRecent(); } catch (Throwable $e) { app_log('Pflicht-Abgleich: ' . $e->getMessage()); }
            Http::json(ClubPlan::overview(isset($_GET['monday']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['monday']) ? ClubPlan::monday((string)$_GET['monday']) : null));
        case 'club_preview':
            $b = $post();
            Http::json(ClubPlan::preview(isset($b['plan']) && is_array($b['plan']) ? $b['plan'] : ClubPlan::builtin()));
        case 'club_activate':
            $b = $post();
            Http::json(ClubPlan::activate(isset($b['plan']) && is_array($b['plan']) ? $b['plan'] : ClubPlan::builtin(), (string)($b['from'] ?? '') ?: null, ($b['mode'] ?? '') === 'ergaenzen' ? 'ergaenzen' : 'ersetzen'));
        case 'club_import':
            $b = $post();
            if (!empty($b['consent'])) Ai::setPhotoConsent('club_plan', true);
            $plan = ClubPlan::importFiles(array_slice((array)($b['files'] ?? []), 0, 8), (string)($b['hint'] ?? ''));
            Http::json(['plan' => $plan, 'preview' => ClubPlan::preview($plan)]);
        case 'club_plan':
            Http::json(ClubPlan::plan((int)($_GET['id'] ?? 0)) + ['units' => ClubPlan::planUnits((int)($_GET['id'] ?? 0))]);
        case 'club_options':
            Http::json(ClubPlan::options((int)($_GET['id'] ?? 0)));
        case 'club_move':
            $b = $post();
            Http::json(ClubPlan::move((int)($b['id'] ?? 0), (string)($b['day'] ?? ''), 'user', mb_substr((string)($b['reason'] ?? 'von dir verschoben'), 0, 200), isset($b['time']) && preg_match('/^\d{2}:\d{2}$/', (string)$b['time']) ? (string)$b['time'] : null));
        case 'club_status':
            $b = $post();
            Http::json(ClubPlan::setStatus((int)($b['id'] ?? 0), (string)($b['status'] ?? ''), (array)($b['manual'] ?? [])));
        case 'club_variant':
            $b = $post();
            Http::json(ClubPlan::setVariant((int)($b['id'] ?? 0), (string)($b['variant'] ?? '')));

        case 'club_assign':
            $b = $post();
            Http::json(ClubPlan::assign((int)($b['id'] ?? 0), (int)($b['workout_id'] ?? 0), !empty($b['confirm'])));
        case 'club_choices':
            Http::json(['list' => ClubPlan::workoutChoices((int)($_GET['id'] ?? 0))]);
        case 'club_match':
            $post();
            Http::json(['found' => ClubPlan::matchRecent()]);

        // ---------------- Trainings von Hand eintragen / bearbeiten (Update 8)
        case 'wo_get':
            Http::json(Workouts::get((int)($_GET['id'] ?? 0)) + ['types' => Workouts::TYPES]);
        case 'wo_units':
            Http::json(['units' => ClubPlan::unitsAround(validDay($_GET['day'] ?? today()))]);
        case 'wo_add':
            Http::json(Workouts::add($post()));
        case 'wo_update':
            $b = $post();
            Http::json(Workouts::update((int)($b['id'] ?? 0), $b));
        case 'wo_reset':
            Http::json(Workouts::reset((int)($post()['id'] ?? 0)));
        case 'wo_hide':
            $b = $post();
            Http::json(Workouts::hide((int)($b['id'] ?? 0), !isset($b['hide']) || !empty($b['hide'])));
        case 'wo_delete':
            Http::json(Workouts::delete((int)($post()['id'] ?? 0)));
        case 'wo_dupes':
            Http::json(['pairs' => Workouts::duplicates(max(7, min(90, (int)($_GET['days'] ?? 21))))]);
        case 'wo_pair':
            $b = $post();
            Http::json(Workouts::decidePair((int)($b['a'] ?? 0), (int)($b['b'] ?? 0), !empty($b['same']), isset($b['keep']) ? (int)$b['keep'] : null));
        case 'wo_split':
            Http::json(Workouts::split((int)($post()['id'] ?? 0)));
        case 'wo_hidden':
            Http::json(['list' => Workouts::hiddenList()]);
        case 'wo_proposal':
            $b = $post();
            Http::json(Workouts::decideProposal((string)($b['token'] ?? ''), !empty($b['accept'])));
        case 'wo_proposal_undo':
            Http::json(Workouts::undoProposal((string)($post()['token'] ?? '')));

        // ------------------------------------------------------------ Sonntags-Planung
        case 'weekplan':
            Http::json(WeekPlan::get(isset($_GET['week']) ? validDay($_GET['week']) : null));

        case 'weekplan_parse':
            $b = $post();
            Http::json(WeekPlan::parseEvents(validDay($b['week'] ?? WeekPlan::nextMonday()), (string)($b['text'] ?? '')));

        case 'weekplan_events':
            $b = $post();
            Http::json(WeekPlan::setEvents(validDay($b['week'] ?? WeekPlan::nextMonday()), (array)($b['events'] ?? [])));

        case 'weekplan_build':
            $b = $post();
            Http::json(WeekPlan::build(validDay($b['week'] ?? WeekPlan::nextMonday())));

        case 'weekplan_confirm':
            $b = $post();
            Http::json(WeekPlan::confirm(validDay($b['week'] ?? WeekPlan::nextMonday())));

        // ------------------------------------------------------------ Bewertung neu / korrigieren
        case 'workout_rerate':
            $b = $post();
            Http::json(['rating' => Rating::rerate((int)($b['id'] ?? 0), (array)($b['corrections'] ?? []), mb_substr((string)($b['reason'] ?? 'Neu bewertet'), 0, 200))]);

        case 'workout_manual':
            // Training ohne Uhr/Lyfta als erledigt bestätigen
            $b = $post();
            $min = max(5, min(300, (int)($b['minutes'] ?? 30)));
            $kind = mb_substr(trim((string)($b['activity'] ?? 'Training')), 0, 60) ?: 'Training';
            $cat = HealthIngest::workoutCategory($kind);
            $end = now();
            $start = $end->modify("-$min minutes");
            Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, load_score) VALUES ('manual', ?, ?, ?, ?, ?, ?)",
                [$kind, $cat, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $min, round($min * HealthIngest::LOAD_FACTORS[$cat], 1)]);
            Aggregator::recomputeDay(today());
            Http::json(todayPayload(today()));

        default:
            Http::error('Unbekannte Aktion', 404);
    }
} catch (InvalidArgumentException $e) {
    Http::error($e->getMessage(), 400);
} catch (Throwable $e) {
    app_log('API-Fehler (' . $action . '): ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    Http::error('Serverfehler – Details stehen in private/logs/app.log', 500);
}

// ---------------------------------------------------------------------- Hilfsfunktionen

function validDay($d): string
{
    $d = (string)$d;
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) {
        Http::error('Ungültiges Datum');
    }
    return $d;
}

function googleInfo(): array
{
    return GoogleHealth::statusInfo();
}

function pushInfo(): array
{
    return [
        'supported' => WebPush::supported(),
        'public_key' => WebPush::supported() ? WebPush::vapid()['public'] : null,
        'devices' => (int)Db::value('SELECT COUNT(*) FROM d3_push_subscriptions'),
    ];
}

/** Zuletzt aktualisiert: jüngster Datenabruf (Fitbit, Apple Health, Lyfta) */
function lastUpdated(): ?string
{
    $t = Db::value("SELECT MAX(received_at) FROM d3_sync_log WHERE kind IN ('google','google_fast','health','lyfta')");
    return $t !== null ? (string)$t : null;
}

/** Training des Tages absolviert? → Bewertung statt Plan auf der Startseite */
function doneToday(string $day, ?array $dec): ?array
{
    if (!$dec || !$dec['train']) return null;
    $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    $main = null;
    foreach (Analysis::trainings($day, $next) as $t) {
        if ($t['type'] === 'yoga' || $t['duration_min'] < 15) continue;
        if (!$main || $t['load'] > $main['load']) $main = $t;
    }
    if (!$main) return null;
    $r = Rating::forWorkout($main['id']);
    return ['workout' => $main, 'rating' => $r];
}

function todayPayload(string $day): array
{
    $readiness = Readiness::forDay($day);
    $events = Calendar::eventsForDay($day);
    $values = Aggregator::dayValues($day);
    $prevDay = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
    $yesterday = Aggregator::dayValues($prevDay);
    $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    $dec = Decision::get($day);
    $isToday = $day === today();
    $hr = Analysis::hrBetween("$day 00:00:00", "$next 00:00:00");
    // Für die Übersicht reichen 5-Minuten-Werte (die Detailansicht zeigt jede Minute)
    $hr5 = [];
    foreach ($hr as $r) {
        $k = substr($r[0], 11, 4) . (substr($r[0], 15, 1) < '5' ? '0' : '5');
        $hr5[$k] ??= [$k, [], PHP_FLOAT_MAX, 0];
        $hr5[$k][1][] = $r[1];
        $hr5[$k][2] = min($hr5[$k][2], $r[2]);
        $hr5[$k][3] = max($hr5[$k][3], $r[3]);
    }
    $hr5 = array_values(array_map(fn($x) => [$x[0], round(array_sum($x[1]) / count($x[1]), 1), $x[2], $x[3]], $hr5));
    $pushed = $dec ? Db::one('SELECT title, created_at FROM d3_lyfta_pushes WHERE day = ? AND revision = ?', [$day, $dec['revisions']]) : null;
    $out = [
        'day' => $day,
        'is_today' => $isToday,
        'weekday' => (int)(new DateTimeImmutable($day))->format('N'),
        'decision' => $dec,
        'readiness' => $readiness,
        'values' => $values,
        'yesterday' => $yesterday,
        'workouts' => Analysis::trainings($day, $next),
        'events' => array_map(fn($e) => [
            'id' => $e['id'], 'title' => $e['title'], 'location' => $e['location'], 'all_day' => (bool)$e['all_day'], 'category' => $e['category'],
            'start' => substr($e['start_at'], 11, 5), 'end' => substr($e['end_at'], 11, 5),
        ], $events),
        'last_updated' => lastUpdated(),
        'sync' => ['health' => Db::one("SELECT received_at FROM d3_sync_log WHERE kind = 'health' ORDER BY id DESC LIMIT 1"),
            'google' => Db::one("SELECT received_at FROM d3_sync_log WHERE kind IN ('google','google_fast') ORDER BY id DESC LIMIT 1"),
            'lyfta' => Settings::get('lyfta_last_sync'), 'calendar' => Db::one("SELECT received_at FROM d3_sync_log WHERE kind = 'calendar' ORDER BY id DESC LIMIT 1")],
        'google' => googleInfo(),
        'goals' => Goals::active(),
        'habits' => Habits::today($day),
        'football' => Calendar::footballContext($day),
        'football_setup' => $isToday && Calendar::needsFootballSetup(),
        'pending_changes' => Coach::pendingChanges(),
        'sessions' => Plan::available() ? Plan::forDay($day) : [],
        'yoga' => ['plan' => $dec['details']['yoga'] ?? null, 'streak' => Yoga::streak()],
        'lyfta' => ['configured' => Lyfta::configured(), 'pushed' => $pushed],
        'unread' => Notify::unread(),
        'done_today' => $isToday ? doneToday($day, $dec) : null,
        'study' => $isToday ? ['pt' => PlacementTest::overview(), 'sessions' => TmsPlan::day(today())] : null,
        'planner' => $isToday && Scheduler::available() ? [
            'news' => (int)Db::value("SELECT COUNT(*) FROM d3_schedule_log WHERE status = 'neu' AND action <> 'rueckstand' AND day >= ?", [today()]),
            'backlog' => (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE status = 'rueckstand'"),
            'conflicts' => count(Scheduler::openConflicts(today(), (new DateTimeImmutable())->modify('+2 days')->format('Y-m-d'))),
        ] : null,
        'nutrition' => $isToday ? (function () { try { return Nutrition::day(today()); } catch (Throwable $e) { return null; } })() : null,
        'week_planning' => $isToday && (int)now()->format('N') === 7 && Aggregator::hasTable('d3_week_plans')
            && !Db::value("SELECT week_start FROM d3_week_plans WHERE week_start = ? AND status = 'bestaetigt'", [(new DateTimeImmutable('monday next week'))->format('Y-m-d')]),
        'hr_intraday' => $hr5,
        'day_log' => DayLog::get($day) + ['water_week' => DayLog::waterWeek($day)],
        'learn_week' => learnWeek($day),
        'spark' => sparkSeries($day),
        'ai' => Ai::info(),
        'regenerations_left' => max(0, (int)cfg('max_regenerations_per_day', 3) - (int)($dec['revisions'] ?? 0)),
    ];
    // Update 14: Startseite in 7 festen Blöcken – alles im selben Aufruf
    try {
        $out['u14'] = Explore::heute($day, $out['events'], $isToday ? ($out['study']['sessions'] ?? []) : (class_exists('TmsPlan') ? TmsPlan::day($day) : []), $out['workouts'], $dec, isset($readiness['card']['score']) ? (int)$readiness['card']['score'] : null);
    } catch (Throwable $e) { app_log('Startseite U14: ' . $e->getMessage()); $out['u14'] = null; }
    return $out;
}

/** Mini-Verläufe (7 Tage) für die Kacheln */
function sparkSeries(string $day): array
{
    $from = (new DateTimeImmutable($day))->modify('-6 days')->format('Y-m-d');
    $metrics = ['sleep_min', 'hrv', 'resting_hr', 'steps', 'active_kcal', 'weight', 'hr_avg', 'spo2', 'resp_rate', 'skin_temp'];
    $s = Aggregator::series($from, $day, $metrics);
    $out = [];
    foreach ($metrics as $m) {
        $vals = [];
        for ($i = 0; $i < 7; $i++) {
            $d = (new DateTimeImmutable($from))->modify("+$i days")->format('Y-m-d');
            $vals[] = $s[$m][$d] ?? null;
        }
        $out[$m] = $vals;
    }
    return $out;
}

function statsPayload(string $end, int $range): array
{
    $endD = new DateTimeImmutable($end);
    $start = $endD->modify('-' . ($range - 1) . ' days')->format('Y-m-d');
    $prevStart = $endD->modify('-' . (2 * $range - 1) . ' days')->format('Y-m-d');
    $prevEnd = $endD->modify("-$range days")->format('Y-m-d');
    $metrics = ['sleep_min', 'sleep_deep_min', 'sleep_rem_min', 'sleep_core_min', 'sleep_awake_min', 'sleep_bedtime', 'hrv', 'resting_hr', 'steps',
        'weight', 'body_fat', 'active_kcal', 'basal_kcal', 'training_load', 'training_min', 'vo2max', 'hr_avg', 'hr_min', 'hr_max',
        'spo2', 'skin_temp', 'resp_rate', 'yoga_min', 'run_km', 'strength_min'];
    $cur = Aggregator::series($start, $end, $metrics);
    $prev = Aggregator::series($prevStart, $prevEnd, $metrics);

    $days = [];
    for ($d = new DateTimeImmutable($start); $d <= $endD; $d = $d->modify('+1 day')) {
        $days[] = $d->format('Y-m-d');
    }
    $series = [];
    $summary = [];
    foreach ($metrics as $m) {
        $series[$m] = array_map(fn($day) => $cur[$m][$day] ?? null, $days);
        $vals = array_values($cur[$m]);
        $avg = $vals ? array_sum($vals) / count($vals) : null;
        $pavg = $prev[$m] ? array_sum($prev[$m]) / count($prev[$m]) : null;
        $minDay = $vals ? array_search(min($vals), $cur[$m], true) : null;
        $maxDay = $vals ? array_search(max($vals), $cur[$m], true) : null;
        $summary[$m] = [
            'avg' => $avg !== null ? round($avg, 2) : null,
            'prev_avg' => $pavg !== null ? round($pavg, 2) : null,
            'min' => $vals ? round(min($vals), 2) : null, 'min_day' => $minDay,
            'max' => $vals ? round(max($vals), 2) : null, 'max_day' => $maxDay,
            'sum' => $vals ? round(array_sum($vals), 1) : null,
            'count' => count($vals),
        ];
    }
    $readiness = [];
    foreach (Db::all('SELECT day, readiness FROM d3_decisions WHERE day >= ? AND day <= ?', [$start, $end]) as $r) {
        $readiness[$r['day']] = $r['readiness'] !== null ? (int)$r['readiness'] : null;
    }
    $series['readiness'] = array_map(fn($day) => $readiness[$day] ?? null, $days);
    $workouts = Analysis::trainings($start, $endD->modify('+1 day')->format('Y-m-d'));

    return [
        'range' => $range,
        'start' => $start,
        'end' => $end,
        'days' => $days,
        'series' => $series,
        'summary' => $summary,
        'workouts' => $workouts,
        'correlations' => $range >= 14 ? Analysis::correlations($start, $end) : [],
        'anomalies' => Analysis::anomalies($end),
        'bests' => Analysis::bests($start, $end),
        'overview' => StatsOverview::build($start, $end, $prevStart, $prevEnd, $days, $summary, $workouts),
    ];
}

/** Darstellungs-Einstellungen prüfen (nur bekannte Werte, nichts Freies) */
/** Update 16: einmalig auf „folgt dem iPhone“ zurücksetzen (neues Design), danach gilt deine Wahl */
function uiPrefsV16(): ?array
{
    $ui = Settings::get('ui_prefs', null);
    if (is_array($ui) && empty($ui['v16'])) {
        unset($ui['theme'], $ui['palette']);
        $ui['v16'] = 1;
        Settings::set('ui_prefs', $ui);
    }
    return $ui;
}

function uiPrefs(array $in, array $old): array
{
    $allowed = ['theme' => ['dark', 'light', 'auto'], 'palette' => ['bunt', 'ruhig'], 'motion' => ['voll', 'reduziert', 'aus'], 'density' => ['luftig', 'kompakt']];
    $out = array_intersect_key($old, $allowed + ['cards' => 1, 'seen' => 1, 'v16' => 1]);
    foreach ($allowed as $k => $vals) {
        if (isset($in[$k]) && in_array($in[$k], $vals, true)) $out[$k] = $in[$k];
    }
    if (isset($in['cards']) && is_array($in['cards'])) {
        $cards = [];
        foreach (array_slice($in['cards'], 0, 30) as $c) {
            $id = (string)($c['id'] ?? '');
            if (preg_match('/^[a-z_]{1,24}$/', $id) && !isset($cards[$id])) $cards[$id] = ['id' => $id, 'on' => !empty($c['on'])];
        }
        $out['cards'] = array_values($cards);
    }
    if (isset($in['seen']) && is_array($in['seen'])) {
        $out['seen'] = array_values(array_unique(array_filter(array_map('strval', array_slice($in['seen'], 0, 30)), fn($x) => (bool)preg_match('/^[a-z_]{1,24}$/', $x))));
    }
    return $out;
}

/** Wochenziel Lernen (Mo–So der Woche von $day): geplante und erledigte Lernminuten aus dem Lernplan */
function learnWeek(string $day): ?array
{
    if (!Aggregator::hasTable('d3_tms_sessions')) return null;
    $mon = (new DateTimeImmutable($day))->modify('monday this week');
    $sun = $mon->modify('+6 days')->format('Y-m-d');
    $r = Db::one("SELECT COALESCE(SUM(minutes), 0) AS planned,
            COALESCE(SUM(CASE WHEN status = 'erledigt' THEN COALESCE(NULLIF(used_min, 0), minutes) ELSE 0 END), 0) AS done,
            COUNT(*) AS n
        FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND kind <> 'pause' AND status <> 'alt'", [$mon->format('Y-m-d'), $sun]);
    if (!$r || !(int)$r['n']) return ['planned' => 0, 'done' => 0, 'days' => [], 'monday' => $mon->format('Y-m-d')];
    $rows = Db::all("SELECT day, COALESCE(SUM(CASE WHEN status = 'erledigt' THEN COALESCE(NULLIF(used_min, 0), minutes) ELSE 0 END), 0) AS done, COALESCE(SUM(minutes), 0) AS planned
        FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND kind <> 'pause' AND status <> 'alt' GROUP BY day", [$mon->format('Y-m-d'), $sun]);
    $by = [];
    foreach ($rows as $x) $by[$x['day']] = ['done' => (int)$x['done'], 'planned' => (int)$x['planned']];
    $days = [];
    for ($i = 0; $i < 7; $i++) { $d = $mon->modify("+$i days")->format('Y-m-d'); $days[] = $by[$d] ?? ['done' => 0, 'planned' => 0]; }
    return ['planned' => (int)$r['planned'], 'done' => (int)$r['done'], 'days' => $days, 'monday' => $mon->format('Y-m-d')];
}

/** KI-Rückfall für die Schnelleingabe: Satz → Termin (nichts erfinden: ohne Datum bleibt day leer) */
function parseEventAi(string $text): array
{
    $now = now();
    $wd = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'][(int)$now->format('N')];
    $sys = "Du wandelst einen deutschen Satz in genau einen Kalendereintrag um. Heute ist $wd, der " . $now->format('d.m.Y') . ', es ist ' . $now->format('H:i') . " Uhr.\n"
        . "Regeln: Erfinde nichts. Steht kein Tag im Satz, ist day leer. Steht keine Uhrzeit im Satz, ist from leer und all_day true. "
        . "Ohne Dauer gilt 60 Minuten. Der Titel ist kurz (höchstens 6 Wörter) und enthält keine Zeitangaben. "
        . "repeat_rule: leer, daily, weekly, biweekly, monthly, yearly oder wd: plus Wochentagsziffern (1=Montag), z. B. wd:135.";
    $schema = ['type' => 'object', 'properties' => [
        'title' => ['type' => 'string'], 'day' => ['type' => 'string', 'description' => 'YYYY-MM-DD oder leer'],
        'from' => ['type' => 'string', 'description' => 'HH:MM oder leer'], 'duration' => ['type' => 'integer'],
        'all_day' => ['type' => 'boolean'], 'repeat_rule' => ['type' => 'string'], 'location' => ['type' => 'string'],
    ], 'required' => ['title', 'day', 'from', 'all_day']];
    $r = Ai::structured('calendar_chat', $sys, [['type' => 'text', 'text' => $text]], $schema, 400);
    if (empty($r['ok'])) throw new RuntimeException('Die KI hat den Satz nicht verstanden: ' . ($r['error'] ?? 'unbekannter Fehler'));
    $d = (array)$r['data'];
    $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['day'] ?? '')) ? $d['day'] : null;
    $from = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($d['from'] ?? '')) ? $d['from'] : null;
    $dur = max(5, min(1440, (int)($d['duration'] ?? 60) ?: 60));
    $rule = (string)($d['repeat_rule'] ?? '');
    if (!preg_match('/^wd:[1-7]{1,7}$/', $rule) && !isset(Calendar::REPEATS[$rule])) $rule = '';
    $to = $from ? (new DateTimeImmutable("2000-01-01 $from"))->modify("+$dur minutes")->format('H:i') : null;
    if ($from && $to < $from) $to = '23:59';
    return ['title' => trim(mb_substr((string)($d['title'] ?? ''), 0, 120)), 'day' => $day, 'from' => $from, 'to' => $to, 'duration' => $from ? $dur : null,
        'all_day' => !$from, 'repeat_rule' => $rule, 'location' => trim(mb_substr((string)($d['location'] ?? ''), 0, 120)), 'category' => 'termin',
        'reminder_min' => null, 'source' => 'ki', 'confidence' => $day ? 0.8 : 0.3, 'missing' => $day ? [] : ['Tag']];
}

