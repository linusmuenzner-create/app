<?php
/**
 * Körper-Tests (Update 13, Teil A3–A5): php private/tests/body.php
 * FIT-Leser, CSV-Import, Garmin-Abruf (nachgebauter Server: inkrementell, idempotent, 429-Pause, Sperre),
 * Normalwerte, Bereitschaft, Schlafschuld, fehlende Tage, Fitness-Alter, KI-Filter, Kurzbefehl-Token.
 * Läuft in einer Transaktion – danach ist alles zurückgerollt.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/GarminMock.php';
Migrate::run();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };
$throws = function (callable $f, string $needle = ''): bool { try { $f(); return false; } catch (Throwable $e) { return $needle === '' || str_contains($e->getMessage(), $needle); } };

Db::begin();
try {
    $profile = Settings::get('profile', null);
    Db::run("DELETE FROM d3_health_samples WHERE start_at >= '2027-02-01'");
    Db::run("DELETE FROM d3_workouts WHERE start_at >= '2027-02-01'");
    Db::run("DELETE FROM d3_daily_metrics WHERE day >= '2027-02-01'");

    // ---------------------------------------------------------------- FIT
    $ts = strtotime('2027-03-02 17:30:00 Europe/Berlin') - FitParser::FIT_EPOCH;
    $fit = FitParser::build([
        [0, [[0, 0x00, 4], [4, 0x86, $ts]]],                                                     // file_id: Aktivität
        [20, [[253, 0x86, $ts], [3, 0x02, 120]]], [20, [[253, 0x86, $ts + 60], [3, 0x02, 150]]],  // Messpunkte
        [18, [[253, 0x86, $ts + 2700], [2, 0x86, $ts], [7, 0x86, 2700000], [9, 0x86, 750000], [11, 0x84, 610], [5, 0x00, 1], [6, 0x00, 0], [16, 0x02, 148], [17, 0x02, 176]]],
    ]);
    $p = FitParser::parse($fit);
    $t('FIT: Kopf, Definitionen und Daten werden gelesen', isset($p['messages'][18][0]) && count($p['messages'][20]) === 2);
    $a = FitParser::activity($fit)[0];
    $t('FIT: Laufen, 45 min, 7,5 km, 610 kcal, Ø-Puls 148', $a['activity'] === 'Laufen' && $a['duration_min'] == 45.0 && $a['distance_km'] == 7.5 && $a['energy_kcal'] == 610 && $a['avg_hr'] == 148, json_encode($a));
    $bad = $fit; $bad[20] = chr(ord($bad[20]) ^ 0xFF);
    $t('FIT: beschädigte Datei (Prüfsumme) wird abgelehnt', $throws(fn() => FitParser::parse($bad), 'beschädigt'));
    $t('FIT: abgeschnittene Datei wird abgelehnt', $throws(fn() => FitParser::parse(substr($fit, 0, 30)), 'unvollständig'));
    $t('FIT: andere Datei wird abgelehnt', $throws(fn() => FitParser::parse(str_repeat('x', 40)), 'keine FIT'));
    $comp = FitParser::build([[20, [[253, 0x86, 1000], [3, 0x02, 100]]]]);
    // komprimierter Zeitstempel: Kopf 0x80 | lokal 0 | Versatz 5 → 1000 & ~31 + 5 = 997 → +32 = 1029
    $body = substr($comp, 12, -2) . chr(0x80 | 5) . pack('V', 0xFFFFFFFF) . chr(110);   // Zeitstempel-Feld ungültig → kommt aus dem Kopf
    $file = chr(12) . chr(0x20) . pack('v', 2132) . pack('V', strlen($body)) . '.FIT' . $body; $file .= pack('v', FitParser::crc($file));
    $pc = FitParser::parse($file)['messages'][20];
    $t('FIT: komprimierte Zeitstempel', ($pc[1][253] ?? null) === 1029 && ($pc[1][3] ?? null) === 110, json_encode($pc));
    $r1 = HealthImport::importFit($fit, 'lauf.fit');
    $r2 = HealthImport::importFit($fit, 'lauf.fit');
    $n = (int)Db::value("SELECT COUNT(*) FROM d3_workouts WHERE start_at = '2027-03-02 17:30:00'");
    $t('FIT-Import: Training gespeichert, zweimal importiert = einmal vorhanden', $r1['workouts'] === 1 && $n === 1, "n=$n");

    // ---------------------------------------------------------------- CSV
    $csv = "Aktivitätstyp;Datum;Favorit;Titel;Distanz;Kalorien;Zeit;Ø Herzfrequenz\nKrafttraining;2027-03-03 18:00:00;false;Gym;0,00;350;01:05:00;112\nLaufen;03.03.2027 07:10;false;Morgen;5,20;380;00:28:30;151\n";
    $c = HealthImport::importCsv($csv, 'Activities.csv');
    $t('CSV (Garmin Connect, deutsch, Semikolon): 2 Trainings', $c['workouts'] === 2 && !$c['errors'], json_encode($c));
    $run = Db::one("SELECT * FROM d3_workouts WHERE start_at = '2027-03-03 07:10:00'");
    $t('CSV: Dauer 28,5 min, 5,2 km, Puls 151', $run && (float)$run['duration_min'] == 28.5 && (float)$run['distance_km'] == 5.2 && (float)$run['avg_hr'] == 151);
    $day = "Datum,Schritte,Ruhepuls,HRV,Schlaf_h\n2027-03-04,9000,51,,7.5\n2027-03-05,,53,60,\n";
    $d = HealthImport::importCsv($day, 'tage.csv');
    $t('Tages-CSV: leere Zellen werden NICHT als 0 gespeichert', Db::value("SELECT COUNT(*) FROM d3_health_samples WHERE source = 'garmin_csv' AND metric = 'steps' AND start_at LIKE '2027-03-05%'") == 0 && $d['samples'] === 5, json_encode($d));
    $t('Tages-CSV: Schlaf zählt zum Aufwach-Tag', (float)(Aggregator::dayValues('2027-03-04')['sleep_min'] ?? 0) == 450.0, json_encode(Aggregator::dayValues('2027-03-04')));
    $t('CSV ohne Datumsspalte: verständliche Meldung', $throws(fn() => HealthImport::importCsv("a,b\n1,2", 'x.csv'), 'Datum'));
    $t('Zahlen: 1.234,5 / 1,234.5 / 7,5 / --', HealthImport::number('1.234,5') == 1234.5 && HealthImport::number('1,234.5') == 1234.5 && HealthImport::number('7,5') == 7.5 && HealthImport::number('--') === null);

    // ---------------------------------------------------------------- Garmin-Abruf mit nachgebautem Server
    $m = new GarminMock();
    Garmin::$transport = $m; $waits = [];
    Garmin::$sleeper = function ($s) use (&$waits) { $waits[] = $s; };
    Garmin::saveKey(GarminMock::KEY, null);
    Garmin::importSpec($m->spec(), 'spec.json');
    $cfg = Garmin::config();
    foreach ($cfg['endpoints'] as &$e) { $e['max_days'] = $e['path'] === '/dailies' ? 7 : 1; if ($e['path'] === '/stress' || $e['path'] === '/profile') $e['enabled'] = false; }
    unset($e);
    Settings::set('garmin_cfg', $cfg);
    Settings::set('garmin_sync_state', null);
    $t('Abruf eingerichtet', GarminSync::configured());
    $s1 = GarminSync::run(100, '2027-03-10');
    $steps = (float)Db::value("SELECT value FROM d3_health_samples WHERE source = 'garmin' AND metric = 'steps' AND start_at = '2027-03-08 00:00:00'");
    $t('Erster Abruf: 30 Tage, Schritte/Ruhepuls/HRV gespeichert', $s1['ok'] && $steps == 8000.0 && Db::value("SELECT COUNT(*) FROM d3_health_samples WHERE source='garmin' AND metric='hrv'") >= 28, $s1['message']);
    $cnt = (int)Db::value("SELECT COUNT(*) FROM d3_health_samples WHERE source = 'garmin'");
    $calls = count($m->calls);
    $s2 = GarminSync::run(100, '2027-03-10');
    $t('Zweiter Abruf: nur die letzten Tage (inkrementell)', count($m->calls) - $calls < 12, (string)(count($m->calls) - $calls));
    $t('Zweiter Abruf: keine doppelten Werte (idempotent)', (int)Db::value("SELECT COUNT(*) FROM d3_health_samples WHERE source = 'garmin'") === $cnt);
    $t('Ampel grün nach Erfolg', GarminSync::light()['color'] === 'gruen');
    $t('Fitbit/Google tritt hinter Garmin zurück (Quellen-Rangfolge)', Aggregator::bestSource(['google', 'garmin', 'apple']) === 'garmin' && Aggregator::bestSource(['apple']) === null);
    // 429: höchstens 3 Versuche, dann Pause
    $m->script['/dailies'] = [[429, '{}', ['retry-after' => '1']], [429, '{}', []], [429, '{}', []]];
    $waits = [];
    $s3 = GarminSync::run(100, '2027-03-11');
    $st = GarminSync::state();
    $t('429: drei Versuche, dann Pause (Backoff)', !$s3['ok'] && count($waits) === 2 && !empty($st['backoff_until']) && $st['fails'] === 1, json_encode([$waits, $st['backoff_until'] ?? null]));
    $t('Während der Pause: kein neuer Abruf fällig', !GarminSync::due());
    $t('Ampel gelb während der Pause', GarminSync::light()['color'] === 'gelb');
    $st['backoff_until'] = null; Settings::set('garmin_sync_state', $st);
    // Sperre
    $h = fopen(D3_PRIVATE . '/cache/garmin-sync.lock', 'c'); flock($h, LOCK_EX);
    $s4 = GarminSync::run(10, '2027-03-11');
    flock($h, LOCK_UN); fclose($h);
    $t('Sperrdatei: zweiter gleichzeitiger Lauf wird übersprungen', str_contains($s4['message'], 'läuft bereits'));
    $t('Zeitplan: tagsüber 15 min, nachts 60 min', (function () { $st = GarminSync::state(); $st['last_try'] = '2027-03-11 10:00:00'; Settings::set('garmin_sync_state', $st);
        return !GarminSync::due(new DateTimeImmutable('2027-03-11 10:10:00')) && GarminSync::due(new DateTimeImmutable('2027-03-11 10:15:00')) && !GarminSync::due(new DateTimeImmutable('2027-03-12 02:00:00')) === false; })());
    $st = GarminSync::state(); $st['last_try'] = '2027-03-12 01:30:00'; Settings::set('garmin_sync_state', $st);
    $t('Nachts: nach 30 min noch nicht fällig', !GarminSync::due(new DateTimeImmutable('2027-03-12 02:00:00')) && GarminSync::due(new DateTimeImmutable('2027-03-12 02:30:00')));
    $map = GarminSync::map('sleep', ['calendarDate' => '2027-03-05', 'sleepLevelsMap' => ['deep' => [['startTimeInSeconds' => strtotime('2027-03-05 01:00 Europe/Berlin'), 'endTimeInSeconds' => strtotime('2027-03-05 02:00 Europe/Berlin')]], 'light' => [['startTimeInSeconds' => strtotime('2027-03-04 23:30 Europe/Berlin'), 'endTimeInSeconds' => strtotime('2027-03-05 01:00 Europe/Berlin')]]]], '2027-03-05');
    $t('Schlafphasen: Zeiten in Ortszeit, leichter Schlaf = core', $map[0][0]['start'] === '2027-03-05 01:00:00' && $map[0][1]['text'] === 'core', json_encode($map[0]));
    Garmin::$transport = null; Garmin::$sleeper = null;

    // ---------------------------------------------------------------- Normalwerte, Bereitschaft, Schlafschuld
    Db::run("DELETE FROM d3_daily_metrics WHERE day BETWEEN '2027-04-01' AND '2027-05-10'");
    $ins = function (string $d, string $m, float $v) { Db::run('INSERT INTO d3_daily_metrics (day, metric, value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$d, $m, $v]); };
    for ($i = 0; $i < 13; $i++) { $d = date('Y-m-d', strtotime("2027-04-01 +$i days")); $ins($d, 'hrv', 60); $ins($d, 'resting_hr', 50); $ins($d, 'sleep_min', 480); $ins($d, 'steps', 9000); }
    $b13 = Body::baselines('2027-04-14');
    $t('Normalwert erst ab 14 Tagen (13 Tage → keiner)', $b13['hrv']['value'] === null && $b13['hrv']['n'] === 13);
    $ins('2027-04-14', 'hrv', 62); $ins('2027-04-14', 'resting_hr', 50); $ins('2027-04-14', 'sleep_min', 480); $ins('2027-04-14', 'steps', 9000);
    $b14 = Body::baselines('2027-04-15');
    $t('Ab 14 Tagen: Median der Vortage', $b14['hrv']['value'] == 60.0 && $b14['hrv']['n'] === 14);
    $ins('2027-04-15', 'hrv', 48); $ins('2027-04-15', 'resting_hr', 56); $ins('2027-04-15', 'sleep_min', 330);
    $r = Body::readiness('2027-04-15');
    $t('Schlechte Nacht: Bereitschaft niedrig mit Gründen', $r['score'] !== null && $r['score'] < 50 && count($r['reasons']) >= 3, json_encode([$r['score'], array_column($r['reasons'], 'text')], JSON_UNESCAPED_UNICODE));
    $t('Empfehlung ändert den Plan nicht', str_contains($r['recommendation']['text'], 'Plan bleibt unverändert'));
    $t('Bereitschaft ist als Schätzung gekennzeichnet', str_contains($r['disclaimer'], 'keine medizinische Beratung'));
    $ins('2027-04-16', 'hrv', 63); $ins('2027-04-16', 'resting_hr', 49); $ins('2027-04-16', 'sleep_min', 500);
    $t('Gute Nacht: Bereitschaft hoch', (Body::readiness('2027-04-16')['score'] ?? 0) >= 70);
    // fehlende Tage zählen nicht als 0
    Db::run("DELETE FROM d3_daily_metrics WHERE day IN ('2027-04-10','2027-04-11','2027-04-12') AND metric = 'sleep_min'");
    $debt = Body::sleepDebt('2027-04-16', Aggregator::series('2027-04-01', '2027-04-16', ['sleep_min']));
    $t('Schlafschuld: fehlende Nächte zählen nicht als 0', $debt['missing'] === 3 && $debt['nights'] === 11 && $debt['minutes'] === 130, json_encode($debt, JSON_UNESCAPED_UNICODE));
    $t('Ohne Daten: keine Bereitschaft (nichts erfunden)', Body::readiness('2027-06-20')['score'] === null);
    $t('Median', Body::median([3, 1, 2]) == 2.0 && Body::median([4, 1, 2, 3]) == 2.5 && Body::median([]) === null);
    $t('Muster Lernen/Schlaf erst ab 14 Punkten', Body::learnSleepPattern('2027-04-16')['ready'] === false);

    // ---------------------------------------------------------------- Fitness-Alter
    Settings::set('profile', array_merge(Settings::profile(), ['birth_year' => null]));
    $t('Fitness-Alter ohne Profil: nichts geschätzt', Body::fitnessAge('2027-04-16')['ready'] === false);
    Settings::set('profile', array_merge(Settings::profile(), ['birth_year' => 2007, 'sex' => 'm', 'height_cm' => 190, 'weight_kg' => 81]));
    $ins('2027-04-10', 'vo2max', 47.7);
    $fa = Body::fitnessAge('2027-04-16');
    $vo = array_values(array_filter($fa['estimates'], fn($e) => $e['method'] === 'VO2max-Normtabelle'))[0] ?? null;
    $t('VO2max 47,7 (Mann) → Normtabelle etwa 45 Jahre', $vo && $vo['age'] === 45, json_encode($fa, JSON_UNESCAPED_UNICODE));
    $t('Fitness-Alter als Spanne mit zwei Methoden', $fa['ready'] && count($fa['estimates']) >= 2 && $fa['low'] <= $fa['high']);
    $ins('2027-04-12', 'fitness_age', 24);
    $fa2 = Body::fitnessAge('2027-04-16');
    $t('Garmin-Wert wird genutzt, wenn vorhanden', $fa2['estimates'][0]['method'] === 'Garmin' && $fa2['estimates'][0]['age'] === 24);
    $t('Normtabelle: sehr hohe VO2max → Rand „unter 25“', Body::ageForVo2(60, 'm')['bound'] === 'unter');
    $t('Formel (Jackson 1990) liefert plausible VO2max', ($v = Body::vo2Formula(20, 'm', 22.4, 200)) > 45 && $v < 70, (string)$v);

    // ---------------------------------------------------------------- KI-Freigabe
    Settings::set('ai_health_ok', false);
    $ctx = ['readiness' => ['score' => 40, 'facts' => ['hrv' => 48]], 'trends' => ['hrv' => 1], 'yesterday' => ['steps' => 9000], 'recent_workouts' => [['activity' => 'Laufen', 'avg_hr' => 150]], 'goals' => ['x']];
    $f = Body::filterForAi($ctx);
    $t('KI-Schalter aus (Standard): keine Gesundheitswerte an die KI', is_string($f['readiness']) && !isset($f['trends']) && !isset($f['yesterday']) && !isset($f['recent_workouts'][0]['avg_hr']) && $f['goals'] === ['x']);
    Settings::set('ai_health_ok', true);
    $f2 = Body::filterForAi($ctx);
    $t('KI-Schalter an: nur gerundete Wochenwerte, keine Rohdaten', is_array($f2['readiness']) && array_key_exists('schlaf_7t_mittel_h', $f2['readiness']) && !isset($f2['trends']));
    $t('Vorschau zeigt genau, was gesendet würde', array_keys(Body::aiPayload()) === array_keys($f2['readiness']));
    Settings::set('ai_health_ok', false);

    // ---------------------------------------------------------------- Kurzbefehl-Token
    $tok = HealthImport::newIngestToken();
    $t('Token: nur Hash gespeichert', (string)Settings::get('ingest_token_hash') === hash('sha256', $tok['token']) && !str_contains(json_encode(HealthImport::ingestTokenStatus()), $tok['token']));
    $t('Token: richtig wird angenommen, falsch abgelehnt', HealthImport::tokenOk($tok['token']) && !HealthImport::tokenOk($tok['token'] . 'x') && !HealthImport::tokenOk(''));
    Settings::set('ingest_rate', null);
    $okCount = 0; for ($i = 0; $i < 65; $i++) if (HealthImport::rateOk(strtotime('2027-03-01 10:15:00'))) $okCount++;
    $t('Ratenbegrenzung: 60 je Stunde', $okCount === 60);
    $t('Neue Stunde: wieder frei', HealthImport::rateOk(strtotime('2027-03-01 11:00:00')));
    HealthImport::deleteIngestToken();
    $t('Token gelöscht: wird abgelehnt', !HealthImport::tokenOk($tok['token']) || (string)cfg('ingest_token', '') === $tok['token']);
} finally {
    Garmin::$transport = null; Garmin::$sleeper = null;
    Db::rollBack(); Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
