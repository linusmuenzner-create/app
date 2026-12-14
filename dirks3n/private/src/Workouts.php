<?php
declare(strict_types=1);

/**
 * Trainings von Hand eintragen und bearbeiten (Update 8).
 *
 * Grundsatz: Die Originaldaten der Quelle (Google Health/Fitbit, Apple Health/Strava, Lyfta) bleiben in d3_workouts unverändert.
 * Deine Änderungen liegen als eigene Version darüber (d3_workout_overrides, Kennzeichen „bearbeitet“) und lassen sich zurücksetzen.
 * Eine neue Synchronisation schreibt nur das Original – deine Version bleibt, weil sie über dieselbe Trainings-ID hängt.
 * Ausblenden statt Löschen bei importierten Trainings: sonst käme das Training bei der nächsten Synchronisation wieder.
 * Dubletten zwischen Quellen: automatisch nur einmal gezählt, dir zur Bestätigung gezeigt (gleich / verschieden).
 */
final class Workouts
{
    /** Typ → [Anzeige, Kategorie für Belastung] */
    public const TYPES = [
        'kraft' => ['Krafttraining', 'strength'], 'lauf' => ['Lauf', 'cardio'], 'sprints' => ['Sprints', 'hiit'],
        'hsr' => ['High Speed Running', 'hiit'], 'fussball' => ['Fußball Training', 'cardio'], 'spiel' => ['Fußballspiel', 'cardio'],
        'yoga' => ['Yoga/Mobility', 'mobility'], 'rumpf' => ['Rumpf', 'strength'], 'sonstiges' => ['Sonstiges', 'other'],
    ];
    public const SOURCES = ['google' => 'Google Health (Fitbit)', 'lyfta' => 'Lyfta', 'dirks3n' => 'dirks3n', 'manual' => 'von Hand'];

    private static ?bool $avail = null;

    public static function available(): bool
    {
        return self::$avail ??= Aggregator::hasTable('d3_workout_overrides') && Migrate::hasColumn('d3_workout_overrides', 'hidden');
    }

    /** Von Hand eingetragen? ('manuell' = ältere Schnell-Bestätigung auf der Startseite) */
    public static function isManual(string $source): bool
    {
        return $source === 'manual' || $source === 'manuell';
    }

    public static function sourceLabel(string $s): string
    {
        if ($s === 'manuell') return 'von Hand';
        return self::SOURCES[$s] ?? ($s !== '' ? $s . ' (Apple Health)' : 'Apple Health');
    }

    // ------------------------------------------------------------------ Deine Version über das Original legen

