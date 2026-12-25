<?php
/** Lern-Import-Tests (Update 13): php private/tests/lernimport.php – alles in einer Transaktion, wird zurückgerollt. */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/LernImportTest.php';
Migrate::run();
NwImport::$noBackup = true;
Db::begin();
$ok = 0; $all = 0;
try {
    if (!NwPlan::imported()) NwImport::preview((string)file_get_contents(D3_PRIVATE . '/data/lernplan-naturwissenschaften.json'), true, 'import');
    foreach (LernImportTest::run() as [$name, $pass, $detail]) {
        $all++; if ($pass) $ok++;
        echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL;
    }
} finally { Db::rollBack(); Settings::flush(); }
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
