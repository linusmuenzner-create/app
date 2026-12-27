<?php
declare(strict_types=1);

/**
 * Update 13 (A3): kleiner FIT-Leser in reinem PHP (kein Zusatzpaket nötig, läuft auf ALL-INKL).
 * Versteht: Kopf (12/14 Byte), Definitions- und Datennachrichten, Entwicklerfelder (werden übersprungen),
 * komprimierte Zeitstempel, Little/Big Endian, Prüfsumme (CRC). Ausgewertet werden Sitzung (18), Messpunkte (20),
 * Runden (19) und Aktivität (34). Andere Nachrichten werden gelesen, aber nicht genutzt.
 */
final class FitParser
{
    public const FIT_EPOCH = 631065600; // 31.12.1989 00:00 UTC
    private const CRC_TABLE = [0x0000, 0xCC01, 0xD801, 0x1400, 0xF001, 0x3C00, 0x2800, 0xE401, 0xA001, 0x6C00, 0x7800, 0xB401, 0x5000, 0x9C01, 0x8801, 0x4400];
    /** Basistyp → [Bytes, pack-Code LE, pack-Code BE, ungültiger Wert] */
    private const TYPES = [
        0x00 => [1, 'C', 'C', 0xFF], 0x01 => [1, 'c', 'c', 0x7F], 0x02 => [1, 'C', 'C', 0xFF],
        0x83 => [2, 's', 's', 0x7FFF], 0x84 => [2, 'v', 'n', 0xFFFF], 0x85 => [4, 'l', 'l', 0x7FFFFFFF], 0x86 => [4, 'V', 'N', 0xFFFFFFFF],
        0x07 => [1, 'a', 'a', null], 0x88 => [4, 'g', 'G', null], 0x89 => [8, 'e', 'E', null],
        0x0A => [1, 'C', 'C', 0], 0x8B => [2, 'v', 'n', 0], 0x8C => [4, 'V', 'N', 0], 0x0D => [1, 'C', 'C', 0xFF],
        0x8E => [8, 'q', 'q', null], 0x8F => [8, 'P', 'J', null], 0x90 => [8, 'P', 'J', 0],
    ];
    public const SPORT = [0 => 'Training', 1 => 'Laufen', 2 => 'Radfahren', 4 => 'Fitnessgerät', 5 => 'Schwimmen', 10 => 'Training', 11 => 'Gehen', 15 => 'Rudern', 17 => 'Wandern', 19 => 'Paddeln', 37 => 'Stand-up-Paddling', 43 => 'Yoga'];
    public const SUB_SPORT = [1 => 'Laufband', 6 => 'Indoor-Radfahren', 14 => 'Rudergerät', 15 => 'Crosstrainer', 20 => 'Krafttraining', 26 => 'Cardio', 43 => 'Yoga', 45 => 'Trailrunning', 50 => 'HIIT'];

    public static function crc(string $data): int
    {
        $crc = 0;
        $n = strlen($data);
        for ($i = 0; $i < $n; $i++) {
            $b = ord($data[$i]);
            $tmp = self::CRC_TABLE[$crc & 0xF]; $crc = ($crc >> 4) & 0x0FFF; $crc = $crc ^ $tmp ^ self::CRC_TABLE[$b & 0xF];
            $tmp = self::CRC_TABLE[$crc & 0xF]; $crc = ($crc >> 4) & 0x0FFF; $crc = $crc ^ $tmp ^ self::CRC_TABLE[($b >> 4) & 0xF];
        }
        return $crc;
    }

