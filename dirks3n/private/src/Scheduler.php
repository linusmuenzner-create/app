<?php
declare(strict_types=1);

/**
 * Update 10: Das Regelwerk für den Kalender (fester PHP-Code, keine KI).
 *
 * Aufgabe: Es darf keine zeitlichen Überschneidungen geben – außer zwischen deinen eigenen Terminen (die legst du selbst so an).
 * Bei einer Kollision gewinnt der Block mit der höheren Priorität (Priority.php). Der Verlierer wird – in dieser Reihenfolge –
 *   1. am selben Tag in die nächste passende Lücke verschoben (Uhrzeit möglichst nah an der alten),
 *   2. gekürzt (Lernen mind. 25 min, Kraft mind. 30 min, Zusatz 20 min, Yoga 15 min; Pflicht-Vereinsplan nie),
 *   3. Training: auf einen anderen Tag derselben Woche gelegt (Reihenfolge bleibt), Yoga/Zusatz notfalls gestrichen;
 *      Lernen: NICHT still auf einen anderen Tag gepackt, sondern als „Rückstand“ mit Vorschlag gezeigt (du entscheidest),
 *   4. sonst als Konflikt angezeigt.
 * Weitere Regeln: Wegzeiten und Puffer (DayPlanner::travel), Schlaf, Mahlzeiten, mind. 20 Minuten Pause zwischen hartem
 * Training und langen Lernblöcken. Jede Änderung steht mit Grund in d3_schedule_log – annehmen oder zurücknehmen.
 * Deine eigenen Termine, Schichten, Importe und als „fix“ markierte Blöcke werden nie bewegt.
 */
final class Scheduler
{
    public const MIN_LEN = ['lernen' => 25, 'kraft' => 30, 'zusatz' => 20, 'yoga' => 15];
    public const PAUSE = 20;          // Minuten zwischen hartem Training und langem Lernblock
    public const LONG_STUDY = 45;     // ab hier gilt ein Lernblock als „lang“
    public const ACTIONS = ['verschoben' => 'Verschoben', 'gekuerzt' => 'Gekürzt', 'gestrichen' => 'Gestrichen', 'rueckstand' => 'Rückstand (Vorschlag)', 'konflikt' => 'Konflikt'];

