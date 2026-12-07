<?php
declare(strict_types=1);

/**
 * Lerntracking: Lernzeit, Ergebnisse nach jedem Block, Fehler-Log, Wiederholungen (verteilt),
 * Lernscore „Lernkraft“, Prognose mit Bandbreite + Ampel, Auswertungen, Zusammenhang mit Schlaf/Erholung.
 * Alles ohne KI.
 */
final class StudyTrack
{
    public const ERROR_STEPS = [1, 3, 7, 14, 30]; // Tage bis zur nächsten Wiederholung eines Fehlers
    /** Annahme: Punkte-Zuwachs je Lernstunde (Prozentpunkte), Wissen lässt sich schneller steigern als Logik */
    private const GAIN_PER_HOUR = ['nw' => 0.6, 'aps' => 0.5, 'fl' => 0.5, 'mng' => 0.3, 'qfp' => 0.35, 'tv' => 0.25, 'dt' => 0.3];
    private const CONF_PCT = [1 => 0.35, 2 => 0.45, 3 => 0.55, 4 => 0.65, 5 => 0.72];

    // ------------------------------------------------------------------ Lernzeit

    public static function addSession(string $startedAt, float $minutes, string $sub, ?int $itemId, ?int $blockId, string $note = ''): array
    {
        Study::ensureTables();
        $minutes = max(0, min(600, $minutes));
        if ($minutes < 1) throw new InvalidArgumentException('Unter 1 Minute – nicht gespeichert');
        $start = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $startedAt) ?: now()->modify('-' . (int)round($minutes) . ' minutes');
        Db::run('INSERT INTO d3_study_sessions (started_at, minutes, subtest, item_id, block_id, note) VALUES (?,?,?,?,?,?)',
            [$start->format('Y-m-d H:i:s'), round($minutes, 1), isset(Study::SUBTESTS[$sub]) ? $sub : 'allg', $itemId ?: null, $blockId ?: null, mb_substr($note, 0, 200)]);
        if ($itemId) Db::run("UPDATE d3_study_items SET status = IF(status = 'offen', 'in_arbeit', status), last_done = ? WHERE id = ?", [$start->format('Y-m-d'), $itemId]);
        self::updateDaily($start->format('Y-m-d'));
        Habits::autoComplete($start->format('Y-m-d'));
        return ['ok' => true, 'today_minutes' => self::minutesOn(today())];
    }

    /**
     * Ruhige Spielelemente fürs Lernen: Lerntage in Folge (freie Tage ohne Plan brechen nichts),
     * Wochenring (gelernt / geplant), Level aus Lernminuten + richtigen Testaufgaben, Meilensteine.
     */
    public static function game(): array
    {
        if (!Aggregator::hasTable('d3_study_daily')) return [];
        $rows = [];
        foreach (Db::all('SELECT day, minutes, plan_minutes FROM d3_study_daily WHERE day >= ?', [now()->modify('-400 days')->format('Y-m-d')]) as $r) $rows[$r['day']] = $r;
        $rows[today()] = ['day' => today(), 'minutes' => self::minutesOn(today()), 'plan_minutes' => $rows[today()]['plan_minutes'] ?? 0];
        $streak = 0;
        $d = now();
        if ((float)$rows[today()]['minutes'] < 15) $d = $d->modify('-1 day');
        for ($i = 0; $i < 400; $i++, $d = $d->modify('-1 day')) {
            $r = $rows[$d->format('Y-m-d')] ?? null;
            if ($r && (float)$r['minutes'] >= 15) { $streak++; continue; }
            if (!$r || (float)$r['plan_minutes'] <= 0) { if ($i > 30 && !$r) break; continue; } // frei → bricht nicht
            break;
        }
        $mon = new DateTimeImmutable('monday this week');
        $wkDone = 0.0;
        for ($i = 0; $i < 7; $i++) { $k = $mon->modify("+$i days")->format('Y-m-d'); $wkDone += (float)($rows[$k]['minutes'] ?? 0); }
        $wkPlan = (int)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_study_blocks WHERE day >= ? AND day <= ? AND status <> 'ausgelassen'", [$mon->format('Y-m-d'), $mon->modify('+6 days')->format('Y-m-d')]);
        $totalMin = (float)Db::value('SELECT COALESCE(SUM(minutes),0) FROM d3_study_daily');
        $correct = 0; $tests = 0;
        foreach (Db::all("SELECT result_json FROM d3_study_tests WHERE status = 'fertig'") as $t) { $r = json_decode((string)$t['result_json'], true); $correct += (int)($r['correct'] ?? 0); $tests++; }
        $xp = (int)round($totalMin + 2 * $correct);
        $need = fn(int $n) => 300 * $n * ($n - 1);
        $lvl = 1;
        while ($need($lvl + 1) <= $xp && $lvl < 99) $lvl++;
        $hours = $totalMin / 60;
        $ms = [];
        foreach ([[10, 'Stunden gelernt', $hours], [25, 'Stunden gelernt', $hours], [50, 'Stunden gelernt', $hours], [100, 'Stunden gelernt', $hours], [200, 'Stunden gelernt', $hours],
                  [1, 'Test geschafft', $tests], [5, 'Tests geschafft', $tests], [10, 'Tests geschafft', $tests], [500, 'richtige Aufgaben', $correct], [1000, 'richtige Aufgaben', $correct]] as [$goal, $label, $v]) {
            $ms[] = ['goal' => $goal, 'label' => $label, 'value' => round($v, 1), 'reached' => $v >= $goal];
        }
        $next = array_values(array_filter($ms, fn($m) => !$m['reached']));
        usort($next, fn($a, $b) => ($b['value'] / $b['goal']) <=> ($a['value'] / $a['goal']));
        return [
            'streak' => $streak,
            'week' => ['minutes' => (int)round($wkDone), 'planned' => $wkPlan, 'pct' => $wkPlan > 0 ? (int)min(100, round($wkDone / $wkPlan * 100)) : 0],
            'level' => ['level' => $lvl, 'xp' => $xp, 'missing' => $need($lvl + 1) - $xp, 'pct' => (int)round(($xp - $need($lvl)) / max(1, $need($lvl + 1) - $need($lvl)) * 100)],
            'hours' => round($hours, 1), 'tests' => $tests, 'correct' => $correct,
            'reached' => array_values(array_filter($ms, fn($m) => $m['reached'])),
            'next' => array_slice($next, 0, 2),
        ];
    }

    public static function minutesOn(string $day): float
    {
        if (!Aggregator::hasTable('d3_study_sessions')) return 0.0;
        $s = (float)Db::value('SELECT COALESCE(SUM(minutes),0) FROM d3_study_sessions WHERE started_at >= ? AND started_at < ?', ["$day 00:00:00", (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d 00:00:00')]);
        // Erledigte Blöcke ohne Timer zählen mit ihrer angegebenen Zeit
        $b = (float)Db::value("SELECT COALESCE(SUM(b.used_min),0) FROM d3_study_blocks b WHERE b.day = ? AND b.status = 'erledigt'
                                AND NOT EXISTS (SELECT 1 FROM d3_study_sessions s WHERE s.block_id = b.id)", [$day]);
        return round($s + $b, 1);
    }

    // ------------------------------------------------------------------ Nach dem Block: Wie lief's?

    public static function blockResult(int $id, array $in): array
    {
        $b = Db::one('SELECT * FROM d3_study_blocks WHERE id = ?', [$id]);
        if (!$b) throw new InvalidArgumentException('Block nicht gefunden');
        $total = isset($in['total']) && $in['total'] !== '' ? max(0, min(500, (int)$in['total'])) : null;
        $correct = isset($in['correct']) && $in['correct'] !== '' ? max(0, min($total ?? 500, (int)$in['correct'])) : null;
        $used = isset($in['used_min']) && $in['used_min'] !== '' ? max(0, min(600, (int)$in['used_min'])) : (int)$b['minutes'];
        $conf = isset($in['confidence']) ? max(1, min(5, (int)$in['confidence'])) : null;
        $cause = isset(Study::CAUSES[$in['cause'] ?? '']) ? $in['cause'] : '';
        $status = ($in['status'] ?? '') === 'ausgelassen' ? 'ausgelassen' : 'erledigt';
        Db::run('UPDATE d3_study_blocks SET status = ?, correct = ?, total = ?, used_min = ?, confidence = ?, cause = ?, unclear = ?, done_at = NOW() WHERE id = ?',
            [$status, $correct, $total, $status === 'erledigt' ? $used : null, $conf, $cause, mb_substr(trim((string)($in['unclear'] ?? '')), 0, 300), $id]);
        $msgs = [];
        if ($status === 'erledigt') {
            if ($b['item_id']) self::updateItem((int)$b['item_id'], $correct, $total, $conf);
            $wrong = $total !== null && $correct !== null ? $total - $correct : 0;
            if ($wrong > 0) {
                $cause = $cause ?: 'wissen';
                $ref = $b['task_from'] ? "Aufgaben {$b['task_from']}–{$b['task_to']}" : $b['title'];
                self::logError($b['subtest'], $b['item_id'] ? (int)$b['item_id'] : null, $b['label'], mb_substr("$wrong falsch · $ref", 0, 80), $cause, (string)($in['unclear'] ?? ''));
                // Gleiche Fehlerursache zweimal in Folge im selben Untertest → sofort Zusatzblock
                $prev = Db::one("SELECT cause FROM d3_study_blocks WHERE subtest = ? AND status = 'erledigt' AND id <> ? AND total > correct ORDER BY done_at DESC LIMIT 1", [$b['subtest'], $id]);
                if ($prev && $prev['cause'] === $cause) {
                    StudyPlan::addExtraBlock($b['subtest'], $cause);
                    $msgs[] = 'Gleicher Fehlertyp („' . Study::CAUSES[$cause] . '“) zweimal in Folge – morgen gibt es einen Zusatzblock dazu.';
                }
            }
            if ($b['test_id'] === null && $total) {
                $pct = (int)round(($correct ?? 0) / max(1, $total) * 100);
                $msgs[] = "$correct/$total richtig ($pct %).";
            }
            if (!Db::value('SELECT id FROM d3_study_sessions WHERE block_id = ?', [$id])) {
                Db::run('INSERT INTO d3_study_sessions (started_at, minutes, subtest, item_id, block_id) VALUES (?,?,?,?,?)',
                    [now()->modify("-$used minutes")->format('Y-m-d H:i:s'), $used, $b['subtest'], $b['item_id'], $id]);
            }
        }
        self::updateDaily($b['day']);
        self::updateForecast();
        Habits::autoComplete($b['day']);
        return ['ok' => true, 'messages' => $msgs];
    }

    /** Themen-Landkarte + verteilte Wiederholung je Kapitel/Modul */
    private static function updateItem(int $itemId, ?int $correct, ?int $total, ?int $conf): void
    {
        $it = Db::one('SELECT * FROM d3_study_items WHERE id = ?', [$itemId]);
        if (!$it) return;
        $pct = $total ? ($correct ?? 0) / $total : null;
        $good = ($conf !== null && $conf >= 4) && ($pct === null || $pct >= 0.75);
        $bad = ($conf !== null && $conf <= 2) || ($pct !== null && $pct < 0.5);
        $status = $good ? 'sicher' : ($bad ? 'wiederholen' : 'in_arbeit');
        $interval = (int)$it['srs_interval'];
        $interval = $good ? max(3, (int)round(max(1, $interval) * 2.5)) : ($bad ? 1 : max(2, (int)round(max(1, $interval) * 1.5)));
        $interval = min(45, $interval);
        Db::run('UPDATE d3_study_items SET status = ?, confidence = COALESCE(?, confidence), srs_interval = ?, srs_due = ?, last_done = ? WHERE id = ?',
            [$it['status'] === 'entfaellt' ? 'entfaellt' : $status, $conf, $interval, now()->modify("+$interval days")->format('Y-m-d'), today(), $itemId]);
    }

    public static function setItemState(int $itemId, ?string $status, ?int $conf): void
    {
        if ($status !== null && !isset(Study::STATUS[$status])) throw new InvalidArgumentException('Unbekannter Status');
        Db::run('UPDATE d3_study_items SET status = COALESCE(?, status), confidence = COALESCE(?, confidence) WHERE id = ?', [$status, $conf !== null ? max(1, min(5, $conf)) : null, $itemId]);
    }

    // ------------------------------------------------------------------ Fehler-Log

    public static function logError(string $sub, ?int $itemId, string $label, string $ref, string $cause, string $note): void
    {
        Study::ensureTables();
        Db::run('INSERT INTO d3_study_errors (day, subtest, item_id, label, task_ref, cause, note, due) VALUES (?,?,?,?,?,?,?,?)',
            [today(), $sub, $itemId, $label, mb_substr($ref, 0, 80), isset(Study::CAUSES[$cause]) ? $cause : 'wissen', mb_substr($note, 0, 300), now()->modify('+1 day')->format('Y-m-d')]);
    }

    /** Wiederholung eines Fehlers: gekonnt → nächster Abstand, nicht gekonnt → morgen wieder */
    public static function reviewError(int $id, bool $ok): void
    {
        $e = Db::one('SELECT * FROM d3_study_errors WHERE id = ?', [$id]);
        if (!$e) throw new InvalidArgumentException('Eintrag nicht gefunden');
        $reps = $ok ? (int)$e['reps'] + 1 : 0;
        $resolved = $reps >= count(self::ERROR_STEPS) ? 1 : 0;
        $days = self::ERROR_STEPS[min($reps, count(self::ERROR_STEPS) - 1)];
        Db::run('UPDATE d3_study_errors SET reps = ?, resolved = ?, due = ? WHERE id = ?', [$reps, $resolved, now()->modify("+$days days")->format('Y-m-d'), $id]);
    }

    public static function reviewItem(int $id, int $conf): void
    {
        self::updateItem($id, null, null, max(1, min(5, $conf)));
    }

    public static function errors(bool $open = true): array
    {
        Study::ensureTables();
        return array_map(fn($e) => ['id' => (int)$e['id'], 'day' => $e['day'], 'subtest' => $e['subtest'], 'short' => Study::SUBTESTS[$e['subtest']][1] ?? $e['subtest'],
            'label' => $e['label'], 'ref' => $e['task_ref'], 'cause' => $e['cause'], 'note' => $e['note'], 'due' => $e['due'], 'reps' => (int)$e['reps'],
            'resolved' => (bool)$e['resolved'], 'item' => $e['title'] ?? null],
            Db::all('SELECT e.*, i.title FROM d3_study_errors e LEFT JOIN d3_study_items i ON i.id = e.item_id ' . ($open ? 'WHERE e.resolved = 0 ' : '') . 'ORDER BY e.due, e.id DESC LIMIT 300'));
    }

    /** „Heute fällig“: Fehler und Kapitel nach verteilter Wiederholung */
    public static function due(?string $day = null): array
    {
        Study::ensureTables();
        $day ??= today();
        $errs = array_values(array_filter(self::errors(true), fn($e) => $e['due'] <= $day));
        $items = array_map(fn($i) => Study::presentItem($i) + ['source' => $i['source_name'], 'label' => $i['label']],
            Db::all("SELECT i.*, s.name AS source_name, s.label FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id
                     WHERE i.srs_due IS NOT NULL AND i.srs_due <= ? AND i.status NOT IN ('entfaellt') ORDER BY i.srs_due LIMIT 30", [$day]));
        return ['errors' => $errs, 'items' => $items, 'count' => count($errs) + count($items)];
    }

    // ------------------------------------------------------------------ Lernscore „Lernkraft“ (0–100)

    public static function updateDaily(string $day): void
    {
        $plan = (float)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_study_blocks WHERE day = ? AND status <> 'verschoben'", [$day]);
        Db::run('INSERT INTO d3_study_daily (day, minutes, plan_minutes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE minutes = VALUES(minutes), plan_minutes = VALUES(plan_minutes)',
            [$day, self::minutesOn($day), $plan]);
        Db::run('UPDATE d3_study_daily SET score = ? WHERE day = ?', [self::score($day)['score'], $day]);
    }

    /**
     * Lernkraft = Regelmäßigkeit 30 % + Plan erfüllt 30 % + Wiederholungen erledigt 15 % + Trefferquote 25 % (jeweils letzte 14 Tage)
     */
    public static function score(string $day): array
    {
        $from = (new DateTimeImmutable($day))->modify('-13 days')->format('Y-m-d');
        $daily = Db::all('SELECT * FROM d3_study_daily WHERE day >= ? AND day <= ?', [$from, $day]);
        $activeDays = count(array_filter($daily, fn($d) => (float)$d['minutes'] >= 20));
        $plan = array_sum(array_column($daily, 'plan_minutes'));
        $done = array_sum(array_column($daily, 'minutes'));
        $reg = min(1.0, $activeDays / 12);
        $adh = $plan > 0 ? min(1.0, $done / $plan) : ($done > 0 ? 1.0 : 0.0);
        $dueOpen = (int)Db::value('SELECT COUNT(*) FROM d3_study_errors WHERE resolved = 0 AND due < ?', [$day]);
        $reviewed = (int)Db::value('SELECT COUNT(*) FROM d3_study_errors WHERE reps > 0 AND due >= ?', [$from]);
        $rev = ($dueOpen + $reviewed) ? $reviewed / ($dueOpen + $reviewed) : 1.0;
        $acc = Db::one("SELECT SUM(correct) c, SUM(total) t FROM d3_study_blocks WHERE status = 'erledigt' AND total > 0 AND day >= ? AND day <= ?", [$from, $day]);
        $hit = $acc && (int)$acc['t'] > 0 ? (int)$acc['c'] / (int)$acc['t'] : null;
        $parts = ['regelmaessigkeit' => $reg, 'plan' => $adh, 'wiederholung' => $rev] + ($hit !== null ? ['treffer' => $hit] : []);
        $w = ['regelmaessigkeit' => 0.30, 'plan' => 0.30, 'wiederholung' => 0.15, 'treffer' => 0.25];
        $sum = 0.0;
        $ws = 0.0;
        foreach ($parts as $k => $v) { $sum += $v * $w[$k]; $ws += $w[$k]; }
        return ['score' => $done > 0 || $plan > 0 ? (int)round($sum / $ws * 100) : null, 'parts' => array_map(fn($v) => (int)round($v * 100), $parts)];
    }

    // ------------------------------------------------------------------ Prognose (ehrlich, mit Bandbreite)

    /** Messwerte je Untertest: Tests (Original zählt voll, Nachbau 60 %) und Lernblöcke (30 %) */
    private static function measurements(): array
    {
        $out = array_fill_keys(array_keys(Study::SUBTESTS), []);
        foreach (Db::all("SELECT finished_at, result_json FROM d3_study_tests WHERE status = 'fertig'") as $t) {
            foreach ((array)(json_decode((string)$t['result_json'], true)['per_subtest'] ?? []) as $k => $r) {
                if (!isset($out[$k]) || !$r['total']) continue;
                $w = $r['label'] === 'original' ? 1.0 : ($r['label'] === 'gemischt' ? 0.8 : ($r['label'] === 'eigen' ? 0.9 : 0.6));
                $out[$k][] = ['day' => substr($t['finished_at'], 0, 10), 'p' => $r['correct'] / $r['total'], 'w' => $w * min(1.0, $r['total'] / 10), 'test' => true];
            }
        }
        foreach (Db::all("SELECT day, subtest, label, correct, total FROM d3_study_blocks WHERE status = 'erledigt' AND total > 0 AND test_id IS NULL") as $b) {
            if (!isset($out[$b['subtest']])) continue;
            $out[$b['subtest']][] = ['day' => $b['day'], 'p' => (int)$b['correct'] / (int)$b['total'], 'w' => ($b['label'] === 'original' ? 0.3 : 0.2) * min(1.0, (int)$b['total'] / 10), 'test' => false];
        }
        return $out;
    }

    public static function forecast(): array
    {
        Study::ensureTables();
        $prof = Study::profile();
        $testDay = new DateTimeImmutable($prof['test_date']);
        $weeksLeft = max(0.0, ($testDay->getTimestamp() - now()->getTimestamp()) / (7 * 86400));
        $mean = 0.0;
        $var = 0.0;
        $rows = [];
        $dataPoints = 0;
        foreach (self::measurements() as $k => $ms) {
            [$name, $short, $n] = Study::SUBTESTS[$k];
            $sw = 0.0;
            $sp = 0.0;
            foreach ($ms as $m) {
                $age = max(0, (now()->getTimestamp() - strtotime($m['day'])) / 86400);
                $w = $m['w'] * exp(-$age / 45);
                $sw += $w;
                $sp += $w * $m['p'];
            }
            $assumed = $sw < 0.2;
            $pNow = $assumed ? (self::CONF_PCT[(int)($prof['confidence'][$k] ?? 3)] ?? 0.55) : $sp / $sw;
            $dataPoints += count($ms);
            // Trend nur aus Tests (≥ 2), sonst vorsichtige Annahme
            $tests = array_values(array_filter($ms, fn($m) => $m['test']));
            $slope = null;
            if (count($tests) >= 2) {
                $xs = array_map(fn($m) => strtotime($m['day']) / (7 * 86400), $tests);
                $ys = array_column($tests, 'p');
                $mx = array_sum($xs) / count($xs);
                $my = array_sum($ys) / count($ys);
                $num = 0.0; $den = 0.0;
                foreach ($xs as $i => $x) { $num += ($x - $mx) * ($ys[$i] - $my); $den += ($x - $mx) ** 2; }
                $slope = $den > 0 ? max(-0.03, min(0.04, $num / $den)) : null;
            }
            $weekly = $slope ?? (Study::SUBTESTS[$k][4] === 'wissen' ? 0.01 : 0.005);
            $pEnd = max(0.05, min(0.95, $pNow + $weekly * $weeksLeft * 0.6)); // abnehmender Zuwachs
            $sdModel = 0.08 / sqrt($sw + 0.5) + 0.01 * sqrt($weeksLeft) + ($assumed ? 0.10 : 0.0);
            $mean += $n * $pEnd;
            $var += $n * $pEnd * (1 - $pEnd) + ($n * $sdModel) ** 2;
            $rows[$k] = ['short' => $short, 'name' => $name, 'tasks' => $n, 'now_pct' => (int)round($pNow * 100), 'end_pct' => (int)round($pEnd * 100),
                'expected' => round($n * $pEnd, 1), 'assumed' => $assumed, 'trend_per_week' => $slope !== null ? round($slope * 100, 1) : null,
                'points_per_hour' => round($n * (self::GAIN_PER_HOUR[$k] / 100) * max(0, 1 - $pEnd / 0.95), 2)];
        }
        $sd = sqrt($var);
        $low = (int)max(0, floor($mean - 1.28 * $sd));
        $high = (int)min(Study::TOTAL_TASKS, ceil($mean + 1.28 * $sd));
        $target = $prof['target_correct'];
        $status = $target === null ? 'kein_ziel' : ($low >= $target ? 'auf_kurs' : ($mean >= $target ? 'gefaehrdet' : 'ausser_kurs'));
        uasort($rows, fn($a, $b) => $b['points_per_hour'] <=> $a['points_per_hour']);
        $top = array_slice($rows, 0, 2, true);
        $actions = [];
        if (in_array($status, ['gefaehrdet', 'ausser_kurs'], true) && $weeksLeft > 0) {
            $gap = max(1, $target - $mean);
            $pph = max(0.05, array_sum(array_column($top, 'points_per_hour')) / max(1, count($top)));
            $extraH = (int)ceil($gap / $pph / max(1, $weeksLeft));
            $actions[] = "Plan B: +{$extraH} h pro Woche gezielt für " . implode(' und ', array_column($top, 'short')) . ' – dort bringt eine Lernstunde aktuell die meisten Punkte.';
            $actions[] = 'Mehr Originalaufgaben unter Zeitdruck statt Lesen; Fehler-Log täglich abarbeiten.';
            if ($status === 'ausser_kurs') $actions[] = 'Prüfen, ob ein späterer Testtermin (Herbst) realistischer ist – oder Wochenstunden deutlich erhöhen.';
        }
        $res = [
            'test_date' => $prof['test_date'], 'weeks_left' => round($weeksLeft, 1), 'target' => $target,
            'low' => $low, 'mid' => (int)round($mean), 'high' => $high, 'total' => Study::TOTAL_TASKS,
            'status' => $status, 'subtests' => $rows, 'actions' => $actions, 'data_points' => $dataPoints,
            'honesty' => $dataPoints < 5
                ? 'Noch sehr wenige Messwerte – die Prognose beruht teils auf deiner Selbsteinschätzung und ist entsprechend ungenau. Mach zuerst den Einstufungstest.'
                : 'Bandbreite = 80 % Wahrscheinlichkeit. Ein offizieller Testwert lässt sich erst berechnen, wenn es Normtabellen gibt (ab dem ersten Termin).',
        ];
        return $res;
    }

    public static function updateForecast(): void
    {
        $f = self::forecast();
        Db::run('INSERT INTO d3_study_daily (day, forecast_low, forecast_mid, forecast_high) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE forecast_low = VALUES(forecast_low), forecast_mid = VALUES(forecast_mid), forecast_high = VALUES(forecast_high)',
            [today(), $f['low'], $f['mid'], $f['high']]);
    }

    // ------------------------------------------------------------------ Auswertungen

    public static function review(string $from, string $to): array
    {
        $daily = Db::all('SELECT * FROM d3_study_daily WHERE day >= ? AND day <= ? ORDER BY day', [$from, $to]);
        $blocks = Db::all('SELECT * FROM d3_study_blocks WHERE day >= ? AND day <= ?', [$from, $to]);
        $per = [];
        foreach ($blocks as $b) {
            $k = $b['subtest'];
            $per[$k] ??= ['short' => Study::SUBTESTS[$k][1] ?? $k, 'plan_min' => 0, 'done_min' => 0, 'correct' => 0, 'total' => 0, 'original' => 0, 'nachbau' => 0];
            $per[$k]['plan_min'] += (int)$b['minutes'];
            if ($b['status'] === 'erledigt') {
                $per[$k]['done_min'] += (int)($b['used_min'] ?? $b['minutes']);
                $per[$k]['correct'] += (int)$b['correct'];
                $per[$k]['total'] += (int)$b['total'];
                if ($b['label'] === 'original') $per[$k]['original'] += (int)$b['total'];
                if ($b['label'] === 'nachbau') $per[$k]['nachbau'] += (int)$b['total'];
            }
        }
        foreach ($per as &$p) $p['pct'] = $p['total'] ? (int)round($p['correct'] / $p['total'] * 100) : null;
        unset($p);
        $plan = array_sum(array_column($daily, 'plan_minutes'));
        $done = array_sum(array_column($daily, 'minutes'));
        $orig = array_sum(array_column($per, 'original'));
        $nach = array_sum(array_column($per, 'nachbau'));
        $tips = [];
        if ($plan > 0 && $done < $plan * 0.8) $tips[] = 'Nur ' . (int)round($done / $plan * 100) . ' % der geplanten Lernzeit geschafft – lieber kürzere Blöcke, dafür regelmäßig.';
        if ($orig + $nach >= 20 && $orig < ($orig + $nach) * 0.3) $tips[] = 'Nur ' . (int)round($orig / ($orig + $nach) * 100) . ' % deiner Aufgaben waren Originale – mehr offizielle Aufgaben einplanen (Lernplattformen).';
        $causes = [];
        foreach (Db::all('SELECT cause, COUNT(*) c FROM d3_study_errors WHERE day >= ? AND day <= ? GROUP BY cause', [$from, $to]) as $r) $causes[$r['cause']] = (int)$r['c'];
        arsort($causes);
        if ($causes) {
            $top = array_key_first($causes);
            $tips[] = ['wissen' => 'Häufigste Fehlerursache: Wissen – Lücken gezielt im Kompendium/Lernvideos schließen, dann Aufgaben dazu.',
                'zeit' => 'Häufigste Fehlerursache: Zeit – mehr Blöcke mit Zeitdruck, schwierige Aufgaben überspringen und später zurückkommen.',
                'fluechtigkeit' => 'Häufigste Fehlerursache: Flüchtigkeit – Frage genau lesen, Antwort kurz gegenprüfen.',
                'taktik' => 'Häufigste Fehlerursache: Taktik – immer eine Antwort geben (falsche Antworten kosten nach bisherigen Infos keine Punkte), Zeit pro Untertest einteilen.'][$top];
        }
        return ['from' => $from, 'to' => $to, 'plan_min' => (int)round($plan), 'done_min' => (int)round($done), 'days' => $daily, 'per_subtest' => $per,
            'original_tasks' => $orig, 'nachbau_tasks' => $nach, 'causes' => $causes, 'tips' => $tips,
            'tests' => array_values(array_filter(StudyTest::list(), fn($t) => $t['finished_at'] && substr($t['finished_at'], 0, 10) >= $from && substr($t['finished_at'], 0, 10) <= $to))];
    }

    /** Zusammenhang Schlaf/Bereitschaft und Trefferquote, beste Tageszeit zum Lernen */
    public static function bodyLink(): array
    {
        $rows = Db::all("SELECT day, SUM(correct) c, SUM(total) t FROM d3_study_blocks WHERE status = 'erledigt' AND total > 0 GROUP BY day");
        $pts = [];
        foreach ($rows as $r) {
            $v = Aggregator::dayValues($r['day']);
            $ready = Db::value('SELECT readiness FROM d3_decisions WHERE day = ?', [$r['day']]);
            $pts[] = ['day' => $r['day'], 'pct' => (int)$r['c'] / (int)$r['t'] * 100, 'sleep' => isset($v['sleep_min']) ? $v['sleep_min'] / 60 : null, 'ready' => $ready !== null ? (int)$ready : null];
        }
        $corr = function (string $key) use ($pts): ?array {
            $p = array_values(array_filter($pts, fn($x) => $x[$key] !== null));
            if (count($p) < 8) return null;
            $x = array_column($p, $key);
            $y = array_column($p, 'pct');
            $mx = array_sum($x) / count($x); $my = array_sum($y) / count($y);
            $sxy = 0; $sxx = 0; $syy = 0;
            foreach ($x as $i => $xi) { $sxy += ($xi - $mx) * ($y[$i] - $my); $sxx += ($xi - $mx) ** 2; $syy += ($y[$i] - $my) ** 2; }
            return $sxx > 0 && $syy > 0 ? ['r' => round($sxy / sqrt($sxx * $syy), 2), 'n' => count($p)] : null;
        };
        $sleepLow = array_filter($pts, fn($x) => $x['sleep'] !== null && $x['sleep'] < 6.5);
        $sleepOk = array_filter($pts, fn($x) => $x['sleep'] !== null && $x['sleep'] >= 7);
        $avg = fn($a) => $a ? (int)round(array_sum(array_column($a, 'pct')) / count($a)) : null;
        // Beste Tageszeit: Trefferquote nach Startzeit der Blöcke
        $slots = ['morgens (bis 12 Uhr)' => [0, 12], 'nachmittags (12–17 Uhr)' => [12, 17], 'abends (ab 17 Uhr)' => [17, 24]];
        $bySlot = [];
        foreach (Db::all("SELECT start_time, correct, total FROM d3_study_blocks WHERE status = 'erledigt' AND total > 0 AND start_time IS NOT NULL") as $b) {
            $h = (int)substr($b['start_time'], 0, 2);
            foreach ($slots as $name => [$a, $z]) {
                if ($h >= $a && $h < $z) { $bySlot[$name]['c'] = ($bySlot[$name]['c'] ?? 0) + (int)$b['correct']; $bySlot[$name]['t'] = ($bySlot[$name]['t'] ?? 0) + (int)$b['total']; }
            }
        }
        $slotPct = [];
        foreach ($bySlot as $n => $v) if ($v['t'] >= 20) $slotPct[$n] = (int)round($v['c'] / $v['t'] * 100);
        arsort($slotPct);
        return [
            'sleep' => $corr('sleep'), 'readiness' => $corr('ready'),
            'after_short_sleep' => $avg($sleepLow), 'after_good_sleep' => $avg($sleepOk),
            'best_time' => $slotPct ? array_key_first($slotPct) : null, 'slots' => $slotPct, 'points' => count($pts),
            'note' => count($pts) < 8 ? 'Noch zu wenige Lerntage mit Ergebnissen (mind. 8) – Zusammenhänge folgen.' : '',
        ];
    }

    /** Anteil Original vs. Nachbau und Lücken bei den Originalen */
    public static function originalCheck(): array
    {
        $pool = StudyTest::pool();
        $f = Db::one("SELECT SUM(CASE WHEN label='original' THEN total ELSE 0 END) o, SUM(CASE WHEN label='nachbau' THEN total ELSE 0 END) n
                      FROM d3_study_blocks WHERE status = 'erledigt' AND day >= ?", [now()->modify('-28 days')->format('Y-m-d')]);
        $o = (int)($f['o'] ?? 0);
        $n = (int)($f['n'] ?? 0);
        $warn = [];
        if ($o + $n >= 30 && $o < ($o + $n) * 0.3) $warn[] = "Letzte 4 Wochen nur $o von " . ($o + $n) . ' Aufgaben aus Originalen – mehr offizielle Aufgaben einplanen.';
        foreach ($pool as $k => $p) {
            if ($p['original_free'] + $p['original_reserved'] + $p['original_used'] === 0) {
                $warn[] = (Study::SUBTESTS[$k][1]) . ': noch keine Originalaufgaben eingetragen (Anzahl bei den Quellen ergänzen).';
            } elseif ($p['original_used'] === 0 && $p['original_free'] > 0 && $k !== 'fl') {
                $warn[] = Study::SUBTESTS[$k][1] . ': ' . $p['original_free'] . ' freie Originale noch ungenutzt.';
            }
        }
        return ['original_tasks_28d' => $o, 'nachbau_tasks_28d' => $n, 'pool' => $pool, 'warnings' => $warn];
    }
}
