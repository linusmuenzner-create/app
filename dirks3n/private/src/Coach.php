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
            foreach ((array)($meta['batches'] ?? []) as $b) {
                $x = PlanOps::batch((string)$b);
                if ($x) $changes[] = $x;
            }
            foreach ((array)($meta['change_ids'] ?? []) as $cid) { // ältere Nachrichten
                $c = Db::one('SELECT * FROM d3_plan_changes WHERE id = ?', [(int)$cid]);
                if ($c) $changes[] = $c['batch'] ? PlanOps::batch((string)$c['batch']) : self::presentChange($c);
            }
            return ['id' => (int)$r['id'], 'role' => $r['role'], 'content' => $r['content'], 'at' => $r['created_at'],
                'events' => $meta['events'] ?? [], 'changes' => $changes, 'swap' => $meta['swap'] ?? null, 'errors' => $meta['errors'] ?? [],
                'workouts' => array_values(array_filter(array_map(fn($t) => Workouts::proposal((string)$t), (array)($meta['workouts'] ?? [])))),
                'avail_prefill' => $meta['avail_prefill'] ?? null];
        }, $rows));
    }

    public static function greeting(): string
    {
        $wd = (int)now()->format('N');
        return $wd === 7
            ? 'Es ist Sonntag. Lass uns die neue Woche planen: Welche Termine, Spiele und Trainings stehen an?'
            : 'Ich bin dein Coach und kenne Plan, Kalender, Lernstand und Erholung. Sag mir, was ansteht oder was du ändern willst, z. B. „Tausch die Kniebeuge“, „Verschieb Kraft auf morgen 18 Uhr“ oder „Heute noch 20 min Yoga dazu“.';
    }

    public static function reset(): void
    {
        Db::run('DELETE FROM d3_chat_messages WHERE thread = ?', [self::THREAD]);
    }

    // ------------------------------------------------------------------ Chat

    /** Ein Gespräch: Gemini liefert NUR strukturierte Befehle; PHP prüft, führt aus (Transaktion), prüft nach. */
    public static function send(string $text): array
    {
        $text = trim(mb_substr($text, 0, 1500));
        if ($text === '') throw new InvalidArgumentException('Bitte schreib etwas.');
        // Update 10: Lernzeiten für die Woche („Lernen: Mo 90, Di 17–18:30, Sa frei“) regelbasiert erkennen – ohne KI-Anfrage.
        // Der Coach trägt nichts selbst ein: das Formular im Lern-Check-in wird vorausgefüllt, du bestätigst dort.
        if ($pre = self::availPrefill($text)) {
            self::store('user', $text, null);
            self::store('assistant', $pre['reply'], ['avail_prefill' => $pre['prefill']]);
            return self::messages();
        }
        if (!Ai::available()) throw new InvalidArgumentException('Der Coach ist gerade nicht verfügbar: ' . Ai::unavailableReason() . '. Änderungen gehen auch direkt im Training-Tab und im Kalender.');
        self::store('user', $text, null);
        $payload = ['now' => now()->format('Y-m-d H:i') . ' (' . Calendar::WEEKDAYS[(int)now()->format('N')] . ')', 'context' => Body::filterForAi(CoachContext::build(true)), 'chat' => self::transcript()];
        $parts = [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]];
        $res = Ai::structured('coach', self::systemPrompt(), $parts, self::schema(), 6000);
        if (!$res['ok']) {
            Db::run('DELETE FROM d3_chat_messages WHERE thread = ? ORDER BY id DESC LIMIT 1', [self::THREAD]);
            throw new InvalidArgumentException(self::friendlyError((string)$res['error']));
        }
        $out = self::execute($res['data']);
        // Einmal nachbessern lassen, wenn ein Befehl ungültig war (statt „erledigt“ zu behaupten)
        if ($out['errors'] && !$out['done']) {
            $parts[] = ['type' => 'text', 'text' => 'Deine Befehle waren ungültig: ' . implode(' | ', $out['errors']) . ' Korrigiere sie (Feldnamen, Tag, Einheit-Nr., Übungsname genau wie im Plan) oder frage nach, wenn etwas unklar ist.'];
            $retry = Ai::structured('coach', self::systemPrompt(), $parts, self::schema(), 6000);
            if ($retry['ok']) {
                $out2 = self::execute($retry['data']);
                if ($out2['done'] || !$out2['errors']) $out = $out2;
            }
        }
        $reply = mb_substr(trim((string)($out['reply'] ?? '')), 0, 2000);
        if ($out['errors']) {
            $reply = ($out['done'] ? $reply . "\n\n" : '') . 'Das konnte ich nicht umsetzen: ' . implode(' ', $out['errors']) . ($out['done'] ? '' : ' Es wurde nichts geändert.');
        }
        foreach ($out['batches'] as $b) {
            $v = PlanOps::batch($b)['verify'] ?? null;
            if ($v && !$v['ok']) $reply .= "\n\nAchtung, Nachprüfung: " . implode('; ', array_column(array_filter($v['checks'], fn($c) => !$c['ok']), 'text')) . '.';
        }
        self::store('assistant', $reply !== '' ? $reply : 'Erledigt.', ['events' => $out['events'], 'batches' => $out['batches'], 'swap' => $out['swap'], 'errors' => $out['errors'], 'workouts' => $out['workouts']]);
        CoachContext::invalidate();
        return self::messages();
    }

    /** Lernzeit-Nachricht erkennen und für den Sonntags-Check-in aufbereiten (null = keine Lernzeit-Nachricht) */
    public static function availPrefill(string $text): ?array
    {
        if (!class_exists('TmsPlan') || !TmsPlan::available()) return null;
        if (!preg_match('/\blern(en|zeit|zeiten|woche|plan)?\b|zum lernen|für tms/iu', $text)) return null;
        $p = TmsPlan::parseAvail($text);
        if (count($p['avail']) < 1) return null;
        $wd = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        $lines = [];
        foreach ($p['avail'] as $d => $m) $lines[] = $wd[$d] . ' ' . ($m === 0 ? 'frei' : (isset($p['windows'][$d]) ? $p['windows'][$d][0] . '–' . $p['windows'][$d][1] . ' (' . $m . ' min)' : $m . ' min'));
        $week = WeekPlan::nextMonday();
        if ((int)now()->format('N') <= 5 && !preg_match('/nächste|kommende/iu', $text)) $week = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
        $missing = array_values(array_diff([1, 2, 3, 4, 5, 6, 7], array_keys($p['avail'])));
        $reply = 'Erkannte Lernzeiten für die Woche ab ' . (new DateTimeImmutable($week))->format('j.n.') . ': ' . implode(', ', $lines) . '.'
            . ($missing ? ' Nicht genannt (bleibt wie eingestellt): ' . implode(', ', array_map(fn($d) => $wd[$d], $missing)) . '.' : '')
            . ($p['unparsed'] ? ' Nicht verstanden: „' . implode('“, „', array_map(fn($x) => mb_substr($x, 0, 60), $p['unparsed'])) . '“.' : '')
            . ($p['windows'] ? ' Bei Uhrzeiten ist pro volle Stunde 10 min Pause abgezogen.' : '')
            . ' Ich trage noch nichts ein: Öffne den Lern-Check-in, prüfe die Werte und bestätige dort.';
        return ['reply' => $reply, 'prefill' => ['week' => $week, 'avail' => $p['avail'], 'windows' => $p['windows'], 'text' => mb_substr($text, 0, 500)]];
    }

    private static function friendlyError(string $e): string
    {
        if (preg_match('/429|quota|limit|RESOURCE_EXHAUSTED/i', $e)) return 'Das KI-Kontingent ist gerade aufgebraucht (kostenloser Gemini-Tarif). Versuch es in ein paar Minuten nochmal – Änderungen gehen auch direkt im Training-Tab.';
        if (preg_match('/503|overload|UNAVAILABLE|500|502|504/i', $e)) return 'Gemini ist gerade überlastet. Ich habe es mehrmals versucht – bitte gleich nochmal senden.';
        return 'Der Coach ist gerade nicht erreichbar (' . $e . ').';
    }

    private static function systemPrompt(): string
    {
        $ops = implode(', ', PlanOps::OPS);
        $types = implode('|', array_keys(Workouts::TYPES));
        return <<<TXT
Du bist der persönliche Coach in der App "dirks3n" (Deutsch, du-Form, kurz, sachlich, max. 4 Sätze, keine Emojis).
Du managst Training UND Lernen (TMSnat) anhand von context: Ziele, Geräte, Verletzungen, Vorlieben, Gesundheitstrends, Trainingshistorie, Lernstand, Woche (Termine, Einheiten "sessions" mit nr, Lernblöcke, freie Zeit "free" mit max_planned_min), recent_changes.
Antworte IMMER mit reply + actions. Änderungen NUR über actions – nie behaupten, etwas sei geändert, ohne passende action.
Plan-Befehle ($ops) – Einheiten pro Tag nummeriert (session: 1 = erste, 2 = zweite):
- swap_exercise: day, session, exercise (Name genau wie im Plan), new ("Name | 3 × 8–10" oder nur Name, englische Lyfta-Namen). Mag der Nutzer eine Übung nicht und nennt keinen Ersatz → stattdessen suggest_swap (day, session, exercise); die App zeigt 2–3 passende Alternativen.
- move_session: day, session, to_day, time (HH:MM, leer = App sucht freie Zeit).
- delete_session: day, session.
- set_intensity: day, session, intensity (leicht|mittel|hart), optional minutes.
- set_time: day, session, time.
- add_session: day, kind, focus, intensity, minutes, time, items (Liste "Name | Detail"), z. B. zweite Einheit wie Yoga/Mobilität oder lockerer Lauf – nur wenn Werte gut und Zeit frei ist; kurz begründen.
- set_plan: day, session, kind, focus, intensity, minutes, time, items (komplette Einheit neu). Kraft: "Squat | 4 × 6–8" (kein Gewicht), Lauf: "Einlaufen | 10 min | 6:15", "Intervalle | 6 × 2 min | 4:10", Boxen: "Sandsack | 6 × 3 min".
user_requested = true, wenn der Nutzer die Änderung ausdrücklich will (wird sofort übernommen, mit Rückgängig); false, wenn du sie von dir aus vorschlägst (Nutzer bestätigt).
Weitere Befehle: add_event (day, from, to, title, category, repeat_weekly), delete_event (event_id), rerate (workout_id, duration_min, rpe, aborted, excluded), remember (pref: like|dislike für exercise; injury|fact mit note) – merkt sich Vorlieben, Verletzungen, Geräte/Orte dauerhaft.
Trainings eintragen/korrigieren: Erzählt der Nutzer von einem Training, das nicht in context.training steht („Ich bin heute 45 Minuten gelaufen“) → log_workout (workout_type: $types; start "YYYY-MM-DD HH:MM" – Uhrzeit schätzen, wenn nur der Tag bekannt ist, und im reply sagen; duration_min; optional distance_km, pace "M:SS", avg_hr, rpe 1–10, note). Steht das Training schon drin und stimmt etwas nicht → edit_workout (workout_id aus context.training plus nur die geänderten Felder). Beides wird NICHT sofort gespeichert: der Nutzer sieht alt/neu und bestätigt. Schreib daher „Bitte bestätige unten“, nie „eingetragen“. Werte nicht erfinden; fehlt die Dauer, frag nach.
Regeln: Fußball hat Vorrang (kein schweres Beintraining am Tag vor dem Spiel, Erholung danach). Nicht jede freie Minute verplanen (max_planned_min beachten, Puffer lassen). Training nicht direkt vor wichtigen Lernblöcken, Lerntests oder Spielen. Lernzeit nicht streichen, sondern verschieben. Mehrere Einheiten am Tag sind ok, wenn Erholung gut und Zeit da ist. Keine Gewichte, keine Diagnosen. Nur Felder angeben, die zur Aktion gehören. Fehlt dir eine Angabe (z. B. welcher Tag), frag nach statt zu raten.
TXT;
    }

    /** Flache Vorlage (verschachtelt lehnt Gemini manchmal ab) */
    private static function schema(): array
    {
        $str = ['type' => 'string'];
        $int = ['type' => 'integer'];
        $bool = ['type' => 'boolean'];
        return [
            'type' => 'object',
            'properties' => [
                'reply' => $str,
                'actions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => array_merge(PlanOps::OPS, ['suggest_swap', 'add_event', 'delete_event', 'rerate', 'remember', 'log_workout', 'edit_workout'])],
                            'day' => $str, 'session' => $int, 'to_day' => $str, 'time' => $str, 'reason' => $str, 'user_requested' => $bool,
                            'kind' => ['type' => 'string', 'enum' => Decision::KINDS], 'focus' => $str,
                            'intensity' => ['type' => 'string', 'enum' => Decision::INTENSITIES], 'minutes' => $int,
                            'items' => ['type' => 'array', 'items' => $str], 'yoga_minutes' => $int,
                            'exercise' => $str, 'new' => $str,
                            'from' => $str, 'to' => $str, 'title' => $str, 'category' => ['type' => 'string', 'enum' => array_keys(Calendar::CATEGORIES)],
                            'repeat_weekly' => $bool, 'event_id' => $int,
                            'workout_id' => $int, 'duration_min' => $int, 'rpe' => $int, 'aborted' => $bool, 'excluded' => $bool,
                            'pref' => ['type' => 'string', 'enum' => ['like', 'dislike', 'injury', 'fact']], 'note' => $str,
                            'workout_type' => ['type' => 'string', 'enum' => array_keys(Workouts::TYPES)], 'start' => $str, 'distance_km' => ['type' => 'number'],
                            'pace' => $str, 'avg_hr' => $int, 'unit_id' => $int,
                        ],
                        'required' => ['type'],
                    ],
                ],
            ],
            'required' => ['reply', 'actions'],
        ];
    }

    /** Befehle ausführen: Plan-Befehle gesammelt in einer Transaktion (alles oder nichts), Rest einzeln */
    private static function execute(array $d): array
    {
        $out = ['reply' => (string)($d['reply'] ?? ''), 'events' => [], 'batches' => [], 'swap' => null, 'errors' => [], 'done' => false, 'workouts' => []];
        $planOps = ['user' => [], 'coach' => []];
        $reasons = [];
        self::$applying = true;
        try {
            foreach (array_slice((array)($d['actions'] ?? []), 0, 10) as $a) {
                $a = (array)$a;
                $type = (string)($a['type'] ?? '');
                try {
                    if (in_array($type, PlanOps::OPS, true)) {
                        $planOps[!empty($a['user_requested']) ? 'user' : 'coach'][] = $a + ['op' => $type];
                        if (!empty($a['reason'])) $reasons[] = (string)$a['reason'];
                    } elseif ($type === 'log_workout' || $type === 'edit_workout') {
                        if ($type === 'edit_workout' && (int)($a['workout_id'] ?? 0) <= 0) throw new InvalidArgumentException('Welches Training meinst du? Ich brauche die Trainings-Nr. aus der Liste.');
                        if ($type === 'log_workout') unset($a['workout_id']);
                        $out['workouts'][] = Workouts::propose($a)['token'];
                        $out['done'] = true;
                    } elseif ($type === 'suggest_swap') {
                        $out['swap'] = self::swapOffer($a);
                        $out['done'] = true;
                    } elseif ($type === 'remember') {
                        $pref = (string)($a['pref'] ?? 'fact');
                        if (in_array($pref, ['like', 'dislike'], true) && trim((string)($a['exercise'] ?? '')) !== '') Exercises::setPreference(trim((string)$a['exercise']), $pref === 'like' ? 1 : -1);
                        else CoachContext::remember($pref, (string)($a['note'] ?? $a['exercise'] ?? ''));
                        $out['events'][] = ['action' => 'remembered', 'title' => trim((string)($a['exercise'] ?? $a['note'] ?? '')), 'start_at' => '', 'category' => $pref];
                        $out['done'] = true;
                    } else {
                        $ev = self::otherAction($type, $a);
                        if ($ev) { $out['events'][] = $ev; $out['done'] = true; }
                    }
                } catch (InvalidArgumentException $e) {
                    $out['errors'][] = $e->getMessage();
                }
            }
            foreach ($planOps as $who => $ops) {
                if (!$ops) continue;
                try {
                    $b = PlanOps::run($ops, $who, implode('; ', array_unique($reasons)));
                    $out['batches'][] = $b['batch'];
                    $out['done'] = true;
                } catch (InvalidArgumentException $e) {
                    $out['errors'][] = $e->getMessage();
                }
            }
        } finally {
            self::$applying = false;
        }
        return $out;
    }

    /** Alternativen zu einer Übung anbieten (Auswahl per Knopf im Chat) */
    private static function swapOffer(array $a): array
    {
        $day = (string)($a['day'] ?? today());
        $nr = max(1, (int)($a['session'] ?? 1));
        $sessions = Plan::sessions($day);
        $s = $sessions[$nr - 1] ?? null;
        if (!$s) throw new InvalidArgumentException('Am ' . PlanOps::dayName($day) . " gibt es keine Einheit Nr. $nr.");
        $names = array_column($s['plan']['session'], 'name');
        $ex = trim((string)($a['exercise'] ?? ''));
        $match = null;
        foreach ($names as $n) if (mb_strtolower($n) === mb_strtolower($ex) || str_contains(mb_strtolower($n), mb_strtolower($ex))) $match = $n;
        if (!$match) throw new InvalidArgumentException("„{$ex}“ steht nicht im Plan vom " . PlanOps::dayName($day) . '.');
        $opts = Exercises::alternatives($match, $names, 3);
        if (!$opts) throw new InvalidArgumentException("Für „{$match}“ kenne ich keine passende Alternative – nenn mir eine Übung.");
        return ['day' => $day, 'session' => $nr, 'exercise' => $match, 'options' => $opts];
    }

    private static function otherAction(string $type, array $a): ?array
    {
        if ($type === 'add_event') {
            $e = Calendar::save(['day' => $a['day'] ?? '', 'from' => $a['from'] ?? '', 'to' => $a['to'] ?? '', 'title' => $a['title'] ?? '',
                'category' => $a['category'] ?? 'termin', 'repeat_weekly' => !empty($a['repeat_weekly'])], 'coach');
            return ['action' => 'added', 'title' => $e['title'], 'start_at' => $e['start_at'], 'category' => $e['category'], 'repeat' => $e['repeat_weekly']];
        }
        if ($type === 'delete_event' && (int)($a['event_id'] ?? 0) > 0) {
            $row = Db::one('SELECT title, start_at FROM d3_calendar_events WHERE id = ?', [(int)$a['event_id']]);
            Calendar::delete((int)$a['event_id']);
            return $row ? ['action' => 'deleted', 'title' => $row['title'], 'start_at' => $row['start_at']] : null;
        }
        if ($type === 'rerate' && (int)($a['workout_id'] ?? 0) > 0) {
            $corr = [];
            if ((int)($a['duration_min'] ?? 0) > 0) $corr['duration_min'] = (int)$a['duration_min'];
            if ((int)($a['rpe'] ?? 0) > 0) $corr['rpe'] = (int)$a['rpe'];
            if (array_key_exists('aborted', $a)) $corr['aborted'] = !empty($a['aborted']);
            if (array_key_exists('excluded', $a)) $corr['excluded'] = !empty($a['excluded']);
            $before = Db::value('SELECT score FROM d3_workout_ratings WHERE workout_id = ?', [(int)$a['workout_id']]);
            $r = Rating::rerate((int)$a['workout_id'], $corr, 'Im Chat: ' . (string)($a['reason'] ?? 'neu bewertet'));
            return ['action' => 'rerated', 'title' => 'Bewertung ' . ($before !== null ? $before . ' → ' : '') . ($r['score'] ?? '–'), 'start_at' => '', 'category' => 'rating', 'workout_id' => (int)$a['workout_id']];
        }
        return null;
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

    /** Coach plant nach einer Kalenderänderung neu (als Vorschlag, du bestätigst) */
    public static function proposeReplan(string $day, string $reason): ?string
    {
        if (self::$applying || $day < today()) return null;
        $old = Decision::get($day);
        [$new] = Decision::compute($day);
        if ($old && $old['kind'] === $new['kind'] && $old['intensity'] === $new['intensity'] && $old['focus'] === $new['focus']) {
            return null; // nichts Wesentliches geändert
        }
        try {
            $b = PlanOps::run([['op' => 'set_plan', 'day' => $day, 'session' => 1, 'plan' => $new, 'reason' => $reason]], 'coach', $reason . ' ' . $new['reasoning']);
            return $b['batch'] ?? null;
        } catch (InvalidArgumentException $e) {
            app_log('Neuplanung nach Kalenderänderung: ' . $e->getMessage());
            return null;
        }
    }

    public static function decide(int $id, bool $accept): array
    {
        return PlanOps::decide($id, $accept);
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

    /** Ältere Änderungen (vor Update 5) im neuen Format anzeigen */
    public static function presentChange(array $c): array
    {
        if (!empty($c['batch'])) return PlanOps::batch((string)$c['batch']);
        $old = $c['old_json'] ? json_decode((string)$c['old_json'], true) : null;
        $new = json_decode((string)$c['new_json'], true);
        return ['batch' => null, 'id' => (int)$c['id'], 'initiator' => $c['initiator'], 'status' => $c['status'], 'created_at' => $c['created_at'], 'day' => $c['day'],
            'verify' => null, 'can_undo' => false, 'items' => [['id' => (int)$c['id'], 'op' => 'set_plan', 'op_label' => 'Plan geändert', 'day' => $c['day'],
            'text' => PlanOps::line($old ? Plan::normalize($old) : null) . ' → ' . PlanOps::line($new ? Plan::normalize($new) : null), 'reason' => (string)$c['reason'], 'old' => $old, 'new' => $new]]];
    }

    public static function pendingChanges(): array
    {
        return PlanOps::pending();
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
            $study = []; // neuer Lernplan ab 14.12.2026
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
