<?php
declare(strict_types=1);

/**
 * Coach-Chat: Du sprichst mit dem Coach, er kennt Kalender, Plan und Erholung.
 * Er kann Termine eintragen und Pläne ändern:
 *  - Wünschst DU eine Änderung („mach heute lieber Laufen“), wird sie direkt übernommen.
 *  - Schlägt der COACH von sich aus etwas vor, siehst du Grund + alt/neu und bestätigst oder lehnst ab.
 * Alle Änderungen erscheinen im Kalender.
 */
final class Coach
{
    private const THREAD = 'coach';
    private const HISTORY = 12;
    public static bool $applying = false;

    public static function messages(int $limit = 60): array
    {
        $rows = Db::all('SELECT * FROM d3_chat_messages WHERE thread = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), [self::THREAD]);
        return array_reverse(array_map(function ($r) {
            $meta = $r['meta_json'] ? json_decode($r['meta_json'], true) : null;
            $changes = [];
            foreach ((array)($meta['change_ids'] ?? []) as $cid) {
                $c = Db::one('SELECT * FROM d3_plan_changes WHERE id = ?', [(int)$cid]);
                if ($c) $changes[] = self::presentChange($c);
            }
            return ['id' => (int)$r['id'], 'role' => $r['role'], 'content' => $r['content'], 'at' => $r['created_at'],
                'events' => $meta['events'] ?? [], 'changes' => $changes];
        }, $rows));
    }

    public static function greeting(): string
    {
        $wd = (int)now()->format('N');
        return $wd === 7
            ? 'Hi! Es ist Sonntag – lass uns die neue Woche planen. Welche Trainings, Spiele und Termine stehen an?'
            : 'Hi, ich bin dein Coach. Sag mir einfach, was ansteht („Donnerstag 19 Uhr Training, Samstag 15 Uhr Spiel“) oder was du ändern möchtest („heute lieber Laufen statt Kraft“).';
    }

    public static function reset(): void
    {
        Db::run('DELETE FROM d3_chat_messages WHERE thread = ?', [self::THREAD]);
    }

    // ------------------------------------------------------------------ Chat

    public static function send(string $text): array
    {
        $text = trim(mb_substr($text, 0, 1500));
        if ($text === '') throw new InvalidArgumentException('Bitte schreib etwas.');
        if (!Ai::available()) throw new InvalidArgumentException('Der Coach ist gerade nicht verfügbar: ' . Ai::unavailableReason() . '. Termine kannst du im Kalender direkt eintragen.');
        self::store('user', $text, null);
        $payload = [
            'now' => now()->format('Y-m-d H:i') . ' (' . Calendar::WEEKDAYS[(int)now()->format('N')] . ')',
            'week' => self::weekForPrompt(),
            'today_plan' => self::planForPrompt(today()),
            'tomorrow_plan' => self::planForPrompt(now()->modify('+1 day')->format('Y-m-d')),
            'readiness' => array_intersect_key(Readiness::forDay(today()), ['score' => 1, 'label' => 1]),
            'goals' => Goals::forPrompt(),
            'football' => Calendar::football(),
            'recent_workouts' => array_map(fn($t) => ['id' => $t['id'], 'day' => $t['day'], 'start' => $t['start'], 'activity' => $t['activity'], 'min' => $t['duration_min'], 'score' => $t['score'], 'rpe' => $t['rpe']],
                array_slice(Analysis::trainings(now()->modify('-7 days')->format('Y-m-d'), now()->modify('+1 day')->format('Y-m-d')), 0, 10)),
            'chat' => self::transcript(),
        ];
        $res = Ai::structured('coach', self::systemPrompt(), [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]], self::schema(), 6000);
        if (!$res['ok']) {
            Db::run('DELETE FROM d3_chat_messages WHERE thread = ? ORDER BY id DESC LIMIT 1', [self::THREAD]);
            throw new InvalidArgumentException('Der Coach ist gerade nicht erreichbar (' . $res['error'] . ').');
        }
        $d = $res['data'];
        [$events, $changeIds, $notes] = self::applyActions((array)($d['actions'] ?? []));
        $reply = mb_substr((string)($d['reply'] ?? ''), 0, 2000);
        if ($notes) $reply .= "\n\n" . implode("\n", $notes);
        self::store('assistant', $reply, ['events' => $events, 'change_ids' => $changeIds]);
        return self::messages();
    }

