<?php
declare(strict_types=1);

/**
 * Update 13, B6 – Import einer Lerneinheit aus dem Claude-Projekt-Chat (JSON nach lerneinheit.schema.json, Version 1).
 *
 * Ablauf: Auftrag kopieren → Datei/Text prüfen (nichts wird gespeichert) → Vorschau → „Importieren“ (neu | ersetzen | ergänzen)
 * → Protokoll d3_lern_imports mit allen Änderungen → jederzeit rückgängig (der jeweils letzte Import einer Einheit).
 * Statistik von Karten und Fragen geht nie verloren: Ersetztes wird nur stillgelegt (status „ersetzt“), nie gelöscht.
 */
final class LernImport
{
    public const LABEL = 'Übungsfrage (KI, aus Buchseite)';
    public const MAX_BYTES = 2_000_000;
    /** Kürzel je Fach für die einheit_id (wie im Beispiel „bio-02-01“) */
    public const PREFIX = ['biologie' => 'bio', 'chemie' => 'chem', 'physik' => 'phys', 'mathematik' => 'mathe'];
    private const SECTION = ['karten' => 'Karte', 'fragen' => 'Frage', 'begriffe' => 'Begriff', 'formeln' => 'Formel', 'regeln' => 'Regel', 'lernziele' => 'Lernziel'];
    private const FIELD = ['richtig' => 'richtig', 'optionen' => 'Optionen', 'label' => 'Label', 'seite' => 'Seite', 'wichtigkeit' => 'Wichtigkeit', 'schwierigkeit' => 'Schwierigkeit'];

    /** Nur für Tests: Beispieldateien (nur_beispiel: true) zulassen */
    public static bool $testMode = false;
    private static ?array $schema = null;

    // ------------------------------------------------------------------ Einheiten-ID und Auftrag

    public static function einheitId(array $u): string
    {
        $k = (string)($u['skey'] ?? '');
        $p = self::PREFIX[$k] ?? (mb_substr($k, 0, 4) ?: 'fach');
        return sprintf('%s-%02d-%02d', $p, (int)$u['chapter_nr'], (int)($u['unit_nr'] ?? 0));
    }

    /** Einheit zu einer einheit_id (alle Unterkapitel, auch ohne „lernen“, damit nichts verwaist) */
    public static function unitFor(string $eid): ?array
    {
        foreach (NwPlan::units(false) as $u) if (self::einheitId($u) === $eid && $u['active']) return $u;
        return null;
    }

    /** Kurzer Text für den Claude-Chat – die einheit_id kommt immer aus dem Plan */
    public static function auftrag(int $unitId): string
    {
        $u = NwPlan::unit($unitId);
        if (!$u) throw new InvalidArgumentException('Diese Lerneinheit gibt es nicht.');
        return "Import-Auftrag dirks3n\n"
            . 'einheit_id: ' . self::einheitId($u) . "\n"
            . 'Fach: ' . $u['subject'] . "\n"
            . 'Kapitel: ' . (int)$u['chapter_nr'] . ' ' . $u['chapter_title'] . "\n"
            . 'Unterkapitel: ' . (int)$u['unit_nr'] . ' ' . $u['title'] . "\n"
            . 'Seiten: ' . $u['page_from'] . ' bis ' . $u['page_to'] . "\n"
            . "Schema Version 1 (lerneinheit.schema.json)\n";
    }

    // ------------------------------------------------------------------ Validator (Draft 2020-12, nur die Schlüsselwörter, die das Schema nutzt)

    public static function schema(): array
    {
        if (self::$schema !== null) return self::$schema;
        $f = D3_PRIVATE . '/data/schema/lerneinheit.schema.json';
        $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        if (!is_array($s)) throw new RuntimeException('Schema-Datei private/data/schema/lerneinheit.schema.json fehlt.');
        return self::$schema = $s;
    }

    /** Lesbare Stelle: „Frage Q7“, „Karte K3“, „einheit“ … */
    private static function where(array $path, $root): string
    {
        if (!$path) return 'Datei';
        $sec = (string)$path[0];
        if (isset(self::SECTION[$sec]) && isset($path[1]) && is_int($path[1])) {
            $id = $root[$sec][$path[1]]['id'] ?? null;
            $lbl = self::SECTION[$sec] . ' ' . (is_string($id) ? $id : 'Nr. ' . ($path[1] + 1));
            $rest = array_slice($path, 2);
            return $lbl . ($rest ? ': ' . implode('.', array_map(fn($p) => self::FIELD[$p] ?? (is_int($p) ? '#' . ($p + 1) : $p), $rest)) : '');
        }
        return implode('.', array_map(fn($p) => is_int($p) ? '#' . ($p + 1) : $p, $path));
    }

    private static function typeOk($v, $t): bool
    {
        foreach ((array)$t as $x) {
            if ($x === 'object' && is_array($v) && ($v === [] ? false : !array_is_list($v))) return true;
            if ($x === 'object' && $v === []) return true;   // leeres Objekt
            if ($x === 'array' && is_array($v) && array_is_list($v)) return true;
            if ($x === 'string' && is_string($v)) return true;
            if ($x === 'integer' && is_int($v)) return true;
            if ($x === 'number' && (is_int($v) || is_float($v))) return true;
            if ($x === 'boolean' && is_bool($v)) return true;
            if ($x === 'null' && $v === null) return true;
        }
        return false;
    }

    private const TYPE_DE = ['object' => 'ein Objekt', 'array' => 'eine Liste', 'string' => 'Text', 'integer' => 'eine ganze Zahl', 'number' => 'eine Zahl', 'boolean' => 'true oder false', 'null' => 'null'];

