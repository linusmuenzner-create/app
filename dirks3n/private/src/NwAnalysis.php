<?php
declare(strict_types=1);

/**
 * Update 11 (f): Analyse der Buchseiten eines Unterkapitels – läuft als Warteschlange (Cron), Schritt für Schritt:
 *
 *   p1     Erfassung (Flash-Lite): Lernziele WÖRTLICH mit Operator, Relevanz (Text + Punkte), alle Inhalte mit Seite und Quellsatz
 *   p3     Lückenprüfung (Flash-Lite): fehlt etwas? Wiederholt, bis die geschätzte Abdeckung mindestens 95 % erreicht (höchstens 2 Runden)
 *   cards  Karten + Übungsfragen (Flash-Lite, nur Text): mindestens 3 Karten je Lernziel passend zum Operator, dann alle übrigen Inhalte
 *   p2     Unabhängige Prüfung (Flash): Inhalte, Karten und Übungsfragen gegen die Fotos; falsche Karten werden pausiert,
 *          Übungsfragen erst nach bestandener Prüfung freigegeben
 *   fertig Fotos je nach Einstellung löschen
 *
 * Erfunden wird nichts: Was nicht auf den Seiten steht, wird nicht übernommen. Bei Gemini-Limit wird später weitergemacht.
 */
final class NwAnalysis
{
    public const PAGES_PER_CALL = 6;
    public const COVERAGE_GOAL = 95;
    public const MAX_GAP_ROUNDS = 2;
    public const MAX_ATTEMPTS = 6;
    public const TYPES = ['definition', 'fakt', 'prozess', 'formel', 'regel', 'abbildung', 'aufgabe'];
    public const CARD_TYPES = ['frage', 'begriff', 'luecke', 'prozess', 'formel', 'nachbau'];
    public const STEPS = ['p1' => 'Lernziele und Inhalte erfassen', 'p3' => 'Lückenprüfung', 'cards' => 'Karten und Übungsfragen erstellen', 'p2' => 'Unabhängige Prüfung', 'fertig' => 'fertig'];

    public static function available(): bool
    {
        return class_exists('NwUpload') && NwUpload::available() && Aggregator::hasTable('d3_nw_cards');
    }

    /** Upload ist bestätigt → Analyse einreihen */
    public static function queue(int $uploadId): void
    {
        if (!self::available()) return;
        Db::run("UPDATE d3_nw_uploads SET status = 'analyse', step = 'p1', attempts = 0, next_try = NULL, analysis_json = ? WHERE id = ?", [json_encode(['batch' => 0, 'rounds' => 0]), $uploadId]);
    }

    public static function retry(int $uploadId): array
    {
        $u = Db::one('SELECT * FROM d3_nw_uploads WHERE id = ?', [$uploadId]);
        if (!$u) throw new InvalidArgumentException('Upload nicht gefunden.');
        if (!in_array($u['status'], ['fehler', 'analyse', 'fertig'], true)) throw new InvalidArgumentException('Die Seiten sind noch nicht bestätigt.');
        if ($u['status'] === 'fertig' && !(int)Db::value("SELECT COUNT(*) FROM d3_nw_pages WHERE upload_id = ? AND file <> ''", [$uploadId])) throw new InvalidArgumentException('Die Fotos sind schon gelöscht – bitte neu hochladen.');
        if ($u['status'] === 'fertig') self::queue($uploadId);
        else Db::run("UPDATE d3_nw_uploads SET status = 'analyse', step = IF(step = '' OR step = 'fertig', 'p1', step), attempts = 0, next_try = NULL, note = '' WHERE id = ?", [$uploadId]);
        self::process(25.0, $uploadId);
        return self::status($uploadId);
    }

    public static function status(int $uploadId): array
    {
        $u = Db::one('SELECT id, status, step, attempts, next_try, note, analysis_json, units_json FROM d3_nw_uploads WHERE id = ?', [$uploadId]);
        if (!$u) throw new InvalidArgumentException('Upload nicht gefunden.');
        $a = $u['analysis_json'] ? (array)json_decode((string)$u['analysis_json'], true) : [];
        return ['id' => (int)$u['id'], 'status' => $u['status'], 'step' => $u['step'], 'step_name' => self::STEPS[$u['step']] ?? '', 'note' => $u['note'], 'next_try' => $u['next_try'],
            'coverage' => $a['coverage'] ?? null, 'rounds' => $a['rounds'] ?? 0, 'relevance' => $a['relevance'] ?? null, 'counts' => $a['counts'] ?? null, 'verify_note' => $a['verify_note'] ?? ''];
    }

    // ------------------------------------------------------------------ Warteschlange