    private static function systemPrompt(): string
    {
        return <<<TXT
Du bist der Coach in der Fitness-App "dirks3n" (Deutsch, du-Form, kurz und freundlich, max. 4 Sätze).
Du kennst den Kalender der Woche (week: Tage mit Terminen; Termine mit id und editable), den Plan von heute/morgen und die Ziele.
Aufgaben:
1) Termine eintragen: Nennt der Nutzer Trainings, Spiele oder Termine, lege sie mit action "add_event" an (day YYYY-MM-DD, from/to HH:MM, title, category: football_match | football_training | sport | termin | other, repeat_weekly true nur bei "jede Woche"/"immer"). Ohne Endzeit: to "" (Training 90 min, Spiel 120 min). Relative Angaben ("Donnerstag") auf das nächste passende Datum ab now beziehen. Doppelte Termine (gleicher Tag, Uhrzeit, Kategorie) nicht erneut anlegen.
2) Termine löschen: "delete_event" mit event_id (nur editable).
3) Plan ändern: "change_plan" mit day, plan_kind, plan_focus, plan_intensity, plan_minutes, plan_time ("18:00") und plan_items = Liste "Name | Detail" (Kraft: "Squat | 4 × 6–8", englische Lyfta-Namen, kein Gewicht; Lauf: "Einlaufen | 10 min | 6:15", "Intervalle | 6 × 2 min | 4:10", "Auslaufen | 8 min"; Boxen: "Sandsack | 6 × 3 min"), optional yoga_minutes. user_requested = true, wenn der Nutzer die Änderung ausdrücklich verlangt hat; false, wenn du sie von dir aus vorschlägst (dann wird er gefragt). reason = kurzer Grund.
   Fußball hat Vorrang: kein schweres Beintraining am Tag vor einem Spiel, Erholung am Tag danach.
