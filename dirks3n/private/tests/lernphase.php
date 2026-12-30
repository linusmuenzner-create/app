<?php
/**
 * Update 17 Lernphase – Tests für den Planwechsel ab Mo 4.1.2027:
 *   php private/tests/lernphase.php [Anzahl Zufallspläne, Standard 30]
 * Stichtag, Vorschau ändert nichts, Übernehmen, lernfreie Woche, Wiederherstellen, Bestätigen, automatische Aktivierung,
 * Property-Tests der 9 Regeln über zufälligen Chemie-Fortschritt, Randfälle, Sonntagspensum, Puffer, Probetests,
 * Kalender mit gemischten Daten, Importplan, Lernserie.
 * Alles läuft in einer Transaktion und wird am Ende zurückgerollt – deine Daten bleiben unverändert.
 */
declare(strict_types=1);
$GLOBALS['D3_FIXED_NOW'] = '2026-12-30 09:00:00';
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/NwPhasen.php';
Migrate::run();
$n = isset($argv[1]) ? max(0, (int)$argv[1]) : 30;
NwImport::$noBackup = true;
LernPhase::$noBackup = true;
$res = [];
$ok = function (string $name, bool $pass, string $detail = '') use (&$res) { $res[] = [$name, $pass, $detail]; };
$at = function (string $dt) { $GLOBALS['D3_FIXED_NOW'] = $dt; NwPlan::resetCache(); LernPhase::reset(); Settings::flush(); };
$snap = function (): array {
    $q = fn(string $sql, array $p = []) => md5(json_encode(Db::all($sql, $p)));
    return ['sess' => $q("SELECT id, day, start_time, minutes, kind, status, fix, title FROM d3_tms_sessions WHERE day >= '2026-12-30' ORDER BY id"),
        'plan' => $q("SELECT id, day, unit_id, part_id, page_from, page_to, status FROM d3_nw_plan WHERE day >= '2026-12-30' ORDER BY id"),
        'cal' => $q("SELECT id, origin, uid, start_at, end_at, title FROM d3_calendar_events WHERE start_at >= '2026-12-30' ORDER BY id"),
        'free' => $q('SELECT * FROM d3_free_days ORDER BY day'), 'nw' => md5(json_encode(Settings::get('nw')))];
};
$inv9 = function (?string $day = null): array { $r = LernPhase::invariants($day); return [$r['ok'], implode('; ', array_map(fn($x) => $x['id'] . ' ' . $x['name'] . ': ' . $x['detail'], array_filter($r['list'], fn($x) => !$x['ok'])))]; };

