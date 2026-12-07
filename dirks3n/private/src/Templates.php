<?php
declare(strict_types=1);

/**
 * Trainingsvorlagen: woher sie kommen (in dieser Reihenfolge versucht)
 *  1. Lyfta-API (GET /templates) – falls Lyfta sie über die API herausgibt
 *  2. dein Verlauf: Lyfta-Trainings mit gleichem Namen, die du mind. 2-mal gemacht hast
 *  3. CSV-Export aus der Lyfta-App (Einstellungen → Daten exportieren), hier hochladen
 * Eine Vorlage kann für einen Tag eingeplant werden – das läuft als normale Planänderung (mit Rückgängig).
 */
final class Templates
{
    public static function available(): bool
    {
        return Aggregator::hasTable('d3_train_templates');
    }

    public static function all(): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all('SELECT * FROM d3_train_templates ORDER BY used_count DESC, updated_at DESC LIMIT 60'));
    }

    private static function present(array $r): array
    {
        $ex = (array)json_decode((string)$r['exercises_json'], true);
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'source' => $r['source'], 'exercises' => $ex, 'count' => count($ex),
            'minutes' => self::minutes($ex), 'used' => (int)$r['used_count'], 'last_used' => $r['last_used']];
    }

    /** grobe Dauer: 2,5 min je Satz + 8 min Aufwärmen */
    private static function minutes(array $ex): int
    {
        $sets = array_sum(array_map(fn($e) => max(1, (int)($e['sets'] ?? 3)), $ex));
        return (int)min(120, round(8 + $sets * 2.5));
    }

    private static function upsert(string $name, string $source, array $ex, string $extId = ''): bool
    {
        $name = trim(mb_substr(Ai::stripEmoji($name), 0, 160));
        $ex = array_values(array_filter(array_map(fn($e) => [
            'name' => trim(mb_substr((string)($e['name'] ?? ''), 0, 120)),
            'sets' => max(1, min(10, (int)($e['sets'] ?? 3))),
            'reps' => max(0, min(100, (int)($e['reps'] ?? 0))),
            'weight' => isset($e['weight']) && $e['weight'] !== null ? round((float)$e['weight'], 1) : null,
        ], $ex), fn($e) => $e['name'] !== ''));
        if ($name === '' || !$ex) return false;
        $cur = Db::one('SELECT id, source FROM d3_train_templates WHERE name = ?', [$name]);
        $rank = ['history' => 1, 'csv' => 2, 'lyfta' => 3];
        if ($cur && ($rank[$cur['source']] ?? 0) > ($rank[$source] ?? 0)) return false; // bessere Quelle nicht überschreiben
        Db::run('INSERT INTO d3_train_templates (name, source, ext_id, exercises_json) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE source = VALUES(source), ext_id = VALUES(ext_id), exercises_json = VALUES(exercises_json)',
            [$name, $source, $extId, json_encode(array_slice($ex, 0, 15), JSON_UNESCAPED_UNICODE)]);
        return true;
    }

    // ------------------------------------------------------------------ 1. Lyfta-API

    public static function fetchLyfta(): array
    {
        if (!Lyfta::configured()) return ['ok' => false, 'count' => 0, 'message' => 'Lyfta ist nicht verbunden'];
        try {
            $res = Lyfta::get('/templates', ['limit' => 100]);
        } catch (Throwable $e) {
            return ['ok' => false, 'count' => 0, 'message' => 'Lyfta gibt Vorlagen nicht über die API heraus (' . $e->getMessage() . '). Nutze den Verlauf oder den CSV-Export.'];
        }
        $list = $res['data']['results'] ?? $res['data'] ?? $res['templates'] ?? $res['results'] ?? [];
        $n = 0;
        foreach ((array)$list as $t) {
            if (!is_array($t)) continue;
            $ex = [];
            foreach ((array)($t['exercises'] ?? $t['template_exercises'] ?? []) as $e) {
                $sets = (array)($e['sets'] ?? []);
                $first = is_array($sets[0] ?? null) ? $sets[0] : [];
                $ex[] = ['name' => $e['exercise_name'] ?? $e['name'] ?? ($e['exercise']['name'] ?? ''), 'sets' => is_array($e['sets'] ?? null) ? count($sets) : (int)($e['sets'] ?? 3),
                    'reps' => (int)($first['reps'] ?? $e['reps'] ?? 0), 'weight' => $first['weight'] ?? null];
            }
            if (self::upsert((string)($t['title'] ?? $t['name'] ?? ''), 'lyfta', $ex, (string)($t['id'] ?? ''))) $n++;
        }
        return ['ok' => true, 'count' => $n, 'message' => $n ? "$n Vorlagen aus Lyfta übernommen" : 'Lyfta hat keine Vorlagen geliefert – nutze den Verlauf oder den CSV-Export.'];
    }

    // ------------------------------------------------------------------ 2. Verlauf

    public static function fromHistory(): array
    {
        if (!Lyfta::available()) return ['count' => 0];
        $titles = Db::all("SELECT title, COUNT(*) n, MAX(id) last_id FROM d3_lyfta_workouts WHERE title <> '' AND performed_at >= ? GROUP BY title HAVING n >= 2 ORDER BY n DESC LIMIT 30",
            [now()->modify('-365 days')->format('Y-m-d')]);
        $n = 0;
        foreach ($titles as $t) {
            $ex = [];
            foreach (Db::all('SELECT exercise_name, ex_order, COUNT(*) sets, MAX(weight) w, MAX(reps) r FROM d3_lyfta_sets WHERE workout_id = ? AND set_type = 0 GROUP BY exercise_name, ex_order ORDER BY ex_order', [$t['last_id']]) as $s) {
                $ex[] = ['name' => $s['exercise_name'], 'sets' => (int)$s['sets'], 'reps' => (int)$s['r'], 'weight' => $s['w'] !== null ? (float)$s['w'] : null];
            }
            if (self::upsert((string)$t['title'], 'history', $ex)) $n++;
        }
        return ['count' => $n];
    }

    // ------------------------------------------------------------------ 3. CSV

    /**
     * CSV lesen: erkennt die Spalten selbst (Workout/Titel, Datum, Übung, Gewicht, Wdh.).
     * Je Trainingsname wird das letzte Training als Vorlage genommen.
     */
    public static function importCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $lines = preg_split('/\r\n|\r|\n/', trim($text));
        if (count($lines) < 2) throw new InvalidArgumentException('Die Datei ist leer oder keine CSV');
        $sep = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $head = array_map(fn($h) => mb_strtolower(trim($h, " \"'")), str_getcsv($lines[0], $sep, '"', '\\'));
        $find = function (array $words) use ($head) {
            foreach ($head as $i => $h) foreach ($words as $w) if (str_contains($h, $w)) return $i;
            return null;
        };
        $cTitle = $find(['workout name', 'workout title', 'title', 'workout', 'training', 'name des']);
        $cDate = $find(['date', 'datum', 'performed', 'start']);
        $cEx = $find(['exercise', 'übung', 'uebung']);
        $cW = $find(['weight', 'gewicht', 'kg']);
        $cR = $find(['reps', 'wdh', 'wiederhol', 'repetitions']);
        if ($cEx === null) throw new InvalidArgumentException('Keine Spalte „Exercise/Übung“ gefunden – ist das der Lyfta-Export?');
        if ($cTitle === $cEx) $cTitle = null;
        $workouts = [];
        foreach (array_slice($lines, 1) as $line) {
            if (trim($line) === '') continue;
            $c = str_getcsv($line, $sep, '"', '\\');
            $ex = trim((string)($c[$cEx] ?? ''));
            if ($ex === '') continue;
            $title = $cTitle !== null ? trim((string)($c[$cTitle] ?? '')) : '';
            $date = $cDate !== null ? substr(trim((string)($c[$cDate] ?? '')), 0, 10) : '';
            if ($title === '') $title = 'Import ' . ($date ?: 'CSV');
            $key = $title . '|' . $date;
            $w = $cW !== null ? (float)str_replace(',', '.', (string)($c[$cW] ?? '')) : null;
            $r = $cR !== null ? (int)($c[$cR] ?? 0) : 0;
            $workouts[$title][$key][$ex] ??= ['name' => $ex, 'sets' => 0, 'reps' => 0, 'weight' => null];
            $e = &$workouts[$title][$key][$ex];
            $e['sets']++;
            $e['reps'] = max($e['reps'], $r);
            if ($w) $e['weight'] = max((float)$e['weight'], $w);
            unset($e);
        }
        $n = 0;
        foreach ($workouts as $title => $byDate) {
            ksort($byDate);
            if (self::upsert($title, 'csv', array_values(end($byDate)))) $n++;
        }
        if (!$n) throw new InvalidArgumentException('Keine Trainings in der Datei erkannt');
        return ['count' => $n, 'message' => "$n Vorlage" . ($n === 1 ? '' : 'n') . ' importiert'];
    }

    // ------------------------------------------------------------------ Einplanen

    public static function schedule(int $id, string $day, bool $extra = false): array
    {
        $t = Db::one('SELECT * FROM d3_train_templates WHERE id = ?', [$id]);
        if (!$t) throw new InvalidArgumentException('Vorlage nicht gefunden');
        $p = self::present($t);
        $items = array_map(fn($e) => $e['name'] . ' | ' . $e['sets'] . '×' . max(1, $e['reps'] ?: 8) . ($e['weight'] ? ' | ' . rtrim(rtrim(number_format($e['weight'], 1, ',', ''), '0'), ',') . ' kg' : ''), $p['exercises']);
        $res = PlanOps::run([['op' => $extra ? 'add_session' : 'set_plan', 'day' => $day, 'kind' => 'Kraft', 'focus' => $p['name'], 'intensity' => 'mittel',
            'minutes' => $p['minutes'], 'items' => $items, 'reason' => 'Vorlage „' . $p['name'] . '“ eingeplant']], 'user', 'Vorlage eingeplant');
        Db::run('UPDATE d3_train_templates SET used_count = used_count + 1, last_used = ? WHERE id = ?', [$day, $id]);
        return $res;
    }

    public static function delete(int $id): void
    {
        Db::run('DELETE FROM d3_train_templates WHERE id = ?', [$id]);
    }
}
