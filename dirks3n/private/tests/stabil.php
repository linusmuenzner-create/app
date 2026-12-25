<?php
/**
 * Tests für den stabilen Lernplan (Update 11): php private/tests/stabil.php [Anzahl Zufallspläne, Standard 200]
 * Läuft in einer Transaktion, die am Ende zurückgerollt wird – deine Daten bleiben unverändert.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/NwStabil.php';
$n = isset($argv[1]) ? max(0, (int)$argv[1]) : 200;
$ok = 0; $all = 0;
NwImport::$noBackup = true;
$GLOBALS['D3_FIXED_NOW'] = getenv('D3_NOW') ?: SelfTest::FIXED_NOW;   // festes Datum wie im Selbsttest (Plan ab 17.12.)
Db::begin();   // Update 13: fehlt der Import (z. B. Test-Datenbank), wird er nur innerhalb dieser Transaktion angelegt
try {
    if (!NwPlan::imported()) NwImport::preview((string)file_get_contents(D3_PRIVATE . '/data/lernplan-naturwissenschaften.json'), true, 'import');
    foreach (NwStabil::run($n, false) as $t) {
        $all++; if ($t['ok']) $ok++;
        echo ($t['ok'] ? '[OK]   ' : '[FEHL] ') . $t['name'] . ($t['detail'] !== '' ? '  – ' . $t['detail'] : '') . PHP_EOL;
    }
} finally { Db::rollBack(); Settings::flush(); }
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
