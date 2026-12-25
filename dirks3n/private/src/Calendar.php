<?php
declare(strict_types=1);

/**
 * Kalender in der App: eigene Termine (Training, Spiele, sonstiges), wöchentliche Wiederholung,
 * importierte ICS-Termine und der Fußball-Rhythmus (Spieltag-Logik für die Trainingsplanung).
 */
final class Calendar
{
    public const CATEGORIES = [
        'football_match' => 'Fußballspiel',
        'football_training' => 'Fußballtraining',
        'sport' => 'Sport / Training',
        'termin' => 'Termin',
        'other' => 'Sonstiges',
        'lernen' => 'Lernen',
        'yoga' => 'Yoga / Mobility',
        'arbeit' => 'Arbeit / Schicht',
    ];

    /** Ebenen (ein-/ausblendbar) – Farben im Design (--c-…) */
    public const LAYERS = ['termin' => 'Termine', 'training' => 'Training', 'yoga' => 'Yoga', 'lernen' => 'Lernen', 'arbeit' => 'Arbeit', 'football' => 'Fußball', 'extern' => 'Extern'];
    public const REPEATS = ['' => 'Nie', 'daily' => 'Täglich', 'weekly' => 'Wöchentlich', 'biweekly' => 'Alle 2 Wochen', 'monthly' => 'Monatlich', 'yearly' => 'Jährlich'];

    public static function layerOf(array $e): string
    {
        if ($e['origin'] === 'ics' && !in_array($e['category'], ['football_match', 'football_training'], true)) return 'extern';
        return match ($e['category']) {
            'football_match', 'football_training' => 'football',
            'sport' => 'training', 'yoga' => 'yoga', 'lernen' => 'lernen', 'arbeit' => 'arbeit',
            default => 'termin',
        };
    }

