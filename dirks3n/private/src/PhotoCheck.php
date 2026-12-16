<?php
declare(strict_types=1);

/**
 * Foto-Analyse nach einer gelesenen Seite oder einer Simulation (nur Gemini, kostenloser Tarif).
 *
 * Ablauf: Foto(s) → Qualitätsprüfung → Stufe 1 (Gemini liest und erstellt strukturiertes JSON)
 *        → feste Regeln (nachrechnen, Einheiten, Reaktionsgleichungen, Lösungsschlüssel)
 *        → Stufe 2 (unabhängige Prüfung durch ein zweites Modell, sieht die Sicherheit aus Stufe 1 nicht)
 *        → Sicherheit je Punkt → du prüfst alles neben dem Foto → erst dann wird gespeichert.
 * Nat: Lernfragen "Lernfrage (KI)" in die Wiederholung. Andere Untertests: Fehler gegen deine Lösung, Ursache, "Übung (KI)".
 * Probemodus: nichts wird gespeichert, du bewertest nur richtig/falsch (Genauigkeitsbericht).
 * Fotos: nur verkleinert gespeichert, außerhalb des Webverzeichnisses, nach Speichern/Verwerfen sofort gelöscht, sonst nach 24 h.
 */
final class PhotoCheck
{
    public const MAX_IMAGES = 4;
    public const MAX_BYTES = 4_000_000;
    public const KEEP_HOURS = 24;
    public const WAIT_HOURS = 48;
    /** Ab dieser Sicherheit ist ein Punkt vorausgewählt */
    public const PRESELECT = 60;
    /** Grenzwerte der Qualitätsprüfung (an Testbildern eingestellt) */
    public const Q_DARK = 55, Q_BRIGHT = 248, Q_CONTRAST = 70, Q_SHARP = 15.0, Q_MIN_PX = 700;
    /** Zwei Anfragen je Auswertung (Stufe 1 + Stufe 2) */
    public const REQUESTS = 2;

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_photo_jobs');
    }

    private static function dir(): string
    {
        $d = D3_PRIVATE . '/uploads/photo';
        if (!is_dir($d)) @mkdir($d, 0700, true);
        if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
        return $d;
    }

    // ------------------------------------------------------------------ Hochladen + Qualität
    /**
     * Neuer Auftrag. $images: [['mime' => 'image/jpeg', 'data' => base64], ...] (in der App schon verkleinert).
     * $in: session_id | mode, subtest, book, label; trial; answer_key; hint
     */
    public static function create(array $in, array $images): array
    {
        if (!self::available()) throw new RuntimeException('Update 10 ist noch nicht eingerichtet (Migration 10).');
        if (!$images) throw new InvalidArgumentException('Bitte mindestens ein Foto auswählen.');
        if (count($images) > self::MAX_IMAGES) throw new InvalidArgumentException('Höchstens ' . self::MAX_IMAGES . ' Fotos auf einmal.');
        if (!Ai::photosAllowed('study_photo')) throw new InvalidArgumentException('Lern-Fotos sind noch nicht freigegeben.');
        $trial = !empty($in['trial']);
        $sid = (int)($in['session_id'] ?? 0);
        $mode = (string)($in['mode'] ?? 'nat');
        $subtest = (string)($in['subtest'] ?? '');
        $book = (string)($in['book'] ?? '');
        $unit = null;
        $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 200);
        if ($sid) {
            $s = TmsPlan::session($sid);
            $book = (string)$s['book'];
            $subtest = (string)$s['subtest'];
            $unit = $s['unit_id'];
            $mode = isset(TmsStoff::BOOKS[$book]) ? 'nat' : 'strategie';
            $label = $s['title'] . ($s['page_from'] && !str_contains($s['title'], 'S. ') ? " (S. {$s['page_from']}–{$s['page_to']})" : '');
        }
        if (!in_array($mode, ['nat', 'strategie'], true)) throw new InvalidArgumentException('Unbekannte Art');
        if ($mode === 'nat' && !isset(TmsStoff::BOOKS[$book])) throw new InvalidArgumentException('Bitte das Fach wählen.');
        if ($mode === 'strategie' && (!isset(Tms::SUBTESTS[$subtest]) || $subtest === 'nw')) throw new InvalidArgumentException('Bitte den Untertest wählen.');
        $key = mb_substr(trim((string)($in['answer_key'] ?? '')), 0, 2000);
        if ($mode === 'strategie' && !RuleCheck::answerKey($key)) throw new InvalidArgumentException('Bitte die richtige Lösung eintragen (z. B. "1A 2C 3D"), damit Fehler sicher erkannt werden.');

        $stored = [];
        $problems = [];
        Db::run('INSERT INTO d3_photo_jobs (session_id, mode, subtest, book, unit_id, label, trial, status, answer_key) VALUES (?,?,?,?,?,?,?,?,?)',
            [$sid ?: null, $mode, $subtest, $book, $unit, $label ?: ($mode === 'nat' ? TmsStoff::BOOKS[$book] : Tms::SUBTESTS[$subtest][1]), $trial ? 1 : 0, 'neu', $key ?: null]);
        $id = (int)Db::pdo()->lastInsertId();
        try {
            foreach (array_values($images) as $i => $img) {
                $s = self::storeImage($id, $i, (string)($img['mime'] ?? ''), (string)($img['data'] ?? ''));
                $stored[] = $s;
                if ($s['quality']['problems']) $problems[] = 'Foto ' . ($i + 1) . ': ' . implode(', ', $s['quality']['problems']);
            }
        } catch (Throwable $e) {
            self::deleteImages($id, $stored);
            Db::run('DELETE FROM d3_photo_jobs WHERE id = ?', [$id]);
            throw $e;
        }
        Db::run('UPDATE d3_photo_jobs SET images_json = ? WHERE id = ?', [json_encode($stored), $id]);
        // Schlechte Qualität: nicht auswerten (spart Anfragen), außer du willst es trotzdem
        if ($problems && empty($in['force'])) {
            Db::run("UPDATE d3_photo_jobs SET status = 'fehler', note = ? WHERE id = ?", ['Qualität: ' . implode('; ', $problems), $id]);
            self::deleteImages($id);
            return self::get($id) + ['quality_problems' => $problems];
        }
        return self::analyse($id, (string)($in['hint'] ?? ''));
    }

    /** Bild prüfen, neu kodieren (entfernt Ortsdaten und andere Metadaten), verkleinert speichern */
    private static function storeImage(int $job, int $n, string $mime, string $b64): array
    {
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw new InvalidArgumentException('Bitte Fotos als JPG oder PNG.');
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) < 1000) throw new InvalidArgumentException('Foto ' . ($n + 1) . ' ist beschädigt.');
        if (strlen($raw) > self::MAX_BYTES) throw new InvalidArgumentException('Foto ' . ($n + 1) . ' ist zu groß (höchstens 4 MB).');
        $info = @getimagesizefromstring($raw);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new InvalidArgumentException('Foto ' . ($n + 1) . ' ist kein gültiges Bild.');
        if (!function_exists('imagecreatefromstring')) {
            $name = "j{$job}_" . bin2hex(random_bytes(8)) . '.jpg';
            file_put_contents(self::dir() . '/' . $name, $raw);
            return ['file' => $name, 'w' => $info[0], 'h' => $info[1], 'quality' => ['problems' => [], 'note' => 'Qualität nicht prüfbar (GD fehlt)']];
        }
        $im = @imagecreatefromstring($raw);
        if (!$im) throw new InvalidArgumentException('Foto ' . ($n + 1) . ' lässt sich nicht öffnen.');
        $im = NwUpload::upright($im, $raw);   // Handyfotos: Drehhinweis vor dem Neukodieren anwenden
        $w = imagesx($im);
        $h = imagesy($im);
        $max = 2000;
        if (max($w, $h) > $max) {
            $f = $max / max($w, $h);
            $im2 = imagescale($im, (int)round($w * $f), (int)round($h * $f), IMG_BICUBIC);
            imagedestroy($im);
            $im = $im2;
            $w = imagesx($im);
            $h = imagesy($im);
        }
        $q = self::quality($im);
        $name = "j{$job}_" . bin2hex(random_bytes(8)) . '.jpg';
        imagejpeg($im, self::dir() . '/' . $name, 85);
        imagedestroy($im);
        @chmod(self::dir() . '/' . $name, 0600);
        return ['file' => $name, 'w' => $w, 'h' => $h, 'quality' => $q];
    }

    /** Helligkeit, Kontrast, Schärfe (Laplace-Varianz) auf einer verkleinerten Graustufen-Kopie */
    public static function quality($im): array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $sw = 400;
        $sh = max(1, (int)round($h * $sw / max(1, $w)));
        $s = imagescale($im, $sw, $sh, IMG_BILINEAR_FIXED);
        $g = [];
        $sum = 0.0;
        for ($y = 0; $y < $sh; $y++) {
            for ($x = 0; $x < $sw; $x++) {
                $c = imagecolorat($s, $x, $y);
                $v = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
                $g[$y][$x] = $v;
                $sum += $v;
            }
        }
        imagedestroy($s);
        $n = $sw * $sh;
        $mean = $sum / $n;
        // Kontrast = Abstand dunkelste 0,2 % (Schrift) zu hellsten 2 % (Papier) – robust, auch wenn wenig Text auf der Seite steht
        $hist = array_fill(0, 256, 0);
        foreach ($g as $row) foreach ($row as $v) $hist[(int)$v]++;
        $pct = function (float $p) use ($hist, $n): int { $acc = 0; foreach ($hist as $v => $k) { $acc += $k; if ($acc >= $p * $n) return $v; } return 255; };
        $std = $pct(0.98) - $pct(0.002);
        $lap = [];
        for ($y = 1; $y < $sh - 1; $y++) {
            for ($x = 1; $x < $sw - 1; $x++) {
                $lap[] = 4 * $g[$y][$x] - $g[$y - 1][$x] - $g[$y + 1][$x] - $g[$y][$x - 1] - $g[$y][$x + 1];
            }
        }
        $lm = $lap ? array_sum($lap) / count($lap) : 0;
        $lv = 0.0;
        foreach ($lap as $v) $lv += ($v - $lm) ** 2;
        $sharp = $lap ? $lv / count($lap) / 10 : 0; // skaliert, damit Werte gut lesbar sind
        $p = [];
        if (min($w, $h) < self::Q_MIN_PX) $p[] = 'zu klein (näher ran oder höhere Auflösung)';
        if ($mean < self::Q_DARK) $p[] = 'zu dunkel';
        if ($mean > self::Q_BRIGHT && $std < self::Q_CONTRAST) $p[] = 'überbelichtet';
        elseif ($std < self::Q_CONTRAST) $p[] = 'zu wenig Kontrast';
        if ($sharp < self::Q_SHARP) $p[] = 'unscharf';
        return ['brightness' => (int)round($mean), 'contrast' => (int)round($std), 'sharpness' => round($sharp, 1), 'px' => [$w, $h], 'problems' => $p];
    }

    // ------------------------------------------------------------------ Auswertung
    public static function analyse(int $id, string $hint = ''): array
    {
        $j = self::row($id);
        if (!Gemini::configured()) {
            Db::run("UPDATE d3_photo_jobs SET status = 'fehler', note = ? WHERE id = ?", ['Kein Gemini-API-Schlüssel in config.php – die Foto-Analyse nutzt nur Gemini.', $id]);
            self::deleteImages($id);
            return self::get($id);
        }
        if (!self::budgetOk()) {
            Db::run("UPDATE d3_photo_jobs SET status = 'wartet', note = ? WHERE id = ?", [self::waitText(), $id]);
            return self::get($id);
        }
        $imgs = self::imageParts($j);
        if (!$imgs) {
            Db::run("UPDATE d3_photo_jobs SET status = 'fehler', note = ? WHERE id = ?", ['Die Fotos sind nicht mehr vorhanden.', $id]);
            return self::get($id);
        }
        $ctx = self::context($j);
        // Stufe 1
        [$sys, $schema] = $j['mode'] === 'nat' ? self::promptNat($ctx) : self::promptStrategy($ctx);
        $text = "Kontext:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE) . ($hint !== '' ? "\nHinweis von mir: " . mb_substr($hint, 0, 300) : '');
        $r1 = Gemini::structured('study_photo', $sys, array_merge($imgs, [['type' => 'text', 'text' => $text]]), $schema, 6000);
        if (!($r1['ok'] ?? false)) {
            $limit = !Gemini::available();
            Db::run('UPDATE d3_photo_jobs SET status = ?, note = ? WHERE id = ?', [$limit ? 'wartet' : 'fehler', $limit ? self::waitText() : 'Auswertung fehlgeschlagen: ' . mb_substr((string)($r1['error'] ?? 'unbekannt'), 0, 300), $id]);
            if (!$limit) self::deleteImages($id);
            return self::get($id);
        }
        $items = $j['mode'] === 'nat' ? self::itemsNat((array)$r1['data']) : self::itemsStrategy((array)$r1['data'], RuleCheck::answerKey((string)$j['answer_key']));
        $readable = (bool)($r1['data']['lesbar'] ?? true);
        // Regeln
        foreach ($items as &$it) $it['rules'] = self::rules($it);
        unset($it);
        // Stufe 2 – unabhängige Prüfung (anderes Modell, ohne Sicherheit aus Stufe 1)
        $model2 = '';
        $note = '';
        $check = null;
        if ($items && Gemini::available()) {
            $r2 = Gemini::structured('study_check', self::promptCheck($j['mode']), array_merge($imgs, [['type' => 'text', 'text' => self::checkInput($items, $ctx)]]), self::schemaCheck(), 3000);
            if ($r2['ok'] ?? false) {
                $check = [];
                foreach ((array)($r2['data']['pruefungen'] ?? []) as $c) if (isset($c['ref'])) $check[(string)$c['ref']] = $c;
                $model2 = (string)($r2['model'] ?? '');
                if (array_key_exists('lesbar', (array)$r2['data']) && !$r2['data']['lesbar']) $readable = false;
            } else {
                $note = 'Zweite Prüfung nicht möglich (' . mb_substr((string)($r2['error'] ?? ''), 0, 120) . ') – Sicherheit deshalb niedriger.';
            }
        } elseif ($items) {
            $note = 'Zweite Prüfung heute nicht mehr möglich (Gemini-Limit) – Sicherheit deshalb niedriger.';
        }
        foreach ($items as &$it) {
            $c = $check[$it['ref']] ?? null;
            $it['check'] = $c ? ['verdict' => in_array($c['urteil'] ?? '', ['ok', 'falsch', 'unsicher'], true) ? $c['urteil'] : 'unsicher',
                'reason' => mb_substr((string)($c['grund'] ?? ''), 0, 300), 'fix' => mb_substr((string)($c['korrektur'] ?? ''), 0, 500)] : null;
            $it['conf'] = self::confidence($it, $check !== null, $readable);
            $it['take'] = $it['conf'] >= self::PRESELECT && !self::ruleFailed($it) && (($it['check']['verdict'] ?? '') !== 'falsch')
                && ($it['kind'] !== 'aufgabe' || $it['richtig'] === false);
        }
        unset($it);
        $res = ['readable' => $readable, 'summary' => mb_substr((string)($r1['data']['zusammenfassung'] ?? $r1['data']['gesamt'] ?? ''), 0, 1200), 'items' => $items,
            'unsure' => array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 200), (array)($r1['data']['unsicher'] ?? [])), 0, 10), 'checked' => $check !== null];
        Db::run("UPDATE d3_photo_jobs SET status = 'pruefen', result_json = ?, model1 = ?, model2 = ?, note = ?, analysed_at = NOW() WHERE id = ?",
            [json_encode($res, JSON_UNESCAPED_UNICODE), mb_substr((string)($r1['model'] ?? ''), 0, 60), mb_substr($model2, 0, 60), $readable ? $note : trim('Foto schwer lesbar – bitte alles genau prüfen. ' . $note), $id]);
        return self::get($id);
    }

    private static function budgetOk(): bool
    {
        return Gemini::available() && Gemini::requestsToday() + self::REQUESTS <= Gemini::dailyLimit();
    }

    private static function waitText(): string
    {
        return 'Gemini-Tageslimit erreicht. Die Fotos werden automatisch ausgewertet, sobald wieder Anfragen frei sind (meist am nächsten Morgen).';
    }

    private static function imageParts(array $j): array
    {
        $out = [];
        foreach ((array)json_decode((string)$j['images_json'], true) as $im) {
            $f = self::dir() . '/' . basename((string)$im['file']);
            if (is_file($f)) $out[] = ['type' => 'image', 'mime' => 'image/jpeg', 'data' => base64_encode((string)file_get_contents($f))];
        }
        return $out;
    }

    /** Was die KI über die Einheit wissen soll (Buch, Seiten, wichtige Formeln aus der Wissensbasis) */
    private static function context(array $j): array
    {
        $c = ['art' => $j['mode'] === 'nat' ? 'Buchseite Naturwissenschaften' : 'Simulation ' . (Tms::SUBTESTS[$j['subtest']][0] ?? $j['subtest']), 'einheit' => $j['label']];
        if ($j['mode'] === 'nat') {
            $c['fach'] = TmsStoff::BOOKS[$j['book']] ?? $j['book'];
            $u = $j['unit_id'] ? TmsStoff::get((int)$j['unit_id']) : null;
            if ($u) {
                $c['abschnitt'] = $u['code'] . ' ' . $u['title'];
                $t = Knowledge::topicFor($j['book'], (string)$u['code']);
                if ($t) {
                    $c['wichtigkeit_im_test'] = $t[4] . ' von 5';
                    $c['wichtige_punkte'] = array_values(array_map(fn($i) => $i[3] . ': ' . $i[4],
                        array_filter(Knowledge::data()['items'], fn($i) => $i[0] === $t[0] && $i[1] === $t[1] && $i[5] !== 'optional')));
                }
            }
        } else {
            $c['ursachen'] = Tms::CAUSES;
            $c['strategien'] = array_map(fn($s) => $s[1] . ': ' . mb_substr($s[2], 0, 200), Knowledge::strategies($j['subtest']));
            $c['loesung'] = RuleCheck::answerKey((string)$j['answer_key']);
        }
        return $c;
    }

    private static function promptNat(array $ctx): array
    {
        $sys = 'Du wertest Fotos von Buchseiten für die TMSnat-Vorbereitung aus (Fach: ' . ($ctx['fach'] ?? '') . '). Antworte auf Deutsch, ohne Emojis. '
            . 'Arbeite NUR mit dem, was auf dem Foto steht. Erfinde nichts; was du nicht sicher lesen kannst, kommt in "unsicher". '
            . 'lesbar: false, wenn große Teile nicht lesbar sind. zusammenfassung: 3–5 Sätze in eigenen Worten. '
            . 'fragen: 4–10 Lernfragen in eigenen Worten (keine wörtlichen Buchsätze), die man mit dieser Seite beantworten kann; wichtige Punkte (siehe Kontext) zuerst. '
            . 'typ "frei" (kurze Antwort), "mc" (genau 4 optionen, loesung = Text der richtigen Option) oder "rechnen". '
            . 'Bei "rechnen": ausdruck = reiner Zahlen-Rechenausdruck ohne Einheiten (z. B. "0,5*2*10^2"), wert = Ergebnis als Zahl, einheit = Einheit des Ergebnisses, '
            . 'erwartete_einheit = SI-Einheit der gesuchten Größe (z. B. "N" für eine Kraft). formel: die verwendete Formel, wenn es eine gibt, sonst leer. '
            . 'seite: Seitenzahl, wenn sichtbar. konfidenz: 0–100, wie sicher du bist, dass Frage und Lösung fachlich stimmen und zur Seite passen. '
            . 'gleichungen: Reaktionsgleichungen genau so, wie sie auf der Seite stehen (Koeffizienten mit Leerzeichen, Ladung wie "Fe3+" oder "SO4^2-"), mit kurzer beschreibung.';
        $schema = ['type' => 'object', 'properties' => [
            'lesbar' => ['type' => 'boolean'], 'zusammenfassung' => ['type' => 'string'],
            'fragen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'typ' => ['type' => 'string', 'enum' => ['frei', 'mc', 'rechnen']], 'frage' => ['type' => 'string'], 'optionen' => ['type' => 'array', 'items' => ['type' => 'string']],
                'loesung' => ['type' => 'string'], 'erklaerung' => ['type' => 'string'], 'formel' => ['type' => 'string'], 'seite' => ['type' => 'string'],
                'ausdruck' => ['type' => 'string'], 'wert' => ['type' => 'number'], 'einheit' => ['type' => 'string'], 'erwartete_einheit' => ['type' => 'string'],
                'konfidenz' => ['type' => 'integer']], 'required' => ['typ', 'frage', 'loesung', 'konfidenz']]],
            'gleichungen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'text' => ['type' => 'string'], 'beschreibung' => ['type' => 'string'], 'konfidenz' => ['type' => 'integer']], 'required' => ['text', 'konfidenz']]],
            'unsicher' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], 'required' => ['lesbar', 'zusammenfassung', 'fragen']];
        return [$sys, $schema];
    }

    private static function promptStrategy(array $ctx): array
    {
        $sys = 'Du wertest das Foto einer bearbeiteten TMSnat-Simulation aus (' . ($ctx['art'] ?? '') . '). Antworte auf Deutsch, ohne Emojis. '
            . 'Lies für jede Aufgabennummer ab, welche Antwort (A–E) angekreuzt ist (antwort_foto, leer wenn nichts erkennbar). '
            . 'Die richtige Lösung steht im Kontext ("loesung") – vergleiche damit, rate sie nicht selbst. '
            . 'Für jede FALSCHE Aufgabe: ursache = einer der Schlüssel aus "ursachen", erklaerung = 1–3 Sätze, woran es vermutlich lag (anhand von Notizen/Rechnungen auf dem Foto; wenn nichts zu sehen ist, sag das), '
            . 'uebung = eine kurze neue Übungsaufgabe in eigenen Worten zum selben Fehlertyp (frage, loesung, erklaerung), KEINE Kopie der Originalaufgabe. '
            . 'Richtige Aufgaben nur mit nr, antwort_foto und richtig=true aufführen. konfidenz: 0–100, wie sicher du die Ankreuzung gelesen hast. '
            . 'gesamt: 2–3 Sätze zum Muster der Fehler und welche Strategie aus dem Kontext hilft.';
        $schema = ['type' => 'object', 'properties' => [
            'lesbar' => ['type' => 'boolean'], 'gesamt' => ['type' => 'string'],
            'aufgaben' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'nr' => ['type' => 'integer'], 'antwort_foto' => ['type' => 'string'], 'richtig' => ['type' => 'boolean'],
                'ursache' => ['type' => 'string', 'enum' => array_keys(Tms::CAUSES)], 'erklaerung' => ['type' => 'string'],
                'uebung' => ['type' => 'object', 'properties' => ['frage' => ['type' => 'string'], 'loesung' => ['type' => 'string'], 'erklaerung' => ['type' => 'string']]],
                'konfidenz' => ['type' => 'integer']], 'required' => ['nr', 'antwort_foto', 'konfidenz']]],
            'unsicher' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], 'required' => ['lesbar', 'aufgaben']];
        return [$sys, $schema];
    }

    private static function itemsNat(array $d): array
    {
        $out = [];
        $s = fn($v, $n = 1000) => trim(mb_substr(strip_tags((string)$v), 0, $n));
        foreach (array_slice((array)($d['fragen'] ?? []), 0, 15) as $i => $q) {
            $typ = in_array($q['typ'] ?? '', ['frei', 'mc', 'rechnen'], true) ? $q['typ'] : 'frei';
            $opt = array_values(array_filter(array_map(fn($o) => $s($o, 300), (array)($q['optionen'] ?? []))));
            if ($typ === 'mc' && count($opt) < 2) $typ = 'frei';
            $it = ['ref' => 'q' . ($i + 1), 'kind' => 'frage', 'typ' => $typ, 'frage' => $s($q['frage'] ?? ''), 'optionen' => $typ === 'mc' ? $opt : [],
                'loesung' => $s($q['loesung'] ?? ''), 'erklaerung' => $s($q['erklaerung'] ?? ''), 'formel' => $s($q['formel'] ?? '', 300), 'seite' => $s($q['seite'] ?? '', 20),
                'conf_model' => max(0, min(100, (int)($q['konfidenz'] ?? 50)))];
            if ($typ === 'rechnen') $it += ['ausdruck' => $s($q['ausdruck'] ?? '', 300), 'wert' => isset($q['wert']) && is_numeric($q['wert']) ? (float)$q['wert'] : null,
                'einheit' => $s($q['einheit'] ?? '', 40), 'erwartete_einheit' => $s($q['erwartete_einheit'] ?? '', 40)];
            if ($it['frage'] === '' || $it['loesung'] === '') continue;
            if ($typ === 'mc' && !in_array($it['loesung'], $opt, true)) $it['mc_mismatch'] = true;
            $out[] = $it;
        }
        foreach (array_slice((array)($d['gleichungen'] ?? []), 0, 8) as $i => $g) {
            $t = $s($g['text'] ?? '', 300);
            if ($t === '') continue;
            $out[] = ['ref' => 'g' . ($i + 1), 'kind' => 'gleichung', 'text' => $t, 'beschreibung' => $s($g['beschreibung'] ?? '', 200), 'formel' => $t,
                'conf_model' => max(0, min(100, (int)($g['konfidenz'] ?? 50)))];
        }
        return $out;
    }

    private static function itemsStrategy(array $d, array $key): array
    {
        $out = [];
        $seen = [];
        $s = fn($v, $n = 1000) => trim(mb_substr(strip_tags((string)$v), 0, $n));
        foreach ((array)($d['aufgaben'] ?? []) as $a) {
            $nr = (int)($a['nr'] ?? 0);
            if ($nr < 1 || $nr > 40 || isset($seen[$nr])) continue;
            $seen[$nr] = true;
            $ans = strtoupper(mb_substr(trim((string)($a['antwort_foto'] ?? '')), 0, 1));
            $ans = preg_match('/^[A-E]$/', $ans) ? $ans : '';
            $sol = $key[$nr] ?? null;
            // Die Regel entscheidet über richtig/falsch – nicht die KI
            $right = $sol === null || $ans === '' ? null : $ans === $sol;
            $u = (array)($a['uebung'] ?? []);
            $out[] = ['ref' => 'a' . $nr, 'kind' => 'aufgabe', 'nr' => $nr, 'antwort_foto' => $ans, 'loesung' => $sol ?? '', 'richtig' => $right,
                'ki_richtig' => isset($a['richtig']) ? (bool)$a['richtig'] : null,
                'ursache' => isset(Tms::CAUSES[$a['ursache'] ?? '']) ? $a['ursache'] : 'verstaendnis', 'erklaerung' => $s($a['erklaerung'] ?? ''),
                'uebung' => ['frage' => $s($u['frage'] ?? ''), 'loesung' => $s($u['loesung'] ?? ''), 'erklaerung' => $s($u['erklaerung'] ?? '')],
                'conf_model' => max(0, min(100, (int)($a['konfidenz'] ?? 50)))];
        }
        // Aufgaben aus der Lösung, die auf dem Foto fehlen
        foreach ($key as $nr => $sol) {
            if (isset($seen[$nr])) continue;
            $out[] = ['ref' => 'a' . $nr, 'kind' => 'aufgabe', 'nr' => $nr, 'antwort_foto' => '', 'loesung' => $sol, 'richtig' => null, 'ki_richtig' => null,
                'ursache' => 'zeit', 'erklaerung' => 'Auf dem Foto nicht gefunden – nicht bearbeitet oder nicht lesbar.', 'uebung' => ['frage' => '', 'loesung' => '', 'erklaerung' => ''], 'conf_model' => 20];
        }
        usort($out, fn($a, $b) => $a['nr'] <=> $b['nr']);
        return $out;
    }

    /** Feste Regeln je Punkt: [['name' => …, 'ok' => true|false|null, 'text' => …]] */
    public static function rules(array $it): array
    {
        $r = [];
        if ($it['kind'] === 'frage' && $it['typ'] === 'rechnen') {
            if (($it['ausdruck'] ?? '') !== '' && $it['wert'] !== null) $r[] = ['name' => 'Nachrechnen'] + RuleCheck::recalc($it['ausdruck'], $it['wert']);
            else $r[] = ['name' => 'Nachrechnen', 'ok' => null, 'text' => 'Kein Rechenweg angegeben'];
            if (($it['einheit'] ?? '') !== '' && ($it['erwartete_einheit'] ?? '') !== '') $r[] = ['name' => 'Einheit'] + RuleCheck::sameUnit($it['einheit'], $it['erwartete_einheit']);
            elseif (($it['einheit'] ?? '') !== '' && RuleCheck::dimension($it['einheit']) === null) $r[] = ['name' => 'Einheit', 'ok' => null, 'text' => 'Unbekannte Einheit: ' . $it['einheit']];
        }
        if ($it['kind'] === 'frage' && !empty($it['mc_mismatch'])) $r[] = ['name' => 'Lösung', 'ok' => false, 'text' => 'Die Lösung ist keine der Antwortmöglichkeiten'];
        if ($it['kind'] === 'gleichung') $r[] = ['name' => 'Reaktionsgleichung'] + RuleCheck::balanced($it['text']);
        if ($it['kind'] === 'frage' && preg_match('/(->|→|⇌)/u', $it['loesung'])) $r[] = ['name' => 'Reaktionsgleichung'] + RuleCheck::balanced($it['loesung']);
        if ($it['kind'] === 'aufgabe') {
            if ($it['loesung'] === '') $r[] = ['name' => 'Lösung', 'ok' => null, 'text' => 'Keine Lösung für Aufgabe ' . $it['nr'] . ' eingetragen'];
            elseif ($it['antwort_foto'] === '') $r[] = ['name' => 'Ankreuzung', 'ok' => null, 'text' => 'Keine Ankreuzung erkannt'];
            else {
                $r[] = ['name' => 'Abgleich mit deiner Lösung', 'ok' => true, 'text' => "Angekreuzt {$it['antwort_foto']}, richtig ist {$it['loesung']}"];
                if ($it['ki_richtig'] !== null && $it['ki_richtig'] !== $it['richtig']) $r[] = ['name' => 'KI-Abgleich', 'ok' => null, 'text' => 'Die KI hatte es anders bewertet – maßgeblich ist deine Lösung'];
            }
        }
        return $r;
    }

    private static function ruleFailed(array $it): bool
    {
        foreach ($it['rules'] ?? [] as $r) if ($r['ok'] === false) return true;
        return false;
    }

    /** Sicherheit 0–100 aus: Einschätzung Stufe 1, Urteil Stufe 2, festen Regeln, Lesbarkeit */
    public static function confidence(array $it, bool $checked, bool $readable): int
    {
        $c = (int)($it['conf_model'] ?? 50);
        $v = $it['check']['verdict'] ?? null;
        if (!$checked) $c = min($c, 60);
        elseif ($v === 'ok') $c = min(100, $c + 10);
        elseif ($v === 'unsicher') $c = min($c, 50);
        elseif ($v === 'falsch') $c = min($c, 25);
        elseif ($v === null) $c = min($c, 55); // Stufe 2 hat den Punkt nicht bewertet
        foreach ($it['rules'] ?? [] as $r) {
            if ($r['ok'] === false && $r['name'] !== 'Abgleich mit deiner Lösung') $c = min($c, 15);
            if ($r['ok'] === true && in_array($r['name'], ['Nachrechnen', 'Einheit', 'Reaktionsgleichung'], true)) $c = min(100, $c + 5);
        }
        if (!$readable) $c = min($c, 40);
        return max(0, min(100, $c));
    }

    private static function promptCheck(string $mode): string
    {
        return 'Du bist ein strenger, unabhängiger Prüfer. Eine andere KI hat das Foto ausgewertet; du bekommst ihre Punkte OHNE deren Einschätzung. '
            . 'Prüfe jeden Punkt selbst am Foto und mit Fachwissen. Antworte auf Deutsch, ohne Emojis. urteil: "ok" nur, wenn du es selbst nachvollzogen hast; '
            . '"falsch", wenn es fachlich falsch ist oder nicht zum Foto passt (dann korrektur angeben); "unsicher", wenn du es nicht prüfen kannst. '
            . ($mode === 'nat' ? 'Achte auf Rechenfehler, Einheiten, vertauschte Begriffe und Aussagen, die so nicht auf der Seite stehen. '
                : 'Prüfe vor allem, ob die abgelesene Ankreuzung (antwort_foto) wirklich so auf dem Foto steht, und ob Ursache und Übung zum Fehler passen. ')
            . 'lesbar: false, wenn das Foto für eine sichere Prüfung zu schlecht ist.';
    }

    private static function schemaCheck(): array
    {
        return ['type' => 'object', 'properties' => [
            'lesbar' => ['type' => 'boolean'],
            'pruefungen' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'ref' => ['type' => 'string'], 'urteil' => ['type' => 'string', 'enum' => ['ok', 'falsch', 'unsicher']],
                'grund' => ['type' => 'string'], 'korrektur' => ['type' => 'string']], 'required' => ['ref', 'urteil']]],
        ], 'required' => ['pruefungen']];
    }

    private static function checkInput(array $items, array $ctx): string
    {
        $slim = array_map(function ($it) {
            unset($it['conf_model'], $it['rules'], $it['ki_richtig'], $it['take']);
            return $it;
        }, $items);
        return "Kontext:\n" . json_encode(array_diff_key($ctx, ['wichtige_punkte' => 1, 'strategien' => 1]), JSON_UNESCAPED_UNICODE)
            . "\nZu prüfende Punkte:\n" . json_encode($slim, JSON_UNESCAPED_UNICODE);
    }

    // ------------------------------------------------------------------ Speichern / Verwerfen / Melden
    /**
     * Nach deiner Prüfung speichern. $items: [['ref' => …, 'take' => bool, 'frage' => …, 'loesung' => …, 'erklaerung' => …, 'formel_ok' => bool]]
     */
    public static function save(int $id, array $items): array
    {
        $j = self::row($id);
        if ($j['trial']) throw new InvalidArgumentException('Probemodus: hier wird nichts gespeichert. Bewerte die Punkte stattdessen mit richtig/falsch.');
        if ($j['status'] !== 'pruefen') throw new InvalidArgumentException('Dieser Auftrag ist schon abgeschlossen.');
        $res = json_decode((string)$j['result_json'], true) ?: [];
        $byRef = [];
        foreach ($res['items'] ?? [] as $it) $byRef[$it['ref']] = $it;
        $chapter = '';
        if ($j['unit_id']) { $u = TmsStoff::get((int)$j['unit_id']); $chapter = (string)($u['chapter'] ?? ''); }
        $saved = ['fragen' => 0, 'karten' => 0, 'fehler' => 0, 'uebungen' => 0];
        $map = [];
        $s = fn($v, $n) => trim(mb_substr(strip_tags((string)$v), 0, $n));
        Db::begin();
        try {
            foreach ($items as $in) {
                $ref = (string)($in['ref'] ?? '');
                if (empty($in['take']) || !isset($byRef[$ref])) continue;
                $it = $byRef[$ref];
                $hasFormula = ($it['formel'] ?? '') !== '' || ($it['ausdruck'] ?? '') !== '';
                if ($hasFormula && empty($in['formel_ok'])) throw new InvalidArgumentException('Bitte bei „' . mb_substr($it['frage'] ?? $it['text'] ?? $ref, 0, 50) . '“ die Formel bestätigen oder den Punkt abwählen.');
                if ($it['kind'] === 'frage') {
                    $frage = $s($in['frage'] ?? $it['frage'], 1000);
                    $loes = $s($in['loesung'] ?? $it['loesung'], 1000);
                    if ($frage === '' || $loes === '') continue;
                    $erk = $s($in['erklaerung'] ?? $it['erklaerung'], 2000) . ($it['formel'] ? "\nFormel: " . $it['formel'] : '');
                    Db::run('INSERT INTO d3_tms_questions (unit_id, book, chapter, typ, frage, optionen_json, loesung, erklaerung, norm, due, origin) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                        [$j['unit_id'], $j['book'], $chapter, $it['typ'], $frage, $it['optionen'] ? json_encode($it['optionen'], JSON_UNESCAPED_UNICODE) : null, $loes, trim($erk), TmsCards::norm($frage), today(), 'foto']);
                    $map[$ref] = ['q', (int)Db::pdo()->lastInsertId()];
                    $saved['fragen']++;
                } elseif ($it['kind'] === 'gleichung') {
                    $front = 'Reaktionsgleichung: ' . ($it['beschreibung'] !== '' ? $it['beschreibung'] : 'ergänzen');
                    Db::run('INSERT INTO d3_tms_cards (unit_id, book, chapter, art, vorne, hinten, norm, due, origin) VALUES (?,?,?,?,?,?,?,?,?)',
                        [$j['unit_id'], $j['book'], $chapter, 'regel', $front, $it['text'], TmsCards::norm($front . $it['text']), today(), 'foto']);
                    $map[$ref] = ['c', (int)Db::pdo()->lastInsertId()];
                    $saved['karten']++;
                } elseif ($it['kind'] === 'aufgabe' && $it['richtig'] === false) {
                    $cause = isset(Tms::CAUSES[$in['ursache'] ?? '']) ? $in['ursache'] : $it['ursache'];
                    Db::run('INSERT INTO d3_tms_mistakes (source, run_id, task_code, subtest, topic, cause, note) VALUES (?,?,?,?,?,?,?)',
                        ['foto', $id, mb_substr((Tms::SUBTESTS[$j['subtest']][1] ?? $j['subtest']) . ' Nr. ' . $it['nr'], 0, 20), $j['subtest'], mb_substr($j['label'], 0, 120), $cause, $s($in['erklaerung'] ?? $it['erklaerung'], 300)]);
                    $saved['fehler']++;
                    $u = $it['uebung'];
                    $uf = $s($in['uebung_frage'] ?? $u['frage'], 1000);
                    $ul = $s($in['uebung_loesung'] ?? $u['loesung'], 1000);
                    if ($uf !== '' && $ul !== '' && empty($in['ohne_uebung'])) {
                        Db::run('INSERT INTO d3_tms_questions (unit_id, book, chapter, typ, frage, optionen_json, loesung, erklaerung, norm, due, origin) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                            [$j['unit_id'], $j['subtest'], '', 'frei', $uf, null, $ul, $s($u['erklaerung'], 2000), TmsCards::norm($uf), today(), 'foto']);
                        $map[$ref] = ['q', (int)Db::pdo()->lastInsertId()];
                        $saved['uebungen']++;
                    }
                }
            }
            $res['saved'] = $map;
            Db::run("UPDATE d3_photo_jobs SET status = 'gespeichert', result_json = ?, done_at = NOW() WHERE id = ?", [json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        self::deleteImages($id);
        return ['saved' => $saved, 'job' => self::get($id)];
    }

    public static function discard(int $id): array
    {
        $j = self::row($id);
        if (in_array($j['status'], ['pruefen', 'wartet', 'fehler', 'neu'], true)) Db::run("UPDATE d3_photo_jobs SET status = 'verworfen', done_at = NOW() WHERE id = ?", [$id]);
        self::deleteImages($id);
        return self::get($id);
    }

    /** Rückmeldung je Punkt (Probemodus: Bewertung; sonst: Fehler melden – gespeicherte Frage wird gesperrt) */
    public static function feedback(int $id, string $ref, string $verdict, string $note = ''): array
    {
        $j = self::row($id);
        if (!in_array($verdict, ['richtig', 'falsch'], true)) throw new InvalidArgumentException('Bitte richtig oder falsch wählen.');
        $res = json_decode((string)$j['result_json'], true) ?: [];
        $it = null;
        foreach ($res['items'] ?? [] as $x) if ($x['ref'] === $ref) $it = $x;
        if (!$it) throw new InvalidArgumentException('Punkt nicht gefunden');
        $ruleOk = null;
        foreach ($it['rules'] ?? [] as $r) if ($r['ok'] !== null) $ruleOk = ($ruleOk ?? true) && $r['ok'];
        Db::run('INSERT INTO d3_photo_feedback (job_id, ref, verdict, conf, check2, rule_ok, note) VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE verdict = VALUES(verdict), note = VALUES(note), created_at = NOW()',
            [$id, $ref, $verdict, (int)$it['conf'], (string)($it['check']['verdict'] ?? ''), $ruleOk === null ? null : ($ruleOk ? 1 : 0), mb_substr($note, 0, 300)]);
        if ($verdict === 'falsch' && isset($res['saved'][$ref])) {
            [$t, $qid] = $res['saved'][$ref];
            Db::run('UPDATE ' . ($t === 'q' ? 'd3_tms_questions' : 'd3_tms_cards') . ' SET flagged = 1 WHERE id = ?', [$qid]);
        }
        return ['ok' => true, 'flagged' => $verdict === 'falsch' && isset($res['saved'][$ref])];
    }

    /** Probemodus beenden: Fotos weg, Auftrag abgeschlossen */
    public static function finishTrial(int $id): array
    {
        $j = self::row($id);
        if (!$j['trial']) throw new InvalidArgumentException('Kein Probemodus');
        Db::run("UPDATE d3_photo_jobs SET status = 'verworfen', done_at = NOW() WHERE id = ?", [$id]);
        self::deleteImages($id);
        return self::report();
    }

    // ------------------------------------------------------------------ Genauigkeit
    public static function report(): array
    {
        $rows = self::available() ? Db::all('SELECT f.*, j.mode, j.trial FROM d3_photo_feedback f JOIN d3_photo_jobs j ON j.id = f.job_id') : [];
        $acc = function (array $rs): ?array {
            if (!$rs) return null;
            $ok = count(array_filter($rs, fn($r) => $r['verdict'] === 'richtig'));
            return ['n' => count($rs), 'right' => $ok, 'pct' => (int)round($ok / count($rs) * 100)];
        };
        $buckets = ['hoch (ab 70)' => fn($r) => $r['conf'] >= 70, 'mittel (40–69)' => fn($r) => $r['conf'] >= 40 && $r['conf'] < 70, 'niedrig (unter 40)' => fn($r) => $r['conf'] < 40];
        $out = ['total' => $acc($rows), 'by_conf' => [], 'by_check' => [], 'by_rule' => [], 'by_mode' => []];
        foreach ($buckets as $k => $f) $out['by_conf'][$k] = $acc(array_values(array_filter($rows, $f)));
        foreach (['ok' => 'Zweite Prüfung: ok', 'unsicher' => 'Zweite Prüfung: unsicher', 'falsch' => 'Zweite Prüfung: falsch', '' => 'Ohne zweite Prüfung'] as $k => $l)
            $out['by_check'][$l] = $acc(array_values(array_filter($rows, fn($r) => $r['check2'] === $k)));
        $out['by_rule'] = ['Regeln bestanden' => $acc(array_values(array_filter($rows, fn($r) => $r['rule_ok'] === 1 || $r['rule_ok'] === '1'))),
            'Regel verletzt' => $acc(array_values(array_filter($rows, fn($r) => $r['rule_ok'] === 0 || $r['rule_ok'] === '0'))),
            'Nicht prüfbar' => $acc(array_values(array_filter($rows, fn($r) => $r['rule_ok'] === null)))];
        $out['by_mode'] = ['Nat (Lernfragen)' => $acc(array_values(array_filter($rows, fn($r) => $r['mode'] === 'nat'))),
            'Simulationen (Fehler)' => $acc(array_values(array_filter($rows, fn($r) => $r['mode'] === 'strategie')))];
        $out['eval'] = Settings::get('photo_eval_last', null);
        $out['hint'] = !$rows ? 'Noch keine Bewertungen. Nutze den Probemodus mit ein paar Fotos und markiere jeden Punkt als richtig oder falsch.'
            : ($out['total']['n'] < 30 ? 'Erst ' . $out['total']['n'] . ' Bewertungen – unter etwa 30 ist die Quote noch sehr ungenau.' : null);
        return $out;
    }

    // ------------------------------------------------------------------ Anzeige, Aufräumen
    private static function row(int $id): array
    {
        $j = Db::one('SELECT * FROM d3_photo_jobs WHERE id = ?', [$id]);
        if (!$j) throw new InvalidArgumentException('Foto-Auftrag nicht gefunden');
        return $j;
    }

    public static function get(int $id): array
    {
        $j = self::row($id);
        $imgs = (array)json_decode((string)$j['images_json'], true);
        $fb = [];
        foreach (Db::all('SELECT ref, verdict FROM d3_photo_feedback WHERE job_id = ?', [$id]) as $f) $fb[$f['ref']] = $f['verdict'];
        return ['id' => (int)$j['id'], 'session_id' => $j['session_id'] ? (int)$j['session_id'] : null, 'mode' => $j['mode'], 'subtest' => $j['subtest'], 'book' => $j['book'],
            'label' => $j['label'], 'trial' => (bool)$j['trial'], 'status' => $j['status'], 'note' => $j['note'], 'created_at' => $j['created_at'],
            'images' => $j['images_deleted_at'] ? [] : array_map(fn($i, $n) => ['n' => $n, 'quality' => $i['quality'] ?? null], $imgs, array_keys($imgs)),
            'images_deleted' => (bool)$j['images_deleted_at'], 'result' => json_decode((string)$j['result_json'], true), 'feedback' => $fb,
            'models' => array_values(array_filter([$j['model1'], $j['model2']])), 'causes' => Tms::CAUSES, 'preselect' => self::PRESELECT];
    }

    public static function list(int $limit = 30): array
    {
        if (!self::available()) return [];
        return array_map(fn($j) => ['id' => (int)$j['id'], 'label' => $j['label'], 'mode' => $j['mode'], 'trial' => (bool)$j['trial'], 'status' => $j['status'],
            'note' => $j['note'], 'created_at' => $j['created_at']], Db::all('SELECT id, label, mode, trial, status, note, created_at FROM d3_photo_jobs ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))));
    }

    /** Bild für die Prüfansicht (nur angemeldet, nicht zwischengespeichert) */
    public static function imagePath(int $id, int $n): ?string
    {
        $j = self::row($id);
        if ($j['images_deleted_at']) return null;
        $imgs = (array)json_decode((string)$j['images_json'], true);
        if (!isset($imgs[$n])) return null;
        $f = self::dir() . '/' . basename((string)$imgs[$n]['file']);
        return is_file($f) ? $f : null;
    }

    private static function deleteImages(int $id, ?array $list = null): void
    {
        $list ??= (array)json_decode((string)Db::value('SELECT images_json FROM d3_photo_jobs WHERE id = ?', [$id]), true);
        foreach ($list as $im) {
            $f = self::dir() . '/' . basename((string)($im['file'] ?? ''));
            if (is_file($f)) @unlink($f);
        }
        Db::run('UPDATE d3_photo_jobs SET images_deleted_at = COALESCE(images_deleted_at, NOW()) WHERE id = ?', [$id]);
    }

    /** Cron: wartende Aufträge auswerten, alte Fotos löschen, verwaiste Dateien entfernen */
    public static function cron(): array
    {
        if (!self::available()) return [];
        $done = 0;
        foreach (Db::all("SELECT id FROM d3_photo_jobs WHERE status = 'wartet' ORDER BY id LIMIT 3") as $r) {
            if (!self::budgetOk()) break;
            $j = self::analyse((int)$r['id']);
            if ($j['status'] === 'pruefen') {
                $done++;
                Notify::add('lernen', 'Foto ausgewertet', 'Die Auswertung von „' . $j['label'] . '“ ist fertig – bitte prüfen und speichern.', '#/lernen/foto/' . $j['id']);
            }
        }
        $old = 0;
        foreach (Db::all("SELECT id FROM d3_photo_jobs WHERE images_deleted_at IS NULL AND ((status = 'wartet' AND created_at < NOW() - INTERVAL " . self::WAIT_HOURS . " HOUR)
            OR (status <> 'wartet' AND created_at < NOW() - INTERVAL " . self::KEEP_HOURS . ' HOUR))') as $r) {
            Db::run("UPDATE d3_photo_jobs SET status = IF(status = 'wartet', 'abgelaufen', status) WHERE id = ?", [(int)$r['id']]);
            self::deleteImages((int)$r['id']);
            $old++;
        }
        // Dateien ohne Auftrag (z. B. nach Abbruch) nach 24 h löschen
        foreach (glob(self::dir() . '/j*.jpg') ?: [] as $f) if (filemtime($f) < time() - self::KEEP_HOURS * 3600 - 3600) { @unlink($f); $old++; }
        return ['analysed' => $done, 'deleted' => $old];
    }
}
