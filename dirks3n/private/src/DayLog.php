<?php
declare(strict_types=1);

/**
 * Update 12 – Tageswerte für die Startseite: Wasser, Stimmung, Energie, "Eine Zeile am Tag".
 * Nur was du selbst einträgst. Leere Werte bleiben leer (nichts wird geschätzt).
 * Diese Werte gehen nicht an die KI.
 */
final class DayLog
{
    public const GLASS_ML = 250;
    public const DEFAULT_GOAL_ML = 2000;

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_day_log');
    }

    public static function goalMl(): int
    {
        $g = (int)Settings::get('water_goal_ml', self::DEFAULT_GOAL_ML);
        return max(500, min(6000, $g));
    }

    public static function get(string $day): array
    {
        $row = self::available() ? Db::one('SELECT * FROM d3_day_log WHERE day = ?', [$day]) : null;
        return [
            'day' => $day,
            'water_ml' => $row && $row['water_ml'] !== null ? (int)$row['water_ml'] : null,
            'mood' => $row && $row['mood'] !== null ? (int)$row['mood'] : null,
            'energy' => $row && $row['energy'] !== null ? (int)$row['energy'] : null,
            'line' => $row['line'] ?? null,
            'soreness' => $row && isset($row['soreness']) && $row['soreness'] !== null ? (int)$row['soreness'] : null,
            'sore_where' => $row['sore_where'] ?? null,
            'water_goal_ml' => self::goalMl(),
            'glass_ml' => self::GLASS_ML,
            'available' => self::available(),
        ];
    }

    /**
     * Teilweise speichern: nur die übergebenen Felder ändern.
     * water_add (ml, auch negativ) addiert zum aktuellen Wert; water_ml setzt ihn.
     */
    public static function save(string $day, array $in): array
    {
        if (!self::available()) throw new RuntimeException('Die Tageswerte sind noch nicht eingerichtet. Bitte die App einmal neu laden.');
        if ($day > today()) throw new InvalidArgumentException('Für die Zukunft kann noch nichts eingetragen werden.');
        $cur = self::get($day);
        $set = [];
        if (array_key_exists('water_add', $in)) {
            $set['water_ml'] = max(0, min(10000, (int)($cur['water_ml'] ?? 0) + (int)$in['water_add']));
        }
        if (array_key_exists('water_ml', $in)) {
            $set['water_ml'] = $in['water_ml'] === null ? null : max(0, min(10000, (int)$in['water_ml']));
        }
        foreach (['mood', 'energy', 'soreness'] as $k) {
            if (array_key_exists($k, $in)) {
                $v = $in[$k];
                $set[$k] = ($v === null || $v === '' || (int)$v === 0) ? null : max(1, min(5, (int)$v));
            }
        }
        if (array_key_exists('line', $in)) {
            $l = trim(preg_replace('/\s+/u', ' ', (string)$in['line']));
            $set['line'] = $l === '' ? null : mb_substr($l, 0, 280);
        }
        if (array_key_exists('sore_where', $in)) {
            $w = array_values(array_intersect((array)(is_string($in['sore_where']) ? explode(',', $in['sore_where']) : $in['sore_where']), ['beine', 'ruecken', 'brust', 'schultern', 'arme', 'rumpf']));
            $set['sore_where'] = $w ? implode(',', $w) : null;
        }
        if (!$set) return $cur;
        $cols = array_keys($set);
        $sql = 'INSERT INTO d3_day_log (day, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ') ON DUPLICATE KEY UPDATE '
            . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols));
        Db::run($sql, array_merge([$day], array_values($set)));
        return self::get($day);
    }

    /** Wasser der letzten 7 Tage (für den Wochenbalken), null = nichts eingetragen */
    public static function waterWeek(string $day): array
    {
        $from = (new DateTimeImmutable($day))->modify('-6 days')->format('Y-m-d');
        $rows = self::available() ? Db::all('SELECT day, water_ml FROM d3_day_log WHERE day BETWEEN ? AND ?', [$from, $day]) : [];
        $by = [];
        foreach ($rows as $r) $by[$r['day']] = $r['water_ml'] !== null ? (int)$r['water_ml'] : null;
        $out = [];
        for ($i = 0; $i < 7; $i++) {
            $d = (new DateTimeImmutable($from))->modify("+$i days")->format('Y-m-d');
            $out[] = $by[$d] ?? null;
        }
        return $out;
    }
}