4) Lernblock verschieben (TMSnat-Lernplan, week[].study mit id): "move_study" mit block_id, day, from (HH:MM, leer = nächste freie Zeit), reason. Lernzeit nicht einfach streichen – verschieben.
5) Trainingsbewertung neu starten / korrigieren (recent_workouts mit id): "rerate" mit workout_id, optional duration_min (korrigierte Dauer), rpe (1–10), aborted (abgebrochen), excluded (falsche Daten, nicht bewerten), reason.
6) Sonst nur antworten (actions leer).
Keine Gewichte, keine medizinischen Diagnosen. Nur die Felder angeben, die zur Aktion gehören.
TXT;
    }

    /** Bewusst flache, einfache Vorlage (verschachtelte Vorlagen lehnt Gemini manchmal ab und sie sind langsamer) */
    private static function schema(): array
    {
        $str = ['type' => 'string'];
        return [
            'type' => 'object',
            'properties' => [
                'reply' => $str,
                'actions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['add_event', 'delete_event', 'change_plan', 'move_study', 'rerate']],
                            'day' => $str, 'from' => $str, 'to' => $str, 'title' => $str,
                            'category' => ['type' => 'string', 'enum' => array_keys(Calendar::CATEGORIES)],
                            'repeat_weekly' => ['type' => 'boolean'],
                            'event_id' => ['type' => 'integer'],
                            'user_requested' => ['type' => 'boolean'],
                            'reason' => $str,
                            'plan_kind' => ['type' => 'string', 'enum' => Decision::KINDS],
                            'plan_focus' => $str,
                            'plan_intensity' => ['type' => 'string', 'enum' => Decision::INTENSITIES],
                            'plan_minutes' => ['type' => 'integer'],
                            'plan_time' => $str,
                            'plan_items' => ['type' => 'array', 'items' => $str],
                            'yoga_minutes' => ['type' => 'integer'],
                            'block_id' => ['type' => 'integer'],
                            'workout_id' => ['type' => 'integer'],
                            'duration_min' => ['type' => 'integer'],
                            'rpe' => ['type' => 'integer'],
                            'aborted' => ['type' => 'boolean'],
                            'excluded' => ['type' => 'boolean'],
                        ],
                        'required' => ['type', 'day'],
                    ],
                ],
            ],
            'required' => ['reply', 'actions'],
        ];
    }

    /**
     * Plan aus den einfachen Feldern bauen. plan_items: "Name | Detail", z. B. "Kniebeuge | 4 × 6–8", "Dauerlauf | 35 min | 6:10".
     */
    public static function planFromFlat(array $a): array
    {
        $kind = in_array($a['plan_kind'] ?? '', Decision::KINDS, true) ? $a['plan_kind'] : 'Aktive Erholung';
        $strength = in_array($kind, ['Kraft', 'Plyometrik', 'Calisthenics'], true);
        $run = in_array($kind, ['Lauf', 'Intervalle'], true);
        $session = [];
        foreach (array_slice((array)($a['plan_items'] ?? []), 0, 12) as $line) {
            $parts = array_map('trim', explode('|', (string)$line));
            $name = mb_substr($parts[0] ?? '', 0, 80);
            if ($name === '') continue;
            $detail = mb_substr(implode(' · ', array_slice($parts, 1)), 0, 160);
            $item = ['block' => 'info', 'name' => $name, 'detail' => $detail, 'lyfta_id' => 0, 'sets' => 0, 'reps_min' => 0, 'reps_max' => 0, 'rest_s' => 0, 'minutes' => 0, 'pace' => ''];
            if (preg_match('/(\d+)\s*[×x]\s*(\d+)(?:\s*[–-]\s*(\d+))?/u', $detail, $m)) {
                $item['sets'] = (int)$m[1];
                $item['reps_min'] = (int)$m[2];
                $item['reps_max'] = (int)($m[3] ?? $m[2]);
                if ($strength) $item['block'] = 'uebung';
            }
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*min/u', $detail, $m)) $item['minutes'] = (float)str_replace(',', '.', $m[1]);
            if (preg_match('/\b(\d{1,2}:\d{2})\b/', $detail, $m)) $item['pace'] = $m[1];
            if ($run && $item['block'] === 'info') {
                $n = mb_strtolower($name);
                $item['block'] = str_contains($n, 'interv') ? 'intervall' : (preg_match('/einlauf|aufwärm/u', $n) ? 'aufwaermen' : (preg_match('/auslauf|cool/u', $n) ? 'cooldown' : 'lauf'));
                if ($item['block'] === 'intervall' && $item['sets'] > 0 && $item['reps_min'] > 0 && $item['minutes'] == 0) {
                    $item['minutes'] = $item['reps_min']; // "6 × 2 min" → 6 Wiederholungen à 2 Minuten
                }
            }
            $session[] = $item;
        }
        $yoga = (int)($a['yoga_minutes'] ?? 0) > 0 ? ['minutes' => (int)$a['yoga_minutes'], 'focus' => 'football', 'note' => ''] : null;
        return Decision::sanitize([
            'train' => $kind !== 'Ruhetag', 'kind' => $kind, 'focus' => (string)($a['plan_focus'] ?? ''),
            'intensity' => (string)($a['plan_intensity'] ?? 'mittel'), 'duration_min' => (int)($a['plan_minutes'] ?? 0),
            'time_hint' => (string)($a['plan_time'] ?? ''), 'reasoning' => (string)($a['reason'] ?? ''),
            'session' => $session, 'yoga' => $yoga, 'warnings' => [],
        ]);
    }

    private static function applyActions(array $actions): array
    {
        $events = [];
        $changeIds = [];
        $notes = [];
        self::$applying = true;
        try {
            foreach (array_slice($actions, 0, 10) as $a) {
                $type = (string)($a['type'] ?? '');
                try {
                    if ($type === 'add_event') {
                        $e = Calendar::save(['day' => $a['day'] ?? '', 'from' => $a['from'] ?? '', 'to' => $a['to'] ?? '', 'title' => $a['title'] ?? '',
                            'category' => $a['category'] ?? 'termin', 'repeat_weekly' => !empty($a['repeat_weekly'])], 'coach');
                        $events[] = ['action' => 'added', 'title' => $e['title'], 'start_at' => $e['start_at'], 'category' => $e['category'], 'repeat' => $e['repeat_weekly']];
                    } elseif ($type === 'delete_event' && (int)($a['event_id'] ?? 0) > 0) {
                        $row = Db::one('SELECT title, start_at FROM d3_calendar_events WHERE id = ?', [(int)$a['event_id']]);
                        Calendar::delete((int)$a['event_id']);
                        if ($row) $events[] = ['action' => 'deleted', 'title' => $row['title'], 'start_at' => $row['start_at']];
                    } elseif ($type === 'move_study' && (int)($a['block_id'] ?? 0) > 0) {
                        $old = Db::one('SELECT day, start_time, title FROM d3_study_blocks WHERE id = ?', [(int)$a['block_id']]);
                        $nb = StudyPlan::moveBlock((int)$a['block_id'], (string)($a['day'] ?? ''), ($a['from'] ?? '') !== '' ? (string)$a['from'] : null, 'Im Chat: ' . (string)($a['reason'] ?? 'verschoben'));
                        if ($old) $events[] = ['action' => 'moved', 'title' => $old['title'], 'start_at' => $old['day'] . ' ' . substr((string)$old['start_time'], 0, 5) . ' → ' . $nb['day'] . ' ' . ($nb['time'] ?? ''), 'category' => 'lernen'];
                    } elseif ($type === 'rerate' && (int)($a['workout_id'] ?? 0) > 0) {
                        $corr = [];
                        if ((int)($a['duration_min'] ?? 0) > 0) $corr['duration_min'] = (int)$a['duration_min'];
                        if ((int)($a['rpe'] ?? 0) > 0) $corr['rpe'] = (int)$a['rpe'];
                        if (array_key_exists('aborted', $a)) $corr['aborted'] = !empty($a['aborted']);
                        if (array_key_exists('excluded', $a)) $corr['excluded'] = !empty($a['excluded']);
                        $before = Db::value('SELECT score FROM d3_workout_ratings WHERE workout_id = ?', [(int)$a['workout_id']]);
                        $r = Rating::rerate((int)$a['workout_id'], $corr, 'Im Chat: ' . (string)($a['reason'] ?? 'neu bewertet'));
                        $events[] = ['action' => 'rerated', 'title' => 'Bewertung ' . ($before !== null ? $before . ' → ' : '') . ($r['score'] ?? '–'), 'start_at' => '', 'category' => 'rating', 'workout_id' => (int)$a['workout_id']];
                    } elseif ($type === 'change_plan' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($a['day'] ?? '')) && !empty($a['plan_kind'])) {
                        if ($a['day'] < today()) continue;
                        $id = self::recordChange((string)$a['day'], self::planFromFlat($a), !empty($a['user_requested']) ? 'user' : 'coach', (string)($a['reason'] ?? ''));
                        $changeIds[] = $id;
                    }
                } catch (InvalidArgumentException $e) {
                    $notes[] = '⚠︎ ' . $e->getMessage();
                }
            }
        } finally {
            self::$applying = false;
        }
        return [$events, $changeIds, $notes];
    }

    // ------------------------------------------------------------------ Planänderungen

    /**
     * Änderung festhalten. initiator 'user' → sofort übernehmen, 'coach' → Vorschlag zum Bestätigen.
     */
    public static function recordChange(string $day, array $newPlan, string $initiator, string $reason): int
    {
        $old = Decision::summary(Decision::get($day));
        $newPlan['session'] = self::weights($newPlan['session'] ?? []);
        if ($initiator === 'coach') {
            // ältere offene Vorschläge für diesen Tag verfallen
            Db::run("UPDATE d3_plan_changes SET status = 'rejected', decided_at = NOW() WHERE day = ? AND status = 'proposed'", [$day]);
        }
        Db::run('INSERT INTO d3_plan_changes (day, initiator, status, reason, old_json, new_json, decided_at) VALUES (?,?,?,?,?,?,?)',
            [$day, $initiator, $initiator === 'user' ? 'applied' : 'proposed', mb_substr($reason, 0, 500),
             $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null, json_encode($newPlan, JSON_UNESCAPED_UNICODE),
             $initiator === 'user' ? now()->format('Y-m-d H:i:s') : null]);
        $id = (int)Db::pdo()->lastInsertId();
        if ($initiator === 'user') {
            self::applyPlan($day, $newPlan, $reason);
        } else {
            Notify::add('plan_change', 'Coach schlägt eine Planänderung vor', mb_substr($reason, 0, 200), '#/kalender');
        }
        return $id;
    }

    /** Coach plant nach einer Kalenderänderung neu (als Vorschlag) */
    public static function proposeReplan(string $day, string $reason): ?int
    {
        if (self::$applying) return null;
        $old = Decision::get($day);
        [$new] = Decision::compute($day);
        if ($old && $old['kind'] === $new['kind'] && $old['intensity'] === $new['intensity'] && $old['focus'] === $new['focus']) {
            return null; // nichts Wesentliches geändert
        }
        return self::recordChange($day, $new, 'coach', $reason . ' ' . $new['reasoning']);
    }

    public static function decide(int $id, bool $accept): array
    {
        $c = Db::one('SELECT * FROM d3_plan_changes WHERE id = ?', [$id]);
        if (!$c || $c['status'] !== 'proposed') throw new InvalidArgumentException('Dieser Vorschlag ist nicht mehr offen.');
        Db::run('UPDATE d3_plan_changes SET status = ?, decided_at = NOW() WHERE id = ?', [$accept ? 'applied' : 'rejected', $id]);
        if ($accept) {
            self::applyPlan($c['day'], (array)json_decode((string)$c['new_json'], true), (string)$c['reason']);
        }
        return self::presentChange(Db::one('SELECT * FROM d3_plan_changes WHERE id = ?', [$id]));
    }

    private static function applyPlan(string $day, array $plan, string $reason): void
    {
        $plan += ['train' => true, 'kind' => 'Aktive Erholung', 'focus' => '', 'intensity' => 'leicht', 'duration_min' => 0, 'time_hint' => '', 'session' => [], 'warnings' => [], 'yoga' => null];
        if (trim((string)($plan['reasoning'] ?? '')) === '') $plan['reasoning'] = $reason;
        Decision::store($day, $plan, 'coach');
    }

    private static function weights(array $session): array
    {
        foreach ($session as &$it) {
            if (($it['block'] ?? '') === 'uebung' && !empty($it['lyfta_id']) && !empty($it['reps_min']) && Lyfta::available()) {
                $s = Lyfta::suggest((int)$it['lyfta_id'], (int)$it['reps_min'], (int)($it['reps_max'] ?? $it['reps_min']));
                $it['weight'] = $s['weight'];
            }
        }
        unset($it);
        return $session;
    }

    public static function presentChange(array $c): array
    {
        return [
            'id' => (int)$c['id'], 'day' => $c['day'], 'initiator' => $c['initiator'], 'status' => $c['status'], 'reason' => $c['reason'],
            'old' => $c['old_json'] ? json_decode((string)$c['old_json'], true) : null, 'new' => json_decode((string)$c['new_json'], true),
            'created_at' => $c['created_at'], 'decided_at' => $c['decided_at'],
        ];
    }

    public static function pendingChanges(): array
    {
        return array_map([self::class, 'presentChange'], Db::all("SELECT * FROM d3_plan_changes WHERE status = 'proposed' AND day >= ? ORDER BY day, id", [today()]));
    }

    // ------------------------------------------------------------------ Hilfen

    private static function store(string $role, string $content, ?array $meta): void
    {
        Db::run('INSERT INTO d3_chat_messages (thread, role, content, meta_json) VALUES (?,?,?,?)',
            [self::THREAD, $role, $content, $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null]);
    }

    private static function transcript(): array
    {
        $rows = array_reverse(Db::all('SELECT role, content FROM d3_chat_messages WHERE thread = ? ORDER BY id DESC LIMIT ' . self::HISTORY, [self::THREAD]));
        return array_map(fn($r) => ($r['role'] === 'user' ? 'Nutzer: ' : 'Coach: ') . mb_substr($r['content'], 0, 600), $rows);
    }

    /** Woche ab heute, Termintitel datensparsam */
    private static function weekForPrompt(): array
    {
        $out = [];
        $events = Calendar::between(today() . ' 00:00:00', now()->modify('+8 days')->format('Y-m-d 00:00:00'));
        for ($i = 0; $i < 8; $i++) {
            $d = now()->modify("+$i days")->format('Y-m-d');
            $list = [];
            foreach ($events as $e) {
                if (substr($e['start_at'], 0, 10) !== $d) continue;
                $list[] = array_filter([
                    'id' => $e['editable'] ? $e['id'] : null,
                    'title' => $e['category'] === 'termin' ? Decision::eventLabel($e['title']) : Calendar::CATEGORIES[$e['category']],
                    'from' => $e['all_day'] ? 'ganztägig' : substr($e['start_at'], 11, 5),
                    'to' => $e['all_day'] ? '' : substr($e['end_at'], 11, 5),
                    'category' => $e['category'],
                    'weekly' => $e['repeat_weekly'] ? true : null,
                    'editable' => $e['editable'],
                ], fn($v) => $v !== null && $v !== '');
            }
            $study = Aggregator::hasTable('d3_study_blocks') ? array_map(fn($b) => ['id' => $b['id'], 'time' => $b['time'], 'min' => $b['minutes'], 'title' => $b['title'], 'status' => $b['status']], StudyPlan::day($d)) : [];
            $out[] = ['day' => $d, 'weekday' => Calendar::WEEKDAYS[(int)(new DateTimeImmutable($d))->format('N')], 'events' => array_values(array_filter($list, fn($e) => ($e['category'] ?? '') !== 'lernen')), 'study' => $study,
                'football' => Calendar::footballContext($d)['phase'] ?? ''];
        }
        return $out;
    }

    private static function planForPrompt(string $day): ?array
    {
        $s = Decision::summary(Decision::get($day));
        if (!$s) return null;
        return ['kind' => $s['kind'], 'focus' => $s['focus'], 'intensity' => $s['intensity'], 'duration_min' => $s['duration_min'],
            'time_hint' => $s['time_hint'], 'exercises' => array_column($s['session'], 'name'), 'yoga' => $s['yoga']];
    }
}
