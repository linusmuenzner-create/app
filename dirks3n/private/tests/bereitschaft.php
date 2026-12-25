<?php
/**
 * Update 14: Logik der Bereitschaftskarte – php private/tests/bereitschaft.php
 * Property-Test mit 5000 zufälligen Wertekombinationen (fester Startwert, also wiederholbar) plus feste Fälle.
 * Reine Rechnung, keine Datenbank. Geprüft:
 *  - Die Statuszeile widerspricht nie den Kennzahlen:
 *    „Top erholt“ nur ohne auffälligen Wert, „Gut“ nur ohne deutlich auffälligen Wert,
 *    „Mittel“ nur mit mindestens einem auffälligen, „Erholung nötig“ nur mit mindestens einem deutlich auffälligen Wert.
 *  - Fehlende Kernwerte ergeben „Unvollständig“ und keinen Score – und umgekehrt.
 *  - Jede Kennzahl hat Name, Wert mit Einheit, einen Vergleich und eine Skalenposition zwischen -1 und +1.
 *  - Die Kurzzeile nennt jeden auffälligen Wert.
 *  - Körper-Seite (Body::label): dieselben Regeln für „gut erholt / mittel / eher erschöpft“.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$ok = 0; $all = 0; $fails = [];
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };

mt_srand(14);
$rnd = fn(float $a, float $b) => $a + (mt_rand() / mt_getrandmax()) * ($b - $a);
$maybe = fn(float $p) => mt_rand() / mt_getrandmax() < $p;

$viol = ['widerspruch' => 0, 'unvollst' => 0, 'einheit' => 0, 'pos' => 0, 'summary' => 0, 'score' => 0];
$seen = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
$example = [];
for ($i = 0; $i < 5000; $i++) {
    $facts = [];
    if ($maybe(0.85)) $facts['hrv'] = ['today' => round($rnd(15, 120)), 'baseline7' => $maybe(0.85) ? round($rnd(25, 100)) : null];
    if ($maybe(0.85)) $facts['resting_hr'] = ['today' => round($rnd(40, 85)), 'baseline7' => $maybe(0.85) ? round($rnd(45, 75)) : null];
    if ($maybe(0.85)) $facts['sleep'] = ['hours' => round($rnd(3, 10.5), 1), 'target_h' => 7.5, 'avg7_h' => $maybe(0.8) ? round($rnd(5, 9), 1) : null];
    $chr = $maybe(0.2) ? 0 : $rnd(0, 120);
    $facts['load'] = ['yesterday_load' => $maybe(0.4) ? 0 : round($rnd(0, 250)), 'chronic_per_day' => round($chr, 1), 'acute_per_day' => round($rnd(0, 150), 1), 'acwr' => round($rnd(0.3, 2.2), 2)];
    $score = $maybe(0.08) ? null : mt_rand(0, 100);
    $c = Readiness::present($score, $facts);
    $lv = $c['status']['level'];
    $seen[$lv]++;
    $bad = count(array_filter($c['metrics'], fn($m) => $m['level'] === 'bad'));
    $warn = count(array_filter($c['metrics'], fn($m) => $m['level'] === 'warn'));
    // Kernwerte vorhanden?
    $core = isset($facts['sleep']) && ((isset($facts['hrv']) && $facts['hrv']['baseline7']) || (isset($facts['resting_hr']) && $facts['resting_hr']['baseline7']));
    if (($lv === 0) !== (!$core || $score === null)) $viol['unvollst']++;
    if ($lv === 0 && ($c['score'] !== null || $c['status']['text'] !== 'Unvollständig')) $viol['score']++;
    if ($lv > 0 && $c['score'] !== $score) $viol['score']++;
    if ($lv === 4 && ($bad || $warn)) $viol['widerspruch']++;
    if ($lv === 3 && $bad) $viol['widerspruch']++;
    if ($lv === 2 && !$bad && !$warn) $viol['widerspruch']++;
    if ($lv === 1 && !$bad) $viol['widerspruch']++;
    foreach ($c['metrics'] as $m) {
        if ($m['value'] !== null && !preg_match('/( ms| bpm| min|Punkte|^keine)/', $m['value_text'])) $viol['einheit']++;
        if ($m['name'] === '' || ($m['value'] !== null && $m['cmp'] === '')) $viol['einheit']++;
        if ($m['pos'] !== null && ($m['pos'] < -1 || $m['pos'] > 1)) $viol['pos']++;
        if ($lv > 0 && in_array($m['level'], ['bad', 'warn'], true) && !str_contains($c['summary'], $m['name'])) $viol['summary']++;
    }
    if (!$example && $lv === 4) $example = $c;
}
$t('5000 Zufallsfälle: Statuszeile widerspricht nie den Kennzahlen', $viol['widerspruch'] === 0, $viol['widerspruch'] . ' Widersprüche');
$t('Fehlende Kernwerte ⇔ „Unvollständig“', $viol['unvollst'] === 0, $viol['unvollst'] . ' Fälle');
$t('„Unvollständig“ zeigt keinen Score, sonst den berechneten', $viol['score'] === 0, $viol['score'] . ' Fälle');
$t('Jeder Wert mit Einheit und Vergleich', $viol['einheit'] === 0, $viol['einheit'] . ' Fälle');
$t('Skalenposition immer zwischen -1 und +1 (Baseline = Mitte)', $viol['pos'] === 0, $viol['pos'] . ' Fälle');
$t('Kurzzeile nennt jeden auffälligen Wert', $viol['summary'] === 0, $viol['summary'] . ' Fälle');
$t('Alle fünf Stufen kommen vor', !in_array(0, $seen, true), json_encode($seen));

// Feste Fälle aus dem Screenshot: „Top erholt“ neben hoher Belastung darf es nicht mehr geben
$c = Readiness::present(90, ['hrv' => ['today' => 60, 'baseline7' => 58], 'resting_hr' => ['today' => 66, 'baseline7' => 63], 'sleep' => ['hours' => 8.1, 'target_h' => 7.5, 'avg7_h' => 7.4],
    'load' => ['yesterday_load' => 160, 'chronic_per_day' => 50, 'acute_per_day' => 70, 'acwr' => 1.4]]);
$t('Hohe Trainingslast gestern + Ruhepuls +3 ⇒ nicht „Top erholt“', $c['status']['text'] !== 'Top erholt', $c['status']['text']);
$byk = array_column($c['metrics'], null, 'key');
$t('Ruhepuls zeigt „66 bpm“ und „+3 über deinem Schnitt“', $byk['rhr']['value_text'] === '66 bpm' && str_starts_with($byk['rhr']['cmp'], '+3 über deinem Schnitt'), $byk['rhr']['value_text'] . ' / ' . $byk['rhr']['cmp']);
$t('Trainingslast heißt „Trainingslast gestern“ und sagt „hoch“ mit Einheit', $byk['load']['name'] === 'Trainingslast gestern' && str_starts_with($byk['load']['value_text'], 'hoch · 160 Punkte'), $byk['load']['value_text']);
$c = Readiness::present(80, ['load' => ['yesterday_load' => 0, 'chronic_per_day' => 0, 'acute_per_day' => 0, 'acwr' => 1.0]]);
$t('Ohne Schlaf/HRV/Ruhepuls ⇒ „Unvollständig“, kein Score', $c['status']['text'] === 'Unvollständig' && $c['score'] === null && count($c['missing']) === 2, json_encode($c['missing'], JSON_UNESCAPED_UNICODE));
$c = Readiness::present(80, ['sleep' => ['hours' => 7.8, 'target_h' => 7.5, 'avg7_h' => null], 'hrv' => ['today' => 50, 'baseline7' => null]]);
$t('HRV ohne Baseline zählt nicht als Kernwert ⇒ „Unvollständig“', $c['incomplete'] === true);
$c = Readiness::present(82, ['sleep' => ['hours' => 7.9, 'target_h' => 7.5, 'avg7_h' => 7.5], 'hrv' => ['today' => 62, 'baseline7' => 60], 'resting_hr' => ['today' => 55, 'baseline7' => 56]]);
$t('Alle Werte im Schnitt + Score 82 ⇒ „Top erholt“', $c['status']['text'] === 'Top erholt', $c['status']['text']);
$c = Readiness::present(40, ['sleep' => ['hours' => 7.9, 'target_h' => 7.5, 'avg7_h' => 7.5], 'hrv' => ['today' => 62, 'baseline7' => 60], 'resting_hr' => ['today' => 55, 'baseline7' => 56]]);
$t('Niedriger Score, aber alle Werte unauffällig ⇒ nicht „Erholung nötig“', $c['status']['level'] >= 3, $c['status']['text']);
$t('Erklärung: Bestandteile mit Gewicht (Summe 100 %)', array_sum(array_column(Readiness::present(70, [], ['hrv' => 50, 'sleep' => 80, 'rhr' => 70, 'load' => 90])['parts'], 'weight')) === 100);

// Körper-Seite: gleiche Regeln
$bodyViol = 0;
for ($i = 0; $i < 3000; $i++) {
    $why = [];
    foreach (['hrv', 'rhr', 'sleep', 'load'] as $k) if ($maybe(0.8)) { $sev = [null, null, 'warn', 'bad'][mt_rand(0, 3)]; $why[] = ['k' => $k, 'text' => '', 'good' => $sev === null, 'sev' => $sev]; }
    $score = mt_rand(0, 100);
    $l = Body::label($score, $why);
    $bad = count(array_filter($why, fn($w) => $w['sev'] === 'bad')); $warn = count(array_filter($why, fn($w) => $w['sev'] === 'warn'));
    if ($l === 'gut erholt' && ($bad || $warn)) $bodyViol++;
    if ($l === 'eher erschöpft' && !$bad) $bodyViol++;
    if ($l === 'mittel' && !$bad && !$warn) $bodyViol++;
}
$t('Körper-Seite: 3000 Zufallsfälle ohne Widerspruch', $bodyViol === 0, $bodyViol . ' Widersprüche');

echo PHP_EOL . "$ok/$all bestanden" . PHP_EOL;
exit($ok === $all ? 0 : 1);
