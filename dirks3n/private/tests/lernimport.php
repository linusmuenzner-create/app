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
    // frühere Importe (z. B. aus Oberflächen-Tests) innerhalb der Transaktion entfernen – wird am Ende zurückgerollt
    foreach (['d3_nw_cards', 'd3_nw_questions', 'd3_nw_goals'] as $tb) Db::run("DELETE FROM $tb WHERE import_id IS NOT NULL");
    Db::run('DELETE FROM d3_lern_extras'); Db::run('DELETE FROM d3_lern_imports');
    Db::run("UPDATE d3_nw_units SET import_status = 'offen'");
    foreach (LernImportTest::run() as [$name, $pass, $detail]) {
        $all++; if ($pass) $ok++;
        echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL;
    }
} finally { Db::rollBack(); Settings::flush(); }
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
