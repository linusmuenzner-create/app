<?php
declare(strict_types=1);

/**
 * Datenbank-Sicherung als SQL-Datei (gzip) in private/backups/.
 * - automatisch vor jeder Datenbank-Änderung (Migration)
 * - per Knopf im Profil
 * Wiederherstellen: Datei in phpMyAdmin → Importieren (gz wird direkt gelesen).
 */
final class Backup
{
    private const KEEP = 8;
    private const CHUNK = 2000;

    public static function dir(): string
    {
        $d = D3_PRIVATE . '/backups';
        if (!is_dir($d)) {
            @mkdir($d, 0700, true);
            @file_put_contents($d . '/.htaccess', "Require all denied\n");
        }
        return $d;
    }

    /** Sicherung aller d3_-Tabellen. Gibt den Dateinamen zurück. */
    public static function create(string $label = 'manuell'): string
    {
        @set_time_limit(300);
        $name = 'dirks3n-' . now()->format('Ymd-His') . '-' . preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($label)) . '.sql.gz';
        $path = self::dir() . '/' . $name;
        $gz = gzopen($path, 'wb6');
        if (!$gz) throw new RuntimeException('Sicherung konnte nicht geschrieben werden (Ordner private/backups).');
        $pdo = Db::pdo();
        gzwrite($gz, "-- dirks3n Sicherung " . now()->format('Y-m-d H:i:s') . " ($label)\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = Db::all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'd3\\_%' ORDER BY table_name");
        foreach ($tables as $row) {
            $t = $row['t'];
            $create = Db::one("SHOW CREATE TABLE `$t`");
            gzwrite($gz, "DROP TABLE IF EXISTS `$t`;\n" . ($create['Create Table'] ?? '') . ";\n");
            $offset = 0;
            while (true) {
                $rows = Db::all("SELECT * FROM `$t` LIMIT " . self::CHUNK . " OFFSET $offset");
                if (!$rows) break;
                $cols = '`' . implode('`,`', array_keys($rows[0])) . '`';
                $vals = [];
                foreach ($rows as $r) {
                    $vals[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ')';
                }
                foreach (array_chunk($vals, 200) as $part) {
                    gzwrite($gz, "INSERT INTO `$t` ($cols) VALUES\n" . implode(",\n", $part) . ";\n");
                }
                $offset += self::CHUNK;
                if (count($rows) < self::CHUNK) break;
            }
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        self::prune();
        app_log("Sicherung erstellt: $name");
        return $name;
    }

    public static function list(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/dirks3n-*.sql.gz') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size_kb' => (int)round(filesize($f) / 1024), 'at' => date('Y-m-d H:i', (int)filemtime($f))];
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }

    /** Pfad einer vorhandenen Sicherung (nur Dateinamen aus der Liste zulassen) */
    public static function path(string $name): string
    {
        if (!preg_match('/^dirks3n-[0-9]{8}-[0-9]{6}-[a-z0-9-]+\.sql\.gz$/', $name)) throw new InvalidArgumentException('Ungültiger Dateiname');
        $p = self::dir() . '/' . $name;
        if (!is_file($p)) throw new InvalidArgumentException('Sicherung nicht gefunden');
        return $p;
    }

    private static function prune(): void
    {
        $files = glob(self::dir() . '/dirks3n-*.sql.gz') ?: [];
        rsort($files);
        foreach (array_slice($files, self::KEEP) as $f) @unlink($f);
    }
}
