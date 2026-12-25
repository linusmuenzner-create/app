<?php
/**
 * Garmin-Tests gegen einen nachgebauten Server: php private/tests/garmin.php
 * Läuft in einer Transaktion, die am Ende zurückgerollt wird – deine Daten bleiben unverändert.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/GarminMock.php';
Migrate::run();
$pdo = Db::pdo();
$pdo->beginTransaction();
$ok = 0; $all = 0;
try {
    foreach (GarminMock::run() as [$name, $pass, $detail]) {
        $all++; if ($pass) $ok++;
        echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . ($detail !== '' ? '  – ' . $detail : '') . PHP_EOL;
    }
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    Settings::flush();
}
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
