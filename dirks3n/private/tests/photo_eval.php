<?php
declare(strict_types=1);
/**
 * Testsammlung der Foto-Analyse auf der Kommandozeile:  php private/tests/photo_eval.php [--nur-qualitaet] [fall1,fall2]
 * Ohne Kommandozeile: in der App unter Lernen → Foto → Genauigkeit → "Testsammlung ausführen".
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/PhotoEval.php';
$args = array_slice($argv, 1);
if (in_array('--nur-qualitaet', $args, true)) {
    foreach (PhotoEval::qualityOnly() as $id => $q) printf("%-20s %s  erwartet %s  Helligkeit %d  Kontrast %d  Schärfe %.1f  %s\n", $id, $q['accepted'] ? 'ok    ' : 'abgel.', $q['expected'] ? 'ok' : 'abgel.',
        $q['q']['brightness'], $q['q']['contrast'], $q['q']['sharpness'], implode(', ', $q['q']['problems']));
    exit;
}
$only = array_values(array_filter(explode(',', (string)($args[0] ?? ''))));
$r = PhotoEval::run($only);
foreach ($r['cases'] as $c) {
    echo $c['title'], "\n";
    foreach ($c['checks'] as [$t, $ok]) echo '  [', $ok ? 'OK' : 'FEHLER', '] ', $t, "\n";
}
echo "\n{$r['passed']}/{$r['total']} Prüfungen bestanden ({$r['pct']} %)", $r['reading'] ? " · Ankreuzungen richtig gelesen: {$r['reading']['right']}/{$r['reading']['n']}" : '', "\n";
echo $r['endpoint_test'] ? "Achtung: Test-Endpunkt (Nachbau der Gemini-API) – misst die Abläufe, nicht die echte Lesequalität.\n" : "Modelle: {$r['model']}\n";
exit($r['passed'] === $r['total'] ? 0 : 1);
