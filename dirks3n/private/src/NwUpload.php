<?php
declare(strict_types=1);

/**
 * Update 11 (e): Fotos der Buchseiten je Unterkapitel hochladen und Seitenzahlen prüfen.
 *
 * Ablauf: Upload anlegen (Unterkapitel, erwartete Seiten) → Fotos einzeln hochladen (im Browser verkleinert,
 *        doppelte Fotos per Prüfsumme übersprungen, Abbruch jederzeit fortsetzbar) → Qualitätsprüfung
 *        → Warteschlange: Gemini (Flash-Lite) liest NUR die Seitenzahl der Hauptseite → Seitenprüfung
 *        (fehlend, doppelt, Reihenfolge, fremde Seite, unlesbar) → du bestätigst → bereit für die Analyse.
 * Fotos liegen außerhalb des Webverzeichnisses (private/uploads/nw) und gehen nur an Gemini.
 */
final class NwUpload
{
    public const MAX_BYTES = 4_000_000;
    /** Fotos pro Gemini-Anfrage beim Seitenzahl-Lesen (spart Tageskontingent) */
    public const READ_BATCH = 4;
    /** Ab dieser Sicherheit gilt eine gelesene Seitenzahl */
    public const MIN_CONF = 60;
    public const MAX_ATTEMPTS = 6;
    /** Nicht abgeschlossene Uploads: Fotos nach so vielen Tagen löschen */
    public const STALE_DAYS = 7;

    public static function available(): bool
    {
        return class_exists('NwPlan') && NwPlan::available();
    }

    public static function dir(?int $upload = null): string
    {
        $d = D3_PRIVATE . '/uploads/nw';
        if (!is_dir($d)) @mkdir($d, 0700, true);
        if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
        if ($upload === null) return $d;
        $u = $d . '/' . $upload;
        if (!is_dir($u)) @mkdir($u, 0700, true);
        return $u;
    }

    // ------------------------------------------------------------------ Anlegen / Fortsetzen

    /**
     * Upload für ein Unterkapitel (oder einen Teil davon) anlegen – oder den offenen fortsetzen.
     * $from/$to: erwartete Seiten (Standard: ganzes Unterkapitel).
     */
    public static function start(int $unitId, ?int $from = null, ?int $to = null): array
    {
        $u = NwPlan::unit($unitId);
        if (!$u) throw new InvalidArgumentException('Unterkapitel nicht gefunden.');
        $from = $from !== null ? max($u['page_from'], $from) : $u['page_from'];
        $to = $to !== null ? min($u['page_to'], $to) : $u['page_to'];
        if ($to < $from) throw new InvalidArgumentException('Ungültiger Seitenbereich.');
        $open = Db::one("SELECT id FROM d3_nw_uploads WHERE status IN ('offen','lesen','pruefen','bereit','analyse','fertig') AND units_json = ? AND expected_from = ? AND expected_to = ? ORDER BY id DESC LIMIT 1",
            [json_encode([$unitId]), $from, $to]);
        if ($open) return self::get((int)$open['id']);   // laufender oder fertiger Upload derselben Seiten wird wieder angezeigt, kein neuer
        Db::run('INSERT INTO d3_nw_uploads (day, units_json, expected_from, expected_to) VALUES (?,?,?,?)', [today(), json_encode([$unitId]), $from, $to]);
        return self::get((int)Db::pdo()->lastInsertId());
    }

    private static function row(int $id): array
    {
        $r = Db::one('SELECT * FROM d3_nw_uploads WHERE id = ?', [$id]);
        if (!$r) throw new InvalidArgumentException('Upload nicht gefunden.');
        return $r;
    }

    public static function pages(int $id): array
    {
        return array_map(fn($p) => [
            'id' => (int)$p['id'], 'seq' => (int)$p['seq'], 'sha1' => $p['sha1'], 'bytes' => (int)$p['bytes'], 'status' => $p['status'],
            'page' => $p['page_detected'] !== null ? (int)$p['page_detected'] : null, 'conf' => $p['page_conf'] !== null ? (int)$p['page_conf'] : null,
            'manual' => (bool)$p['page_manual'], 'quality' => $p['quality_json'] ? json_decode((string)$p['quality_json'], true) : null,
            'error' => $p['error'], 'attempts' => (int)$p['attempts'], 'has_file' => $p['file'] !== '',
        ], Db::all('SELECT * FROM d3_nw_pages WHERE upload_id = ? ORDER BY seq, id', [$id]));
    }

