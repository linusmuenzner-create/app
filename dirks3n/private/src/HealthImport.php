<?php
declare(strict_types=1);

/**
 * Update 13 (A3): Ersatzwege, falls die Garmin-API (noch) nicht liefert:
 * - FIT-Dateien (Aktivitäten aus Garmin Connect: „Original exportieren“) → Trainings
 * - CSV aus Garmin Connect (Aktivitätenliste) oder eine einfache Tages-CSV (Datum + Spalten) → Trainings/Messwerte
 * - Kurzbefehl-Token (Apple Health) in den Einstellungen: gespeichert wird nur der Hash, das Token selbst siehst du einmal.
 * Alles idempotent: dieselbe Datei zweimal importieren ändert nichts doppelt.
 */
final class HealthImport
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    public const MAX_FILE = 5 * 1024 * 1024;
    public const RATE_PER_HOUR = 60;

    /** Tages-CSV: erlaubte Spalten → Metrik (deutsch und englisch, klein geschrieben, ohne Sonderzeichen verglichen) */
    public const DAY_COLUMNS = [
        'schritte' => 'steps', 'steps' => 'steps', 'ruhepuls' => 'resting_hr', 'restinghr' => 'resting_hr', 'restingheartrate' => 'resting_hr',
        'hrv' => 'hrv', 'hrvms' => 'hrv', 'schlafmin' => 'sleep_min', 'schlafminuten' => 'sleep_min', 'sleepmin' => 'sleep_min', 'sleepminutes' => 'sleep_min',
        'schlafh' => 'sleep_h', 'schlafstunden' => 'sleep_h', 'sleephours' => 'sleep_h', 'gewicht' => 'weight', 'gewichtkg' => 'weight', 'weight' => 'weight',
        'vo2max' => 'vo2max', 'fitnessalter' => 'fitness_age', 'fitnessage' => 'fitness_age', 'stress' => 'stress', 'bodybattery' => 'body_battery',
        'aktivekalorien' => 'active_kcal', 'activecalories' => 'active_kcal', 'spo2' => 'spo2', 'atemfrequenz' => 'resp_rate', 'respiration' => 'resp_rate',
    ];

    // ------------------------------------------------------------------ FIT
    public static function importFit(string $bin, string $name = 'aktivitaet.fit'): array
    {
        if (strlen($bin) > self::MAX_FILE) throw new InvalidArgumentException("$name: zu groß (höchstens 5 MB).");
        $acts = FitParser::activity($bin);
        $rows = [];
        foreach ($acts as $a) {
            $start = (new DateTimeImmutable('@' . $a['start_ts']))->setTimezone(new DateTimeZone('Europe/Berlin'));
            $rows[] = ['activity' => $a['activity'], 'type' => $a['type'], 'start' => $start->format('Y-m-d H:i:s'), 'end' => $start->modify('+' . (int)round($a['duration_min'] * 60) . ' seconds')->format('Y-m-d H:i:s'),
                'duration_min' => $a['duration_min'], 'energy_kcal' => $a['energy_kcal'], 'distance_km' => $a['distance_km'], 'avg_hr' => $a['avg_hr']];
        }
        $n = GarminSync::storeWorkouts($rows, 'garmin');
        Aggregator::recomputeDays(array_map(fn($r) => substr($r['start'], 0, 10), $rows));
        self::log('fit', $name, $n);
        return ['name' => $name, 'kind' => 'FIT-Aktivität', 'workouts' => $n, 'samples' => 0, 'items' => array_map(fn($r) => $r['activity'] . ' am ' . (new DateTimeImmutable($r['start']))->format('j.n. H:i') . ' (' . round($r['duration_min']) . ' min)', $rows)];
    }

    // ------------------------------------------------------------------ CSV
    public static function key(string $h): string
    {
        $h = mb_strtolower(trim($h, " \t\"\u{FEFF}"));
        $h = strtr($h, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'ø' => '']);
        return preg_replace('/[^a-z0-9]/', '', $h) ?? '';
    }

    public static function number(string $s): ?float
    {
        $s = trim(str_replace(["\u{00A0}", ' ', '"'], '', $s));
        if ($s === '' || $s === '--' || $s === '-') return null;
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $s)) $s = str_replace(['.', ','], ['', '.'], $s);       // 1.234,5
        elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $s)) $s = str_replace(',', '', $s);                   // 1,234.5
        else $s = str_replace(',', '.', $s);
        return is_numeric($s) ? (float)$s : null;
    }

    /** „01:02:03“, „45:10“ oder Minuten → Minuten */
    public static function minutes(string $s): ?float
    {
        $s = trim($s, " \"");
        if (preg_match('/^(\d+):(\d{2}):(\d{2})(?:[.,]\d+)?$/', $s, $m)) return round((int)$m[1] * 60 + (int)$m[2] + (int)$m[3] / 60, 1);
        if (preg_match('/^(\d+):(\d{2})(?:[.,]\d+)?$/', $s, $m)) return round((int)$m[1] + (int)$m[2] / 60, 1);
        return self::number($s);
    }

    public static function date(string $s): ?string
    {
        $s = trim($s, " \"");
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'd.m.Y H:i:s', 'd.m.Y H:i', 'Y-m-d', 'd.m.Y', 'm/d/Y H:i', 'm/d/Y'] as $f) {
            $d = DateTimeImmutable::createFromFormat('!' . $f, $s, new DateTimeZone('Europe/Berlin'));
            if ($d && $d->format($f) === $s) return $d->format('Y-m-d H:i:s');
        }
        return null;
    }

    public static function importCsv(string $text, string $name = 'daten.csv'): array
    {
        if (strlen($text) > self::MAX_FILE) throw new InvalidArgumentException("$name: zu groß (höchstens 5 MB).");
        $text = preg_replace('/^\x{FEFF}/u', '', $text) ?? $text;
        $lines = preg_split('/\r\n|\n|\r/', trim($text)) ?: [];
        if (count($lines) < 2) throw new InvalidArgumentException("$name: keine Datenzeilen gefunden.");
        $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : (substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : ',');
        $head = array_map([self::class, 'key'], str_getcsv($lines[0], $delim, '"', ''));
        $col = fn(array $names) => array_values(array_intersect($names, $head))[0] ?? null;
        $idx = array_flip($head);
        $actCol = $col(['aktivitatstyp', 'activitytype']);
        $dateCol = $col(['datum', 'date', 'tag', 'day', 'calendardate']);
        if ($dateCol === null) throw new InvalidArgumentException("$name: Spalte „Datum“ (oder „Date“) fehlt. Gefunden: " . implode(', ', array_slice($head, 0, 8)));
        $errors = []; $days = []; $workouts = []; $samples = [];
        foreach (array_slice($lines, 1) as $i => $line) {
            if (trim($line) === '') continue;
            $c = str_getcsv($line, $delim, '"', '');
            $get = fn(?string $k) => $k !== null && isset($idx[$k]) ? (string)($c[$idx[$k]] ?? '') : '';
            $at = self::date($get($dateCol));
            if (!$at) { $errors[] = 'Zeile ' . ($i + 2) . ': Datum „' . mb_substr($get($dateCol), 0, 20) . '“ nicht erkannt.'; continue; }
            if ($actCol !== null) {
                $dur = self::minutes($get($col(['zeit', 'time', 'dauer', 'duration', 'verstrichenezeit', 'elapsedtime'])));
                if (!$dur || $dur < 1) { $errors[] = 'Zeile ' . ($i + 2) . ': Dauer fehlt.'; continue; }
                $type = $get($actCol);
                $dist = self::number($get($col(['distanz', 'distance'])));
                $workouts[] = ['activity' => mb_substr($type ?: 'Training', 0, 80), 'type' => $type, 'start' => $at, 'end' => (new DateTimeImmutable($at))->modify('+' . (int)round($dur * 60) . ' seconds')->format('Y-m-d H:i:s'),
                    'duration_min' => $dur, 'energy_kcal' => self::number($get($col(['kalorien', 'calories']))), 'distance_km' => $dist,
                    'avg_hr' => self::number($get($col(['oherzfrequenz', 'herzfrequenz', 'avghr', 'averagehr', 'durchschnittlicheherzfrequenz'])))];
                $days[] = substr($at, 0, 10);
                continue;
            }
            $day = substr($at, 0, 10);
            foreach ($head as $k) {
                $metric = self::DAY_COLUMNS[$k] ?? null;
                if (!$metric) continue;
                $v = self::number($get($k));
                if ($v === null) continue; // leere Zelle = fehlender Wert, nie 0
                if ($metric === 'sleep_h') { $metric = 'sleep_min'; $v = round($v * 60); }
                if ($metric === 'sleep_min') {
                    // Schlaf als Intervall, das am Morgen dieses Tages endet (zählt so zum Aufwach-Tag)
                    $end = new DateTimeImmutable("$day 07:00:00");
                    $samples[] = ['metric' => 'sleep', 'start' => $end->modify('-' . (int)$v . ' minutes')->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s'), 'value' => null, 'text' => 'asleep'];
                } else {
                    $samples[] = ['metric' => $metric, 'start' => "$day 00:00:00", 'end' => "$day 23:59:00", 'value' => $v, 'text' => ''];
                }
                $days[] = $day;
            }
        }
        if (!$workouts && !$samples) throw new InvalidArgumentException("$name: nichts Verwertbares gefunden." . ($errors ? ' ' . implode(' ', array_slice($errors, 0, 3)) : ' Bekannte Spalten: Datum plus z. B. Schritte, Ruhepuls, HRV, Schlaf_min, Gewicht, VO2max.'));
        $nw = GarminSync::storeWorkouts($workouts, 'garmin');
        $ns = GarminSync::storeSamples($samples, 'garmin_csv');
        Aggregator::recomputeDays(array_values(array_unique($days)));
        if (class_exists('Body')) foreach (array_unique($days) as $d) Body::refreshDay($d);
        self::log('csv', $name, $nw + $ns);
        return ['name' => $name, 'kind' => $workouts ? 'CSV-Aktivitäten' : 'CSV-Tageswerte', 'workouts' => $nw, 'samples' => $ns, 'errors' => array_slice($errors, 0, 20), 'items' => []];
    }

    private static function log(string $kind, string $name, int $n): void
    {
        try { Db::run('INSERT INTO d3_sync_log (kind, items, info) VALUES (?, ?, ?)', ['import_' . $kind, $n, mb_substr($name, 0, 190)]); } catch (Throwable $e) { /* Protokoll ist optional */ }
    }

    // ------------------------------------------------------------------ Kurzbefehl-Token (Apple Health) mit Ratenbegrenzung
    /** Neues Token erzeugen: nur der Hash wird gespeichert, das Token selbst wird genau einmal zurückgegeben */
    public static function newIngestToken(): array
    {
        $t = 'd3i_' . bin2hex(random_bytes(24));
        Settings::set('ingest_token_hash', hash('sha256', $t));
        Settings::set('ingest_token_tail', substr($t, -4));
        Settings::set('ingest_token_at', now()->format('Y-m-d H:i'));
        return ['token' => $t, 'masked' => '••••' . substr($t, -4)];
    }

    public static function deleteIngestToken(): void
    {
        foreach (['ingest_token_hash', 'ingest_token_tail', 'ingest_token_at'] as $k) Settings::set($k, null);
    }

    public static function ingestTokenStatus(): array
    {
        $h = (string)Settings::get('ingest_token_hash', '');
        return ['set' => $h !== '', 'masked' => $h !== '' ? '••••' . Settings::get('ingest_token_tail', '') : '', 'at' => Settings::get('ingest_token_at'),
            'legacy' => (string)cfg('ingest_token', '') !== '', 'url' => rtrim((string)cfg('base_url', ''), '/') . '/ingest.php', 'rate' => self::RATE_PER_HOUR];
    }

    /** Token aus der Kopfzeile prüfen: Einstellungs-Token (Hash) oder das alte aus config.php */
    public static function tokenOk(?string $given): bool
    {
        if ($given === null || $given === '') return false;
        $h = (string)Settings::get('ingest_token_hash', '');
        if ($h !== '' && hash_equals($h, hash('sha256', $given))) return true;
        $legacy = (string)cfg('ingest_token', '');
        return $legacy !== '' && hash_equals($legacy, $given);
    }

    /** Höchstens RATE_PER_HOUR Aufrufe je Stunde (auch fehlgeschlagene zählen) */
    public static function rateOk(?int $now = null): bool
    {
        $now ??= time();
        $slot = date('YmdH', $now);
        $r = (array)Settings::get('ingest_rate', []);
        $n = ($r['slot'] ?? '') === $slot ? (int)$r['n'] + 1 : 1;
        Settings::set('ingest_rate', ['slot' => $slot, 'n' => $n]);
        return $n <= self::RATE_PER_HOUR;
    }
}
