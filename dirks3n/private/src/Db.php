<?php
declare(strict_types=1);

/** Kleine Hülle um PDO (MySQL/MariaDB). */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = cfg('db');
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'], $c['name']);
            self::$pdo = new PDO($dsn, $c['user'], $c['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            // Datenbank-Zeitzone an PHP angleichen (wichtig für NOW())
            $offset = now()->format('P');
            self::$pdo->exec("SET time_zone = '" . $offset . "'");
        }
        return self::$pdo;
    }

    private static int $depth = 0;

    /** Transaktion starten (verschachtelbar über Savepoints, z. B. Selbsttest um eine Änderung herum) */
    public static function begin(): void
    {
        if (self::$depth === 0) { self::pdo()->beginTransaction(); if (class_exists('Settings', false)) Settings::flush(); }
        else self::pdo()->exec('SAVEPOINT sp' . self::$depth);
        self::$depth++;
    }

    public static function commit(): void
    {
        self::$depth = max(0, self::$depth - 1);
        if (self::$depth === 0) self::pdo()->commit();
        else self::pdo()->exec('RELEASE SAVEPOINT sp' . self::$depth);
    }

    public static function rollBack(): void
    {
        self::$depth = max(0, self::$depth - 1);
        if (class_exists('Settings', false)) Settings::flush();
        if (self::$depth === 0) { if (self::pdo()->inTransaction()) self::pdo()->rollBack(); }
        else self::pdo()->exec('ROLLBACK TO SAVEPOINT sp' . self::$depth);
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = [])
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }
}