    public static function get(int $id): array
    {
        $r = self::row($id);
        $units = (array)json_decode((string)$r['units_json'], true);
        $u = $units ? NwPlan::unit((int)$units[0]) : null;
        $pages = self::pages($id);
        $queued = count(array_filter($pages, fn($p) => $p['status'] === 'neu'));
        $limit = NwPlan::uploadLimit()['limit'];
        return ['id' => (int)$r['id'], 'status' => $r['status'], 'day' => $r['day'], 'unit' => $u ? ['id' => $u['id'], 'title' => $u['title'], 'subject' => $u['subject'], 'chapter' => $u['chapter_nr'] . ' ' . $u['chapter_title']] : null,
            'expected_from' => (int)$r['expected_from'], 'expected_to' => (int)$r['expected_to'], 'expected' => (int)$r['expected_to'] - (int)$r['expected_from'] + 1,
            'limit' => max($limit, (int)$r['expected_to'] - (int)$r['expected_from'] + 1 + 3), 'pages' => $pages, 'queued' => $queued,
            'check' => $r['check_json'] ? json_decode((string)$r['check_json'], true) : null, 'confirmed' => (bool)$r['confirmed'], 'note' => $r['note'],
            'gemini' => self::geminiState(), 'created_at' => $r['created_at']];
    }

    public static function geminiState(): array
    {
        $st = NwPlan::settings();
        $g = class_exists('Gemini');
        return ['consent' => (bool)$st['free_tier_ok'], 'configured' => $g && Gemini::configured(), 'available' => $g && Gemini::available(),
            'reason' => $g ? (Gemini::unavailableReason() ?: (($b = Gemini::purposeBlockedUntil('nw_read')) ? 'Limit für das Seitenlesen erreicht – weiter ab ' . date('j.n. H:i', strtotime($b)) . ' Uhr' : '')) : 'Gemini fehlt', 'requests_today' => $g ? Gemini::requestsToday() : 0, 'daily_limit' => $g ? Gemini::dailyLimit() : 0];
    }