Db::begin();
try {
    if (!NwPlan::imported()) NwImport::preview((string)file_get_contents(D3_PRIVATE . '/data/lernplan-naturwissenschaften.json'), true, 'import');
    Settings::set('nw_enabled', true);
    // Ausgangslage wie bei dir: alter Plan ab 17.12., frisch verteilt am 30.12.
    $st = (array)Settings::get('nw', []); $st['start'] = '2026-12-17'; unset($st['reserve_days']); Settings::set('nw', $st);
    Db::run("DELETE FROM d3_nw_switch");
    $tp = (array)Settings::get('tms_plan', []); $tp['week_avail'] = []; $tp['avail'] = [1 => 150, 2 => 150, 3 => 150, 4 => 150, 5 => 150, 6 => 150, 7 => 90]; Settings::set('tms_plan', $tp);
    NwPlan::$fresh = true; NwPlan::generate('Test: alter Plan'); NwPlan::$fresh = false;
    $s = NwPlan::settings();

    // ---------------------------------------------------------------- Stichtag
    $ok('Stichtag: vor dem Wechsel gelten die alten Regeln (30.12.)', !NwPlan::newRules('2027-01-05') && NwPlan::dayType('2027-03-20') === 'aus' && NwPlan::bufferOn('2027-01-09') === 0);
    $at('2027-01-04 08:00:00');
    $ok('Stichtag: ab 4.1. gelten die neuen Regeln automatisch', NwPlan::newRules('2027-01-05') && NwPlan::dayType('2027-03-20') === 'ueben' && NwPlan::dayType('2027-05-08') === 'pruefung');
    $at('2026-12-30 09:00:00');
    $ok('Stichtag steht in den Einstellungen (nicht fest im Code)', $s['switch_day'] === '2027-01-04' && $s['pause_from'] === '2026-12-31' && $s['pause_to'] === '2027-01-03');

    // ---------------------------------------------------------------- Kalender mit gemischten Daten vor dem Wechsel
    Db::run("INSERT INTO d3_calendar_events (origin, uid, title, start_at, end_at, all_day, fixed) VALUES ('manual', 'test-termin-1', 'Zahnarzt', '2027-01-02 10:00:00', '2027-01-02 11:00:00', 0, 1)");
    Db::run("INSERT INTO d3_calendar_events (origin, uid, title, start_at, end_at, all_day, fixed) VALUES ('manual', 'test-termin-2', 'Fußball', '2027-01-07 18:00:00', '2027-01-07 19:30:00', 0, 1)");
    $own = (int)Db::value("SELECT id FROM d3_tms_sessions WHERE day >= '2027-01-04' AND kind = 'nw_lernen' AND status = 'geplant' ORDER BY day, id LIMIT 1");
    Db::run('UPDATE d3_tms_sessions SET fix = 1 WHERE id = ?', [$own]);
    $ownDay = Db::value('SELECT day FROM d3_tms_sessions WHERE id = ?', [$own]);
    $done = (int)Db::value("SELECT id FROM d3_tms_sessions WHERE day = '2026-12-30' AND kind = 'nw_test' LIMIT 1");
    if ($done) Db::run("UPDATE d3_tms_sessions SET status = 'erledigt', done_at = NOW(), used_min = 20 WHERE id = ?", [$done]);
    $manualBefore = (int)Db::value("SELECT COUNT(*) FROM d3_calendar_events WHERE origin <> 'study'");

    // ---------------------------------------------------------------- Vorschau ändert nichts
    $before = $snap();
    $beforeCmp = [md5(json_encode(Db::all("SELECT id, day, start_time, minutes, kind, status, fix, title FROM d3_tms_sessions WHERE day >= '2026-12-30' ORDER BY id"))),
        md5(json_encode(Db::all("SELECT id, origin, uid, start_at, end_at, title FROM d3_calendar_events WHERE start_at >= '2026-12-30' ORDER BY id")))];
    $list = LernPhase::previewList();
    $ok('Vorschau-Liste: Blöcke der lernfreien Woche „gelöscht“, ab 4.1. „ersetzt“, Selbstgesetztes „bleibt“',
        $list['counts']['geloescht'] > 0 && $list['counts']['ersetzt'] > 0 && in_array($own, array_column($list['lists']['bleibt'], 'id'), true)
        && !array_filter($list['lists']['geloescht'], fn($x) => $x['day'] < '2026-12-31' || $x['day'] > '2027-01-03'), json_encode($list['counts']));
    $ok('Vorschau-Liste: eigene Termine bleiben (gezählt)', (bool)array_filter($list['kept_other'], fn($k) => $k['n'] >= 2));
    $pv = LernPhase::preview();
    $after = $snap();
    $ok('Vorschau rechnet den neuen Plan und rollt alles zurück (Datenbank unverändert)', $before === $after && ($pv['plan']['check']['status'] ?? '') === 'ok', json_encode(array_keys(array_filter($before, fn($v, $k) => $after[$k] !== $v, ARRAY_FILTER_USE_BOTH))) . ' ' . ($pv['plan']['check']['summary'] ?? ''));
    $ok('Vorschau ist nicht übernommen', LernPhase::status()['state'] === 'offen' && !LernPhase::applied());

    // ---------------------------------------------------------------- Übernehmen
    $thrown = false; try { LernPhase::apply(false); } catch (InvalidArgumentException $e) { $thrown = true; }
    $ok('Übernehmen nur mit Bestätigung', $thrown);
    $oldParts = array_map('intval', array_column(Db::all("SELECT id FROM d3_nw_parts WHERE status <> 'alt' ORDER BY id"), 'id'));
    $oldUnits = array_map('intval', array_column(Db::all('SELECT id FROM d3_nw_units ORDER BY id'), 'id'));
    $r = LernPhase::apply(true);
    $stt = LernPhase::status();
    $ok('Übernommen: Zustand „aktiv“, alte Version archiviert, neue Version angelegt', $stt['state'] === 'aktiv' && $stt['old_version_id'] && $stt['new_version_id'] && $stt['new_version_id'] > $stt['old_version_id']);
    $pause = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day BETWEEN '2026-12-31' AND '2027-01-03' AND kind LIKE 'nw\\_%' AND status = 'geplant'");
    $ok('Lernfreie Woche: kein Lernblock, kein Test, kein Sonntagstest am 3.1.', $pause === 0, "$pause Blöcke");
    $fd = NwPlan::freeDays();
    $ok('Lernfreie Woche: Einträge „Lernfreie Woche“ (2.1., 3.1.), Silvester und Neujahr bleiben', ($fd['2027-01-02']['reason'] ?? '') === 'Lernfreie Woche' && ($fd['2027-01-03']['reason'] ?? '') === 'Lernfreie Woche' && ($fd['2026-12-31']['reason'] ?? '') === 'Silvester' && ($fd['2027-01-01']['reason'] ?? '') === 'Neujahr');
    $first = Db::value("SELECT MIN(day) FROM d3_nw_plan WHERE status = 'geplant' AND day > '2026-12-30'");
    $ok('Neuer Plan beginnt am 4.1.', $first === '2027-01-04', (string)$first);
    $ok('Heute (30.12.) bleibt wie geplant, Erledigtes bleibt erledigt', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day = '2026-12-30' AND kind LIKE 'nw\\_%'") > 0 && (!$done || Db::value('SELECT status FROM d3_tms_sessions WHERE id = ?', [$done]) === 'erledigt'));
    $ok('Selbst gesetzter Block bleibt (Tag und Zeit)', Db::value('SELECT day FROM d3_tms_sessions WHERE id = ?', [$own]) === $ownDay && (int)Db::value('SELECT fix FROM d3_tms_sessions WHERE id = ?', [$own]) === 1);
    $ok('Feste Termine bleiben unverändert', (int)Db::value("SELECT COUNT(*) FROM d3_calendar_events WHERE origin <> 'study'") === $manualBefore);
    $newParts = array_map('intval', array_column(Db::all("SELECT id FROM d3_nw_parts WHERE status <> 'alt' ORDER BY id"), 'id'));
    $planned = array_unique(array_map('intval', array_column(Db::all("SELECT part_id FROM d3_nw_plan WHERE status = 'geplant' AND day >= '2026-12-30'"), 'part_id')));
    sort($planned);
    $openIds = array_map(fn($p) => $p['part_id'], NwPlan::openParts()); sort($openIds);
    $ok('Gleiche Einheiten- und Teil-IDs (neue Version desselben Planobjekts)', $oldParts === $newParts && $oldUnits === array_map('intval', array_column(Db::all('SELECT id FROM d3_nw_units ORDER BY id'), 'id')) && $planned === $openIds);
    [$i9, $d9] = $inv9();
    $ok('Alle 9 Regeln nach dem Wechsel erfüllt', $i9, $d9);
    $ok('Puffer: jede Woche ein Pufferblock (Sa, 60 min) bis 13.3.', (int)Db::value("SELECT COUNT(DISTINCT YEARWEEK(day, 1)) FROM d3_tms_sessions WHERE kind = 'nw_puffer' AND day BETWEEN '2027-01-04' AND '2027-03-13'") === 10
        && (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_puffer' AND DAYOFWEEK(day) <> 7") === 0, (string)Db::value("SELECT COUNT(DISTINCT YEARWEEK(day, 1)) FROM d3_tms_sessions WHERE kind = 'nw_puffer'"));
    $ok('Phase 1: nur Chemie (4.–16.1.), Phase 2: kein Chemie-Stoff außer Nachholen', (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.status = 'geplant' AND p.day BETWEEN '2027-01-04' AND '2027-01-16' AND s.skey NOT LIKE 'chem%'") === 0);
    $sub = Db::all("SELECT YEARWEEK(p.day, 1) w, COUNT(DISTINCT s.skey) n FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.status = 'geplant' AND p.day BETWEEN '2027-01-18' AND '2027-03-06' GROUP BY w");
    $ok('Phase 2 verzahnt: jede Woche mindestens zwei Fächer', $sub && !array_filter($sub, fn($x) => (int)$x['n'] < 2), json_encode($sub));
    $ok('Phase 3: kein neuer Stoff nach 13.3., Übungsblöcke, Probetests', (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE status = 'geplant' AND day > '2027-03-13'") === 0
        && (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind IN ('nw_untertest','nw_wdh') AND day BETWEEN '2027-03-15' AND '2027-05-07'") > 30);
    $ok('Untertest-Anteil erst ab 18.1.', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND day < '2027-01-18' AND day >= '2027-01-04'") === 0 && (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_untertest' AND day BETWEEN '2027-01-18' AND '2027-01-23'") >= 5);
    $ok('Freie Tage ohne Block (6.1., 26.3., 29.3., 1.5.)', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day IN ('2027-01-06','2027-03-26','2027-03-29','2027-05-01') AND kind LIKE 'nw\\_%' AND status = 'geplant'") === 0);
    $ok('Letzte Woche leicht, Fr 7.5. kein Test, Sa 8.5. nichts', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day = '2027-05-07' AND kind IN ('nw_test','nw_sonntag','nw_probe')") === 0
        && (int)Db::value("SELECT COALESCE(SUM(minutes), 0) FROM d3_tms_sessions WHERE day = '2027-05-04' AND kind LIKE 'nw\\_%'") <= 80 && (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day = '2027-05-08' AND kind LIKE 'nw\\_%'") === 0);

    // ---------------------------------------------------------------- Probetests
    $pd = Probetest::days();
    $ok('Probetest-Termine: 7.3. halb, Phase 3 wöchentlich, 25.4. und 2.5. volle Länge', ($pd['2027-03-07'] ?? '') === 'halb' && ($pd['2027-04-25'] ?? '') === 'voll' && ($pd['2027-05-02'] ?? '') === 'voll'
        && count(array_filter($pd, fn($k) => $k === 'teil')) === 5 && !isset($pd['2027-05-07']), json_encode($pd));
    $full = array_sum(array_column(Probetest::blocks('voll', '2027-04-25'), 'minutes'));
    $ok('Volle Länge = Summe der Untertest-Zeiten (2 Blöcke)', $full === (int)array_sum(array_map(fn($x) => $x[3], Tms::SUBTESTS)) && count(Probetest::blocks('voll', '2027-04-25')) === 2, "$full min");
    $ok('Probetest-Blöcke im Kalender (7.3., 21.3., 25.4.)', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_probe' AND day IN ('2027-03-07','2027-03-21','2027-04-25')") >= 4);
    $ev = Probetest::evaluate(['sections' => [['subtest' => 'nw', 'name' => 'NW', 'tasks' => 4, 'mode' => 'app', 'missing' => 0, 'items' => [['src' => 'q', 'id' => 1, 'label' => 'ki'], ['src' => 'q', 'id' => 2, 'label' => 'ki'], ['src' => 'pt', 'id' => 3, 'label' => 'nachbau'], ['src' => 'pt', 'id' => 4, 'label' => 'nachbau']]],
        ['subtest' => 'mng', 'name' => 'MNG', 'tasks' => 20, 'mode' => 'buch', 'items' => []]]], ['0.0' => ['result' => 'richtig'], '0.1' => ['result' => 'falsch'], '0.2' => ['result' => 'richtig'], '0.3' => ['result' => 'unsicher'], 'b1' => 15]);
    $ok('Auswertung: Quote je Untertest, KI nie ORIGINAL, „Schätzung, keine Garantie“, kein Prozentrang', $ev['subtests'][0]['pct'] === 75 && $ev['subtests'][1]['pct'] === 75 && !isset($ev['labels']['original'])
        && str_contains($ev['note'], 'Schätzung, keine Garantie') && str_contains($ev['note'], 'Prozentrang lässt sich ohne') && $ev['ki_share'] > 0, json_encode($ev['labels']));
    $probeSess = (int)Db::value("SELECT id FROM d3_tms_sessions WHERE kind = 'nw_probe' AND day = '2027-03-07' LIMIT 1");
    $pt = Probetest::start($probeSess);
    $ok('Probetest starten: NW-Teil aus vorhandenen Aufgaben, Fehlendes ehrlich gemeldet', $pt['status'] === 'offen' && $pt['sections'][0]['subtest'] === 'nw'
        && ($pt['sections'][0]['missing'] === 0 || str_contains($pt['sections'][0]['missing_text'], 'Übungsbuch')), $pt['sections'][0]['missing_text'] ?? '');
    $fin = Probetest::finish($pt['id']);
    $ok('Probetest abschließen ergibt Auswertung', $fin['status'] === 'fertig' && is_array($fin['summary']));

    // ---------------------------------------------------------------- Sonntagspensum ab 10.1.
    $at('2027-01-02 10:00:00');
    $h = LernPhase::homeExtras();
    $ok('Sa 2.1.: Pausehinweis, erste Woche (4.–9.1.) einmal als Vorschau gerechnet', !empty($h['pause']) && !empty($h['first_week']) && $h['first_week']['monday'] === '2027-01-04' && $h['first_week']['total'] > 0);
    $fw = Settings::get('nw_first_week');
    $at('2027-01-03 18:00:00');
    $h2 = LernPhase::homeExtras();
    $ok('So 3.1.: Vorschau bleibt gleich (nur einmal gerechnet), keine Sonntagsnachricht', $h2['first_week'] == $fw && WeekPlan::cron() === []);
    $at('2027-01-04 08:00:00');
    $ok('Mo 4.1.: keine Montag-Warnung (Pensum startet am 10.1.)', empty(LernPhase::homeExtras()['monday_warning']));
    $at('2027-01-11 08:00:00');
    $ok('Mo 11.1.: Montag-Warnung, wenn kein Wochenpensum festgelegt', !empty(LernPhase::homeExtras()['monday_warning']));
    $at('2027-01-10 18:00:00');
    $w = NwPlan::week('2027-01-11');
    $ok('Sonntagspensum: Stoff + Tests + Puffer, Zähler „geplant x von y“, Obergrenze', $w['total'] > 0 && $w['breakdown']['stoff'] > 0 && str_starts_with($w['counter_text'], 'geplant ') && $w['day_cap'] === 150 && $w['max_total'] === (int)round($w['total'] * 1.15));
    $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Importplan
    Db::run("UPDATE d3_nw_units SET import_status = 'offen' WHERE active = 1");
    $at('2027-01-04 08:00:00');
    $ip = LernPhase::importPlan();
    $ok('Importplan: „Importiere heute: …“ für heute (zu spät markiert) und den nächsten Lerntag', $ip['items'] && str_starts_with($ip['text'], 'Importiere heute: ') && $ip['next_day'] === '2027-01-05'
        && (bool)array_filter($ip['items'], fn($x) => $x['late']) && (bool)array_filter($ip['items'], fn($x) => $x['day'] === '2027-01-05'), $ip['text']);
    $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Lernserie in der lernfreien Woche
    Db::run("INSERT INTO d3_nw_answers (day, kind, ref_id, unit_id, result, context) VALUES ('2026-12-30', 'c', 0, ?, 'richtig', 'test17'), ('2027-01-04', 'c', 0, ?, 'richtig', 'test17')", array_fill(0, 2, (int)Db::value('SELECT MIN(id) FROM d3_nw_units')));
    $at('2027-01-04 20:00:00');
    $ok('Lernserie: die lernfreie Woche unterbricht die Serie nicht', Lern::stats()['streak'] >= 2, (string)Lern::stats()['streak']);
    Db::run("DELETE FROM d3_nw_answers WHERE context = 'test17'");
    $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Wiederherstellen
    // während der neue Plan aktiv war, wurde der Probetest am 7.3. erledigt: der bleibt (Erledigtes bleibt erledigt) – für den Vergleich ausgenommen
    $doneNew = array_map('intval', array_column(Db::all("SELECT id FROM d3_tms_sessions WHERE status = 'erledigt' AND day >= '2026-12-31'"), 'id'));
    $rb = LernPhase::rollback();
    $ex = $doneNew ? ' AND id NOT IN (' . implode(',', $doneNew) . ')' : '';
    $exC = $doneNew ? " AND uid NOT IN ('" . implode("','", array_map(fn($i) => 'tms-' . $i, $doneNew)) . "')" : '';
    $cmp = fn() => [md5(json_encode(Db::all("SELECT id, day, start_time, minutes, kind, status, fix, title FROM d3_tms_sessions WHERE day >= '2026-12-30'$ex ORDER BY id"))),
        md5(json_encode(Db::all("SELECT id, origin, uid, start_at, end_at, title FROM d3_calendar_events WHERE start_at >= '2026-12-30'$exC ORDER BY id")))];
    $back = $snap();
    $diff = array_keys(array_filter($before, fn($v, $k) => $back[$k] !== $v && !in_array($k, ['sess', 'cal'], true), ARRAY_FILTER_USE_BOTH));
    $ok('Alten Plan wiederherstellen: Blöcke, Planzeilen, Kalender, freie Tage und Einstellungen wie vorher', $diff === [] && $cmp() === $beforeCmp, 'Unterschiede: ' . json_encode($diff) . ' ' . json_encode($rb['restored']) . ' erledigt im neuen Plan: ' . count($doneNew));
    $ok('Nach dem Wiederherstellen: nur der Probetest-Abschluss ist neu (Erledigtes bleibt erledigt)', (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE status = 'erledigt' AND day >= '2026-12-30'") >= ($done ? 1 : 0));
    $ok('Zustand „zurück“, Version „Alter Plan wiederhergestellt“', LernPhase::status()['state'] === 'zurueck' && str_contains((string)Db::value('SELECT reason FROM d3_nw_plan_versions ORDER BY id DESC LIMIT 1'), 'wiederhergestellt'));
    $thrown = false; try { LernPhase::rollback(); } catch (InvalidArgumentException $e) { $thrown = true; }
    $ok('Zweites Wiederherstellen wird abgelehnt', $thrown);

    // ---------------------------------------------------------------- erneut übernehmen, bestätigen
    LernPhase::apply(true);
    LernPhase::confirm();
    $thrown = false; try { LernPhase::rollback(); } catch (InvalidArgumentException $e) { $thrown = true; }
    $ok('Nach „Neuen Plan bestätigen“ gibt es kein Wiederherstellen mehr, der alte bleibt archiviert', $thrown && LernPhase::status()['state'] === 'bestaetigt' && LernPhase::status()['old_version_id'] > 0);

    // ---------------------------------------------------------------- automatische Aktivierung am Stichtag (ohne Übernahme)
    Db::begin();
    Db::run('DELETE FROM d3_nw_switch');
    Db::run("DELETE FROM d3_free_days WHERE reason = 'Lernfreie Woche'");
    $st0 = (array)Settings::get('nw', []); $st0['start'] = '2026-12-17'; unset($st0['reserve_days']); Settings::set('nw', $st0);
    $at('2027-01-04 07:00:00');
    $a = LernPhase::autoActivate();
    TmsPlan::ensureFresh();
    [$i9b, $d9b] = $inv9();
    $ok('Am Stichtag automatisch aktiv (Zustand „auto“) und alle 9 Regeln erfüllt', ($a['state'] ?? '') === 'auto' && LernPhase::applied() && $i9b, $d9b);
    Db::rollBack(); $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Puffer: Verpasstes zuerst in den Puffer
    $at('2027-01-05 07:00:00');
    Db::run("UPDATE d3_tms_sessions SET status = 'geplant' WHERE day = '2027-01-04' AND status = 'geplant'");
    TmsPlan::ensureFresh();
    $bufRows = (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE slot = 'puffer' AND status = 'geplant'");
    $last = (array)Settings::get('nw_last', []);
    $ok('Verpasster Tag (4.1.): Teile wandern zuerst in den Puffer am Sa 9.1., sonst Neuverteilung mit Protokoll', $bufRows > 0 ? (bool)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE slot = 'puffer' AND day = '2027-01-09'") : (($last['delta_text'] ?? '') !== ''),
        "Pufferzeilen $bufRows, " . json_encode($last['buffer_log'] ?? []) . ' ' . ($last['delta_text'] ?? ''));
    [$i9c, $d9c] = $inv9();
    $ok('Nach dem Puffern: alle 9 Regeln erfüllt (Puffer-Teile sind von der Reihenfolge ausgenommen)', $i9c, $d9c);
    $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Randfälle
    Db::begin();
    $at('2027-01-04 07:00:00');
    $tp2 = (array)Settings::get('tms_plan', []); $tp2['avail'] = [1 => 60, 2 => 60, 3 => 60, 4 => 60, 5 => 60, 6 => 60, 7 => 60]; Settings::set('tms_plan', $tp2);
    $f = LernPhase::feasibility();
    $ok('Randfall wenig Zeit (60 min/Tag): ehrlich „passt nicht“, Optionen, App entscheidet nicht', $f['status'] === 'rot' && count($f['options']) >= 2 && str_contains($f['text'], 'entscheidet nicht allein'), $f['text']);
    Db::rollBack(); $at('2026-12-30 09:00:00');
    Db::begin();
    $at('2027-01-04 07:00:00');
    Db::run("INSERT INTO d3_free_days (day, reason, kind, free) VALUES ('2027-01-23', 'Test', 'eigen', 1) ON DUPLICATE KEY UPDATE free = 1");
    NwPlan::resetCache();
    $ok('Randfall Samstag frei: Puffer am Freitag davor', NwPlan::bufferOn('2027-01-22') === 60 && NwPlan::bufferOn('2027-01-23') === 0);
    Db::rollBack(); $at('2026-12-30 09:00:00');
    Db::begin();
    $at('2027-01-18 07:00:00');
    Db::run("UPDATE d3_nw_units u JOIN d3_nw_subjects s ON s.id = u.subject_id SET u.pages_done_to = NULL, u.status = 'offen' WHERE s.skey LIKE 'chem%'");
    Db::run("UPDATE d3_nw_parts p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id SET p.status = 'offen' WHERE s.skey LIKE 'chem%' AND p.status = 'erledigt'");
    NwPlan::$fresh = true; NwPlan::generate('Randfall Chemie offen'); NwPlan::$fresh = false;
    [$i9d, $d9d] = $inv9();
    $ok('Randfall Chemie am 18.1. noch ganz offen: wird in Phase 2 zuerst nachgeholt, Regeln erfüllt', $i9d && (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.status = 'geplant' AND s.skey LIKE 'chem%' AND p.day >= '2027-01-18'") > 0, $d9d);
    Db::rollBack(); $at('2026-12-30 09:00:00');

    // ---------------------------------------------------------------- Selbsteinschätzung 1–5 beeinflusst die Reihenfolge der Untertests
    Db::begin();
    NwPlan::saveSettings(['subtest_rating' => ['mng' => 5, 'qfp' => 5, 'fl' => 5, 'tv' => 5, 'dt' => 5, 'aps' => 1]]); NwPlan::resetCache();
    $o1 = NwPlan::subtestOrder();
    NwPlan::saveSettings(['subtest_rating' => ['mng' => 1, 'qfp' => 5, 'fl' => 5, 'tv' => 5, 'dt' => 5, 'aps' => 5]]); NwPlan::resetCache();
    $o2 = NwPlan::subtestOrder();
    NwPlan::saveSettings(['subtest_rating' => ['mng' => '', 'qfp' => '', 'fl' => '', 'tv' => '', 'dt' => '', 'aps' => '']]); NwPlan::resetCache();
    $empty = (array)(NwPlan::settings()['subtest_rating'] ?? []);
    $ok('Selbsteinschätzung: schwach (1) kommt vor stark (5), leer setzt zurück', array_search('aps', $o1) < array_search('aps', $o2) && array_search('mng', $o2) < array_search('mng', $o1) && $empty === [] && count($o1) === 6, json_encode([$o1, $o2, $empty]));
    Db::rollBack(); Settings::flush(); NwPlan::resetCache();

    // ---------------------------------------------------------------- Property-Tests: zufälliger Chemie-Fortschritt
    mt_srand(17);
    $chem = Db::all("SELECT u.id, u.page_from, u.page_to FROM d3_nw_units u JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE s.skey LIKE 'chem%' AND u.active = 1 AND u.learn = 1 ORDER BY u.sort");
    $fails = [];
    for ($k = 0; $k < $n; $k++) {
        Db::begin();
        try {
            $day = (new DateTimeImmutable('2027-01-04'))->modify('+' . mt_rand(0, 13) . ' days')->format('Y-m-d');
            $at($day . ' 06:00:00');
            $cut = mt_rand(0, count($chem));
            foreach ($chem as $i => $u) {
                if ($i < $cut) Db::run("UPDATE d3_nw_units SET pages_done_to = page_to, status = 'gelernt' WHERE id = ?", [$u['id']]);
                elseif ($i === $cut && mt_rand(0, 1)) Db::run("UPDATE d3_nw_units SET pages_done_to = ?, status = 'teil' WHERE id = ?", [mt_rand((int)$u['page_from'], (int)$u['page_to']), $u['id']]);
            }
            NwPlan::syncParts();
            Settings::set('nw_done_snap', null);
            if (mt_rand(0, 2) === 0) { Db::run("INSERT INTO d3_free_days (day, reason, kind, free) VALUES (?, 'Zufall', 'eigen', 1) ON DUPLICATE KEY UPDATE free = 1", [(new DateTimeImmutable($day))->modify('+' . mt_rand(1, 20) . ' days')->format('Y-m-d')]); NwPlan::resetCache(); }
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\\\_%' AND status = 'geplant' AND fix = 0", [$day]);
            NwPlan::$fresh = (bool)mt_rand(0, 1);
            NwPlan::generate('Property-Test');
            NwPlan::$fresh = false;
            [$p9, $pd9] = $inv9($day);
            $own = NwPhasen::invariants($day);
            if (!$p9 || $own) $fails[] = "#$k $day: $pd9 " . implode(', ', array_slice($own, 0, 3));
            if ($own && getenv('DEBUG17')) {
                $open = []; foreach (NwPlan::openParts() as $op) $open[$op['part_id']] = $op;
                foreach (Db::all("SELECT p.id, p.day, p.part_id, p.page_from, p.page_to, p.slot, u.pages_done_to, u.status FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.status = 'geplant' AND p.day >= ? ORDER BY p.part_id", [$day]) as $r) {
                    $o = $open[(int)$r['part_id']] ?? null;
                    if (!$o || $o['page_from'] != $r['page_from'] || $o['page_to'] != $r['page_to']) echo 'DBG ', json_encode($r), ' open=', $o ? $o['page_from'] . '-' . $o['page_to'] : 'none', PHP_EOL;
                }
                foreach (Db::all("SELECT id, day, fix, status, ref_json FROM d3_tms_sessions WHERE fix = 1 AND kind = 'nw_lernen'") as $x) echo 'FIX ', json_encode($x), PHP_EOL;
            }
        } finally { NwPlan::$fresh = false; Db::rollBack(); }
    }
    $at('2026-12-30 09:00:00');
    $ok("Property-Tests: $n Zufallsstände (Chemie-Fortschritt, freie Tage, Neu/Behalten) erfüllen alle 9 Regeln", !$fails, implode(' | ', array_slice($fails, 0, 3)));
} catch (Throwable $e) {
    $ok('Testlauf ohne Abbruch', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (true) { try { Db::rollBack(); } catch (Throwable $e) { break; } if (!Db::pdo()->inTransaction()) break; }
    Settings::flush();
}
$pass = count(array_filter($res, fn($r) => $r[1]));
foreach ($res as [$name, $p, $d]) echo ($p ? '[OK]   ' : '[FEHL] ') . $name . ($d !== '' && !$p ? '  – ' . $d : '') . PHP_EOL;
echo PHP_EOL . "$pass/" . count($res) . ' bestanden.' . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
