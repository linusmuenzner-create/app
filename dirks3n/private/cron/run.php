<?php
/**
 * Cron-Aufgaben. Ein einziger Aufruf alle 5 Minuten genügt (cron-job.org oder ALL-INKL):
 *   https://dirks3n.munzner.net/cron.php?key=<cron_key>
 * Jede Aufgabe prüft selbst, ob sie gerade fällig ist (Fitbit schnell alle 5 Min., Fitbit komplett stündlich,
 * Lyfta alle 15 Min., Kalender stündlich, Erinnerungen, Monatsbericht, Aufräumen).
 * Läuft auch stündlich (dann eben seltener aktuell). Kommandozeile: php private/cron/run.php tick
 * Einzelne Aufgabe erzwingen: ?job=google | google_fast | garmin | body | lyfta | calendar | decision | habits | report | cleanup
 */
declare(strict_types=1);

if (PHP_SAPI === 'cli' && !function_exists('cfg')) {
    require dirname(__DIR__) . '/src/bootstrap.php';
}

/** Ist seit dem letzten Lauf dieser Aufgabe genug Zeit vergangen? (merkt sich den Zeitpunkt) */
function d3_due(string $task, int $minutes, bool $force = false): bool
{
    $last = Settings::get('cron_last_' . $task);
    if (!$force && $last && strtotime((string)$last) > time() - $minutes * 60 + 30) {
        return false;
    }
    Settings::set('cron_last_' . $task, now()->format('Y-m-d H:i:s'));
    return true;
}