    /** @return array{messages: array<int, list<array>>, warnings: list<string>} */
    public static function parse(string $bin): array
    {
        $len = strlen($bin);
        if ($len < 14) throw new InvalidArgumentException('Die Datei ist zu klein für eine FIT-Datei.');
        $hs = ord($bin[0]);
        if (($hs !== 12 && $hs !== 14) || substr($bin, 8, 4) !== '.FIT') throw new InvalidArgumentException('Das ist keine FIT-Datei (Kennung „.FIT“ fehlt).');
        $dataSize = unpack('V', substr($bin, 4, 4))[1];
        if ($hs + $dataSize + 2 > $len) throw new InvalidArgumentException('Die FIT-Datei ist unvollständig (abgebrochener Download?).');
        $warnings = [];
        $crcStored = unpack('v', substr($bin, $hs + $dataSize, 2))[1];
        if ($crcStored !== 0 && self::crc(substr($bin, 0, $hs + $dataSize)) !== $crcStored) throw new InvalidArgumentException('Die FIT-Datei ist beschädigt (Prüfsumme stimmt nicht).');
        $pos = $hs; $end = $hs + $dataSize;
        $defs = []; $msgs = []; $lastTs = 0; $guard = 0;
        while ($pos < $end && $guard++ < 2000000) {
            $h = ord($bin[$pos++]);
            if ($h & 0x80) { // komprimierter Zeitstempel
                $local = ($h >> 5) & 0x03; $off = $h & 0x1F;
                $ts = ($lastTs & ~0x1F) + $off; if ($off < ($lastTs & 0x1F)) $ts += 0x20;
                $lastTs = $ts;
                if (!isset($defs[$local])) throw new InvalidArgumentException('FIT-Datei fehlerhaft (Daten ohne Definition).');
                [$rec, $pos] = self::readData($bin, $pos, $defs[$local]);
                $rec[253] = $ts;
                $msgs[$defs[$local]['global']][] = $rec;
                continue;
            }
            $local = $h & 0x0F;
            if ($h & 0x40) { // Definition
                $arch = ord($bin[$pos + 1]);
                $global = unpack($arch ? 'n' : 'v', substr($bin, $pos + 2, 2))[1];
                $nf = ord($bin[$pos + 4]); $pos += 5;
                $fields = [];
                for ($i = 0; $i < $nf; $i++) { $fields[] = [ord($bin[$pos]), ord($bin[$pos + 1]), ord($bin[$pos + 2])]; $pos += 3; }
                $dev = 0;
                if ($h & 0x20) { $nd = ord($bin[$pos++]); for ($i = 0; $i < $nd; $i++) { $dev += ord($bin[$pos + 1]); $pos += 3; } }
                $defs[$local] = ['global' => $global, 'arch' => $arch, 'fields' => $fields, 'dev' => $dev];
                continue;
            }
            if (!isset($defs[$local])) throw new InvalidArgumentException('FIT-Datei fehlerhaft (Daten ohne Definition).');
            [$rec, $pos] = self::readData($bin, $pos, $defs[$local]);
            if (isset($rec[253]) && is_int($rec[253])) $lastTs = $rec[253];
            $msgs[$defs[$local]['global']][] = $rec;
        }
        return ['messages' => $msgs, 'warnings' => $warnings];
    }

    private static function readData(string $bin, int $pos, array $def): array
    {
        $rec = [];
        foreach ($def['fields'] as [$num, $size, $type]) {
            $raw = substr($bin, $pos, $size); $pos += $size;
            $t = self::TYPES[$type] ?? null;
            if ($t === null || strlen($raw) < $t[0]) continue;
            if ($type === 0x07) { $rec[$num] = rtrim($raw, "\0"); continue; }
            $v = unpack($def['arch'] ? $t[2] : $t[1], substr($raw, 0, $t[0]))[1];
            if ($def['arch'] && in_array($type, [0x83, 0x85], true)) { // vorzeichenbehaftet, Big Endian
                $v = unpack('N', str_pad(substr($raw, 0, $t[0]), 4, "\0", STR_PAD_LEFT))[1];
                $bits = $t[0] * 8; if ($v >= 2 ** ($bits - 1)) $v -= 2 ** $bits;
            }
            if ($t[3] !== null && $v === $t[3]) continue; // ungültig = nicht vorhanden
            $rec[$num] = $v;
        }
        $pos += $def['dev'];
        return [$rec, $pos];
    }

    public static function toUnix(int $fitTs): int
    {
        return $fitTs + self::FIT_EPOCH;
    }

    /** Zusammenfassung einer Aktivität (für die Trainingsliste) */
    public static function activity(string $bin): array
    {
        $p = self::parse($bin);
        $m = $p['messages'];
        $sessions = $m[18] ?? [];
        $records = $m[20] ?? [];
        if (!$sessions && !$records) throw new InvalidArgumentException('In der FIT-Datei ist keine Aktivität (eventuell eine Tages- oder Einstellungsdatei).');
        $out = [];
        foreach ($sessions ?: [[]] as $s) {
            $start = isset($s[2]) ? self::toUnix((int)$s[2]) : (isset($records[0][253]) ? self::toUnix((int)$records[0][253]) : null);
            if (!$start) continue;
            $dur = isset($s[7]) ? $s[7] / 1000 : (isset($s[8]) ? $s[8] / 1000 : (isset($records[0][253]) ? self::toUnix((int)end($records)[253]) - $start : 0));
            $hr = array_values(array_filter(array_map(fn($r) => $r[3] ?? null, $records), fn($x) => $x !== null && $x > 25 && $x < 240));
            $sport = (int)($s[5] ?? 0); $sub = (int)($s[6] ?? 0);
            $name = self::SUB_SPORT[$sub] ?? self::SPORT[$sport] ?? 'Training';
            $type = match (true) { $sub === 20 => 'Krafttraining', $sub === 43 || $sport === 43 => 'Yoga', $sub === 50 => 'HIIT', $sport === 1 => 'Laufen', $sport === 2 => 'Radfahren', $sport === 11 => 'Gehen', $sport === 17 => 'Wandern', $sport === 5 => 'Schwimmen', default => $name };
            $out[] = ['activity' => $name, 'type' => $type, 'start_ts' => $start, 'duration_min' => round($dur / 60, 1),
                'distance_km' => isset($s[9]) ? round($s[9] / 100000, 2) : null, 'energy_kcal' => isset($s[11]) ? (float)$s[11] : null,
                'avg_hr' => isset($s[16]) ? (float)$s[16] : ($hr ? round(array_sum($hr) / count($hr), 1) : null), 'max_hr' => isset($s[17]) ? (float)$s[17] : ($hr ? (float)max($hr) : null),
                'hr_points' => count($hr)];
        }
        if (!$out) throw new InvalidArgumentException('Die Aktivität hat keine Startzeit.');
        return $out;
    }

