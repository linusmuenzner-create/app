<?php
declare(strict_types=1);

/**
 * Testsammlung der Lernphase: deine echten Fotos (Bio S. 10/11) laufen durch die ganze Kette
 * (Seitenzahl → Analyse → Lückenprüfung → Karten/Übungsfragen → Prüfung) und werden mit der Erwartung verglichen:
 * Seiten 10/11, Relevanz hoch, genau 3 Lernziele wörtlich, mindestens 3 Karten je Lernziel.
 * Alles läuft in einer Transaktion und wird danach zurückgesetzt. Kostet etwa 5–6 Gemini-Anfragen.
 */
final class NwKorpus
{
    public static function expected(): array
    {
        return (array)json_decode((string)file_get_contents(D3_PRIVATE . '/tests/nw_korpus/expected.json'), true);
    }

    public static function last(): ?array
    {
        return Settings::get('nw_korpus_last');
    }

    public static function run(bool $live = true): array
    {
        if (!Gemini::configured()) throw new RuntimeException('Kein Gemini-Schlüssel in config.php.');
        if (!Gemini::available()) throw new RuntimeException(Gemini::unavailableReason());
        $exp = self::expected();
        $dir = D3_PRIVATE . '/tests/nw_korpus';
        $started = microtime(true);
        $got = ['pages' => [], 'goals' => [], 'operators' => [], 'relevance' => null, 'items' => 0, 'coverage' => null, 'cards' => 0, 'cards_per_goal' => [], 'questions_ok' => 0, 'manual_pages' => [], 'notes' => []];
        $uploadId = 0;
        Db::begin();
        try {
            $st = (array)Settings::get('nw', []); $st['free_tier_ok'] = true; $st['keep_photos'] = 'bis_pruefung'; Settings::set('nw', $st);
            $unitId = (int)Db::value("SELECT u.id FROM d3_nw_units u JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE u.title LIKE '%ersten Zellen%' AND s.skey LIKE 'bio%' ORDER BY u.active DESC LIMIT 1");
            if (!$unitId) {
                Db::run("INSERT INTO d3_nw_subjects (skey, name, book, sort) VALUES ('korpus-bio', 'Biologie', 'Testsammlung', 99) ON DUPLICATE KEY UPDATE name = name");
                $sid = (int)Db::value("SELECT id FROM d3_nw_subjects WHERE skey = 'korpus-bio'");
                Db::run("INSERT INTO d3_nw_chapters (subject_id, nr, title, page_from, page_to, sort) VALUES (?, 'K2', 'Die menschliche Zelle', 10, 11, 1)", [$sid]);
                $cid = (int)Db::pdo()->lastInsertId();
                Db::run("INSERT INTO d3_nw_units (ukey, subject_id, chapter_id, title, page_from, page_to, sort, active) VALUES (?,?,?, '2.1 Die ersten Zellen', 10, 11, 1, 0)", [sha1('korpus' . microtime()), $sid, $cid]);
                $unitId = (int)Db::pdo()->lastInsertId();
            }
            // Relevanz für den Test zurücksetzen, damit sie wirklich vom Foto kommt
            Db::run("UPDATE d3_nw_chapters c JOIN d3_nw_units u ON u.chapter_id = c.id SET c.relevance = NULL, c.relevance_src = '' WHERE u.id = ?", [$unitId]);
            Db::run('DELETE FROM d3_nw_goals WHERE unit_id = ?', [$unitId]);
            Db::run('DELETE FROM d3_nw_cards WHERE unit_id = ?', [$unitId]);
            Db::run('DELETE FROM d3_nw_questions WHERE unit_id = ?', [$unitId]);
            Db::run("INSERT INTO d3_nw_uploads (day, units_json, expected_from, expected_to, status) VALUES (?,?,?,?, 'lesen')", [today(), json_encode([$unitId]), (int)$exp['page_from'], (int)$exp['page_to']]);
            $uploadId = (int)Db::pdo()->lastInsertId();
            foreach ($exp['photos'] as $i => $ph) {
                $name = 'korpus_' . $i . '.jpg';
                copy($dir . '/' . $ph['file'], NwUpload::dir($uploadId) . '/' . $name);
                Db::run("INSERT INTO d3_nw_pages (upload_id, seq, file, sha1, bytes, status) VALUES (?,?,?,?,?, 'neu')", [$uploadId, $i + 1, $name, sha1_file($dir . '/' . $ph['file']), filesize($dir . '/' . $ph['file'])]);
            }
            NwUpload::process(50.0, $uploadId);
            foreach (NwUpload::pages($uploadId) as $i => $p) {
                $got['pages'][] = $p['page'];
                if ($p['page'] === null) {   // wie du in der App: Seitenzahl eintragen
                    NwUpload::setPage($p['id'], (int)$exp['photos'][$i]['page']);
                    $got['manual_pages'][] = (int)$exp['photos'][$i]['page'];
                }
            }
            NwUpload::confirm($uploadId, true);
            for ($k = 0; $k < 8; $k++) {
                $s = NwAnalysis::status($uploadId);
                if (in_array($s['status'], ['fertig', 'fehler'], true) || microtime(true) - $started > 100) break;
                Db::run('UPDATE d3_nw_uploads SET next_try = NULL WHERE id = ?', [$uploadId]);
                NwAnalysis::process(60.0, $uploadId);
            }
            $s = NwAnalysis::status($uploadId);
            $got['status'] = $s['status'];
            $got['note'] = $s['note'];
            foreach (NwAnalysis::goals($unitId) as $g) { $got['goals'][] = $g['text']; $got['operators'][] = $g['operator']; $got['cards_per_goal'][] = (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE goal_id = ? AND status <> 'geloescht'", [$g['id']]); }
            $got['relevance'] = Db::value('SELECT c.relevance FROM d3_nw_chapters c JOIN d3_nw_units u ON u.chapter_id = c.id WHERE u.id = ?', [$unitId]);
            $got['relevance'] = $got['relevance'] !== null ? (int)$got['relevance'] : null;
            $got['items'] = (int)Db::value('SELECT COUNT(*) FROM d3_nw_items WHERE unit_id = ?', [$unitId]);
            $got['coverage'] = $s['coverage'];
            $got['cards'] = (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE unit_id = ? AND status = 'aktiv'", [$unitId]);
            $got['questions_ok'] = (int)Db::value("SELECT COUNT(*) FROM d3_nw_questions WHERE unit_id = ? AND status = 'aktiv'", [$unitId]);
            $got['sample_cards'] = array_column(Db::all("SELECT front, back FROM d3_nw_cards WHERE unit_id = ? AND status = 'aktiv' ORDER BY id LIMIT 4", [$unitId]), null);
        } finally {
            Db::rollBack();
            if ($uploadId) { foreach (glob(NwUpload::dir($uploadId) . '/*') ?: [] as $f) @unlink($f); @rmdir(NwUpload::dir() . '/' . $uploadId); }
        }
        $norm = fn($t) => NwImport::norm((string)$t);
        $goalsOk = count($got['goals']) === count($exp['goals']) && array_map($norm, $got['goals']) === array_map($norm, $exp['goals']);
        $checks = [
            ['name' => 'Seite 10 erkannt (S. 11 darf unlesbar sein und wird nachgefragt)', 'ok' => ($got['pages'][0] ?? null) === 10 && in_array($got['pages'][1] ?? null, [11, null], true), 'detail' => json_encode($got['pages'])],
            ['name' => 'Relevanz hoch (3) vom Kapitelauftakt', 'ok' => $got['relevance'] === (int)$exp['relevance'], 'detail' => (string)$got['relevance']],
            ['name' => 'Genau 3 Lernziele, wörtlich', 'ok' => $goalsOk, 'detail' => implode(' | ', $got['goals'])],
            ['name' => 'Operatoren erläutern, benennen, verstehen', 'ok' => $got['operators'] === $exp['operators'], 'detail' => implode(', ', $got['operators'])],
            ['name' => 'Mindestens 3 Karten je Lernziel', 'ok' => $got['cards_per_goal'] && min($got['cards_per_goal']) >= (int)$exp['min_cards_per_goal'], 'detail' => implode(', ', $got['cards_per_goal'])],
            ['name' => 'Abdeckung mindestens 95 % (geschätzt)', 'ok' => ($got['coverage'] ?? 0) >= NwAnalysis::COVERAGE_GOAL, 'detail' => (string)$got['coverage']],
            ['name' => 'Analyse vollständig durchgelaufen', 'ok' => ($got['status'] ?? '') === 'fertig', 'detail' => ($got['status'] ?? '') . ' ' . ($got['note'] ?? '')],
        ];
        $out = ['at' => now()->format('Y-m-d H:i'), 'live' => $live, 'endpoint_test' => str_contains((string)cfg('gemini_endpoint', ''), '127.0.0.1'), 'seconds' => round(microtime(true) - $started, 1),
            'passed' => count(array_filter($checks, fn($c) => $c['ok'])), 'total' => count($checks), 'checks' => $checks, 'got' => $got];
        Settings::set('nw_korpus_last', $out);
        return $out;
    }
}