function d3_run_cron(string $job): string
{
    @set_time_limit(150);
    $started = microtime(true);
    // Sperre: läuft schon ein Cron (z. B. ALL-INKL und cron-job.org gleichzeitig), sofort abbrechen statt doppelt zu arbeiten
    try {
        if ((int)Db::value("SELECT GET_LOCK('d3_cron', 0)") !== 1) return "Cron läuft bereits – dieser Aufruf wurde übersprungen.\n";
    } catch (Throwable $e) { /* ohne Sperre weiter */ }
    Migrate::run();
    $limit = (int)ini_get('max_execution_time');
    $budget = $limit > 0 ? max(15, $limit - 15) : 120;
    $timeLeft = fn() => $budget - (microtime(true) - $started);
    $job = $job === 'hourly' ? 'tick' : $job; // alter Name funktioniert weiter
    $all = $job === 'tick';
    $log = [];
    $hour = (int)now()->format('G');
    $day = today();
    $googleOk = GoogleAuth::configured() && (GoogleAuth::status()['status'] ?? '') === 'connected';

    // 1) Fitbit schnell (Puls, Schritte, Kalorien von heute) – alle 5 Minuten
    if ($googleOk && ($job === 'google_fast' || ($all && d3_due('google_fast', 5)))) {
        try {
            $r = GoogleHealth::syncFast(20);
            $log[] = 'Fitbit (schnell): ' . $r['message'] . " ({$r['requests']} Abrufe)";
        } catch (Throwable $e) {
            $log[] = 'Fitbit-Fehler: ' . $e->getMessage();
        }
    }

    // 2) Fitbit komplett inkl. Nachladen früherer Tage – stündlich (bzw. bei Webhook-Meldung)
    if ($googleOk && ($job === 'google' || ($all && $timeLeft() > 30 && (d3_due('google', 55) || Settings::get('google_dirty'))))) {
        try {
            Settings::set('google_dirty', false);
            $r = GoogleHealth::sync((int)max(10, min(40, $timeLeft() - 20)));
            $log[] = 'Fitbit: ' . $r['message'] . " ({$r['days']} Tage, {$r['requests']} Abrufe, Verlauf {$r['backfill']} %)";
        } catch (Throwable $e) {
            $log[] = 'Fitbit-Fehler: ' . $e->getMessage();
        }
    } elseif (!$googleOk && in_array($job, ['google', 'google_fast'], true)) {
        $log[] = 'Fitbit: nicht verbunden';
    }

    // 3) Lyfta – alle 15 Minuten (1 Anfrage; erstes Mal kompletter Verlauf)
    if (Lyfta::configured() && ($job === 'lyfta' || ($all && $timeLeft() > 15 && d3_due('lyfta', 15)))) {
        try {
            $r = Lyfta::sync(!Settings::get('lyfta_last_sync'));
            $log[] = 'Lyfta: ' . $r['message'];
        } catch (Throwable $e) {
            $log[] = 'Lyfta-Fehler: ' . $e->getMessage();
        }
    }

    // 3b) Garmin (offizielle API) – Update 15: tagsüber alle 5 min (live), stündlich 3 Tage, nachts 14 Tage, wöchentlich 90 Tage; Sperrdatei + Pause bei Überlastung
    if (class_exists('GarminSync') && GarminSync::configured() && ($job === 'garmin' || ($all && $timeLeft() > 20 && GarminSync::due()))) {
        try {
            $r = GarminSync::run((int)max(10, min(50, $timeLeft() - 10)));
            $log[] = 'Garmin: ' . $r['message'] . " ({$r['requests']} Abrufe)";
        } catch (Throwable $e) {
            $log[] = 'Garmin-Fehler: ' . $e->getMessage();
        }
    }
    // 3c) Tageskennzahlen für heute und gestern (alle 30 min, billig)
    // 3c) Update 15: Strava (alle 30 min, wenige Abrufe), Läufe zusammenführen, Lauf-Zonen neu schätzen (nach neuem Lauf, mind. wöchentlich)
    if (class_exists('Strava') && Strava::configured() && Strava::isConnected() && ($job === 'strava' || ($all && $timeLeft() > 15 && d3_due('strava', 30)))) {
        try { $r = Strava::sync(6); $log[] = 'Strava: ' . $r['message']; } catch (Throwable $e) { $log[] = 'Strava-Fehler: ' . $e->getMessage(); }
    }
    if (class_exists('Zonen') && ($job === 'zonen' || ($all && $timeLeft() > 12 && d3_due('zonen', 180)))) {
        try {
            Laeufe::autoMerge(Kern::addDays($day, -30));
            $lastRun = (string)Db::value("SELECT MAX(start_at) FROM d3_workouts WHERE category = 'cardio' AND distance_km > 0.3");
            $zs = (array)Settings::get('run_zones', []);
            if ($job === 'zonen' || $lastRun !== (string)Settings::get('zonen_last_run', '') || ($zs['last_est']['day'] ?? '') <= Kern::addDays($day, -7)) {
                $u = Zonen::update($day);
                Settings::set('zonen_last_run', $lastRun);
                $log[] = 'Lauf-Zonen: ' . ($u['applied'] ? count($u['applied']) . ' Wert(e) übernommen' : 'unverändert') . ($u['pending'] ? ', Vorschlag offen' : '');
            }
        } catch (Throwable $e) { $log[] = 'Lauf-Zonen-Fehler: ' . $e->getMessage(); }
    }
    // 3d) Update 15: Bereitschaft festhalten (gestern endgültig, heute vorläufig), Gewichte wöchentlich lernen, Vorschlag für heute
    if (class_exists('Bereitschaft') && ($job === 'bereitschaft' || ($all && $timeLeft() > 10 && d3_due('bereitschaft', 60)))) {
        try {
            Bereitschaft::forDay(Kern::addDays($day, -1)); Bereitschaft::forDay($day);
            if ($timeLeft() > 20) Bereitschaft::backfill($day, 180, 60);
            $l = Bereitschaft::learn($day);
            if ($l['done']) $log[] = 'Bereitschaft: Gewichte angepasst';
            if ($hour >= 5) Bereitschaft::suggestion($day);
        } catch (Throwable $e) { $log[] = 'Bereitschaft-Fehler: ' . $e->getMessage(); }
    }
    if (class_exists('Body') && ($job === 'body' || ($all && $timeLeft() > 8 && d3_due('body', 30)))) {
        try { Body::refreshDay($day); Body::refreshDay((new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d')); } catch (Throwable $e) { $log[] = 'Kennzahlen-Fehler: ' . $e->getMessage(); }
    }

    // 3d) Update 14: Befunde für heute und gestern (stündlich; Regeln ohne KI, gespeichert in d3_insights)
    if (class_exists('Insights') && Insights::available() && ($job === 'insights' || ($all && $timeLeft() > 8 && d3_due('insights', 55)))) {
        try {
            $n = Insights::compute((new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d')) . '/' . Insights::compute($day);
            if ($job === 'insights') $log[] = "Befunde (gestern/heute): $n";
        } catch (Throwable $e) { $log[] = 'Befunde-Fehler: ' . $e->getMessage(); }
    }

    // 4) Kalender – stündlich
    if (Settings::calendarUrls() && ($job === 'calendar' || ($all && $timeLeft() > 10 && d3_due('calendar', 55)))) {
        try {
            $log[] = 'Kalender: ' . Ics::syncAll()['message'];
        } catch (Throwable $e) {
            $log[] = 'Kalender-Fehler: ' . $e->getMessage();
        }
    }

    // 5) Tagesentscheidung – sobald Schlafdaten da sind (spätestens zur Deadline)
    if ($job === 'decision' || $all) {
      try {
        if (!Decision::get($day)) {
            $hasSleep = (Aggregator::dayValues($day)['sleep_min'] ?? 0) > 0;
            $deadline = (int)cfg('decision_deadline_hour', 10);
            if ($job === 'decision' || ($hasSleep && $hour >= 4) || $hour >= $deadline) {
                $d = Decision::make($day);
                $log[] = 'Entscheidung erstellt (' . $d['engine'] . '): ' . $d['kind'];
                if ($d['train'] && Lyfta::configured() && self_has_lyfta_items($d)) {
                    try {
                        $log[] = 'Lyfta-Vorlage: ' . Lyfta::pushPlan($day)['message'];
                    } catch (Throwable $e) {
                        $log[] = 'Lyfta-Vorlage-Fehler: ' . $e->getMessage();
                    }
                }
            } elseif ($job === 'decision') {
                $log[] = "Entscheidung: warte auf Schlafdaten (spätestens $deadline Uhr)";
            }
        }
      } catch (Throwable $e) {
        $log[] = 'Entscheidungs-Fehler: ' . $e->getMessage(); // die übrigen Aufgaben laufen trotzdem weiter
      }
    }

    // 5a) Vereinsplan: Pflicht-Einheiten ohne freies Zeitfenster innerhalb der Woche verschieben, Läufe zuordnen (stündlich)
    if (class_exists('ClubPlan') && ClubPlan::available() && ($job === 'club' || ($all && $timeLeft() > 10 && d3_due('club', 55)))) {
        try {
            foreach (ClubPlan::rebalance() as $c) $log[] = 'Vereinsplan: ' . $c['unit'] . ' ' . $c['from'] . ' → ' . ($c['to'] ?? 'kein Tag frei') . " ({$c['reason']})";
            if (method_exists('ClubPlan', 'matchRecent')) $log[] = 'Vereinsplan-Abgleich: ' . ClubPlan::matchRecent() . ' Vorschläge';
        } catch (Throwable $e) {
            $log[] = 'Vereinsplan-Fehler: ' . $e->getMessage();
        }
    }

    // 5b) Trainings der letzten Tage bewerten (stündlich, ohne KI)
    if ($job === 'rating' || ($all && $timeLeft() > 10 && d3_due('rating', 55))) {
        try {
            $log[] = 'Bewertungen: ' . Rating::rateRecent(3) . ' Trainings';
        } catch (Throwable $e) {
            $log[] = 'Bewertungs-Fehler: ' . $e->getMessage();
        }
    }

    // 5c) Sonntags-Planung (Erinnerung) und Lernplan (Verpasstes neu verteilen, Push vor Lerneinheiten)
    if ($job === 'study' || $job === 'weekplan' || ($all && $timeLeft() > 10)) {
        try {
            foreach (WeekPlan::cron() as $l) $log[] = $l;
            // Lernplan: Verpasstes neu verteilen (einmal am Tag oder nach Änderungen)
            if ($hour >= 4 && TmsPlan::available()) {
                $r = TmsPlan::ensureFresh();
                if ($r) $log[] = "Lernplan: {$r['sessions']} Einheiten verteilt ({$r['reason']})";
                // Update 11: tägliche Planprüfung (falls heute noch nicht beim Öffnen geschehen)
                if (class_exists('NwPlan') && NwPlan::enabled()) { $c = NwPlan::dailyCheck(); if ($c) $log[] = 'Planprüfung: ' . $c['status'] . ' – ' . mb_substr($c['summary'], 0, 120); }
                // Erinnerung kurz vor einer Lerneinheit
                if (WebPush::hasSubscriptions()) {
                    foreach (TmsPlan::day($day) as $s) {
                        if ($s['status'] !== 'geplant' || !$s['time'] || in_array($s['kind'], ['pause', 'fl_wieder'], true)) continue;
                        $ts = strtotime("$day {$s['time']}");
                        if (time() < $ts - 10 * 60 || time() > $ts + 5 * 60) continue;
                        $key = 'tms-' . $s['id'];
                        if (Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', [$key])) continue;
                        Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', [$key]);
                        WebPush::sendAll($s['title'], mb_substr($s['detail'], 0, 120), '#/lernen/einheit/' . $s['id'], $key);
                    }
                }
            }
        } catch (Throwable $e) {
            $log[] = 'Wochenplanungs-/Lernplan-Fehler: ' . $e->getMessage();
        }
    }

    // 5d) Update 10: Regelwerk – jeden Morgen ab 4 Uhr den Tag und die restliche Woche neu ordnen (keine Überschneidungen)
    if (class_exists('Scheduler') && Scheduler::available() && ($job === 'schedule' || ($all && $hour >= 4 && $timeLeft() > 10 && Settings::get('sched_morning') !== $day))) {
        try {
            Settings::set('sched_morning', $day);
            $sunday = (new DateTimeImmutable($day))->modify('sunday this week')->format('Y-m-d');
            $to = max($sunday, (new DateTimeImmutable($day))->modify('+2 days')->format('Y-m-d'));
            $ch = Scheduler::resolveRange($day, $to, 'Morgendliche Neuplanung');
            $open = count(Scheduler::openConflicts($day, $to));
            $log[] = 'Regelwerk: ' . count($ch) . ' Änderungen, ' . $open . ' offene Konflikte';
            if ($ch && WebPush::hasSubscriptions()) {
                $moved = array_filter($ch, fn($c) => $c['action'] !== 'konflikt');
                if ($moved) Notify::add('schedule', 'Planer hat ' . count($moved) . ' Block' . (count($moved) === 1 ? '' : 'e') . ' angepasst', mb_substr($moved[array_key_first($moved)]['title'] . ': ' . $moved[array_key_first($moved)]['reason'], 0, 180), '#/kalender', true);
            }
        } catch (Throwable $e) {
            $log[] = 'Regelwerk-Fehler: ' . $e->getMessage();
        }
    }

    // 5e) Update 10: Foto-Analyse – wartende Fotos auswerten (wenn wieder Gemini-Anfragen frei sind), alte Fotos löschen
    if (class_exists('PhotoCheck') && PhotoCheck::available() && ($job === 'photo' || $all) && $timeLeft() > 20) {
        try {
            $pc = PhotoCheck::cron();
            if ($pc['analysed'] || $pc['deleted']) $log[] = "Foto-Analyse: {$pc['analysed']} ausgewertet, {$pc['deleted']} Fotos gelöscht";
        } catch (Throwable $e) {
            $log[] = 'Foto-Analyse-Fehler: ' . $e->getMessage();
        }
    }

    // 5f) Update 11: Lernphase NW – Seitenzahlen der hochgeladenen Fotos lesen (Warteschlange mit Backoff)
    if (class_exists('NwUpload') && NwUpload::available() && ($job === 'nw' || $job === 'photo' || $all) && $timeLeft() > 20) {
        try {
            $nu = NwUpload::cron(min(40.0, $timeLeft() - 10));
            if (!empty($nu['read']) || !empty($nu['failed']) || !empty($nu['deleted'])) $log[] = "Lernphase-Fotos: {$nu['read']} Seitenzahlen gelesen, {$nu['failed']} Fehlversuche, {$nu['deleted']} alte Fotos gelöscht" . ($nu['note'] ? " ({$nu['note']})" : '');
        } catch (Throwable $e) {
            $log[] = 'Lernphase-Foto-Fehler: ' . $e->getMessage();
        }
        // Analyse der bestätigten Seiten (Lernziele, Inhalte, Karten, Prüfung)
        if (class_exists('NwAnalysis') && NwAnalysis::available() && $timeLeft() > 25) {
            try {
                $na = NwAnalysis::process(min(60.0, $timeLeft() - 10));
                if ($na['steps'] || $na['note']) $log[] = "Lernphase-Analyse: {$na['steps']} Schritte" . ($na['note'] ? " ({$na['note']})" : '');
            } catch (Throwable $e) {
                $log[] = 'Lernphase-Analyse-Fehler: ' . $e->getMessage();
            }
        }
    }

    // 6) Gewohnheiten: automatisch abhaken + Erinnerungen
    if (Habits::available() && ($job === 'habits' || $all)) {
        try {
            $n = Habits::autoComplete($day);
            $sent = Habits::sendReminders();
            if ($n || $sent || $job === 'habits') $log[] = "Gewohnheiten: $n automatisch erledigt, $sent Erinnerungen";
        } catch (Throwable $e) {
            $log[] = 'Gewohnheiten-Fehler: ' . $e->getMessage();
        }
    }
    // 6b) Termin-Erinnerungen (Kalender)
    try {
        $rem = Calendar::sendReminders();
        if ($rem) $log[] = "Termin-Erinnerungen: $rem";
    } catch (Throwable $e) { app_log('Termin-Erinnerungen: ' . $e->getMessage()); }

    // 7) Monatsbericht – am 1. ab 7 Uhr für den Vormonat (1 KI-Aufruf pro Monat)
    if (Habits::available() && ($job === 'report' || ($all && (int)now()->format('j') <= 3 && $hour >= 7))) {
        $month = now()->modify('first day of last month')->format('Y-m');
        try {
            $r = Habits::createReport($month, $job === 'report' && isset($_GET['force']));
            if ($r) $log[] = 'Monatsbericht ' . $r['label'] . ' erstellt';
            elseif ($job === 'report') $log[] = 'Monatsbericht: existiert schon oder keine Gewohnheiten';
        } catch (Throwable $e) {
            $log[] = 'Monatsbericht-Fehler: ' . $e->getMessage();
        }
    }

    // 8) Aufräumen – einmal pro Nacht ab 3 Uhr
    if ($job === 'cleanup' || ($all && $hour >= 3 && $hour < 5 && Settings::get('cron_cleanup_day') !== $day)) {
        Settings::set('cron_cleanup_day', $day);
        $lifetime = (int)cfg('session_days', 30) * 86400;
        $removed = 0;
        foreach (glob(D3_PRIVATE . '/sessions/sess_*') ?: [] as $f) {
            if (filemtime($f) < time() - $lifetime) {
                @unlink($f);
                $removed++;
            }
        }
        Db::run('DELETE FROM d3_login_attempts WHERE attempted_at < ?', [now()->modify('-1 day')->format('Y-m-d H:i:s')]);
        Db::run('DELETE FROM d3_sync_log WHERE received_at < ?', [now()->modify('-30 days')->format('Y-m-d H:i:s')]);
        Db::run('DELETE FROM d3_oauth_states WHERE created_at < ?', [now()->modify('-1 hour')->format('Y-m-d H:i:s')]);
        Db::run('DELETE FROM d3_push_sent WHERE sent_at < ?', [now()->modify('-14 days')->format('Y-m-d H:i:s')]);
        Db::run('DELETE FROM d3_notifications WHERE created_at < ? AND read_at IS NOT NULL', [now()->modify('-90 days')->format('Y-m-d H:i:s')]);
        // Minutenwerte nach 400 Tagen löschen (Tageswerte bleiben erhalten)
        Db::run('DELETE FROM d3_heart_rate WHERE ts < ?', [now()->modify('-400 days')->format('Y-m-d H:i:s')]);
        Db::run('DELETE FROM d3_intraday WHERE ts < ?', [now()->modify('-400 days')->format('Y-m-d H:i:s')]);
        if (Aggregator::hasTable('d3_garmin_fetch_log')) Db::run('DELETE FROM d3_garmin_fetch_log WHERE at_utc < UTC_TIMESTAMP() - INTERVAL 60 DAY');
        foreach (['app.log', 'php-error.log'] as $lf) {
            $p = D3_PRIVATE . '/logs/' . $lf;
            if (is_file($p) && filesize($p) > 2 * 1024 * 1024) {
                @rename($p, $p . '.old');
            }
        }
        $log[] = "Aufräumen: $removed alte Sitzungen entfernt";
    }

    if (!$log) $log[] = 'Nichts fällig';
    // Nur Läufe mit Inhalt protokollieren (sonst 288 Zeilen am Tag)
    if ($log !== ['Nichts fällig']) {
        Db::run('INSERT INTO d3_sync_log (kind, items, info) VALUES (?,?,?)', ['cron', 0, mb_substr(implode(' | ', $log), 0, 500)]);
    }
    Settings::set('cron_last_run', now()->format('Y-m-d H:i:s'));
    return implode("\n", $log) . "\n";
}

function self_has_lyfta_items(array $d): bool
{
    foreach ((array)($d['details']['session'] ?? []) as $s) {
        if (!empty($s['lyfta_id']) || !empty($s['lyfta_name'])) return true;
    }
    return false;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    echo d3_run_cron($argv[1] ?? 'tick');
}
