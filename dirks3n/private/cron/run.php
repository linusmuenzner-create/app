<?php
/**
 * Cron-Aufgaben. Ein einziger Aufruf alle 5 Minuten genügt (cron-job.org oder ALL-INKL):
 *   https://dirks3n.munzner.net/cron.php?key=<cron_key>
 * Jede Aufgabe prüft selbst, ob sie gerade fällig ist (Fitbit schnell alle 5 Min., Fitbit komplett stündlich,
 * Lyfta alle 15 Min., Kalender stündlich, Erinnerungen, Monatsbericht, Aufräumen).
 * Läuft auch stündlich (dann eben seltener aktuell). Kommandozeile: php private/cron/run.php tick
 * Einzelne Aufgabe erzwingen: ?job=google | google_fast | lyfta | calendar | decision | habits | report | cleanup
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

    // 5c) Lernen (TMSnat): morgens Plan anpassen, Sonntags-Erinnerung, Montag Woche planen, Erinnerungen, Wochenreview
    if (Aggregator::hasTable('d3_study_sources') && ($job === 'study' || ($all && $timeLeft() > 10))) {
        try {
            if (Study::profile()['onboarding_done']) {
                if ($job === 'study' || ($hour >= 5 && Settings::get('study_adapt_day') !== $day)) {
                    Settings::set('study_adapt_day', $day);
                    $a = StudyPlan::adaptDay($day);
                    StudyTrack::updateForecast();
                    if ($a) $log[] = 'Lernplan: ' . implode('; ', $a);
                }
                foreach (WeekPlan::cron() as $l) $log[] = $l;
                // Push kurz vor einem Lernblock bzw. abends vor einem Test
                if (WebPush::hasSubscriptions()) {
                    foreach (Db::all("SELECT * FROM d3_study_blocks WHERE day = ? AND status = 'geplant' AND start_time IS NOT NULL", [$day]) as $b) {
                        $ts = strtotime("$day {$b['start_time']}");
                        if (time() >= $ts - 10 * 60 && time() <= $ts + 5 * 60) {
                            $key = 'study-' . $b['id'];
                            if (!Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', [$key])) {
                                Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', [$key]);
                                WebPush::sendAll($b['title'], mb_substr($b['instruction'], 0, 120), '#/lernen', $key);
                            }
                        }
                    }
                    $tomorrowTest = Db::one("SELECT * FROM d3_study_blocks WHERE day = ? AND kind = 'test' AND status = 'geplant'", [now()->modify('+1 day')->format('Y-m-d')]);
                    if ($tomorrowTest && $hour >= 19 && !Db::value('SELECT sent_key FROM d3_push_sent WHERE sent_key = ?', ['studytest-' . $tomorrowTest['id']])) {
                        Db::run('INSERT IGNORE INTO d3_push_sent (sent_key) VALUES (?)', ['studytest-' . $tomorrowTest['id']]);
                        Notify::add('info', 'Morgen: ' . $tomorrowTest['title'], 'Früh schlafen, Material bereitlegen, Handy weg während des Tests.', '#/lernen', true);
                    }
                }
                // Sonntag Abend: Wochenreview
                if ((int)now()->format('N') === 7 && $hour >= 18 && Settings::get('study_review_week') !== $day) {
                    Settings::set('study_review_week', $day);
                    $mon = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
                    if (Db::value('SELECT week_start FROM d3_study_weeks WHERE week_start = ?', [$mon])) {
                        $r = StudyPlan::weeklyReview($mon);
                        Notify::add('info', 'Lern-Wochenreview', round($r['done_min'] / 60, 1) . ' von ' . round($r['plan_min'] / 60, 1) . ' h gelernt · Prognose ' . $r['forecast']['low'] . '–' . $r['forecast']['high'] . ' von 156', '#/lernen/auswertung');
                    }
                }
            }
        } catch (Throwable $e) {
            $log[] = 'Lern-Fehler: ' . $e->getMessage();
        }
    }

    // 6) Gewohnheiten: automatisch abhaken + Erinnerungen
    if (Habits::available() && ($job === 'habits' || $all)) {
        $n = Habits::autoComplete($day);
        $sent = Habits::sendReminders();
        if ($n || $sent || $job === 'habits') $log[] = "Gewohnheiten: $n automatisch erledigt, $sent Erinnerungen";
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
