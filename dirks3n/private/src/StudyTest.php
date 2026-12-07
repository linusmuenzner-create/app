<?php
declare(strict_types=1);

/**
 * Tests: Einstufung, Kurztest (90 min) und Probedurchlauf (298 min).
 * Die App stellt NUR aus echten Quellen zusammen (Aufgabennummern aus deiner Material-Struktur),
 * stoppt die Zeit, ist dein Antwortbogen und wertet aus. Originale werden nie doppelt vergeben.
 */
final class StudyTest
{
    /** Zusammenstellung je Testart: Untertest => Aufgaben (Zeit nach TMSnat-Format anteilig) */
    public const PLANS = [
        'einstufung1h' => ['nw' => 8, 'mng' => 3, 'qfp' => 3, 'fl' => 20, 'tv' => 3, 'dt' => 3, 'aps' => 3],   // ca. 60 min, alle 7 Untertests
        'einstufung' => ['nw' => 20, 'mng' => 10, 'qfp' => 10, 'fl' => 20, 'tv' => 10, 'dt' => 10, 'aps' => 8],
        'kurz' => ['nw' => 12, 'mng' => 6, 'qfp' => 6, 'tv' => 6, 'dt' => 6, 'aps' => 8],
        'simulation' => ['nw' => 40, 'mng' => 20, 'qfp' => 20, 'fl' => 20, 'tv' => 20, 'dt' => 20, 'aps' => 16],
    ];
    public const NAMES = ['einstufung90' => 'Einstufungstest (90 min, in der App)', 'einstufung1h' => 'Einstufungstest (ca. 1 h)', 'einstufung' => 'Einstufungstest (lang, ca. 2,5 h)', 'kurz' => 'Kurztest (90 min)', 'simulation' => 'Probedurchlauf (298 min)'];
    private const TEST_KINDS = ['aufgaben', 'probetest', 'simulation'];

    // ------------------------------------------------------------------ Originale verwalten