    /** Rekursive Prüfung gegen einen Schema-Knoten; Fehler auf Deutsch mit Stelle */
    public static function validate($v, array $s, array $path, $root, array &$err): void
    {
        $loc = fn() => self::where($path, $root);
        $field = $path ? (string)end($path) : '';
        if (isset($s['type']) && !self::typeOk($v, $s['type'])) {
            $err[] = $loc() . ' muss ' . implode(' oder ', array_map(fn($t) => self::TYPE_DE[$t] ?? $t, (array)$s['type'])) . ' sein.';
            return;
        }
        if (array_key_exists('const', $s) && $v !== $s['const']) {
            $err[] = $field === 'label' ? $loc() . ' muss genau „' . $s['const'] . '“ sein, ist aber „' . (is_scalar($v) ? (string)$v : '…') . '“.' : $loc() . ' muss ' . json_encode($s['const'], JSON_UNESCAPED_UNICODE) . ' sein.';
            return;
        }
        if (isset($s['enum']) && !in_array($v, $s['enum'], true)) { $err[] = $loc() . ' = „' . (is_scalar($v) ? (string)$v : '…') . '“, erlaubt: ' . implode(', ', $s['enum']) . '.'; return; }
        if (is_int($v) || is_float($v)) {
            $min = $s['minimum'] ?? null; $max = $s['maximum'] ?? null;
            if (($min !== null && $v < $min) || ($max !== null && $v > $max)) {
                $err[] = $loc() . ' = ' . $v . ', erlaubt ist ' . ($min !== null && $max !== null ? "$min bis $max" : ($min !== null ? "mindestens $min" : "höchstens $max")) . '.';
            }
        }
        if (is_string($v)) {
            $len = mb_strlen($v);
            if (isset($s['minLength']) && $len < $s['minLength']) $err[] = $loc() . ($len === 0 ? ' ist leer.' : ' ist zu kurz (mindestens ' . $s['minLength'] . ' Zeichen).');
            if (isset($s['maxLength']) && $len > $s['maxLength']) $err[] = $loc() . ' ist zu lang (' . $len . ' Zeichen, höchstens ' . $s['maxLength'] . ').';
            if (isset($s['pattern']) && !preg_match('/' . str_replace('/', '\/', $s['pattern']) . '/u', $v)) $err[] = $loc() . ' = „' . $v . '“ hat das falsche Format (' . self::patternHint($s['pattern']) . ').';
        }
        if (is_array($v) && array_is_list($v) && (($s['type'] ?? null) === 'array' || in_array('array', (array)($s['type'] ?? []), true))) {
            $n = count($v);
            if ($field === 'optionen' && ((isset($s['minItems']) && $n < $s['minItems']) || (isset($s['maxItems']) && $n > $s['maxItems']))) $err[] = $loc() . ": $n Optionen, nötig sind genau " . ($s['minItems'] ?? 5) . '.';
            else {
                if (isset($s['minItems']) && $n < $s['minItems']) $err[] = $loc() . ' braucht mindestens ' . $s['minItems'] . ' Eintrag/Einträge.';
                if (isset($s['maxItems']) && $n > $s['maxItems']) $err[] = $loc() . ' hat ' . $n . ' Einträge, höchstens ' . $s['maxItems'] . '.';
            }
            if (isset($s['items'])) foreach ($v as $i => $x) self::validate($x, $s['items'], array_merge($path, [$i]), $root, $err);
            return;
        }
        if (is_array($v) && (($s['type'] ?? null) === 'object' || in_array('object', (array)($s['type'] ?? []), true))) {
            foreach ((array)($s['required'] ?? []) as $r) if (!array_key_exists($r, $v)) $err[] = ($path ? $loc() . ': ' : '') . 'Feld „' . $r . '“ fehlt.';
            $props = (array)($s['properties'] ?? []);
            foreach ($v as $k => $x) {
                if (isset($props[$k])) self::validate($x, $props[$k], array_merge($path, [$k]), $root, $err);
                elseif (isset($s['additionalProperties']) && is_array($s['additionalProperties'])) self::validate($x, $s['additionalProperties'], array_merge($path, [$k]), $root, $err);
                elseif (($s['additionalProperties'] ?? true) === false) $err[] = ($path ? $loc() . ': ' : '') . 'unbekanntes Feld „' . $k . '“.';
            }
        }
    }

    private static function patternHint(string $p): string
    {
        if (preg_match('/^\^([A-Z]+)\[0-9\]\+\$$/', $p, $m)) return 'erwartet z. B. ' . $m[1] . '1';
        return 'Muster ' . $p;
    }

    // ------------------------------------------------------------------ Prüfen und Vorschau (speichert nichts)