    public static function process(float $budgetSec = 40.0, ?int $only = null): array
    {
        if (!self::available()) return ['steps' => 0, 'note' => ''];
        $started = microtime(true);
        $steps = 0; $note = '';
        if (!NwPlan::settings()['free_tier_ok']) return ['steps' => 0, 'note' => 'Zustimmung zum kostenlosen Gemini-Tarif fehlt.'];
        while (microtime(true) - $started < $budgetSec - 10) {
            if (!Gemini::available()) { $note = Gemini::unavailableReason(); break; }
            $u = Db::one("SELECT * FROM d3_nw_uploads WHERE status = 'analyse' AND (next_try IS NULL OR next_try <= NOW())" . ($only ? ' AND id = ' . (int)$only : '') . ' ORDER BY id LIMIT 1');
            if (!$u) break;
            $purpose = $u['step'] === 'p2' ? 'nw_verify' : 'nw_extract';
            if ($until = Gemini::purposeBlockedUntil($purpose)) {
                // Limit dieses Modells: nicht als Fehler zählen, später weiter
                Db::run('UPDATE d3_nw_uploads SET next_try = ?, note = ? WHERE id = ?', [$until, 'Gemini-Limit erreicht – geht automatisch weiter ab ' . date('j.n. H:i', strtotime($until)) . ' Uhr', $u['id']]);
                if ($only) { $note = 'Gemini-Limit erreicht'; break; }
                continue;
            }
            try {
                $r = self::step($u);
                $steps++;
                if (!$r['ok']) {
                    if (!empty($r['quota'])) { $note = $r['error']; Db::run('UPDATE d3_nw_uploads SET note = ? WHERE id = ?', [mb_substr('Gemini-Limit erreicht – es geht automatisch weiter.', 0, 490), $u['id']]); if ($only) break; continue; }
                    self::fail($u, $r['error']);
                }
            } catch (Throwable $e) {
                self::fail($u, $e->getMessage());
                app_log('NW-Analyse: ' . $e->getMessage());
            }
        }
        return ['steps' => $steps, 'note' => $note];
    }

    private static function fail(array $u, string $err): void
    {
        $a = (int)$u['attempts'] + 1;
        if ($a >= self::MAX_ATTEMPTS) {
            Db::run("UPDATE d3_nw_uploads SET status = 'fehler', attempts = ?, note = ? WHERE id = ?", [$a, mb_substr('Analyse fehlgeschlagen: ' . $err . ' – „Erneut analysieren“ antippen.', 0, 490), $u['id']]);
            return;
        }
        Db::run('UPDATE d3_nw_uploads SET attempts = ?, next_try = ?, note = ? WHERE id = ?', [$a, date('Y-m-d H:i:s', time() + min(6 * 3600, 300 * 2 ** ($a - 1))), mb_substr('Neuer Versuch später: ' . $err, 0, 490), $u['id']]);
    }

    private static function meta(array $u): array
    {
        return $u['analysis_json'] ? (array)json_decode((string)$u['analysis_json'], true) : [];
    }

    private static function setStep(int $id, string $step, array $meta, string $note = ''): void
    {
        Db::run('UPDATE d3_nw_uploads SET step = ?, analysis_json = ?, attempts = 0, next_try = NULL, note = ? WHERE id = ?', [$step, json_encode($meta, JSON_UNESCAPED_UNICODE), $note, $id]);
    }

    /** Ein Schritt der Analyse */
    private static function step(array $u): array
    {
        $id = (int)$u['id'];
        $unitId = (int)((array)json_decode((string)$u['units_json'], true))[0];
        $unit = NwPlan::unit($unitId);
        if (!$unit) return ['ok' => false, 'error' => 'Unterkapitel nicht mehr im Lernplan'];
        $meta = self::meta($u);
        $pages = Db::all("SELECT id, file, page_detected page FROM d3_nw_pages WHERE upload_id = ? AND status = 'ok' AND file <> '' ORDER BY page_detected, seq", [$id]);
        switch ($u['step']) {
            case 'p1':
                if (!$pages) return ['ok' => false, 'error' => 'keine Fotos mehr vorhanden'];
                $batches = array_chunk($pages, self::PAGES_PER_CALL);
                $b = (int)($meta['batch'] ?? 0);
                if ($b === 0) { Db::run('DELETE FROM d3_nw_items WHERE unit_id = ?', [$unitId]); }
                $r = self::callExtract($unit, $batches[$b], self::goals($unitId));
                if (!$r['ok']) return $r;
                $applied = self::applyExtraction($unitId, $id, $r['data'], 1);
                if ($applied['relevance'] !== null) $meta['relevance'] = $applied['relevance'];
                $b++;
                $meta['batch'] = $b;
                self::setStep($id, $b >= count($batches) ? 'p3' : 'p1', $meta);
                return ['ok' => true];
            case 'p3':
                $r = self::callGap($unit, $pages, $unitId);
                if (!$r['ok']) return $r;
                $g = self::applyGap($unitId, $id, $r['data']);
                $meta['rounds'] = (int)($meta['rounds'] ?? 0) + 1;
                $meta['coverage'] = $g['coverage'];
                $next = $g['coverage'] >= self::COVERAGE_GOAL || $meta['rounds'] >= self::MAX_GAP_ROUNDS || $g['added'] === 0 ? 'cards' : 'p3';
                Db::run('UPDATE d3_nw_units SET coverage = ? WHERE id = ?', [$g['coverage'], $unitId]);
                self::setStep($id, $next, $meta);
                return ['ok' => true];
            case 'cards':
                $r = self::callCards($unit, $unitId);
                if (!$r['ok']) return $r;
                $c = self::applyCards($unitId, $r['data']);
                $meta['counts'] = $c;
                self::setStep($id, 'p2', $meta);
                return ['ok' => true];
            case 'p2':
                $r = self::callVerify($unit, $pages, $unitId);
                if (!$r['ok']) return $r;
                $v = self::applyVerify($unitId, $r['data']);
                $meta['verified'] = $v;
                $meta['verify_note'] = "Geprüft: {$v['items_wrong']} Inhalte und {$v['cards_wrong']} Karten falsch (pausiert), {$v['q_ok']} Übungsfragen freigegeben.";
                self::finish($id, $unitId, $meta);
                return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'unbekannter Schritt ' . $u['step']];
    }