    /**
     * Für die 3 Probedurchläufe am Ende werden Originale zurückgehalten (aus Quellen mit „für Probedurchläufe reservieren“).
     * Was darüber hinausgeht, darf für Einstufung, Kurztests und Lernblöcke genutzt werden.
     */
    public static function reserveForSimulations(): void
    {
        Study::ensureTables();
        Db::run('UPDATE d3_study_items SET reserved = 0');
        foreach (self::PLANS['simulation'] as $sub => $n) {
            $rows = Db::all("SELECT i.id, i.task_count, s.reserve_sim FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id
                             WHERE s.label = 'original' AND s.active = 1 AND i.subtest = ? AND i.kind IN ('aufgaben','probetest','simulation') AND i.task_count > 0
                             ORDER BY s.reserve_sim DESC, s.sort DESC, i.sort DESC, i.id DESC", [$sub]);
            $totalFree = array_sum(array_map(fn($r) => self::freeCount((int)$r['id'], (int)$r['task_count']), $rows));
            $fromFlagged = array_sum(array_map(fn($r) => (int)$r['reserve_sim'] ? self::freeCount((int)$r['id'], (int)$r['task_count']) : 0, $rows));
            // Ziel: 3 Probedurchläufe. Ohne eigens reservierte Bücher höchstens 60 % zurückhalten, damit Einstufung/Kurztests Originale behalten.
            $need = min(3 * $n, max($fromFlagged, (int)floor($totalFree * 0.6)));
            $have = 0;
            foreach ($rows as $r) {
                if ($have >= $need) break;
                $free = self::freeCount((int)$r['id'], (int)$r['task_count']);
                if ($free <= 0) continue;
                Db::run('UPDATE d3_study_items SET reserved = 1 WHERE id = ?', [$r['id']]);
                $have += $free;
            }
        }
    }

    private static function nextFree(int $itemId): int
    {
        return (int)Db::value('SELECT COALESCE(MAX(to_no), 0) + 1 FROM d3_study_usage WHERE item_id = ?', [$itemId]);
    }

    private static function freeCount(int $itemId, int $total): int
    {
        return max(0, $total - self::nextFree($itemId) + 1);
    }

    /** Freie Aufgaben je Untertest und Label (für Anzeige und Warnungen) */
    public static function pool(): array
    {
        Study::ensureTables();
        $out = [];
        foreach (Study::SUBTESTS as $k => $s) $out[$k] = ['original_free' => 0, 'original_reserved' => 0, 'original_used' => 0, 'nachbau_free' => 0];
        foreach (Db::all("SELECT i.*, s.label FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id WHERE s.active = 1 AND i.task_count > 0 AND i.kind IN ('aufgaben','probetest','simulation')") as $r) {
            if (!isset($out[$r['subtest']])) continue;
            $free = self::freeCount((int)$r['id'], (int)$r['task_count']);
            $used = (int)$r['task_count'] - $free;
            if ($r['label'] === 'original') {
                $out[$r['subtest']][(int)$r['reserved'] ? 'original_reserved' : 'original_free'] += $free;
                $out[$r['subtest']]['original_used'] += $used;
            } else {
                $out[$r['subtest']]['nachbau_free'] += $free;
            }
        }
        return $out;
    }

    /**
     * Aufgaben zuteilen. $mode: 'original' (nur freie, nicht reservierte Originale), 'sim' (reservierte zuerst, dann freie Originale),
     * 'nachbau'. Fakten lernen nur als ganzer Satz.
     * @return array{segments:array, got:int}
     */
    private static function allocate(string $sub, int $n, string $mode, bool $commit, ?int $testId = null, ?int $blockId = null): array
    {
        $label = $mode === 'nachbau' ? 'nachbau' : 'original';
        $order = $mode === 'sim' ? 'i.reserved DESC,' : '';
        $rows = Db::all("SELECT i.*, s.name AS source_name, s.link FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id
                         WHERE s.label = ? AND s.active = 1 AND i.subtest = ? AND i.task_count > 0 AND i.kind IN ('aufgaben','probetest','simulation')
                           AND i.status <> 'entfaellt' " . ($mode === 'original' ? 'AND i.reserved = 0 ' : '') . "
                         ORDER BY $order s.sort, i.sort, i.id", [$label, $sub]);
        $segments = [];
        $got = 0;
        foreach ($rows as $r) {
            if ($got >= $n) break;
            $from = self::nextFree((int)$r['id']);
            $free = (int)$r['task_count'] - $from + 1;
            if ($free <= 0) continue;
            if ($sub === 'fl' && $from > 1) continue; // Fakten-Sätze nur vollständig
            $take = $sub === 'fl' ? (int)$r['task_count'] : min($free, $n - $got);
            $seg = ['item_id' => (int)$r['id'], 'source' => $r['source_name'], 'title' => $r['title'], 'link' => $r['link'], 'label' => $label,
                'from' => $from, 'to' => $from + $take - 1];
            $segments[] = $seg;
            $got += $take;
            if ($commit) {
                Db::run('INSERT INTO d3_study_usage (item_id, from_no, to_no, test_id, block_id) VALUES (?,?,?,?,?)', [$r['id'], $seg['from'], $seg['to'], $testId, $blockId]);
            }
            if ($sub === 'fl') break;
        }
        return ['segments' => $segments, 'got' => $got];
    }

    /** Aufgaben für einen Lernblock vergeben (z. B. „Original, TV, Aufgaben 7–12“) */
    public static function allocateForBlock(int $blockId, string $sub, int $n, bool $original): ?array
    {
        $a = self::allocate($sub, $n, $original ? 'original' : 'nachbau', false);
        if (!$a['segments']) return null;
        $seg = $a['segments'][0];
        $seg['to'] = min($seg['to'], $seg['from'] + $n - 1);
        Db::run('INSERT INTO d3_study_usage (item_id, from_no, to_no, block_id) VALUES (?,?,?,?)', [$seg['item_id'], $seg['from'], $seg['to'], $blockId]);
        return $seg;
    }

    // ------------------------------------------------------------------ Test anlegen

    /** Vorschau ohne Vergabe: Was ginge, was fehlt? */
    public static function preview(string $kind): array
    {
        return self::compose($kind, false);
    }

    public static function create(string $kind, ?string $day = null): array
    {
        if (!isset(self::PLANS[$kind])) throw new InvalidArgumentException('Unbekannte Testart');
        $p = self::compose($kind, false);
        if (!array_filter($p['parts'], fn($x) => $x['segments'])) {
            throw new InvalidArgumentException('Keine passenden Aufgaben eingetragen. Bitte zuerst bei den Quellen die Aufgabensets mit Anzahl eintragen.');
        }
        Db::run('INSERT INTO d3_study_tests (kind, planned_day, parts_json) VALUES (?,?,?)', [$kind, $day ?: today(), '[]']);
        $id = (int)Db::pdo()->lastInsertId();
        $p = self::compose($kind, true, $id);
        Db::run('UPDATE d3_study_tests SET parts_json = ? WHERE id = ?', [json_encode($p['parts'], JSON_UNESCAPED_UNICODE), $id]);
        return self::get($id);
    }

    private static function compose(string $kind, bool $commit, ?int $testId = null): array
    {
        Study::ensureTables();
        $parts = [];
        $warnings = [];
        $no = 0;
        foreach (self::PLANS[$kind] as $sub => $n) {
            [$name, $short, $fullN, $fullMin] = Study::SUBTESTS[$sub];
            $origOnly = $kind !== 'simulation';
            $a = self::allocate($sub, $n, $kind === 'simulation' ? 'sim' : 'original', $commit, $testId);
            $label = 'original';
            if ($a['got'] < $n && $kind === 'simulation') {
                // Probedurchlauf: fehlende Originale durch Nachbau ergänzen (klar markiert)
                $b = self::allocate($sub, $n - $a['got'], 'nachbau', $commit, $testId);
                if ($b['segments']) {
                    $a['segments'] = array_merge($a['segments'], $b['segments']);
                    $a['got'] += $b['got'];
                    $label = $a['got'] - $b['got'] > 0 ? 'gemischt' : 'nachbau';
                    $warnings[] = "$short: nicht genug Originale – " . $b['got'] . ' Aufgaben aus Nachbau.';
                }
            }
            $extra = null;
            if ($a['got'] < $n && $origOnly) {
                $b = self::allocate($sub, $n - $a['got'], 'nachbau', false);
                $warnings[] = $a['got'] === 0
                    ? "$short: keine freien Originale – " . ($b['segments'] ? 'nur Nachbau verfügbar (wird getrennt ausgewertet).' : 'auch kein Nachbau eingetragen.')
                    : "$short: nur {$a['got']} von $n Originalen frei" . ($b['segments'] ? ' – Rest als Nachbau (eigener Teil, getrennt ausgewertet).' : '.');
                if ($b['segments']) {
                    if ($commit) $b = self::allocate($sub, $n - $a['got'], 'nachbau', true, $testId);
                    if ($a['got'] === 0) { $a = $b; $label = 'nachbau'; }
                    else $extra = $b;
                }
            }
            if (!$a['segments']) {
                $parts[] = ['no' => ++$no, 'subtest' => $sub, 'name' => $name, 'short' => $short, 'tasks' => 0, 'minutes' => 0, 'label' => 'fehlt', 'segments' => [], 'instruction' => 'Keine Aufgaben verfügbar.'];
                continue;
            }
            $got = $sub === 'fl' ? $a['got'] : min($a['got'], $n);
            $minutes = $sub === 'fl' ? 13.0 : round($got * $fullMin / $fullN, 1);
            $parts[] = [
                'no' => ++$no, 'subtest' => $sub, 'name' => $name, 'short' => $short, 'tasks' => $got, 'minutes' => $minutes, 'label' => $label,
                'segments' => $a['segments'],
                'instruction' => implode(' + ', array_map(fn($s) => "{$s['source']} – {$s['title']}, Aufgaben {$s['from']}–{$s['to']}", $a['segments']))
                    . ($sub === 'fl' ? ' (6 min einprägen, dann 7 min beantworten)' : ''),
            ];
            if ($extra && $extra['got'] > 0 && $sub !== 'fl') {
                $parts[] = ['no' => ++$no, 'subtest' => $sub, 'name' => $name, 'short' => $short, 'tasks' => $extra['got'], 'minutes' => round($extra['got'] * $fullMin / $fullN, 1),
                    'label' => 'nachbau', 'segments' => $extra['segments'],
                    'instruction' => implode(' + ', array_map(fn($s) => "{$s['source']} – {$s['title']}, Aufgaben {$s['from']}–{$s['to']}", $extra['segments'])) . ' (Nachbau – zählt getrennt)'];
            }
        }
        return ['kind' => $kind, 'parts' => $parts, 'warnings' => $warnings,
            'minutes' => round(array_sum(array_column($parts, 'minutes'))), 'tasks' => array_sum(array_column($parts, 'tasks'))];
    }

    // ------------------------------------------------------------------ Durchführen

    public static function get(int $id): array
    {
        $t = Db::one('SELECT * FROM d3_study_tests WHERE id = ?', [$id]);
        if (!$t) throw new InvalidArgumentException('Test nicht gefunden');
        $answers = [];
        foreach (Db::all('SELECT * FROM d3_study_answers WHERE test_id = ? ORDER BY part_no, task_no', [$id]) as $a) {
            $answers[$a['part_no']][$a['task_no']] = ['answer' => $a['answer'], 'correct' => $a['correct'] !== null ? (int)$a['correct'] : null,
                'seconds' => $a['seconds'] !== null ? (int)$a['seconds'] : null, 'flagged' => (bool)$a['flagged'], 'cause' => $a['cause']];
        }
        return ['id' => (int)$t['id'], 'kind' => $t['kind'], 'name' => self::NAMES[$t['kind']], 'status' => $t['status'], 'planned_day' => $t['planned_day'],
            'parts' => json_decode((string)$t['parts_json'], true) ?: [], 'answers' => $answers,
            'result' => $t['result_json'] ? json_decode((string)$t['result_json'], true) : null,
            'started_at' => $t['started_at'], 'finished_at' => $t['finished_at'], 'causes' => Study::CAUSES];
    }

    /** Antwortbogen: eine Aufgabe speichern */
    public static function answer(int $id, int $part, int $task, array $in): void
    {
        $t = self::get($id);
        $p = $t['parts'][$part - 1] ?? null;
        if (!$p || $task < 1 || $task > $p['tasks']) throw new InvalidArgumentException('Aufgabe gibt es nicht');
        if ($t['status'] === 'geplant') Db::run("UPDATE d3_study_tests SET status = 'laeuft', started_at = NOW() WHERE id = ?", [$id]);
        $ans = isset($in['answer']) && preg_match('/^[A-E]$/', (string)$in['answer']) ? $in['answer'] : null;
        $correct = array_key_exists('correct', $in) ? ($in['correct'] === null ? null : (int)(bool)$in['correct']) : null;
        Db::run('INSERT INTO d3_study_answers (test_id, part_no, task_no, subtest, answer, correct, seconds, flagged, cause) VALUES (?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE answer = COALESCE(VALUES(answer), answer), correct = IF(?, VALUES(correct), correct),
                   seconds = COALESCE(VALUES(seconds), seconds), flagged = IF(?, VALUES(flagged), flagged), cause = IF(?, VALUES(cause), cause)',
            [$id, $part, $task, $p['subtest'], $ans, $correct, isset($in['seconds']) ? max(0, min(3600, (int)$in['seconds'])) : null,
             !empty($in['flagged']) ? 1 : 0, isset(Study::CAUSES[$in['cause'] ?? '']) ? $in['cause'] : '',
             array_key_exists('correct', $in) ? 1 : 0, array_key_exists('flagged', $in) ? 1 : 0, array_key_exists('cause', $in) ? 1 : 0]);
    }

    /**
     * Lösungsschlüssel eines Teils eintragen (z. B. "BDAEC…" aus der Musterlösung) → richtig/falsch automatisch.
     * Der Schlüssel wird NICHT gespeichert, nur dein Ergebnis.
     */
    public static function applyKey(int $id, int $part, string $key): array
    {
        $t = self::get($id);
        $p = $t['parts'][$part - 1] ?? null;
        if (!$p) throw new InvalidArgumentException('Teil gibt es nicht');
        $key = strtoupper(preg_replace('/[^A-Ea-e]/', '', $key));
        if (strlen($key) !== (int)$p['tasks']) throw new InvalidArgumentException("Bitte genau {$p['tasks']} Buchstaben (A–E) eingeben – erhalten: " . strlen($key));
        for ($i = 1; $i <= $p['tasks']; $i++) {
            $given = $t['answers'][$part][$i]['answer'] ?? null;
            self::answer($id, $part, $i, ['correct' => $given !== null && $given === $key[$i - 1] ? 1 : 0]);
        }
        return self::get($id);
    }

    /** Auswertung: Punkte, Zeit pro Aufgabe, Fehler pro Untertest und Ursache, Vergleich zum letzten Test */
    public static function finish(int $id): array
    {
        $t = self::get($id);
        $per = [];
        $causes = array_fill_keys(array_keys(Study::CAUSES), 0);
        foreach ($t['parts'] as $p) {
            if (!$p['tasks']) continue;
            $rows = $t['answers'][$p['no']] ?? [];
            $correct = 0;
            $open = 0;
            $secs = [];
            for ($i = 1; $i <= $p['tasks']; $i++) {
                $a = $rows[$i] ?? null;
                if (!$a || $a['correct'] === null) { $open++; continue; }
                $correct += $a['correct'];
                if ($a['seconds']) $secs[] = $a['seconds'];
                if (!$a['correct']) {
                    $cause = $a['cause'] ?: ($a['answer'] === null ? 'zeit' : 'wissen');
                    $causes[$cause] = ($causes[$cause] ?? 0) + 1;
                    StudyTrack::logError($p['subtest'], $p['segments'][0]['item_id'] ?? null, $p['label'], $p['short'] . ' Aufgabe ' . $i . ' (' . self::NAMES[$t['kind']] . ')', $cause, '');
                }
            }
            if ($open === $p['tasks']) continue;
            $per[$p['subtest']] = [
                'name' => $p['name'], 'short' => $p['short'], 'label' => $p['label'], 'correct' => $correct, 'total' => $p['tasks'],
                'pct' => (int)round($correct / $p['tasks'] * 100), 'open' => $open,
                'sec_per_task' => $secs ? (int)round(array_sum($secs) / count($secs)) : null, 'target_sec' => (int)round(Study::secPerTask($p['subtest'])),
            ];
            foreach ($p['segments'] as $s) Db::run('UPDATE d3_study_items SET last_done = ? WHERE id = ?', [today(), $s['item_id']]);
        }
        if (!$per) throw new InvalidArgumentException('Bitte zuerst richtig/falsch eintragen (oder den Lösungsschlüssel).');
        $orig = array_filter($per, fn($x) => $x['label'] === 'original');
        $sumC = fn($a) => array_sum(array_column($a, 'correct'));
        $sumT = fn($a) => array_sum(array_column($a, 'total'));
        $prev = Db::one("SELECT result_json FROM d3_study_tests WHERE status = 'fertig' AND id <> ? AND kind IN ('einstufung90','einstufung1h','einstufung','kurz','simulation') ORDER BY finished_at DESC LIMIT 1", [$id]);
        $prevRes = $prev ? json_decode((string)$prev['result_json'], true) : null;
        $result = [
            'per_subtest' => $per, 'causes' => $causes,
            'original_pct' => $orig ? (int)round($sumC($orig) / $sumT($orig) * 100) : null,
            'nachbau_pct' => count($orig) < count($per) ? (int)round($sumC(array_diff_key($per, $orig)) / $sumT(array_diff_key($per, $orig)) * 100) : null,
            'correct' => $sumC($per), 'total' => $sumT($per),
            'compare' => $prevRes ? array_filter(array_map(fn($k, $x) => isset($prevRes['per_subtest'][$k]) ? ['subtest' => $x['short'], 'before' => $prevRes['per_subtest'][$k]['pct'], 'now' => $x['pct']] : null, array_keys($per), $per)) : [],
        ];
        $result['strengths'] = array_values(array_map(fn($x) => $x['short'], array_filter($per, fn($x) => $x['pct'] >= 70)));
        $result['weaknesses'] = array_values(array_map(fn($x) => $x['short'], array_filter($per, fn($x) => $x['pct'] < 55)));
        Db::run("UPDATE d3_study_tests SET status = 'fertig', finished_at = NOW(), result_json = ? WHERE id = ?", [json_encode($result, JSON_UNESCAPED_UNICODE), $id]);
        Db::run("UPDATE d3_study_blocks SET status = 'erledigt', done_at = NOW(), correct = ?, total = ? WHERE test_id = ?", [$result['correct'], $result['total'], $id]);
        StudyTrack::updateForecast();
        if (in_array($t['kind'], ['einstufung1h', 'einstufung'], true)) self::afterPlacement();
        return self::get($id);
    }

    // ------------------------------------------------------------------ Einstufung (Pflicht vor allem anderen)

    /** Fertig = ein abgeschlossener Einstufungstest (der kurze oder der alte lange zählt) */
    public static function placementDone(): bool
    {
        Study::ensureTables();
        return (int)Db::value("SELECT COUNT(*) FROM d3_study_tests WHERE status = 'fertig' AND kind IN ('einstufung90','einstufung1h','einstufung')") > 0;
    }

    public static function placement(): array
    {
        Study::ensureTables();
        $done = Db::one("SELECT id, kind, finished_at, result_json FROM d3_study_tests WHERE status = 'fertig' AND kind IN ('einstufung90','einstufung1h','einstufung') ORDER BY finished_at DESC LIMIT 1");
        $open = Db::one("SELECT id, kind FROM d3_study_tests WHERE status <> 'fertig' AND kind IN ('einstufung1h','einstufung') ORDER BY id DESC LIMIT 1");
        $r = $done ? json_decode((string)$done['result_json'], true) : null;
        return [
            'done' => (bool)$done,
            'test_id' => $done ? (int)$done['id'] : null,
            'kind' => $done['kind'] ?? null,
            'finished_at' => $done['finished_at'] ?? null,
            'pct' => $r ? (int)round($r['correct'] / max(1, $r['total']) * 100) : null,
            'strengths' => $r['strengths'] ?? [], 'weaknesses' => $r['weaknesses'] ?? [],
            'open_id' => $open ? (int)$open['id'] : null,
            'preview' => $done ? null : self::preview('einstufung1h'),
        ];
    }

    public static function afterPlacementPublic(): void
    {
        self::afterPlacement();
    }

    /** Nach der Einstufung plant der Coach die Lernwoche aus den Ergebnissen (Schwächen zuerst) */
    private static function afterPlacement(): void
    {
        try {
            $mon = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
            $has = (int)Db::value("SELECT COUNT(*) FROM d3_study_blocks WHERE day >= ? AND day <= ? AND kind NOT IN ('test','minimum','zusatz')", [today(), (new DateTimeImmutable($mon))->modify('+6 days')->format('Y-m-d')]);
            if (!$has && Study::profile()['onboarding_done']) StudyPlan::generateWeek($mon, null, true);
            Notify::add('study', 'Einstufung ausgewertet', 'Dein Lernplan richtet sich jetzt nach deinen Ergebnissen.', '#/lernen', false);
        } catch (Throwable $e) {
            app_log('Lernplan nach Einstufung: ' . $e->getMessage());
        }
    }

    public static function cancel(int $id): void
    {
        $t = Db::one('SELECT status FROM d3_study_tests WHERE id = ?', [$id]);
        if (!$t || $t['status'] === 'fertig') throw new InvalidArgumentException('Fertige Tests können nicht verworfen werden');
        if ((int)Db::value('SELECT COUNT(*) FROM d3_study_answers WHERE test_id = ?', [$id])) throw new InvalidArgumentException('Du hast schon Antworten eingetragen – bitte den Test abschließen.');
        Db::run('DELETE FROM d3_study_usage WHERE test_id = ?', [$id]);   // Aufgaben wieder frei
        Db::run('DELETE FROM d3_study_tests WHERE id = ?', [$id]);
        Db::run("UPDATE d3_study_blocks SET status = 'ausgelassen', reason = 'Test verworfen' WHERE test_id = ?", [$id]);
    }

    public static function list(): array
    {
        Study::ensureTables();
        return array_map(function ($t) {
            $r = $t['result_json'] ? json_decode((string)$t['result_json'], true) : null;
            $parts = json_decode((string)$t['parts_json'], true) ?: [];
            return ['id' => (int)$t['id'], 'kind' => $t['kind'], 'name' => self::NAMES[$t['kind']], 'status' => $t['status'], 'planned_day' => $t['planned_day'],
                'finished_at' => $t['finished_at'], 'minutes' => round(array_sum(array_column($parts, 'minutes'))), 'tasks' => array_sum(array_column($parts, 'tasks')),
                'labels' => array_values(array_unique(array_column($parts, 'label'))),
                'pct' => $r ? (int)round($r['correct'] / max(1, $r['total']) * 100) : null, 'original_pct' => $r['original_pct'] ?? null,
                'per_subtest' => $r ? array_map(fn($x) => $x['pct'], $r['per_subtest']) : null];
        }, Db::all('SELECT * FROM d3_study_tests ORDER BY COALESCE(finished_at, planned_day) DESC, id DESC LIMIT 60'));
    }
}