    // ------------------------------------------------------------------ Update 15: Zeitreihe, Runden, Sitzungen (umgerechnet)
    /**
     * Messpunkte, Runden und Sitzungen in normalen Einheiten.
     * - Zeit: Unix-Sekunden.
     * - Strecke: m. Tempo: m/s. Höhe: m. Kadenz: 1/min. Leistung: W. Temperatur: °C. GPS: Grad.
     * Ungültige Werte bleiben null.
     */
    public static function detail(string $bin): array
    {
        $p = self::parse($bin);
        $m = $p['messages'];
        $sc = fn(array $v, int $k, float $div, float $off = 0) => isset($v[$k]) && is_numeric($v[$k]) ? round($v[$k] / $div - $off, 3) : null;
        $semi = fn(array $v, int $k) => isset($v[$k]) && is_int($v[$k]) ? round($v[$k] * (180 / 2147483648), 6) : null;
        $records = [];
        foreach ($m[20] ?? [] as $v) {
            if (!isset($v[253])) continue;
            $records[] = ['ts' => self::toUnix((int)$v[253]), 'hr' => $v[3] ?? null, 'cad' => $v[4] ?? null, 'power' => $v[7] ?? null, 'temp' => $v[13] ?? null,
                'dist' => $sc($v, 5, 100), 'speed' => $sc($v, 73, 1000) ?? $sc($v, 6, 1000), 'elev' => $sc($v, 78, 5, 500) ?? $sc($v, 2, 5, 500),
                'lat' => $semi($v, 0), 'lon' => $semi($v, 1)];
        }
        $lap = fn(array $v, bool $sess) => array_filter(['start' => isset($v[2]) ? self::toUnix((int)$v[2]) : null, 'elapsed_s' => $sc($v, 7, 1000), 'timer_s' => $sc($v, 8, 1000),
            'dist_m' => $sc($v, 9, 100), 'avg_hr' => $v[$sess ? 16 : 15] ?? null, 'max_hr' => $v[$sess ? 17 : 16] ?? null, 'avg_speed' => $sc($v, $sess ? 14 : 13, 1000),
            'kcal' => $v[11] ?? null], fn($x) => $x !== null);
        $counts = [];
        foreach ($m as $g => $list) $counts[$g] = count($list);
        return ['records' => $records, 'laps' => array_map(fn($v) => $lap($v, false), $m[19] ?? []), 'sessions' => array_map(fn($v) => $lap($v, true), $m[18] ?? []), 'counts' => $counts];
    }

    /** Zeitreihe einer Aktivität speichern (Sekunden ab Start, gleiche Sekunde: der letzte Wert gilt). @return int Punkte */
    public static function storeSamples(int $workoutId, array $records, int $startTs): int
    {
        if (!$records || !Aggregator::hasTable('d3_activity_samples')) return 0;
        Db::run('DELETE FROM d3_activity_samples WHERE workout_id = ?', [$workoutId]);
        $rows = [];
        foreach ($records as $r) {
            $t = (int)$r['ts'] - $startTs;
            if ($t < 0 || $t > 86400 * 2) continue;
            $rows[$t] = [$workoutId, $t, $r['hr'] ?? null, $r['speed'] ?? null, $r['dist'] ?? null, $r['elev'] ?? null, $r['cad'] ?? null, $r['power'] ?? null, $r['temp'] ?? null, $r['lat'] ?? null, $r['lon'] ?? null];
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            $args = [];
            foreach ($chunk as $r) array_push($args, ...$r);
            Db::run('INSERT INTO d3_activity_samples (workout_id, t, hr, speed, dist, elev, cad, power, temp, lat, lon) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?)')) . ' ON DUPLICATE KEY UPDATE hr = VALUES(hr), speed = VALUES(speed), dist = VALUES(dist), elev = VALUES(elev)', $args);
        }
        return count($rows);
    }

    // ------------------------------------------------------------------ Für Tests: kleine FIT-Datei schreiben
    public static function build(array $messages): string
    {
        $data = ''; $local = 0;
        foreach ($messages as [$global, $fields]) { // $fields: [[num, basetype, value], …]
            $data .= chr(0x40 | $local) . "\0\0" . pack('v', $global) . chr(count($fields));
            foreach ($fields as [$num, $type]) $data .= chr($num) . chr(self::TYPES[$type][0]) . chr($type);
            $data .= chr($local);
            foreach ($fields as [$num, $type, $val]) $data .= pack(self::TYPES[$type][1], $val);
        }
        $head = chr(12) . chr(0x20) . pack('v', 2132) . pack('V', strlen($data)) . '.FIT';
        $file = $head . $data;
        return $file . pack('v', self::crc($file));
    }
}
