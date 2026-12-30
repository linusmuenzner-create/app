<?php
/**
 * Migrationstest Update 13 + 14 (Migrationen 16 und 17) – nur lokal (braucht Rechte zum Anlegen einer Datenbank).
 * Aufruf: php private/tests/migration.php
 * Ablauf auf einer KOPIE der Datenbank (das Original bleibt unberührt):
 *  1. Kopie anlegen, mit rollback16.sql auf Stand 15 zurückbauen (= Zustand vor dem Update)
 *  2. Prüfsummen aller Tabellen (nur die Spalten, die es vor dem Update gab)
 *  3. Migration 16 laufen lassen → Prüfsummen identisch, Sicherung angelegt, neue Tabellen da
 *  4. Rollback → Prüfsummen identisch, Stand 15;  5. erneut migrieren (wiederholbar) → identisch
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Bewusst geänderte Einstellungen (siehe ENTSCHEIDUNGEN.md): Neuplan-Marker, Phasen-Enddaten (nur alte Standardwerte),
// Profil (füllt nur leere Felder). Alles andere muss bit-genau gleich bleiben.
const INTENDED = ['tms_dirty', 'nw', 'profile', 'garmin_cfg'];
$src = cfg('db')['name']; $copy = $src . '_migtest';
if (($argv[1] ?? '') === '--migrate') {           // Unterprozess: Migration auf der Kopie
    $GLOBALS['D3_CONFIG']['db']['name'] = $argv[2];
    echo json_encode(Migrate::run());
    exit(0);
}
$pdo = Db::pdo();
$ok = 0; $all = 0;
function t(string $n, bool $c, string $d = ''): void { global $ok, $all; $all++; if ($c) $ok++; echo ($c ? '[OK]   ' : '[FEHL] ') . $n . ($c || $d === '' ? '' : '  – ' . $d) . PHP_EOL; }
function tables(PDO $p, string $db): array { return $p->query("SELECT table_name FROM information_schema.tables WHERE table_schema = " . $p->quote($db) . " AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN); }
function cols(PDO $p, string $db, string $t): array { return $p->query("SELECT column_name FROM information_schema.columns WHERE table_schema = " . $p->quote($db) . " AND table_name = " . $p->quote($t) . " ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN); }
function sums(PDO $p, string $db, array $colsByTable): array {
    $out = [];
    foreach ($colsByTable as $t => $cs) {
        $expr = 'CONCAT_WS(\'|\',' . implode(',', array_map(fn($c) => "IFNULL(`$c`,'∅')", $cs)) . ')';
        $where = $t === 'd3_settings' ? " WHERE k NOT IN ('schema_version','" . implode("','", INTENDED) . "')" : '';
        $r = $p->query("SELECT COUNT(*) n, IFNULL(SUM(CRC32($expr)),0) s, IFNULL(BIT_XOR(CRC32(MD5($expr))),0) x FROM `$db`.`$t`$where")->fetch(PDO::FETCH_ASSOC);
        $out[$t] = $r['n'] . ':' . $r['s'] . ':' . $r['x'];
    }
    return $out;
}
function settingsOld(PDO $p, string $db, array $keys): array { $r = []; foreach ($p->query("SELECT k, v FROM `$db`.d3_settings") as $row) if (in_array($row['k'], $keys, true)) $r[$row['k']] = $row['v']; ksort($r); return $r; }
function runSql(PDO $p, string $db, string $file): void { $p->exec("USE `$db`"); foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', (string)file_get_contents($file))))) as $q) $p->exec($q); }
function migrate(string $db): string { return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --migrate ' . escapeshellarg($db) . ' 2>&1'); }

// 1) Kopie anlegen
$pdo->exec("DROP DATABASE IF EXISTS `$copy`"); $pdo->exec("CREATE DATABASE `$copy` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
foreach (tables($pdo, $src) as $t) { $pdo->exec("CREATE TABLE `$copy`.`$t` LIKE `$src`.`$t`"); $pdo->exec("INSERT INTO `$copy`.`$t` SELECT * FROM `$src`.`$t`"); }
runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback19.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback18.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback17.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback16.sql');
$pdo->exec("USE `$src`");
$v = $pdo->query("SELECT v FROM `$copy`.d3_settings WHERE k = 'schema_version'")->fetchColumn();
t('Ausgangslage: Kopie steht auf Stand 15 (vor Update 13)', $v === '15', (string)$v);
$before = []; foreach (tables($pdo, $copy) as $t) $before[$t] = cols($pdo, $copy, $t);
$keys = array_keys(settingsOld($pdo, $copy, $pdo->query("SELECT k FROM `$copy`.d3_settings")->fetchAll(PDO::FETCH_COLUMN)));
$keys = array_values(array_diff($keys, array_merge(['schema_version'], INTENDED)));
$sum0 = sums($pdo, $copy, $before); $set0 = settingsOld($pdo, $copy, $keys);
$rows = array_sum(array_map(fn($s) => (int)explode(':', $s)[0], $sum0));
t("Prüfsummen erfasst: " . count($sum0) . " Tabellen, $rows Zeilen", count($sum0) > 30 && $rows > 0);

// 2) Migration
$backups0 = glob(D3_PRIVATE . '/backups/*vor-lernphase*') ?: [];
$res = migrate($copy);
t('Migrationen 16 bis 19 laufen durch', trim($res) === '[16,17,18,19]', $res);
t('Sicherung „vor-lernphase“ wurde vorher angelegt', count(glob(D3_PRIVATE . '/backups/*vor-lernphase*') ?: []) > count($backups0));
$sum1 = sums($pdo, $copy, $before);
$diff = array_keys(array_diff_assoc($sum0, $sum1));
t('Alle alten Daten identisch nach der Migration (Prüfsummen, ' . count($sum0) . ' Tabellen)', !$diff, implode(', ', $diff));
t('Alte Einstellungen unverändert (außer bewusst: ' . implode(', ', INTENDED) . ')', settingsOld($pdo, $copy, $keys) == $set0, json_encode(array_diff_assoc($set0, settingsOld($pdo, $copy, $keys))));
$new = array_diff(tables($pdo, $copy), array_keys($before));
t('Neue Tabellen angelegt (' . implode(', ', $new) . ')', count(array_intersect($new, ['d3_garmin_raw', 'd3_lern_imports', 'd3_tag_kennzahlen', 'd3_insights', 'd3_garmin_fetch_log', 'd3_garmin_fields', 'd3_garmin_reports', 'd3_activity_samples'])) === 8);
// 3) Rollback
runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback19.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback18.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback17.sql'); runSql($pdo, $copy, D3_PRIVATE . '/sql/rollback16.sql'); $pdo->exec("USE `$src`");
$diff = array_keys(array_diff_assoc($sum0, sums($pdo, $copy, $before)));
t('Rollback: alte Daten identisch', !$diff, implode(', ', $diff));
t('Rollback: neue Tabellen entfernt, Stand 15', !array_intersect(tables($pdo, $copy), ['d3_garmin_raw', 'd3_lern_imports', 'd3_tag_kennzahlen', 'd3_insights', 'd3_garmin_fetch_log', 'd3_garmin_fields', 'd3_garmin_reports', 'd3_activity_samples', 'd3_strava_activities', 'd3_run_metrics', 'd3_readiness_days', 'd3_suggestions', 'd3_exercise_map']) && $pdo->query("SELECT v FROM `$copy`.d3_settings WHERE k = 'schema_version'")->fetchColumn() === '15');
// 4) Erneut migrieren (wiederholbar, z. B. nach einem Rollback)
$res = migrate($copy);
$diff = array_keys(array_diff_assoc($sum0, sums($pdo, $copy, $before)));
t('Erneute Migration nach Rollback: läuft durch, Daten identisch', trim($res) === '[16,17,18,19]' && !$diff, $res . ' ' . implode(', ', $diff));
// Aufräumen
$pdo->exec("DROP DATABASE IF EXISTS `$copy`");
foreach (array_diff(glob(D3_PRIVATE . '/backups/*vor-lernphase*') ?: [], $backups0) as $f) @unlink($f);
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
