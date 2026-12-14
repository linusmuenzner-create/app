<?php
declare(strict_types=1);

/**
 * Trainingsplan eines Tages = eine oder mehrere Einheiten („Slots“).
 *  Slot 0  = Haupteinheit (Tabelle d3_decisions, wie bisher)
 *  Slot >0 = weitere Einheiten (Tabelle d3_plan_extra, z. B. Kraft morgens + Lauf abends)
 * Jede Einheit mit Training bekommt einen Kalendereintrag (origin 'plan') mit realistischer Uhrzeit.
 */
final class Plan
{
    public const MAX_PER_DAY = 3;

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_plan_extra');
    }

    /** Alle Einheiten eines Tages in fester Reihenfolge (Nr. 1 = Haupteinheit) */
    public static function sessions(string $day): array
    {
        $out = [];
        $main = Decision::get($day);
        if ($main) $out[] = ['slot' => 0, 'plan' => Decision::summary($main), 'origin' => $main['engine'], 'updated_at' => $main['updated_at'] ?? null];
        if (self::available()) {
            foreach (Db::all('SELECT * FROM d3_plan_extra WHERE day = ? ORDER BY id', [$day]) as $r) {
                $out[] = ['slot' => (int)$r['id'], 'plan' => (array)json_decode((string)$r['plan_json'], true), 'origin' => $r['origin'], 'updated_at' => $r['updated_at']];
            }
        }
        // Einheiten aus dem Vereinsplan, die (noch) in keinem Tagesplan stehen, immer zeigen – Pflicht darf nicht verschwinden
        if (class_exists('ClubPlan') && ClubPlan::available()) {
            $have = [];
            foreach ($out as $s) if (!empty($s['plan']['plan_unit']['id'])) $have[(int)$s['plan']['plan_unit']['id']] = true;
            foreach (ClubPlan::unitsForDay($day) as $u) {
                if (isset($have[$u['id']])) continue;
                $out[] = ['slot' => -$u['id'], 'plan' => self::normalize(ClubPlan::planFor($u)), 'origin' => 'duty', 'updated_at' => null, 'virtual' => true];
            }
        }
        $times = [];
        foreach (Db::all("SELECT uid, start_at, end_at FROM d3_calendar_events WHERE origin = 'plan' AND uid LIKE ?", ["plan-$day-%"]) as $e) {
            $times[$e['uid']] = [substr($e['start_at'], 11, 5), substr($e['end_at'], 11, 5)];
        }
        foreach ($out as $i => &$s) {
            $s['nr'] = $i + 1;
            $s['uid'] = self::uid($day, $s['slot']);
            [$s['time'], $s['end']] = $times[$s['uid']] ?? [null, null];
            if (!empty($s['plan']['plan_unit']['id']) && $s['time'] === null) {
                $ev = Db::one("SELECT start_at, end_at FROM d3_calendar_events WHERE origin = 'duty' AND uid = ?", ['duty-' . $s['plan']['plan_unit']['id']]);
                if ($ev) [$s['time'], $s['end']] = [substr($ev['start_at'], 11, 5), substr($ev['end_at'], 11, 5)];
            }
        }
        unset($s);
        return $out;
    }

    public static function get(string $day, int $slot): ?array
    {
        if ($slot === 0) {
            $d = Decision::get($day);
            return $d ? Decision::summary($d) : null;
        }
        $r = Db::one('SELECT plan_json FROM d3_plan_extra WHERE id = ? AND day = ?', [$slot, $day]);
        return $r ? (array)json_decode((string)$r['plan_json'], true) : null;
    }

    /**
     * Einheit speichern. $plan null → Einheit entfernen (Slot 0: Tagesplan ganz löschen).
     * $slot -1 → neue zusätzliche Einheit. Gibt die Slot-Nummer zurück.
     */
    public static function put(string $day, int $slot, ?array $plan, string $origin = 'coach'): int
    {
        if ($plan !== null) $plan = self::normalize($plan);
        if ($slot === 0) {
            if ($plan === null) {
                Db::run('DELETE FROM d3_decisions WHERE day = ?', [$day]);
            } else {
                Decision::store($day, $plan, $origin);
            }
            return 0;
        }
        if ($plan === null) {
            Db::run('DELETE FROM d3_plan_extra WHERE id = ?', [$slot]);
            return $slot;
        }
        $json = json_encode($plan, JSON_UNESCAPED_UNICODE);
        if ($slot > 0 && Db::value('SELECT id FROM d3_plan_extra WHERE id = ?', [$slot])) {
            Db::run('UPDATE d3_plan_extra SET plan_json = ?, day = ? WHERE id = ?', [$json, $day, $slot]);
            return $slot;
        }
        Db::run('INSERT INTO d3_plan_extra (day, origin, plan_json) VALUES (?,?,?)', [$day, $origin, $json]);
        return (int)Db::pdo()->lastInsertId();
    }

    /** Einheitliches Format (gleich wie Decision::summary) */
    public static function normalize(array $p): array
    {
        $p += ['train' => true, 'kind' => 'Aktive Erholung', 'focus' => '', 'intensity' => 'mittel', 'duration_min' => 0, 'time_hint' => '',
            'reasoning' => '', 'session' => [], 'yoga' => null, 'warnings' => []];
        $kind = in_array($p['kind'], Decision::KINDS, true) ? $p['kind'] : 'Aktive Erholung';
        return [
            'train' => (bool)$p['train'] && $kind !== 'Ruhetag', 'kind' => $kind, 'focus' => mb_substr((string)$p['focus'], 0, 160),
            'intensity' => in_array($p['intensity'], Decision::INTENSITIES, true) ? $p['intensity'] : 'mittel',
            'duration_min' => max(0, min(240, (int)$p['duration_min'])), 'time_hint' => mb_substr((string)$p['time_hint'], 0, 40),
            'reasoning' => mb_substr((string)$p['reasoning'], 0, 600), 'session' => array_values((array)$p['session']),
            'yoga' => is_array($p['yoga']) ? $p['yoga'] : null, 'warnings' => array_values((array)$p['warnings']),
        ] + (isset($p['plan_unit']) && is_array($p['plan_unit']) ? ['plan_unit' => $p['plan_unit']] : []) + (isset($p['health']) && is_array($p['health']) ? ['health' => $p['health']] : []);
    }

    /** Fingerabdruck zum Vergleichen (für Prüfung und Rückgängig) */
    public static function fingerprint(?array $p): string
    {
        if ($p === null) return 'null';
        $p = self::normalize($p);
        return md5(json_encode([$p['train'], $p['kind'], $p['intensity'], $p['duration_min'], $p['time_hint'],
            array_map(fn($s) => [$s['name'] ?? '', $s['sets'] ?? 0, $s['reps_min'] ?? 0, $s['minutes'] ?? 0], $p['session'])], JSON_UNESCAPED_UNICODE));
    }

    public static function uid(string $day, int $slot): string
    {
        return "plan-$day-$slot";
    }

    /**
     * Kalendereinträge eines Tages neu setzen. Uhrzeit: Wunsch (HH:MM) oder automatisch in ein freies Fenster
     * (mit Wegzeiten/Puffern, nicht kurz vor Fußball). Vergangene Tage bleiben unverändert.
     */
    public static function syncCalendar(string $day): array
    {
        if ($day < today()) return [];
        $sessions = self::sessions($day);
        $uids = array_column($sessions, 'uid');
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'plan' AND uid LIKE ?", ["plan-$day-%"]);
        DayPlanner::clearCache();
        $placed = [];
        foreach ($sessions as $s) {
            $p = $s['plan'];
            if (!$p['train'] || in_array($p['kind'], ['Ruhetag', 'Fußball'], true)) continue;
            if (!empty($p['plan_unit']['id'])) {   // Vereinsplan-Einheit: eigener Kalendereintrag (duty-<id>)
                $placed[$s['slot']] = ClubPlan::eventTime((int)$p['plan_unit']['id']);
                continue;
            }
            $min = max(15, (int)$p['duration_min'] ?: 45);
            $hint = trim((string)$p['time_hint']);
            $fixed = preg_match('/^(\d{1,2}):(\d{2})$/', $hint, $m) ? sprintf('%02d:%02d', (int)$m[1], (int)$m[2]) : null;
            $time = $fixed !== null && ($day !== today() || $fixed >= now()->format('H:i'))
                ? $fixed : DayPlanner::place($day, $min, self::dayPart($hint), $uids, $p['kind'] === 'Yoga/Mobilität' ? 'yoga' : (in_array($p['kind'], ['Kraft', 'Calisthenics'], true) ? 'kraft' : 'zusatz'));
            if (!$time) { $placed[$s['slot']] = null; continue; }
            $start = new DateTimeImmutable("$day $time:00");
            $title = $p['kind'] . ($p['focus'] !== '' ? ' · ' . $p['focus'] : '');
            Db::run("INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes) VALUES ('plan', ?, ?, '', ?, ?, 0, ?, ?)",
                [$s['uid'], mb_substr($title, 0, 250), $start->format('Y-m-d H:i:s'), $start->modify("+$min minutes")->format('Y-m-d H:i:s'),
                 in_array($p['kind'], ['Yoga/Mobilität'], true) ? 'yoga' : 'sport',
                 mb_substr($p['intensity'] . ($p['reasoning'] !== '' ? ' – ' . $p['reasoning'] : ''), 0, 500)]);
            DayPlanner::clearCache();
            $placed[$s['slot']] = $time;
        }
        if (class_exists('Scheduler')) Scheduler::resolveDay($day, 'Training eingeplant');
        return $placed;
    }

    private static function dayPart(string $hint): string
    {
        $h = mb_strtolower($hint);
        foreach (['morgen' => 'morgens', 'früh' => 'morgens', 'mittag' => 'mittags', 'nachmittag' => 'nachmittags', 'abend' => 'abends'] as $k => $v) {
            if (str_contains($h, $k)) return $v;
        }
        return '';
    }

    /** Für Startseite / Training: alle Einheiten mit Uhrzeit (kompakt) */
    public static function forDay(string $day): array
    {
        return array_map(fn($s) => ['slot' => $s['slot'], 'nr' => $s['nr'], 'time' => $s['time'], 'end' => $s['end'], 'origin' => $s['origin']] + $s['plan'], self::sessions($day));
    }

    /** Kompakt für Coach-Kontext */
    public static function forPrompt(string $day): array
    {
        return array_map(fn($s) => array_filter([
            'nr' => $s['nr'], 'kind' => $s['plan']['kind'], 'focus' => $s['plan']['focus'] ?: null, 'intensity' => $s['plan']['train'] ? $s['plan']['intensity'] : null,
            'min' => $s['plan']['duration_min'] ?: null, 'time' => $s['time'],
            'exercises' => array_values(array_filter(array_map(fn($i) => ($i['block'] ?? '') === 'info' ? null : ($i['name'] . (!empty($i['detail']) ? ' (' . $i['detail'] . ')' : '')), $s['plan']['session']))) ?: null,
            'yoga_min' => $s['plan']['yoga']['minutes'] ?? null,
        ], fn($v) => $v !== null && $v !== ''), self::sessions($day));
    }
}
