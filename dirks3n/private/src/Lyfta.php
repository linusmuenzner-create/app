<?php
declare(strict_types=1);

/**
 * Lyfta (Krafttraining) – Abruf deiner Trainings, Auswertung und Tagesplan als Vorlage.
 *
 * API: https://my.lyfta.app/api/v1/…  mit "Authorization: Bearer <Schlüssel>"
 * Limits laut Lyfta: 60 Anfragen/Minute, 5.000/Tag. dirks3n braucht pro Abruf meist 1–3 Anfragen.
 *
 * Lesen:     GET /workouts (detailliert, max. 100 pro Seite), GET /exercises (deine Übungen),
 *            GET /exercises/library?search= (Lyfta-Katalog)
 * Schreiben: POST /collections (Programm), POST /templates (Trainingsvorlage)
 *            – Vorlagen lassen sich per API nicht ändern oder löschen (das geht nur in der Lyfta-App).
 */
final class Lyfta
{
    private const API = 'https://my.lyfta.app/api/v1';
    private const REST_UNIT = 5; // Lyfta speichert Pausen in 5-Sekunden-Schritten (24 = 2:00)

    public const BODY_PARTS = [1 => 'Oberschenkel', 2 => 'Brust', 3 => 'Hüfte', 4 => 'Rücken', 5 => 'Oberarme', 6 => 'Schultern',
        7 => 'Unterarme', 8 => 'Waden', 9 => 'Nacken', 10 => 'Cardio', 11 => 'Ganzkörper', 12 => 'Rumpf', 13 => 'Plyometrik',
        14 => 'Gewichtheben', 15 => 'Yoga', 16 => 'Dehnen', 17 => 'Bizeps', 18 => 'Trizeps', 19 => 'Quadrizeps', 20 => 'Beinbeuger'];
    public const EQUIPMENT = [1 => 'Langhantel', 2 => 'Körpergewicht', 3 => 'Kabelzug', 4 => 'Kurzhantel', 5 => 'SZ-Stange',
        6 => 'Hebelmaschine', 7 => 'Schlittenmaschine', 8 => 'Multipresse', 9 => 'Zusatzgewicht', 10 => 'Unterstützt', 11 => 'Band',
        12 => 'Battle Rope', 13 => 'Bosu', 14 => 'Hammer', 15 => 'Kettlebell', 16 => 'Medizinball', 17 => 'Olympia-Langhantel',
        18 => 'Schlitten', 19 => 'Widerstandsband', 20 => 'Rolle', 21 => 'Ball', 22 => 'Seil', 23 => 'Gymnastikball', 24 => 'Stab',
        25 => 'Schlingentrainer', 26 => 'Trap Bar', 27 => 'Vibrationsplatte', 28 => 'Bauchroller'];
    public const MUSCLES = [2 => 'Adduktoren', 3 => 'Adduktoren', 4 => 'Bizeps', 5 => 'Bizeps', 6 => 'Unterarme', 7 => 'Gesäß',
        8 => 'Vordere Schulter', 9 => 'Seitliche Schulter', 10 => 'Hintere Schulter', 11 => 'Unterer Rücken', 12 => 'Waden',
        13 => 'Gesäß', 14 => 'Gesäß', 15 => 'Gesäß', 16 => 'Adduktoren', 17 => 'Beinbeuger', 18 => 'Hüftbeuger', 19 => 'Schultern',
        20 => 'Latissimus', 21 => 'Nacken', 22 => 'Bauch seitlich', 23 => 'Adduktoren', 24 => 'Obere Brust', 25 => 'Brust',
        26 => 'Knie', 27 => 'Quadrizeps', 28 => 'Bauch', 29 => 'Oberschenkel', 30 => 'Sägemuskel', 31 => 'Sägemuskel', 32 => 'Waden',
        33 => 'Nacken', 34 => 'Nacken', 35 => 'Schultern', 36 => 'Hüfte', 37 => 'Latissimus', 38 => 'Schultern', 39 => 'Schienbein',
        40 => 'Bauch', 41 => 'Trapez', 42 => 'Trapez', 43 => 'Trapez', 44 => 'Trizeps', 45 => 'Unterarme', 46 => 'Unterarme'];

