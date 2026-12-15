<?php
declare(strict_types=1);

/**
 * Update 11 – Import der Buchstruktur (Fach › Buch › Kapitel › Unterkapitel mit Seiten) als JSON oder CSV.
 * Prüft Seitenlücken, Überlappungen, fehlende Angaben (mit Zeile/Stelle) und zeigt vor dem Übernehmen eine Vorschau.
 * Ein erneuter Import behält Gelerntes: Zuordnung über Fach + Kapitel-Nr. + Unterkapitel-Titel.
 * Kapitelauftakt-Seiten (vor dem ersten Unterkapitel) gehören zum ersten Unterkapitel des Kapitels.
 */
final class NwImport
{
    /** Selbsttest: keine Sicherungsdatei anlegen (alles läuft in einer Transaktion, die zurückgerollt wird) */
    public static bool $noBackup = false;

    public const CSV_FIELDS = ['fach', 'buch', 'kapitel_nr', 'kapitel_titel', 'kapitel_relevanz', 'unterkapitel_titel', 'seite_von', 'seite_bis'];

    public static function slug(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-') ?: 'fach';
    }

    public static function norm(string $s): string
    {
        return (string)preg_replace('/\s+/', ' ', mb_strtolower(trim($s)));
    }

    public static function ukey(string $skey, string $chapterNr, string $title): string
    {
        return sha1($skey . '|' . trim($chapterNr) . '|' . self::norm($title));
    }

    // ------------------------------------------------------------------ Einlesen

