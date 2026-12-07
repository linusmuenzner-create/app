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
            'needsGoals' => $uid !== null && Goals::needsSetup()]);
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
    if (in_array($action, ['coach_send', 'goal_chat', 'decide', 'ai_test', 'event_save', 'refresh', 'backup_create', 'selftest'], true)) {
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

        // ------------------------------------------------------------ Heute
        case 'today':
            $day = validDay($_GET['day'] ?? today());
            if ($day === today()) Habits::autoComplete($day);
            Http::json(todayPayload($day));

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
            $out['study_min'] = Aggregator::hasTable('d3_study_sessions') ? (int)round(StudyTrack::minutesOn($dd)) : null;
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

        case 'event_save':
            $b = $post();
            Http::json(['event' => Calendar::save($b), 'pending' => Coach::pendingChanges()]);

        case 'event_delete':
            $b = $post();
            Calendar::delete((int)($b['id'] ?? 0), isset($b['only_day']) && $b['only_day'] ? validDay($b['only_day']) : null);
            Http::json(['ok' => true, 'pending' => Coach::pendingChanges()]);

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
        case 'study':
            Study::ensureTables();
            $prof = Study::profile();
            $tests = StudyTest::list();
            $next = array_values(array_filter($tests, fn($t) => $t['status'] !== 'fertig'));
            $nextBlock = Db::one("SELECT * FROM d3_study_blocks WHERE kind = 'test' AND status = 'geplant' AND day >= ? ORDER BY day LIMIT 1", [today()]);
            Http::json([
                'profile' => $prof, 'format' => Study::SUBTESTS, 'format_source' => Study::FORMAT_SOURCE, 'total_tasks' => Study::TOTAL_TASKS, 'net_minutes' => Study::NET_MINUTES,
                'forecast' => $prof['onboarding_done'] ? StudyTrack::forecast() : null,
                'today' => StudyPlan::day(today()), 'today_minutes' => StudyTrack::minutesOn(today()),
                'due' => StudyTrack::due()['count'], 'score' => StudyTrack::score(today()),
                'history' => Db::all('SELECT day, minutes, plan_minutes, score, forecast_low, forecast_mid, forecast_high FROM d3_study_daily WHERE day >= ? ORDER BY day', [now()->modify('-90 days')->format('Y-m-d')]),
                'next_test' => $nextBlock ? StudyPlan::presentBlock($nextBlock + ['item_title' => null, 'source_name' => null, 'link' => null]) : null,
                'open_tests' => $next, 'tests' => array_slice(array_values(array_filter($tests, fn($t) => $t['status'] === 'fertig')), 0, 20),
                'original_check' => StudyTrack::originalCheck(), 'week' => StudyPlan::week((new DateTimeImmutable('monday this week'))->format('Y-m-d')),
                'causes' => Study::CAUSES, 'kinds' => StudyPlan::KINDS, 'statuses' => Study::STATUS, 'item_kinds' => Study::ITEM_KINDS,
                'placement' => StudyTest::placement(), 'game' => $prof['onboarding_done'] ? StudyTrack::game() : null, 'pt' => PlacementTest::overview(),
            ]);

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

        case 'study_gate':
            Study::ensureTables();
            $pl = StudyTest::placement();
            $pf = Study::profile();
            Http::json(['onboarding_done' => (bool)$pf['onboarding_done'] && (int)$pf['goal_version'] >= 7, 'placement' => $pl, 'format' => Study::SUBTESTS, 'pt' => PlacementTest::overview()]);

        case 'study_profile':
            if ($method === 'POST') Study::saveProfile(Http::body());
            Http::json(['profile' => Study::profile(), 'coverage' => Study::coverage(), 'sources' => array_map(fn($x) => ['name' => $x['name'], 'label' => $x['label'], 'active' => $x['active']], Study::sources())]);

        case 'study_sources':
            Http::json(['sources' => Study::sources(), 'coverage' => Study::coverage(), 'pool' => StudyTest::pool(), 'format' => Study::SUBTESTS,
                'item_kinds' => Study::ITEM_KINDS, 'statuses' => Study::STATUS, 'photo_ok' => Ai::photosAllowed('toc_photo')]);

        case 'study_source_save':
            Http::json(Study::saveSource($post()));

        case 'study_source_delete':
            Study::deleteSource((int)($post()['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'study_item_save':
            Http::json(['item' => Study::saveItem($post())]);

        case 'study_item_delete':
            Study::deleteItem((int)($post()['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'study_item_state':
            $b = $post();
            StudyTrack::setItemState((int)($b['id'] ?? 0), isset($b['status']) ? (string)$b['status'] : null, isset($b['confidence']) ? (int)$b['confidence'] : null);
            Http::json(['ok' => true]);

        case 'study_import':
            $b = $post();
            Http::json(Study::importLines((int)($b['source_id'] ?? 0), (string)($b['text'] ?? '')));

        case 'study_photo':
            $b = $post();
            Http::json(Study::importPhoto((int)($b['source_id'] ?? 0), (string)($b['mime'] ?? ''), (string)($b['data'] ?? '')));

        case 'study_test_preview':
            Http::json(StudyTest::preview((string)($_GET['kind'] ?? 'einstufung')));

        case 'study_test_create':
            $b = $post();
            Http::json(StudyTest::create((string)($b['kind'] ?? ''), isset($b['day']) ? validDay($b['day']) : null));

        case 'study_test':
            Http::json(StudyTest::get((int)($_GET['id'] ?? 0)));

        case 'study_test_answer':
            $b = $post();
            StudyTest::answer((int)($b['id'] ?? 0), (int)($b['part'] ?? 0), (int)($b['task'] ?? 0), (array)($b['data'] ?? []));
            Http::json(['ok' => true]);

        case 'study_test_key':
            $b = $post();
            Http::json(StudyTest::applyKey((int)($b['id'] ?? 0), (int)($b['part'] ?? 0), (string)($b['key'] ?? '')));

        case 'study_test_finish':
            Http::json(StudyTest::finish((int)($post()['id'] ?? 0)));

        case 'study_test_cancel':
            StudyTest::cancel((int)($post()['id'] ?? 0));
            Http::json(['ok' => true]);

        case 'study_week':
            $monday = (new DateTimeImmutable(validDay($_GET['day'] ?? today())))->modify('monday this week')->format('Y-m-d');
            Http::json(StudyPlan::week($monday) + ['roadmap' => StudyPlan::roadmap()]);

        case 'study_generate':
            $b = $post();
            $monday = (new DateTimeImmutable(validDay($b['day'] ?? today())))->modify('monday this week')->format('Y-m-d');
            Http::json(StudyPlan::generateWeek($monday, isset($b['hours']) && $b['hours'] !== '' ? (float)$b['hours'] : null, !empty($b['force'])));

        case 'study_block_result':
            $b = $post();
            Http::json(StudyTrack::blockResult((int)($b['id'] ?? 0), $b));

        case 'study_block_move':
            $b = $post();
            Http::json(['block' => StudyPlan::moveBlock((int)($b['id'] ?? 0), (string)($b['day'] ?? ''), ($b['time'] ?? '') !== '' ? (string)$b['time'] : null, (string)($b['reason'] ?? ''))]);

        case 'study_block_test':
            Http::json(StudyPlan::startTestBlock((int)($post()['id'] ?? 0)));

        case 'study_session':
            $b = $post();
            Http::json(StudyTrack::addSession((string)($b['started_at'] ?? ''), (float)($b['minutes'] ?? 0), (string)($b['subtest'] ?? 'allg'),
                isset($b['item_id']) ? (int)$b['item_id'] : null, isset($b['block_id']) ? (int)$b['block_id'] : null, (string)($b['note'] ?? '')));

        case 'study_due':
            Http::json(StudyTrack::due() + ['causes' => Study::CAUSES]);

        case 'study_errors':
            Http::json(['errors' => StudyTrack::errors(($_GET['all'] ?? '') !== '1'), 'causes' => Study::CAUSES]);

        case 'study_error_review':
            $b = $post();
            StudyTrack::reviewError((int)($b['id'] ?? 0), !empty($b['ok']));
            Http::json(StudyTrack::due());

        case 'study_item_review':
            $b = $post();
            StudyTrack::reviewItem((int)($b['id'] ?? 0), (int)($b['confidence'] ?? 3));
            Http::json(StudyTrack::due());

        case 'study_error_add':
            $b = $post();
            StudyTrack::logError((string)($b['subtest'] ?? 'allg'), null, (string)($b['label'] ?? ''), (string)($b['ref'] ?? ''), (string)($b['cause'] ?? 'wissen'), (string)($b['note'] ?? ''));
            Http::json(['ok' => true]);

        case 'study_review':
            $period = ($_GET['period'] ?? 'week') === 'month' ? 'month' : 'week';
            $from = $period === 'week' ? (new DateTimeImmutable('monday this week'))->format('Y-m-d') : now()->format('Y-m-01');
            if (isset($_GET['from'])) $from = validDay($_GET['from']);
            $to = $period === 'week' ? (new DateTimeImmutable($from))->modify('+6 days')->format('Y-m-d') : (new DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
            Http::json(StudyTrack::review($from, $to) + ['period' => $period, 'body' => StudyTrack::bodyLink(), 'forecast' => StudyTrack::forecast()]);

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
            Http::json(WeekPlan::build(validDay($b['week'] ?? WeekPlan::nextMonday()), (float)($b['hours'] ?? 0)));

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

/** Lernen auf der Startseite: heutige Blöcke, fällige Wiederholungen, Ampel */
function studySummary(): ?array
{
    if (!Aggregator::hasTable('d3_study_sources')) return null;
    $p = Study::profile();
    if (!$p['onboarding_done']) return ['onboarding' => true];
    $f = StudyTrack::forecast();
    $next = Db::one("SELECT day, title FROM d3_study_blocks WHERE kind = 'test' AND status = 'geplant' AND day >= ? ORDER BY day LIMIT 1", [today()]);
    return ['onboarding' => false, 'blocks' => StudyPlan::day(today()), 'minutes' => StudyTrack::minutesOn(today()), 'due' => StudyTrack::due()['count'],
        'status' => $f['status'], 'low' => $f['low'], 'high' => $f['high'], 'target' => $f['target'], 'next_test' => $next];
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
    return [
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
        'study' => $isToday ? studySummary() : null,
        'nutrition' => $isToday ? (function () { try { return Nutrition::day(today()); } catch (Throwable $e) { return null; } })() : null,
        'week_planning' => $isToday && (int)now()->format('N') === 7 && Aggregator::hasTable('d3_week_plans')
            && !Db::value("SELECT week_start FROM d3_week_plans WHERE week_start = ? AND status = 'bestaetigt'", [(new DateTimeImmutable('monday next week'))->format('Y-m-d')]),
        'hr_intraday' => $hr5,
        'spark' => sparkSeries($day),
        'ai' => Ai::info(),
        'regenerations_left' => max(0, (int)cfg('max_regenerations_per_day', 3) - (int)($dec['revisions'] ?? 0)),
    ];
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
