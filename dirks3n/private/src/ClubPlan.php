<?php
declare(strict_types=1);

/**
 * Vereinspläne (Update 8): Pflicht-Einheiten fest einplanen, innerhalb der Woche verschieben, Erfüllung verfolgen.
 *
 * Ein Plan (d3_club_plans.plan_json) hat:
 *   week      ISO-Wochentag (1 = Mo … 7 = So) → Liste von Einheiten-Schlüsseln
 *   rest_days Ruhetage (bleiben frei, außer du änderst es selbst)
 *   units     Einheiten: title, duty (Pflicht ja/nein), kind, intensity, minutes, hard, blocks (Ablauf) oder routine (Lyfta)
 *   unclear   unklare Stellen (z. B. aus dem Import) zur Rückfrage
 * Jede Einheit an einem Tag ist eine Zeile in d3_duty_units (geplanter Tag, aktueller Tag, Status, Zuordnung).
 * Kalender: jede Einheit bekommt einen Eintrag (origin 'duty', uid 'duty-<id>').
 */
final class ClubPlan
{
    public const STATUS = ['offen' => 'offen', 'erledigt' => 'erledigt', 'verpasst' => 'verpasst', 'ausgelassen' => 'bewusst ausgelassen'];
    public const KINDS_ALLOWED = ['Kraft', 'Lauf', 'Intervalle', 'Plyometrik', 'Calisthenics', 'Yoga/Mobilität', 'Aktive Erholung', 'Fußball'];

    private static ?array $routines = null;
    /** Selbsttest: ältere Prüfungen laufen ohne Vereinsplan */
    public static bool $testing = false; // Selbsttest: keine Sicherungsdatei anlegen
    public static bool $off = false;

    public static function available(): bool
    {
        return !self::$off && Aggregator::hasTable('d3_club_plans') && Aggregator::hasTable('d3_duty_units');
    }

    /** Der mitgelieferte Plan „Wintervorbereitung 2026/2027“ (zum Anlegen mit Vorschau) */
    public static function builtin(): array
    {
        return require dirname(__DIR__) . '/data/vereinsplan_winter2026.php';
    }

    public static function routines(): array
    {
        return self::$routines ??= require dirname(__DIR__) . '/data/lyfta_routinen.php';
    }

    // ------------------------------------------------------------------ Plan prüfen und anlegen