    private static bool $running = false;
    private static array $log = [];
    public static bool $enabled = true;   // Tests können das Regelwerk kurz abschalten

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_schedule_log');
    }

    // ------------------------------------------------------------------ Blöcke eines Tages

    /** Alle Blöcke mit Uhrzeit (Minuten ab 0 Uhr), Gruppe, Rang und ob das Regelwerk sie bewegen darf */
    public static function blocks(string $day): array
    {
        $out = [];
        $nowMin = $day === today() ? (int)now()->format('G') * 60 + (int)now()->format('i') : ($day < today() ? 24 * 60 : -1);
        $studyIds = [];
        $events = Calendar::eventsForDay($day);
        foreach ($events as $e) if ($e['origin'] === 'study' && preg_match('/^tms-(\d+)$/', (string)$e['uid'], $m)) $studyIds[] = (int)$m[1];
        $study = [];
        if ($studyIds && Aggregator::hasTable('d3_tms_sessions')) {
            foreach (Db::all('SELECT id, fix, status FROM d3_tms_sessions WHERE id IN (' . implode(',', $studyIds) . ')') as $r) $study[(int)$r['id']] = $r;
        }
        foreach ($events as $e) {
            if ((int)$e['all_day'] === 1) continue;
            $s = self::min($e['start_at'], $day);
            $en = self::min($e['end_at'], $day);
            if ($en <= $s) continue;
            [$before, $after] = DayPlanner::travel($e);
            $g = Priority::groupOf($e);
            $mov = Priority::isMovable($e) && $s > $nowMin + 5;   // was schon läuft oder vorbei ist, bleibt
            if ($e['origin'] === 'study' && preg_match('/^tms-(\d+)$/', (string)$e['uid'], $m)) {
                $st = $study[(int)$m[1]] ?? null;
                if (!$st || (int)$st['fix'] === 1 || $st['status'] !== 'geplant') $mov = false; // selbst festgelegte Lernzeit bleibt
            }
            $out[] = ['uid' => (string)$e['uid'], 'id' => (int)$e['id'], 'title' => (string)$e['title'], 'origin' => (string)$e['origin'], 'category' => (string)$e['category'],
                'group' => $g, 'rank' => Priority::rank($g), 'movable' => $mov, 's' => $s, 'e' => $en, 'before' => $before, 'after' => $after,
                'own' => !in_array($e['origin'], ['plan', 'study', 'duty'], true)];
        }
        usort($out, fn($a, $b) => [$a['s'], $a['e']] <=> [$b['s'], $b['e']]);
        return $out;
    }

    /**
     * Konflikte eines Tages. Arten: hart (echte Überschneidung), eng (Wegzeit/Puffer reicht nicht), pause (hartes Training
     * direkt neben langem Lernblock), schlaf (automatischer Block in der Schlafenszeit).
     * Zwei eigene Termine sind nie ein Konflikt (hast du selbst so angelegt); erlaubte Paare (zurückgenommen) auch nicht.
     */
    public static function conflicts(string $day, ?array $blocks = null): array
    {
        $b = $blocks ?? self::blocks($day);
        $allow = self::allowed($day);
        $sw = DayPlanner::sleepWindow($day);
        $out = [];
        $n = count($b);
        for ($i = 0; $i < $n; $i++) {
            $x = $b[$i];
            if ($x['movable'] && ($x['s'] < $sw['wake'] || $x['e'] > $sw['bed'])) {
                $out[] = ['type' => 'schlaf', 'a' => $x, 'b' => null, 'text' => '„' . $x['title'] . '“ liegt in deiner Schlafenszeit (' . self::hm($sw['bed']) . '–' . self::hm($sw['wake']) . ')'];
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $y = $b[$j];
                if ($y['s'] >= $x['e'] + max($x['after'], $y['before'], self::PAUSE)) continue;
                if ($x['own'] && $y['own']) continue;                        // beide von dir → bewusst so angelegt
                if (!$x['movable'] && !$y['movable'] && ($x['own'] || $y['own']) && self::fixedPair($x, $y)) continue;
                if (isset($allow[self::pairKey($x['uid'], $y['uid'])])) continue;
                [$first, $second] = $x['s'] <= $y['s'] ? [$x, $y] : [$y, $x];
                $type = null;
                if ($x['s'] < $y['e'] && $y['s'] < $x['e']) $type = 'hart';
                elseif ($second['s'] - $first['e'] < max($first['after'], $second['before']) && !($x['origin'] === 'study' && $y['origin'] === 'study')) $type = 'eng'; // Lernblöcke untereinander plant der Lernplan selbst (Fakten lernen bewusst eng)
                elseif (self::isPausePair($first, $second) && $second['s'] - $first['e'] < self::PAUSE) $type = 'pause';
                if ($type === null) continue;
                $out[] = ['type' => $type, 'a' => $x, 'b' => $y, 'text' => self::conflictText($type, $x, $y)];
            }
        }
        $order = ['hart' => 0, 'schlaf' => 1, 'eng' => 2, 'pause' => 3];
        usort($out, fn($p, $q) => $order[$p['type']] <=> $order[$q['type']]);
        return $out;
    }

    /** Zwei Blöcke, die das Regelwerk beide nicht bewegen darf (z. B. Termin + fixe Lerneinheit): nur melden, wenn sie hart kollidieren */
    private static function fixedPair(array $x, array $y): bool
    {
        return !($x['s'] < $y['e'] && $y['s'] < $x['e']);
    }

    private static function isPausePair(array $a, array $b): bool
    {
        $hard = fn($z) => in_array($z['group'], ['kraft', 'verein'], true);
        $long = fn($z) => $z['group'] === 'lernen' && $z['e'] - $z['s'] >= self::LONG_STUDY;
        return ($hard($a) && $long($b)) || ($long($a) && $hard($b));
    }

    private static function conflictText(string $type, array $x, array $y): string
    {
        $t = fn($z) => '„' . $z['title'] . '“ (' . self::hm($z['s']) . '–' . self::hm($z['e']) . ')';
        return match ($type) {
            'hart' => $t($x) . ' überschneidet ' . $t($y),
            'eng' => $t($x) . ' und ' . $t($y) . ': Wegzeit/Puffer reicht nicht',
            'pause' => $t($x) . ' und ' . $t($y) . ': mind. ' . self::PAUSE . ' min Pause zwischen hartem Training und langem Lernblock',
            default => $t($x),
        };
    }

    // ------------------------------------------------------------------ Auflösen

    /** Tag neu ordnen. Gibt die Änderungen zurück (stehen auch im Protokoll). */
    public static function resolveDay(string $day, string $reason = 'Neu geplant'): array
    {
        if (!self::$enabled || self::$running || !self::available() || $day < today()) return [];
        self::$running = true;
        self::$log = [];
        $skip = [];
        try {
            for ($round = 0; $round < 20; $round++) {
                DayPlanner::clearCache();
                $conf = array_values(array_filter(self::conflicts($day), function ($c) use ($skip) {
                    return !isset($skip[$c['a']['uid'] . '|' . ($c['b']['uid'] ?? '') . '|' . $c['type']]);
                }));
                if (!$conf) break;
                $c = $conf[0];
                $key = $c['a']['uid'] . '|' . ($c['b']['uid'] ?? '') . '|' . $c['type'];
                [$loser, $winner] = self::loser($c);
                if ($loser === null) { $skip[$key] = true; continue; }   // nichts Bewegliches – bleibt als Konflikt sichtbar
                $why = self::why($c, $loser, $winner) . ($reason !== '' ? " ($reason)" : '');
                if (!self::relocate($day, $loser, $c, $why)) {
                    $skip[$key] = true;
                    // Garantie: Ein automatisch geplanter Block darf nie über einem anderen liegen. Letzter Ausweg:
                    // aus der Zeitleiste nehmen (die Einheit selbst bleibt im Plan) und als Konflikt zeigen – du wählst die Uhrzeit.
                    if ($c['type'] === 'hart' || $c['type'] === 'schlaf') {
                        Db::run('DELETE FROM d3_calendar_events WHERE uid = ? AND origin IN (\'plan\', \'duty\', \'study\') AND DATE(start_at) = ?', [$loser['uid'], $day]);
                        self::write($day, $loser, 'konflikt', null, null, $why . ' – an diesem Tag und in dieser Woche kein freier Platz. Ohne Uhrzeit vorgemerkt, bitte selbst eine Zeit wählen.');
                    } else {
                        self::write($day, $loser, 'konflikt', null, null, $why . ' – kein besserer Platz gefunden. Bitte selbst entscheiden.');
                    }
                }
            }
        } catch (Throwable $e) {
            app_log('Regelwerk ' . $day . ': ' . $e->getMessage());
        } finally {
            self::$running = false;
            DayPlanner::clearCache();
        }
        return self::$log;
    }

    public static function resolveRange(string $from, string $to, string $reason = 'Neu geplant'): array
    {
        $all = [];
        $from = max($from, today());
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $all = array_merge($all, self::resolveDay($d->format('Y-m-d'), $reason));
        }
        return $all;
    }

    /** Wer muss weichen? Nur bewegliche Blöcke; bei zwei beweglichen der mit der niedrigeren Priorität (bei Gleichstand der spätere). */
    private static function loser(array $c): array
    {
        $a = $c['a'];
        $b = $c['b'];
        if ($b === null) return [$a['movable'] ? $a : null, null];
        if ($a['movable'] && !$b['movable']) return [$a, $b];
        if ($b['movable'] && !$a['movable']) return [$b, $a];
        if (!$a['movable'] && !$b['movable']) return [null, null];
        if ($a['rank'] !== $b['rank']) return $a['rank'] > $b['rank'] ? [$a, $b] : [$b, $a];
        return $a['s'] >= $b['s'] ? [$a, $b] : [$b, $a];
    }

    private static function why(array $c, array $loser, ?array $winner): string
    {
        if ($winner === null) return 'Lag in deiner Schlafenszeit';
        $wg = Priority::GROUPS[$winner['group']] ?? $winner['group'];
        $lg = Priority::GROUPS[$loser['group']] ?? $loser['group'];
        $base = match ($c['type']) {
            'hart' => 'Überschnitt sich mit „' . $winner['title'] . '“',
            'eng' => 'Zu wenig Wegzeit/Puffer zu „' . $winner['title'] . '“',
            'pause' => 'Zu wenig Pause zu „' . $winner['title'] . '“ (hartes Training und langer Lernblock brauchen ' . self::PAUSE . ' min Abstand)',
            default => 'Konflikt mit „' . $winner['title'] . '“',
        };
        if (!$winner['movable']) return $base . ($winner['own'] ? ' – dein Termin bleibt fest' : ' – steht fest');
        return $base . " – $wg hat Vorrang vor $lg";
    }

    /** Verlierer an einen neuen Platz bringen. true = erledigt (verschoben/gekürzt/gestrichen/Rückstand) */
    private static function relocate(string $day, array $b, array $c, string $why): bool
    {
        $len = $b['e'] - $b['s'];
        $min = $b['origin'] === 'duty' ? $len : (self::MIN_LEN[$b['group']] ?? $len);
        $wins = self::windows($day, $b);
        // 1. gleiche Länge, möglichst nah an der alten Zeit
        $best = null;
        foreach ($wins as [$ws, $we]) {
            for ($t = (int)(ceil($ws / 5) * 5); $t + $len <= $we; $t += 5) {
                $cost = abs($t - $b['s']) + ($t < $b['s'] ? 10 : 0);   // bei Gleichstand lieber später als früher
                if ($best === null || $cost < $best[1]) $best = [$t, $cost];
            }
        }
        if ($best !== null && $best[0] !== $b['s']) return self::apply($day, $b, $best[0], $len, 'verschoben', $why);
        // 2. kürzen
        if ($min < $len) {
            $cand = null;
            foreach ($wins as [$ws, $we]) {
                $s0 = (int)(ceil($ws / 5) * 5);
                $l = (int)(floor(($we - $s0) / 5) * 5);
                if ($l >= $min && ($cand === null || $l > $cand[1] || ($l === $cand[1] && abs($s0 - $b['s']) < abs($cand[0] - $b['s'])))) $cand = [$s0, min($l, $len)];
            }
            if ($cand !== null) return self::apply($day, $b, $cand[0], $cand[1], 'gekuerzt', $why . " – auf {$cand[1]} statt $len min gekürzt");
        }
        // 3. anderer Tag
        return self::otherDay($day, $b, $why);
    }

    /** Freie Fenster für einen Block (ohne ihn selbst), mit Pause-Regel */
    private static function windows(string $day, array $b): array
    {
        DayPlanner::clearCache();
        $wins = DayPlanner::free($day, [$b['uid']], 15, true, true);
        $needPause = in_array($b['group'], ['kraft', 'verein'], true) || ($b['group'] === 'lernen' && $b['e'] - $b['s'] >= self::LONG_STUDY);
        if ($needPause) {
            foreach (self::blocks($day) as $o) {
                if ($o['uid'] === $b['uid'] || !self::isPausePair($b, $o)) continue;
                $wins = self::cut($wins, $o['s'] - self::PAUSE, $o['e'] + self::PAUSE);
            }
        }
        // Blöcke, die das Regelwerk in diesem Durchlauf schon als Konflikt stehen lassen musste, nicht als frei zählen
        return array_values(array_filter($wins, fn($w) => $w[1] - $w[0] >= 15));
    }

    private static function cut(array $wins, int $s, int $e): array
    {
        $out = [];
        foreach ($wins as [$ws, $we]) {
            if ($e <= $ws || $s >= $we) { $out[] = [$ws, $we]; continue; }
            if ($s > $ws) $out[] = [$ws, $s];
            if ($e < $we) $out[] = [$e, $we];
        }
        return $out;
    }

    /** Schreibt die neue Uhrzeit/Länge über den zuständigen Teil der App (Plan, Lernplan, Vereinsplan) */
    private static function apply(string $day, array $b, int $start, int $minutes, string $action, string $why, ?string $toDay = null, bool $log = true): bool
    {
        $toDay ??= $day;
        $time = self::hm($start);
        try {
            if ($b['origin'] === 'plan') {
                if (!preg_match('/^plan-(\d{4}-\d{2}-\d{2})-(\d+)$/', $b['uid'], $m)) return false;
                $nr = self::planNr($m[1], (int)$m[2]);
                if (!$nr) return false;
                $ops = $toDay === $m[1] ? [['type' => 'set_time', 'day' => $m[1], 'session' => $nr, 'time' => $time]]
                    : [['type' => 'move_session', 'day' => $m[1], 'session' => $nr, 'to_day' => $toDay, 'time' => $time]];
                if ($minutes !== $b['e'] - $b['s']) {
                    $p = Plan::get($m[1], (int)$m[2]);
                    $ops[] = ['type' => 'set_intensity', 'day' => $toDay, 'session' => $nr, 'intensity' => $p['intensity'] ?? 'mittel', 'minutes' => $minutes];
                }
                PlanOps::run($ops, 'regelwerk', $why);
            } elseif ($b['origin'] === 'study') {
                if (!preg_match('/^tms-(\d+)$/', $b['uid'], $m)) return false;
                TmsPlan::reschedule((int)$m[1], $toDay, $time, $minutes);
            } elseif ($b['origin'] === 'duty') {
                if (!preg_match('/^duty-(\d+)$/', $b['uid'], $m)) return false;
                ClubPlan::move((int)$m[1], $toDay, 'regelwerk', $why, $time);
            } else {
                return false;
            }
        } catch (Throwable $e) {
            app_log('Regelwerk konnte „' . $b['title'] . '“ nicht ändern: ' . $e->getMessage());
            return false;
        }
        if ($log) self::write($day, $b, $action, "$toDay $time", $minutes, $why);
        return true;
    }

    private static function planNr(string $day, int $slot): int
    {
        foreach (Plan::sessions($day) as $sx) if ((int)$sx['slot'] === $slot) return (int)$sx['nr'];
        return 0;
    }

    /** Kein Platz am Tag: Training in der Woche verschieben (Yoga/Zusatz notfalls streichen), Lernen als Rückstand mit Vorschlag */
    private static function otherDay(string $day, array $b, string $why): bool
    {
        $len = $b['e'] - $b['s'];
        if ($b['origin'] === 'study') {
            if (!preg_match('/^tms-(\d+)$/', $b['uid'], $m)) return false;
            $proposal = null;
            for ($i = 1; $i <= 7 && !$proposal; $i++) {
                $d = (new DateTimeImmutable($day))->modify("+$i day")->format('Y-m-d');
                $t = DayPlanner::place($d, $len);
                if ($t) $proposal = ['day' => $d, 'time' => $t];
            }
            try { TmsPlan::toBacklog((int)$m[1], $why); } catch (Throwable $e) { return false; }
            self::write($day, $b, 'rueckstand', $proposal ? $proposal['day'] . ' ' . $proposal['time'] : null, $len,
                $why . ' – an diesem Tag ist kein Platz mehr. Nicht still verschoben: ' . ($proposal ? 'Vorschlag ' . self::dayLabel($proposal['day']) . ' ' . $proposal['time'] . ' Uhr' : 'bitte selbst einen Tag wählen'));
            return true;
        }
        if ($b['origin'] === 'plan') {
            $sunday = (new DateTimeImmutable($day))->modify('sunday this week')->format('Y-m-d');
            for ($d = (new DateTimeImmutable($day))->modify('+1 day'); $d->format('Y-m-d') <= $sunday; $d = $d->modify('+1 day')) {
                $dd = $d->format('Y-m-d');
                if (Plan::get($dd, 0)['train'] ?? false) continue;   // Tag hat schon Training – Reihenfolge/Belastung nicht durcheinanderbringen
                $t = DayPlanner::place($dd, $len, '', [], $b['group']);
                if ($t) return self::apply($day, $b, self::toMin($t), $len, 'verschoben', $why . ' – an diesem Tag kein Platz, auf ' . self::dayLabel($dd) . ' gelegt', $dd);
            }
            if (in_array($b['group'], ['yoga', 'zusatz'], true) && preg_match('/^plan-(\d{4}-\d{2}-\d{2})-(\d+)$/', $b['uid'], $m) && ($nr = self::planNr($m[1], (int)$m[2]))) {
                try {
                    PlanOps::run([['type' => 'delete_session', 'day' => $m[1], 'session' => $nr]], 'regelwerk', $why);
                    self::write($day, $b, 'gestrichen', null, null, $why . ' – in dieser Woche kein freier Platz mehr');
                    return true;
                } catch (Throwable $e) { return false; }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ Prüfung für Coach/Änderungen

    /**
     * Prüft einen Block vor dem Speichern: überschneidet er etwas, das er nicht verdrängen darf
     * (eigene Termine, fixe Blöcke, Blöcke mit höherer Priorität)? Dann wird die Änderung abgelehnt.
     */
    public static function blockers(string $day, string $uid): array
    {
        $bl = self::blocks($day);
        $me = null;
        foreach ($bl as $x) if ($x['uid'] === $uid) $me = $x;
        if ($me === null) return [];
        $out = [];
        foreach ($bl as $o) {
            if ($o['uid'] === $uid || !($o['s'] < $me['e'] && $me['s'] < $o['e'])) continue;
            if (!$o['movable'] || $o['rank'] <= $me['rank']) $out[] = '„' . $o['title'] . '“ ' . self::hm($o['s']) . '–' . self::hm($o['e']) . ($o['own'] ? ' (dein Termin)' : ' (' . (Priority::GROUPS[$o['group']] ?? '') . ')');
        }
        return $out;
    }

    /**
     * Vorab-Prüfung (ohne zu speichern): Würde ein Block von $start bis $start+$minutes einen Block überlappen,
     * den er nicht verdrängen darf? $exclude: eigene Kennung (der Block selbst an seinem alten Platz).
     * @return string[] Beschreibung der Blöcke, die im Weg sind (leer = ok)
     */
    public static function wouldBlock(string $day, string $hm, int $minutes, string $group, array $exclude = []): array
    {
        $s = self::toMin($hm);
        $e = $s + max(5, $minutes);
        $rank = Priority::rank($group);
        $out = [];
        $sw = DayPlanner::sleepWindow($day);
        if ($s < $sw['wake'] - 60 || $e > $sw['bed'] + 30) $out[] = 'deine Schlafenszeit (' . self::hm($sw['bed']) . '–' . self::hm($sw['wake']) . ')';
        foreach (self::blocks($day) as $o) {
            if (in_array($o['uid'], $exclude, true)) continue;
            if (!($o['s'] - $o['before'] < $e && $s < $o['e'])) continue;
            // verdrängen darf man nur niedrigere, automatisch geplante Blöcke (die weichen dann aus)
            if (!$o['movable'] || $o['rank'] <= $rank) {
                $out[] = '„' . $o['title'] . '“ ' . self::hm($o['s']) . '–' . self::hm($o['e']) . ($o['own'] ? ' (dein Termin' . ($o['before'] ? ', inkl. ' . $o['before'] . ' min Weg' : '') . ')' : ' (' . (Priority::GROUPS[$o['group']] ?? '') . ', höhere oder gleiche Priorität)');
            }
        }
        return $out;
    }

    /** Offene, nicht lösbare Konflikte im Zeitraum (für Kalender und Startseite) */
    public static function openConflicts(string $from, string $to): array
    {
        $out = [];
        for ($d = new DateTimeImmutable(max($from, today())); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            foreach (self::conflicts($day) as $c) {
                if ($c['type'] === 'eng' && (!$c['a']['movable'] && !$c['b']['movable'])) continue;
                $out[] = ['day' => $day, 'type' => $c['type'], 'text' => $c['text'], 'uids' => array_values(array_filter([$c['a']['uid'], $c['b']['uid'] ?? null]))];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ Protokoll, Annehmen, Zurücknehmen

    private static function write(string $day, array $b, string $action, ?string $to, ?int $minutes, string $why): void
    {
        $from = "$day " . self::hm($b['s']);
        // derselbe Konflikt nicht bei jedem Lauf erneut eintragen
        if ($action === 'konflikt' && Db::value("SELECT id FROM d3_schedule_log WHERE uid = ? AND action = 'konflikt' AND day = ? AND status = 'neu'", [$b['uid'], $day])) return;
        Db::run('INSERT INTO d3_schedule_log (day, uid, title, grp, action, from_at, from_min, to_at, to_min, reason) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$day, $b['uid'], mb_substr($b['title'], 0, 250), $b['group'], $action, "$from:00", $b['e'] - $b['s'], $to ? "$to:00" : null, $minutes, mb_substr($why, 0, 500)]);
        self::$log[] = ['uid' => $b['uid'], 'title' => $b['title'], 'action' => $action, 'from' => $from, 'to' => $to, 'minutes' => $minutes, 'reason' => $why];
    }

    public static function recent(int $days = 14): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all("SELECT * FROM d3_schedule_log WHERE created_at >= ? AND (day >= ? OR status = 'neu') ORDER BY id DESC LIMIT 40",
            [now()->modify("-$days days")->format('Y-m-d H:i:s'), today()]));
    }

    public static function present(array $r): array
    {
        return ['id' => (int)$r['id'], 'day' => $r['day'], 'uid' => $r['uid'], 'title' => $r['title'], 'group' => $r['grp'],
            'group_label' => Priority::GROUPS[$r['grp']] ?? '', 'action' => $r['action'], 'action_label' => self::ACTIONS[$r['action']] ?? $r['action'],
            'from' => substr((string)$r['from_at'], 0, 16), 'from_min' => (int)$r['from_min'], 'to' => $r['to_at'] ? substr((string)$r['to_at'], 0, 16) : null,
            'to_min' => $r['to_min'] !== null ? (int)$r['to_min'] : null, 'reason' => $r['reason'], 'status' => $r['status'], 'created_at' => $r['created_at']];
    }

    /**
     * Du entscheidest: ok = so lassen, undo = zurück an den alten Platz (die Überschneidung ist dann bewusst erlaubt),
     * accept = Vorschlag (Rückstand) übernehmen.
     */
    public static function decide(int $id, string $decision): array
    {
        $r = Db::one('SELECT * FROM d3_schedule_log WHERE id = ?', [$id]);
        if (!$r) throw new InvalidArgumentException('Eintrag nicht gefunden');
        if ($r['status'] !== 'neu') throw new InvalidArgumentException('Darüber hast du schon entschieden.');
        $day = (string)$r['day'];
        if ($decision === 'ok') {
            Db::run("UPDATE d3_schedule_log SET status = 'ok' WHERE id = ?", [$id]);
            return self::present(Db::one('SELECT * FROM d3_schedule_log WHERE id = ?', [$id]));
        }
        if ($decision === 'accept') {
            if ($r['action'] !== 'rueckstand' || !$r['to_at'] || !preg_match('/^tms-(\d+)$/', (string)$r['uid'], $m)) throw new InvalidArgumentException('Hier gibt es keinen Vorschlag zum Übernehmen.');
            TmsPlan::fromBacklog((int)$m[1], substr((string)$r['to_at'], 0, 10), substr((string)$r['to_at'], 11, 5));
            Db::run("UPDATE d3_schedule_log SET status = 'ok' WHERE id = ?", [$id]);
            self::resolveDay(substr((string)$r['to_at'], 0, 10), 'Vorschlag übernommen');
            return self::present(Db::one('SELECT * FROM d3_schedule_log WHERE id = ?', [$id]));
        }
        if ($decision !== 'undo') throw new InvalidArgumentException('Unbekannte Entscheidung');
        if (in_array($r['action'], ['konflikt', 'gestrichen'], true)) throw new InvalidArgumentException($r['action'] === 'gestrichen' ? 'Gestrichenes bitte im Training über „Rückgängig“ zurückholen.' : 'Konflikte bitte direkt im Kalender lösen.');
        $from = (string)$r['from_at'];
        $origDay = substr($from, 0, 10);
        if ($origDay < today()) throw new InvalidArgumentException('Der Tag ist vorbei.');
        // aktuellen Block suchen (Training, das auf einen anderen Tag kam, hat dort eine neue Kennung)
        $curDay = $r['to_at'] ? substr((string)$r['to_at'], 0, 10) : $origDay;
        $cur = null;
        foreach (self::blocks($curDay) as $x) if ($x['uid'] === $r['uid']) $cur = $x;
        if ($r['action'] === 'rueckstand' && preg_match('/^tms-(\d+)$/', (string)$r['uid'], $m)) {
            TmsPlan::fromBacklog((int)$m[1], $origDay, substr($from, 11, 5), (int)$r['from_min']);
        } elseif ($cur !== null) {
            self::$running = true;
            try {
                if (!self::apply($curDay, $cur, self::toMin(substr($from, 11, 5)), (int)$r['from_min'], 'verschoben', 'Von dir zurückgenommen', $origDay, false)) {
                    throw new InvalidArgumentException('Zurücklegen hat nicht geklappt – bitte direkt im Kalender verschieben.');
                }
            } finally { self::$running = false; }
        } else {
            throw new InvalidArgumentException($r['grp'] !== 'lernen' && $curDay !== $origDay ? 'Training, das auf einen anderen Tag gelegt wurde, bitte im Training über „Rückgängig“ zurückholen.' : 'Der Block wurde inzwischen anders geändert – bitte direkt im Kalender verschieben.');
        }
        // Überschneidung, die zur Änderung geführt hat, ab jetzt erlauben
        foreach (self::blocks($origDay) as $o) {
            if ($o['uid'] === $r['uid']) continue;
            $s = self::toMin(substr($from, 11, 5));
            if ($o['s'] < $s + (int)$r['from_min'] + self::PAUSE && $o['e'] + self::PAUSE > $s) self::allow($origDay, (string)$r['uid'], $o['uid']);
        }
        Db::run("UPDATE d3_schedule_log SET status = 'zurueck' WHERE id = ?", [$id]);
        return self::present(Db::one('SELECT * FROM d3_schedule_log WHERE id = ?', [$id]));
    }

    private static function pairKey(string $a, string $b): string
    {
        return $a < $b ? "$a|$b" : "$b|$a";
    }

    private static function allowed(string $day): array
    {
        return (array)(((array)Settings::get('sched_allow', []))[$day] ?? []);
    }

    public static function allow(string $day, string $a, string $b): void
    {
        $all = (array)Settings::get('sched_allow', []);
        foreach (array_keys($all) as $d) if ($d < today()) unset($all[$d]);
        $all[$day][self::pairKey($a, $b)] = true;
        Settings::set('sched_allow', $all);
    }

    // ------------------------------------------------------------------ „Warum ist das hier?“

    /** Kurzer Grund pro Kalenderblock (für die Anzeige) */
    public static function explain(array $e, array $lastLog = []): string
    {
        $g = Priority::groupOf($e);
        $rank = Priority::rank($g) + 1;
        $n = count(Priority::GROUPS);
        $base = match ($e['origin']) {
            'plan' => 'Training aus deinem Plan' . ($e['notes'] !== '' ? ' (' . mb_substr((string)$e['notes'], 0, 120) . ')' : ''),
            'study' => 'Lerneinheit aus deinem TMS-Lernplan, innerhalb deiner Lernzeit für diesen Tag',
            'duty' => !empty($e['duty']) ? 'Pflicht-Einheit aus dem Vereinsplan – muss in dieser Woche stattfinden' : 'Krafttraining am Krafttag des Vereinsplans',
            'ics' => 'Importierter Termin – wird nie verschoben',
            default => in_array($e['category'], ['arbeit'], true) ? 'Deine Arbeit/Schicht – wird nie verschoben' : 'Dein Termin – wird nie verschoben',
        };
        $out = $base . '. Priorität ' . $rank . ' von ' . $n . ' (' . (Priority::GROUPS[$g] ?? $g) . ').';
        if ($lastLog) $out .= ' ' . (self::ACTIONS[$lastLog['action']] ?? '') . ': ' . $lastLog['reason'];
        return $out;
    }

    /** Letzter Protokolleintrag je Block (für die Kalenderansicht) */
    public static function lastByUid(array $uids): array
    {
        if (!$uids || !self::available()) return [];
        $out = [];
        $uids = array_values(array_unique($uids));
        foreach (Db::all('SELECT * FROM d3_schedule_log WHERE uid IN (' . implode(',', array_fill(0, count($uids), '?')) . ") AND status <> 'zurueck' ORDER BY id", $uids) as $r) $out[$r['uid']] = $r;
        return $out;
    }

    // ------------------------------------------------------------------ Hilfen

    public static function hm(int $m): string
    {
        $m = max(0, min(24 * 60 - 1, $m));
        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    public static function toMin(string $hm): int
    {
        return (int)substr($hm, 0, 2) * 60 + (int)substr($hm, 3, 2);
    }

    private static function min(string $dt, string $day): int
    {
        $d = substr($dt, 0, 10);
        if ($d < $day) return 0;
        if ($d > $day) return 24 * 60;
        return (int)substr($dt, 11, 2) * 60 + (int)substr($dt, 14, 2);
    }

    private static function dayLabel(string $day): string
    {
        return ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int)(new DateTimeImmutable($day))->format('N')] . ' ' . (new DateTimeImmutable($day))->format('d.m.');
    }
}