    /**
     * Prüft einen JSON-Text vollständig. Rückgabe: ok, errors[], warnings[], summary, unit, part, existing (bisherige Importe dieser Einheit).
     */
    public static function check(string $text, string $name = ''): array
    {
        $res = ['ok' => false, 'name' => $name, 'errors' => [], 'warnings' => [], 'summary' => null, 'unit' => null, 'part' => null, 'existing' => [], 'einheit_id' => null];
        if (strlen($text) > self::MAX_BYTES) { $res['errors'][] = 'Die Datei ist zu groß (höchstens 2 MB).'; return $res; }
        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $text));
        // Chat-Antworten enthalten oft ```json … ``` – nur den JSON-Teil nehmen
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $m)) $text = $m[1];
        elseif (!str_starts_with($text, '{') && ($a = strpos($text, '{')) !== false && ($b = strrpos($text, '}')) !== false) $text = substr($text, $a, $b - $a + 1);
        try { $j = json_decode($text, true, 64, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { $res['errors'][] = 'Kein gültiges JSON: ' . self::jsonErr($e->getMessage()) . '. Bitte die Datei unverändert aus dem Chat übernehmen.'; return $res; }
        if (!is_array($j) || array_is_list($j)) { $res['errors'][] = 'Die Datei muss ein JSON-Objekt sein (beginnt mit {).'; return $res; }
        if (!empty($j['nur_beispiel']) && !self::$testMode) { $res['errors'][] = 'Das ist eine Beispieldatei („nur_beispiel: true“). Sie wird nie in den echten Pool importiert.'; return $res; }
        $err = [];
        self::validate($j, self::schema(), [], $j, $err);
        $res['einheit_id'] = is_string($j['einheit']['einheit_id'] ?? null) ? $j['einheit']['einheit_id'] : null;
        if ($err) { $res['errors'] = array_values(array_unique($err)); return $res; }

        // Bezug zum Plan
        $e = $j['einheit'];
        $u = self::unitFor($e['einheit_id']);
        if (!$u) { $res['errors'][] = 'einheit_id „' . $e['einheit_id'] . '“ gibt es im Plan nicht. Bitte den Auftrag in der App neu kopieren (nie selbst erfinden).'; return $res; }
        $res['unit'] = ['id' => $u['id'], 'code' => $u['code'], 'title' => $u['title'], 'subject' => $u['subject'], 'page_from' => $u['page_from'], 'page_to' => $u['page_to']];
        if ((int)$e['seite_von'] !== $u['page_from'] || (int)$e['seite_bis'] !== $u['page_to'])
            $err[] = 'Seitenbereich ' . $e['seite_von'] . '–' . $e['seite_bis'] . ' passt nicht zur Einheit (' . $u['page_from'] . '–' . $u['page_to'] . ').';
        if ((int)$e['kapitel_nr'] !== (int)$u['chapter_nr'] || (int)$e['unterkapitel_nr'] !== (int)$u['unit_nr'])
            $err[] = 'Kapitel/Unterkapitel ' . $e['kapitel_nr'] . '.' . $e['unterkapitel_nr'] . ' passt nicht zur einheit_id (' . $u['code'] . ').';
        if ($e['teil']['nr'] > $e['teil']['von']) $err[] = 'Teil ' . $e['teil']['nr'] . ' von ' . $e['teil']['von'] . ' ist unmöglich.';
        $res['part'] = ['nr' => (int)$e['teil']['nr'], 'of' => (int)$e['teil']['von']];

        // IDs eindeutig, Verweise, Seiten im Bereich
        $inRange = fn($p) => $p === null || ((int)$p >= $u['page_from'] && (int)$p <= $u['page_to']);
        $lz = [];
        foreach (array_merge(['lernziele'], array_keys(array_diff_key(self::SECTION, ['lernziele' => 1]))) as $sec) {
            $seen = [];
            foreach ((array)($j[$sec] ?? []) as $i => $x) {
                $id = (string)$x['id'];
                if (isset($seen[$id])) $err[] = self::SECTION[$sec] . " $id: ID kommt doppelt vor.";
                $seen[$id] = true;
                if ($sec === 'lernziele') $lz[$id] = true;
                if (!$inRange($x['seite'] ?? null)) $err[] = self::SECTION[$sec] . " $id: Seite " . $x['seite'] . ' liegt außerhalb von ' . $u['page_from'] . '–' . $u['page_to'] . '.';
                foreach ((array)($x['lernziel_ids'] ?? []) as $ref) if (!isset($lz[$ref]) && !in_array($ref, array_column((array)$j['lernziele'], 'id'), true)) $err[] = self::SECTION[$sec] . " $id: Lernziel $ref gibt es nicht.";
            }
        }
        foreach ((array)$j['fragen'] as $q) {
            $opts = array_map(fn($o) => NwImport::norm((string)$o), $q['optionen']);
            if (count(array_unique($opts)) < 5) $err[] = 'Frage ' . $q['id'] . ': zwei Optionen sind gleich.';
        }
        foreach (['seiten_gelesen', 'seiten_fehlend'] as $k) foreach ((array)$j['quelle'][$k] as $p) if (!$inRange($p)) $err[] = "quelle.$k: Seite $p liegt außerhalb von " . $u['page_from'] . '–' . $u['page_to'] . '.';
        foreach ((array)$j['quelle']['unsichere_stellen'] as $x) if (!$inRange($x['seite'])) $err[] = 'Unsichere Stelle: Seite ' . $x['seite'] . ' liegt außerhalb des Bereichs.';
        if (!$inRange($j['relevanz']['seite'] ?? null)) $err[] = 'Relevanz: Seite ' . $j['relevanz']['seite'] . ' liegt außerhalb des Bereichs.';
        foreach (array_keys((array)$j['abdeckung']['lernziele']) as $k) if (!isset($lz[$k])) $err[] = "Abdeckung: Lernziel $k gibt es nicht.";
        if ($err) { $res['errors'] = array_values(array_unique($err)); return $res; }

        // Warnungen (Import ist trotzdem möglich)
        $w = [];
        if ($j['quelle']['seiten_fehlend']) $w[] = count($j['quelle']['seiten_fehlend']) . ' Seite(n) fehlen laut Chat: ' . implode(', ', array_slice($j['quelle']['seiten_fehlend'], 0, 12)) . '.';
        foreach ($j['quelle']['unsichere_stellen'] as $x) $w[] = 'Unsicher S. ' . $x['seite'] . ': ' . mb_substr($x['beschreibung'], 0, 140);
        if ($j['relevanz']['sicherheit'] !== 'sicher') $w[] = 'Relevanz ' . ($j['relevanz']['sicherheit'] === 'nicht_gefunden' ? 'im Buch nicht gefunden' : 'unsicher') . '.';
        foreach ($j['abdeckung']['lernziele'] as $k => $c) if ((int)$c['fragen'] === 0) $w[] = "Lernziel $k hat keine Frage.";
        if (!$j['pruefung']['zweite_durchsicht']) $w[] = 'Der Chat hat keine zweite Durchsicht gemacht.';
        if (array_filter($j['fragen'], fn($q) => $q['typ'] === 'rechnung') && !$j['pruefung']['rechnungen_nachgerechnet']) $w[] = 'Rechenfragen wurden laut Chat nicht nachgerechnet.';
        foreach ((array)$j['pruefung']['hinweise'] as $h) $w[] = 'Hinweis vom Chat: ' . mb_substr((string)$h, 0, 160);
        $unsure = count(array_filter($j['karten'], fn($c) => !empty($c['unsicher'])));
        if ($unsure) $w[] = "$unsure Karte(n) als unsicher markiert.";
        $res['warnings'] = $w;
        $res['summary'] = ['relevanz' => $j['relevanz']['stufe'], 'relevanz_text' => $j['relevanz']['text_im_buch'] ?? null, 'lernziele' => count($j['lernziele']),
            'lernziel_texte' => array_map(fn($x) => $x['id'] . ' ' . $x['text'], $j['lernziele']),
            'karten' => count($j['karten']), 'fragen' => count($j['fragen']), 'begriffe' => count($j['begriffe'] ?? []), 'formeln' => count($j['formeln'] ?? []), 'regeln' => count($j['regeln'] ?? []),
            'abdeckung' => (int)$j['abdeckung']['geschaetzte_inhaltsabdeckung_prozent'], 'fehlend' => $j['quelle']['seiten_fehlend'], 'unsicher' => count($j['quelle']['unsichere_stellen']),
            'nicht_abgedeckt' => (array)($j['abdeckung']['nicht_abgedeckt'] ?? [])];
        $res['existing'] = array_map(fn($r) => ['id' => (int)$r['id'], 'part_no' => (int)$r['part_no'], 'part_of' => (int)$r['part_of'], 'version' => (int)$r['version'], 'at' => $r['created_at'], 'mode' => $r['mode']],
            Db::all("SELECT id, part_no, part_of, version, created_at, mode FROM d3_lern_imports WHERE unit_id = ? AND status = 'aktiv' ORDER BY id", [$u['id']]));
        $res['same_part'] = (bool)array_filter($res['existing'], fn($x) => $x['part_no'] === $res['part']['nr']);
        $res['ok'] = true;
        $res['data'] = $j;
        return $res;
    }

    private static function jsonErr(string $m): string
    {
        return match (true) {
            str_contains($m, 'Syntax') => 'Syntaxfehler (Komma, Klammer oder Anführungszeichen)',
            str_contains($m, 'UTF-8') => 'ungültige Zeichen (Kodierung muss UTF-8 sein)',
            str_contains($m, 'depth') => 'zu tief verschachtelt',
            default => $m,
        };
    }

    // ------------------------------------------------------------------ Übernehmen

    /** Kartentyp aus dem Schema → gespeicherter Typ (Formel-Modus erkennt „formel“) */
    private static function ext(int $partOf, int $partNo, string $id): string
    {
        return $partOf > 1 ? "t$partNo-$id" : $id;
    }

    /**
     * Speichert eine geprüfte Datei. $mode: neu | ersetzen | ergaenzung (bei vorhandenem Import desselben Teils muss ersetzen oder ergaenzung gewählt sein).
     */
    public static function apply(string $text, string $mode = 'neu', string $name = ''): array
    {
        $c = self::check($text, $name);
        if (!$c['ok']) throw new InvalidArgumentException(implode(' ', array_slice($c['errors'], 0, 5)));
        if ($c['same_part'] && !in_array($mode, ['ersetzen', 'ergaenzung'], true)) throw new InvalidArgumentException('Diese Einheit (Teil ' . $c['part']['nr'] . ') ist schon importiert. Bitte „Ersetzen“ oder „Als Ergänzung“ wählen.');
        if (!$c['same_part']) $mode = 'neu';
        $j = $c['data']; $uid = $c['unit']['id']; $pn = $c['part']['nr']; $po = $c['part']['of'];
        $ch = ['cards_new' => [], 'cards_upd' => [], 'cards_off' => [], 'q_new' => [], 'q_upd' => [], 'q_off' => [], 'goals_new' => [], 'goals_upd' => [], 'extras_new' => [], 'extras_upd' => [], 'extras_off' => [], 'unit_before' => null, 'prev_imports' => []];
        Db::begin();
        try {
            $ver = (int)Db::value('SELECT COALESCE(MAX(version), 0) FROM d3_lern_imports WHERE unit_id = ?', [$uid]) + 1;
            Db::run('INSERT INTO d3_lern_imports (unit_id, einheit_id, part_no, part_of, mode, version, file_name, payload, summary_json) VALUES (?,?,?,?,?,?,?,?,?)',
                [$uid, $j['einheit']['einheit_id'], $pn, $po, $mode, $ver, mb_substr($name, 0, 160), json_encode($j, JSON_UNESCAPED_UNICODE), json_encode($c['summary'] + ['warnings' => $c['warnings']], JSON_UNESCAPED_UNICODE)]);
            $iid = (int)Db::pdo()->lastInsertId();
            $u = Db::one('SELECT relevance, relevance_src, import_status FROM d3_nw_units WHERE id = ?', [$uid]);
            $ch['unit_before'] = $u;
            if ($mode === 'ersetzen') foreach (Db::all("SELECT id FROM d3_lern_imports WHERE unit_id = ? AND part_no = ? AND status = 'aktiv' AND id <> ?", [$uid, $pn, $iid]) as $r) {
                Db::run("UPDATE d3_lern_imports SET status = 'ersetzt' WHERE id = ?", [$r['id']]); $ch['prev_imports'][] = (int)$r['id'];
            }
            // Lernziele (Nummer = LZ-Nummer, bei mehreren Teilen versetzt um 100 je Teil)
            $goalId = [];
            foreach ($j['lernziele'] as $g) {
                $nr = (int)substr($g['id'], 2) + ($po > 1 ? 100 * ($pn - 1) : 0);
                $ex = self::ext($po, $pn, $g['id']);
                $old = Db::one('SELECT * FROM d3_nw_goals WHERE unit_id = ? AND (ext_id = ? OR nr = ?) ORDER BY ext_id = ? DESC LIMIT 1', [$uid, $ex, $nr, $ex]);
                if ($old) {
                    if ($mode !== 'ergaenzung') { $ch['goals_upd'][] = $old; Db::run('UPDATE d3_nw_goals SET text = ?, operator = ?, page = ?, ext_id = ?, import_id = ? WHERE id = ?', [mb_substr($g['text'], 0, 600), mb_substr($g['operator'], 0, 30), $g['seite'], $ex, $iid, $old['id']]); }
                    $goalId[$g['id']] = (int)$old['id'];
                } else {
                    Db::run('INSERT INTO d3_nw_goals (unit_id, nr, text, operator, page, ext_id, import_id) VALUES (?,?,?,?,?,?,?)', [$uid, min(127, $nr), mb_substr($g['text'], 0, 600), mb_substr($g['operator'], 0, 30), $g['seite'], $ex, $iid]);
                    $goalId[$g['id']] = (int)Db::pdo()->lastInsertId(); $ch['goals_new'][] = $goalId[$g['id']];
                }
            }
            $rel = $j['relevanz']['stufe'];
            $firstGoal = fn(array $x) => isset($x['lernziel_ids'][0]) ? ($goalId[$x['lernziel_ids'][0]] ?? null) : null;
            $goalIds = fn(array $x) => implode(',', array_filter(array_map(fn($r) => $goalId[$r] ?? null, (array)($x['lernziel_ids'] ?? []))));
            // Karten: Identität = ext_id (bei gleicher ID bleibt der Lernstand), sonst gleicher Text
            $seenCards = [];
            foreach ($j['karten'] as $k) {
                $ex = self::ext($po, $pn, $k['id']);
                $seenCards[] = $ex;
                $h = NwCards::hash($k['vorderseite']);
                $old = Db::one("SELECT * FROM d3_nw_cards WHERE unit_id = ? AND (ext_id = ? OR hash = ?) ORDER BY status <> 'geloescht' DESC, ext_id = ? DESC LIMIT 1", [$uid, $ex, $h, $ex]);   // Gelöschtes wird wiederbelebt (Statistik bleibt)
                $vals = ['ctype' => $k['typ'], 'front' => mb_substr($k['vorderseite'], 0, 1000), 'back' => mb_substr($k['rueckseite'], 0, 2000), 'source' => '', 'page' => $k['seite'], 'relevance' => $rel,
                    'goal_id' => $firstGoal($k), 'goal_ids' => $goalIds($k), 'hint' => mb_substr((string)($k['hinweis'] ?? ''), 0, 500), 'weight' => $k['wichtigkeit'], 'unsure_flag' => (int)!empty($k['unsicher']), 'ext_id' => $ex, 'import_id' => $iid];
                if ($old) {
                    if ($mode === 'ergaenzung' && $old['status'] !== 'geloescht') continue;   // Ergänzung: Vorhandenes bleibt unverändert
                    $ch['cards_upd'][] = array_intersect_key($old, $vals + ['id' => 1, 'status' => 1, 'hash' => 1, 'origin' => 1]);
                    $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($vals)));
                    $dupHash = Db::value('SELECT id FROM d3_nw_cards WHERE unit_id = ? AND hash = ? AND id <> ?', [$uid, $h, $old['id']]);
                    Db::run("UPDATE d3_nw_cards SET $set, hash = ?, origin = 'import', status = IF(status IN ('ersetzt','gemeldet','geloescht'), 'aktiv', status), report_note = IF(status = 'gemeldet', '', report_note) WHERE id = ?", array_merge(array_values($vals), [$dupHash ? sha1($h . '#' . $old['id']) : $h, $old['id']]));
                } else {
                    $f = array_keys($vals);
                    Db::run('INSERT INTO d3_nw_cards (unit_id, ' . implode(', ', $f) . ", hash, origin, difficulty, due) VALUES (?, " . implode(', ', array_fill(0, count($f), '?')) . ", ?, 'import', 2, ?)", array_merge([$uid], array_values($vals), [$h, today()]));
                    $ch['cards_new'][] = (int)Db::pdo()->lastInsertId();
                }
            }
            // Fragen: genau 5 Optionen, Label wird gespeichert
            $seenQ = [];
            foreach ($j['fragen'] as $q) {
                $ex = self::ext($po, $pn, $q['id']);
                $seenQ[] = $ex;
                $h = NwCards::hash($q['frage']);
                $old = Db::one("SELECT * FROM d3_nw_questions WHERE unit_id = ? AND (ext_id = ? OR hash = ?) ORDER BY status <> 'geloescht' DESC, ext_id = ? DESC LIMIT 1", [$uid, $ex, $h, $ex]);   // Gelöschtes wird wiederbelebt (Statistik bleibt)
                $vals = ['stem' => mb_substr($q['frage'], 0, 1000), 'options_json' => json_encode($q['optionen'], JSON_UNESCAPED_UNICODE), 'correct' => $q['richtig'], 'explanation' => mb_substr($q['erklaerung'], 0, 1500),
                    'source' => mb_substr($q['quellsatz'], 0, 1000), 'page' => $q['seite'], 'relevance' => $rel, 'goal_id' => $firstGoal($q), 'goal_ids' => $goalIds($q), 'qtyp' => $q['typ'], 'workings' => $q['rechenweg'] ?? null,
                    'label' => self::LABEL, 'difficulty' => $q['schwierigkeit'], 'weight' => $q['wichtigkeit'], 'ext_id' => $ex, 'import_id' => $iid];
                if ($old) {
                    if ($mode === 'ergaenzung' && $old['status'] !== 'geloescht') continue;
                    $ch['q_upd'][] = array_intersect_key($old, $vals + ['id' => 1, 'status' => 1, 'hash' => 1, 'checked' => 1, 'origin' => 1]);
                    $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($vals)));
                    $dupHash = Db::value('SELECT id FROM d3_nw_questions WHERE unit_id = ? AND hash = ? AND id <> ?', [$uid, $h, $old['id']]);
                    Db::run("UPDATE d3_nw_questions SET $set, hash = ?, origin = 'import', checked = 'ok', status = 'aktiv', report_note = '' WHERE id = ?", array_merge(array_values($vals), [$dupHash ? sha1($h . '#' . $old['id']) : $h, $old['id']]));
                } else {
                    $f = array_keys($vals);
                    Db::run('INSERT INTO d3_nw_questions (unit_id, ' . implode(', ', $f) . ", hash, origin, checked, status) VALUES (?, " . implode(', ', array_fill(0, count($f), '?')) . ", ?, 'import', 'ok', 'aktiv')", array_merge([$uid], array_values($vals), [$h]));
                    $ch['q_new'][] = (int)Db::pdo()->lastInsertId();
                }
            }
            // Begriffe, Formeln, Regeln
            $seenX = [];
            foreach (['begriffe' => 'begriff', 'formeln' => 'formel', 'regeln' => 'regel'] as $sec => $kind) foreach ((array)($j[$sec] ?? []) as $x) {
                $ex = self::ext($po, $pn, $x['id']);
                $seenX[$kind][] = $ex;
                $old = Db::one('SELECT * FROM d3_lern_extras WHERE unit_id = ? AND kind = ? AND ext_id = ?', [$uid, $kind, $ex]);
                if ($old) {
                    if ($mode === 'ergaenzung' && $old['status'] === 'aktiv') continue;
                    $ch['extras_upd'][] = $old;
                    Db::run("UPDATE d3_lern_extras SET data_json = ?, page = ?, weight = ?, import_id = ?, status = 'aktiv' WHERE id = ?", [json_encode($x, JSON_UNESCAPED_UNICODE), $x['seite'], $x['wichtigkeit'], $iid, $old['id']]);
                } else {
                    Db::run('INSERT INTO d3_lern_extras (unit_id, import_id, kind, ext_id, data_json, page, weight) VALUES (?,?,?,?,?,?,?)', [$uid, $iid, $kind, $ex, json_encode($x, JSON_UNESCAPED_UNICODE), $x['seite'], $x['wichtigkeit']]);
                    $ch['extras_new'][] = (int)Db::pdo()->lastInsertId();
                }
            }
            // Ersetzen: was im neuen Stand dieses Teils fehlt, wird stillgelegt (Statistik bleibt)
            if ($mode === 'ersetzen') {
                $pref = $po > 1 ? "t$pn-%" : '%';
                foreach (Db::all("SELECT id, status FROM d3_nw_cards WHERE unit_id = ? AND origin = 'import' AND ext_id LIKE ? AND status IN ('aktiv','gemeldet')", [$uid, $pref]) as $r) {
                    $e = (string)Db::value('SELECT ext_id FROM d3_nw_cards WHERE id = ?', [$r['id']]);
                    if ($po === 1 && str_starts_with($e, 't')) continue;
                    if (!in_array($e, $seenCards, true)) { $ch['cards_off'][] = ['id' => (int)$r['id'], 'status' => $r['status']]; Db::run("UPDATE d3_nw_cards SET status = 'ersetzt' WHERE id = ?", [$r['id']]); }
                }
                foreach (Db::all("SELECT id, status, ext_id FROM d3_nw_questions WHERE unit_id = ? AND origin = 'import' AND ext_id LIKE ? AND status IN ('aktiv','gemeldet','pausiert')", [$uid, $pref]) as $r) {
                    if ($po === 1 && str_starts_with((string)$r['ext_id'], 't')) continue;
                    if (!in_array($r['ext_id'], $seenQ, true)) { $ch['q_off'][] = ['id' => (int)$r['id'], 'status' => $r['status']]; Db::run("UPDATE d3_nw_questions SET status = 'ersetzt' WHERE id = ?", [$r['id']]); }
                }
                foreach (Db::all("SELECT id, kind, ext_id FROM d3_lern_extras WHERE unit_id = ? AND ext_id LIKE ? AND status = 'aktiv'", [$uid, $pref]) as $r) {
                    if ($po === 1 && str_starts_with((string)$r['ext_id'], 't')) continue;
                    if (!in_array($r['ext_id'], $seenX[$r['kind']] ?? [], true)) { $ch['extras_off'][] = (int)$r['id']; Db::run("UPDATE d3_lern_extras SET status = 'ersetzt' WHERE id = ?", [$r['id']]); }
                }
            }
            // Relevanz aus dem Buch übernehmen (nur wenn sicher und noch nicht selbst bestätigt)
            if ($rel !== null && $j['relevanz']['sicherheit'] === 'sicher' && ($u['relevance_src'] ?? '') !== 'bestaetigt') Db::run("UPDATE d3_nw_units SET relevance = ?, relevance_src = 'import' WHERE id = ?", [$rel, $uid]);
            Db::run('UPDATE d3_lern_imports SET changes_json = ? WHERE id = ?', [json_encode($ch, JSON_UNESCAPED_UNICODE), $iid]);
            self::refreshStatus($uid);
            Db::commit();
        } catch (Throwable $e) { Db::rollBack(); throw $e; }
        app_log('Lern-Import ' . $j['einheit']['einheit_id'] . " Teil $pn/$po ($mode): " . count($ch['cards_new']) . ' Karten neu, ' . count($ch['q_new']) . ' Fragen neu');
        return ['import_id' => $iid, 'mode' => $mode, 'unit' => $c['unit'], 'part' => $c['part'], 'status' => self::unitStatus($uid),
            'counts' => ['karten_neu' => count($ch['cards_new']), 'karten_geaendert' => count($ch['cards_upd']), 'karten_stillgelegt' => count($ch['cards_off']),
                'fragen_neu' => count($ch['q_new']), 'fragen_geaendert' => count($ch['q_upd']), 'fragen_stillgelegt' => count($ch['q_off']), 'lernziele' => count($j['lernziele']),
                'extras' => count($ch['extras_new']) + count($ch['extras_upd'])]];
    }

    /** Import-Status der Einheit: offen | teilimport | importiert | fehler (gemeldete Einträge) */
    public static function refreshStatus(int $uid): string
    {
        $rows = Db::all("SELECT part_no, part_of FROM d3_lern_imports WHERE unit_id = ? AND status = 'aktiv'", [$uid]);
        if (!$rows) $st = 'offen';
        else {
            $of = max(array_map(fn($r) => (int)$r['part_of'], $rows));
            $have = array_unique(array_map(fn($r) => (int)$r['part_no'], $rows));
            $st = count(array_intersect(range(1, $of), $have)) === $of ? 'importiert' : 'teilimport';
            $rep = (int)Db::value("SELECT (SELECT COUNT(*) FROM d3_nw_cards WHERE unit_id = ? AND status = 'gemeldet') + (SELECT COUNT(*) FROM d3_nw_questions WHERE unit_id = ? AND status = 'gemeldet')", [$uid, $uid]);
            if ($rep > 0 && $st === 'importiert') $st = 'fehler';
        }
        Db::run('UPDATE d3_nw_units SET import_status = ? WHERE id = ?', [$st, $uid]);
        return $st;
    }

    public static function unitStatus(int $uid): array
    {
        $rows = Db::all("SELECT part_no, part_of, version, created_at FROM d3_lern_imports WHERE unit_id = ? AND status = 'aktiv' ORDER BY part_no", [$uid]);
        $of = $rows ? max(array_map(fn($r) => (int)$r['part_of'], $rows)) : 0;
        $have = array_map(fn($r) => (int)$r['part_no'], $rows);
        $missing = $of ? array_values(array_diff(range(1, $of), $have)) : [];
        return ['status' => (string)Db::value('SELECT import_status FROM d3_nw_units WHERE id = ?', [$uid]), 'parts' => $of, 'have' => $have, 'missing' => $missing,
            'text' => $missing ? implode(', ', array_map(fn($m) => "Teil $m von $of fehlt", $missing)) : ($rows ? 'vollständig importiert' : 'noch ohne Import')];
    }

    // ------------------------------------------------------------------ Rückgängig

    /** Macht den letzten aktiven Import einer Einheit rückgängig (ältere erst danach, damit nichts durcheinander kommt) */
    public static function undo(int $importId): array
    {
        $imp = Db::one('SELECT * FROM d3_lern_imports WHERE id = ?', [$importId]);
        if (!$imp || $imp['status'] !== 'aktiv') throw new InvalidArgumentException('Dieser Import ist nicht mehr aktiv.');
        $latest = (int)Db::value("SELECT MAX(id) FROM d3_lern_imports WHERE unit_id = ? AND status = 'aktiv'", [$imp['unit_id']]);
        if ($latest !== (int)$imp['id']) throw new InvalidArgumentException('Bitte zuerst den neueren Import dieser Einheit rückgängig machen.');
        $ch = (array)json_decode((string)$imp['changes_json'], true);
        Db::begin();
        try {
            // Neu angelegt → stilllegen (nie löschen, falls schon geübt wurde: die Antworten bleiben in der Statistik)
            foreach ($ch['cards_new'] ?? [] as $id) Db::run("UPDATE d3_nw_cards SET status = 'geloescht' WHERE id = ?", [$id]);
            foreach ($ch['q_new'] ?? [] as $id) Db::run("UPDATE d3_nw_questions SET status = 'geloescht' WHERE id = ?", [$id]);
            foreach ($ch['extras_new'] ?? [] as $id) Db::run("UPDATE d3_lern_extras SET status = 'geloescht' WHERE id = ?", [$id]);
            foreach ($ch['goals_new'] ?? [] as $id) {
                $used = (int)Db::value('SELECT COUNT(*) FROM d3_nw_answers WHERE goal_id = ?', [$id]);
                if ($used === 0) Db::run('DELETE FROM d3_nw_goals WHERE id = ? AND passed_at IS NULL', [$id]);
            }
            // Geändert → alten Stand zurück (Lernstand der Karte blieb ohnehin unverändert)
            foreach ($ch['cards_upd'] ?? [] as $old) self::restore('d3_nw_cards', $old);
            foreach ($ch['q_upd'] ?? [] as $old) self::restore('d3_nw_questions', $old);
            foreach ($ch['goals_upd'] ?? [] as $old) self::restore('d3_nw_goals', array_intersect_key($old, array_flip(['id', 'text', 'operator', 'page', 'ext_id', 'import_id'])));
            foreach ($ch['extras_upd'] ?? [] as $old) self::restore('d3_lern_extras', array_intersect_key($old, array_flip(['id', 'data_json', 'page', 'weight', 'import_id', 'status'])));
            foreach ($ch['cards_off'] ?? [] as $x) Db::run('UPDATE d3_nw_cards SET status = ? WHERE id = ?', [$x['status'], $x['id']]);
            foreach ($ch['q_off'] ?? [] as $x) Db::run('UPDATE d3_nw_questions SET status = ? WHERE id = ?', [$x['status'], $x['id']]);
            foreach ($ch['extras_off'] ?? [] as $id) Db::run("UPDATE d3_lern_extras SET status = 'aktiv' WHERE id = ?", [$id]);
            foreach ($ch['prev_imports'] ?? [] as $id) Db::run("UPDATE d3_lern_imports SET status = 'aktiv' WHERE id = ?", [$id]);
            if (!empty($ch['unit_before'])) Db::run('UPDATE d3_nw_units SET relevance = ?, relevance_src = ? WHERE id = ?', [$ch['unit_before']['relevance'], $ch['unit_before']['relevance_src'], $imp['unit_id']]);
            Db::run("UPDATE d3_lern_imports SET status = 'rueckgaengig' WHERE id = ?", [$importId]);
            self::refreshStatus((int)$imp['unit_id']);
            Db::commit();
        } catch (Throwable $e) { Db::rollBack(); throw $e; }
        app_log('Lern-Import rückgängig: ' . $imp['einheit_id'] . ' Version ' . $imp['version']);
        return ['undone' => (int)$importId, 'status' => self::unitStatus((int)$imp['unit_id'])];
    }

    private static function restore(string $table, array $old): void
    {
        $id = (int)$old['id']; unset($old['id']);
        if (!$old) return;
        Db::run("UPDATE $table SET " . implode(', ', array_map(fn($f) => "`$f` = ?", array_keys($old))) . ' WHERE id = ?', array_merge(array_values($old), [$id]));
    }

    // ------------------------------------------------------------------ Übersicht, Protokoll, Fehlerbericht

    /** Alle Einheiten mit Import-Status und Zahl der Karten/Fragen; $filter = 'ohne' zeigt nur Einheiten ohne Import */
    public static function overview(string $filter = ''): array
    {
        $cnt = [];
        foreach (Db::all("SELECT unit_id, COUNT(*) n FROM d3_nw_cards WHERE status = 'aktiv' GROUP BY unit_id") as $r) $cnt[(int)$r['unit_id']]['k'] = (int)$r['n'];
        foreach (Db::all("SELECT unit_id, COUNT(*) n FROM d3_nw_questions WHERE status = 'aktiv' GROUP BY unit_id") as $r) $cnt[(int)$r['unit_id']]['f'] = (int)$r['n'];
        foreach (Db::all("SELECT unit_id, COUNT(*) n FROM d3_nw_cards WHERE status = 'gemeldet' GROUP BY unit_id") as $r) $cnt[(int)$r['unit_id']]['m'] = (int)$r['n'];
        $st = [];
        foreach (Db::all('SELECT id, import_status FROM d3_nw_units') as $r) $st[(int)$r['id']] = $r['import_status'];
        $out = [];
        foreach (NwPlan::units() as $u) {
            $s = $st[$u['id']] ?? 'offen';
            if ($filter === 'ohne' && $s !== 'offen') continue;
            $out[] = ['id' => $u['id'], 'einheit_id' => self::einheitId($u), 'subject' => $u['subject'], 'code' => $u['code'], 'title' => $u['title'], 'pages' => $u['page_from'] . '–' . $u['page_to'],
                'status' => $s, 'karten' => $cnt[$u['id']]['k'] ?? 0, 'fragen' => $cnt[$u['id']]['f'] ?? 0, 'gemeldet' => $cnt[$u['id']]['m'] ?? 0, 'phase' => NwPlan::phaseOfUnit($u)];
        }
        $counts = array_count_values(array_column($out, 'status'));
        return ['units' => $out, 'counts' => $counts];
    }

    public static function log(int $limit = 50): array
    {
        return array_map(fn($r) => ['id' => (int)$r['id'], 'einheit_id' => $r['einheit_id'], 'part' => $r['part_no'] . '/' . $r['part_of'], 'mode' => $r['mode'], 'version' => (int)$r['version'],
            'status' => $r['status'], 'at' => $r['created_at'], 'file' => $r['file_name'], 'summary' => json_decode((string)$r['summary_json'], true)],
            Db::all('SELECT id, einheit_id, part_no, part_of, mode, version, status, created_at, file_name, summary_json FROM d3_lern_imports ORDER BY id DESC LIMIT ' . max(1, min(200, $limit))));
    }

    public const REPORT_REASONS = ['falsch' => 'falsch', 'unklar' => 'unklar', 'mehrdeutig' => 'mehrdeutig', 'nicht_im_buch' => 'nicht im Buch'];

    /** Karte/Frage melden: wird bis zur Korrektur aus Tests ausgeschlossen */
    public static function report(string $kind, int $id, string $reason, string $note = ''): void
    {
        if (!isset(self::REPORT_REASONS[$reason])) throw new InvalidArgumentException('Grund fehlt (falsch, unklar, mehrdeutig, nicht im Buch).');
        NwCards::report($kind, $id, self::REPORT_REASONS[$reason] . ($note !== '' ? ': ' . $note : ''));
        $uid = (int)Db::value('SELECT unit_id FROM ' . ($kind === 'q' ? 'd3_nw_questions' : 'd3_nw_cards') . ' WHERE id = ?', [$id]);
        if ($uid) self::refreshStatus($uid);
    }

    /** Text „Fehlerbericht für Claude-Chat“: ID, Einheit, Text, dein Hinweis */
    public static function reportExport(): string
    {
        $units = []; foreach (NwPlan::units(false) as $u) $units[$u['id']] = $u;
        $lines = ["Fehlerbericht dirks3n (Korrekturmodus, Schema Version 1)", ''];
        $by = [];
        foreach (Db::all("SELECT 'Karte' k, id, unit_id, ext_id, front t, report_note n FROM d3_nw_cards WHERE status = 'gemeldet' UNION ALL SELECT 'Frage', id, unit_id, ext_id, stem, report_note FROM d3_nw_questions WHERE status = 'gemeldet' ORDER BY unit_id") as $r) $by[(int)$r['unit_id']][] = $r;
        if (!$by) return "Fehlerbericht dirks3n\n\nKeine gemeldeten Karten oder Fragen.";
        foreach ($by as $uid => $rows) {
            $u = $units[$uid] ?? null;
            $lines[] = 'einheit_id: ' . ($u ? self::einheitId($u) . ' (' . $u['subject'] . ' ' . $u['code'] . ' ' . $u['title'] . ')' : "#$uid");
            foreach ($rows as $r) $lines[] = '- ' . $r['k'] . ' ' . ($r['ext_id'] ?: '#' . $r['id']) . ': „' . mb_substr(str_replace("\n", ' ', (string)$r['t']), 0, 200) . '“ – Hinweis: ' . ($r['n'] ?: '–');
            $lines[] = '';
        }
        $lines[] = 'Bitte korrigiere nur diese Einträge und liefere die vollständige Datei der Einheit neu (gleiche IDs).';
        return implode("\n", $lines);
    }
}