    public const SEASONS = ['saison' => 'Saison läuft', 'winterpause' => 'Winterpause', 'sommerpause' => 'Sommerpause', 'keine' => 'Spiele gerade nicht'];
    public const WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];

    /** Kategorie aus dem Titel erraten (für importierte Termine) */
    public static function autoCategory(string $title): string
    {
        $t = mb_strtolower($title);
        $football = preg_match('/fu(ß|ss)ball|kick|mannschaft|team|verein|sv |fc |tsv|vfb|vfl|sg /u', $t) === 1;
        if (preg_match('/spiel|match|turnier|pokal|testspiel|punktspiel|derby|liga|vs\.?|gegen /u', $t) && ($football || preg_match('/spiel|match/u', $t))) {
            return 'football_match';
        }
        if ($football && str_contains($t, 'training')) {
            return 'football_training';
        }
        if (preg_match('/training|gym|fitness|lauf|run|boxen|yoga|sport|workout/u', $t)) {
            return 'sport';
        }
        return 'termin';
    }

    // ------------------------------------------------------------------ Lesen

    /**
     * Alle Termine, die den Zeitraum berühren – inkl. wöchentlicher Wiederholungen.
     * @return array<int, array> sortiert nach Beginn
     */
    public static function between(string $from, string $to): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM d3_calendar_events WHERE repeat_weekly = 0 AND start_at < ? AND end_at > ?', [$to, $from]) as $e) {
            $out[] = self::present($e);
        }
        $fromD = new DateTimeImmutable($from);
        $toD = new DateTimeImmutable($to);
        foreach (Db::all('SELECT * FROM d3_calendar_events WHERE repeat_weekly = 1 AND start_at < ? AND (repeat_until IS NULL OR repeat_until >= ?)', [$to, substr($from, 0, 10)]) as $e) {
            $start = new DateTimeImmutable($e['start_at']);
            $len = strtotime($e['end_at']) - strtotime($e['start_at']);
            $rule = (string)($e['repeat_rule'] ?? '') ?: 'weekly';
            $exceptions = (array)json_decode((string)Settings::get('cal_skip_' . $e['id'], '[]'), true);
            // erste mögliche Wiederholung kurz vor dem Zeitraum (schnell springen statt alle durchzählen)
            $occ = $start;
            $gapDays = max(0, (int)floor(($fromD->getTimestamp() - $start->getTimestamp()) / 86400));
            if ($gapDays > 2) {
                $occ = match ($rule) {
                    'daily' => $start->modify('+' . ($gapDays - 1) . ' days'),
                    'weekly' => $start->modify('+' . max(0, intdiv($gapDays, 7) - 1) . ' weeks'),
                    'biweekly' => $start->modify('+' . (max(0, intdiv($gapDays, 14) - 1) * 2) . ' weeks'),
                    'monthly' => $start->modify('+' . max(0, intdiv($gapDays, 31) - 1) . ' months'),
                    'yearly' => $start->modify('+' . max(0, intdiv($gapDays, 366) - 1) . ' years'),
                    default => $start,
                };
            }
            // Update 12: an bestimmten Wochentagen (wd:135 = Mo, Mi, Fr) – Tag für Tag prüfen
            $wdSet = str_starts_with($rule, 'wd:') ? array_map('intval', str_split(substr($rule, 3))) : null;
            if ($wdSet) {
                $occ = $start->modify('+' . max(0, $gapDays - 1) . ' days');
                $rule = 'daily';
            }
            $step = ['daily' => '+1 day', 'weekly' => '+1 week', 'biweekly' => '+2 weeks', 'monthly' => '+1 month', 'yearly' => '+1 year'][$rule] ?? '+1 week';
            for ($i = 0; $i < 400 && $occ < $toD; $i++, $occ = $occ->modify($step)) {
                if ($e['repeat_until'] && $occ->format('Y-m-d') > $e['repeat_until']) break;
                $end = $occ->modify("+$len seconds");
                if ($end <= $fromD) continue;
                if (in_array($occ->format('Y-m-d'), $exceptions, true)) continue;
                if ($wdSet && !in_array((int)$occ->format('N'), $wdSet, true)) continue;
                $row = $e;
                $row['start_at'] = $occ->format('Y-m-d H:i:s');
                $row['end_at'] = $end->format('Y-m-d H:i:s');
                $out[] = self::present($row) + ['series_start' => $e['start_at']];
            }
        }
        usort($out, fn($a, $b) => [$b['all_day'], $a['start_at']] <=> [$a['all_day'], $b['start_at']]);
        return $out;
    }

    public static function eventsForDay(string $day): array
    {
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        return self::between("$day 00:00:00", "$next 00:00:00");
    }

    private static function present(array $e): array
    {
        $cat = $e['origin'] === 'ics' && ($e['category'] ?? 'termin') === 'termin' ? self::autoCategory((string)$e['title']) : (string)($e['category'] ?? 'termin');
        return [
            'id' => (int)$e['id'], 'origin' => $e['origin'], 'uid' => $e['uid'], 'title' => $e['title'], 'location' => $e['location'],
            'start_at' => $e['start_at'], 'end_at' => $e['end_at'], 'all_day' => (int)$e['all_day'],
            'category' => isset(self::CATEGORIES[$cat]) ? $cat : 'termin', 'notes' => (string)($e['notes'] ?? ''),
            'repeat_weekly' => (int)($e['repeat_weekly'] ?? 0), 'repeat_until' => $e['repeat_until'] ?? null,
            'repeat_rule' => (int)($e['repeat_weekly'] ?? 0) ? ((string)($e['repeat_rule'] ?? '') ?: 'weekly') : '',
            'reminder_min' => isset($e['reminder_min']) && $e['reminder_min'] !== null ? (int)$e['reminder_min'] : null,
            'travel_min' => (int)($e['travel_min'] ?? 0),
            'editable' => !in_array($e['origin'], ['ics', 'study', 'plan', 'duty'], true),
            'duty' => $e['origin'] === 'duty' && str_starts_with((string)$e['title'], 'Pflicht'),
            'movable' => $e['origin'] !== 'ics',
            'fixed' => (int)($e['fixed'] ?? 0),
            'done' => in_array(substr((string)$e['start_at'], 0, 10), (array)json_decode((string)($e['done_days'] ?? '[]'), true), true),
            'priority_group' => Priority::groupOf($e + ['category' => $cat]),
        ];
    }

    // ------------------------------------------------------------------ Schreiben

    /** Termin anlegen oder ändern (nur eigene / vom Coach) */
    public static function save(array $in, string $origin = 'app'): array
    {
        $id = (int)($in['id'] ?? 0);
        $day = (string)($in['day'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new InvalidArgumentException('Datum fehlt');
        $allDay = !empty($in['all_day']);
        $from = $allDay ? '00:00' : (string)($in['from'] ?? '');
        $to = $allDay ? '23:59' : (string)($in['to'] ?? '');
        if (!preg_match('/^\d{2}:\d{2}$/', $from)) throw new InvalidArgumentException('Beginn fehlt (HH:MM)');
        if (!preg_match('/^\d{2}:\d{2}$/', $to)) {
            $to = (new DateTimeImmutable("$day $from"))->modify('+90 minutes')->format('H:i');
        }
        $start = new DateTimeImmutable("$day $from:00");
        $end = new DateTimeImmutable("$day $to:00");
        if ($end <= $start) $end = $end->modify('+1 day');
        $cat = isset(self::CATEGORIES[$in['category'] ?? '']) ? $in['category'] : 'termin';
        $title = trim(mb_substr((string)($in['title'] ?? ''), 0, 200)) ?: self::CATEGORIES[$cat];
        // Wiederholung: neue Regel (repeat_rule) oder alte Angabe repeat_weekly
        $rule = (string)($in['repeat_rule'] ?? (!empty($in['repeat_weekly']) ? 'weekly' : ''));
        if (preg_match('/^wd:([1-7]{1,7})$/', $rule, $wm)) {
            $ds = array_unique(str_split($wm[1])); sort($ds);
            $rule = count($ds) === 7 ? 'daily' : 'wd:' . implode('', $ds);
        } elseif (!isset(self::REPEATS[$rule])) $rule = '';
        $repeat = $rule !== '' ? 1 : 0;
        $until = $repeat && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['repeat_until'] ?? '')) ? $in['repeat_until'] : null;
        $rem = isset($in['reminder_min']) && $in['reminder_min'] !== '' && $in['reminder_min'] !== null ? max(0, min(10080, (int)$in['reminder_min'])) : null;
        $travel = max(0, min(240, (int)($in['travel_min'] ?? 0)));
        $fixed = array_key_exists('fixed', $in) ? (!empty($in['fixed']) && $in['fixed'] !== '0' ? 1 : 0) : ($cat === 'arbeit' ? 1 : 0);
        // Endet-Datum (mehrtägige Termine)
        if (!empty($in['end_day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['end_day']) && $in['end_day'] > $day) {
            $end = new DateTimeImmutable($in['end_day'] . ' ' . $to . ':00');
        }
        $vals = [$title, mb_substr(trim((string)($in['location'] ?? '')), 0, 200), $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
            $allDay ? 1 : 0, $cat, mb_substr(trim((string)($in['notes'] ?? '')), 0, 500), $repeat, $rule, $until, $rem, $travel];
        if ($id > 0) {
            $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
            if (!$row || in_array($row['origin'], ['ics', 'plan', 'study', 'duty'], true)) throw new InvalidArgumentException('Dieser Termin wird automatisch verwaltet (Import, Training oder Lernplan) und lässt sich hier nicht bearbeiten.');
            Db::run('UPDATE d3_calendar_events SET title=?, location=?, start_at=?, end_at=?, all_day=?, category=?, notes=?, repeat_weekly=?, repeat_rule=?, repeat_until=?, reminder_min=?, travel_min=? WHERE id = ?', array_merge($vals, [$id]));
            if (Migrate::hasColumn('d3_calendar_events', 'fixed')) Db::run('UPDATE d3_calendar_events SET fixed = ? WHERE id = ?', [$fixed, $id]);
            Settings::set('cal_reminded', array_values(array_filter((array)Settings::get('cal_reminded', []), fn($k) => !str_starts_with((string)$k, $id . '|'))));
        } else {
            Db::run('INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes, repeat_weekly, repeat_rule, repeat_until, reminder_min, travel_min)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge([$origin === 'coach' ? 'coach' : 'app', (string)($in['uid'] ?? bin2hex(random_bytes(8)))], $vals));
            $id = (int)Db::pdo()->lastInsertId();
            if (Migrate::hasColumn('d3_calendar_events', 'fixed')) Db::run('UPDATE d3_calendar_events SET fixed = ? WHERE id = ?', [$fixed, $id]);
        }
        self::afterChange($start->format('Y-m-d'), $cat);
        return self::present(Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]));
    }

    /** Update 12: eigenen Termin (oder einen Tag einer Serie) als erledigt markieren / zurücknehmen */
    public static function setDone(int $id, string $day, bool $done): array
    {
        if (!Migrate::hasColumn('d3_calendar_events', 'done_days')) throw new RuntimeException('Bitte die App einmal neu laden (Datenbank-Update fehlt).');
        $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
        if (!$row || in_array($row['origin'], ['ics', 'study', 'plan', 'duty'], true)) throw new InvalidArgumentException('Nur eigene Termine lassen sich hier abhaken. Lernblöcke hakst du im Lern-Tab ab, Trainings über die Uhr oder „Training erledigt“.');
        $days = (array)json_decode((string)($row['done_days'] ?? '[]'), true);
        $days = array_values(array_filter($days, fn($d) => $d !== $day));
        if ($done) $days[] = $day;
        sort($days);
        Db::run('UPDATE d3_calendar_events SET done_days = ? WHERE id = ?', [$days ? json_encode(array_slice($days, -400)) : null, $id]);
        return ['id' => $id, 'day' => $day, 'done' => $done];
    }

    /** Löschen; bei Serien optional nur ein Termin ($onlyDay) */
    public static function delete(int $id, ?string $onlyDay = null): void
    {
        $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
        if (!$row || $row['origin'] === 'ics') throw new InvalidArgumentException('Termin nicht gefunden oder importiert');
        if ($row['origin'] === 'duty') throw new InvalidArgumentException('Einheiten aus dem Vereinsplan lassen sich nicht löschen. Verschieben geht, oder unter Training → Verein „bewusst auslassen“.');
        if ($onlyDay && (int)$row['repeat_weekly'] === 1) {
            $skip = (array)json_decode((string)Settings::get('cal_skip_' . $id, '[]'), true);
            $skip[] = $onlyDay;
            Settings::set('cal_skip_' . $id, json_encode(array_values(array_unique($skip))));
        } else {
            Db::run('DELETE FROM d3_calendar_events WHERE id = ?', [$id]);
            Db::run('DELETE FROM d3_settings WHERE k = ?', ['cal_skip_' . $id]);
            Settings::flush();
        }
        self::afterChange($onlyDay ?: substr($row['start_at'], 0, 10), (string)$row['category']);
    }

    /**
     * Ein Fußballtermin heute oder morgen ändert die Belastungsplanung:
     * Der Coach schlägt dann einen angepassten Plan vor (du bestätigst).
     */
    private static function afterChange(string $day, string $category): void
    {
        if (class_exists('CoachContext')) CoachContext::invalidate();
        if ($category !== 'lernen' && $day >= today()) TmsPlan::markDirty('Kalender geändert');
        // Update 10: Regelwerk ordnet den Tag sofort neu (nichts überschneidet sich, Grund steht im Protokoll)
        if ($day >= today() && class_exists('Scheduler')) Scheduler::resolveDay($day, 'Kalender geändert');
        if (Plan::available() && $day >= today()) {
            try { Plan::syncCalendar($day); } catch (Throwable $e) { app_log('Kalender-Abgleich Training: ' . $e->getMessage()); }
        }
        if (!in_array($category, ['football_match', 'football_training', 'sport'], true)) return;
        foreach ([today(), now()->modify('+1 day')->format('Y-m-d')] as $d) {
            // Spiel morgen betrifft auch heute (MD-1)
            if ($d === $day || ($category === 'football_match' && $day === (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d'))) {
                if (Decision::get($d)) {
                    try {
                        Coach::proposeReplan($d, 'Dein Kalender hat sich geändert (' . self::CATEGORIES[$category] . ').');
                    } catch (Throwable $e) {
                        app_log('Neuplanung nach Kalenderänderung: ' . $e->getMessage());
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------ Ansichten Tag/Woche/Monat/Jahr/Liste

    /**
     * Alle Einträge im Zeitraum (Termine, Training, Lernen, Yoga, Fußball, Import) mit Ebene und Konflikten.
     * Konflikt = zwei Einträge mit Uhrzeit überschneiden sich (Wegzeit vorher zählt mit).
     */
    public static function range(string $fromDay, string $toDay): array
    {
        $to = (new DateTimeImmutable($toDay))->modify('+1 day')->format('Y-m-d 00:00:00');
        $events = self::between("$fromDay 00:00:00", $to);
        foreach ($events as $i => &$e) {
            $e['layer'] = self::layerOf($e);
            $e['key'] = $e['id'] . '@' . $e['start_at'];
            $e['conflicts'] = [];
        }
        unset($e);
        // Überschneidungen (nur Einträge mit Uhrzeit)
        $timed = array_keys(array_filter($events, fn($e) => !$e['all_day']));
        $n = count($timed);
        for ($a = 0; $a < $n; $a++) {
            $x = $events[$timed[$a]];
            $xs = strtotime($x['start_at']) - $x['travel_min'] * 60;
            $xe = strtotime($x['end_at']);
            for ($b = $a + 1; $b < $n; $b++) {
                $y = $events[$timed[$b]];
                $ys = strtotime($y['start_at']) - $y['travel_min'] * 60;
                if ($ys >= $xe) continue;
                if (strtotime($y['end_at']) <= $xs) continue;
                if ($x['layer'] === 'extern' && $y['layer'] === 'extern') continue; // zwei importierte Termine: nicht unser Problem
                $events[$timed[$a]]['conflicts'][] = $y['title'];
                $events[$timed[$b]]['conflicts'][] = $x['title'];
            }
        }
        // Update 10: pro Block sichtbar, warum er da ist (und was das Regelwerk zuletzt geändert hat)
        if (class_exists('Scheduler')) {
            $last = Scheduler::lastByUid(array_column($events, 'uid'));
            foreach ($events as &$e) $e['why'] = Scheduler::explain($e, $last[$e['uid']] ?? []);
            unset($e);
        }
        // Update 12: Lernblöcke – erledigt (durchgestrichen) und von dir verschoben (fest)
        $tmsIds = [];
        foreach ($events as $e) if ($e['origin'] === 'study' && preg_match('/^tms-(\d+)$/', (string)$e['uid'], $m)) $tmsIds[] = (int)$m[1];
        if ($tmsIds && Aggregator::hasTable('d3_tms_sessions')) {
            $st = [];
            foreach (Db::all('SELECT id, status, fix FROM d3_tms_sessions WHERE id IN (' . implode(',', array_unique($tmsIds)) . ')') as $r) $st[(int)$r['id']] = $r;
            foreach ($events as &$e) {
                if ($e['origin'] === 'study' && preg_match('/^tms-(\d+)$/', (string)$e['uid'], $m) && isset($st[(int)$m[1]])) {
                    $e['done'] = $st[(int)$m[1]]['status'] === 'erledigt';
                    $e['pinned'] = (int)$st[(int)$m[1]]['fix'] === 1; // nur Anzeige (Nadel); 'fixed' bleibt für den Planer unverändert
                }
            }
            unset($e);
        }
        $days = [];
        for ($d = new DateTimeImmutable($fromDay); $d->format('Y-m-d') <= $toDay; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $fb = self::footballContext($k)['phase'] ?? '';
            if ($fb !== '') $days[$k] = ['football' => $fb];
        }
        $span = (int)(new DateTimeImmutable($toDay))->diff(new DateTimeImmutable($fromDay))->days;
        return ['from' => $fromDay, 'to' => $toDay, 'events' => array_values($events), 'days' => $days,
            'layers' => self::LAYERS, 'categories' => self::CATEGORIES, 'repeats' => self::REPEATS,
            'habits' => $span <= 13 ? self::habitWeek($fromDay, $toDay) : null,
            'learn' => $span <= 13 ? self::learnPensum($fromDay) : null];
    }

    /** Gewohnheiten im Zeitraum (höchstens 2 Wochen): je Gewohnheit, an welchen Tagen fällig und erledigt */
    public static function habitWeek(string $from, string $to): array
    {
        if (!Habits::available()) return [];
        $habits = Habits::all();
        if (!$habits) return [];
        $logs = Db::all('SELECT habit_id, day, done FROM d3_habit_logs WHERE day BETWEEN ? AND ?', [$from, $to]);
        $done = [];
        foreach ($logs as $l) if ((int)$l['done']) $done[(int)$l['habit_id']][$l['day']] = true;
        $out = [];
        foreach ($habits as $h) {
            $row = ['id' => (int)$h['id'], 'name' => $h['name'], 'color' => $h['color'] ?? null, 'icon' => $h['icon'] ?? null, 'days' => []];
            for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
                $k = $d->format('Y-m-d');
                $isDone = !empty($done[(int)$h['id']][$k]);
                $row['days'][$k] = $isDone ? 'done' : (Habits::isDue($h, $k) ? 'due' : '');
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Lernpensum der Woche (aus dem Sonntag) und was davon im Kalender steht – für die Live-Prüfung */
    public static function learnPensum(string $fromDay): ?array
    {
        if (!Aggregator::hasTable('d3_tms_sessions')) return null;
        $mon = (new DateTimeImmutable($fromDay))->modify('monday this week');
        $sun = $mon->modify('+6 days')->format('Y-m-d');
        $planned = (int)Db::value("SELECT COALESCE(SUM(minutes), 0) FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND kind <> 'pause' AND status IN ('geplant', 'erledigt')", [$mon->format('Y-m-d'), $sun]);
        $done = (int)Db::value("SELECT COALESCE(SUM(COALESCE(NULLIF(used_min, 0), minutes)), 0) FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND kind <> 'pause' AND status = 'erledigt'", [$mon->format('Y-m-d'), $sun]);
        $target = null;
        if (Aggregator::hasTable('d3_nw_weeks')) {
            $w = Db::one('SELECT * FROM d3_nw_weeks WHERE monday = ?', [$mon->format('Y-m-d')]);
            if ($w) $target = (int)$w['minutes_total']; // Wochenpensum vom Sonntag (Minuten)
        }
        return ['monday' => $mon->format('Y-m-d'), 'planned' => $planned, 'done' => $done, 'target' => $target];
    }

    /**
     * Eintrag verschieben oder Länge ändern (Ziehen im Kalender).
     * Training → Planänderung mit Rückgängig, Lernblock → Lernplan, Serie → nur dieser oder alle.
     */
    public static function move(int $id, string $occStart, string $newStart, string $newEnd, string $scope = 'one'): array
    {
        $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
        if (!$row) throw new InvalidArgumentException('Termin nicht gefunden');
        if ($row['origin'] === 'ics') throw new InvalidArgumentException('Importierte Termine bitte im Ursprungskalender ändern');
        $ns = new DateTimeImmutable($newStart);
        $ne = new DateTimeImmutable($newEnd);
        if ($ne <= $ns) $ne = $ns->modify('+15 minutes');
        $day = $ns->format('Y-m-d');
        if ($day < today()) throw new InvalidArgumentException('In die Vergangenheit lässt sich nichts verschieben.');

        if ($row['origin'] === 'study' && preg_match('/^tms-(\d+)$/', (string)$row['uid'], $m)) {
            return ['kind' => 'study', 'change' => TmsPlan::move((int)$m[1], $day, $ns->format('H:i'))];
        }
        if ($row['origin'] === 'plan') {
            if (!preg_match('/^plan-(\d{4}-\d{2}-\d{2})-(\d+)$/', (string)$row['uid'], $m)) throw new InvalidArgumentException('Trainingseinheit nicht erkannt');
            $nr = 0;
            foreach (Plan::sessions($m[1]) as $sx) if ((int)$sx['slot'] === (int)$m[2]) $nr = (int)$sx['nr'];
            if (!$nr) throw new InvalidArgumentException('Trainingseinheit nicht gefunden');
            $ops = $day === $m[1]
                ? [['type' => 'set_time', 'day' => $m[1], 'session' => $nr, 'time' => $ns->format('H:i')]]
                : [['type' => 'move_session', 'day' => $m[1], 'session' => $nr, 'to_day' => $day, 'time' => $ns->format('H:i')]];
            $res = PlanOps::run($ops, 'user', 'Im Kalender verschoben');
            return ['kind' => 'plan', 'change' => $res];
        }
        if ($row['origin'] === 'duty') {
            if (!preg_match('/^duty-(\d+)$/', (string)$row['uid'], $m)) throw new InvalidArgumentException('Vereinsplan-Einheit nicht erkannt');
            return ['kind' => 'duty', 'change' => ClubPlan::move((int)$m[1], $day, 'user', 'Im Kalender verschoben', $ns->format('H:i'))];
        }
        if ((int)$row['repeat_weekly'] === 1 && $scope === 'one') {
            // nur dieser Termin: Ausnahme in der Serie + Einzeltermin
            $occDay = substr($occStart, 0, 10);
            $skip = (array)json_decode((string)Settings::get('cal_skip_' . $id, '[]'), true);
            $skip[] = $occDay;
            Settings::set('cal_skip_' . $id, json_encode(array_values(array_unique($skip))));
            Db::run('INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes, repeat_weekly, repeat_rule, reminder_min, travel_min)
                     VALUES (?,?,?,?,?,?,0,?,?,0,\'\',?,?)', [$row['origin'], bin2hex(random_bytes(8)), $row['title'], $row['location'], $ns->format('Y-m-d H:i:s'), $ne->format('Y-m-d H:i:s'),
                $row['category'], $row['notes'], $row['reminder_min'] ?? null, (int)($row['travel_min'] ?? 0)]);
        } elseif ((int)$row['repeat_weekly'] === 1) {
            // ganze Serie um dieselbe Zeitspanne verschieben
            $delta = $ns->getTimestamp() - strtotime($occStart);
            $len = $ne->getTimestamp() - $ns->getTimestamp();
            $s0 = (new DateTimeImmutable($row['start_at']))->modify(($delta >= 0 ? '+' : '') . $delta . ' seconds');
            Db::run('UPDATE d3_calendar_events SET start_at = ?, end_at = ? WHERE id = ?', [$s0->format('Y-m-d H:i:s'), $s0->modify("+$len seconds")->format('Y-m-d H:i:s'), $id]);
        } else {
            Db::run('UPDATE d3_calendar_events SET start_at = ?, end_at = ?, all_day = 0 WHERE id = ?', [$ns->format('Y-m-d H:i:s'), $ne->format('Y-m-d H:i:s'), $id]);
        }
        self::afterChange(substr($occStart, 0, 10), (string)$row['category']);
        if ($day !== substr($occStart, 0, 10)) self::afterChange($day, (string)$row['category']);
        return ['kind' => 'event'];
    }

    /** Erinnerungen, die jetzt fällig sind (Cron alle 5 Minuten) – jede nur einmal */
    public static function sendReminders(): int
    {
        if (!Migrate::hasColumn('d3_calendar_events', 'reminder_min')) return 0;
        $sent = (array)Settings::get('cal_reminded', []);
        $now = time();
        $n = 0;
        foreach (self::between(now()->format('Y-m-d H:i:s'), now()->modify('+2 days')->format('Y-m-d H:i:s')) as $e) {
            if ($e['reminder_min'] === null || $e['all_day']) continue;
            $at = strtotime($e['start_at']) - ($e['reminder_min'] + $e['travel_min']) * 60;
            $key = $e['id'] . '|' . $e['start_at'];
            if ($at > $now || $at < $now - 3600 || in_array($key, $sent, true)) continue;
            $when = $e['reminder_min'] === 0 ? 'jetzt' : 'um ' . substr($e['start_at'], 11, 5) . ' Uhr';
            $body = $e['title'] . ' ' . $when . ($e['travel_min'] ? ' – ' . $e['travel_min'] . ' min Weg einplanen' : '') . ($e['location'] !== '' ? ' · ' . $e['location'] : '');
            Notify::add('reminder', 'Termin: ' . $e['title'], $body, '#/kalender', true);
            $sent[] = $key;
            $n++;
        }
        Settings::set('cal_reminded', array_slice($sent, -200));
        return $n;
    }

    // ------------------------------------------------------------------ Fußball

    /** Fußball-Rhythmus (wird auf der Startseite einmal abgefragt) */
    public static function football(): ?array
    {
        $f = Settings::get('football');
        return is_array($f) ? $f : null;
    }

    public static function needsFootballSetup(): bool
    {
        return self::football() === null && !Settings::get('football_skipped', false) && (string)Settings::get('football_later', '') <= now()->format('Y-m-d');
    }

    /**
     * Antworten speichern und als wöchentliche Termine anlegen:
     * plays (bool), position, season, trainings [{weekday, from, to}], match {weekday, from}
     */
    public static function saveFootball(array $in): array
    {
        $plays = !empty($in['plays']);
        $season = isset(self::SEASONS[$in['season'] ?? '']) ? $in['season'] : 'saison';
        $trainings = [];
        foreach (array_slice((array)($in['trainings'] ?? []), 0, 5) as $t) {
            $wd = (int)($t['weekday'] ?? 0);
            if ($wd >= 1 && $wd <= 7 && preg_match('/^\d{2}:\d{2}$/', (string)($t['from'] ?? ''))) {
                $trainings[] = ['weekday' => $wd, 'from' => $t['from'], 'to' => preg_match('/^\d{2}:\d{2}$/', (string)($t['to'] ?? '')) ? $t['to'] : null];
            }
        }
        $m = (array)($in['match'] ?? []);
        $match = ((int)($m['weekday'] ?? 0) >= 1 && (int)$m['weekday'] <= 7 && preg_match('/^\d{2}:\d{2}$/', (string)($m['from'] ?? '')))
            ? ['weekday' => (int)$m['weekday'], 'from' => $m['from']] : null;
        $f = [
            'plays' => $plays,
            'position' => mb_substr(trim((string)($in['position'] ?? '')), 0, 40),
            'season' => $season,
            'trainings' => $trainings,
            'match' => $match,
            'season_end' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['season_end'] ?? '')) ? $in['season_end'] : null,
            'updated' => today(),
        ];
        Settings::set('football', $f);

        // Wiederkehrende Termine neu anlegen (alte Fußball-Serien entfernen)
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'app' AND uid LIKE 'football-%'");
        if ($plays && $season === 'saison') {
            $base = new DateTimeImmutable('monday this week');
            foreach ($trainings as $i => $t) {
                $day = $base->modify('+' . ($t['weekday'] - 1) . ' days')->format('Y-m-d');
                self::insertSeries("football-training-$i", 'Fußballtraining', 'football_training', $day, $t['from'], $t['to'] ?: null, 90, $f['season_end']);
            }
            if ($match) {
                $day = $base->modify('+' . ($match['weekday'] - 1) . ' days')->format('Y-m-d');
                self::insertSeries('football-match', 'Fußballspiel', 'football_match', $day, $match['from'], null, 120, $f['season_end']);
            }
        }
        return $f;
    }

    private static function insertSeries(string $uid, string $title, string $cat, string $day, string $from, ?string $to, int $defaultMin, ?string $until): void
    {
        $start = new DateTimeImmutable("$day $from:00");
        $end = $to ? new DateTimeImmutable("$day $to:00") : $start->modify("+$defaultMin minutes");
        if ($end <= $start) $end = $start->modify("+$defaultMin minutes");
        Db::run('INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes, repeat_weekly, repeat_until)
                 VALUES (\'app\', ?, ?, \'\', ?, ?, 0, ?, \'\', 1, ?)', [$uid, $title, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $cat, $until]);
    }

    /**
     * Spieltag-Logik für einen Tag:
     * MD = Spieltag, MD-1 = Tag davor (keine schweren Beine), MD+1 = Tag danach (Erholung), MD-2 = zwei Tage davor.
     */
    public static function footballContext(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $events = self::between($d->modify('-3 days')->format('Y-m-d 00:00:00'), $d->modify('+4 days')->format('Y-m-d 00:00:00'));
        $matchDays = [];
        $trainingToday = [];
        $trainingTomorrow = false;
        $tomorrow = $d->modify('+1 day')->format('Y-m-d');
        foreach ($events as $e) {
            $ed = substr($e['start_at'], 0, 10);
            if ($e['category'] === 'football_match') {
                $matchDays[] = (int)round(((new DateTimeImmutable($ed))->getTimestamp() - $d->getTimestamp()) / 86400);
            }
            if ($e['category'] === 'football_training') {
                if ($ed === $day) $trainingToday[] = substr($e['start_at'], 11, 5) . '–' . substr($e['end_at'], 11, 5);
                if ($ed === $tomorrow) $trainingTomorrow = true;
            }
        }
        $next = null;
        $prev = null;
        foreach ($matchDays as $m) {
            if ($m >= 0 && ($next === null || $m < $next)) $next = $m;
            if ($m < 0 && ($prev === null || $m > $prev)) $prev = $m;
        }
        $phase = '';
        if ($next === 0) $phase = 'MD';
        elseif ($prev === -1) $phase = 'MD+1';
        elseif ($next === 1) $phase = 'MD-1';
        elseif ($next === 2) $phase = 'MD-2';
        elseif ($prev === -2) $phase = 'MD+2';
        $f = self::football();
        return array_filter([
            'plays' => $f['plays'] ?? null,
            'season' => isset($f['season']) ? self::SEASONS[$f['season']] : null,
            'position' => $f['position'] ?? null,
            'phase' => $phase,
            'days_to_match' => $next,
            'days_since_match' => $prev !== null ? -$prev : null,
            'training_today' => $trainingToday,
            'training_tomorrow' => $trainingTomorrow ?: null,
        ], fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    // ------------------------------------------------------------------ Wochenansicht

    public static function week(string $monday): array
    {
        $m = new DateTimeImmutable($monday);
        $sun = $m->modify('+7 days');
        $events = self::between($m->format('Y-m-d 00:00:00'), $sun->format('Y-m-d 00:00:00'));
        $decisions = [];
        foreach (Db::all('SELECT day, train, kind, focus, intensity, duration_min, time_hint, engine FROM d3_decisions WHERE day >= ? AND day < ?', [$m->format('Y-m-d'), $sun->format('Y-m-d')]) as $r) {
            $decisions[$r['day']] = $r + ['train' => (bool)$r['train']];
        }
        $changes = [];
        $seen = [];
        foreach (Db::all("SELECT * FROM d3_plan_changes WHERE day >= ? AND day < ? AND status <> 'rejected' ORDER BY id", [$m->format('Y-m-d'), $sun->format('Y-m-d')]) as $c) {
            $key = $c['day'] . '|' . ($c['batch'] ?? ('id' . $c['id']));
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $changes[$c['day']][] = Coach::presentChange($c);
        }
        $workouts = [];
        foreach (Aggregator::dedupedWorkouts($m->format('Y-m-d 00:00:00'), $sun->format('Y-m-d 00:00:00')) as $w) {
            $workouts[substr($w['start_at'], 0, 10)][] = ['activity' => $w['activity'], 'category' => $w['category'], 'start' => substr($w['start_at'], 11, 5), 'duration_min' => round((float)$w['duration_min'])];
        }
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $m->modify("+$i days")->format('Y-m-d');
            $days[] = [
                'day' => $d,
                'events' => array_values(array_filter($events, fn($e) => substr($e['start_at'], 0, 10) === $d || ($e['start_at'] < "$d 00:00:00" && $e['end_at'] > "$d 00:00:00"))),
                'decision' => $decisions[$d] ?? null,
                'changes' => $changes[$d] ?? [],
                'workouts' => $workouts[$d] ?? [],
                'football' => self::footballContext($d)['phase'] ?? '',
            ];
        }
        return ['monday' => $m->format('Y-m-d'), 'days' => $days, 'categories' => self::CATEGORIES, 'football' => self::football(),
            'pending' => Coach::pendingChanges()];
    }
}
