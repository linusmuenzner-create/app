<?php
declare(strict_types=1);

/**
 * Stoffstruktur (Phase 3): Untertest → Buch → Kapitel → Abschnitt/Simulation mit Seiten.
 * Startwerte kommen aus private/data/tms_stoff.php, danach in der Prüfansicht änderbar.
 */
final class TmsStoff
{
    public const BOOKS = ['bio' => 'Biologie', 'chemie' => 'Chemie', 'physik' => 'Physik', 'mathe' => 'Mathematik'];
    /** Lesetempo (Minuten pro Seite, gründlich lernen) – Mathe/Physik mit Rechenbeispielen etwas langsamer */
    public const MIN_PER_PAGE = ['bio' => 6.0, 'chemie' => 6.5, 'physik' => 7.0, 'mathe' => 7.0];
    /** Gewicht innerhalb Nat: Bio > Chemie > Physik > Mathe */
    public const WEIGHT = ['bio' => 1.0, 'chemie' => 0.85, 'physik' => 0.7, 'mathe' => 0.55];
    /** Aufgaben je Simulation (wie im echten Test) */
    public const SIM_TASKS = ['mng' => 20, 'qfp' => 20, 'fl' => 20, 'tv' => 20, 'dt' => 20, 'aps' => 16];

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_tms_units');
    }

    public static function bookName(string $b): string
    {
        return self::BOOKS[$b] ?? Tms::SUBTESTS[$b][1] ?? $b;
    }

    /** Startwerte übernehmen – nur fehlende Einträge, nichts wird überschrieben */
    public static function seed(): int
    {
        $d = require D3_PRIVATE . '/data/tms_stoff.php';
        $rows = [];
        $sort = 0;
        foreach ($d['books'] as $book => $b) {
            $rows[] = ['hinweise', 'nw', $book, '', '', 'H', 'Hinweise lesen (Einführung)', $b['intro'][0], $b['intro'][1], 0, null, null, null, 0, $sort++];
            foreach ($b['chapters'] as $c) {
                foreach ($c[4] as $s) {
                    $rows[] = ['abschnitt', 'nw', $book, $c[0], $c[1], $s[0], $s[1], $s[2], $s[3], !empty($s[4]) ? 1 : 0, null, null, null, 0, $sort++];
                }
            }
        }
        foreach ($d['strategy'] as $st => $x) {
            $rows[] = ['einleitung', $st, $st, '', '', 'E', 'Einleitung (Strategie)', $x['intro'][0], $x['intro'][1], 0, null, $x['solutions'], null, 0, $sort++];
            if ($st === 'fl') {
                for ($n = 1; $n <= $x['count']; $n++) {
                    $rows[] = ['simulation', 'fl', 'fl', '', '', "S$n", "Simulation $n", 12 + $n, 38 + $n, 0, $n, $x['solutions'],
                        json_encode(['einpraegen' => 12 + $n, 'wiedergabe' => 38 + $n]), in_array($n, $x['reserved'], true) ? 1 : 0, $sort++];
                }
                continue;
            }
            foreach ($x['sims'] as $s) {
                $extra = isset($s[3]) ? ['texts' => $s[3], 'after' => $s[4] ?? []] : null;
                $rows[] = ['simulation', $st, $st, '', '', 'S' . $s[0], 'Simulation ' . $s[0], $s[1], $s[2], 0, $s[0], $x['solutions'],
                    $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null, in_array($s[0], $x['reserved'], true) ? 1 : 0, $sort++];
            }
        }
        $n = 0;
        foreach ($rows as $r) {
            $n += Db::run('INSERT IGNORE INTO d3_tms_units (kind, subtest, book, chapter, chapter_title, code, title, page_from, page_to, est_end, sim_no, sol_page, extra_json, reserved, sort)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', $r)->rowCount();
        }
        return $n;
    }

    public static function present(array $u): array
    {
        $u['id'] = (int)$u['id'];
        foreach (['page_from', 'page_to', 'sim_no', 'sol_page', 'pages_done_to'] as $k) $u[$k] = $u[$k] === null ? null : (int)$u[$k];
        foreach (['est_end', 'reserved', 'done', 'hard', 'sort'] as $k) $u[$k] = (int)$u[$k];
        $u['extra'] = $u['extra_json'] ? json_decode((string)$u['extra_json'], true) : null;
        unset($u['extra_json']);
        $u['pages'] = $u['page_from'] !== null && $u['page_to'] !== null ? max(1, $u['page_to'] - $u['page_from'] + 1) : 0;
        $u['book_name'] = self::bookName($u['book']);
        return $u;
    }

    /** @return array<int, array> */
    public static function all(): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all('SELECT * FROM d3_tms_units ORDER BY sort, id'));
    }

    public static function get(int $id): ?array
    {
        $u = Db::one('SELECT * FROM d3_tms_units WHERE id = ?', [$id]);
        return $u ? self::present($u) : null;
    }

    public static function byCode(string $book, string $code): ?array
    {
        $u = Db::one('SELECT * FROM d3_tms_units WHERE book = ? AND code = ?', [$book, $code]);
        return $u ? self::present($u) : null;
    }

    /** Prüfansicht: Titel, Seiten, „Ende geschätzt“, reserviert ändern */
    public static function save(array $in): array
    {
        $u = self::get((int)($in['id'] ?? 0));
        if (!$u) throw new InvalidArgumentException('Eintrag nicht gefunden');
        $title = trim(mb_substr((string)($in['title'] ?? $u['title']), 0, 160)) ?: $u['title'];
        $from = isset($in['page_from']) && $in['page_from'] !== '' ? (int)$in['page_from'] : $u['page_from'];
        $to = isset($in['page_to']) && $in['page_to'] !== '' ? (int)$in['page_to'] : $u['page_to'];
        if ($from !== null && ($from < 1 || $from > 2000)) throw new InvalidArgumentException('Seite „von“ ungültig');
        if ($to !== null && ($to < 1 || $to > 2000)) throw new InvalidArgumentException('Seite „bis“ ungültig');
        if ($from !== null && $to !== null && $to < $from) throw new InvalidArgumentException('„bis“ muss mindestens „von“ sein');
        $est = array_key_exists('est_end', $in) ? (!empty($in['est_end']) ? 1 : 0) : $u['est_end'];
        $res = array_key_exists('reserved', $in) && $u['kind'] === 'simulation' ? (!empty($in['reserved']) ? 1 : 0) : $u['reserved'];
        $chTitle = isset($in['chapter_title']) ? trim(mb_substr((string)$in['chapter_title'], 0, 120)) : $u['chapter_title'];
        $hard = array_key_exists('hard', $in) ? (!empty($in['hard']) ? 1 : 0) : $u['hard'];
        Db::run('UPDATE d3_tms_units SET title = ?, page_from = ?, page_to = ?, est_end = ?, reserved = ?, hard = ? WHERE id = ?', [$title, $from, $to, $est, $res, $hard, $u['id']]);
        if ($chTitle !== $u['chapter_title'] && $u['chapter'] !== '') {
            Db::run('UPDATE d3_tms_units SET chapter_title = ? WHERE book = ? AND chapter = ?', [$chTitle, $u['book'], $u['chapter']]);
        }
        return self::get($u['id']);
    }

    /** Fortschritt: bis Seite X gelesen (Abschnitt fertig, wenn Ende erreicht) */
    public static function markRead(int $unitId, int $toPage): void
    {
        $u = self::get($unitId);
        if (!$u || $u['page_to'] === null) return;
        $toPage = min($u['page_to'], max((int)$u['page_from'] - 1, $toPage));
        $done = $toPage >= $u['page_to'] ? 1 : 0;
        Db::run('UPDATE d3_tms_units SET pages_done_to = GREATEST(COALESCE(pages_done_to, 0), ?), done = GREATEST(done, ?), done_at = IF(? = 1 AND done_at IS NULL, NOW(), done_at) WHERE id = ?',
            [$toPage, $done, $done, $unitId]);
    }

    public static function markDone(int $unitId): void
    {
        Db::run('UPDATE d3_tms_units SET done = 1, done_at = COALESCE(done_at, NOW()), pages_done_to = page_to WHERE id = ?', [$unitId]);
    }

    /** Übersicht pro Buch: Seiten gesamt/gelesen */
    public static function progress(): array
    {
        $out = [];
        foreach (self::all() as $u) {
            if ($u['kind'] !== 'abschnitt') continue;
            $b = $u['book'];
            $out[$b] ??= ['book' => $b, 'name' => self::bookName($b), 'pages' => 0, 'read' => 0];
            $out[$b]['pages'] += $u['pages'];
            $read = $u['done'] ? $u['pages'] : ($u['pages_done_to'] !== null ? max(0, $u['pages_done_to'] - $u['page_from'] + 1) : 0);
            $out[$b]['read'] += min($u['pages'], $read);
        }
        return array_values($out);
    }

    /** Kapitel eines Nat-Buchs (für Ampel, Filter, Auswahl) */
    public static function chapters(): array
    {
        $out = [];
        foreach (self::all() as $u) {
            if ($u['kind'] !== 'abschnitt') continue;
            $k = $u['book'] . ':' . $u['chapter'];
            $out[$k] ??= ['key' => $k, 'book' => $u['book'], 'chapter' => $u['chapter'], 'title' => $u['chapter_title'], 'pages' => 0, 'sections' => []];
            $out[$k]['pages'] += $u['pages'];
            $out[$k]['sections'][] = ['id' => $u['id'], 'code' => $u['code'], 'title' => $u['title']];
        }
        return array_values($out);
    }
}
