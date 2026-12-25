<?php
/** Fragenpool- und Wiederholungs-Simulation (Update 13, B7): php private/tests/lernpool.php
 *  70 Tage, 120 Karten/Fragen, zufällige Antworten mit festem Startwert (deterministisch). Reine Rechnung, keine Datenbank-Änderung.
 *  Geprüft: keine Doppelten am selben Tag; nichts Fälliges geht verloren (wird spätestens nach wenigen Lerntagen gezogen);
 *  kein Fälligkeitsdatum nach dem 7.5.2027; gleiche Eingabe = gleiche Auswahl; Intervalle 1/3/7/14/30; Wochenpensum-Obergrenze. */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
Migrate::run();
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };

$sim = function (int $seed, string $start, int $days, int $limit) {
    mt_srand($seed);
    $cards = [];
    for ($i = 1; $i <= 120; $i++) $cards[$i] = ['id' => $i, 'unit_id' => 1, 'goal_id' => null, 'ctype' => 'basis', 'front' => "K$i", 'back' => '', 'source' => null, 'page' => null,
        'relevance' => [1, 2, 3][$i % 3], 'difficulty' => 2, 'status' => 'aktiv', 'report_note' => null, 'sr_stage' => 0, 'due' => $start, 'lapses' => 0, 'unsure' => 0, 'last_result' => null, 'edited' => 0, 'reps' => 0];
    $log = ['dups' => 0, 'maxWait' => 0, 'afterCap' => 0, 'picks' => []];
    $waiting = [];
    $d = new DateTimeImmutable($start);
    for ($k = 0; $k < $days; $k++, $d = $d->modify('+1 day')) {
        $day = $d->format('Y-m-d');
        if (NwPlan::isFree($day)) continue;
        $due = array_values(array_filter($cards, fn($c) => $c['due'] <= $day));
        $pick = NwCards::pick($due, $limit, $day);
        $ids = array_column($pick, 'id');
        if (count($ids) !== count(array_unique($ids))) $log['dups']++;
        $log['picks'][$day] = $ids;
        foreach ($due as $c) { if (in_array($c['id'], $ids, true)) unset($waiting[$c['id']]); else $waiting[$c['id']] = ($waiting[$c['id']] ?? 0) + 1; }
        $log['maxWait'] = max($log['maxWait'], $waiting ? max($waiting) : 0);
        foreach ($ids as $id) {
            $r = mt_rand(1, 100); $res = $r <= 70 ? 'richtig' : ($r <= 85 ? 'unsicher' : 'falsch');
            $n = NwCards::schedule($cards[$id], $res, $day);
            $cards[$id]['sr_stage'] = $n['sr_stage']; $cards[$id]['due'] = $n['due']; $cards[$id]['reps']++;
            if ($res === 'falsch') $cards[$id]['lapses']++;
            if ($res === 'unsicher') $cards[$id]['unsure']++;
            $cards[$id]['last_result'] = $res;
            if ($day < '2027-05-07' && $n['due'] > '2027-05-07') $log['afterCap']++;
        }
    }
    return $log;
};

$a = $sim(7, '2027-03-01', 70, 40);
$t('70 Tage: keine Doppelten am selben Tag', $a['dups'] === 0, (string)$a['dups']);
// Alle 120 Karten sind am ersten Tag fällig: allein das Abarbeiten dauert 120/Limit Lerntage. Grenze = das + 4 Lerntage.
$t('Fälliges geht nicht verloren (Wartezeit ≤ 120/40 + 4 Lerntage)', $a['maxWait'] <= 7, 'max ' . $a['maxWait']);
$t('Kein Fälligkeitsdatum nach dem 7.5.2027', $a['afterCap'] === 0, (string)$a['afterCap']);
$b = $sim(7, '2027-03-01', 70, 40);
$t('Deterministisch: gleiche Eingabe, gleiche Auswahl', $a['picks'] === $b['picks']);
$c = $sim(3, '2027-01-11', 70, 25);
$t('Zweiter Lauf (Januar, 25 je Tag): keine Doppelten', $c['dups'] === 0);
$t('Zweiter Lauf: Rückstand wird abgebaut (Wartezeit ≤ 120/25 + 4 Lerntage)', $c['maxWait'] <= 9, 'max ' . $c['maxWait']);
// Intervalle
$card = ['relevance' => 2, 'sr_stage' => 0];
$steps = []; $day = '2027-01-11';
for ($i = 0; $i < 5; $i++) { $n = NwCards::schedule($card, 'richtig', $day); $steps[] = (int)(new DateTimeImmutable($day))->diff(new DateTimeImmutable($n['due']))->days; $card['sr_stage'] = $n['sr_stage']; $day = $n['due']; }
$t('Intervalle 1/3/7/14/30 (freie Tage ausgenommen)', $steps[0] === 1 && $steps[1] === 3 && $steps[2] === 7 && $steps[3] === 14 && $steps[4] >= 30, implode(',', $steps));
// Wochenpensum-Obergrenze (B4)
$rows = [['day' => '2027-01-18', 'learn' => true, 'minutes' => 170], ['day' => '2027-01-19', 'learn' => true, 'minutes' => 120], ['day' => '2027-01-24', 'learn' => false, 'minutes' => 0]];
$w = NwPlan::weekCaps($rows, 400, 290);
$t('Wochenpensum: Tag über 150 min wird erkannt', $w['over_cap_days'] === ['2027-01-18'], json_encode($w['over_cap_days']));
$t('Wochenpensum: Rückstand höchstens +15 %', $w['max_total'] === 460, (string)$w['max_total']);
$t('Wochenpensum: Zähler „geplant x von y“', str_starts_with($w['counter_text'], 'geplant '), $w['counter_text']);
$t('Wochenpensum: Hinweis, wenn mehr als 150 min je Lerntag nötig wären', $w['cap_note'] !== null);
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
