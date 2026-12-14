<?php
declare(strict_types=1);

/**
 * TMSnat-Wissensbasis: Themen mit Wichtigkeit, Formeln/Begriffe mit Karten-Bewertung, Strategien, Quellen, Widersprüche.
 * Startversion aus private/data/tms_wissen.php. Updates als JSON-Datei; alte Versionen bleiben gespeichert (zurückholbar).
 * Wird vom Lernplan (Reihenfolge der Abschnitte), vom Coach (Kontext) und für Karten-Vorschläge genutzt.
 */
final class Knowledge
{
    public const RATINGS = ['unbedingt' => 'Unbedingt', 'lohnt' => 'Lohnt sich', 'optional' => 'Optional'];
    public const KINDS = ['formel' => 'Formel', 'konstante' => 'Konstante', 'begriff' => 'Begriff', 'regel' => 'Regel'];
    public const CONF = ['hoch' => 'hoch', 'mittel' => 'mittel', 'niedrig' => 'niedrig'];
    private static ?array $cache = null;

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_knowledge');
    }

    public static function file(): array
    {
        return require D3_PRIVATE . '/data/tms_wissen.php';
    }

    /** Mitgelieferte Version eintragen, falls noch nicht vorhanden (ändert nichts an deinen Daten) */
    public static function seed(): int
    {
        if (!self::available()) return 0;
        $d = self::validate(self::file());
        if ($d['errors']) throw new RuntimeException('Wissensbasis-Datei fehlerhaft: ' . implode('; ', $d['errors']));
        $v = $d['data']['meta']['version'];
        if (Db::value('SELECT id FROM d3_knowledge WHERE version = ? AND origin = ?', [$v, 'mitgeliefert'])) return 0;
        $hasActive = (bool)Db::value('SELECT id FROM d3_knowledge WHERE active = 1');
        Db::run('INSERT INTO d3_knowledge (version, kb_date, origin, data_json, active) VALUES (?,?,?,?,?)',
            [$v, $d['data']['meta']['date'], 'mitgeliefert', json_encode($d['data'], JSON_UNESCAPED_UNICODE), $hasActive ? 0 : 1]);
        self::$cache = null;
        return 1;
    }

    /** Aktive Wissensbasis (fällt auf die Datei zurück, wenn die Tabelle fehlt) */
    public static function data(): array
    {
        if (self::$cache !== null) return self::$cache;
        $row = self::available() ? Db::one('SELECT data_json FROM d3_knowledge WHERE active = 1 ORDER BY id DESC LIMIT 1') : null;
        $d = $row ? json_decode((string)$row['data_json'], true) : null;
        if (!is_array($d)) $d = self::validate(self::file())['data'];
        return self::$cache = $d;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    /** Prüft und vereinheitlicht eine Wissensbasis (Datei oder Import). Gibt Daten + Fehler + Hinweise zurück. */
    public static function validate(array $in): array
    {
        $err = [];
        $warn = [];
        $meta = is_array($in['meta'] ?? null) ? $in['meta'] : [];
        $version = trim(mb_substr((string)($meta['version'] ?? ''), 0, 20));
        $date = (string)($meta['date'] ?? '');
        if ($version === '') $err[] = 'meta.version fehlt';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) $err[] = 'meta.date fehlt oder ist kein Datum (JJJJ-MM-TT)';
        $str = fn($v, int $n = 600) => trim(mb_substr(strip_tags((string)$v), 0, $n));
        $sources = [];
        foreach ((array)($in['sources'] ?? []) as $k => $s) {
            if (!is_array($s)) continue;
            $url = (string)($s[1] ?? '');
            if ($url !== '' && !preg_match('~^https?://~i', $url)) { $warn[] = "Quelle $k: Adresse ohne http(s) – ignoriert"; $url = ''; }
            $sources[$str($k, 20)] = [$str($s[0] ?? $k, 200), $url, $str($s[2] ?? 'anbieter', 20), max(1, min(3, (int)($s[3] ?? 1)))];
        }
        if (!$sources) $err[] = 'Keine Quellen angegeben';
        $books = array_keys(TmsStoff::BOOKS);
        $topics = [];
        $keys = [];
        foreach ((array)($in['topics'] ?? []) as $i => $t) {
            if (!is_array($t) || count($t) < 10) { $err[] = "Thema " . ($i + 1) . ': unvollständig (10 Felder nötig)'; continue; }
            if (!in_array($t[0], $books, true)) { $err[] = "Thema " . ($i + 1) . ": unbekanntes Fach '{$t[0]}'"; continue; }
            $imp = (int)$t[4];
            if ($imp < 1 || $imp > 5) { $err[] = "Thema {$t[2]}: Wichtigkeit muss 1 bis 5 sein"; continue; }
            $conf = isset(self::CONF[$t[6]]) ? $t[6] : 'niedrig';
            $src = array_values(array_filter((array)$t[8], fn($s) => isset($sources[$s])));
            if (count($src) < count((array)$t[8])) $warn[] = "Thema {$t[2]}: unbekannte Quelle entfernt";
            $codes = array_values(array_map(fn($c) => $str($c, 10), (array)$t[9]));
            $keys[$t[0] . ':' . $t[1]] = true;
            $topics[] = [$t[0], $str($t[1], 20), $str($t[2], 120), $str($t[3], 300), $imp, $str($t[5], 400), $conf, (bool)$t[7], $src, $codes];
        }
        if (!$topics) $err[] = 'Keine Themen angegeben';
        $items = [];
        foreach ((array)($in['items'] ?? []) as $i => $it) {
            if (!is_array($it) || count($it) < 7) { $warn[] = 'Eintrag ' . ($i + 1) . ': unvollständig – übersprungen'; continue; }
            if (!isset($keys[$it[0] . ':' . $it[1]])) { $warn[] = "Eintrag {$it[3]}: Thema {$it[1]} unbekannt – übersprungen"; continue; }
            $kind = isset(self::KINDS[$it[2]]) ? $it[2] : 'begriff';
            $rate = isset(self::RATINGS[$it[5]]) ? $it[5] : 'optional';
            $items[] = [$it[0], $it[1], $kind, $str($it[3], 300), $str($it[4], 800), $rate, $str($it[6], 300)];
        }
        $strategies = [];
        foreach ((array)($in['strategies'] ?? []) as $s) {
            if (!is_array($s) || count($s) < 6) continue;
            if ($s[0] !== 'allg' && !isset(Tms::SUBTESTS[$s[0]])) { $warn[] = "Strategie {$s[1]}: unbekannter Untertest"; continue; }
            $strategies[] = [$s[0], $str($s[1], 120), $str($s[2], 1000), array_map(fn($x) => $str($x, 200), (array)$s[3]),
                in_array($s[4], ['erfahrung', 'studie', 'offiziell'], true) ? $s[4] : 'erfahrung', array_values(array_filter((array)$s[5], fn($x) => isset($sources[$x])))];
        }
        $drills = [];
        foreach ((array)($in['drills'] ?? []) as $x) {
            if (!is_array($x) || count($x) < 7 || !isset(Tms::SUBTESTS[$x[0]])) continue;
            $drills[] = [$x[0], $str($x[1], 20), $str($x[2], 120), max(10, min(45, (int)$x[3])), $str($x[4], 600), array_map(fn($y) => $str($y, 160), (array)$x[5]),
                array_values(array_filter((array)$x[6], fn($y) => isset($sources[$y])))];
        }
        $share = [];
        foreach ($books as $b) $share[$b] = max(0.0, min(1.0, (float)($in['book_share'][$b] ?? 0.25)));
        $data = [
            'meta' => ['version' => $version, 'date' => $date, 'stale_months' => max(1, min(24, (int)($meta['stale_months'] ?? 4))),
                'method' => $str($meta['method'] ?? '', 500), 'scope' => $str($meta['scope'] ?? '', 500),
                'gaps' => array_map(fn($g) => $str($g, 300), (array)($meta['gaps'] ?? []))],
            'sources' => $sources,
            'retrieved' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['retrieved'] ?? '')) ? $in['retrieved'] : $date,
            'structure' => array_values(array_filter((array)($in['structure'] ?? []), 'is_array')),
            'facts' => array_values(array_filter((array)($in['facts'] ?? []), 'is_array')),
            'book_share' => $share,
            'topics' => $topics,
            'items' => $items,
            'strategies' => $strategies,
            'drills' => $drills,
            'contradictions' => array_values(array_filter((array)($in['contradictions'] ?? []), 'is_array')),
        ];
        return ['data' => $data, 'errors' => $err, 'warnings' => $warn];
    }

    /** Import einer JSON-Datei: ohne $apply nur Vorschau; mit $apply wird die neue Version aktiv (alte bleibt gespeichert) */
    public static function import(string $json, bool $apply): array
    {
        if (strlen($json) > 2_000_000) throw new InvalidArgumentException('Datei zu groß (höchstens 2 MB).');
        $in = json_decode($json, true);
        if (!is_array($in)) throw new InvalidArgumentException('Keine gültige JSON-Datei.');
        $v = self::validate($in);
        $cur = self::data();
        $preview = ['version' => $v['data']['meta']['version'], 'date' => $v['data']['meta']['date'],
            'current' => ['version' => $cur['meta']['version'], 'date' => $cur['meta']['date']],
            'counts' => ['topics' => count($v['data']['topics']), 'items' => count($v['data']['items']), 'strategies' => count($v['data']['strategies']), 'sources' => count($v['data']['sources'])],
            'changes' => self::diff($cur, $v['data']), 'errors' => $v['errors'], 'warnings' => $v['warnings'], 'applied' => false];
        if (!$apply) return $preview;
        if ($v['errors']) throw new InvalidArgumentException('Import nicht möglich: ' . implode('; ', $v['errors']));
        Db::begin();
        try {
            Db::run('UPDATE d3_knowledge SET active = 0');
            Db::run('INSERT INTO d3_knowledge (version, kb_date, origin, data_json, active) VALUES (?,?,?,?,1)',
                [$v['data']['meta']['version'], $v['data']['meta']['date'], 'import', json_encode($v['data'], JSON_UNESCAPED_UNICODE)]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        self::$cache = null;
        TmsPlan::markDirty('Wissensbasis aktualisiert');
        return ['applied' => true] + $preview;
    }

    /** Was ändert sich bei den Wichtigkeiten? */
    private static function diff(array $a, array $b): array
    {
        $old = [];
        foreach ($a['topics'] as $t) $old[$t[0] . ':' . $t[1]] = $t;
        $out = [];
        foreach ($b['topics'] as $t) {
            $k = $t[0] . ':' . $t[1];
            if (!isset($old[$k])) $out[] = ['topic' => $t[2], 'book' => $t[0], 'from' => null, 'to' => $t[4]];
            elseif ((int)$old[$k][4] !== (int)$t[4]) $out[] = ['topic' => $t[2], 'book' => $t[0], 'from' => (int)$old[$k][4], 'to' => $t[4]];
            unset($old[$k]);
        }
        foreach ($old as $t) $out[] = ['topic' => $t[2], 'book' => $t[0], 'from' => (int)$t[4], 'to' => null];
        return $out;
    }

    public static function versions(): array
    {
        if (!self::available()) return [];
        return array_map(fn($r) => ['id' => (int)$r['id'], 'version' => $r['version'], 'date' => $r['kb_date'], 'origin' => $r['origin'],
            'active' => (bool)$r['active'], 'created_at' => $r['created_at']],
            Db::all('SELECT id, version, kb_date, origin, active, created_at FROM d3_knowledge ORDER BY id DESC LIMIT 20'));
    }

    public static function activate(int $id): void
    {
        if (!Db::value('SELECT id FROM d3_knowledge WHERE id = ?', [$id])) throw new InvalidArgumentException('Version nicht gefunden');
        Db::run('UPDATE d3_knowledge SET active = (id = ?)', [$id]);
        self::$cache = null;
        TmsPlan::markDirty('Andere Version der Wissensbasis aktiviert');
    }

    /** Alter der Wissensbasis + Warnung, wenn älter als meta.stale_months */
    public static function age(): array
    {
        $m = self::data()['meta'];
        $days = (int)(new DateTimeImmutable($m['date']))->diff(new DateTimeImmutable(today()))->format('%r%a');
        $limit = (int)$m['stale_months'];
        $stale = $days > $limit * 30;
        return ['version' => $m['version'], 'date' => $m['date'], 'days' => $days, 'stale' => $stale,
            'warning' => $stale ? "Die Wissensbasis ist " . (int)floor($days / 30) . " Monate alt. Prüfe auf der offiziellen TMS-Seite, ob sich am Test etwas geändert hat, und spiele bei Bedarf ein Update ein." : null];
    }

    /** Wichtigkeit (1–5) eines Buchabschnitts, null = keine Angabe */
    public static function importance(string $book, string $code): ?int
    {
        $t = self::topicFor($book, $code);
        return $t ? (int)$t[4] : null;
    }

    public static function topicFor(string $book, string $code): ?array
    {
        static $map = null;
        static $ver = null;
        $d = self::data();
        if ($map === null || $ver !== $d['meta']['version'] . $d['meta']['date']) {
            $map = [];
            foreach ($d['topics'] as $t) foreach ($t[9] as $c) $map[$t[0] . ':' . $c] = $t;
            $ver = $d['meta']['version'] . $d['meta']['date'];
        }
        return $map[$book . ':' . $code] ?? null;
    }

    /** Strategien für einen Untertest (plus allgemeine, wenn $withGeneral) */
    public static function strategies(string $subtest, bool $withGeneral = false): array
    {
        return array_values(array_filter(self::data()['strategies'], fn($s) => $s[0] === $subtest || ($withGeneral && $s[0] === 'allg')));
    }

    /** Für einen Lese-Block: Wichtigkeit, Begründung und die wichtigsten Merkpunkte der Abschnitte */
    public static function focusFor(string $book, array $codes, int $max = 4): array
    {
        $imp = null; $why = ''; $topics = [];
        foreach ($codes as $c) {
            $t = self::topicFor($book, (string)$c);
            if (!$t) continue;
            $topics[$t[1]] = true;
            if ($imp === null || $t[4] > $imp) { $imp = (int)$t[4]; $why = (string)$t[5]; }
        }
        $focus = [];
        foreach (self::data()['items'] as $it) {
            if ($it[0] !== $book || !isset($topics[$it[1]]) || $it[5] !== 'unbedingt') continue;
            $focus[] = $it[3];
            if (count($focus) >= $max) break;
        }
        return ['importance' => $imp, 'why' => $why, 'focus' => $focus];
    }

    public static function sourceName(string $id): string
    {
        return (string)(self::data()['sources'][$id][0] ?? $id);
    }

    /** Kurzübungen je Untertest (zum genauen Auffüllen der Lernzeit) */
    public static function drills(?string $subtest = null): array
    {
        $all = self::data()['drills'] ?? [];
        if (!$all) $all = self::validate(self::file())['data']['drills'];   // ältere/importierte Versionen ohne Kurzübungen
        return array_values(array_filter($all, fn($d) => $subtest === null || $d[0] === $subtest));
    }

    /** Karten-Vorschläge: Einträge, die es noch nicht als Karte gibt (nach Bewertung sortiert) */
    public static function cardProposals(array $ratings = ['unbedingt', 'lohnt']): array
    {
        $have = [];
        if (TmsCards::available()) foreach (Db::all('SELECT book, norm FROM d3_tms_cards') as $r) $have[$r['book'] . ':' . $r['norm']] = true;
        $order = array_flip(array_keys(self::RATINGS));
        $out = [];
        foreach (self::data()['items'] as $it) {
            if (!in_array($it[5], $ratings, true)) continue;
            if (isset($have[$it[0] . ':' . TmsCards::norm($it[3])])) continue;
            $out[] = self::presentItem($it);
        }
        usort($out, fn($a, $b) => [$order[$a['rating']], $b['importance']] <=> [$order[$b['rating']], $a['importance']]);
        return $out;
    }

    public static function itemKey(array $it): string
    {
        return substr(sha1($it[0] . '|' . $it[3]), 0, 12);
    }

    private static function presentItem(array $it): array
    {
        $topic = null;
        foreach (self::data()['topics'] as $t) if ($t[0] === $it[0] && $t[1] === $it[1]) { $topic = $t; break; }
        return ['key' => self::itemKey($it), 'book' => $it[0], 'book_name' => TmsStoff::BOOKS[$it[0]] ?? $it[0], 'topic' => $topic[2] ?? $it[1],
            'chapter' => $topic ? explode('.', $topic[9][0] ?? '')[0] : '', 'importance' => (int)($topic[4] ?? 3),
            'kind' => $it[2], 'kind_name' => self::KINDS[$it[2]], 'front' => $it[3], 'back' => $it[4], 'rating' => $it[5], 'rating_name' => self::RATINGS[$it[5]], 'why' => $it[6]];
    }

    /** Ausgewählte Vorschläge als Karten anlegen (Doppelte werden übersprungen) */
    public static function addCards(array $keys): array
    {
        if (!TmsCards::available()) throw new RuntimeException('Karten-Tabelle fehlt.');
        $keys = array_flip(array_map('strval', $keys));
        $n = 0;
        $dup = 0;
        foreach (self::data()['items'] as $it) {
            if (!isset($keys[self::itemKey($it)])) continue;
            $p = self::presentItem($it);
            $norm = TmsCards::norm($p['front']);
            if (Db::value('SELECT id FROM d3_tms_cards WHERE book = ? AND norm = ?', [$p['book'], $norm])) { $dup++; continue; }
            $art = $p['kind'] === 'begriff' ? 'begriff' : ($p['kind'] === 'regel' ? 'regel' : 'formel');
            Db::run('INSERT INTO d3_tms_cards (unit_id, book, chapter, art, vorne, hinten, norm, due, origin) VALUES (NULL,?,?,?,?,?,?,?,?)',
                [$p['book'], $p['chapter'], $art, $p['front'], $p['back'], $norm, today(), 'wissen']);
            $n++;
        }
        return ['added' => $n, 'duplicates' => $dup];
    }

    /** Ansicht in der App */
    public static function present(): array
    {
        $d = self::data();
        $src = fn(array $ids) => array_values(array_map(fn($i) => ['id' => $i, 'name' => $d['sources'][$i][0] ?? $i, 'url' => $d['sources'][$i][1] ?? ''], $ids));
        $topics = [];
        foreach ($d['topics'] as $t) {
            $topics[] = ['book' => $t[0], 'book_name' => TmsStoff::BOOKS[$t[0]], 'key' => $t[1], 'title' => $t[2], 'sub' => $t[3], 'importance' => $t[4],
                'why' => $t[5], 'conf' => $t[6], 'estimated' => $t[7], 'sources' => $src($t[8]), 'codes' => $t[9],
                'items' => array_values(array_map([self::class, 'presentItem'], array_filter($d['items'], fn($i) => $i[0] === $t[0] && $i[1] === $t[1])))];
        }
        $names = ['allg' => 'Allgemein'] + array_map(fn($s) => $s[0], Tms::SUBTESTS);
        return [
            'meta' => $d['meta'], 'age' => self::age(), 'retrieved' => $d['retrieved'],
            'structure' => array_map(fn($s) => ['key' => $s[0], 'name' => $s[1], 'tasks' => $s[2], 'minutes' => $s[3], 'conf' => $s[4], 'sources' => $src((array)$s[5]), 'note' => $s[6] ?? ''], $d['structure']),
            'facts' => array_map(fn($f) => ['topic' => $f[0], 'text' => $f[1], 'conf' => $f[2], 'sources' => $src((array)$f[3]), 'speculative' => (bool)($f[4] ?? false)], $d['facts']),
            'book_share' => $d['book_share'],
            'topics' => $topics,
            'strategies' => array_map(fn($s) => ['subtest' => $s[0], 'subtest_name' => $names[$s[0]] ?? $s[0], 'title' => $s[1], 'text' => $s[2], 'steps' => $s[3],
                'evidence' => $s[4], 'sources' => $src($s[5])], $d['strategies']),
            'drills' => array_map(fn($x) => ['subtest' => $x[0], 'subtest_name' => $names[$x[0]] ?? $x[0], 'title' => $x[2], 'minutes' => $x[3], 'text' => $x[4], 'steps' => $x[5], 'sources' => $src($x[6])], self::drills()),
            'contradictions' => array_map(fn($c) => ['topic' => $c[0], 'a' => $c[1], 'b' => $c[2], 'sources' => $src((array)$c[3]), 'handling' => $c[4]], $d['contradictions']),
            'sources' => array_map(fn($k, $s) => ['id' => $k, 'name' => $s[0], 'url' => $s[1], 'type' => $s[2], 'serious' => $s[3]], array_keys($d['sources']), $d['sources']),
            'proposals' => count(self::cardProposals()),
            'versions' => self::versions(),
        ];
    }

    /** Kurzfassung für den Coach */
    public static function coachSummary(): array
    {
        $d = self::data();
        $top = array_filter($d['topics'], fn($t) => $t[4] >= 5);
        return ['version' => $d['meta']['version'] . ' vom ' . $d['meta']['date'],
            'hinweis' => 'Kein offizieller TMSnat-Themenkatalog; Wichtigkeiten sind begründete Schätzungen. Keine Spekulation als Tatsache darstellen.',
            'wichtigste_themen' => array_values(array_map(fn($t) => TmsStoff::BOOKS[$t[0]] . ': ' . $t[2], $top)),
            'strategien' => array_values(array_map(fn($s) => ($s[0] === 'allg' ? 'Allgemein' : Tms::SUBTESTS[$s[0]][1]) . ': ' . $s[1] . ' – ' . mb_substr($s[2], 0, 160), $d['strategies'])),
            'veraltet' => self::age()['warning']];
    }

    /** Export der aktiven Version als JSON (Vorlage für eigene Updates) */
    public static function export(): string
    {
        return (string)json_encode(self::data(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
