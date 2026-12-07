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
    ];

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
            // erste Wiederholung im Zeitraum finden
            $diffDays = (int)floor(($fromD->getTimestamp() - $start->getTimestamp()) / 86400);
            $weeks = max(0, intdiv(max(0, $diffDays), 7) - 1);
            $occ = $start->modify("+$weeks weeks");
            $exceptions = (array)json_decode((string)Settings::get('cal_skip_' . $e['id'], '[]'), true);
            for ($i = 0; $i < 60 && $occ < $toD; $i++, $occ = $occ->modify('+1 week')) {
                if ($e['repeat_until'] && $occ->format('Y-m-d') > $e['repeat_until']) break;
                $end = $occ->modify("+$len seconds");
                if ($end <= $fromD) continue;
                if (in_array($occ->format('Y-m-d'), $exceptions, true)) continue;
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
            'editable' => !in_array($e['origin'], ['ics', 'study', 'plan'], true),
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
        $repeat = !empty($in['repeat_weekly']) ? 1 : 0;
        $until = $repeat && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['repeat_until'] ?? '')) ? $in['repeat_until'] : null;
        $vals = [$title, mb_substr(trim((string)($in['location'] ?? '')), 0, 200), $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
            $allDay ? 1 : 0, $cat, mb_substr(trim((string)($in['notes'] ?? '')), 0, 500), $repeat, $until];
        if ($id > 0) {
            $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
            if (!$row || $row['origin'] === 'ics') throw new InvalidArgumentException('Importierte Termine bitte im Ursprungskalender ändern');
            Db::run('UPDATE d3_calendar_events SET title=?, location=?, start_at=?, end_at=?, all_day=?, category=?, notes=?, repeat_weekly=?, repeat_until=? WHERE id = ?', array_merge($vals, [$id]));
        } else {
            Db::run('INSERT INTO d3_calendar_events (origin, uid, title, location, start_at, end_at, all_day, category, notes, repeat_weekly, repeat_until)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)', array_merge([$origin === 'coach' ? 'coach' : 'app', (string)($in['uid'] ?? bin2hex(random_bytes(8)))], $vals));
            $id = (int)Db::pdo()->lastInsertId();
        }
        self::afterChange($start->format('Y-m-d'), $cat);
        return self::present(Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]));
    }

    /** Löschen; bei Serien optional nur ein Termin ($onlyDay) */
    public static function delete(int $id, ?string $onlyDay = null): void
    {
        $row = Db::one('SELECT * FROM d3_calendar_events WHERE id = ?', [$id]);
        if (!$row || $row['origin'] === 'ics') throw new InvalidArgumentException('Termin nicht gefunden oder importiert');
        if ($onlyDay && (int)$row['repeat_weekly'] === 1) {
            $skip = (array)json_decode((string)Settings::get('cal_skip_' . $id, '[]'), true);
            $skip[] = $onlyDay;
            Settings::set('cal_skip_' . $id, json_encode(array_values(array_unique($skip))));
        } else {
            Db::run('DELETE FROM d3_calendar_events WHERE id = ?', [$id]);
            Db::run('DELETE FROM d3_settings WHERE k = ?', ['cal_skip_' . $id]);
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

    // ------------------------------------------------------------------ Fußball

    /** Fußball-Rhythmus (wird auf der Startseite einmal abgefragt) */
    public static function football(): ?array
    {
        $f = Settings::get('football');
        return is_array($f) ? $f : null;
    }

    public static function needsFootballSetup(): bool
    {
        return self::football() === null && !Settings::get('football_skipped', false);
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