    /** Text (JSON oder CSV) → einheitliche Struktur [fächer] + Fehler */
    public static function parse(string $text): array
    {
        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $text));
        $text = preg_replace('/^```(?:json|csv)?\s*|\s*```$/m', '', $text);
        $text = trim($text);
        if ($text === '') return ['subjects' => [], 'errors' => ['Die Datei ist leer.'], 'format' => ''];
        if ($text[0] === '{' || $text[0] === '[') return self::parseJson($text);
        return self::parseCsv($text);
    }

    private static function parseJson(string $text): array
    {
        $j = json_decode($text, true);
        if (!is_array($j)) return ['subjects' => [], 'errors' => ['JSON ist ungültig: ' . json_last_error_msg() . '. Tipp: Die Antwort aus dem Chat komplett von { bis } kopieren.'], 'format' => 'json'];
        if (isset($j['faecher']) && is_array($j['faecher'])) $j = $j['faecher'];
        if (isset($j['fach'])) $j = [$j];
        $subjects = []; $errors = [];
        foreach (array_values($j) as $si => $f) {
            $where = 'Fach ' . ($si + 1);
            if (!is_array($f) || trim((string)($f['fach'] ?? '')) === '') { $errors[] = "$where: Feld „fach“ fehlt."; continue; }
            $where = '„' . $f['fach'] . '“';
            $chapters = [];
            foreach (array_values((array)($f['kapitel'] ?? [])) as $ci => $c) {
                $cw = "$where › Kapitel " . ($ci + 1);
                if (!is_array($c)) { $errors[] = "$cw: kein Objekt."; continue; }
                $units = [];
                foreach (array_values((array)($c['unterkapitel'] ?? [])) as $ui => $u) {
                    $units[] = ['title' => trim((string)($u['titel'] ?? $u['title'] ?? '')), 'from' => $u['seite_von'] ?? null, 'to' => $u['seite_bis'] ?? null,
                        'relevance' => $u['relevanz'] ?? null, 'where' => "$cw › Unterkapitel " . ($ui + 1)];
                }
                $chapters[] = ['nr' => trim((string)($c['nr'] ?? $c['kapitel_nr'] ?? '')), 'title' => trim((string)($c['titel'] ?? $c['title'] ?? '')), 'relevance' => $c['relevanz'] ?? null,
                    'from' => $c['seite_von'] ?? null, 'to' => $c['seite_bis'] ?? null, 'units' => $units, 'where' => $cw];
            }
            $subjects[] = ['name' => trim((string)$f['fach']), 'book' => trim((string)($f['buch'] ?? '')), 'chapters' => $chapters, 'where' => $where];
        }
        return ['subjects' => $subjects, 'errors' => $errors, 'format' => 'json'];
    }

    private static function parseCsv(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $first = $lines[0];
        $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $head = array_map(fn($h) => self::slug($h), str_getcsv($first, $sep, '"', '\\'));
        $head = array_map(fn($h) => str_replace('-', '_', $h), $head);
        $missing = array_diff(['fach', 'kapitel_nr', 'unterkapitel_titel', 'seite_von', 'seite_bis'], $head);
        if ($missing) return ['subjects' => [], 'errors' => ['Zeile 1: Spalten fehlen: ' . implode(', ', $missing) . '. Erwartet: ' . implode($sep, self::CSV_FIELDS)], 'format' => 'csv'];
        $subjects = []; $errors = [];
        foreach (array_slice($lines, 1) as $i => $line) {
            if (trim($line) === '') continue;
            $no = $i + 2;
            $cells = str_getcsv($line, $sep, '"', '\\');
            if (count($cells) < count($head)) { $errors[] = "Zeile $no: zu wenige Spalten (" . count($cells) . ' statt ' . count($head) . ').'; continue; }
            $r = array_combine($head, array_slice(array_map('trim', $cells), 0, count($head)));
            $fk = self::norm($r['fach']);
            if ($fk === '') { $errors[] = "Zeile $no: Fach fehlt."; continue; }
            if (!isset($subjects[$fk])) $subjects[$fk] = ['name' => $r['fach'], 'book' => $r['buch'] ?? '', 'chapters' => [], 'where' => '„' . $r['fach'] . '“'];
            $ck = trim($r['kapitel_nr']);
            if (!isset($subjects[$fk]['chapters'][$ck])) $subjects[$fk]['chapters'][$ck] = ['nr' => $ck, 'title' => $r['kapitel_titel'] ?? '', 'relevance' => ($r['kapitel_relevanz'] ?? '') === '' ? null : $r['kapitel_relevanz'],
                'from' => null, 'to' => null, 'units' => [], 'where' => "Zeile $no"];
            $rv = trim((string)($r['kapitel_relevanz'] ?? ''));
            $ch = &$subjects[$fk]['chapters'][$ck];
            if ($rv !== '' && ($ch['relevance'] === null || $ch['relevance'] === '')) $ch['relevance'] = $rv;
            elseif ($rv !== '' && (string)$ch['relevance'] !== $rv) $errors[] = "Zeile $no: Relevanz $rv widerspricht Relevanz {$ch['relevance']} weiter oben im selben Kapitel.";
            unset($ch);
            $subjects[$fk]['chapters'][$ck]['units'][] = ['title' => $r['unterkapitel_titel'], 'from' => $r['seite_von'], 'to' => $r['seite_bis'], 'relevance' => null, 'where' => "Zeile $no"];
        }
        foreach ($subjects as &$s) $s['chapters'] = array_values($s['chapters']);
        unset($s);
        return ['subjects' => array_values($subjects), 'errors' => $errors, 'format' => 'csv'];
    }

    // ------------------------------------------------------------------ Prüfen

    /** Prüft Seiten, Pflichtfelder, Lücken/Überlappungen. Rückgabe: Fehler (blockieren) + Hinweise */
    public static function validate(array $p): array
    {
        $errors = $p['errors']; $warnings = [];
        $names = [];
        if (!$p['subjects'] && !$errors) $errors[] = 'Keine Fächer gefunden.';
        foreach ($p['subjects'] as $s) {
            $k = self::norm($s['name']);
            if (isset($names[$k])) $errors[] = "{$s['where']}: Fach kommt doppelt vor.";
            $names[$k] = true;
            if (!$s['chapters']) $errors[] = "{$s['where']}: keine Kapitel.";
            $prevEnd = null; $chNr = [];
            foreach ($s['chapters'] as $c) {
                if ($c['nr'] === '') $errors[] = "{$c['where']}: Kapitel-Nr. fehlt.";
                if (isset($chNr[$c['nr']])) $errors[] = "{$c['where']}: Kapitel-Nr. {$c['nr']} doppelt.";
                $chNr[$c['nr']] = true;
                if ($c['relevance'] !== null && $c['relevance'] !== '' && !in_array((int)$c['relevance'], [1, 2, 3], true)) $errors[] = "{$c['where']}: Relevanz muss 1, 2 oder 3 sein.";
                if (!$c['units']) { $errors[] = "{$c['where']}: keine Unterkapitel."; continue; }
                $titles = []; $prev = null;
                foreach ($c['units'] as $u) {
                    if ($u['title'] === '') $errors[] = "{$u['where']}: Titel fehlt.";
                    if (isset($titles[self::norm($u['title'])])) $errors[] = "{$u['where']}: Unterkapitel „{$u['title']}“ steht zweimal in Kapitel {$c['nr']}.";
                    $titles[self::norm($u['title'])] = true;
                    if (!is_numeric($u['from']) || !is_numeric($u['to'])) { $errors[] = "{$u['where']}: Seite von/bis fehlt oder ist keine Zahl."; continue; }
                    $f = (int)$u['from']; $t = (int)$u['to'];
                    if ($f < 1 || $t > 2000) $errors[] = "{$u['where']}: Seitenzahl außerhalb 1–2000.";
                    if ($t < $f) $errors[] = "{$u['where']}: „bis“ ($t) liegt vor „von“ ($f).";
                    if ($prev !== null) {
                        if ($f <= $prev[1]) $errors[] = "{$u['where']}: überschneidet sich mit „{$prev[2]}“ (S. $f liegt in S. {$prev[0]}–{$prev[1]}).";
                        elseif ($f > $prev[1] + 1) $errors[] = "{$u['where']}: Seitenlücke S. " . ($prev[1] + 1) . '–' . ($f - 1) . " zwischen „{$prev[2]}“ und „{$u['title']}“ – jede Seite muss zu genau einem Unterkapitel gehören.";
                    }
                    $prev = [$f, $t, $u['title']];
                }
                $first = $c['units'][0]; $last = $c['units'][count($c['units']) - 1];
                if (is_numeric($c['from']) && is_numeric($first['from']) && (int)$c['from'] > (int)$first['from']) $errors[] = "{$c['where']}: Kapitel beginnt (S. {$c['from']}) nach dem ersten Unterkapitel (S. {$first['from']}).";
                if (is_numeric($c['to']) && is_numeric($last['to']) && (int)$c['to'] !== (int)$last['to']) $errors[] = "{$c['where']}: Kapitelende S. {$c['to']} passt nicht zum letzten Unterkapitel (S. {$last['to']}).";
                if (is_numeric($c['from']) && is_numeric($first['from']) && (int)$first['from'] - (int)$c['from'] > 4) $warnings[] = "{$c['where']}: " . ((int)$first['from'] - (int)$c['from']) . ' Seiten Kapitelauftakt vor dem ersten Unterkapitel – sie werden mit dem ersten Unterkapitel gelernt.';
                $cStart = is_numeric($c['from']) ? (int)$c['from'] : (is_numeric($first['from']) ? (int)$first['from'] : null);
                if ($prevEnd !== null && $cStart !== null) {
                    if ($cStart <= $prevEnd) $errors[] = "{$c['where']}: Kapitel überschneidet sich mit dem vorigen (S. $cStart ≤ S. $prevEnd).";
                    elseif ($cStart > $prevEnd + 3) $warnings[] = "{$c['where']}: zwischen den Kapiteln fehlen S. " . ($prevEnd + 1) . '–' . ($cStart - 1) . ' (z. B. Übungsseiten?). Sie werden nicht eingeplant.';
                }
                if (is_numeric($last['to'])) $prevEnd = (int)$last['to'];
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------ Vorschau / Übernehmen

    public static function preview(string $text, bool $apply = false, string $origin = 'import'): array
    {
        $p = self::parse($text);
        $v = self::validate($p);
        $existing = [];
        foreach (Db::all('SELECT u.ukey, u.status, u.title FROM d3_nw_units u') as $r) $existing[$r['ukey']] = $r;
        $new = 0; $kept = 0; $keys = []; $pages = 0; $units = 0; $longest = 0;
        foreach ($p['subjects'] as $s) {
            $skey = self::slug($s['name']);
            foreach ($s['chapters'] as $c) foreach ($c['units'] as $u) {
                $k = self::ukey($skey, $c['nr'], $u['title']);
                $keys[$k] = true;
                isset($existing[$k]) ? $kept++ : $new++;
                if (is_numeric($u['from']) && is_numeric($u['to'])) { $n = (int)$u['to'] - (int)$u['from'] + 1; $pages += $n; $longest = max($longest, $n); }
                $units++;
            }
        }
        $gone = array_values(array_filter($existing, fn($r, $k) => !isset($keys[$k]), ARRAY_FILTER_USE_BOTH));
        $goneWithProgress = array_values(array_filter($gone, fn($r) => $r['status'] !== 'offen'));
        if ($goneWithProgress) $v['warnings'][] = count($goneWithProgress) . ' Unterkapitel mit Fortschritt stehen nicht mehr im Import (z. B. „' . $goneWithProgress[0]['title'] . '“). Ihr Fortschritt bleibt gespeichert, sie werden aber nicht mehr eingeplant.';
        $out = ['ok' => !$v['errors'], 'format' => $p['format'], 'errors' => array_slice($v['errors'], 0, 60), 'error_count' => count($v['errors']), 'warnings' => $v['warnings'],
            'summary' => ['subjects' => array_map(fn($s) => ['name' => $s['name'], 'book' => $s['book'], 'chapters' => count($s['chapters']), 'units' => array_sum(array_map(fn($c) => count($c['units']), $s['chapters'])),
                'pages' => array_sum(array_map(fn($c) => array_sum(array_map(fn($u) => is_numeric($u['from']) && is_numeric($u['to']) ? (int)$u['to'] - (int)$u['from'] + 1 : 0, $c['units'])), $s['chapters']))], $p['subjects']),
                'units' => $units, 'pages' => $pages, 'longest' => $longest, 'new' => $new, 'kept' => $kept, 'gone' => count($gone)]];
        if (!$apply) return $out;
        if ($v['errors']) throw new InvalidArgumentException('Import hat Fehler – bitte zuerst korrigieren (' . count($v['errors']) . ' Stellen).');
        if (class_exists('Backup') && !self::$noBackup) { try { Backup::create('vor-lernplan-import'); } catch (Throwable $e) { app_log('Sicherung vor Import: ' . $e->getMessage()); } }
        self::store($p['subjects'], $origin);
        TmsPlan::markDirty('Lernplan importiert');
        $out['applied'] = true;
        return $out;
    }

    private static function store(array $subjects, string $origin): void
    {
        Db::begin();
        try {
            Db::run('UPDATE d3_nw_units SET active = 0');
            $sSort = 0; $uSort = 0; $order = [];
            foreach ($subjects as $s) {
                $skey = self::slug($s['name']);
                Db::run('INSERT INTO d3_nw_subjects (skey, name, book, sort) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name = VALUES(name), book = VALUES(book), sort = VALUES(sort)', [$skey, mb_substr($s['name'], 0, 60), mb_substr($s['book'], 0, 160), ++$sSort]);
                $sid = (int)Db::value('SELECT id FROM d3_nw_subjects WHERE skey = ?', [$skey]);
                $order[] = $sid;
                $cSort = 0;
                foreach ($s['chapters'] as $c) {
                    $rel = $c['relevance'] === null || $c['relevance'] === '' ? null : (int)$c['relevance'];
                    $from = is_numeric($c['from']) ? (int)$c['from'] : (int)$c['units'][0]['from'];
                    $to = is_numeric($c['to']) ? (int)$c['to'] : (int)$c['units'][count($c['units']) - 1]['to'];
                    $old = Db::one('SELECT id, relevance, relevance_src FROM d3_nw_chapters WHERE subject_id = ? AND nr = ?', [$sid, $c['nr']]);
                    if ($old) {
                        // Relevanz: Import überschreibt nur, wenn er eine liefert; deine bestätigte Relevanz bleibt sonst
                        Db::run('UPDATE d3_nw_chapters SET title = ?, page_from = ?, page_to = ?, sort = ?, relevance = ?, relevance_src = ? WHERE id = ?',
                            [mb_substr($c['title'], 0, 200), $from, $to, ++$cSort, $rel ?? $old['relevance'], $rel !== null ? 'import' : $old['relevance_src'], $old['id']]);
                        $cid = (int)$old['id'];
                    } else {
                        Db::run('INSERT INTO d3_nw_chapters (subject_id, nr, title, relevance, relevance_src, page_from, page_to, sort) VALUES (?,?,?,?,?,?,?,?)',
                            [$sid, $c['nr'], mb_substr($c['title'], 0, 200), $rel, $rel !== null ? 'import' : '', $from, $to, ++$cSort]);
                        $cid = (int)Db::pdo()->lastInsertId();
                    }
                    foreach ($c['units'] as $i => $u) {
                        $pf = (int)$u['from'];
                        if ($i === 0 && $from < $pf) $pf = $from;   // Kapitelauftakt gehört zum ersten Unterkapitel
                        $urel = $u['relevance'] === null || $u['relevance'] === '' ? null : (int)$u['relevance'];
                        $k = self::ukey($skey, $c['nr'], $u['title']);
                        Db::run('INSERT INTO d3_nw_units (ukey, subject_id, chapter_id, title, page_from, page_to, relevance, sort, active, tms_unit_id) VALUES (?,?,?,?,?,?,?,?,1,?)
                            ON DUPLICATE KEY UPDATE subject_id = VALUES(subject_id), chapter_id = VALUES(chapter_id), title = VALUES(title), page_from = VALUES(page_from), page_to = VALUES(page_to),
                            relevance = COALESCE(VALUES(relevance), relevance), sort = VALUES(sort), active = 1, tms_unit_id = COALESCE(VALUES(tms_unit_id), tms_unit_id)',
                            [$k, $sid, $cid, mb_substr($u['title'], 0, 200), $pf, (int)$u['to'], $urel, ++$uSort, $u['tms_unit_id'] ?? null]);
                    }
                }
            }
            $st = (array)Settings::get('nw', []);
            $st['order'] = $order;
            Settings::set('nw', $st);
            Settings::set('nw_import', ['at' => now()->format('Y-m-d H:i:s'), 'origin' => $origin]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------ Vorlagen

    /** Vorhandener Stoff aus Update 9 (Abschnitte der 4 Nat-Bücher) im Import-Format – nur nach Prüfung übernehmen */
    public static function fromStoff(): string
    {
        $out = [];
        foreach (TmsStoff::BOOKS as $b => $name) {
            $chapters = [];
            foreach (Db::all("SELECT * FROM d3_tms_units WHERE kind = 'abschnitt' AND book = ? ORDER BY sort, id", [$b]) as $u) {
                $ck = (string)$u['chapter'];
                if (!isset($chapters[$ck])) $chapters[$ck] = ['nr' => $ck, 'titel' => $u['chapter_title'], 'unterkapitel' => []];
                $chapters[$ck]['unterkapitel'][] = ['titel' => $u['code'] . ' ' . $u['title'], 'seite_von' => (int)$u['page_from'], 'seite_bis' => (int)$u['page_to']];
            }
            // Lücken zwischen Abschnitten eines Kapitels (z. B. Zwischenseiten) dem vorigen Abschnitt zuschlagen, damit jede Seite genau einmal vorkommt
            foreach ($chapters as &$c) {
                for ($i = 1; $i < count($c['unterkapitel']); $i++) {
                    $prev = &$c['unterkapitel'][$i - 1];
                    if ($c['unterkapitel'][$i]['seite_von'] > $prev['seite_bis'] + 1) $prev['seite_bis'] = $c['unterkapitel'][$i]['seite_von'] - 1;
                    unset($prev);
                }
            }
            unset($c);
            if ($chapters) $out[] = ['fach' => $name, 'buch' => 'MedGurus ' . $name, 'kapitel' => array_values($chapters)];
        }
        return json_encode(['faecher' => $out], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** Aktueller Lernplan als JSON (zum Prüfen/Bearbeiten im Claude-Chat) */
    public static function export(): string
    {
        $out = [];
        foreach (NwPlan::subjects() as $s) {
            $chapters = [];
            foreach (Db::all('SELECT * FROM d3_nw_chapters WHERE subject_id = ? ORDER BY sort', [$s['id']]) as $c) {
                $units = Db::all('SELECT title, page_from, page_to, relevance FROM d3_nw_units WHERE chapter_id = ? AND active = 1 ORDER BY sort', [$c['id']]);
                if (!$units) continue;
                $chapters[] = array_filter(['nr' => $c['nr'], 'titel' => $c['title'], 'relevanz' => $c['relevance'] !== null ? (int)$c['relevance'] : null, 'seite_von' => (int)$c['page_from'], 'seite_bis' => (int)$c['page_to'],
                    'unterkapitel' => array_map(fn($u) => array_filter(['titel' => $u['title'], 'seite_von' => (int)$u['page_from'], 'seite_bis' => (int)$u['page_to'], 'relevanz' => $u['relevance'] !== null ? (int)$u['relevance'] : null], fn($x) => $x !== null), $units)], fn($x) => $x !== null);
            }
            $out[] = ['fach' => $s['name'], 'buch' => $s['book'], 'kapitel' => $chapters];
        }
        return json_encode(['faecher' => $out], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