    public static function configured(): bool
    {
        return trim((string)cfg('lyfta_api_key', '')) !== '';
    }

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_lyfta_workouts');
    }

    // ------------------------------------------------------------------ HTTP

    /** Lesender Aufruf für andere Klassen (z. B. Vorlagen) */
    public static function get(string $path, array $query = []): array
    {
        return self::request('GET', $path, $query);
    }

    private static function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = rtrim((string)cfg('lyfta_endpoint', self::API), '/') . $path;
        $query = array_filter($query, fn($v) => $v !== null && $v !== '');
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = curl_init($url);
            $headers = ['Accept: application/json', 'Authorization: Bearer ' . cfg('lyfta_api_key'), 'User-Agent: dirks3n'];
            $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            }
            $opts[CURLOPT_HTTPHEADER] = $headers;
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            if ($raw === false) {
                if ($attempt < 3) { sleep($attempt); continue; }
                throw new RuntimeException('Lyfta nicht erreichbar: ' . curl_error($ch));
            }
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $json = json_decode(substr((string)$raw, $hsize), true);
            if (($status === 429 || $status >= 500) && $attempt < 3) {
                $wait = preg_match('/^retry-after:\s*(\d+)/mi', substr((string)$raw, 0, $hsize), $m) ? (int)$m[1] : 2 * $attempt;
                sleep(min(10, max(1, $wait)));
                continue;
            }
            $msg = is_array($json) ? (string)($json['message'] ?? $json['error'] ?? '') : '';
            if ($status === 401 || stripos($msg, 'invalid api key') !== false) {
                throw new RuntimeException('Lyfta lehnt den API-Schlüssel ab – neuen Schlüssel erzeugen (my.lyfta.app/community/api).');
            }
            if ($status === 429) {
                throw new RuntimeException('Lyfta-Limit erreicht (60/Min., 5.000/Tag) – nächster Versuch beim nächsten Cronjob.');
            }
            if ($status >= 400 || !is_array($json)) {
                throw new RuntimeException("Lyfta-Fehler $status" . ($msg !== '' ? ": $msg" : ''));
            }
            if (($json['status'] ?? true) === false) {
                throw new RuntimeException('Lyfta: ' . ($msg ?: 'Anfrage abgelehnt'));
            }
            return $json;
        }
        throw new RuntimeException('Lyfta: zu viele Wiederholungen');
    }

    // ------------------------------------------------------------------ Abruf

    /**
     * Trainings abrufen. Erstes Mal: kompletter Verlauf (max. 20 Seiten à 100). Danach nur die letzten 7 Tage.
     */
    public static function sync(bool $full = false): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'message' => 'Kein Lyfta-API-Schlüssel'];
        }
        $last = Settings::get('lyfta_last_sync');
        $from = ($full || !$last) ? null : now()->modify('-7 days')->format('Y-m-d');
        $count = 0;
        $requests = 0;
        $days = [];
        for ($page = 1; $page <= 20; $page++) {
            $res = self::request('GET', '/workouts', ['limit' => 100, 'page' => $page, 'from' => $from]);
            $requests++;
            foreach ((array)($res['workouts'] ?? []) as $w) {
                if (self::storeWorkout((array)$w)) {
                    $count++;
                    $days[substr(self::dateOf($w), 0, 10)] = true;
                }
            }
            if ($page >= (int)($res['total_pages'] ?? 1) || empty($res['workouts'])) {
                break;
            }
        }
        // Deine ausgeführten Übungen (Name, Typ, Muskeln) – höchstens einmal täglich
        if ($full || !Settings::get('lyfta_exercises_synced') || Settings::get('lyfta_exercises_synced') !== today()) {
            $requests += self::syncExercises();
            Settings::set('lyfta_exercises_synced', today());
        }
        Settings::set('lyfta_last_sync', now()->format('Y-m-d H:i:s'));
        if ($days) {
            Aggregator::recomputeDays(array_keys($days));
        }
        Db::run('INSERT INTO d3_sync_log (kind, items, info) VALUES (?,?,?)', ['lyfta', $count, "$requests Abrufe"]);
        return ['ok' => true, 'message' => "$count Trainings aktualisiert", 'workouts' => $count, 'requests' => $requests];
    }

    private static function dateOf(array $w): string
    {
        $d = (string)($w['workout_perform_date'] ?? $w['date'] ?? '');
        try {
            // Lyfta liefert die Zeit ohne Zeitzone – standardmäßig UTC ('lyfta_time_utc' => false, falls die Uhrzeit 1 h daneben liegt)
            $tz = new DateTimeZone(cfg('lyfta_time_utc', true) ? 'UTC' : date_default_timezone_get());
            return (new DateTimeImmutable($d, $tz))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return now()->format('Y-m-d H:i:s');
        }
    }

    /** Dauer kann als Sekunden, Minuten oder "hh:mm:ss" kommen */
    private static function minutes($v): ?float
    {
        if ($v === null || $v === '') return null;
        if (is_string($v) && preg_match('/^(\d+):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
            return isset($m[3]) ? $m[1] * 60 + $m[2] + $m[3] / 60 : $m[1] + $m[2] / 60;
        }
        $n = (float)$v;
        return $n > 600 ? round($n / 60, 1) : $n; // große Zahl = Sekunden
    }

    private static function num($v): ?float
    {
        if ($v === null || $v === '' || !is_numeric(str_replace(',', '.', (string)$v))) return null;
        return (float)str_replace(',', '.', (string)$v);
    }

    private static function storeWorkout(array $w): bool
    {
        $id = (int)($w['id'] ?? 0);
        if ($id <= 0) return false;
        $at = self::dateOf($w);
        $exercises = (array)($w['exercises'] ?? []);
        $before = Db::value('SELECT performed_at FROM d3_lyfta_workouts WHERE id = ?', [$id]);
        if ($before && $before !== $at) {
            // Startzeit in Lyfta geändert: vorhandenen Eintrag verschieben statt löschen, damit deine Änderungen (bearbeitet, RPE, Notiz) erhalten bleiben
            if (Db::value("SELECT id FROM d3_workouts WHERE source = 'lyfta' AND start_at = ?", [$at])) {
                Db::run("DELETE FROM d3_workouts WHERE source = 'lyfta' AND start_at = ?", [$before]);
            } else {
                Db::run("UPDATE d3_workouts SET start_at = ? WHERE source = 'lyfta' AND start_at = ?", [$at, $before]);
            }
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            Db::run('INSERT INTO d3_lyfta_workouts (id, title, performed_at, duration_min, volume, body_weight) VALUES (?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE title = VALUES(title), performed_at = VALUES(performed_at), duration_min = VALUES(duration_min),
                       volume = VALUES(volume), body_weight = VALUES(body_weight), synced_at = NOW()',
                [$id, mb_substr((string)($w['title'] ?? 'Training'), 0, 200), $at, self::minutes($w['workout_duration'] ?? null),
                 self::num($w['total_volume'] ?? null), self::num($w['body_weight'] ?? null)]);
            Db::run('DELETE FROM d3_lyfta_sets WHERE workout_id = ?', [$id]);
            foreach ($exercises as $i => $ex) {
                $exId = (int)($ex['exercise_id'] ?? 0);
                $name = (string)($ex['excercise_name'] ?? $ex['exercise_name'] ?? 'Übung');
                if ($exId > 0) {
                    Db::run('INSERT INTO d3_lyfta_exercises (id, name, exercise_type, image_name, performed) VALUES (?,?,?,?,1)
                             ON DUPLICATE KEY UPDATE performed = 1, name = VALUES(name)',
                        [$exId, mb_substr($name, 0, 160), (string)($ex['exercise_type'] ?? ''), (string)($ex['exercise_image'] ?? '')]);
                }
                foreach (array_values((array)($ex['sets'] ?? [])) as $n => $s) {
                    $reps = self::num($s['reps'] ?? null) ?? self::num($s['to_reps'] ?? null);
                    Db::run('INSERT INTO d3_lyfta_sets (workout_id, ex_order, exercise_id, exercise_name, set_no, set_type, weight, reps, rir, duration_s, distance, is_record)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                        [$id, $i + 1, $exId, mb_substr($name, 0, 160), $n + 1, (int)($s['set_type_id'] ?? 0), self::num($s['weight'] ?? null),
                         $reps !== null ? (int)$reps : null, self::num($s['rir'] ?? null),
                         ($d = self::num($s['duration'] ?? null)) !== null ? (int)$d : null, self::num($s['distance'] ?? null),
                         !empty($s['record_type']) ? 1 : 0]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        // Für Belastung & Statistik als Training eintragen (Überschneidungen mit Fitbit werden erkannt)
        $minutes = self::minutes($w['workout_duration'] ?? null) ?: max(20, count($exercises) * 8);
        $start = new DateTimeImmutable($at);
        Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, load_score)
                 VALUES ('lyfta', ?, 'strength', ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE end_at = VALUES(end_at), duration_min = VALUES(duration_min), load_score = VALUES(load_score)",
            [mb_substr('Kraft · ' . ($w['title'] ?? 'Lyfta'), 0, 80), $start->format('Y-m-d H:i:s'),
             $start->modify('+' . (int)round($minutes * 60) . ' seconds')->format('Y-m-d H:i:s'), round($minutes, 1),
             round($minutes * HealthIngest::LOAD_FACTORS['strength'], 1)]);
        return true;
    }

    private static function syncExercises(): int
    {
        $requests = 0;
        $seen = [];
        for ($page = 1; $page <= 20; $page++) {
            $res = self::request('GET', '/exercises', ['limit' => 100, 'page' => $page]);
            $requests++;
            $valid = array_filter((array)($res['exercises'] ?? []), fn($e) => !empty($e['id']));
            $new = 0;
            foreach ($valid as $e) {
                if (isset($seen[$e['id']])) continue;
                $seen[$e['id']] = true;
                $new++;
                self::storeCatalogEntry($e, true);
            }
            if (count($valid) < 100 || $new === 0) break;
        }
        return $requests;
    }

    private static function storeCatalogEntry(array $e, bool $performed): void
    {
        Db::run('INSERT INTO d3_lyfta_exercises (id, name, exercise_type, image_name, equipment, body_parts, target_muscles, performed)
                 VALUES (?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), exercise_type = VALUES(exercise_type), image_name = VALUES(image_name),
                   equipment = VALUES(equipment), body_parts = VALUES(body_parts), target_muscles = VALUES(target_muscles),
                   performed = GREATEST(performed, VALUES(performed))',
            [(int)$e['id'], mb_substr((string)($e['name'] ?? ''), 0, 160), (string)($e['exercise_type'] ?? ''), (string)($e['image_name'] ?? ''),
             implode(', ', self::decode($e['equipment_id'] ?? null, self::EQUIPMENT)),
             implode(', ', self::decode($e['body_part_id'] ?? null, self::BODY_PARTS)),
             implode(', ', array_unique(self::decode($e['Target_muscles_id'] ?? ($e['target_muscles_id'] ?? null), self::MUSCLES))),
             $performed ? 1 : 0]);
    }

    /** Lyfta liefert ID-Listen als '["1","19"]', Liste oder "1,19" */
    private static function decode($raw, array $table): array
    {
        if ($raw === null || $raw === '') return [];
        if (is_string($raw)) {
            $j = json_decode($raw, true);
            $raw = is_array($j) ? $j : explode(',', $raw);
        }
        $out = [];
        foreach ((array)$raw as $id) {
            $id = (int)trim((string)$id);
            if (isset($table[$id])) $out[] = $table[$id];
        }
        return $out;
    }

    /** Übung im Lyfta-Katalog suchen (für Pläne mit Übungen, die du noch nie gemacht hast) */
    public static function searchLibrary(string $q, int $limit = 5): array
    {
        $res = self::request('GET', '/exercises/library', ['search' => $q, 'limit' => $limit, 'offset' => 0]);
        $out = [];
        foreach ((array)($res['data']['results'] ?? []) as $e) {
            if (empty($e['id'])) continue;
            self::storeCatalogEntry($e, false);
            $out[] = ['id' => (int)$e['id'], 'name' => (string)$e['name']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ Auswertung für die KI & Vorlieben

    /**
     * Deine Übungen mit Häufigkeit: Was du oft und zuletzt machst, magst du offenbar.
     * "Mag ich / Mag ich nicht" im Trainings-Tab überschreibt die Automatik.
     */
    public static function exerciseStats(int $limit = 200): array
    {
        $rows = Db::all(
            "SELECT e.id, e.name, e.exercise_type, e.body_parts, e.target_muscles, e.equipment, e.preference,
                    COUNT(DISTINCT s.workout_id) AS sessions, MAX(w.performed_at) AS last_at,
                    SUM(CASE WHEN w.performed_at >= ? THEN 1 ELSE 0 END) AS recent_sets
             FROM d3_lyfta_exercises e
             LEFT JOIN d3_lyfta_sets s ON s.exercise_id = e.id
             LEFT JOIN d3_lyfta_workouts w ON w.id = s.workout_id
             WHERE e.performed = 1
             GROUP BY e.id ORDER BY sessions DESC, last_at DESC LIMIT " . max(1, min(500, $limit)),
            [now()->modify('-60 days')->format('Y-m-d H:i:s')]
        );
        $maxSessions = max(1, (int)($rows[0]['sessions'] ?? 1));
        return array_map(function ($r) use ($maxSessions) {
            $auto = (int)$r['sessions'] / $maxSessions >= 0.3 || (int)$r['recent_sets'] >= 6 ? 'oft' : ((int)$r['sessions'] <= 1 ? 'selten' : 'manchmal');
            $pref = (int)$r['preference'];
            return [
                'id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['exercise_type'], 'body_parts' => $r['body_parts'],
                'muscles' => $r['target_muscles'], 'equipment' => $r['equipment'], 'sessions' => (int)$r['sessions'], 'last' => $r['last_at'],
                'usage' => $auto, 'preference' => $pref,
                'liked' => $pref > 0 || ($pref === 0 && $auto === 'oft'),
                'disliked' => $pref < 0,
            ];
        }, $rows);
    }

    /** Kompakte Liste für die KI (nur Name, ID, Muskeln, Vorliebe – keine Rohdaten) */
    public static function catalogForPrompt(int $max = 80): array
    {
        $out = [];
        foreach (self::exerciseStats($max) as $e) {
            if ($e['disliked']) continue;
            $out[] = array_filter(['id' => $e['id'], 'name' => $e['name'], 'parts' => $e['body_parts'], 'liked' => $e['liked'] ?: null]);
        }
        return $out;
    }

    public static function dislikedForPrompt(): array
    {
        return array_column(array_filter(self::exerciseStats(500), fn($e) => $e['disliked']), 'name');
    }

    // ------------------------------------------------------------------ Gewichtsvorgabe (progressive Steigerung)

    /** Bestes Arbeitsgewicht der letzten Einheit + Steigerungslogik */
    public static function suggest(int $exerciseId, int $repsMin, int $repsMax): array
    {
        $sid = Db::value('SELECT s.workout_id FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id
                          WHERE s.exercise_id = ? AND s.set_type = 0 AND s.reps IS NOT NULL ORDER BY w.performed_at DESC LIMIT 1', [$exerciseId]);
        if (!$sid) {
            return ['weight' => null, 'last' => null];
        }
        $sets = Db::all('SELECT weight, reps FROM d3_lyfta_sets WHERE workout_id = ? AND exercise_id = ? AND set_type = 0 AND reps IS NOT NULL ORDER BY set_no', [$sid, $exerciseId]);
        $w = max(array_map(fn($s) => (float)$s['weight'], $sets));
        $last = implode(' · ', array_map(fn($s) => (int)$s['reps'] . ((float)$s['weight'] > 0 ? '×' . self::kg((float)$s['weight']) : ''), $sets));
        if ($w <= 0) {
            return ['weight' => 0.0, 'last' => $last];
        }
        $working = array_filter($sets, fn($s) => (float)$s['weight'] >= $w - 0.01);
        $hitTop = count(array_filter($working, fn($s) => (int)$s['reps'] >= $repsMax)) === count($working);
        $below = count(array_filter($working, fn($s) => (int)$s['reps'] < $repsMin));
        $inc = $w >= 40 ? 2.5 : 1.0;
        if ($hitTop) $w += $inc;
        elseif ($below > count($working) / 2) $w *= 0.95;
        return ['weight' => round(round($w / 1.25) * 1.25, 2), 'last' => $last];
    }

    private static function kg(float $w): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($w, 2, '.', ''), '0'), '.'));
    }

    // ------------------------------------------------------------------ Tagesplan → Lyfta-Vorlage

    /**
     * Legt den Kraft-/Plyo-/Calisthenics-Plan des Tages als Vorlage im Lyfta-Programm "dirks3n" an.
     * Nur einmal pro Plan-Version (bei "Neu planen" kommt "v2" usw.).
     */
    public static function pushPlan(string $day): array
    {
        if (!self::configured()) return ['ok' => false, 'message' => 'Kein Lyfta-API-Schlüssel'];
        $dec = Decision::get($day);
        if (!$dec || !$dec['train']) return ['ok' => false, 'message' => 'Heute ist kein Training geplant'];
        $items = array_values(array_filter((array)($dec['details']['session'] ?? []), fn($s) => !empty($s['lyfta_id']) || !empty($s['lyfta_name'])));
        if (!$items) return ['ok' => false, 'message' => 'Der heutige Plan enthält keine Lyfta-Übungen'];
        $rev = (int)$dec['revisions'];
        if (Db::value('SELECT template_id FROM d3_lyfta_pushes WHERE day = ? AND revision = ?', [$day, $rev])) {
            return ['ok' => true, 'message' => 'Schon in Lyfta angelegt', 'already' => true];
        }
        $collectionId = self::collectionId();
        $exercises = [];
        foreach ($items as $it) {
            $exId = (int)($it['lyfta_id'] ?? 0);
            if ($exId <= 0 && !empty($it['lyfta_name'])) {
                $found = self::searchLibrary((string)$it['lyfta_name'], 1);
                $exId = $found[0]['id'] ?? 0;
            }
            $row = $exId ? Db::one('SELECT * FROM d3_lyfta_exercises WHERE id = ?', [$exId]) : null;
            if (!$row) continue;
            $sets = [];
            $n = max(1, min(8, (int)($it['sets'] ?? 3)));
            for ($i = 0; $i < $n; $i++) {
                $min = (int)($it['reps_min'] ?? 0);
                $max = (int)($it['reps_max'] ?? $min);
                $sets[] = [
                    'set_type_id' => 0,
                    'reps' => $min === $max && $min > 0 ? (string)$min : '',
                    'from_reps' => $min !== $max ? (string)$min : '',
                    'to_reps' => $min !== $max ? (string)$max : '',
                    'weight' => isset($it['weight']) && $it['weight'] !== null && $it['weight'] > 0 ? self::kg((float)$it['weight']) : '',
                    'rir' => isset($it['rir']) ? (string)$it['rir'] : '',
                    'duration' => !empty($it['duration_s']) ? (string)(int)$it['duration_s'] : '',
                    'distance' => '',
                ];
            }
            $exercises[] = [
                'exercise_id' => (int)$row['id'],
                'excercise_name' => $row['name'], // Schreibweise so von Lyfta verlangt
                'exercise_type' => $row['exercise_type'],
                'exercise_image' => $row['image_name'],
                'exercise_note' => mb_substr((string)($it['note'] ?? ''), 0, 200),
                'exercise_rest_time' => (int)round(((int)($it['rest_s'] ?? 120)) / self::REST_UNIT),
                'exercise_superset_id' => 0,
                'is_rep_range_active' => (int)($it['reps_min'] ?? 0) !== (int)($it['reps_max'] ?? 0),
                'sets' => $sets,
            ];
        }
        if (!$exercises) return ['ok' => false, 'message' => 'Keine der Übungen wurde im Lyfta-Katalog gefunden'];
        $title = 'dirks3n ' . date('d.m.', strtotime($day)) . ' · ' . ($dec['focus'] ?: $dec['kind']) . ($rev > 0 ? ' v' . ($rev + 1) : '');
        $res = self::request('POST', '/templates', [], ['collectionId' => $collectionId, 'workout' => [
            'title' => mb_substr($title, 0, 200),
            'description' => mb_substr((string)$dec['reasoning'], 0, 500),
            'note' => 'Erstellt von dirks3n – Intensität: ' . $dec['intensity'],
            'exercises' => $exercises,
        ]]);
        $tid = (int)($res['data']['id'] ?? 0);
        Db::run('INSERT INTO d3_lyfta_pushes (day, revision, template_id, title) VALUES (?,?,?,?)', [$day, $rev, $tid ?: null, $title]);
        return ['ok' => true, 'message' => "In Lyfta angelegt: „{$title}“ (Programm „dirks3n“)", 'template_id' => $tid];
    }

    private static function collectionId(): int
    {
        $id = (int)Settings::get('lyfta_collection_id', 0);
        if ($id > 0) return $id;
        $res = self::request('POST', '/collections', [], ['collection' => [
            'title' => 'dirks3n', 'description' => 'Tagespläne aus dirks3n', 'goal' => 'Von dirks3n erstellt',
        ]]);
        $id = (int)($res['data']['id'] ?? 0);
        if ($id <= 0) throw new RuntimeException('Lyfta-Programm "dirks3n" konnte nicht angelegt werden');
        Settings::set('lyfta_collection_id', $id);
        return $id;
    }

    // ------------------------------------------------------------------ Für den Trainings-Tab

    public static function workout(int $id): ?array
    {
        $w = Db::one('SELECT * FROM d3_lyfta_workouts WHERE id = ?', [$id]);
        if (!$w) return null;
        $sets = Db::all('SELECT * FROM d3_lyfta_sets WHERE workout_id = ? ORDER BY ex_order, set_no', [$id]);
        $groups = [];
        foreach ($sets as $s) {
            $k = $s['ex_order'];
            $groups[$k] ??= ['exercise_id' => (int)$s['exercise_id'], 'name' => $s['exercise_name'], 'sets' => [], 'volume' => 0.0, 'best_e1rm' => 0.0];
            $e1 = Analysis::e1rm((float)$s['weight'], (int)$s['reps']);
            $groups[$k]['sets'][] = ['set_no' => (int)$s['set_no'], 'type' => (int)$s['set_type'], 'weight' => $s['weight'] !== null ? (float)$s['weight'] : null,
                'reps' => $s['reps'] !== null ? (int)$s['reps'] : null, 'rir' => $s['rir'] !== null ? (float)$s['rir'] : null,
                'duration_s' => $s['duration_s'] !== null ? (int)$s['duration_s'] : null, 'record' => (bool)$s['is_record'], 'e1rm' => round($e1, 1)];
            $groups[$k]['volume'] += (float)$s['weight'] * (int)$s['reps'];
            $groups[$k]['best_e1rm'] = max($groups[$k]['best_e1rm'], round($e1, 1));
        }
        foreach ($groups as &$g) {
            $meta = Db::one('SELECT body_parts, target_muscles, equipment FROM d3_lyfta_exercises WHERE id = ?', [$g['exercise_id']]);
            $g['body_parts'] = $meta['body_parts'] ?? '';
            $g['muscles'] = $meta['target_muscles'] ?? '';
            $g['volume'] = round($g['volume']);
            // Vergleich mit dem letzten Mal
            $prev = Db::value('SELECT MAX(s.weight * (1 + s.reps / 30)) FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id
                               WHERE s.exercise_id = ? AND w.performed_at < ? AND s.reps BETWEEN 1 AND 12', [$g['exercise_id'], $w['performed_at']]);
            $g['prev_e1rm'] = $prev !== null ? round((float)$prev, 1) : null;
        }
        unset($g);
        return [
            'id' => (int)$w['id'], 'title' => $w['title'], 'performed_at' => $w['performed_at'],
            'duration_min' => $w['duration_min'] !== null ? (float)$w['duration_min'] : null,
            'volume' => $w['volume'] !== null ? (float)$w['volume'] : array_sum(array_column($groups, 'volume')),
            'exercises' => array_values($groups),
        ];
    }

    /** Verlauf einer Übung: je Training bestes Gewicht, geschätztes 1RM, Volumen */
    public static function exerciseProgress(int $exId): array
    {
        $rows = Db::all('SELECT w.performed_at, s.weight, s.reps FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id
                         WHERE s.exercise_id = ? AND s.reps IS NOT NULL AND s.set_type = 0 ORDER BY w.performed_at', [$exId]);
        $by = [];
        foreach ($rows as $r) {
            $d = substr($r['performed_at'], 0, 10);
            $by[$d] ??= ['day' => $d, 'top_weight' => 0.0, 'e1rm' => 0.0, 'volume' => 0.0, 'reps' => 0, 'best_set' => ''];
            $w = (float)$r['weight'];
            if ($w >= $by[$d]['top_weight']) {
                $by[$d]['top_weight'] = $w;
                $by[$d]['best_set'] = (int)$r['reps'] . ($w > 0 ? ' × ' . self::kg($w) . ' kg' : ' Wdh.');
            }
            $by[$d]['e1rm'] = max($by[$d]['e1rm'], round(Analysis::e1rm($w, (int)$r['reps']), 1));
            $by[$d]['volume'] += $w * (int)$r['reps'];
            $by[$d]['reps'] += (int)$r['reps'];
        }
        $list = array_values($by);
        $meta = Db::one('SELECT * FROM d3_lyfta_exercises WHERE id = ?', [$exId]);
        return [
            'exercise' => $meta ? ['id' => (int)$meta['id'], 'name' => $meta['name'], 'body_parts' => $meta['body_parts'], 'muscles' => $meta['target_muscles'],
                'equipment' => $meta['equipment'], 'preference' => (int)$meta['preference']] : ['id' => $exId, 'name' => 'Übung'],
            'sessions' => $list,
            'records' => [
                'top_weight' => $list ? max(array_column($list, 'top_weight')) : null,
                'e1rm' => $list ? max(array_column($list, 'e1rm')) : null,
                'volume' => $list ? round(max(array_column($list, 'volume'))) : null,
                'sessions' => count($list),
            ],
        ];
    }

    /** Wochenvolumen je Körperteil (für "welche Muskeln trainiere ich wie viel") */
    public static function volumeByBodyPart(string $from, string $to): array
    {
        $rows = Db::all('SELECT e.body_parts, SUM(s.weight * s.reps) AS vol, COUNT(*) AS sets
                         FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id LEFT JOIN d3_lyfta_exercises e ON e.id = s.exercise_id
                         WHERE w.performed_at >= ? AND w.performed_at < ? AND s.set_type = 0 GROUP BY e.body_parts', ["$from 00:00:00", "$to 00:00:00"]);
        $out = [];
        foreach ($rows as $r) {
            $parts = array_filter(array_map('trim', explode(',', (string)$r['body_parts']))) ?: ['Sonstige'];
            foreach ($parts as $p) {
                $out[$p] ??= ['part' => $p, 'sets' => 0, 'volume' => 0.0];
                $out[$p]['sets'] += (int)$r['sets'] / count($parts);
                $out[$p]['volume'] += (float)$r['vol'] / count($parts);
            }
        }
        $out = array_values(array_map(fn($x) => ['part' => $x['part'], 'sets' => round($x['sets'], 1), 'volume' => round($x['volume'])], $out));
        usort($out, fn($a, $b) => $b['sets'] <=> $a['sets']);
        return $out;
    }

    public static function setPreference(int $exId, int $pref): void
    {
        Db::run('UPDATE d3_lyfta_exercises SET preference = ? WHERE id = ?', [max(-1, min(1, $pref)), $exId]);
    }
}
