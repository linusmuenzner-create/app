<?php
/**
 * Update 16: Startseite und „Training heute“ – php private/tests/heute16.php
 * Läuft in einer Transaktion (am Ende zurückgerollt), echte Daten bleiben unberührt.
 * Geprüft:
 *  - automatische Erkennung erledigter Einheiten mit Garmin-, Strava- und Lyfta-Beispieldaten
 *  - Toleranzen: Dauer (mindestens die Hälfte), Zeitfenster (3 Stunden), falsche Art passt nicht
 *  - keine Doppelerkennung (ein Training zählt nur für eine Einheit, Garmin + Strava desselben Laufs = ein Training)
 *  - falsche Zuordnung korrigierbar (anderes Training, keins, wieder automatisch)
 *  - Pflicht-Einheit (Vereinsplan) bleibt unverändert, Fußball-Termin aus dem Kalender zählt als geplant
 *  - Startseite: Reihenfolge der Blöcke, Wochenleiste Mo bis So, Kacheln ohne Daten = null (nichts erfunden)
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };

Rating::ensureTable();
Db::begin();
try {
    $day = '2027-01-06'; // Mittwoch, keine echten Daten
    Db::run('DELETE FROM d3_workouts WHERE start_at BETWEEN ? AND ?', ["$day 00:00:00", "$day 23:59:59"]);
    Db::run('DELETE FROM d3_plan_extra WHERE day = ?', [$day]);
    Db::run("DELETE FROM d3_calendar_events WHERE start_at BETWEEN ? AND ?", ["$day 00:00:00", "$day 23:59:59"]);
    $plan = function (string $kind, int $min, string $intensity = 'mittel') use ($day): int {
        Db::run("INSERT INTO d3_plan_extra (day, origin, plan_json) VALUES (?, 'coach', ?)", [$day, json_encode(['train' => true, 'kind' => $kind, 'focus' => '', 'intensity' => $intensity, 'duration_min' => $min], JSON_UNESCAPED_UNICODE)]);
        return (int)Db::pdo()->lastInsertId();
    };
    $wo = function (string $src, string $act, string $cat, string $start, int $min, ?float $km = null, ?int $hr = null) use ($day): int {
        Db::run('INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, distance_km, avg_hr, load_score) VALUES (?,?,?,?,?,?,?,?,?)',
            [$src, $act, $cat, "$day $start:00", date('Y-m-d H:i:s', strtotime("$day $start:00") + $min * 60), $min, $km, $hr, 50]);
        return (int)Db::pdo()->lastInsertId();
    };

    // --- Fall 1: Lauf geplant, Garmin und Strava liefern denselben Lauf
    $pRun = $plan('Lauf', 45);
    $g = $wo('garmin', 'Laufen', 'cardio', '07:10', 46, 8.1, 148);
    $s = $wo('strava', 'Run', 'cardio', '07:11', 46, 8.1, 149);
    $r = TrainToday::forDay($day);
    $u = $r['units'][0] ?? null;
    $t('Lauf automatisch erkannt', $u && $u['done'] && $u['how'] === 'automatisch');
    $t('Garmin + Strava = ein Training (keine Doppelerkennung)', count($r['choices']) === 1 && count($r['extra']) === 0, json_encode($r['choices']));
    $t('Auswertung: Dauer, Puls, Quelle', $u && $u['result']['duration_min'] === 46 && (int)$u['result']['avg_hr'] >= 148 && $u['result']['source'] !== '');

    // --- Fall 2: Kraft geplant, Lyfta-Training kommt
    $pKraft = $plan('Kraft', 50);
    $l = $wo('lyfta', 'Oberkörper (Lyfta)', 'strength', '18:00', 55);
    $r = TrainToday::forDay($day);
    $byKind = []; foreach ($r['units'] as $x) $byKind[$x['kind']] = $x;
    $t('Kraft durch Lyfta erkannt', !empty($byKind['Kraft']['done']) && (int)$byKind['Kraft']['workout_id'] === $l);
    $t('Lauf bleibt dem Lauf zugeordnet', (int)$byKind['Lauf']['workout_id'] !== $l);

    // --- Fall 3: Toleranz Dauer – zu kurzes Training zählt nicht
    $pMob = $plan('Yoga/Mobilität', 40);
    $wo('garmin', 'Yoga', 'mobility', '21:00', 12);
    $r = TrainToday::forDay($day);
    $mob = array_values(array_filter($r['units'], fn($x) => $x['kind'] === 'Yoga/Mobilität'))[0];
    $t('Zu kurz (12 von 40 min) = nicht erledigt', !$mob['done']);
    $t('Zu kurzes Training steht unter „zusätzlich“', count($r['extra']) === 1);

    // --- Fall 4: falsche Art passt nicht
    $t('Kraft-Training passt nicht zu Lauf', TrainToday::fit(['kind' => 'Lauf', 'duration_min' => 30, 'time' => null], ['category' => 'strength', 'activity' => 'Kraft', 'duration_min' => 40, 'start' => '10:00']) === null);
    // Zeitfenster
    $t('Zeitfenster 3 h: 2 h daneben passt', TrainToday::fit(['kind' => 'Lauf', 'duration_min' => 30, 'time' => '08:00'], ['category' => 'cardio', 'type' => 'run', 'activity' => 'Laufen', 'duration_min' => 30, 'start' => '10:00']) !== null);
    $t('Zeitfenster 3 h: 5 h daneben passt nicht', TrainToday::fit(['kind' => 'Lauf', 'duration_min' => 30, 'time' => '08:00'], ['category' => 'cardio', 'type' => 'run', 'activity' => 'Laufen', 'duration_min' => 30, 'start' => '13:00']) === null);
    $t('Dauer-Toleranz: genau die Hälfte reicht', TrainToday::fit(['kind' => 'Kraft', 'duration_min' => 60, 'time' => null], ['category' => 'strength', 'activity' => 'Kraft', 'duration_min' => 30, 'start' => '10:00']) !== null);

    // --- Fall 5: zwei Läufe geplant, nur ein Lauf da -> nur einer erledigt
    $plan('Lauf', 30);
    $r = TrainToday::forDay($day);
    $runs = array_values(array_filter($r['units'], fn($x) => $x['kind'] === 'Lauf'));
    $t('Zwei Läufe geplant, ein Lauf da: nur einer erledigt', count($runs) === 2 && count(array_filter($runs, fn($x) => $x['done'])) === 1);
    $ids = array_filter(array_map(fn($x) => $x['workout_id'], $r['units']));
    $t('Kein Training doppelt zugeordnet', count($ids) === count(array_unique($ids)));

    // --- Fall 6: Korrektur
    $uidRun = $byKind['Lauf']['uid'];
    $r = TrainToday::assign($day, $uidRun, 0);
    $x = array_values(array_filter($r['units'], fn($u) => $u['uid'] === $uidRun))[0];
    $t('Korrektur „nicht erledigt“ wirkt', !$x['done'] && $x['how'] === 'gelöst');
    $r = TrainToday::assign($day, $uidRun, -1);
    $x = array_values(array_filter($r['units'], fn($u) => $u['uid'] === $uidRun))[0];
    $t('Korrektur „wieder automatisch“ wirkt', $x['done'] && $x['how'] === 'automatisch');
    $r = TrainToday::assign($day, $byKind['Kraft']['uid'], $g);
    $k = array_values(array_filter($r['units'], fn($u) => $u['kind'] === 'Kraft'))[0];
    $t('Eigene Zuordnung gilt vor der Automatik', (int)$k['workout_id'] === $g && $k['how'] === 'du');
    $ids = array_filter(array_map(fn($x) => $x['workout_id'], $r['units']));
    $t('Nach eigener Zuordnung weiter keine Doppelung', count($ids) === count(array_unique($ids)));
    $bad = false; try { TrainToday::assign($day, $uidRun, 999999999); } catch (InvalidArgumentException $e) { $bad = true; }
    $t('Fremdes Training wird abgelehnt', $bad);

    // --- Fall 7: Fußball-Termin aus dem Kalender
    Db::run("INSERT INTO d3_calendar_events (uid, origin, title, category, start_at, end_at, all_day) VALUES ('test-fb-1','app','Fußballtraining','football_training',?,?,0)", ["$day 19:00:00", "$day 20:30:00"]);
    $wo('garmin', 'Fußball', 'cardio', '19:05', 85, null, 150);
    $r = TrainToday::forDay($day);
    $fb = array_values(array_filter($r['units'], fn($x) => $x['kind'] === 'Fußball'))[0] ?? null;
    $t('Fußball-Termin zählt als geplant und wird erkannt', $fb && $fb['done']);

    // --- Fall 8: Pflicht-Einheit bleibt unverändert
    if (ClubPlan::available()) {
        $unit = Db::one("SELECT id, day FROM d3_duty_units WHERE duty = 1 ORDER BY day LIMIT 1");
        if ($unit) {
            $before = Db::one('SELECT day, unit_key, duty, planned_day, variant FROM d3_duty_units WHERE id = ?', [$unit['id']]);
            TrainToday::forDay($unit['day']);
            $after = Db::one('SELECT day, unit_key, duty, planned_day, variant FROM d3_duty_units WHERE id = ?', [$unit['id']]);
            $t('Pflicht-Einheit: Tag, Inhalt und Pflicht unverändert', $before == $after);
        } else $t('Pflicht-Einheit (keine im Test vorhanden, übersprungen)', true);
    }

    // --- Startseite
    $h = Home::get($day);
    $t('Startseite: Wochenleiste Mo bis So', count($h['week']) === 7 && $h['week'][0]['wd'] === 'Mo' && $h['week'][6]['wd'] === 'So');
    $t('Startseite: Tag mit Training ist „erledigt“', (bool)array_values(array_filter($h['week'], fn($w) => $w['day'] === $day))[0]['done']);
    $t('Startseite: sechs Kacheln in fester Reihenfolge', array_column($h['tiles'], 'name') === ['Schlaf', 'HRV', 'Ruhepuls', 'Belastung', 'Stress', 'Schritte']);
    $noData = array_filter($h['tiles'], fn($x) => $x['value'] === null);
    $t('Startseite: Kachel ohne Wert hat keinen Text (nichts erfunden)', !array_filter($noData, fn($x) => $x['text'] !== null || ($x['cmp'] !== null && $x['cmp'] !== '')));
    $t('Startseite: Bereitschaft ohne Daten = Unvollständig, keine Zahl', $h['readiness']['score'] === null ? $h['readiness']['incomplete'] === true : is_int($h['readiness']['score']));
    $t('Startseite: Habits und Kalender vorhanden', isset($h['habits']['items'], $h['agenda']['items']));
    $t('Startseite: keine Hinweise an anderen Tagen', $h['alerts'] === []);
    $js = file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/home.js');
    $t('Startseite: Blöcke in fester Reihenfolge (1 bis 5)', (bool)preg_match('/block1\(d\)\}\$\{block2\(d\)\}.*block3\(d\)\}\$\{block4\(d\)\}.*block5\(d\)/', $js));
} finally {
    Db::rollBack();
}
echo PHP_EOL . "$ok/$all bestanden" . PHP_EOL;
exit($ok === $all ? 0 : 1);