    /** Plan prüfen und in ein sauberes Format bringen. Wirft InvalidArgumentException mit verständlicher Meldung. */
    public static function normalize(array $p): array
    {
        $name = trim((string)($p['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Der Plan braucht einen Namen.');
        $from = (string)($p['valid_from'] ?? '');
        $to = (string)($p['valid_to'] ?? '');
        if (!self::isDay($from) || !self::isDay($to)) throw new InvalidArgumentException('Bitte gültig von/bis als Datum angeben.');
        if ($to < $from) throw new InvalidArgumentException('„Gültig bis“ liegt vor „gültig von“.');
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 400) throw new InvalidArgumentException('Ein Plan darf höchstens ein gutes Jahr dauern.');
        $units = [];
        foreach ((array)($p['units'] ?? []) as $key => $u) {
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$key));
            if ($key === '' || !is_array($u)) continue;
            $kind = in_array($u['kind'] ?? '', self::KINDS_ALLOWED, true) ? $u['kind'] : 'Lauf';
            $routine = isset($u['routine']) && isset(self::routines()[$u['routine']]) ? (string)$u['routine'] : null;
            $blocks = [];
            foreach (array_slice((array)($u['blocks'] ?? []), 0, 20) as $b) {
                if (!is_array($b) || trim((string)($b['name'] ?? '')) === '') continue;
                $blk = in_array($b['block'] ?? '', Decision::BLOCKS, true) ? $b['block'] : 'info';
                $item = ['block' => $blk, 'name' => mb_substr(trim((string)$b['name']), 0, 80), 'detail' => mb_substr((string)($b['detail'] ?? ''), 0, 240)];
                foreach (['sets' => 50, 'rest_s' => 1200, 'distance_m' => 50000] as $k => $max) {
                    if ((int)($b[$k] ?? 0) > 0) $item[$k] = min($max, (int)$b[$k]);
                }
                foreach (['minutes' => 240.0, 'target_s' => 600.0] as $k => $max) {
                    if ((float)($b[$k] ?? 0) > 0) $item[$k] = min($max, round((float)$b[$k], 1));
                }
                foreach (['pace', 'pace_from', 'pace_to'] as $k) {
                    if (preg_match('/^\d{1,2}:\d{2}$/', trim((string)($b[$k] ?? '')))) $item[$k] = trim((string)$b[$k]);
                }
                if (!empty($b['unclear'])) $item['unclear'] = true;
                $blocks[] = $item;
            }
            $minutes = (int)($u['minutes'] ?? 0);
            if ($minutes <= 0) $minutes = $routine ? (int)self::routines()[$routine]['minutes'] : (int)round(array_sum(array_map(fn($b) => ($b['minutes'] ?? 0) * max(1, $b['sets'] ?? 1) + ($b['rest_s'] ?? 0) * max(0, ($b['sets'] ?? 1) - 1) / 60, $blocks)));
            if (!$routine && !$blocks) throw new InvalidArgumentException('Die Einheit „' . ($u['title'] ?? $key) . '“ hat keinen Ablauf.');
            $match = (array)($u['match'] ?? []);
            $units[$key] = array_filter([
                'title' => mb_substr(trim((string)($u['title'] ?? $key)), 0, 80),
                'duty' => (bool)($u['duty'] ?? true),
                'kind' => $kind,
                'intensity' => in_array($u['intensity'] ?? '', Decision::INTENSITIES, true) ? $u['intensity'] : 'mittel',
                'minutes' => max(10, min(240, $minutes)),
                'hard' => (bool)($u['hard'] ?? false),
                'legs' => (bool)($u['legs'] ?? ($routine ? self::routines()[$routine]['legs'] : false)),
                'routine' => $routine,
                'blocks' => $blocks,
                'match' => $match ?: null,
            ], fn($v) => $v !== null);
        }
        if (!$units) throw new InvalidArgumentException('Der Plan hat keine Einheiten.');
        $week = [];
        for ($wd = 1; $wd <= 7; $wd++) {
            $list = array_values(array_filter((array)($p['week'][$wd] ?? $p['week'][(string)$wd] ?? []), fn($k) => isset($units[$k])));
            $week[$wd] = array_slice($list, 0, 3);
        }
        if (!array_filter($week)) throw new InvalidArgumentException('Im Wochenraster steht keine Einheit.');
        return [
            'name' => mb_substr($name, 0, 160),
            'club' => mb_substr(trim((string)($p['club'] ?? '')), 0, 120),
            'valid_from' => $from, 'valid_to' => $to,
            'source' => mb_substr(trim((string)($p['source'] ?? '')), 0, 300),
            'week' => $week,
            'rest_days' => array_values(array_filter(array_map('intval', (array)($p['rest_days'] ?? [])), fn($d) => $d >= 1 && $d <= 7)),
            'units' => $units,
            'notes' => array_values(array_map(fn($n) => mb_substr((string)$n, 0, 300), (array)($p['notes'] ?? []))),
            'unclear' => array_values(array_map(fn($u) => ['where' => mb_substr((string)($u['where'] ?? ''), 0, 80), 'text' => mb_substr((string)($u['text'] ?? ''), 0, 400), 'resolved' => (bool)($u['resolved'] ?? false)], (array)($p['unclear'] ?? []))),
        ];
    }

    // ------------------------------------------------------------------ Import aus PDF/Fotos (Gemini)

    /**
     * Neuer Vereinsplan aus PDF oder Fotos. Gemini bekommt nur die Seiten und eine Liste der erlaubten Werte –
     * keine Gesundheitsdaten. Ergebnis ist nur eine Vorschau: nichts wird gespeichert, bis du bestätigst.
     * Unklare, unleserliche oder geschwärzte Stellen markiert Gemini (unclear) – die zeigt die Vorschau als offene Frage.
     * $files: [['mime' => 'image/jpeg'|'application/pdf', 'data' => base64], …]
     */
    public static function importFiles(array $files, string $hint = ''): array
    {
        if (!$files) throw new InvalidArgumentException('Bitte mindestens ein Foto oder eine PDF auswählen.');
        if (count($files) > 8) throw new InvalidArgumentException('Höchstens 8 Seiten auf einmal.');
        if (!Ai::photosAllowed('club_plan')) throw new InvalidArgumentException('Bitte zuerst freigeben, dass die Plan-Seiten an die KI gehen.');
        if (!Ai::available()) throw new InvalidArgumentException(Ai::unavailableReason() ?: 'KI gerade nicht verfügbar.');
        $parts = [];
        $total = 0;
        foreach ($files as $f) {
            $mime = (string)($f['mime'] ?? '');
            $data = (string)($f['data'] ?? '');
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) throw new InvalidArgumentException('Nur Fotos (JPG/PNG) oder PDF.');
            if ($mime === 'application/pdf' && Ai::provider() !== 'gemini') throw new InvalidArgumentException('PDF geht nur mit Gemini – bitte Fotos der Seiten nehmen.');
            if (!preg_match('/^[A-Za-z0-9+\/=]+$/', $data)) throw new InvalidArgumentException('Datei beschädigt.');
            $total += strlen($data);
            $parts[] = ['type' => 'image', 'mime' => $mime, 'data' => $data];
        }
        if ($total > 14_000_000) throw new InvalidArgumentException('Zusammen zu groß (max. ca. 10 MB) – bitte weniger Seiten oder kleinere Fotos.');
        $routines = implode(', ', array_map(fn($k, $r) => "$k = {$r['name']}", array_keys(self::routines()), self::routines()));
        $sys = 'Du liest den Trainingsplan eines Fußballvereins aus Fotos oder einer PDF und überträgst ihn genau in das Schema. Deutsch. Erfinde nichts. '
            . 'name: Titel des Plans; club: Verein; valid_from/valid_to: Zeitraum als YYYY-MM-DD (Jahr aus dem Plan, sonst ' . now()->format('Y') . '/' . now()->modify('+1 year')->format('Y') . ' passend wählen und in unclear vermerken). '
            . 'units: jede Trainingseinheit einmal. key kurz in Kleinbuchstaben (z. B. lauf30, hsr, kraft_a). days: Wochentage 1=Mo … 7=So, an denen sie laut Plan stattfindet. '
            . 'duty: true, wenn der Verein sie vorschreibt. kind: ' . implode('|', self::KINDS_ALLOWED) . '. intensity: leicht|mittel|hart. hard: true bei schnellen Läufen, Sprints, Intervallen. '
            . "Krafteinheiten: routine nur setzen, wenn es klar zu einer dieser eigenen Routinen passt ($routines), sonst leer und die Übungen als blocks. "
            . 'blocks: Ablauf in Reihenfolge (block: aufwaermen|hauptteil|uebung|abwaermen|info; minutes, sets, rest_s, distance_m, pace M:SS). Läufe mit Tempovorgabe: pace_from/pace_to und main_min (Dauer des Hauptteils). '
            . 'Sprints/60 m: sprint_reps, sprint_distance_m, sprint_target_s. rest_days: Ruhetage. notes: wichtige Hinweise des Trainers wörtlich und kurz. '
            . 'unclear: alles, was unleserlich, geschwärzt, abgeschnitten oder mehrdeutig ist, mit where (Einheit oder Stelle) und text (was genau unklar ist) – und den betroffenen Block mit unclear: true markieren. Lieber eine Frage zu viel als eine falsche Angabe.';
        $str = ['type' => 'string'];
        $int = ['type' => 'integer'];
        $num = ['type' => 'number'];
        $schema = ['type' => 'object', 'properties' => [
            'name' => $str, 'club' => $str, 'valid_from' => $str, 'valid_to' => $str,
            'rest_days' => ['type' => 'array', 'items' => $int], 'notes' => ['type' => 'array', 'items' => $str],
            'unclear' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['where' => $str, 'text' => $str]]],
            'units' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'key' => $str, 'title' => $str, 'duty' => ['type' => 'boolean'], 'kind' => ['type' => 'string', 'enum' => self::KINDS_ALLOWED],
                'intensity' => ['type' => 'string', 'enum' => Decision::INTENSITIES], 'minutes' => $int, 'hard' => ['type' => 'boolean'], 'legs' => ['type' => 'boolean'],
                'routine' => $str, 'days' => ['type' => 'array', 'items' => $int], 'pace_from' => $str, 'pace_to' => $str, 'main_min' => $int,
                'sprint_reps' => $int, 'sprint_distance_m' => $int, 'sprint_target_s' => $num,
                'blocks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'block' => ['type' => 'string', 'enum' => Decision::BLOCKS], 'name' => $str, 'detail' => $str, 'minutes' => $num, 'sets' => $int, 'rest_s' => $int,
                    'distance_m' => $int, 'pace' => $str, 'unclear' => ['type' => 'boolean']], 'required' => ['block', 'name']]],
            ], 'required' => ['key', 'title', 'kind', 'days']]],
        ], 'required' => ['name', 'valid_from', 'valid_to', 'units']];
        $parts[] = ['type' => 'text', 'text' => 'Bitte den Plan übertragen.' . ($hint !== '' ? ' Hinweis von mir: ' . mb_substr($hint, 0, 300) : '')];
        $r = Ai::structured('club_plan', $sys, $parts, $schema, 8000);
        if (!($r['ok'] ?? false)) throw new InvalidArgumentException('Plan konnte nicht gelesen werden: ' . ($r['error'] ?? 'unbekannt'));
        $plan = self::fromImport((array)$r['data']);
        $plan['source'] = 'Import aus ' . count($files) . ' Datei(en) am ' . now()->format('d.m.Y');
        app_log('Vereinsplan-Import gelesen: ' . $plan['name'] . ', ' . count($plan['units']) . ' Einheiten, ' . count($plan['unclear']) . ' unklare Stellen');
        return $plan;
    }

    /** Antwort der KI in das Plan-Format bringen (Wochenraster aus days, Abgleich-Regeln aus Pace/Sprints) */
    public static function fromImport(array $d): array
    {
        $units = [];
        $week = array_fill(1, 7, []);
        $unclear = array_map(fn($u) => ['where' => (string)($u['where'] ?? ''), 'text' => (string)($u['text'] ?? ''), 'resolved' => false], (array)($d['unclear'] ?? []));
        foreach ((array)($d['units'] ?? []) as $u) {
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($u['key'] ?? ''))) ?: 'e' . (count($units) + 1);
            while (isset($units[$key])) $key .= '2';
            $kind = (string)($u['kind'] ?? 'Lauf');
            $blocks = [];
            foreach ((array)($u['blocks'] ?? []) as $b) {
                $x = array_filter(['block' => $b['block'] ?? 'info', 'name' => $b['name'] ?? '', 'detail' => $b['detail'] ?? '', 'minutes' => $b['minutes'] ?? null, 'sets' => $b['sets'] ?? null,
                    'rest_s' => $b['rest_s'] ?? null, 'distance_m' => $b['distance_m'] ?? null, 'pace' => $b['pace'] ?? null, 'unclear' => !empty($b['unclear']) ?: null], fn($v) => $v !== null && $v !== '' && $v !== 0);
                $blocks[] = $x;
            }
            $routine = isset(self::routines()[(string)($u['routine'] ?? '')]) ? (string)$u['routine'] : null;
            $match = null;
            if (in_array($kind, ['Lauf'], true) && preg_match('/^\d{1,2}:\d{2}$/', (string)($u['pace_from'] ?? '')) && preg_match('/^\d{1,2}:\d{2}$/', (string)($u['pace_to'] ?? ''))) {
                $match = ['type' => 'run', 'main_min' => max(5, (int)($u['main_min'] ?? 30)), 'pace' => [$u['pace_from'], $u['pace_to']], 'gps_ok' => true];
            } elseif ((int)($u['sprint_reps'] ?? 0) > 0) {
                $match = ['type' => 'sprint', 'gps_ok' => false, 'reps' => (int)$u['sprint_reps'], 'target_s' => (float)($u['sprint_target_s'] ?? 0) ?: null, 'distance_m' => (int)($u['sprint_distance_m'] ?? 0) ?: null];
            } elseif ($kind === 'Lauf') {
                $match = ['type' => 'run', 'main_min' => max(5, (int)($u['main_min'] ?? $u['minutes'] ?? 30)), 'pace' => ['3:30', '7:30'], 'gps_ok' => true];
            }
            if (!$routine && !$blocks) {
                $blocks[] = ['block' => 'info', 'name' => (string)($u['title'] ?? $key), 'detail' => 'Ablauf im Plan nicht lesbar', 'unclear' => true];
                $unclear[] = ['where' => (string)($u['title'] ?? $key), 'text' => 'Kein Ablauf erkannt – bitte ergänzen oder Einheit prüfen.', 'resolved' => false];
            }
            $units[$key] = array_filter(['title' => $u['title'] ?? $key, 'duty' => $u['duty'] ?? true, 'kind' => $kind, 'intensity' => $u['intensity'] ?? 'mittel',
                'minutes' => $u['minutes'] ?? 0, 'hard' => $u['hard'] ?? false, 'legs' => $u['legs'] ?? null, 'routine' => $routine, 'blocks' => $blocks, 'match' => $match], fn($v) => $v !== null);
            foreach (array_unique(array_map('intval', (array)($u['days'] ?? []))) as $wd) if ($wd >= 1 && $wd <= 7) $week[$wd][] = $key;
        }
        $from = (string)($d['valid_from'] ?? '');
        $to = (string)($d['valid_to'] ?? '');
        if (!self::isDay($from)) { $from = self::monday(now()->modify('+1 day')->format('Y-m-d')); $unclear[] = ['where' => 'Zeitraum', 'text' => 'Startdatum nicht erkannt – bitte prüfen.', 'resolved' => false]; }
        if (!self::isDay($to) || $to < $from) { $to = (new DateTimeImmutable($from))->modify('+27 day')->format('Y-m-d'); $unclear[] = ['where' => 'Zeitraum', 'text' => 'Enddatum nicht erkannt – bitte prüfen.', 'resolved' => false]; }
        return self::normalize(['name' => (string)($d['name'] ?? '') ?: 'Neuer Vereinsplan', 'club' => (string)($d['club'] ?? ''), 'valid_from' => $from, 'valid_to' => $to,
            'week' => $week, 'rest_days' => (array)($d['rest_days'] ?? []), 'units' => $units, 'notes' => (array)($d['notes'] ?? []), 'unclear' => $unclear]);
    }

    /** Vorschau zum Prüfen vor dem Speichern: Wochen mit Datum, Einheiten mit Ablauf, offene Fragen */
    public static function preview(array $p): array
    {
        $p = self::normalize($p);
        $days = [];
        for ($d = new DateTimeImmutable($p['valid_from']); $d->format('Y-m-d') <= $p['valid_to']; $d = $d->modify('+1 day')) {
            $wd = (int)$d->format('N');
            $days[] = ['day' => $d->format('Y-m-d'), 'weekday' => $wd, 'units' => $p['week'][$wd], 'rest' => in_array($wd, $p['rest_days'], true)];
        }
        $duty = 0;
        foreach ($days as $x) foreach ($x['units'] as $k) if ($p['units'][$k]['duty']) $duty++;
        $routines = [];
        foreach ($p['units'] as $u) {
            if (!empty($u['routine'])) $routines[$u['routine']] = self::routineView($u['routine']);
        }
        return ['plan' => $p, 'days' => $days, 'duty_count' => $duty, 'routines' => $routines,
            'open_questions' => array_values(array_filter($p['unclear'], fn($u) => !$u['resolved']))];
    }

    /**
     * Plan speichern und ab einem Tag gültig machen.
     * $mode 'ersetzen': andere aktive Pläne enden am Vortag (ihre offenen Einheiten ab dem Tag entfallen, Erledigtes bleibt im Archiv).
     * $mode 'ergaenzen': andere Pläne laufen weiter.
     */
    public static function activate(array $p, ?string $fromDay = null, string $mode = 'ersetzen'): array
    {
        self::need();
        $p = self::normalize($p);
        $from = $fromDay && self::isDay($fromDay) ? max($fromDay, $p['valid_from']) : $p['valid_from'];
        if ($from > $p['valid_to']) throw new InvalidArgumentException('Das Startdatum liegt nach dem Planende.');
        $open = array_values(array_filter($p['unclear'], fn($u) => !$u['resolved']));
        if ($open) throw new InvalidArgumentException('Bitte erst die unklaren Stellen klären (' . count($open) . ').');
        if (!self::$testing) try { Backup::create('vor-vereinsplan'); } catch (Throwable $e) { app_log('Sicherung vor Vereinsplan: ' . $e->getMessage()); }
        Db::begin();
        try {
            if ($mode === 'ersetzen') {
                $prevDay = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
                foreach (Db::all("SELECT id, valid_from FROM d3_club_plans WHERE status = 'aktiv' AND valid_to >= ?", [$from]) as $old) {
                    // offene Einheiten ab dem Starttag entfallen, Erledigtes bleibt (Archiv mit deiner Erfüllung)
                    foreach (Db::all("SELECT id FROM d3_duty_units WHERE plan_id = ? AND day >= ? AND status = 'offen'", [$old['id'], $from]) as $u) self::dropUnit((int)$u['id']);
                    if ($old['valid_from'] >= $from) Db::run("UPDATE d3_club_plans SET status = 'archiv' WHERE id = ?", [$old['id']]);
                    else Db::run('UPDATE d3_club_plans SET valid_to = ? WHERE id = ?', [$prevDay, $old['id']]);
                }
            }
            Db::run("INSERT INTO d3_club_plans (name, club, valid_from, valid_to, source, status, plan_json) VALUES (?,?,?,?,?,'aktiv',?)",
                [$p['name'], $p['club'], $from, $p['valid_to'], $p['source'], json_encode($p, JSON_UNESCAPED_UNICODE)]);
            $id = (int)Db::pdo()->lastInsertId();
            $n = self::generate($id);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        self::syncCalendarRange($from, $p['valid_to']);
        self::replanToday();
        return ['id' => $id, 'units' => $n, 'from' => $from];
    }

    /** Einheiten-Zeilen für einen Plan anlegen (fehlende ergänzen, bestehende bleiben) */
    public static function generate(int $planId): int
    {
        $row = Db::one('SELECT * FROM d3_club_plans WHERE id = ?', [$planId]);
        if (!$row) return 0;
        $p = json_decode((string)$row['plan_json'], true);
        $n = 0;
        for ($d = new DateTimeImmutable($row['valid_from']); $d->format('Y-m-d') <= $row['valid_to']; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            foreach ($p['week'][(int)$d->format('N')] ?? [] as $key) {
                $u = $p['units'][$key];
                $n += Db::run('INSERT IGNORE INTO d3_duty_units (plan_id, unit_key, duty, planned_day, day) VALUES (?,?,?,?,?)', [$planId, $key, $u['duty'] ? 1 : 0, $day, $day])->rowCount();
            }
        }
        return $n;
    }

    public static function plans(): array
    {
        if (!self::available()) return [];
        return array_map(function ($r) {
            $u = Db::one("SELECT SUM(duty) AS duty, SUM(duty AND status = 'erledigt') AS done FROM d3_duty_units WHERE plan_id = ?", [$r['id']]);
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'club' => $r['club'], 'valid_from' => $r['valid_from'], 'valid_to' => $r['valid_to'],
                'status' => $r['valid_to'] < today() ? 'archiv' : $r['status'], 'source' => $r['source'],
                'duty' => (int)($u['duty'] ?? 0), 'duty_done' => (int)($u['done'] ?? 0)];
        }, Db::all('SELECT id, name, club, valid_from, valid_to, source, status FROM d3_club_plans ORDER BY valid_from DESC, id DESC'));
    }

    public static function plan(int $id): array
    {
        $r = Db::one('SELECT * FROM d3_club_plans WHERE id = ?', [$id]);
        if (!$r) throw new InvalidArgumentException('Plan nicht gefunden');
        $r['plan'] = json_decode((string)$r['plan_json'], true);
        unset($r['plan_json']);
        $r['id'] = (int)$r['id'];
        return $r;
    }

    /** Aktiver Plan an einem Tag (der zuletzt angelegte, falls sich zwei überschneiden) */
    public static function activeOn(string $day): ?array
    {
        if (!self::available()) return null;
        $r = Db::one("SELECT * FROM d3_club_plans WHERE status = 'aktiv' AND valid_from <= ? AND valid_to >= ? ORDER BY id DESC LIMIT 1", [$day, $day]);
        if (!$r) return null;
        $r['plan'] = json_decode((string)$r['plan_json'], true);
        unset($r['plan_json']);
        return $r;
    }

    // ------------------------------------------------------------------ Einheiten

    /** Einheiten eines Tages (ohne bewusst ausgelassene), Pflicht zuerst */
    public static function unitsForDay(string $day, bool $withSkipped = false): array
    {
        if (!self::available()) return [];
        $rows = Db::all('SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id WHERE u.day = ?' . ($withSkipped ? '' : " AND u.status <> 'ausgelassen'") . ' ORDER BY u.duty DESC, u.id', [$day]);
        return array_values(array_filter(array_map(fn($r) => self::present($r), $rows)));
    }

    public static function unit(int $id): array
    {
        $r = Db::one('SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id WHERE u.id = ?', [$id]);
        if (!$r) throw new InvalidArgumentException('Einheit nicht gefunden');
        return self::present($r);
    }

    private static function present(array $r): ?array
    {
        $p = json_decode((string)$r['plan_json'], true);
        $def = $p['units'][$r['unit_key']] ?? null;
        if (!$def) return null;
        return [
            'id' => (int)$r['id'], 'plan_id' => (int)$r['plan_id'], 'plan_name' => $r['plan_name'], 'key' => $r['unit_key'],
            'duty' => (bool)$r['duty'], 'planned_day' => $r['planned_day'], 'day' => $r['day'], 'status' => $r['status'],
            'workout_id' => $r['workout_id'] !== null ? (int)$r['workout_id'] : null, 'confirmed' => (bool)$r['confirmed'],
            'match' => $r['match_json'] ? json_decode((string)$r['match_json'], true) : null,
            'manual' => $r['manual_json'] ? json_decode((string)$r['manual_json'], true) : null,
            'variant' => (string)$r['variant'], 'moved_by' => (string)$r['moved_by'], 'moved_reason' => (string)$r['moved_reason'],
            'def' => $def, 'rest_days' => $p['rest_days'] ?? [],
        ];
    }

    /**
     * Einheit als Tagesplan (gleiches Format wie Decision/Plan). $level: 'normal' | 'leicht' (Vorschlag bei schlechten Werten).
     */
    public static function planFor(array $unit, string $level = 'normal'): array
    {
        $d = $unit['def'];
        $light = $level === 'leicht' || $unit['variant'] === 'leicht';
        $session = [];
        $minutes = (int)$d['minutes'];
        if (!empty($d['routine'])) {
            $session = self::routineSession($d['routine'], $light);
            $minutes = (int)self::routines()[$d['routine']]['minutes'] - ($light ? 10 : 0);
        } else {
            foreach ($d['blocks'] as $b) {
                if ($light) $b = self::lighter($b, $unit['key']);
                if ($b === null) continue;
                unset($b['unclear'], $b['pace_from'], $b['pace_to'], $b['target_s'], $b['distance_m']);
                $session[] = $b;
            }
            if ($light) $minutes = max(30, $minutes - 15);
        }
        $tag = $unit['duty'] ? 'Pflicht' : 'Vereinsplan-Tag';
        $why = $unit['duty']
            ? "Pflicht-Einheit aus dem Vereinsplan ({$unit['plan_name']})."
            : 'Deine Lyfta-Routine am Krafttag des Vereinsplans.';
        if ($unit['moved_by'] !== '' && $unit['day'] !== $unit['planned_day']) {
            $why .= ' Verschoben von ' . self::wd($unit['planned_day']) . ($unit['moved_reason'] !== '' ? ': ' . $unit['moved_reason'] : '') . '.';
        }
        if ($light) $why .= ' Leichtere Variante.';
        return [
            'train' => true, 'kind' => $d['kind'], 'focus' => $d['title'] . ($light ? ' (leichter)' : ''),
            'intensity' => $light ? ($d['intensity'] === 'hart' ? 'mittel' : 'leicht') : $d['intensity'],
            'duration_min' => $minutes, 'time_hint' => self::eventTime($unit['id']) ?? '', 'reasoning' => $why,
            'session' => $session, 'yoga' => null, 'warnings' => [],
            'plan_unit' => ['id' => $unit['id'], 'duty' => $unit['duty'], 'label' => $tag, 'title' => $d['title'], 'variant' => $light ? 'leicht' : ''],
        ];
    }

    /** Leichtere Variante eines Blocks (Vorschlag – die Entscheidung liegt bei dir) */
    private static function lighter(array $b, string $key): ?array
    {
        if ($b['block'] === 'lauf') {
            $b['minutes'] = max(20, (int)round(($b['minutes'] ?? 30) * 0.7));
            $b['detail'] = $b['minutes'] . ' min ruhiger als sonst (am langsamen Ende der Vorgabe oder etwas darüber)';
            if (!empty($b['pace_to'])) $b['pace'] = $b['pace_to'];
            return $b;
        }
        if ($b['block'] === 'intervall') {
            if (($b['name'] ?? '') === 'Sprints') {
                $b['sets'] = 4; $b['detail'] = '4 Läufe nur mit 80 % (keine 100 %), 4 min Pause';
                return $b;
            }
            $b['sets'] = max(3, (int)round(($b['sets'] ?? 6) / 2)); $b['detail'] = $b['sets'] . ' × 60 m locker-schnell (ca. 85 %), 90 s Pause';
            return $b;
        }
        return $b;
    }

    // ------------------------------------------------------------------ Lyfta-Routinen

    /** Routine als Trainingsblöcke mit Lyfta-Übung (für Gewichtsvorschlag und Vorlage in Lyfta) */
    public static function routineSession(string $key, bool $light = false): array
    {
        $r = self::routines()[$key] ?? null;
        if (!$r) return [];
        $out = [['block' => 'aufwaermen', 'name' => 'Aufwärmen', 'detail' => '5–8 min locker + 1–2 leichte Sätze der ersten Übung', 'minutes' => 6]];
        foreach ($r['exercises'] as $e) {
            [$min, $max] = [$e['reps_min'], $e['reps_max']];
            $id = self::lyftaId($e['name']);
            if (!empty($e['from_lyfta']) && $id) {
                $hist = Db::one('SELECT MIN(s.reps) AS lo, MAX(s.reps) AS hi FROM d3_lyfta_sets s JOIN (SELECT w.id FROM d3_lyfta_workouts w JOIN d3_lyfta_sets x ON x.workout_id = w.id WHERE x.exercise_id = ? GROUP BY w.id ORDER BY MAX(w.performed_at) DESC LIMIT 3) t ON t.id = s.workout_id WHERE s.exercise_id = ? AND s.set_type = 0 AND s.reps > 0', [$id, $id]);
                if ($hist && (int)$hist['lo'] > 0) [$min, $max] = [(int)$hist['lo'], max((int)$hist['lo'], (int)$hist['hi'])];
            }
            $sets = $light ? max(1, $e['sets'] - ($e['sets'] >= 4 ? 2 : 1)) : $e['sets'];
            $item = ['block' => 'uebung', 'name' => $e['name'], 'sets' => $sets, 'reps_min' => $min, 'reps_max' => $max, 'rest_s' => $e['rest_s'], 'detail' => ''];
            if ($id) $item['lyfta_id'] = $id; else $item['lyfta_name'] = $e['name'];
            $out[] = $item;
        }
        return $out;
    }

    /** Lyfta-Übung zum Namen (genau, sonst ähnlich geschrieben) */
    public static function lyftaId(string $name): ?int
    {
        if (!Aggregator::hasTable('d3_lyfta_exercises')) return null;
        $id = Db::value('SELECT id FROM d3_lyfta_exercises WHERE name = ? ORDER BY performed DESC LIMIT 1', [$name]);
        if ($id) return (int)$id;
        $norm = fn($s) => preg_replace('/[^a-z0-9]/', '', strtolower($s));
        $want = $norm($name);
        foreach (Db::all('SELECT id, name FROM d3_lyfta_exercises WHERE performed = 1') as $r) {
            if ($norm($r['name']) === $want) return (int)$r['id'];
        }
        return null;
    }

    /** Routine mit Abgleich gegen deine letzten Lyfta-Trainings */
    public static function routineView(string $key): array
    {
        $r = self::routines()[$key];
        $ex = [];
        foreach ($r['exercises'] as $e) {
            $id = self::lyftaId($e['name']);
            $last = null;
            if ($id) {
                $w = Db::one('SELECT w.id, w.performed_at FROM d3_lyfta_workouts w JOIN d3_lyfta_sets s ON s.workout_id = w.id WHERE s.exercise_id = ? ORDER BY w.performed_at DESC LIMIT 1', [$id]);
                if ($w) {
                    $sets = Db::all('SELECT weight, reps FROM d3_lyfta_sets WHERE workout_id = ? AND exercise_id = ? AND set_type = 0 ORDER BY set_no', [$w['id'], $id]);
                    $last = ['date' => substr($w['performed_at'], 0, 10), 'sets' => count($sets),
                        'text' => implode(' · ', array_map(fn($s) => (int)$s['reps'] . ((float)$s['weight'] > 0 ? ' × ' . str_replace('.', ',', (string)(float)$s['weight']) . ' kg' : ''), $sets))];
                }
            }
            $ex[] = ['name' => $e['name'], 'sets' => $e['sets'], 'reps' => $e['reps_min'] === $e['reps_max'] ? (string)$e['reps_min'] : "{$e['reps_min']}–{$e['reps_max']}",
                'from_lyfta' => !empty($e['from_lyfta']), 'in_lyfta' => (bool)$id, 'last' => $last,
                'diff' => $last && $last['sets'] !== $e['sets'] ? "zuletzt {$last['sets']} Sätze statt {$e['sets']}" : null];
        }
        $title = Db::one('SELECT title, performed_at FROM d3_lyfta_workouts WHERE title LIKE ? ORDER BY performed_at DESC LIMIT 1', ['%' . $r['name'] . '%']);
        return ['key' => $key, 'name' => $r['name'], 'minutes' => $r['minutes'], 'sets' => array_sum(array_column($r['exercises'], 'sets')),
            'exercises' => $ex, 'last_workout' => $title ? ['title' => $title['title'], 'date' => substr($title['performed_at'], 0, 10)] : null];
    }

    // ------------------------------------------------------------------ Verschieben (Faustregeln)

    /**
     * Faustregeln (keine Dogmen, aber Grundlage für automatische Verschiebungen):
     * - Schnelle Läufe (Sprints, 60 m) frisch laufen: Beine-Kraft frühestens 48 h davor fertig (also nicht am selben Tag oder am Vortag).
     *   Grund: Nach schwerem Beintraining sind Kraft und Schnelligkeit 1–2 Tage messbar geringer, das Verletzungsrisiko bei Sprints steigt.
     * - Beine-Kraft nicht am selben Tag wie Sprints; am Tag danach nur mit Hinweis (Beine brauchen nach Sprints meist 24–48 h).
     * - Höchstens eine Pflicht-Laufeinheit pro Tag und höchstens zwei Einheiten pro Tag.
     * - Ruhetag bleibt frei (außer du verschiebst selbst dorthin).
     * - Nur innerhalb derselben Woche (Mo–So) und innerhalb der Gültigkeit des Plans, nicht in die Vergangenheit.
     * Rückgabe: ['ok' => bool, 'errors' => [...], 'hints' => [...]]
     */
    public static function check(array $unit, string $toDay, bool $byUser = false): array
    {
        $errors = [];
        $hints = [];
        $plan = self::plan($unit['plan_id']);
        if (!self::isDay($toDay)) return ['ok' => false, 'errors' => ['Ungültiges Datum.'], 'hints' => []];
        if ($toDay < today()) $errors[] = 'Nicht in die Vergangenheit.';
        if ($toDay < $plan['valid_from'] || $toDay > $plan['valid_to']) $errors[] = 'Außerhalb der Gültigkeit des Plans.';
        if (self::monday($toDay) !== self::monday($unit['planned_day'])) $errors[] = 'Nur innerhalb derselben Woche (Mo–So).';
        $wd = (int)(new DateTimeImmutable($toDay))->format('N');
        if (in_array($wd, $unit['rest_days'] ?? self::unit($unit['id'])['rest_days'], true)) {
            if ($byUser) $hints[] = 'Das ist dein Ruhetag – geht, wenn du es so willst.';
            else $errors[] = 'Ruhetag bleibt frei.';
        }
        // Lage der anderen Einheiten dieser Woche, wenn diese Einheit am Zieltag läge
        $week = self::weekUnits(self::monday($unit['planned_day']));
        $place = [];
        foreach ($week as $u) {
            if ($u['status'] === 'ausgelassen') continue;
            $place[] = ['id' => $u['id'], 'day' => $u['id'] === $unit['id'] ? $toDay : $u['day'], 'def' => $u['def']];
        }
        $same = array_filter($place, fn($x) => $x['day'] === $toDay && $x['id'] !== $unit['id']);
        if (count($same) >= 2) $errors[] = 'An dem Tag stehen schon zwei Einheiten.';
        $isRun = fn($d) => in_array($d['kind'], ['Lauf', 'Intervalle'], true);
        if ($isRun($unit['def']) && array_filter($same, fn($x) => $isRun($x['def']))) $errors[] = 'An dem Tag ist schon eine Laufeinheit.';
        $diff = fn($a, $b) => (int)round((strtotime($b) - strtotime($a)) / 86400);
        foreach ($place as $a) {
            foreach ($place as $b) {
                if ($a['id'] === $b['id'] || !($a['id'] === $unit['id'] || $b['id'] === $unit['id'])) continue;
                if (!empty($a['def']['legs']) && !empty($b['def']['hard'])) {
                    $g = $diff($a['day'], $b['day']);   // Beine an Tag a, schnelle Läufe an Tag b
                    if ($g === 0 || $g === 1) $errors[] = 'Beine-Kraft ' . ($g === 0 ? 'am selben Tag wie' : 'am Tag vor') . ' den schnellen Läufen – dann bist du nicht frisch (Faustregel: 48 h Abstand).';
                    if ($g === -1) $hints[] = 'Beine-Kraft am Tag nach den Sprints – möglich, aber die Beine sind oft noch müde. Lieber Gewichte etwas niedriger.';
                }
            }
        }
        // Zeit am Zieltag
        if (!$errors) {
            $time = DayPlanner::place($toDay, (int)$unit['def']['minutes'], '', ['duty-' . $unit['id']]);
            if (!$time) {
                if ($byUser) $hints[] = 'An dem Tag findet die App kein freies Zeitfenster für ' . $unit['def']['minutes'] . ' min – prüfe deine Termine.';
                else $errors[] = 'Kein freies Zeitfenster für ' . $unit['def']['minutes'] . ' min.';
            }
        }
        return ['ok' => !$errors, 'errors' => array_values(array_unique($errors)), 'hints' => array_values(array_unique($hints))];
    }

    /** Mögliche Tage zum Verschieben (für die Auswahl in der App) */
    public static function options(int $unitId): array
    {
        $u = self::unit($unitId);
        $mon = new DateTimeImmutable(self::monday($u['planned_day']));
        $out = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $mon->modify("+$i day")->format('Y-m-d');
            if ($day === $u['day']) continue;
            $c = self::check($u, $day, true);
            $out[] = ['day' => $day, 'ok' => $c['ok'], 'errors' => $c['errors'], 'hints' => $c['hints']];
        }
        return $out;
    }

    /** Einheit auf einen anderen Tag legen (geprüft). $by: 'user' | 'coach' */
    public static function move(int $unitId, string $toDay, string $by = 'user', string $reason = '', ?string $time = null): array
    {
        $u = self::unit($unitId);
        if ($u['status'] === 'erledigt') throw new InvalidArgumentException('Erledigte Einheiten bleiben, wo sie sind.');
        $from = $u['day'];
        if ($toDay === $from && $time === null) return ['unit' => $u, 'hints' => []];
        if ($toDay !== $from) {
            $c = self::check($u, $toDay, $by === 'user');
            if (!$c['ok']) throw new InvalidArgumentException(implode(' ', $c['errors']));
        }
        Db::run('UPDATE d3_duty_units SET day = ?, moved_by = ?, moved_reason = ?, status = IF(status = \'verpasst\', \'offen\', status) WHERE id = ?',
            [$toDay, $toDay === $u['planned_day'] ? '' : $by, $toDay === $u['planned_day'] ? '' : mb_substr($reason, 0, 300), $unitId]);
        app_log(($u['duty'] ? 'Pflicht' : 'Vereinsplan') . " verschoben ($by): {$u['def']['title']} " . self::wd($from) . ' → ' . self::wd($toDay) . ($reason !== '' ? " ($reason)" : ''));
        self::syncCalendarUnit($unitId, $time);
        foreach (array_unique([$from, $toDay]) as $d) self::replanDay($d);
        $hints = $toDay !== $from ? self::check(self::unit($unitId), $toDay, true)['hints'] : [];
        return ['unit' => self::unit($unitId), 'hints' => $hints];
    }

    /**
     * Wochen-Check (Cron und beim Öffnen): Pflicht-Einheiten ohne freies Zeitfenster innerhalb der Woche verschieben,
     * vergangene offene Einheiten nach Wochenende als verpasst markieren. Gibt die automatischen Änderungen zurück.
     */
    public static function rebalance(?string $monday = null): array
    {
        if (!self::available()) return [];
        $changes = [];
        // Vergangene Wochen: offen → verpasst
        Db::run("UPDATE d3_duty_units SET status = 'verpasst' WHERE status = 'offen' AND duty = 1 AND day < ?", [self::monday(today())]);
        $monday ??= self::monday(today());
        foreach (self::weekUnits($monday) as $u) {
            if (!$u['duty'] || $u['status'] !== 'offen' || $u['day'] < today()) continue;
            if ($u['day'] === today() && self::eventTime($u['id'])) continue;   // heute schon mit Uhrzeit eingeplant
            if (DayPlanner::place($u['day'], (int)$u['def']['minutes'], '', ['duty-' . $u['id']])) continue;
            $reason = 'am ' . self::wd($u['day']) . ' kein freies Zeitfenster für ' . $u['def']['minutes'] . ' min (Termine oder Lernen)';
            $best = null;
            foreach (self::candidateDays($u) as $day) {
                if (self::check($u, $day)['ok']) { $best = $day; break; }
            }
            if ($best) {
                self::move($u['id'], $best, 'coach', $reason);
                $changes[] = ['unit' => $u['def']['title'], 'from' => $u['day'], 'to' => $best, 'reason' => $reason];
                if (class_exists('Notify')) {
                    try { Notify::add('coach', 'Pflicht verschoben', "{$u['def']['title']}: " . self::wd($u['day']) . ' → ' . self::wd($best) . " – $reason. Die Woche bleibt vollständig.", '#/training/verein', true); } catch (Throwable $e) { /* egal */ }
                }
            } else {
                Settings::set('duty_conflict_' . $u['id'], $reason);
                $changes[] = ['unit' => $u['def']['title'], 'from' => $u['day'], 'to' => null, 'reason' => $reason . ' – und kein anderer passender Tag in dieser Woche'];
            }
        }
        return $changes;
    }

    /** Kandidaten: erst Tage ohne Einheit, dann Tage mit einer Einheit; näher am Original zuerst */
    private static function candidateDays(array $u): array
    {
        $mon = new DateTimeImmutable(self::monday($u['planned_day']));
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $mon->modify("+$i day")->format('Y-m-d');
            if ($day === $u['day'] || $day < today()) continue;
            $busy = (int)Db::value("SELECT COUNT(*) FROM d3_duty_units WHERE day = ? AND status <> 'ausgelassen'", [$day]);
            $days[] = [$busy, abs(strtotime($day) - strtotime($u['planned_day'])), $day];
        }
        sort($days);
        return array_column($days, 2);
    }

    // ------------------------------------------------------------------ Status und Erfüllung

    public static function weekUnits(string $monday): array
    {
        if (!self::available()) return [];
        $sun = (new DateTimeImmutable($monday))->modify('+6 day')->format('Y-m-d');
        $rows = Db::all('SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id WHERE u.planned_day BETWEEN ? AND ? ORDER BY u.day, u.duty DESC, u.id', [$monday, $sun]);
        return array_values(array_filter(array_map(fn($r) => self::present($r), $rows)));
    }

    /** Alle Einheiten eines Plans (für das Archiv mit deiner Erfüllung) */
    public static function planUnits(int $planId): array
    {
        $rows = Db::all('SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id WHERE u.plan_id = ? ORDER BY u.planned_day, u.duty DESC, u.id', [$planId]);
        return array_values(array_map(function ($u) { unset($u['rest_days']); return $u; }, array_filter(array_map(fn($r) => self::present($r), $rows))));
    }

    /** Status setzen (erledigt, offen, bewusst ausgelassen) – mit Notiz und optional Zeiten (z. B. 6 × 60 m) */
    public static function setStatus(int $unitId, string $status, array $manual = []): array
    {
        if (!isset(self::STATUS[$status])) throw new InvalidArgumentException('Unbekannter Status');
        $u = self::unit($unitId);
        $man = $u['manual'] ?? [];
        if (isset($manual['times'])) {
            $man['times'] = array_values(array_map(fn($t) => round(max(0, min(60, (float)str_replace(',', '.', (string)$t))), 2), array_filter((array)$manual['times'], fn($t) => trim((string)$t) !== '')));
        }
        if (isset($manual['note'])) $man['note'] = mb_substr(trim((string)$manual['note']), 0, 300);
        if (isset($manual['sprints_done'])) $man['sprints_done'] = max(0, min(20, (int)$manual['sprints_done']));
        // Erledigt bestätigt → vorgeschlagenes Training (Abgleich) wird fest zugeordnet
        $wid = $u['workout_id'] ?: (int)($u['match']['workout_id'] ?? 0) ?: null;
        if ($status !== 'erledigt') $wid = $u['workout_id'];
        Db::run('UPDATE d3_duty_units SET status = ?, confirmed = ?, manual_json = ?, workout_id = ? WHERE id = ?',
            [$status, $status === 'erledigt' ? 1 : 0, $man ? json_encode($man, JSON_UNESCAPED_UNICODE) : null, $wid, $unitId]);
        if ($status === 'ausgelassen' || $u['status'] === 'ausgelassen') { self::syncCalendarUnit($unitId); self::replanDay($u['day']); }
        return self::unit($unitId);
    }

    // ------------------------------------------------------------------ Abgleich mit deinen Trainings (Google Health/Fitbit, Apple Health/Strava, Lyfta, von Hand)

    /**
     * Sucht für offene Einheiten bis heute ein passendes Training und prüft Dauer und Tempo.
     * Das Ergebnis ist nur ein Vorschlag (match_json) – erledigt wird die Einheit erst, wenn du bestätigst.
     */
    public static function matchRecent(?string $from = null): int
    {
        if (!self::available()) return 0;
        $from ??= now()->modify('-14 days')->format('Y-m-d');
        $rows = Db::all("SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id
                         WHERE u.day BETWEEN ? AND ? AND u.confirmed = 0 AND u.status IN ('offen','verpasst') ORDER BY u.day, u.duty DESC", [$from, today()]);
        if (!$rows) return 0;
        $taken = array_map('intval', array_column(Db::all('SELECT workout_id FROM d3_duty_units WHERE workout_id IS NOT NULL AND confirmed = 1'), 'workout_id'));
        $found = 0;
        foreach ($rows as $r) {
            $u = self::present($r);
            if (!$u) continue;
            $old = $u['match'];
            $m = self::matchUnit($u, $taken, (array)($old['rejected'] ?? []));
            if ($m && !empty($old['rejected'])) $m['rejected'] = $old['rejected'];
            if (!$m && !empty($old['rejected'])) $m = ['rejected' => $old['rejected']];
            $json = $m ? json_encode($m, JSON_UNESCAPED_UNICODE) : null;
            if ($json !== $r['match_json']) {
                Db::run('UPDATE d3_duty_units SET match_json = ? WHERE id = ?', [$json, $u['id']]);
                if ($m && !empty($m['workout_id']) && (int)($old['workout_id'] ?? 0) !== (int)$m['workout_id']) {
                    $found++;
                    if ($u['duty'] && class_exists('Notify')) {
                        try { Notify::add('coach', 'Pflicht-Einheit gefunden', $u['def']['title'] . ': ' . $m['text'] . ' Bitte kurz bestätigen.', '#/training/verein', false); } catch (Throwable $e) { /* egal */ }
                    }
                }
            }
            if ($m && !empty($m['workout_id'])) $taken[] = (int)$m['workout_id'];
        }
        return $found;
    }

    /** Passendes Training für eine Einheit (gleicher Tag zuerst, sonst gleiche Woche bis heute) */
    public static function matchUnit(array $u, array $taken = [], array $rejected = []): ?array
    {
        $spec = (array)($u['def']['match'] ?? []);
        $type = $spec['type'] ?? (!empty($u['def']['routine']) ? 'strength' : '');
        if ($type === '') return null;
        $mon = self::monday($u['day']);
        $end = min(today(), (new DateTimeImmutable($mon))->modify('+6 day')->format('Y-m-d'));
        $list = Aggregator::dedupedWorkouts("$mon 00:00:00", (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d 00:00:00'));
        $list = array_values(array_filter($list, fn($w) => !in_array((int)$w['id'], $taken, true) && !in_array((int)$w['id'], array_map('intval', $rejected), true)));
        $fits = function (array $w) use ($type): bool {
            $t = Workouts::typeOf($w);
            return match ($type) {
                'run' => Aggregator::isRun($w) || $t === 'lauf',
                'sprint' => in_array($t, ['sprints', 'hsr', 'lauf'], true) || $w['category'] === 'hiit' || Aggregator::isRun($w),
                'strength' => $w['category'] === 'strength' && $t !== 'rumpf',
                default => false,
            };
        };
        $cands = array_values(array_filter($list, $fits));
        if (!$cands) return null;
        // gleicher Tag zuerst, dann nächster Tag zum geplanten
        usort($cands, fn($a, $b) => abs(strtotime(substr($a['start_at'], 0, 10)) - strtotime($u['day'])) <=> abs(strtotime(substr($b['start_at'], 0, 10)) - strtotime($u['day']))
            ?: (float)$b['duration_min'] <=> (float)$a['duration_min']);
        $w = $cands[0];
        $sameDay = substr($w['start_at'], 0, 10) === $u['day'];
        // An einem anderen Tag nur, wenn dort nicht selbst eine Einheit derselben Art geplant ist
        if (!$sameDay) {
            $other = Db::value("SELECT COUNT(*) FROM d3_duty_units WHERE plan_id = ? AND day = ? AND id <> ? AND status <> 'ausgelassen'", [$u['plan_id'], substr($w['start_at'], 0, 10), $u['id']]);
            if ((int)$other > 0) return null;
        }
        $label = Workouts::sourceLabel((string)$w['source']);
        $when = ($sameDay ? 'am selben Tag' : 'am ' . self::wd(substr($w['start_at'], 0, 10))) . ' um ' . substr($w['start_at'], 11, 5);
        $base = ['workout_id' => (int)$w['id'], 'source' => $label, 'manual' => Workouts::isManual((string)$w['source']), 'edited' => (bool)($w['edited'] ?? false)];
        if ($type === 'run') return $base + self::checkRun($w, $spec, $when);
        if ($type === 'sprint') {
            return $base + ['text' => "{$w['activity']} $when, " . round((float)$w['duration_min']) . " min ($label).",
                'checks' => [['ok' => false, 'text' => 'Für 60 m und Sprints ist GPS zu ungenau – trag deine Zeiten ein, wenn du gestoppt hast, und bestätige.']], 'ok' => null];
        }
        $min = (int)($u['def']['minutes'] ?? 40);
        $okDur = (float)$w['duration_min'] >= 0.6 * $min;
        return $base + ['text' => "{$w['activity']} $when, " . round((float)$w['duration_min']) . " min ($label).",
            'checks' => [['ok' => $okDur, 'text' => $okDur ? 'Dauer passt zur Routine' : 'Deutlich kürzer als die Routine (' . $min . ' min)']], 'ok' => $okDur];
    }

    /**
     * Lauf prüfen: Hauptteil (ohne Einlaufen/Auslaufen) – Dauer im Zielbereich und Pace.
     * Mit km-Abschnitten: erster und letzter km zählen nicht (Ein-/Auslaufen), gezählt werden km im Zieltempo (± 10 s).
     * Ohne Abschnitte: nur grob über den Schnitt des ganzen Laufs.
     */
    public static function checkRun(array $w, array $spec, string $when = ''): array
    {
        [$lo, $hi] = array_map(fn($p) => self::paceSec((string)$p), (array)($spec['pace'] ?? ['5:00', '5:30']));
        $need = (int)($spec['main_min'] ?? 30);
        $det = !empty($w['details_json']) ? (array)json_decode((string)$w['details_json'], true) : [];
        $splits = array_values(array_filter((array)($det['splits'] ?? []), fn($sp) => isset($sp['pace_s']) && ($sp['km'] ?? 1) >= 0.9));
        $checks = [];
        $total = round((float)$w['duration_min']);
        $km = (float)($w['distance_km'] ?? 0);
        if (count($splits) >= 4 && empty($w['edited'])) {
            $core = array_slice($splits, 1, -1);
            $inZone = array_values(array_filter($core, fn($sp) => $sp['pace_s'] >= $lo - 10 && $sp['pace_s'] <= $hi + 10));
            $mainMin = (int)round(array_sum(array_map(fn($sp) => (float)($sp['sec'] ?? $sp['pace_s']), $inZone)) / 60);
            $paces = array_column($inZone ?: $core, 'pace_s');
            sort($paces);
            $med = $paces[intdiv(count($paces), 2)];
            $okDur = $mainMin >= $need * 0.85;
            $okPace = $inZone && $med >= $lo - 5 && $med <= $hi + 5;
            $checks[] = ['ok' => $okDur, 'text' => "Hauptteil im Zieltempo: ca. $mainMin von $need min" . ($okDur ? '' : ' – etwas kurz')];
            $checks[] = ['ok' => $okPace, 'text' => 'Pace im Hauptteil ' . self::paceStr((int)$med) . ' (Ziel ' . self::paceStr($lo) . '–' . self::paceStr($hi) . ')'
                . ($okPace ? '' : ($med < $lo ? ' – schneller als geplant' : ' – langsamer als geplant'))];
            $how = 'km-Abschnitte ohne ersten und letzten km';
        } else {
            $avg = $km > 0.3 ? (int)round((float)$w['duration_min'] * 60 / $km) : null;
            $okDur = $total >= $need;
            // Ein-/Auslaufen ziehen den Schnitt nach unten → großzügiger nach oben
            $okPace = $avg !== null && $avg >= $lo - 15 && $avg <= $hi + 25;
            $checks[] = ['ok' => $okDur, 'text' => "Dauer gesamt $total min (Hauptteil $need min)"];
            $checks[] = ['ok' => $okPace, 'text' => $avg ? 'Ø-Pace ' . self::paceStr($avg) . ' inkl. Ein-/Auslaufen (Ziel im Hauptteil ' . self::paceStr($lo) . '–' . self::paceStr($hi) . ')' : 'Keine Distanz – Tempo nicht prüfbar'];
            $how = !empty($w['edited']) ? 'von dir bearbeitete Werte' : 'nur Gesamtwerte, keine km-Abschnitte';
        }
        if (Workouts::isManual((string)$w['source'])) $checks[] = ['ok' => true, 'text' => 'Von Hand eingetragen – Werte nicht von der Uhr'];
        return ['text' => "{$w['activity']} $when, $total min" . ($km ? ', ' . str_replace('.', ',', (string)round($km, 1)) . ' km' : '') . " ($how).",
            'checks' => $checks, 'ok' => !in_array(false, array_column($checks, 'ok'), true)];
    }

    /** Training einer Einheit zuordnen ($confirm = gleich als erledigt bestätigen) oder Zuordnung lösen (workoutId 0) */
    public static function assign(int $unitId, int $workoutId, bool $confirm = false): array
    {
        $u = self::unit($unitId);
        if ($workoutId <= 0) {
            $m = $u['match'] ?? [];
            $rej = array_values(array_unique(array_merge((array)($m['rejected'] ?? []), $u['workout_id'] ? [$u['workout_id']] : [], !empty($m['workout_id']) ? [(int)$m['workout_id']] : [])));
            Db::run("UPDATE d3_duty_units SET workout_id = NULL, confirmed = 0, match_json = ?, status = IF(status = 'erledigt', 'offen', status) WHERE id = ?",
                [json_encode(['rejected' => $rej]), $unitId]);
            return self::unit($unitId);
        }
        $w = Db::one('SELECT * FROM d3_workouts WHERE id = ?', [$workoutId]);
        if (!$w) throw new InvalidArgumentException('Training nicht gefunden');
        $w = Workouts::apply([$w])[0];
        $spec = (array)($u['def']['match'] ?? []);
        $when = 'am ' . self::wd(substr($w['start_at'], 0, 10)) . ' um ' . substr($w['start_at'], 11, 5);
        $m = ['workout_id' => $workoutId, 'source' => Workouts::sourceLabel((string)$w['source']), 'manual' => Workouts::isManual((string)$w['source'])]
            + (($spec['type'] ?? '') === 'run' ? self::checkRun($w, $spec, $when) : ['text' => "{$w['activity']} $when, " . round((float)$w['duration_min']) . ' min (von dir zugeordnet).', 'checks' => [], 'ok' => null]);
        Db::run('UPDATE d3_duty_units SET workout_id = NULL, confirmed = 0 WHERE workout_id = ? AND id <> ?', [$workoutId, $unitId]);
        Db::run('UPDATE d3_duty_units SET workout_id = ?, match_json = ?, confirmed = ?, status = IF(?, \'erledigt\', status) WHERE id = ?',
            [$workoutId, json_encode($m, JSON_UNESCAPED_UNICODE), $confirm ? 1 : 0, $confirm ? 1 : 0, $unitId]);
        app_log("Vereinsplan: Einheit #$unitId ← Training #$workoutId" . ($confirm ? ' (bestätigt)' : ''));
        return self::unit($unitId);
    }

    /** Trainings der Woche zur Auswahl (Zuordnen von Hand) */
    public static function workoutChoices(int $unitId): array
    {
        $u = self::unit($unitId);
        $mon = self::monday($u['day']);
        $to = (new DateTimeImmutable($mon))->modify('+7 day')->format('Y-m-d 00:00:00');
        return array_map(fn($w) => Workouts::brief($w) + ['linked' => (int)$w['id'] === (int)$u['workout_id']], array_reverse(Aggregator::dedupedWorkouts("$mon 00:00:00", $to)));
    }

    /** Einheiten um einen Tag herum (für „Mit Pflicht-Einheit verknüpfen“ im Formular) */
    public static function unitsAround(string $day): array
    {
        if (!self::available() || !self::isDay($day)) return [];
        $mon = self::monday($day);
        $rows = Db::all("SELECT u.*, p.plan_json, p.name AS plan_name FROM d3_duty_units u JOIN d3_club_plans p ON p.id = u.plan_id
                         WHERE u.day BETWEEN ? AND ? AND u.status <> 'ausgelassen' ORDER BY u.day, u.duty DESC", [$mon, (new DateTimeImmutable($mon))->modify('+6 day')->format('Y-m-d')]);
        return array_values(array_map(fn($u) => ['id' => $u['id'], 'day' => $u['day'], 'title' => $u['def']['title'], 'duty' => $u['duty'], 'status' => $u['status'],
            'workout_id' => $u['workout_id'], 'sprint' => ($u['def']['match']['type'] ?? '') === 'sprint'], array_filter(array_map(fn($r) => self::present($r), $rows))));
    }

    private static function paceSec(string $p): int
    {
        [$m, $s] = array_map('intval', explode(':', $p) + [0, 0]);
        return $m * 60 + $s;
    }

    private static function paceStr(int $s): string
    {
        return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT);
    }

    /** Leichtere Variante übernehmen oder zurück zum Original */
    public static function setVariant(int $unitId, string $variant): array
    {
        $variant = $variant === 'leicht' ? 'leicht' : '';
        $u = self::unit($unitId);
        Db::run('UPDATE d3_duty_units SET variant = ? WHERE id = ?', [$variant, $unitId]);
        self::replanDay($u['day']);
        return self::unit($unitId);
    }

    /** Übersicht für die App: aktiver Plan, Woche mit Ampel, Countdown, Archiv */
    public static function overview(?string $monday = null): array
    {
        if (!self::available()) return ['available' => false];
        $monday ??= self::monday(today());
        $active = self::activeOn(today()) ?? self::activeOn($monday);
        if (!$active) {
            $next = Db::one("SELECT id, name, valid_from FROM d3_club_plans WHERE status = 'aktiv' AND valid_from > ? ORDER BY valid_from LIMIT 1", [today()]);
            return ['available' => true, 'active' => null, 'next' => $next, 'plans' => self::plans(), 'builtin' => self::builtin()['name']];
        }
        $units = self::weekUnits($monday);
        $duty = array_values(array_filter($units, fn($u) => $u['duty']));
        $done = count(array_filter($duty, fn($u) => $u['status'] === 'erledigt'));
        $missed = count(array_filter($duty, fn($u) => $u['status'] === 'verpasst' || ($u['status'] === 'offen' && $u['day'] < today())));
        $open = count($duty) - $done - $missed - count(array_filter($duty, fn($u) => $u['status'] === 'ausgelassen'));
        $ampel = $missed > 0 ? 'verpasst' : ($open > 0 ? 'offen' : 'auf_kurs');
        $daysLeft = (int)(new DateTimeImmutable(today()))->diff(new DateTimeImmutable($active['valid_to']))->format('%r%a') + 1; // Sommerzeit-sicher
        $all = Db::one('SELECT SUM(duty) AS n, SUM(duty AND status = \'erledigt\') AS done FROM d3_duty_units WHERE plan_id = ?', [$active['id']]);
        foreach ($units as &$u) {
            $u['time'] = self::eventTime($u['id']);
            $u['conflict'] = Settings::get('duty_conflict_' . $u['id']) ?: null;
            $u['overdue'] = $u['status'] === 'offen' && $u['day'] < today();
            unset($u['rest_days']);
        }
        unset($u);
        return [
            'available' => true,
            'active' => ['id' => (int)$active['id'], 'name' => $active['name'], 'club' => $active['club'], 'valid_from' => $active['valid_from'], 'valid_to' => $active['valid_to'],
                'source' => $active['source'], 'plan' => $active['plan'], 'days_left' => max(0, $daysLeft), 'total' => (int)$all['n'], 'total_done' => (int)$all['done']],
            'week' => ['monday' => $monday, 'units' => $units, 'duty' => count($duty), 'done' => $done, 'open' => max(0, $open), 'missed' => $missed, 'ampel' => $ampel,
                'prev' => (new DateTimeImmutable($monday))->modify('-7 day')->format('Y-m-d'), 'next' => (new DateTimeImmutable($monday))->modify('+7 day')->format('Y-m-d')],
            'routines' => array_map(fn($k) => self::routineView($k), array_values(array_unique(array_filter(array_map(fn($u) => $u['routine'] ?? null, $active['plan']['units']))))),
            'plans' => self::plans(),
        ];
    }

    /** Kurz für die Startseite und den Coach */
    public static function forPrompt(string $day): ?array
    {
        $active = self::activeOn($day);
        if (!$active) return null;
        $mon = self::monday($day);
        $units = self::weekUnits($mon);
        return [
            'plan' => $active['name'], 'until' => $active['valid_to'],
            'week' => array_map(fn($u) => array_filter(['day' => $u['day'], 'unit' => $u['def']['title'], 'pflicht' => $u['duty'], 'status' => $u['status'],
                'hart' => $u['def']['hard'] ?: null, 'beine' => !empty($u['def']['legs']) ?: null], fn($v) => $v !== null), $units),
            'rest_days' => $active['plan']['rest_days'] ?? [],
        ];
    }

    // ------------------------------------------------------------------ Kalender

    public static function eventTime(int $unitId): ?string
    {
        $t = Db::value("SELECT start_at FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", ['duty-' . $unitId]);
        return $t ? substr((string)$t, 11, 5) : null;
    }

    /** Kalendereintrag einer Einheit setzen (Uhrzeit bleibt, wenn sie noch passt) */
    public static function syncCalendarUnit(int $unitId, ?string $time = null): void
    {
        $u = self::unit($unitId);
        $uid = 'duty-' . $unitId;
        $old = Db::one("SELECT start_at FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", [$uid]);
        if ($u['status'] === 'ausgelassen') { Db::run("DELETE FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", [$uid]); DayPlanner::clearCache(); return; }
        if ($u['day'] < today() && $old) return;   // Vergangenes bleibt
        $min = (int)$u['def']['minutes'];
        if ($time === null && $old && substr((string)$old['start_at'], 0, 10) === $u['day']) $time = substr((string)$old['start_at'], 11, 5);
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", [$uid]);
        DayPlanner::clearCache();
        $fallback = false;
        if ($time === null || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            $time = DayPlanner::place($u['day'], $min, self::preferPart($u), [$uid], $u['duty'] ? 'verein' : 'kraft');
            if ($time === null) { $time = '17:00'; $fallback = true; }   // Platzhalter – du wählst die Uhrzeit
        }
        $start = new DateTimeImmutable("{$u['day']} $time:00");
        $title = ($u['duty'] ? 'Pflicht · ' : 'Vereinsplan · ') . $u['def']['title'] . ($u['variant'] === 'leicht' ? ' (leichter)' : '');
        $notes = $u['duty'] ? 'Pflicht-Einheit aus dem Vereinsplan (' . $u['plan_name'] . ').' : 'Deine Lyfta-Routine am Krafttag des Vereinsplans.';
        Db::run("INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes) VALUES ('duty', ?, ?, '', ?, ?, 0, 'sport', ?)",
            [$uid, $title, $start->format('Y-m-d H:i:s'), $start->modify("+$min minutes")->format('Y-m-d H:i:s'), $notes]);
        DayPlanner::clearCache();
        Settings::set('duty_conflict_' . $unitId, $fallback ? 'Kein freies Zeitfenster gefunden – Uhrzeit im Kalender selbst wählen' : '');
        if (class_exists('Scheduler')) Scheduler::resolveDay($u['day'], 'Vereinsplan eingeplant');
    }

    private static function preferPart(array $u): string
    {
        return in_array($u['def']['kind'], ['Lauf', 'Intervalle'], true) ? 'nachmittags' : '';
    }

    public static function syncCalendarRange(string $from, string $to): void
    {
        $from = max($from, today());
        foreach (Db::all('SELECT id FROM d3_duty_units WHERE day BETWEEN ? AND ? ORDER BY day, duty DESC, id', [$from, $to]) as $r) {
            try { self::syncCalendarUnit((int)$r['id']); } catch (Throwable $e) { app_log('Kalender Vereinsplan: ' . $e->getMessage()); }
        }
    }

    // ------------------------------------------------------------------ Hilfen

    private static function dropUnit(int $id): void
    {
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", ['duty-' . $id]);
        Db::run('DELETE FROM d3_duty_units WHERE id = ?', [$id]);
    }

    /** Tagesplan eines Tages neu erzeugen (nur heute; Zukunft wird am Tag selbst geplant) */
    public static function replanDay(string $day): void
    {
        if ($day !== today() || !Decision::get($day)) return;
        try { Decision::make($day, true, ''); } catch (Throwable $e) { app_log('Neuplanung nach Vereinsplan-Änderung: ' . $e->getMessage()); }
    }

    private static function replanToday(): void
    {
        self::replanDay(today());
    }

    public static function monday(string $day): string
    {
        $d = new DateTimeImmutable($day);
        return $d->modify('-' . ((int)$d->format('N') - 1) . ' day')->format('Y-m-d');
    }

    public static function wd(string $day): string
    {
        $d = new DateTimeImmutable($day);
        return ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int)$d->format('N')] . ' ' . $d->format('d.m.');
    }

    private static function isDay(string $s): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
    }

    private static function need(): void
    {
        if (!self::available()) throw new InvalidArgumentException('Die Datenbank wird gerade aktualisiert. Bitte die App einmal neu laden.');
    }
}
