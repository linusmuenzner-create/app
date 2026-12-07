<?php
/**
 * Selbsttest auf der Kommandozeile: php private/tests/run.php
 * (Auf dem Server ohne Kommandozeile: in der App Profil → „Selbsttest starten“.)
 * Läuft in einer Transaktion, die am Ende zurückgerollt wird – deine Daten bleiben unverändert.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$r = SelfTest::run();
foreach ($r['results'] as $t) {
    echo ($t['ok'] ? '[OK]   ' : '[FEHL] ') . $t['name'] . ($t['detail'] !== '' ? '  – ' . $t['detail'] : '') . PHP_EOL;
}
echo PHP_EOL . "{$r['passed']}/{$r['total']} bestanden in {$r['seconds']} s. {$r['note']}" . PHP_EOL;
exit($r['ok'] ? 0 : 1);