    private static function finish(int $id, int $unitId, array $meta): void
    {
        Db::run("UPDATE d3_nw_uploads SET status = 'fertig', step = 'fertig', analysis_json = ?, attempts = 0, next_try = NULL, note = '' WHERE id = ?", [json_encode($meta, JSON_UNESCAPED_UNICODE), $id]);
        Db::run('UPDATE d3_nw_units SET analysed_at = NOW() WHERE id = ?', [$unitId]);
        if (NwPlan::settings()['keep_photos'] !== 'immer') NwUpload::deleteFiles($id);
        NwCards::refreshUnit($unitId);
        if (class_exists('Notify') && PHP_SAPI === 'cli') {
            $u = NwPlan::unit($unitId);
            Notify::add('lernen', 'Analyse fertig', 'Karten für „' . ($u['title'] ?? '') . '“ sind bereit.', '#/lernen/nw/unit/' . $unitId);
        }
    }

    // ------------------------------------------------------------------ Gemini-Aufrufe

    private static function image(string $file, int $max = 1600): array
    {
        $raw = (string)@file_get_contents($file);
        if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($raw))) {
            $im = NwUpload::upright($im, $raw);
            $w = imagesx($im); $h = imagesy($im);
            if (max($w, $h) > $max) { $f = $max / max($w, $h); $im2 = imagescale($im, (int)round($w * $f), (int)round($h * $f), IMG_BICUBIC); imagedestroy($im); $im = $im2; }
            ob_start(); imagejpeg($im, null, 82); imagedestroy($im);
            $raw = (string)ob_get_clean();
        }
        return ['type' => 'image', 'mime' => 'image/jpeg', 'data' => base64_encode($raw)];
    }

    private static function imageParts(array $pages, int $uploadId): array
    {
        $parts = [];
        foreach ($pages as $p) {
            $f = NwUpload::dir($uploadId) . '/' . basename((string)$p['file']);
            if (!is_file($f)) continue;
            $parts[] = ['type' => 'text', 'text' => 'Foto der Buchseite ' . $p['page'] . ':'];
            $parts[] = self::image($f);
        }
        return $parts;
    }

    private static function uploadOf(array $pages): int
    {
        return $pages ? (int)Db::value('SELECT upload_id FROM d3_nw_pages WHERE id = ?', [$pages[0]['id']]) : 0;
    }

    private static function ctx(array $unit): string
    {
        return "Fach: {$unit['subject']}. Kapitel {$unit['chapter_nr']} {$unit['chapter_title']}. Unterkapitel: „{$unit['title']}“, Seiten {$unit['page_from']} bis {$unit['page_to']}.";
    }

    private static function wrap(array $r): array
    {
        if ($r['ok']) return $r;
        return ['ok' => false, 'error' => (string)($r['error'] ?? 'Gemini-Fehler'), 'quota' => ($r['status'] ?? 0) === 429 || str_contains((string)($r['error'] ?? ''), 'Limit')];
    }

    private static function callExtract(array $unit, array $pages, array $knownGoals): array
    {
        $parts = self::imageParts($pages, self::uploadOf($pages));
        if (!$parts) return ['ok' => false, 'error' => 'Foto-Dateien fehlen'];
        $known = $knownGoals ? "\nBereits erfasste Lernziele (beziehe dich mit ihrer Nummer darauf, nicht erneut aufzählen):\n" . implode("\n", array_map(fn($g) => $g['nr'] . '. ' . $g['text'], $knownGoals)) : '';
        $parts[] = ['type' => 'text', 'text' => self::ctx($unit) . $known . "\nErfasse jetzt alles Prüfungsrelevante dieser Seiten."];
        $system = 'Du analysierst Fotos von Lehrbuchseiten für die Vorbereitung auf den TMSnat (Medizinertest). Lies nur die Hauptseite jedes Fotos (angeschnittene Nachbarseiten ignorieren). '
            . 'LERNZIELE: Steht ein Abschnitt „Lernziele“ auf der Seite, übernimm jedes Lernziel WÖRTLICH (ohne Aufzählungszeichen), dazu den Operator (das Verb, z. B. erläutern, benennen, beschreiben, vergleichen, berechnen, verstehen) und die Seite. Das ist die wichtigste Ausgabe. Nichts umformulieren, nichts erfinden. '
            . 'RELEVANZ: Steht eine Relevanz-Angabe auf der Seite (Text wie „Hohe Relevanz“ und/oder gefüllte Punkte), gib den Text wörtlich und die Zahl der gefüllten Punkte (0 bis 3) an; sonst null. '
            . 'INHALTE: Alle prüfungsrelevanten Aussagen als einzelne, kurze, eigenständige Punkte (Definitionen, Fakten, Abläufe, Formeln, Regeln, Aussagen von Abbildungen). Zu jedem Punkt die Seite und den Quellsatz WÖRTLICH von der Seite. Ordne den Punkt dem passenden Lernziel zu (Nummer) oder null. '
            . 'Aufgaben oder Übungen aus dem Buch: typ „aufgabe“ (sie werden später nur als eigener Nachbau geübt). Erfinde nichts, was nicht auf der Seite steht. Keine Emojis.';
        $schema = ['type' => 'object', 'properties' => [
            'lesbar' => ['type' => 'boolean'], 'probleme' => ['type' => 'string'],
            'relevanz' => ['type' => ['object', 'null'], 'properties' => ['text' => ['type' => 'string'], 'punkte' => ['type' => 'integer'], 'seite' => ['type' => ['integer', 'null']]]],
            'lernziele' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string'], 'operator' => ['type' => 'string'], 'seite' => ['type' => ['integer', 'null']]], 'required' => ['text', 'operator']]],
            'inhalte' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'typ' => ['type' => 'string', 'enum' => self::TYPES], 'text' => ['type' => 'string'], 'quelle' => ['type' => 'string'], 'seite' => ['type' => ['integer', 'null']], 'lernziel' => ['type' => ['integer', 'null']]], 'required' => ['typ', 'text', 'quelle']]],
        ], 'required' => ['lernziele', 'inhalte']];
        return self::wrap(Gemini::structured('nw_extract', $system, $parts, $schema, 6000));
    }

    private static function itemList(int $unitId): string
    {
        $rows = Db::all("SELECT id, typ, text, page FROM d3_nw_items WHERE unit_id = ? AND verdict <> 'falsch' ORDER BY page, id", [$unitId]);
        return implode("\n", array_map(fn($r) => "[{$r['id']}] S. {$r['page']} ({$r['typ']}): {$r['text']}", $rows));
    }

    private static function callGap(array $unit, array $pages, int $unitId): array
    {
        $parts = self::imageParts($pages, self::uploadOf($pages));
        if (!$parts) return ['ok' => false, 'error' => 'Foto-Dateien fehlen'];
        $goals = implode("\n", array_map(fn($g) => $g['nr'] . '. ' . $g['text'], self::goals($unitId))) ?: '(keine)';
        $parts[] = ['type' => 'text', 'text' => self::ctx($unit) . "\nErfasste Lernziele:\n$goals\nErfasste Inhalte:\n" . self::itemList($unitId)];
        $system = 'Lückenprüfung: Vergleiche die erfassten Lernziele und Inhalte mit den Fotos der Buchseiten. Finde alles Prüfungsrelevante, das noch FEHLT (auch Lernziele). '
            . 'Gib nur fehlende Punkte zurück, jeweils mit Seite und wörtlichem Quellsatz, und schätze ehrlich, wie viel Prozent des prüfungsrelevanten Inhalts die erfassten Punkte abdecken (0 bis 100). Erfinde nichts. Keine Emojis.';
        $schema = ['type' => 'object', 'properties' => [
            'abdeckung_prozent' => ['type' => 'integer'],
            'lernziele_fehlend' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string'], 'operator' => ['type' => 'string'], 'seite' => ['type' => ['integer', 'null']]], 'required' => ['text', 'operator']]],
            'fehlend' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'typ' => ['type' => 'string', 'enum' => self::TYPES], 'text' => ['type' => 'string'], 'quelle' => ['type' => 'string'], 'seite' => ['type' => ['integer', 'null']], 'lernziel' => ['type' => ['integer', 'null']]], 'required' => ['typ', 'text', 'quelle']]],
        ], 'required' => ['abdeckung_prozent', 'fehlend']];
        return self::wrap(Gemini::structured('nw_gap', $system, $parts, $schema, 4000));
    }

    private static function callCards(array $unit, int $unitId): array
    {
        $goals = implode("\n", array_map(fn($g) => $g['nr'] . ". [Operator: {$g['operator']}] {$g['text']}", self::goals($unitId))) ?: '(keine Lernziele auf den Seiten)';
        $rel = $unit['relevance'] ?? 2;
        $text = self::ctx($unit) . " Relevanz: $rel von 3.\nLernziele:\n$goals\nInhalte (mit ID):\n" . self::itemList($unitId);
        $system = 'Du erstellst Karteikarten und Übungsfragen für den TMSnat ausschließlich aus den gegebenen Inhalten einer Buchseite. '
            . 'KARTEN: Zu JEDEM Lernziel mindestens 3 Karten, passend zum Operator (erläutern/erklären: Warum-/Wie-Frage mit Erklärung; benennen/nennen: Aufzählung; beschreiben: Ablauf; vergleichen/unterscheiden: Unterschiede; berechnen: Rechenaufgabe; verstehen: Verständnisfrage). '
            . 'Danach für jeden übrigen Inhalt mindestens eine Karte. Inhalte vom typ „aufgabe“: keine Abschrift, sondern eine eigene ähnliche Aufgabe (typ „nachbau“). '
            . 'Jede Karte nennt die Inhalt-ID, aus der sie stammt, und die Lernziel-Nummer oder null. Rückseite knapp und vollständig, nur mit Wissen aus den Inhalten. '
            . 'ÜBUNGSFRAGEN: Zu jedem Lernziel eine Multiple-Choice-Frage mit GENAU 5 Antworten, von denen GENAU EINE richtig ist (Index 0 bis 4), plausible falsche Antworten, kurze Erklärung. Nichts erfinden. Keine Emojis.';
        $schema = ['type' => 'object', 'properties' => [
            'karten' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'lernziel' => ['type' => ['integer', 'null']], 'inhalt' => ['type' => ['integer', 'null']], 'typ' => ['type' => 'string', 'enum' => self::CARD_TYPES],
                'vorne' => ['type' => 'string'], 'hinten' => ['type' => 'string'], 'schwierigkeit' => ['type' => 'integer']], 'required' => ['typ', 'vorne', 'hinten']]],
            'fragen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'lernziel' => ['type' => ['integer', 'null']], 'inhalt' => ['type' => ['integer', 'null']], 'frage' => ['type' => 'string'],
                'optionen' => ['type' => 'array', 'items' => ['type' => 'string']], 'richtig' => ['type' => 'integer'], 'erklaerung' => ['type' => 'string']], 'required' => ['frage', 'optionen', 'richtig']]],
        ], 'required' => ['karten', 'fragen']];
        return self::wrap(Gemini::structured('nw_cards', $system, [['type' => 'text', 'text' => $text]], $schema, 8000));
    }

    private static function callVerify(array $unit, array $pages, int $unitId): array
    {
        $parts = $pages ? self::imageParts($pages, self::uploadOf($pages)) : [];
        $items = Db::all("SELECT id, text, source, page FROM d3_nw_items WHERE unit_id = ? ORDER BY id", [$unitId]);
        $cards = Db::all("SELECT id, front, back FROM d3_nw_cards WHERE unit_id = ? AND status = 'aktiv' ORDER BY id", [$unitId]);
        $qs = Db::all("SELECT id, stem, options_json, correct FROM d3_nw_questions WHERE unit_id = ? AND status <> 'geloescht' ORDER BY id", [$unitId]);
        $list = "INHALTE:\n" . implode("\n", array_map(fn($r) => "[i{$r['id']}] S. {$r['page']}: {$r['text']} (Quelle: {$r['source']})", $items))
            . "\nKARTEN:\n" . implode("\n", array_map(fn($r) => "[c{$r['id']}] Vorne: {$r['front']} | Hinten: {$r['back']}", $cards))
            . "\nFRAGEN:\n" . implode("\n", array_map(function ($r) { $o = (array)json_decode((string)$r['options_json'], true); return "[q{$r['id']}] {$r['stem']} " . implode(' ', array_map(fn($k, $v) => "($k) $v", array_keys($o), $o)); }, $qs));
        $parts[] = ['type' => 'text', 'text' => self::ctx($unit) . "\n" . $list];
        $system = 'Du bist ein strenger, unabhängiger Prüfer der Lernphase. Prüfe jeden Inhalt, jede Karte und jede Übungsfrage gegen die Fotos der Buchseiten (oder, falls keine Fotos dabei sind, gegen die Quellsätze). '
            . 'Urteil: ok (stimmt mit der Seite überein), falsch (widerspricht der Seite oder ist erfunden), unsicher (nicht sicher prüfbar). Kurzer Grund. '
            . 'Bei Übungsfragen löse die Frage selbst und gib den Index (0 bis 4) der einzig richtigen Antwort an; ist keine oder mehr als eine Antwort richtig, Urteil falsch. Keine Emojis.';
        $ent = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'urteil' => ['type' => 'string', 'enum' => ['ok', 'falsch', 'unsicher']], 'grund' => ['type' => 'string']], 'required' => ['id', 'urteil']]];
        $schema = ['type' => 'object', 'properties' => [
            'inhalte' => $ent, 'karten' => $ent,
            'fragen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'urteil' => ['type' => 'string', 'enum' => ['ok', 'falsch', 'unsicher']], 'grund' => ['type' => 'string'], 'richtige_antwort' => ['type' => ['integer', 'null']]], 'required' => ['id', 'urteil']]],
        ], 'required' => ['inhalte', 'karten', 'fragen']];
        return self::wrap(Gemini::structured('nw_verify', $system, $parts, $schema, 6000));
    }

    // ------------------------------------------------------------------ Ergebnisse übernehmen (ohne KI testbar)

    public static function goals(int $unitId): array
    {
        return Db::all('SELECT * FROM d3_nw_goals WHERE unit_id = ? ORDER BY nr', [$unitId]);
    }

    public static function operatorOf(string $text, string $given = ''): string
    {
        $given = mb_strtolower(trim($given));
        if ($given !== '') return mb_substr($given, 0, 30);
        if (preg_match('/\b(\p{L}+)\s*\.?\s*$/u', trim($text, " .\t\n"), $m)) return mb_strtolower($m[1]);
        return '';
    }

    /** Relevanz aus Text und Punkten: Punkte zählen; sonst Schlüsselwörter */
    public static function relevanceOf(?array $r): ?int
    {
        if (!$r) return null;
        $p = isset($r['punkte']) ? (int)$r['punkte'] : 0;
        if ($p >= 1 && $p <= 3) return $p;
        $t = mb_strtolower((string)($r['text'] ?? ''));
        if (preg_match('/hoch|hohe|sehr wichtig/u', $t)) return 3;
        if (preg_match('/mittel/u', $t)) return 2;
        if (preg_match('/gering|niedrig|wenig/u', $t)) return 1;
        return null;
    }

    /** Lückentext aus einem Satz: das längste Fachwort wird ausgeblendet (nichts erfunden) */
    public static function cloze(string $text): ?string
    {
        preg_match_all('/[\p{L}][\p{L}\-]{5,}/u', $text, $m);
        if (!$m[0]) return null;
        $words = $m[0];
        usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $w = $words[0];
        $pos = mb_strpos($text, $w);
        return mb_substr($text, 0, $pos) . '_____' . mb_substr($text, $pos + mb_strlen($w));
    }

    private static function goalNumberMap(int $unitId): array
    {
        $m = [];
        foreach (self::goals($unitId) as $g) $m[(int)$g['nr']] = (int)$g['id'];
        return $m;
    }

    private static function addGoal(int $unitId, array $g): void
    {
        $text = trim(preg_replace('/^[\s\*\x{2022}\-–]+/u', '', (string)($g['text'] ?? '')));
        if ($text === '') return;
        foreach (self::goals($unitId) as $old) if (NwImport::norm($old['text']) === NwImport::norm($text)) return;   // schon da
        $nr = (int)Db::value('SELECT COALESCE(MAX(nr), 0) + 1 FROM d3_nw_goals WHERE unit_id = ?', [$unitId]);
        Db::run("INSERT INTO d3_nw_goals (unit_id, nr, text, operator, page, source) VALUES (?,?,?,?,?, 'foto')",
            [$unitId, $nr, mb_substr($text, 0, 600), self::operatorOf($text, (string)($g['operator'] ?? '')), isset($g['seite']) && is_numeric($g['seite']) ? (int)$g['seite'] : null]);
    }

    private static function addItem(int $unitId, ?int $uploadId, array $x, array $goalMap, int $pass): bool
    {
        $text = trim((string)($x['text'] ?? ''));
        if ($text === '') return false;
        $norm = NwImport::norm($text);
        foreach (Db::all('SELECT text FROM d3_nw_items WHERE unit_id = ?', [$unitId]) as $r) if (NwImport::norm($r['text']) === $norm) return false;
        $typ = in_array($x['typ'] ?? '', self::TYPES, true) ? $x['typ'] : 'fakt';
        $gid = isset($x['lernziel']) && is_numeric($x['lernziel']) ? ($goalMap[(int)$x['lernziel']] ?? null) : null;
        Db::run('INSERT INTO d3_nw_items (unit_id, upload_id, typ, text, source, page, goal_id, pass_no) VALUES (?,?,?,?,?,?,?,?)',
            [$unitId, $uploadId, $typ, mb_substr($text, 0, 1000), mb_substr(trim((string)($x['quelle'] ?? '')), 0, 1000), isset($x['seite']) && is_numeric($x['seite']) ? (int)$x['seite'] : null, $gid, $pass]);
        return true;
    }

    /** Durchgang 1: Lernziele, Relevanz, Inhalte speichern */
    public static function applyExtraction(int $unitId, ?int $uploadId, array $d, int $pass = 1): array
    {
        foreach ((array)($d['lernziele'] ?? []) as $g) self::addGoal($unitId, (array)$g);
        $map = self::goalNumberMap($unitId);
        $n = 0;
        foreach ((array)($d['inhalte'] ?? []) as $x) if (self::addItem($unitId, $uploadId, (array)$x, $map, $pass)) $n++;
        $rel = self::relevanceOf(isset($d['relevanz']) && is_array($d['relevanz']) ? $d['relevanz'] : null);
        if ($rel !== null) self::applyRelevance($unitId, $rel, (array)$d['relevanz']);
        return ['goals' => count($map), 'items' => $n, 'relevance' => $rel !== null ? ['value' => $rel, 'text' => (string)($d['relevanz']['text'] ?? ''), 'dots' => (int)($d['relevanz']['punkte'] ?? 0)] : null];
    }

    /** Relevanz vom Kapitelauftakt: gilt fürs Kapitel, außer du hast selbst festgelegt oder der Import liefert eine */
    private static function applyRelevance(int $unitId, int $rel, array $raw): void
    {
        $c = Db::one('SELECT c.id, c.relevance, c.relevance_src FROM d3_nw_chapters c JOIN d3_nw_units u ON u.chapter_id = c.id WHERE u.id = ?', [$unitId]);
        if (!$c || in_array($c['relevance_src'], ['bestaetigt', 'import'], true)) return;
        $confirmed = (bool)(Settings::get('nw_relmap', [])['confirmed'] ?? false);
        Db::run('UPDATE d3_nw_chapters SET relevance = ?, relevance_src = ? WHERE id = ?', [$rel, $confirmed ? 'bestaetigt' : 'foto', $c['id']]);
        $seen = (array)Settings::get('nw_relmap', []);
        $seen['last'] = ['text' => (string)($raw['text'] ?? ''), 'dots' => (int)($raw['punkte'] ?? 0), 'value' => $rel, 'chapter_id' => (int)$c['id']];
        Settings::set('nw_relmap', $seen);
        if ((int)$c['relevance'] !== $rel) TmsPlan::markDirty('Relevanz vom Foto erkannt');
    }

    /** Einmalige Bestätigung: „Hohe Relevanz“ / 3 Punkte = hoch usw. */
    public static function confirmRelevanceMap(bool $ok): array
    {
        $m = (array)Settings::get('nw_relmap', []);
        $m['confirmed'] = $ok;
        $m['answered'] = true;
        Settings::set('nw_relmap', $m);
        if ($ok) Db::run("UPDATE d3_nw_chapters SET relevance_src = 'bestaetigt' WHERE relevance_src = 'foto'");
        return $m;
    }

    /** Durchgang 3: fehlende Punkte ergänzen, Abdeckung */
    public static function applyGap(int $unitId, ?int $uploadId, array $d): array
    {
        foreach ((array)($d['lernziele_fehlend'] ?? []) as $g) self::addGoal($unitId, (array)$g);
        $map = self::goalNumberMap($unitId);
        $n = 0;
        foreach ((array)($d['fehlend'] ?? []) as $x) if (self::addItem($unitId, $uploadId, (array)$x, $map, 3)) $n++;
        $cov = max(0, min(100, (int)($d['abdeckung_prozent'] ?? 0)));
        return ['coverage' => $cov, 'added' => $n];
    }

    /** Karten + Übungsfragen speichern (mit Prüfregeln und Doppelten-Filter) */
    public static function applyCards(int $unitId, array $d): array
    {
        $unit = NwPlan::unit($unitId);
        $rel = $unit['relevance'] ?? null;
        $map = self::goalNumberMap($unitId);
        $items = [];
        foreach (Db::all('SELECT id, typ, page, source, goal_id FROM d3_nw_items WHERE unit_id = ?', [$unitId]) as $r) $items[(int)$r['id']] = $r;
        $cards = 0; $dups = 0; $qs = 0; $qBad = 0;
        foreach ((array)($d['karten'] ?? []) as $k) {
            $iid = isset($k['inhalt']) && isset($items[(int)$k['inhalt']]) ? (int)$k['inhalt'] : null;
            $it = $iid ? $items[$iid] : null;
            $gid = isset($k['lernziel']) && is_numeric($k['lernziel']) ? ($map[(int)$k['lernziel']] ?? null) : ($it['goal_id'] ?? null);
            $type = in_array($k['typ'] ?? '', self::CARD_TYPES, true) ? $k['typ'] : 'frage';
            if ($it && $it['typ'] === 'aufgabe') $type = 'nachbau';
            $r = NwCards::add($unitId, ['goal_id' => $gid, 'item_id' => $iid, 'ctype' => $type, 'front' => (string)($k['vorne'] ?? ''), 'back' => (string)($k['hinten'] ?? ''),
                'source' => $it['source'] ?? '', 'page' => $it['page'] ?? null, 'relevance' => $rel, 'difficulty' => (int)($k['schwierigkeit'] ?? 2)]);
            $r === 'dup' ? $dups++ : ($r ? $cards++ : null);
        }
        // Fallback: jedes Lernziel braucht mindestens 3 Karten – fehlende aus den zugeordneten Inhalten (wörtlich, nichts erfunden)
        foreach (self::goals($unitId) as $g) {
            $have = (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE goal_id = ? AND status <> 'geloescht'", [$g['id']]);
            if ($have >= 3) continue;
            $mine = array_values(array_filter($items, fn($i) => (int)$i['goal_id'] === (int)$g['id']));
            $cands = [['front' => 'Lernziel: ' . $g['text'], 'back' => implode(' ', array_map(fn($i) => (string)Db::value('SELECT text FROM d3_nw_items WHERE id = ?', [$i['id']]), $mine)) ?: 'Siehe Buch S. ' . ($g['page'] ?? $unit['page_from'])]];
            foreach ($mine as $i) {
                $txt = (string)Db::value('SELECT text FROM d3_nw_items WHERE id = ?', [$i['id']]);
                $cands[] = ['front' => 'Zum Lernziel „' . mb_substr($g['text'], 0, 80) . '“: Was steht im Buch auf S. ' . ($i['page'] ?? '?') . '? (' . mb_substr($txt, 0, 40) . ' …)', 'back' => $txt, 'item' => (int)$i['id'], 'page' => $i['page'], 'source' => $i['source']];
                if ($gap = self::cloze($txt)) $cands[] = ['front' => 'Lückentext (S. ' . ($i['page'] ?? '?') . '): ' . $gap, 'back' => $txt, 'type' => 'luecke', 'item' => (int)$i['id'], 'page' => $i['page'], 'source' => $i['source']];
                $src = trim((string)$i['source']);
                if (mb_strlen($src) > 30 && NwImport::norm($src) !== NwImport::norm($txt)) {
                    $half = mb_substr($src, 0, (int)(mb_strlen($src) / 2));
                    $cands[] = ['front' => 'Ergänze den Satz aus dem Buch (S. ' . ($i['page'] ?? '?') . '): „' . preg_replace('/\s+\S*$/u', '', $half) . ' …“', 'back' => $src, 'item' => (int)$i['id'], 'page' => $i['page'], 'source' => $src];
                }
            }
            foreach ($cands as $c) {
                if ($have >= 3) break;
                if (NwCards::add($unitId, ['goal_id' => (int)$g['id'], 'item_id' => $c['item'] ?? null, 'ctype' => $c['type'] ?? 'frage', 'front' => $c['front'], 'back' => $c['back'], 'source' => $c['source'] ?? '', 'page' => $c['page'] ?? $g['page'], 'relevance' => $rel]) === true) { $have++; $cards++; }
            }
        }
        foreach ((array)($d['fragen'] ?? []) as $q) {
            $iid = isset($q['inhalt']) && isset($items[(int)$q['inhalt']]) ? (int)$q['inhalt'] : null;
            $gid = isset($q['lernziel']) && is_numeric($q['lernziel']) ? ($map[(int)$q['lernziel']] ?? null) : ($iid ? $items[$iid]['goal_id'] : null);
            $ok = NwCards::addQuestion($unitId, ['goal_id' => $gid, 'stem' => (string)($q['frage'] ?? ''), 'options' => (array)($q['optionen'] ?? []), 'correct' => (int)($q['richtig'] ?? -1),
                'explanation' => (string)($q['erklaerung'] ?? ''), 'source' => $iid ? $items[$iid]['source'] : '', 'page' => $iid ? $items[$iid]['page'] : null, 'relevance' => $rel]);
            $ok === true ? $qs++ : $qBad++;
        }
        return ['cards' => $cards, 'duplicates' => $dups, 'questions' => $qs, 'questions_rejected' => $qBad, 'goals' => count($map)];
    }

    /** Durchgang 2: Urteile übernehmen */
    public static function applyVerify(int $unitId, array $d): array
    {
        $num = fn($id, $p) => (int)preg_replace('/^' . $p . '/', '', (string)$id);
        $out = ['items_wrong' => 0, 'cards_wrong' => 0, 'q_ok' => 0, 'q_bad' => 0];
        foreach ((array)($d['inhalte'] ?? []) as $v) {
            $id = $num($v['id'] ?? '', 'i');
            if (!$id || !in_array($v['urteil'] ?? '', ['ok', 'falsch', 'unsicher'], true)) continue;
            Db::run('UPDATE d3_nw_items SET verdict = ?, note = ? WHERE id = ? AND unit_id = ?', [$v['urteil'], mb_substr((string)($v['grund'] ?? ''), 0, 490), $id, $unitId]);
            if ($v['urteil'] === 'falsch') {
                $out['items_wrong']++;
                Db::run("UPDATE d3_nw_cards SET status = 'gemeldet', report_note = ? WHERE item_id = ? AND status = 'aktiv'", ['Prüfung: Inhalt passt nicht zur Seite. ' . mb_substr((string)($v['grund'] ?? ''), 0, 300), $id]);
            }
        }
        foreach ((array)($d['karten'] ?? []) as $v) {
            $id = $num($v['id'] ?? '', 'c');
            if ($id && ($v['urteil'] ?? '') === 'falsch') {
                Db::run("UPDATE d3_nw_cards SET status = 'gemeldet', report_note = ? WHERE id = ? AND unit_id = ? AND status = 'aktiv'", ['Prüfung: ' . mb_substr((string)($v['grund'] ?? 'widerspricht der Seite'), 0, 400), $id, $unitId]);
                $out['cards_wrong']++;
            }
        }
        $checked = [];
        foreach ((array)($d['fragen'] ?? []) as $v) {
            $id = $num($v['id'] ?? '', 'q');
            $q = $id ? Db::one('SELECT id, correct FROM d3_nw_questions WHERE id = ? AND unit_id = ?', [$id, $unitId]) : null;
            if (!$q) continue;
            $checked[$id] = true;
            $agree = ($v['urteil'] ?? '') === 'ok' && isset($v['richtige_antwort']) && (int)$v['richtige_antwort'] === (int)$q['correct'];
            Db::run('UPDATE d3_nw_questions SET checked = ?, status = ?, report_note = ? WHERE id = ?', [$agree ? 'ok' : 'falsch', $agree ? 'aktiv' : 'pausiert', $agree ? '' : 'Zweite Prüfung: ' . mb_substr((string)($v['grund'] ?? 'andere Lösung'), 0, 400), $id]);
            $agree ? $out['q_ok']++ : $out['q_bad']++;
        }
        return $out;
    }
}
