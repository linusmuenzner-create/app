<?php
/**
 * Update 16: Lernen > Fragen – php private/tests/fragen16.php
 * In einer Transaktion (zurückgerollt). Geprüft: Filter, Trefferquote, schwache Themen, Runden-Modi, Markieren, Melden, Kennzeichnung.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };
$markedBefore = Settings::get('nw_q_marked', null);
Db::begin();
try {
    $unit = Db::one('SELECT id, subject_id, chapter_id FROM d3_nw_units ORDER BY id LIMIT 1');
    if (!$unit) { echo "Keine Unterkapitel in der Testdatenbank, Test übersprungen\n"; exit(0); }
    $u = (int)$unit['id'];
    $mk = function (string $stem, int $diff, string $typ) use ($u) {
        Db::run("INSERT INTO d3_nw_questions (unit_id, stem, options_json, correct, explanation, source, page, relevance, checked, status, hash, origin, qtyp, label, difficulty) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$u, $stem, json_encode(['a', 'b', 'c', 'd', 'e']), 2, 'Erklärung', 'Satz aus dem Buch', 12, 3, 'ok', 'aktiv', sha1($stem . microtime()), 'import', $typ, 'Übungsfrage (KI, aus Buchseite)', $diff]);
        return (int)Db::pdo()->lastInsertId();
    };
    $q1 = $mk('Testfrage leicht', 1, 'wissen'); $q2 = $mk('Testfrage schwer', 3, 'rechnen'); $q3 = $mk('Testfrage mittel', 2, 'wissen');
    foreach (['falsch', 'falsch', 'richtig'] as $r) NwCards::answer('q', $q1, $r);
    NwCards::answer('q', $q2, 'richtig');
    $all1 = NwQuestions::all();
    $by = array_column($all1, null, 'id');
    $t('Trefferquote 1 von 3 = 33 %', $by[$q1]['quote'] === 33 && $by[$q1]['n'] === 3);
    $t('Neue Frage ohne Antwort: Quote leer (nicht 0)', $by[$q3]['quote'] === null);
    $t('Kennzeichnung „Übungsfrage (KI, aus Buchseite)“', $by[$q1]['label'] === 'Übungsfrage (KI, aus Buchseite)');
    $t('5 Antworten, 1 richtig', count($by[$q1]['options']) === 5 && $by[$q1]['correct'] === 2);
    $ids = fn($l) => array_column($l, 'id');
    $t('Filter Schwierigkeit schwer', in_array($q2, $ids(NwQuestions::filter($all1, ['diff' => '3'])), true) && !in_array($q1, $ids(NwQuestions::filter($all1, ['diff' => '3'])), true));
    $t('Filter Typ Rechnen', $ids(array_filter(NwQuestions::filter($all1, ['type' => 'rechnen']), fn($q) => in_array($q['id'], [$q1, $q2, $q3]))) === [$q2]);
    $t('Filter Trefferquote „neu“', in_array($q3, $ids(NwQuestions::filter($all1, ['hit' => 'neu'])), true) && !in_array($q1, $ids(NwQuestions::filter($all1, ['hit' => 'neu'])), true));
    $t('Filter Trefferquote unter 50 %', in_array($q1, $ids(NwQuestions::filter($all1, ['hit' => 'lt50'])), true));
    $t('Filter Unterkapitel', count(NwQuestions::filter($all1, ['unit' => (string)$u])) >= 3);
    $f = NwQuestions::session('fehler', ['unit' => (string)$u]);
    $t('Fehler-Runde enthält die zuletzt richtige, aber schwache Frage (Quote < 50 %)', in_array($q1, $ids($f['questions']), true) && !in_array($q2, $ids($f['questions']), true));
    $s = NwQuestions::session('schnell', []);
    $t('Schnellrunde höchstens 10 Fragen', count($s['questions']) <= 10 && $s['time_limit_s'] === null);
    $z = NwQuestions::session('zeit', [], 3);
    $t('Zeit-Modus: 60 s je Frage', $z['time_limit_s'] === count($z['questions']) * 60);
    $e = NwQuestions::session('ueben', ['unit' => (string)$u, 'diff' => '3', 'type' => 'wissen']);
    $t('Leere Runde: ehrlicher Text', $e['questions'] === [] && $e['empty_text'] !== null);
    NwQuestions::mark($q3, true);
    $t('Markieren wirkt im Filter', $ids(array_filter(NwQuestions::filter(NwQuestions::all(), ['marked' => '1']), fn($q) => in_array($q['id'], [$q1, $q2, $q3]))) === [$q3]);
    NwQuestions::mark($q3, false);
    $t('Markierung entfernen', !in_array($q3, NwQuestions::marked(), true));
    NwCards::report('q', $q2, 'zwei Antworten richtig');
    $a2 = NwQuestions::all();
    $t('Gemeldete Frage nicht in Runden', !in_array($q2, $ids(NwQuestions::session('ueben', ['unit' => (string)$u], 50)['questions']), true));
    $t('Gemeldete Frage im Filter „gemeldet“', in_array($q2, $ids(NwQuestions::filter($a2, ['reported' => '1'])), true));
    foreach (['falsch', 'falsch'] as $r) NwCards::answer('q', $q3, $r);
    $w = NwQuestions::weakUnits(NwQuestions::filter(NwQuestions::all(), ['unit' => (string)$u]));
    $t('Schwaches Thema: mindestens 3 Antworten unter 60 %', count($w) === 1 && $w[0]['quote'] < 60);
    $k = NwQuestions::kpis(NwQuestions::all());
    $t('Kennzahlen: gemeldet gezählt', $k['reported'] >= 1);
} finally {
    Db::rollBack();
    if ($markedBefore === null) Db::run("DELETE FROM d3_settings WHERE k = 'nw_q_marked'"); else Settings::set('nw_q_marked', $markedBefore);
}
echo PHP_EOL . "$ok/$all bestanden" . PHP_EOL;
exit($ok === $all ? 0 : 1);
