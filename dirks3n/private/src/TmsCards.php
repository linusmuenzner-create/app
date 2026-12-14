<?php
declare(strict_types=1);

/**
 * Phase 6/7/4b: Lernfragen und Karteikarten aus deinem Claude-Chat (Prompt kopieren → JSON einfügen),
 * Wiederholung nach SM-2, Übungen, Zwischentest und Wochen-Boss. Keine KI-Kosten in der App.
 * Fragen und Karten werden NIE automatisch gelöscht – nur von dir, mit Bestätigung.
 */
final class TmsCards
{
    public const DEFAULT_PROMPT = 'Analysiere die angehängten Seiten aus meinem Lehrbuch ({Fach}, Kapitel {Kapitel}, Seiten {von}–{bis}). Erstelle in eigenen Worten, ohne Abschrift des Buchtextes: 1. 8–15 Lernfragen (Mischung aus Multiple Choice mit 4–5 Optionen, freier Antwort und, wo passend, Rechenaufgaben) mit Lösung und kurzer Erklärung, auf TMSnat-Niveau 2. Karteikarten für alle neuen Begriffe, Formeln und Regeln (Vorderseite: Begriff/Frage, Rückseite: knappe Erklärung; Formeln in LaTeX). Gib nur gültiges JSON in genau diesem Format zurück: {"fach":"","kapitel":"","seiten":[von,bis],"fragen":[{"typ":"mc|frei|rechnen","frage":"","optionen":[],"loesung":"","erklaerung":""}],"karten":[{"art":"begriff|formel|regel","vorne":"","hinten":""}]}';
    public const TYPES = ['mc' => 'Multiple Choice', 'frei' => 'Freie Antwort', 'rechnen' => 'Rechenaufgabe'];
    public const ARTS = ['begriff' => 'Begriff', 'formel' => 'Formel', 'regel' => 'Regel'];

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_tms_cards');
    }

    public static function promptTemplate(): string
    {
        $p = trim((string)Settings::get('tms_prompt', ''));
        return $p !== '' ? $p : self::DEFAULT_PROMPT;
    }

    public static function setPromptTemplate(string $p): string
    {
        $p = trim(mb_substr($p, 0, 4000));
        Settings::set('tms_prompt', $p === self::DEFAULT_PROMPT ? '' : $p);
        return self::promptTemplate();
    }

    /** Fertiger Prompt für eine Lese-Einheit */
    public static function promptFor(int $sessionId): string
    {
        $s = TmsPlan::session($sessionId);
        $u = $s['unit'] ?? null;
        $book = TmsStoff::bookName($s['book']);
        $ch = $u ? $u['chapter'] . ' ' . $u['chapter_title'] . ' – ' . implode(', ', array_map(function ($p) {
            $x = TmsStoff::get((int)$p['unit_id']);
            return $x ? $x['code'] . ' ' . $x['title'] : '';
        }, (array)($s['ref']['parts'] ?? []))) : '';
        $to = (int)(($s['result']['read_to'] ?? null) ?: $s['page_to']);
        return strtr(self::promptTemplate(), ['{Fach}' => $book, '{Kapitel}' => trim($ch, ' –'), '{von}' => (string)$s['page_from'], '{bis}' => (string)$to]);
    }

    public static function norm(string $t): string
    {
        $t = mb_strtolower(strip_tags($t));
        $t = preg_replace('/[^\p{L}\p{N}]+/u', '', $t);
        return mb_substr((string)$t, 0, 190);
    }

    /** JSON aus dem Chat lesen und prüfen (ohne zu speichern): Vorschau mit Fehlern und Doppelten */
    public static function parse(string $raw, string $book): array
    {
        $raw = trim($raw);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $raw, $m)) $raw = trim($m[1]);
        $a = strpos($raw, '{'); $b = strrpos($raw, '}');
        if ($a === false || $b === false) throw new InvalidArgumentException('Kein JSON gefunden. Bitte die komplette Antwort aus dem Chat einfügen (beginnt mit { und endet mit }).');
        $data = json_decode(substr($raw, $a, $b - $a + 1), true);
        if (!is_array($data)) throw new InvalidArgumentException('Das JSON ist nicht gültig (' . json_last_error_msg() . '). Tipp: Claude bitten „Gib nur gültiges JSON zurück“.');
        $errors = [];
        $questions = [];
        $cards = [];
        $existsQ = [];
        $existsC = [];
        foreach (Db::all('SELECT norm FROM d3_tms_questions WHERE book = ?', [$book]) as $r) $existsQ[$r['norm']] = true;
        foreach (Db::all('SELECT norm FROM d3_tms_cards WHERE book = ?', [$book]) as $r) $existsC[$r['norm']] = true;
        $seenQ = []; $seenC = [];
        foreach (array_slice((array)($data['fragen'] ?? []), 0, 60) as $i => $q) {
            $n = $i + 1;
            if (!is_array($q)) { $errors[] = "Frage $n: kein Objekt"; continue; }
            $typ = strtolower(trim((string)($q['typ'] ?? '')));
            $frage = trim((string)($q['frage'] ?? ''));
            $opt = array_values(array_filter(array_map(fn($o) => trim((string)$o), (array)($q['optionen'] ?? [])), fn($o) => $o !== ''));
            $loes = trim((string)($q['loesung'] ?? ''));
            if (!isset(self::TYPES[$typ])) { $errors[] = "Frage $n: Typ „{$typ}“ unbekannt (mc, frei oder rechnen)"; continue; }
            if ($frage === '' || $loes === '') { $errors[] = "Frage $n: Frage oder Lösung fehlt"; continue; }
            if ($typ === 'mc' && (count($opt) < 3 || count($opt) > 6)) { $errors[] = "Frage $n: Multiple Choice braucht 4–5 Optionen"; continue; }
            $norm = self::norm($frage);
            $dup = isset($existsQ[$norm]) || isset($seenQ[$norm]);
            $seenQ[$norm] = true;
            $questions[] = ['typ' => $typ, 'frage' => mb_substr($frage, 0, 2000), 'optionen' => array_map(fn($o) => mb_substr($o, 0, 500), $opt), 'loesung' => mb_substr($loes, 0, 2000),
                'erklaerung' => mb_substr(trim((string)($q['erklaerung'] ?? '')), 0, 3000), 'dup' => $dup, 'norm' => $norm];
        }
        foreach (array_slice((array)($data['karten'] ?? []), 0, 200) as $i => $c) {
            $n = $i + 1;
            if (!is_array($c)) { $errors[] = "Karte $n: kein Objekt"; continue; }
            $art = strtolower(trim((string)($c['art'] ?? 'begriff')));
            if (!isset(self::ARTS[$art])) $art = 'begriff';
            $v = trim((string)($c['vorne'] ?? '')); $h = trim((string)($c['hinten'] ?? ''));
            if ($v === '' || $h === '') { $errors[] = "Karte $n: Vorder- oder Rückseite fehlt"; continue; }
            $norm = self::norm($v);
            $dup = isset($existsC[$norm]) || isset($seenC[$norm]);
            $seenC[$norm] = true;
            $cards[] = ['art' => $art, 'vorne' => mb_substr($v, 0, 1000), 'hinten' => mb_substr($h, 0, 2000), 'dup' => $dup, 'norm' => $norm];
        }
        if (!$questions && !$cards) throw new InvalidArgumentException('Keine gültigen Fragen oder Karten gefunden.' . ($errors ? ' ' . implode('; ', array_slice($errors, 0, 3)) : ''));
        return ['fach' => (string)($data['fach'] ?? ''), 'kapitel' => (string)($data['kapitel'] ?? ''), 'seiten' => array_slice((array)($data['seiten'] ?? []), 0, 2),
            'questions' => $questions, 'cards' => $cards, 'errors' => $errors,
            'count' => ['questions' => count($questions), 'cards' => count($cards), 'dup_q' => count(array_filter($questions, fn($q) => $q['dup'])), 'dup_c' => count(array_filter($cards, fn($c) => $c['dup']))]];
    }

    /** Import speichern. Doppelte werden übersprungen, außer $withDups. */
    public static function import(int $sessionId, string $raw, bool $withDups = false): array
    {
        $s = TmsPlan::session($sessionId);
        $book = $s['book'];
        if (!isset(TmsStoff::BOOKS[$book])) throw new InvalidArgumentException('Import geht nur bei Nat-Lese-Einheiten.');
        $u = $s['unit'] ?? null;
        $chapter = $u['chapter'] ?? '';
        $p = self::parse($raw, $book);
        $q = 0; $c = 0;
        Db::begin();
        try {
            foreach ($p['questions'] as $x) {
                if ($x['dup'] && !$withDups) continue;
                Db::run('INSERT INTO d3_tms_questions (unit_id, book, chapter, typ, frage, optionen_json, loesung, erklaerung, norm, due) VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$s['unit_id'], $book, $chapter, $x['typ'], $x['frage'], json_encode($x['optionen'], JSON_UNESCAPED_UNICODE), $x['loesung'], $x['erklaerung'], $x['norm'], today()]);
                $q++;
            }
            foreach ($p['cards'] as $x) {
                if ($x['dup'] && !$withDups) continue;
                Db::run('INSERT INTO d3_tms_cards (unit_id, book, chapter, art, vorne, hinten, norm, due) VALUES (?,?,?,?,?,?,?,?)',
                    [$s['unit_id'], $book, $chapter, $x['art'], $x['vorne'], $x['hinten'], $x['norm'], (new DateTimeImmutable(today()))->modify('+1 day')->format('Y-m-d')]);
                $c++;
            }
            Db::run('UPDATE d3_tms_sessions SET import_done = 1 WHERE id = ?', [$sessionId]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        $xp = TmsGame::award('import', "s$sessionId", min(30, 5 + $q + intdiv($c, 2)));
        return ['questions' => $q, 'cards' => $c, 'skipped' => $withDups ? 0 : $p['count']['dup_q'] + $p['count']['dup_c'], 'xp' => $xp ? [$xp] : [], 'game' => TmsGame::status()];
    }

    // ------------------------------------------------------------------ Lesen, Filtern, Bearbeiten

    public static function presentCard(array $c): array
    {
        foreach (['id', 'difficult', 'flagged', 'interval_d', 'reps', 'lapses'] as $k) if (isset($c[$k])) $c[$k] = (int)$c[$k];
        $c['unit_id'] = $c['unit_id'] !== null ? (int)$c['unit_id'] : null;
        $c['book_name'] = TmsStoff::bookName($c['book']);
        $c['ef'] = round((float)$c['ef'], 2);
        $c['due_today'] = $c['due'] !== null && $c['due'] <= today();
        return $c;
    }

    public static function presentQuestion(array $q, bool $withSolution = true): array
    {
        $o = ['id' => (int)$q['id'], 'book' => $q['book'], 'book_name' => TmsStoff::bookName($q['book']), 'chapter' => $q['chapter'], 'typ' => $q['typ'], 'frage' => $q['frage'],
            'optionen' => json_decode((string)$q['optionen_json'], true) ?: [], 'difficult' => (int)$q['difficult'], 'flagged' => (int)$q['flagged'], 'unit_id' => $q['unit_id'] !== null ? (int)$q['unit_id'] : null,
            'origin' => (string)($q['origin'] ?? 'chat'), 'origin_label' => ($q['origin'] ?? '') === 'foto' ? (isset(TmsStoff::BOOKS[$q['book']]) ? 'Lernfrage (KI)' : 'Übung (KI)') : null];
        if ($withSolution) { $o['loesung'] = $q['loesung']; $o['erklaerung'] = (string)$q['erklaerung']; }
        return $o;
    }

    private static function where(array $f, string $alias = ''): array
    {
        $w = ['flagged = 0']; $p = [];
        if (!empty($f['book']) && isset(TmsStoff::BOOKS[$f['book']])) { $w[] = 'book = ?'; $p[] = $f['book']; }
        if (!empty($f['chapter'])) { $w[] = 'chapter = ?'; $p[] = (string)$f['chapter']; }
        if (!empty($f['unit_id'])) { $w[] = 'unit_id = ?'; $p[] = (int)$f['unit_id']; }
        if (!empty($f['due'])) { $w[] = '(due IS NULL OR due <= ?)'; $p[] = today(); }
        if (!empty($f['difficult'])) $w[] = 'difficult = 1';
        if (!empty($f['flagged'])) { $w[0] = 'flagged = 1'; }
        return [implode(' AND ', $w), $p];
    }

    public static function cards(array $f = [], int $limit = 400): array
    {
        if (!self::available()) return [];
        [$w, $p] = self::where($f);
        $order = !empty($f['due']) ? 'due IS NULL, due, ef' : 'book, chapter, id';
        return array_map([self::class, 'presentCard'], Db::all("SELECT * FROM d3_tms_cards WHERE $w ORDER BY $order LIMIT " . max(1, min(1000, $limit)), $p));
    }

    public static function questions(array $f = [], int $limit = 400): array
    {
        if (!self::available()) return [];
        [$w, $p] = self::where($f);
        if (!empty($f['wrong'])) { $w .= " AND id IN (SELECT item_id FROM d3_tms_answers WHERE item_type = 'q' AND correct = 0 AND created_at >= ?)"; $p[] = now()->modify('-30 days')->format('Y-m-d H:i:s'); }
        return array_map(fn($q) => self::presentQuestion($q), Db::all("SELECT * FROM d3_tms_questions WHERE $w ORDER BY book, chapter, id LIMIT " . max(1, min(1000, $limit)), $p));
    }

    public static function counts(): array
    {
        if (!self::available()) return ['cards' => 0, 'questions' => 0, 'due' => 0, 'difficult' => 0, 'flagged' => 0, 'learned' => 0];
        return [
            'cards' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards WHERE flagged = 0'),
            'questions' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_questions WHERE flagged = 0'),
            'due' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards WHERE flagged = 0 AND (due IS NULL OR due <= ?)', [today()]),
            'difficult' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards WHERE difficult = 1 AND flagged = 0') + (int)Db::value('SELECT COUNT(*) FROM d3_tms_questions WHERE difficult = 1 AND flagged = 0'),
            'flagged' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards WHERE flagged = 1') + (int)Db::value('SELECT COUNT(*) FROM d3_tms_questions WHERE flagged = 1'),
            'learned' => (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards WHERE flagged = 0 AND interval_d >= 21'),
        ];
    }

    public static function saveCard(array $in): array
    {
        $id = (int)($in['id'] ?? 0);
        $c = Db::one('SELECT * FROM d3_tms_cards WHERE id = ?', [$id]);
        if (!$c) throw new InvalidArgumentException('Karte nicht gefunden');
        $v = trim(mb_substr((string)($in['vorne'] ?? $c['vorne']), 0, 1000));
        $h = trim(mb_substr((string)($in['hinten'] ?? $c['hinten']), 0, 2000));
        if ($v === '' || $h === '') throw new InvalidArgumentException('Vorder- und Rückseite dürfen nicht leer sein.');
        $diff = array_key_exists('difficult', $in) ? (!empty($in['difficult']) ? 1 : 0) : (int)$c['difficult'];
        $flag = array_key_exists('flagged', $in) ? (!empty($in['flagged']) ? 1 : 0) : (int)$c['flagged'];
        Db::run('UPDATE d3_tms_cards SET vorne = ?, hinten = ?, norm = ?, difficult = ?, flagged = ? WHERE id = ?', [$v, $h, self::norm($v), $diff, $flag, $id]);
        return self::presentCard(Db::one('SELECT * FROM d3_tms_cards WHERE id = ?', [$id]));
    }

    public static function saveQuestion(array $in): array
    {
        $id = (int)($in['id'] ?? 0);
        $q = Db::one('SELECT * FROM d3_tms_questions WHERE id = ?', [$id]);
        if (!$q) throw new InvalidArgumentException('Frage nicht gefunden');
        $frage = trim(mb_substr((string)($in['frage'] ?? $q['frage']), 0, 2000));
        $loes = trim(mb_substr((string)($in['loesung'] ?? $q['loesung']), 0, 2000));
        if ($frage === '' || $loes === '') throw new InvalidArgumentException('Frage und Lösung dürfen nicht leer sein.');
        $opt = isset($in['optionen']) ? array_values(array_filter(array_map(fn($o) => trim(mb_substr((string)$o, 0, 500)), (array)$in['optionen']), fn($o) => $o !== '')) : (json_decode((string)$q['optionen_json'], true) ?: []);
        if ($q['typ'] === 'mc' && count($opt) < 3) throw new InvalidArgumentException('Multiple Choice braucht mindestens 3 Optionen.');
        $erk = trim(mb_substr((string)($in['erklaerung'] ?? $q['erklaerung']), 0, 3000));
        $diff = array_key_exists('difficult', $in) ? (!empty($in['difficult']) ? 1 : 0) : (int)$q['difficult'];
        $flag = array_key_exists('flagged', $in) ? (!empty($in['flagged']) ? 1 : 0) : (int)$q['flagged'];
        Db::run('UPDATE d3_tms_questions SET frage = ?, optionen_json = ?, loesung = ?, erklaerung = ?, norm = ?, difficult = ?, flagged = ? WHERE id = ?',
            [$frage, json_encode($opt, JSON_UNESCAPED_UNICODE), $loes, $erk, self::norm($frage), $diff, $flag, $id]);
        return self::presentQuestion(Db::one('SELECT * FROM d3_tms_questions WHERE id = ?', [$id]));
    }

    /** Löschen nur ausdrücklich (die Oberfläche fragt vorher) */
    public static function delete(string $type, int $id, bool $confirmed): void
    {
        if (!$confirmed) throw new InvalidArgumentException('Bitte das Löschen bestätigen.');
        $t = $type === 'q' ? 'd3_tms_questions' : 'd3_tms_cards';
        Db::run("DELETE FROM $t WHERE id = ?", [$id]);
        app_log(($type === 'q' ? 'Frage' : 'Karte') . " #$id von Hand gelöscht");
    }

    // ------------------------------------------------------------------ SM-2 und Antworten

    /** SM-2: grade 0–5 (Nochmal 1, Schwer 3, Gut 4, Leicht 5) */
    public static function sm2(array $item, int $grade): array
    {
        $ef = (float)$item['ef'];
        $reps = (int)$item['reps'];
        $int = (int)$item['interval_d'];
        if ($grade < 3) { $reps = 0; $int = 1; }
        else {
            $reps++;
            $int = $reps === 1 ? 1 : ($reps === 2 ? 6 : (int)round(max(1, $int) * $ef));
            if ($grade === 3) $int = max(1, (int)round($int * 0.8));
        }
        $ef = max(1.3, $ef + (0.1 - (5 - $grade) * (0.08 + (5 - $grade) * 0.02)));
        $int = min(365, $int);
        return ['ef' => round($ef, 3), 'reps' => $reps, 'interval_d' => $int, 'due' => (new DateTimeImmutable(today()))->modify("+$int days")->format('Y-m-d')];
    }

    /** Antwort speichern (Karte oder Frage), SM-2 fortschreiben, XP */
    public static function answer(string $type, int $id, bool $correct, ?int $grade, string $mode, ?int $ms = null, ?int $refId = null): array
    {
        $t = $type === 'q' ? 'd3_tms_questions' : 'd3_tms_cards';
        $item = Db::one("SELECT * FROM $t WHERE id = ?", [$id]);
        if (!$item) throw new InvalidArgumentException('Nicht gefunden');
        $grade ??= $correct ? 4 : 1;
        $grade = max(0, min(5, $grade));
        $n = self::sm2($item, $grade);
        if ($type === 'q') Db::run('UPDATE d3_tms_questions SET ef = ?, reps = ?, interval_d = ?, due = ? WHERE id = ?', [$n['ef'], $n['reps'], $n['interval_d'], $n['due'], $id]);
        else Db::run('UPDATE d3_tms_cards SET ef = ?, reps = ?, interval_d = ?, due = ?, lapses = lapses + ?, last_review = NOW() WHERE id = ?', [$n['ef'], $n['reps'], $n['interval_d'], $n['due'], $grade < 3 ? 1 : 0, $id]);
        Db::run('INSERT INTO d3_tms_answers (item_type, item_id, book, chapter, correct, grade, mode, ms, ref_id) VALUES (?,?,?,?,?,?,?,?,?)',
            [$type === 'q' ? 'q' : 'c', $id, $item['book'], $item['chapter'], $correct ? 1 : 0, $grade, mb_substr($mode, 0, 12), $ms, $refId]);
        TmsGame::award('antwort', ($type === 'q' ? 'q' : 'c') . $id . ':' . today(), 1);
        return $n + ['id' => $id];
    }

    /** Tippfehler-tolerant vergleichen (für „Schreiben“) */
    public static function similar(string $given, string $expected): array
    {
        $a = self::norm($given); $b = self::norm($expected);
        if ($a === '' ) return ['ok' => false, 'score' => 0.0];
        if ($a === $b || ($b !== '' && (str_contains($b, $a) && mb_strlen($a) >= 0.7 * mb_strlen($b)))) return ['ok' => true, 'score' => 1.0];
        $l = levenshtein(mb_substr($a, 0, 255), mb_substr($b, 0, 255));
        $score = 1 - $l / max(1, max(strlen($a), strlen($b)));
        return ['ok' => $score >= 0.8, 'score' => round($score, 2), 'typo' => $score >= 0.8 && $score < 1];
    }

    // ------------------------------------------------------------------ Zwischentest (4b), Wochen-Boss, Übung

    /** Fragen auswählen: 60 % letzte zwei Wochen, 40 % älter, gewichtet nach Lernbedarf */
    public static function pickQuestions(int $n, ?string $sinceRecent = null, array $f = []): array
    {
        $recent = $sinceRecent ?? now()->modify('-14 days')->format('Y-m-d');
        [$w, $p] = self::where($f);
        if (!empty($f['wrong'])) { $w .= " AND id IN (SELECT item_id FROM d3_tms_answers WHERE item_type = 'q' AND correct = 0 AND created_at >= ?)"; $p[] = now()->modify('-30 days')->format('Y-m-d H:i:s'); }
        $all = Db::all("SELECT id, book, chapter, created_at, difficult FROM d3_tms_questions WHERE $w", $p);
        if (!$all) return [];
        $weight = function (array $q): float {
            $need = TmsScore::need($q['book'] . ':' . $q['chapter']);
            return (0.5 + $need) * ((int)$q['difficult'] ? 1.5 : 1.0);
        };
        $pick = function (array $pool, int $k) use ($weight): array {
            $out = [];
            while ($pool && count($out) < $k) {
                $sum = 0.0; foreach ($pool as $q) $sum += $weight($q);
                $r = mt_rand() / mt_getrandmax() * $sum;
                foreach ($pool as $i => $q) { $r -= $weight($q); if ($r <= 0) { $out[] = (int)$q['id']; array_splice($pool, $i, 1); break; } }
            }
            return $out;
        };
        $new = array_values(array_filter($all, fn($q) => substr($q['created_at'], 0, 10) >= $recent));
        $old = array_values(array_filter($all, fn($q) => substr($q['created_at'], 0, 10) < $recent));
        $kNew = min(count($new), (int)round($n * 0.6));
        $ids = array_merge($pick($new, $kNew), $pick($old, $n - $kNew));
        if (count($ids) < $n) $ids = array_merge($ids, $pick(array_values(array_filter($new, fn($q) => !in_array((int)$q['id'], $ids, true))), $n - count($ids)));
        shuffle($ids);
        return $ids;
    }

    public static function startQuiz(string $kind, ?int $sessionId = null, array $f = []): array
    {
        if (!in_array($kind, ['zwischentest', 'boss', 'uebung'], true)) throw new InvalidArgumentException('Unbekannte Art');
        // Zwischentest/Boss: offenen Test fortsetzen. Übung: alte offene Übungen verwerfen (neue Auswahl)
        if ($kind !== 'uebung') {
            $open = Db::one("SELECT * FROM d3_tms_quizzes WHERE kind = ? AND status = 'offen' AND (session_id <=> ?) ORDER BY id DESC LIMIT 1", [$kind, $sessionId]);
            if ($open) return self::quiz((int)$open['id']);
        } else {
            Db::run("UPDATE d3_tms_quizzes SET status = 'verworfen' WHERE kind = 'uebung' AND status = 'offen' AND started_at < ?", [now()->modify('-1 day')->format('Y-m-d H:i:s')]);
        }
        $n = $kind === 'zwischentest' ? (int)min(40, max(30, (int)Db::value('SELECT COUNT(*) FROM d3_tms_questions WHERE flagged = 0'))) : ($kind === 'boss' ? 10 : max(5, min(40, (int)($f['n'] ?? 20))));
        $since = $kind === 'boss' ? (new DateTimeImmutable('monday this week'))->format('Y-m-d') : null;
        $ids = self::pickQuestions($n, $since, $f);
        if (!$ids) throw new InvalidArgumentException('Noch keine Fragen in deiner Datenbank. Nach dem ersten Lesen: Analyse-Prompt kopieren, JSON aus dem Chat einfügen – dann gibt es Fragen.');
        Db::run('INSERT INTO d3_tms_quizzes (kind, session_id, items_json) VALUES (?,?,?)', [$kind, $sessionId, json_encode(['ids' => $ids, 'answers' => []])]);
        return self::quiz((int)Db::pdo()->lastInsertId());
    }

    public static function quiz(int $id): array
    {
        $q = Db::one('SELECT * FROM d3_tms_quizzes WHERE id = ?', [$id]);
        if (!$q) throw new InvalidArgumentException('Test nicht gefunden');
        $items = (array)json_decode((string)$q['items_json'], true);
        $ids = array_map('intval', (array)($items['ids'] ?? []));
        $rows = $ids ? Db::all('SELECT * FROM d3_tms_questions WHERE id IN (' . implode(',', $ids) . ')') : [];
        $byId = [];
        foreach ($rows as $r) $byId[(int)$r['id']] = $r;
        $answers = (array)($items['answers'] ?? []);
        $list = [];
        foreach ($ids as $qid) if (isset($byId[$qid])) $list[] = self::presentQuestion($byId[$qid], isset($answers[$qid]) || $q['status'] === 'fertig') + ['answered' => $answers[$qid] ?? null];
        return ['id' => (int)$q['id'], 'kind' => $q['kind'], 'status' => $q['status'], 'session_id' => $q['session_id'] !== null ? (int)$q['session_id'] : null, 'items' => $list,
            'result' => $q['result_json'] ? json_decode((string)$q['result_json'], true) : null];
    }

    /** Antwort im Test: MC automatisch, frei/rechnen selbst bewertet */
    public static function quizAnswer(int $quizId, int $qid, array $in): array
    {
        $q = Db::one('SELECT * FROM d3_tms_quizzes WHERE id = ?', [$quizId]);
        if (!$q || $q['status'] !== 'offen') throw new InvalidArgumentException('Test ist schon beendet.');
        $items = (array)json_decode((string)$q['items_json'], true);
        if (!in_array($qid, array_map('intval', (array)$items['ids']), true)) throw new InvalidArgumentException('Frage gehört nicht zu diesem Test.');
        if (isset($items['answers'][$qid])) return ['saved' => false, 'answer' => $items['answers'][$qid], 'question' => self::presentQuestion(Db::one('SELECT * FROM d3_tms_questions WHERE id = ?', [$qid]))];
        $row = Db::one('SELECT * FROM d3_tms_questions WHERE id = ?', [$qid]);
        $given = (string)($in['given'] ?? '');
        if ($row['typ'] === 'mc' && !array_key_exists('self_ok', $in)) {
            $opts = json_decode((string)$row['optionen_json'], true) ?: [];
            $sol = trim((string)$row['loesung']);
            $idx = (int)($in['option'] ?? -1);
            $chosen = $opts[$idx] ?? '';
            $letter = chr(65 + $idx);
            $ok = self::norm($chosen) === self::norm($sol) || strcasecmp($sol, $letter) === 0 || preg_match('/^' . $letter . '[\)\.:\s]/i', $sol) === 1;
            $given = $chosen;
        } else {
            $ok = !empty($in['self_ok']);
        }
        $items['answers'][$qid] = ['ok' => $ok, 'given' => mb_substr($given, 0, 500), 'ms' => isset($in['ms']) ? (int)$in['ms'] : null];
        Db::run('UPDATE d3_tms_quizzes SET items_json = ? WHERE id = ?', [json_encode($items, JSON_UNESCAPED_UNICODE), $quizId]);
        self::answer('q', $qid, $ok, null, $q['kind'], isset($in['ms']) ? (int)$in['ms'] : null, $quizId);
        return ['saved' => true, 'answer' => $items['answers'][$qid], 'question' => self::presentQuestion($row)];
    }

    /** Test abschließen → Ampel/Lernbedarf neu, Plan der nächsten 2 Wochen neu, Zusammenfassung (Phase 4b) */
    public static function finishQuiz(int $quizId): array
    {
        $q = Db::one('SELECT * FROM d3_tms_quizzes WHERE id = ?', [$quizId]);
        if (!$q) throw new InvalidArgumentException('Test nicht gefunden');
        if ($q['status'] === 'fertig') return self::quiz($quizId);
        $before = TmsScore::compute();
        $items = (array)json_decode((string)$q['items_json'], true);
        $ans = (array)($items['answers'] ?? []);
        $n = count($items['ids'] ?? []);
        $correct = count(array_filter($ans, fn($a) => !empty($a['ok'])));
        $byCh = [];
        foreach (Db::all('SELECT id, book, chapter FROM d3_tms_questions WHERE id IN (' . implode(',', array_map('intval', (array)$items['ids']) ?: [0]) . ')') as $r) {
            $k = $r['book'] . ':' . $r['chapter'];
            $byCh[$k] ??= ['n' => 0, 'c' => 0];
            if (isset($ans[(int)$r['id']])) { $byCh[$k]['n']++; $byCh[$k]['c'] += !empty($ans[(int)$r['id']]['ok']) ? 1 : 0; }
        }
        TmsScore::reset();
        $after = TmsScore::compute();
        $better = []; $worse = [];
        foreach ($after['chapters'] as $k => $c) {
            $b = $before['chapters'][$k] ?? null;
            if (!$b) continue;
            $d = $c['rate'] - $b['rate'];
            if ($d >= 0.05) $better[] = $c['book_name'] . ' Kap. ' . $c['chapter'];
            if ($d <= -0.05) $worse[] = $c['book_name'] . ' Kap. ' . $c['chapter'];
        }
        // Strategie: Simulationen der letzten 2 Wochen
        $sims = Db::all('SELECT subtest, AVG(correct / total) r, COUNT(*) n FROM d3_tms_sims WHERE day >= ? GROUP BY subtest', [now()->modify('-14 days')->format('Y-m-d')]);
        $simTxt = array_map(fn($s) => (Tms::SUBTESTS[$s['subtest']][1] ?? $s['subtest']) . ' ' . (int)round($s['r'] * 100) . ' %', $sims);
        $missing = array_values(array_diff(['mng', 'qfp', 'dt', 'aps', 'tv'], array_column($sims, 'subtest')));
        $top = $after['top'][0]['label'] ?? null;
        $pct = $n ? (int)round($correct / $n * 100) : 0;
        $summary = [];
        $summary[] = $q['kind'] === 'boss' ? "Wochen-Boss: $correct von $n richtig." : "Nat: $correct von $n richtig ($pct %).";
        if ($better) $summary[] = 'Besser geworden: ' . implode(', ', array_slice($better, 0, 4)) . '.';
        if ($worse) $summary[] = 'Schwächer als zuletzt: ' . implode(', ', array_slice($worse, 0, 4)) . ' – kommt jetzt öfter dran.';
        if ($simTxt && $q['kind'] === 'zwischentest') $summary[] = 'Simulationen (2 Wochen): ' . implode(', ', $simTxt) . '.';
        if ($missing && $q['kind'] === 'zwischentest') $summary[] = 'Ohne Simulation in den letzten 2 Wochen: ' . implode(', ', array_map(fn($k) => Tms::SUBTESTS[$k][1], $missing)) . ' – ist im Plan.';
        if ($top) $summary[] = "Nr. 1 beim Lernbedarf: $top.";
        $res = ['correct' => $correct, 'n' => $n, 'pct' => $pct, 'by_chapter' => $byCh, 'better' => $better, 'worse' => $worse, 'summary' => $summary];
        Db::run("UPDATE d3_tms_quizzes SET status = 'fertig', finished_at = NOW(), result_json = ? WHERE id = ?", [json_encode($res, JSON_UNESCAPED_UNICODE), $quizId]);
        if ($q['session_id']) Db::run("UPDATE d3_tms_sessions SET status = 'erledigt', done_at = NOW(), used_min = COALESCE(used_min, minutes), result_json = ? WHERE id = ?", [json_encode(['pct' => $pct, 'correct' => $correct, 'n' => $n]), (int)$q['session_id']]);
        TmsGame::award($q['kind'], 'q' . $quizId, $q['kind'] === 'zwischentest' ? 50 : ($q['kind'] === 'boss' ? ($correct >= 8 ? 30 : 15) : 10));
        if ($q['kind'] === 'zwischentest') {
            try { TmsPlan::generate(today(), 'Nach dem Zwischentest angepasst'); } catch (Throwable $e) { app_log('Plan nach Zwischentest: ' . $e->getMessage()); }
        }
        return self::quiz($quizId) + ['game' => TmsGame::status()];
    }

    /** Karten für „Zuordnen“ und „Lernen“ (mit Ablenkern) */
    public static function deck(array $f, int $n): array
    {
        $cards = self::cards($f + ['due' => $f['due'] ?? false], 500);
        shuffle($cards);
        return array_slice($cards, 0, max(1, min(100, $n)));
    }

    /** Bestzeit im Zuordnen-Spiel */
    public static function matchBest(string $key, ?int $ms = null): array
    {
        $all = (array)Settings::get('tms_match_best', []);
        $new = false;
        if ($ms !== null && $ms > 0 && (!isset($all[$key]) || $ms < $all[$key])) { $all[$key] = $ms; Settings::set('tms_match_best', $all); $new = true; }
        return ['best' => $all[$key] ?? null, 'new_record' => $new];
    }
}
