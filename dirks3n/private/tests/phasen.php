<?php
/**
 * Phasenplan-Tests (Update 13): php private/tests/phasen.php [Anzahl Zufallspläne, Standard 40]
 * Braucht den importierten Lernplan; fehlt er, wird die Datei aus private/data innerhalb der Test-Transaktion importiert.
 * Alles wird am Ende zurückgerollt – deine Daten bleiben unverändert.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/NwPhasen.php';
Migrate::run();
$n = isset($argv[1]) ? max(0, (int)$argv[1]) : 40;
NwImport::$noBackup = true;
Db::begin();
$ok = 0; $all = 0;
try {
    if (!NwPlan::imported()) NwImport::preview((string)file_get_contents(D3_PRIVATE . '/data/lernplan-naturwissenschaften.json'), true, 'import');
    Settings::set('nw_enabled', true);
    foreach (NwPhasen::run($n) as [$name, $pass, $detail]) {
        $all++; if ($pass) $ok++;
        echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' && !$pass ? '  – ' . $detail : '') . PHP_EOL;
    }
} finally {
    Db::rollBack();
    Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