    /** Überschreibungen für eine Liste von Trainings anwenden. Ausgeblendete/zusammengeführte werden markiert (nicht entfernt). */
    public static function apply(array $rows): array
    {
        if (!$rows || !self::available()) return $rows;
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $ov = [];
        foreach (Db::all('SELECT * FROM d3_workout_overrides WHERE workout_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $o) $ov[(int)$o['workout_id']] = $o;
        return array_map(fn($r) => self::applyOne($r, $ov[(int)$r['id']] ?? null), $rows);
    }

    public static function applyOne(array $w, ?array $o): array
    {
        $w['edited'] = false; $w['hidden'] = false; $w['merged_into'] = null;
        if (!$o) return $w;
        $w['hidden'] = (bool)($o['hidden'] ?? false);
        $w['merged_into'] = isset($o['merged_into']) && $o['merged_into'] !== null ? (int)$o['merged_into'] : null;
        // Ältere Korrektur aus der Bewertung (nur Dauer) gilt ebenfalls als deine Version
        if (empty($o['edited']) && ($o['duration_min'] ?? null) === null) return $w;
        $w['edited'] = true;
        $w['original'] = array_intersect_key($w, array_flip(['activity', 'category', 'start_at', 'end_at', 'duration_min', 'distance_km', 'avg_hr', 'load_score']));
        foreach (['activity', 'category', 'distance_km', 'avg_hr'] as $k) if (($o[$k] ?? null) !== null) $w[$k] = $o[$k];
        $len = (float)$w['duration_min'];
        if (($o['duration_min'] ?? null) !== null) $len = (float)$o['duration_min'];
        if (($o['start_at'] ?? null) !== null) $w['start_at'] = $o['start_at'];
        if (($o['start_at'] ?? null) !== null || ($o['duration_min'] ?? null) !== null) {
            $w['duration_min'] = $len;
            $w['end_at'] = date('Y-m-d H:i:s', strtotime($w['start_at']) + (int)round($len * 60));
        }
        $w['load_score'] = round($len * (HealthIngest::LOAD_FACTORS[$w['category']] ?? 0.6), 1);
        if (!empty($o['location'])) $w['location'] = $o['location'];
        if (!empty($o['intervals_json'])) $w['intervals'] = json_decode((string)$o['intervals_json'], true);
        return $w;
    }

    public static function get(int $id): array
    {
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) throw new InvalidArgumentException('Training nicht gefunden');
        $o = self::available() ? Db::one('SELECT * FROM d3_workout_overrides WHERE workout_id = ?', [$id]) : null;
        $e = self::applyOne($w, $o);
        $det = $w['details_json'] ? (array)json_decode((string)$w['details_json'], true) : [];
        return [
            'id' => $id, 'source' => $w['source'], 'source_label' => self::sourceLabel((string)$w['source']), 'manual' => self::isManual((string)$w['source']),
            'activity' => $e['activity'], 'category' => $e['category'], 'type' => self::typeOf($e), 'start_at' => $e['start_at'], 'end_at' => $e['end_at'],
            'duration_min' => round((float)$e['duration_min'], 1), 'distance_km' => $e['distance_km'] !== null ? round((float)$e['distance_km'], 2) : null,
            'avg_hr' => $e['avg_hr'] !== null ? (int)round((float)$e['avg_hr']) : null,
            'pace' => self::pace($e), 'rpe' => ($r = Aggregator::hasTable('d3_workout_ratings') ? Db::value('SELECT rpe FROM d3_workout_ratings WHERE workout_id = ?', [$id]) : null) !== null && $r !== false ? (int)$r
                : (isset($o['rpe']) && $o['rpe'] !== null ? (int)$o['rpe'] : ($det['manual']['rpe'] ?? null)),
            'note' => (string)($o['note'] ?? ($det['manual']['note'] ?? '')), 'location' => (string)($e['location'] ?? ($det['manual']['location'] ?? '')),
            'intervals' => $e['intervals'] ?? ($det['manual']['intervals'] ?? []),
            'edited' => $e['edited'], 'hidden' => $e['hidden'], 'merged_into' => $e['merged_into'],
            'original' => $e['edited'] ? array_map(fn($v) => is_numeric($v) ? round((float)$v, 2) : $v, $e['original']) : null,
            'duty_unit' => class_exists('ClubPlan') && ClubPlan::available() ? (Db::value('SELECT id FROM d3_duty_units WHERE workout_id = ? AND confirmed = 1', [$id]) ?: null) : null,
        ];
    }

    // ------------------------------------------------------------------ Eintragen / Ändern

    /** Prüft und vereinheitlicht die Eingaben aus Formular oder Coach-Chat */
    public static function input(array $in, bool $partial = false): array
    {
        $out = [];
        if (isset($in['type']) || !$partial) {
            $t = (string)($in['type'] ?? '');
            if (!isset(self::TYPES[$t])) throw new InvalidArgumentException('Bitte einen Typ wählen.');
            $out['type'] = $t;
            $out['category'] = self::TYPES[$t][1];
            $out['activity'] = mb_substr(trim((string)($in['activity'] ?? '')) ?: self::TYPES[$t][0], 0, 80);
        } elseif (isset($in['activity'])) {
            $out['activity'] = mb_substr(trim((string)$in['activity']), 0, 80);
        }
        if (isset($in['start']) || !$partial) {
            $s = str_replace('T', ' ', trim((string)($in['start'] ?? '')));
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $s) || strtotime($s) === false) throw new InvalidArgumentException('Bitte Datum und Uhrzeit angeben.');
            if (strtotime($s) > time() + 3600) throw new InvalidArgumentException('Das Training liegt in der Zukunft – eintragen geht erst danach.');
            $out['start_at'] = date('Y-m-d H:i:s', strtotime($s));
        }
        if (isset($in['duration_min']) || !$partial) {
            $d = (float)str_replace(',', '.', (string)($in['duration_min'] ?? 0));
            if ($d < 1 || $d > 600) throw new InvalidArgumentException('Dauer zwischen 1 und 600 Minuten.');
            $out['duration_min'] = round($d, 1);
        }
        foreach (['distance_km' => [0, 300], 'avg_hr' => [30, 230]] as $k => [$lo, $hi]) {
            if (!array_key_exists($k, $in)) continue;
            $v = trim((string)$in[$k]);
            if ($v === '') { $out[$k] = null; continue; }
            $f = (float)str_replace(',', '.', $v);
            if ($f < $lo || $f > $hi) throw new InvalidArgumentException($k === 'distance_km' ? 'Distanz bitte in km (0–300).' : 'Puls zwischen 30 und 230.');
            $out[$k] = round($f, 2);
        }
        // Pace eingegeben, aber keine Distanz → Distanz ausrechnen
        if (!empty($in['pace']) && preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)$in['pace']), $m) && empty($out['distance_km']) && !empty($out['duration_min'])) {
            $out['distance_km'] = round($out['duration_min'] * 60 / ((int)$m[1] * 60 + (int)$m[2]), 2);
        }
        if (array_key_exists('rpe', $in)) $out['rpe'] = trim((string)$in['rpe']) === '' ? null : max(1, min(10, (int)$in['rpe']));
        if (array_key_exists('note', $in)) $out['note'] = mb_substr(trim((string)$in['note']), 0, 300);
        if (array_key_exists('location', $in)) $out['location'] = mb_substr(trim((string)$in['location']), 0, 120);
        if (array_key_exists('intervals', $in)) $out['intervals'] = self::intervals($in['intervals']);
        return $out;
    }

    /** Intervalle: „6 × 60 m: 9,4 9,6 9,5 …“ → [{reps, distance_m, minutes, times[]}] */
    public static function intervals($v): array
    {
        $out = [];
        foreach (array_slice((array)$v, 0, 6) as $i) {
            if (!is_array($i)) continue;
            $reps = max(0, min(50, (int)($i['reps'] ?? 0)));
            $times = array_values(array_map(fn($t) => round((float)str_replace(',', '.', (string)$t), 2), array_filter(array_slice((array)($i['times'] ?? []), 0, 50), fn($t) => is_numeric(str_replace(',', '.', (string)$t)))));
            if (!$reps && !$times) continue;
            $out[] = array_filter(['reps' => $reps ?: count($times), 'distance_m' => max(0, min(10000, (int)($i['distance_m'] ?? 0))) ?: null,
                'rest_s' => max(0, min(1200, (int)($i['rest_s'] ?? 0))) ?: null, 'times' => $times ?: null], fn($x) => $x !== null);
        }
        return $out;
    }

    /** Training von Hand anlegen. Optional einer Vereinsplan-Einheit zuordnen. */
    public static function add(array $in): array
    {
        $x = self::input($in);
        $end = date('Y-m-d H:i:s', strtotime($x['start_at']) + (int)round($x['duration_min'] * 60));
        $load = round($x['duration_min'] * (HealthIngest::LOAD_FACTORS[$x['category']] ?? 0.6), 1);
        $det = ['manual' => array_filter(['rpe' => $x['rpe'] ?? null, 'note' => $x['note'] ?? null, 'location' => $x['location'] ?? null, 'intervals' => $x['intervals'] ?? null, 'type' => $x['type']], fn($v) => $v !== null && $v !== '' && $v !== [])];
        // gleiche Startminute + gleicher Name wäre eine Dublette (eindeutiger Schlüssel) → 1 Sekunde versetzen
        $start = $x['start_at'];
        while (Db::value('SELECT id FROM d3_workouts WHERE start_at = ? AND activity = ?', [$start, $x['activity']])) $start = date('Y-m-d H:i:s', strtotime($start) + 1);
        Db::run("INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, distance_km, avg_hr, details_json, load_score) VALUES ('manual',?,?,?,?,?,?,?,?,?)",
            [$x['activity'], $x['category'], $start, $end, $x['duration_min'], $x['distance_km'] ?? null, $x['avg_hr'] ?? null, json_encode($det, JSON_UNESCAPED_UNICODE), $load]);
        $id = (int)Db::pdo()->lastInsertId();
        if (isset($x['rpe']) || isset($x['note'])) {
            Db::run('INSERT INTO d3_workout_overrides (workout_id, rpe, note) VALUES (?,?,?) ON DUPLICATE KEY UPDATE rpe = VALUES(rpe), note = VALUES(note)', [$id, $x['rpe'] ?? null, $x['note'] ?? '']);
            self::saveRpe($id, $x['rpe'] ?? null, $start);
        }
        if (!empty($in['unit_id']) && class_exists('ClubPlan')) ClubPlan::assign((int)$in['unit_id'], $id, true);
        self::afterChange(substr($start, 0, 10));
        return self::get($id);
    }

    /** Training ändern: von Hand → direkt; importiert → eigene Version über dem Original */
    public static function update(int $id, array $in): array
    {
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) throw new InvalidArgumentException('Training nicht gefunden');
        $x = self::input($in, true);
        $oldDay = substr($w['start_at'], 0, 10);
        Db::run('INSERT IGNORE INTO d3_workout_overrides (workout_id) VALUES (?)', [$id]);
        $set = [];
        $vals = [];
        foreach (['activity', 'category', 'start_at', 'duration_min', 'distance_km', 'avg_hr', 'location', 'rpe', 'note'] as $k) {
            if (!array_key_exists($k, $x)) continue;
            $set[] = "$k = ?";
            $vals[] = $x[$k];
        }
        if (array_key_exists('intervals', $x)) { $set[] = 'intervals_json = ?'; $vals[] = $x['intervals'] ? json_encode($x['intervals']) : null; }
        $set[] = 'edited = 1';
        $vals[] = $id;
        Db::run('UPDATE d3_workout_overrides SET ' . implode(', ', $set) . ' WHERE workout_id = ?', $vals);
        if (array_key_exists('rpe', $x)) self::saveRpe($id, $x['rpe'], $x['start_at'] ?? $w['start_at']);
        if (Aggregator::hasTable('d3_workout_ratings')) Db::run("UPDATE d3_workout_ratings SET data_hash = '' WHERE workout_id = ?", [$id]);
        if (!empty($in['unit_id']) && class_exists('ClubPlan')) ClubPlan::assign((int)$in['unit_id'], $id, true);
        self::afterChange($oldDay);
        if (isset($x['start_at'])) self::afterChange(substr($x['start_at'], 0, 10));
        return self::get($id);
    }

    /** Zurück zum Original der Quelle (deine Bewertung/RPE bleibt) */
    public static function reset(int $id): array
    {
        Db::run('UPDATE d3_workout_overrides SET activity = NULL, category = NULL, start_at = NULL, duration_min = NULL, distance_km = NULL, avg_hr = NULL,
                 location = NULL, intervals_json = NULL, hidden = 0, merged_into = NULL, edited = 0 WHERE workout_id = ?', [$id]);
        $w = self::get($id);
        self::afterChange(substr($w['start_at'], 0, 10));
        return $w;
    }

    /** Ausblenden (bleibt gespeichert, zählt nirgends) – oder wieder einblenden */
    public static function hide(int $id, bool $hide = true): array
    {
        Db::run('INSERT INTO d3_workout_overrides (workout_id, hidden) VALUES (?,?) ON DUPLICATE KEY UPDATE hidden = VALUES(hidden)', [$id, $hide ? 1 : 0]);
        if ($hide && class_exists('ClubPlan') && ClubPlan::available()) Db::run("UPDATE d3_duty_units SET workout_id = NULL, match_json = NULL, confirmed = 0, status = IF(status = 'erledigt', 'offen', status) WHERE workout_id = ?", [$id]);
        $w = self::get($id);
        self::afterChange(substr($w['start_at'], 0, 10));
        return $w;
    }

    /** Löschen: von Hand eingetragene wirklich, importierte werden ausgeblendet (sonst kämen sie per Sync zurück) */
    public static function delete(int $id): array
    {
        $w = Db::one('SELECT source, start_at FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) throw new InvalidArgumentException('Training nicht gefunden');
        if (!self::isManual((string)$w['source'])) return ['hidden' => true] + self::hide($id, true);
        Db::run('DELETE FROM d3_workout_overrides WHERE workout_id = ?', [$id]);
        Db::run('DELETE FROM d3_workout_pairs WHERE a_id = ? OR b_id = ?', [$id, $id]);
        Db::run('UPDATE d3_workout_overrides SET merged_into = NULL WHERE merged_into = ?', [$id]);
        if (class_exists('ClubPlan') && ClubPlan::available()) Db::run("UPDATE d3_duty_units SET workout_id = NULL, match_json = NULL, confirmed = 0, status = IF(status = 'erledigt', 'offen', status) WHERE workout_id = ?", [$id]);
        Db::run('DELETE FROM d3_workouts WHERE id = ?', [$id]);
        self::afterChange(substr($w['start_at'], 0, 10));
        return ['deleted' => true];
    }

    // ------------------------------------------------------------------ Dubletten

    /** Überschneiden sich zwei Trainings so stark, dass es dasselbe sein dürfte? (≥ 50 % der kürzeren Dauer) */
    public static function overlaps(array $a, array $b): bool
    {
        $s = max(strtotime($a['start_at']), strtotime($b['start_at']));
        $e = min(strtotime($a['end_at']), strtotime($b['end_at']));
        $shorter = max(60, min(strtotime($a['end_at']) - strtotime($a['start_at']), strtotime($b['end_at']) - strtotime($b['start_at'])));
        return $e - $s >= 0.5 * $shorter;
    }

    /** Entscheidungen: [ 'a-b' => true (gleich) | false (verschieden) ] */
    public static function pairDecisions(): array
    {
        if (!self::available() || !Aggregator::hasTable('d3_workout_pairs')) return [];
        $out = [];
        foreach (Db::all('SELECT a_id, b_id, same FROM d3_workout_pairs') as $r) $out[min((int)$r['a_id'], (int)$r['b_id']) . '-' . max((int)$r['a_id'], (int)$r['b_id'])] = (bool)$r['same'];
        return $out;
    }

    /** Mögliche Dubletten der letzten Tage, die du noch nicht entschieden hast */
    public static function duplicates(int $days = 21): array
    {
        if (!self::available()) return [];
        $from = now()->modify("-$days days")->format('Y-m-d 00:00:00');
        $rows = array_values(array_filter(self::apply(Db::all('SELECT * FROM d3_workouts WHERE start_at >= ? ORDER BY start_at', [$from])), fn($w) => !$w['hidden'] && $w['merged_into'] === null));
        $dec = self::pairDecisions();
        $out = [];
        for ($i = 0; $i < count($rows); $i++) {
            for ($j = $i + 1; $j < count($rows) && strtotime($rows[$j]['start_at']) < strtotime($rows[$i]['end_at']); $j++) {
                $a = $rows[$i]; $b = $rows[$j];
                if ($a['source'] === $b['source'] && !self::isManual((string)$a['source'])) continue;
                $key = min((int)$a['id'], (int)$b['id']) . '-' . max((int)$a['id'], (int)$b['id']);
                if (isset($dec[$key]) || !self::overlaps($a, $b)) continue;
                $out[] = ['a' => self::brief($a), 'b' => self::brief($b)];
            }
        }
        return $out;
    }

    /** Dublette bestätigen (zählt dann nur einmal; behalten wird $keep) oder als verschiedene Trainings markieren */
    public static function decidePair(int $a, int $b, bool $same, ?int $keep = null): array
    {
        if ($a === $b) throw new InvalidArgumentException('Zwei verschiedene Trainings wählen.');
        foreach ([$a, $b] as $id) if (!Db::value('SELECT id FROM d3_workouts WHERE id = ?', [$id])) throw new InvalidArgumentException('Training nicht gefunden');
        [$lo, $hi] = [min($a, $b), max($a, $b)];
        Db::run('INSERT INTO d3_workout_pairs (a_id, b_id, same) VALUES (?,?,?) ON DUPLICATE KEY UPDATE same = VALUES(same), decided_at = NOW()', [$lo, $hi, $same ? 1 : 0]);
        if ($same) {
            $keep = in_array($keep, [$a, $b], true) ? $keep : $lo;
            $drop = $keep === $a ? $b : $a;
            Db::run('INSERT INTO d3_workout_overrides (workout_id, merged_into) VALUES (?,?) ON DUPLICATE KEY UPDATE merged_into = VALUES(merged_into)', [$drop, $keep]);
            Db::run('UPDATE d3_workout_overrides SET merged_into = NULL WHERE workout_id = ?', [$keep]);
            if (class_exists('ClubPlan') && ClubPlan::available()) Db::run('UPDATE d3_duty_units SET workout_id = ? WHERE workout_id = ?', [$keep, $drop]);
        } else {
            Db::run('UPDATE d3_workout_overrides SET merged_into = NULL WHERE workout_id IN (?,?)', [$a, $b]);
        }
        self::afterChange(substr((string)Db::value('SELECT start_at FROM d3_workouts WHERE id = ?', [$a]), 0, 10));
        return ['same' => $same, 'keep' => $same ? $keep : null];
    }

    /** Zusammenführen rückgängig: beide zählen wieder einzeln */
    public static function split(int $id): array
    {
        $o = Db::one('SELECT merged_into FROM d3_workout_overrides WHERE workout_id = ?', [$id]);
        $other = $o && $o['merged_into'] ? (int)$o['merged_into'] : null;
        if (!$other) throw new InvalidArgumentException('Dieses Training ist mit keinem anderen zusammengeführt.');
        return self::decidePair($id, $other, false);
    }


    /** Ausgeblendete und zusammengeführte Trainings (zum Wiederherstellen) */
    public static function hiddenList(int $days = 120): array
    {
        if (!self::available()) return [];
        $rows = Db::all('SELECT w.*, o.hidden AS o_hidden, o.merged_into AS o_merged FROM d3_workouts w JOIN d3_workout_overrides o ON o.workout_id = w.id
                         WHERE (o.hidden = 1 OR o.merged_into IS NOT NULL) AND w.start_at >= ? ORDER BY w.start_at DESC', [now()->modify("-$days days")->format('Y-m-d')]);
        return array_map(fn($w) => self::brief($w) + ['hidden' => (bool)$w['o_hidden'], 'merged_into' => $w['o_merged'] !== null ? (int)$w['o_merged'] : null], $rows);
    }

    // ------------------------------------------------------------------ Coach-Chat: Vorschlag → Bestätigung → Protokoll → Rückgängig

    /**
     * Der Coach schlägt vor („Ich bin heute 45 Minuten gelaufen“). Gespeichert wird erst nach deiner Bestätigung.
     * $a: workout_id (nur beim Ändern), workout_type, start (YYYY-MM-DD HH:MM), duration_min, distance_km, pace, avg_hr, rpe, note, unit_id
     */
    public static function propose(array $a): array
    {
        $id = (int)($a['workout_id'] ?? 0);
        $in = [];
        if (!empty($a['workout_type'])) $in['type'] = (string)$a['workout_type'];
        if (!empty($a['start'])) $in['start'] = (string)$a['start'];
        foreach (['duration_min', 'distance_km', 'avg_hr', 'rpe'] as $k) if (isset($a[$k]) && (float)$a[$k] > 0) $in[$k] = $a[$k];
        foreach (['pace', 'note', 'location'] as $k) if (isset($a[$k]) && trim((string)$a[$k]) !== '') $in[$k] = (string)$a[$k];
        if (!empty($a['unit_id'])) $in['unit_id'] = (int)$a['unit_id'];
        if ($id > 0) {
            $old = self::get($id);
            $x = self::input($in, true); // prüft die Werte schon jetzt
            if (!$x && empty($in['unit_id'])) throw new InvalidArgumentException('Was soll ich an dem Training ändern?');
            $new = self::preview($old, $x);
            $mode = 'edit';
        } else {
            $in += ['type' => 'lauf', 'start' => ''];
            if ($in['start'] === '') throw new InvalidArgumentException('Wann war das Training (Tag und ungefähre Uhrzeit)?');
            $x = self::input($in);
            $old = null;
            $new = self::preview(null, $x);
            $mode = 'add';
        }
        $token = bin2hex(random_bytes(6));
        $p = ['token' => $token, 'mode' => $mode, 'workout_id' => $id ?: null, 'input' => $in, 'old' => $old ? self::preview($old, []) : null, 'new' => $new,
            'status' => 'offen', 'at' => now()->format('Y-m-d H:i:s')];
        // Mögliche Dublette: gibt es zur selben Zeit schon ein Training?
        if ($mode === 'add') {
            $s = $x['start_at'];
            $e = date('Y-m-d H:i:s', strtotime($s) + (int)round($x['duration_min'] * 60));
            foreach (Aggregator::dedupedWorkouts(date('Y-m-d 00:00:00', strtotime($s)), (new DateTimeImmutable(substr($s, 0, 10)))->modify('+1 day')->format('Y-m-d 00:00:00')) as $w) {
                if (self::overlaps($w, ['start_at' => $s, 'end_at' => $e])) { $p['dupe'] = self::brief($w); break; }
            }
        }
        Settings::set('wprop_' . $token, $p);
        return $p;
    }

    /** Für die Anzeige alt/neu: nur die Felder, die du im Formular auch siehst */
    private static function preview(?array $old, array $x): array
    {
        $o = $old ?? [];
        $start = $x['start_at'] ?? ($o['start_at'] ?? '');
        $dur = $x['duration_min'] ?? ($o['duration_min'] ?? null);
        $km = array_key_exists('distance_km', $x) ? $x['distance_km'] : ($o['distance_km'] ?? null);
        return array_filter([
            'Art' => $x['activity'] ?? ($o['activity'] ?? null),
            'Beginn' => $start ? substr($start, 0, 16) : null,
            'Dauer' => $dur !== null ? round((float)$dur) . ' min' : null,
            'Distanz' => $km ? str_replace('.', ',', (string)round((float)$km, 2)) . ' km' : null,
            'Pace' => $km && $dur ? self::pace(['distance_km' => $km, 'duration_min' => $dur]) . ' min/km' : null,
            'Puls' => ($h = array_key_exists('avg_hr', $x) ? $x['avg_hr'] : ($o['avg_hr'] ?? null)) ? (int)$h . ' bpm' : null,
            'Anstrengung' => ($r = array_key_exists('rpe', $x) ? $x['rpe'] : ($o['rpe'] ?? null)) ? $r . '/10' : null,
            'Notiz' => ($n = $x['note'] ?? ($o['note'] ?? '')) !== '' ? $n : null,
        ], fn($v) => $v !== null);
    }

    public static function proposal(string $token): ?array
    {
        $p = Settings::get('wprop_' . preg_replace('/[^a-f0-9]/', '', $token));
        return is_array($p) ? $p : null;
    }

    /** Bestätigen (speichern) oder verwerfen */
    public static function decideProposal(string $token, bool $accept): array
    {
        $p = self::proposal($token);
        if (!$p) throw new InvalidArgumentException('Vorschlag nicht gefunden.');
        if ($p['status'] !== 'offen') throw new InvalidArgumentException('Dieser Vorschlag ist schon erledigt.');
        if (!$accept) {
            $p['status'] = 'verworfen';
        } elseif ($p['mode'] === 'add') {
            $w = self::add($p['input']);
            $p['workout_id'] = $w['id'];
            $p['status'] = 'gespeichert';
        } else {
            $prev = Db::one('SELECT * FROM d3_workout_overrides WHERE workout_id = ?', [(int)$p['workout_id']]);
            $p['undo'] = $prev ?: false;
            self::update((int)$p['workout_id'], $p['input']);
            $p['status'] = 'gespeichert';
        }
        $p['decided_at'] = now()->format('Y-m-d H:i:s');
        Settings::set('wprop_' . $p['token'], $p);
        app_log('Training per Coach-Chat ' . ($accept ? ($p['mode'] === 'add' ? 'eingetragen' : 'geändert') : 'verworfen') . ' (#' . ($p['workout_id'] ?? '-') . '): ' . json_encode($p['new'], JSON_UNESCAPED_UNICODE));
        return $p;
    }

    /** Rückgängig: Eintrag wieder löschen bzw. alte Version wiederherstellen */
    public static function undoProposal(string $token): array
    {
        $p = self::proposal($token);
        if (!$p || $p['status'] !== 'gespeichert') throw new InvalidArgumentException('Hier gibt es nichts rückgängig zu machen.');
        $id = (int)$p['workout_id'];
        if ($p['mode'] === 'add') {
            if (Db::value('SELECT id FROM d3_workouts WHERE id = ?', [$id])) self::delete($id);
        } else {
            Db::run('DELETE FROM d3_workout_overrides WHERE workout_id = ?', [$id]);
            if (!empty($p['undo'])) {
                $row = array_intersect_key((array)$p['undo'], array_flip(array_column(Db::all('SHOW COLUMNS FROM d3_workout_overrides'), 'Field')));
                unset($row['updated_at']);
                Db::run('INSERT INTO d3_workout_overrides (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
            }
            self::afterChange(substr((string)Db::value('SELECT start_at FROM d3_workouts WHERE id = ?', [$id]), 0, 10));
        }
        $p['status'] = 'rueckgaengig';
        Settings::set('wprop_' . $p['token'], $p);
        app_log("Training-Änderung aus dem Coach-Chat rückgängig gemacht (#$id)");
        return $p;
    }

    // ------------------------------------------------------------------ Hilfen

    public static function brief(array $w): array
    {
        return ['id' => (int)$w['id'], 'source' => self::sourceLabel((string)$w['source']), 'activity' => $w['activity'], 'start' => substr($w['start_at'], 0, 16),
            'minutes' => round((float)$w['duration_min']), 'km' => $w['distance_km'] !== null ? round((float)$w['distance_km'], 2) : null,
            'avg_hr' => $w['avg_hr'] !== null ? (int)$w['avg_hr'] : null, 'edited' => (bool)($w['edited'] ?? false)];
    }

    public static function typeOf(array $w): string
    {
        $a = mb_strtolower((string)$w['activity']);
        if (str_contains($a, 'high speed') || str_contains($a, '60 m')) return 'hsr';
        if (str_contains($a, 'sprint')) return 'sprints';
        if (str_contains($a, 'spiel')) return 'spiel';
        if (str_contains($a, 'fußball') || str_contains($a, 'fussball') || str_contains($a, 'soccer')) return 'fussball';
        if (str_contains($a, 'rumpf') || str_contains($a, 'core')) return 'rumpf';
        return match ($w['category']) { 'strength' => 'kraft', 'mobility' => 'yoga', 'cardio' => Aggregator::isRun($w) || str_contains($a, 'lauf') ? 'lauf' : 'sonstiges', 'hiit' => 'sprints', default => 'sonstiges' };
    }

    public static function pace(array $w): ?string
    {
        $km = (float)($w['distance_km'] ?? 0);
        if ($km < 0.3) return null;
        $s = (int)round((float)$w['duration_min'] * 60 / $km);
        return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT);
    }

    /** Gefühlte Anstrengung liegt wie bisher bei der Bewertung (d3_workout_ratings) */
    private static function saveRpe(int $id, ?int $rpe, string $start): void
    {
        if (!Aggregator::hasTable('d3_workout_ratings')) return;
        Db::run("INSERT INTO d3_workout_ratings (workout_id, day, rpe, data_hash) VALUES (?,?,?,'') ON DUPLICATE KEY UPDATE rpe = VALUES(rpe), data_hash = ''", [$id, substr($start, 0, 10), $rpe]);
    }

    /** Nach einer Änderung: Tageswerte, Coach-Kontext und Pflicht-Abgleich auffrischen */
    private static function afterChange(string $day): void
    {
        try { if (method_exists('Aggregator', 'recomputeDays')) Aggregator::recomputeDays([$day]); } catch (Throwable $e) { app_log('Neuberechnung: ' . $e->getMessage()); }
        if (class_exists('CoachContext')) CoachContext::invalidate();
        if (class_exists('ClubPlan') && ClubPlan::available() && method_exists('ClubPlan', 'matchRecent')) {
            try { ClubPlan::matchRecent(); } catch (Throwable $e) { app_log('Pflicht-Abgleich: ' . $e->getMessage()); }
        }
    }
}