    public static function list(int $limit = 20): array
    {
        return array_map(fn($r) => self::get((int)$r['id']), Db::all('SELECT id FROM d3_nw_uploads ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))));
    }

    // ------------------------------------------------------------------ Ein Foto hochladen

    /**
     * Ein Foto (im Browser verkleinert). $srcSha1 = Prüfsumme der Originaldatei → dasselbe Foto wird nicht zweimal gespeichert
     * (so lässt sich ein abgebrochener Upload einfach fortsetzen).
     */
    public static function addPage(int $id, string $mime, string $b64, string $srcSha1 = ''): array
    {
        $r = self::row($id);
        if (!in_array($r['status'], ['offen', 'lesen', 'pruefen'], true)) throw new InvalidArgumentException('Dieser Upload ist schon abgeschlossen.');
        $srcSha1 = preg_match('/^[0-9a-f]{40}$/', $srcSha1) ? $srcSha1 : '';
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw new InvalidArgumentException('Bitte Fotos als JPG oder PNG.');
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) < 1000) throw new InvalidArgumentException('Foto ist beschädigt.');
        if (strlen($raw) > self::MAX_BYTES) throw new InvalidArgumentException('Foto ist zu groß (höchstens 4 MB).');
        $sha = $srcSha1 ?: sha1($raw);
        $dup = Db::one('SELECT id, seq FROM d3_nw_pages WHERE upload_id = ? AND sha1 = ?', [$id, $sha]);
        if ($dup) return ['duplicate' => true, 'page_id' => (int)$dup['id'], 'seq' => (int)$dup['seq'], 'upload' => self::get($id)];
        $count = (int)Db::value('SELECT COUNT(*) FROM d3_nw_pages WHERE upload_id = ?', [$id]);
        $limit = self::get($id)['limit'];
        if ($count >= $limit) throw new InvalidArgumentException("Höchstens $limit Fotos pro Unterkapitel (änderbar in Lernphase → Einstellungen).");
        $info = @getimagesizefromstring($raw);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new InvalidArgumentException('Das ist kein gültiges Bild.');
        $q = ['problems' => [], 'note' => 'Qualität nicht prüfbar (GD fehlt)'];
        $name = bin2hex(random_bytes(8)) . '.jpg';
        $path = self::dir($id) . '/' . $name;
        if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($raw))) {
            $im = self::upright($im, $raw);
            $w = imagesx($im); $h = imagesy($im);
            if (max($w, $h) > 2000) { $f = 2000 / max($w, $h); $im2 = imagescale($im, (int)round($w * $f), (int)round($h * $f), IMG_BICUBIC); imagedestroy($im); $im = $im2; }
            $q = PhotoCheck::quality($im);
            imagejpeg($im, $path, 85);   // neu kodiert: keine Ortsdaten/Metadaten
            imagedestroy($im);
        } else {
            file_put_contents($path, $raw);
        }
        @chmod($path, 0600);
        $seq = (int)Db::value('SELECT COALESCE(MAX(seq), 0) + 1 FROM d3_nw_pages WHERE upload_id = ?', [$id]);
        // Zu schlechte Fotos gar nicht erst an Gemini schicken
        $bad = array_values(array_intersect($q['problems'] ?? [], ['unscharf', 'zu dunkel', 'überbelichtet']));
        Db::run('INSERT INTO d3_nw_pages (upload_id, seq, file, sha1, bytes, quality_json, status, error) VALUES (?,?,?,?,?,?,?,?)',
            [$id, $seq, $name, $sha, filesize($path) ?: strlen($raw), json_encode($q, JSON_UNESCAPED_UNICODE), $bad ? 'neu_foto' : 'neu', $bad ? 'Bitte neu fotografieren: ' . implode(', ', $bad) : '']);
        $pid = (int)Db::pdo()->lastInsertId();
        Db::run("UPDATE d3_nw_uploads SET status = 'offen' WHERE id = ? AND status <> 'offen'", [$id]);
        return ['duplicate' => false, 'page_id' => $pid, 'seq' => $seq, 'quality' => $q, 'upload' => self::get($id)];
    }

    public static function deletePage(int $pageId): array
    {
        $p = Db::one('SELECT * FROM d3_nw_pages WHERE id = ?', [$pageId]);
        if (!$p) throw new InvalidArgumentException('Foto nicht gefunden.');
        self::unlinkFile((int)$p['upload_id'], (string)$p['file']);
        Db::run('DELETE FROM d3_nw_pages WHERE id = ?', [$pageId]);
        return self::recheck((int)$p['upload_id']);
    }

    /** Seitenzahl von Hand eintragen (wenn Gemini sie nicht lesen konnte) */
    public static function setPage(int $pageId, ?int $page): array
    {
        $p = Db::one('SELECT * FROM d3_nw_pages WHERE id = ?', [$pageId]);
        if (!$p) throw new InvalidArgumentException('Foto nicht gefunden.');
        if ($page !== null && ($page < 1 || $page > 2000)) throw new InvalidArgumentException('Seitenzahl 1–2000.');
        Db::run("UPDATE d3_nw_pages SET page_detected = ?, page_conf = 100, page_manual = 1, status = IF(status IN ('neu','neu_foto'), 'ok', status), error = '' WHERE id = ?", [$page, $pageId]);
        return self::recheck((int)$p['upload_id']);
    }

    public static function imagePath(int $pageId): ?string
    {
        $p = Db::one('SELECT upload_id, file FROM d3_nw_pages WHERE id = ?', [$pageId]);
        if (!$p || $p['file'] === '') return null;
        $f = self::dir((int)$p['upload_id']) . '/' . basename((string)$p['file']);
        return is_file($f) ? $f : null;
    }

    /** Alle Fotos eines Uploads löschen (Einstellung „Fotos nach der Analyse löschen“) */
    public static function deleteFiles(int $id): int
    {
        $n = 0;
        foreach (Db::all("SELECT file FROM d3_nw_pages WHERE upload_id = ? AND file <> ''", [$id]) as $p) { self::unlinkFile($id, (string)$p['file']); $n++; }
        Db::run("UPDATE d3_nw_pages SET file = '' WHERE upload_id = ?", [$id]);
        @rmdir(self::dir() . '/' . $id);
        return $n;
    }

    private static function unlinkFile(int $upload, string $file): void
    {
        if ($file === '') return;
        $f = self::dir($upload) . '/' . basename($file);
        if (is_file($f)) @unlink($f);
    }

    // ------------------------------------------------------------------ Fertig → Warteschlange

    /** Alle Fotos hochgeladen: in die Warteschlange; wenn möglich gleich die ersten Seitenzahlen lesen */
    public static function finish(int $id, float $budgetSec = 25.0): array
    {
        $r = self::row($id);
        if (!(int)Db::value('SELECT COUNT(*) FROM d3_nw_pages WHERE upload_id = ?', [$id])) throw new InvalidArgumentException('Noch kein Foto hochgeladen.');
        if ($r['status'] === 'offen') Db::run("UPDATE d3_nw_uploads SET status = 'lesen' WHERE id = ?", [$id]);
        self::process($budgetSec, $id);
        return self::recheck($id);
    }

    /**
     * Warteschlange abarbeiten (auch im Cron). Liest Seitenzahlen in Paketen. Backoff bei Fehlern,
     * bei erreichtem Gemini-Limit wird einfach später (spätestens am nächsten Tag) weitergemacht.
     */
    public static function process(float $budgetSec = 40.0, ?int $onlyUpload = null): array
    {
        $started = microtime(true);
        $read = 0; $failed = 0; $note = '';
        if (!NwPlan::settings()['free_tier_ok']) return ['read' => 0, 'failed' => 0, 'note' => 'Zustimmung zum kostenlosen Gemini-Tarif fehlt (Lernphase → Einstellungen).'];
        while (microtime(true) - $started < $budgetSec - 8) {
            if (!class_exists('Gemini') || !Gemini::available()) { $note = class_exists('Gemini') ? Gemini::unavailableReason() : 'Gemini fehlt'; break; }
            if ($until = Gemini::purposeBlockedUntil('nw_read')) { $note = 'Gemini-Limit für das Seitenlesen erreicht – weiter ab ' . date('j.n. H:i', strtotime($until)) . ' Uhr'; break; }
            $sql = "SELECT p.* FROM d3_nw_pages p JOIN d3_nw_uploads u ON u.id = p.upload_id WHERE p.status = 'neu' AND p.file <> '' AND u.status IN ('lesen','pruefen')
                AND (p.next_try IS NULL OR p.next_try <= NOW())" . ($onlyUpload ? ' AND p.upload_id = ' . (int)$onlyUpload : '') . ' ORDER BY p.upload_id, p.seq LIMIT ' . self::READ_BATCH;
            $batch = Db::all($sql);
            if (!$batch) break;
            $res = self::readPageNumbers($batch);
            if ($res['ok']) {
                foreach ($batch as $i => $p) {
                    $x = $res['pages'][$i] ?? null;
                    if (!$x) { self::fail($p, 'keine Antwort für dieses Foto'); $failed++; continue; }
                    $page = isset($x['seite']) && is_numeric($x['seite']) ? (int)$x['seite'] : null;
                    $conf = max(0, min(100, (int)($x['sicherheit'] ?? 0)));
                    $readable = !empty($x['lesbar']) && $page !== null && $conf >= self::MIN_CONF;
                    $isBook = !isset($x['buchseite']) || !empty($x['buchseite']);
                    Db::run('UPDATE d3_nw_pages SET page_detected = ?, page_conf = ?, status = ?, error = ?, next_try = NULL WHERE id = ?',
                        [$page, $conf, $readable && $isBook ? 'ok' : 'neu_foto', $readable && $isBook ? '' : ($isBook ? 'Seitenzahl nicht sicher lesbar – neu fotografieren oder Seitenzahl eintragen.' : 'Sieht nicht wie eine Buchseite aus.'), $p['id']]);
                    $read++;
                }
            } else {
                // Limit erreicht: nicht als Fehlversuch zählen, später (spätestens morgen) weiter
                if (!Gemini::available()) { $note = Gemini::unavailableReason(); break; }
                if (($res['status'] ?? 0) === 429 || Gemini::purposeBlockedUntil('nw_read')) { $note = 'Gemini-Limit für das Seitenlesen erreicht – es geht automatisch weiter.'; break; }
                foreach ($batch as $p) { self::fail($p, (string)$res['error']); $failed++; }
            }
            foreach (array_unique(array_column($batch, 'upload_id')) as $u) self::recheck((int)$u);
        }
        return ['read' => $read, 'failed' => $failed, 'note' => $note];
    }

    /** Fehlversuch mit Backoff: 5, 10, 20, 40, 80 min …, nach MAX_ATTEMPTS: neu fotografieren oder Seite eintragen */
    private static function fail(array $p, string $err): void
    {
        $a = (int)$p['attempts'] + 1;
        $wait = min(6 * 3600, 300 * 2 ** ($a - 1));
        $final = $a >= self::MAX_ATTEMPTS;
        Db::run('UPDATE d3_nw_pages SET attempts = ?, next_try = ?, error = ?, status = ? WHERE id = ?',
            [$a, date('Y-m-d H:i:s', time() + $wait), mb_substr($err, 0, 290), $final ? 'neu_foto' : 'neu', $p['id']]);
    }

    /** Gemini (leichtes Modell) liest nur die gedruckte Seitenzahl der Hauptseite je Foto */
    private static function readPageNumbers(array $batch): array
    {
        $parts = [];
        foreach ($batch as $i => $p) {
            $f = self::dir((int)$p['upload_id']) . '/' . basename((string)$p['file']);
            if (!is_file($f)) return ['ok' => false, 'error' => 'Foto-Datei fehlt'];
            $parts[] = ['type' => 'text', 'text' => 'Foto ' . ($i + 1) . ':'];
            $parts[] = ['type' => 'image', 'mime' => 'image/jpeg', 'data' => base64_encode(self::small($f))];
        }
        $parts[] = ['type' => 'text', 'text' => 'Gib für jedes Foto in derselben Reihenfolge die gedruckte Seitenzahl der Hauptseite zurück.'];
        $system = "Du liest Fotos von Lehrbuchseiten. Pro Foto gibt es eine Hauptseite (die Seite, die den größten Teil des Fotos füllt). "
            . "Lies NUR deren gedruckte Seitenzahl (meist oben oder unten am Rand). Rate nicht: wenn die Zahl nicht klar erkennbar ist, setze lesbar=false und seite=null. "
            . "Ignoriere angeschnittene Nachbarseiten. buchseite=false, wenn das Foto keine gedruckte Buchseite zeigt. Keine Emojis.";
        $schema = ['type' => 'object', 'properties' => ['fotos' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'foto' => ['type' => 'integer'], 'seite' => ['type' => ['integer', 'null']], 'lesbar' => ['type' => 'boolean'], 'sicherheit' => ['type' => 'integer'],
            'buchseite' => ['type' => 'boolean'], 'nachbarseite_sichtbar' => ['type' => 'boolean']], 'required' => ['foto', 'seite', 'lesbar', 'sicherheit', 'buchseite']]]], 'required' => ['fotos']];
        $r = Gemini::structured('nw_read', $system, $parts, $schema, 600);
        if (!$r['ok']) return ['ok' => false, 'error' => $r['error'] ?? 'Gemini-Fehler', 'status' => (int)($r['status'] ?? 0)];
        $out = [];
        foreach ((array)($r['data']['fotos'] ?? []) as $k => $x) {
            $n = isset($x['foto']) ? (int)$x['foto'] - 1 : $k;
            if ($n >= 0 && $n < count($batch) && !isset($out[$n])) $out[$n] = $x;
        }
        return ['ok' => true, 'pages' => $out];
    }

    /**
     * Handyfotos sind oft "quer gespeichert" und tragen nur einen Drehhinweis (EXIF Orientation).
     * Beim Neukodieren geht der Hinweis verloren – deshalb hier vorher richtig drehen.
     */
    public static function upright($im, string $raw)
    {
        if (!function_exists('exif_read_data') || strncmp($raw, "\xFF\xD8", 2) !== 0) return $im;
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($raw));
        $o = (int)($exif['Orientation'] ?? 1);
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle === 0) return $im;
        $r = imagerotate($im, $angle, 0);
        if ($r === false) return $im;
        imagedestroy($im);
        return $r;
    }

    /** Für das Seitenzahl-Lesen reicht eine kleine Kopie (spart Tokens) */
    private static function small(string $file): string
    {
        if (!function_exists('imagecreatefromjpeg') || !($im = @imagecreatefromjpeg($file))) return (string)file_get_contents($file);
        $im = self::upright($im, (string)@file_get_contents($file));
        $w = imagesx($im); $h = imagesy($im);
        if (max($w, $h) > 1200) { $f = 1200 / max($w, $h); $im2 = imagescale($im, (int)round($w * $f), (int)round($h * $f), IMG_BICUBIC); imagedestroy($im); $im = $im2; }
        ob_start(); imagejpeg($im, null, 80); imagedestroy($im);
        return (string)ob_get_clean();
    }

    // ------------------------------------------------------------------ Seitenprüfung

    /**
     * Reine Prüfung (ohne Datenbank): fehlende, doppelte, fremde, unlesbare Seiten und Reihenfolge.
     * $pages: [['seq'=>…, 'page'=>int|null, 'status'=>…, 'sha1'=>…], …]
     */
    public static function check(int $from, int $to, array $pages): array
    {
        $seen = []; $dupes = []; $foreign = []; $unread = []; $pending = []; $seqPages = []; $sha = [];
        usort($pages, fn($a, $b) => $a['seq'] <=> $b['seq']);
        foreach ($pages as $p) {
            if (isset($sha[$p['sha1'] ?? '']) && ($p['sha1'] ?? '') !== '') { $dupes[] = ['seq' => $p['seq'], 'page' => $p['page'], 'same_as' => $sha[$p['sha1']]]; continue; }
            if (($p['sha1'] ?? '') !== '') $sha[$p['sha1']] = $p['seq'];
            if ($p['status'] === 'neu') { $pending[] = $p['seq']; continue; }
            if ($p['page'] === null || $p['status'] === 'neu_foto') { $unread[] = $p['seq']; continue; }
            if ($p['page'] < $from || $p['page'] > $to) { $foreign[] = ['seq' => $p['seq'], 'page' => $p['page']]; continue; }
            if (isset($seen[$p['page']])) { $dupes[] = ['seq' => $p['seq'], 'page' => $p['page'], 'same_as' => $seen[$p['page']]]; continue; }
            $seen[$p['page']] = $p['seq'];
            $seqPages[] = $p['page'];
        }
        $missing = [];
        for ($i = $from; $i <= $to; $i++) if (!isset($seen[$i])) $missing[] = $i;
        $sorted = $seqPages; sort($sorted);
        $complete = !$missing && !$unread && !$pending;
        return ['missing' => $missing, 'duplicates' => $dupes, 'foreign' => $foreign, 'unreadable' => $unread, 'pending' => $pending,
            'order_ok' => $sorted === $seqPages, 'found' => count($seen), 'expected' => $to - $from + 1, 'complete' => $complete,
            'ranges' => self::ranges($missing)];
    }

    /** [12,13,14,17] → "12–14, 17" */
    public static function ranges(array $nums): string
    {
        $out = []; $start = $prev = null;
        foreach ($nums as $n) {
            if ($prev !== null && $n === $prev + 1) { $prev = $n; continue; }
            if ($start !== null) $out[] = $start === $prev ? (string)$start : "{$start}–{$prev}";
            $start = $prev = $n;
        }
        if ($start !== null) $out[] = $start === $prev ? (string)$start : "{$start}–{$prev}";
        return implode(', ', $out);
    }

    /** Prüfung neu berechnen und speichern; markiert doppelte/fremde Fotos */
    public static function recheck(int $id): array
    {
        $r = self::row($id);
        $pages = self::pages($id);
        $c = self::check((int)$r['expected_from'], (int)$r['expected_to'], $pages);
        foreach ($pages as $p) {
            $isDup = in_array($p['seq'], array_column($c['duplicates'], 'seq'), true);
            $isForeign = in_array($p['seq'], array_column($c['foreign'], 'seq'), true);
            $want = $isDup ? 'doppelt' : ($isForeign ? 'fremd' : (in_array($p['status'], ['doppelt', 'fremd'], true) ? 'ok' : $p['status']));
            if ($want !== $p['status']) Db::run('UPDATE d3_nw_pages SET status = ? WHERE id = ?', [$want, $p['id']]);
        }
        $status = $r['status'];
        if (in_array($status, ['lesen', 'pruefen'], true)) $status = $c['pending'] ? 'lesen' : ($c['complete'] && !$c['foreign'] && !$c['duplicates'] ? 'bereit' : 'pruefen');
        $prog = $c['expected'] ? (int)round(100 * $c['found'] / $c['expected']) : 0;
        Db::run('UPDATE d3_nw_uploads SET check_json = ?, status = ?, progress = ? WHERE id = ?', [json_encode($c, JSON_UNESCAPED_UNICODE), $status, min(100, $prog), $id]);
        if ($status === 'bereit' && $r['status'] !== 'bereit' && class_exists('NwAnalysis') && NwAnalysis::available()) NwAnalysis::queue($id);
        if ($status === 'bereit' && $r['status'] !== 'bereit' && class_exists('Notify') && PHP_SAPI === 'cli') {
            $u = self::get($id)['unit'];
            Notify::add('lernen', 'Seiten vollständig', 'Alle Seiten von „' . ($u['title'] ?? 'Unterkapitel') . '“ sind da.', '#/lernen/nw/upload/' . ($u['id'] ?? ''));
        }
        return self::get($id);
    }

    /** Unvollständigen Satz bewusst übernehmen (z. B. Seite ohne Inhalt) oder vollständigen bestätigen */
    public static function confirm(int $id, bool $acceptIncomplete = false): array
    {
        $g = self::recheck($id);
        if ($g['status'] === 'lesen') throw new InvalidArgumentException('Es werden noch Seitenzahlen gelesen.');
        $c = $g['check'];
        if (!$c['complete'] && !$acceptIncomplete) throw new InvalidArgumentException('Es fehlen noch Seiten: ' . ($c['ranges'] ?: 'unlesbare Fotos') . '. Nachfotografieren oder bewusst ohne sie weitermachen.');
        if ($c['foreign'] || $c['duplicates']) {
            // fremde und doppelte Fotos werden nicht analysiert
            foreach ($g['pages'] as $p) if (in_array($p['status'], ['fremd', 'doppelt'], true)) { self::unlinkFile($id, (string)Db::value('SELECT file FROM d3_nw_pages WHERE id = ?', [$p['id']])); Db::run("UPDATE d3_nw_pages SET file = '' WHERE id = ?", [$p['id']]); }
        }
        Db::run("UPDATE d3_nw_uploads SET status = 'bereit', confirmed = ? WHERE id = ?", [$acceptIncomplete && !$c['complete'] ? 1 : 0, $id]);
        if (class_exists('NwAnalysis') && NwAnalysis::available()) {
            NwAnalysis::queue($id);
            try { NwAnalysis::process(20.0, $id); } catch (Throwable $e) { app_log('NW-Analyse sofort: ' . $e->getMessage()); }
        }
        return self::get($id);
    }

    // ------------------------------------------------------------------ Cron

    public static function cron(float $budgetSec = 40.0): array
    {
        if (!self::available()) return [];
        $r = self::process($budgetSec);
        // Abgebrochene Uploads aufräumen (Fotos löschen, Eintrag bleibt)
        $old = 0;
        foreach (Db::all("SELECT id FROM d3_nw_uploads WHERE status = 'offen' AND updated_at < NOW() - INTERVAL " . self::STALE_DAYS . ' DAY') as $u) {
            foreach (Db::all("SELECT file FROM d3_nw_pages WHERE upload_id = ? AND file <> ''", [$u['id']]) as $p) { self::unlinkFile((int)$u['id'], (string)$p['file']); $old++; }
            Db::run("UPDATE d3_nw_pages SET file = '' WHERE upload_id = ?", [$u['id']]);
            Db::run("UPDATE d3_nw_uploads SET status = 'fehler', note = 'Abgebrochen – Fotos nach " . self::STALE_DAYS . " Tagen gelöscht' WHERE id = ?", [$u['id']]);
        }
        return $r + ['deleted' => $old];
    }
}
