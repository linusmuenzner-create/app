<?php
/**
 * Update 16: Lernen > Fragen – Pool der TMSnat-ähnlichen Übungsfragen (5 Antworten, 1 richtig).
 * Filter (Fach, Kapitel, Unterkapitel, Relevanz, Schwierigkeit, Typ, Trefferquote, gemeldet, markiert), Kennzahlen, Runden.
 * Antworten laufen über NwCards::answer (Wiederholungsplan, Statistik, Zielnähe). Markierungen: Einstellung „nw_q_marked“ (keine Migration).
 * Nichts wird erfunden: Fragen kommen nur aus dem Import (KI aus Buchseite, geprüft). Ohne Fragen: leer.
 */
declare(strict_types=1);

final class NwQuestions
{
    public const TYPES = ['wissen' => 'Wissen', 'verstaendnis' => 'Verständnis', 'anwendung' => 'Anwendung', 'rechnen' => 'Rechnen', 'transfer' => 'Transfer'];
    public const MODES = ['ueben' => 'Üben', 'schnell' => 'Schnellrunde (10)', 'fehler' => 'Fehler-Runde', 'schwach' => 'Schwache Themen', 'zeit' => 'Zeit-Modus'];
    public const SEC_PER_Q = 60;   // Zeit-Modus: etwa eine Minute je Frage

    public static function marked(): array
    {
        $m = Settings::get('nw_q_marked', []);
        return is_array($m) ? array_values(array_map('intval', $m)) : [];
    }

    public static function mark(int $id, bool $on): array
    {
        if (!Db::value('SELECT id FROM d3_nw_questions WHERE id = ?', [$id])) throw new InvalidArgumentException('Frage nicht gefunden');
        $m = array_values(array_diff(self::marked(), [$id]));
        if ($on) $m[] = $id;
        Settings::set('nw_q_marked', $m);
        return ['id' => $id, 'marked' => $on];
    }

    /** Alle Fragen (ohne gelöschte) mit Ort im Stoff und eigener Trefferquote */
    public static function all(): array
    {
        $rows = Db::all("SELECT q.*, u.title unit_title, u.subject_id, u.chapter_id, COALESCE(u.relevance, 2) unit_rel, s.name subject_name, ch.title chapter_title
            FROM d3_nw_questions q JOIN d3_nw_units u ON u.id = q.unit_id LEFT JOIN d3_nw_subjects s ON s.id = u.subject_id LEFT JOIN d3_nw_chapters ch ON ch.id = u.chapter_id
            WHERE q.status <> 'geloescht' ORDER BY q.id");
        $stats = [];
        foreach (Db::all("SELECT ref_id, COUNT(*) n, SUM(result = 'richtig') ok, MAX(day) last FROM d3_nw_answers WHERE kind = 'q' GROUP BY ref_id") as $a)
            $stats[(int)$a['ref_id']] = ['n' => (int)$a['n'], 'ok' => (int)$a['ok'], 'last' => $a['last']];
        $marked = array_flip(self::marked());
        return array_map(function ($q) use ($stats, $marked) {
            $st = $stats[(int)$q['id']] ?? ['n' => 0, 'ok' => 0, 'last' => null];
            $opts = json_decode((string)$q['options_json'], true) ?: [];
            return ['id' => (int)$q['id'], 'stem' => $q['stem'], 'options' => array_values($opts), 'correct' => (int)$q['correct'], 'explanation' => (string)$q['explanation'],
                'source' => (string)$q['source'], 'page' => $q['page'] !== null ? (int)$q['page'] : null, 'label' => $q['label'] ?: 'Übungsfrage (KI, aus Buchseite)',
                'subject_id' => (int)$q['subject_id'], 'subject' => (string)$q['subject_name'], 'chapter_id' => (int)$q['chapter_id'], 'chapter' => (string)$q['chapter_title'],
                'unit_id' => (int)$q['unit_id'], 'unit' => (string)$q['unit_title'], 'relevance' => (int)($q['relevance'] ?? $q['unit_rel'] ?? 2), 'difficulty' => (int)($q['difficulty'] ?? 2),
                'type' => (string)($q['qtyp'] ?: 'wissen'), 'status' => (string)$q['status'], 'report_note' => (string)$q['report_note'], 'due' => $q['due'],
                'last_result' => $q['last_result'], 'lapses' => (int)($q['lapses'] ?? 0),
                'n' => $st['n'], 'ok' => $st['ok'], 'quote' => $st['n'] ? (int)round($st['ok'] / $st['n'] * 100) : null, 'last' => $st['last'], 'marked' => isset($marked[(int)$q['id']])];
        }, $rows);
    }

    /** Filter anwenden. $f: subject, chapter, unit, rel, diff, type, hit (neu|lt50|50_80|gt80), reported (1), marked (1) */
    public static function filter(array $list, array $f): array
    {
        return array_values(array_filter($list, function ($q) use ($f) {
            if (!empty($f['reported'])) { if ($q['status'] !== 'gemeldet') return false; }
            elseif ($q['status'] !== 'aktiv') return false;
            if (!empty($f['subject']) && $q['subject_id'] !== (int)$f['subject']) return false;
            if (!empty($f['chapter']) && $q['chapter_id'] !== (int)$f['chapter']) return false;
            if (!empty($f['unit']) && $q['unit_id'] !== (int)$f['unit']) return false;
            if (!empty($f['rel']) && $q['relevance'] !== (int)$f['rel']) return false;
            if (!empty($f['diff']) && $q['difficulty'] !== (int)$f['diff']) return false;
            if (!empty($f['type']) && $q['type'] !== (string)$f['type']) return false;
            if (!empty($f['marked']) && !$q['marked']) return false;
            if (!empty($f['hit'])) {
                $h = (string)$f['hit'];
                if ($h === 'neu' && $q['n'] > 0) return false;
                if ($h !== 'neu' && $q['quote'] === null) return false;
                if ($h === 'lt50' && $q['quote'] >= 50) return false;
                if ($h === '50_80' && ($q['quote'] < 50 || $q['quote'] > 80)) return false;
                if ($h === 'gt80' && $q['quote'] <= 80) return false;
            }
            return true;
        }));
    }

    /** Schwache Themen: Unterkapitel mit mindestens 3 Antworten und unter 60 % richtig */
    public static function weakUnits(array $list): array
    {
        $u = [];
        foreach ($list as $q) {
            if (!$q['n']) continue;
            $u[$q['unit_id']] ??= ['unit_id' => $q['unit_id'], 'unit' => $q['unit'], 'subject' => $q['subject'], 'n' => 0, 'ok' => 0];
            $u[$q['unit_id']]['n'] += $q['n']; $u[$q['unit_id']]['ok'] += $q['ok'];
        }
        $out = array_values(array_filter(array_map(fn($x) => $x + ['quote' => (int)round($x['ok'] / $x['n'] * 100)], $u), fn($x) => $x['n'] >= 3 && $x['quote'] < 60));
        usort($out, fn($a, $b) => $a['quote'] <=> $b['quote']);
        return $out;
    }

    public static function kpis(array $list): array
    {
        $active = array_values(array_filter($list, fn($q) => $q['status'] === 'aktiv'));
        $n = array_sum(array_column($active, 'n')); $ok = array_sum(array_column($active, 'ok'));
        $week = Db::one("SELECT COUNT(*) n, SUM(result = 'richtig') ok FROM d3_nw_answers WHERE kind = 'q' AND day >= ?", [Kern::addDays(today(), -6)]);
        return ['total' => count($active), 'answered' => count(array_filter($active, fn($q) => $q['n'] > 0)), 'quote' => $n ? (int)round($ok / $n * 100) : null,
            'week_n' => (int)($week['n'] ?? 0), 'week_quote' => (int)($week['n'] ?? 0) ? (int)round($week['ok'] / $week['n'] * 100) : null,
            'due' => count(array_filter($active, fn($q) => $q['due'] && $q['due'] <= today())), 'wrong' => count(array_filter($active, fn($q) => $q['last_result'] === 'falsch')),
            'reported' => count(array_filter($list, fn($q) => $q['status'] === 'gemeldet')), 'marked' => count(array_filter($active, fn($q) => $q['marked'])),
            'weak' => count(self::weakUnits($active))];
    }

    /** Übersicht: Kennzahlen, Auswahllisten, gefilterte Liste (gekürzt) */
    public static function view(array $f): array
    {
        $all = self::all();
        $list = self::filter($all, $f);
        $facet = function (string $idKey, string $nameKey) use ($all) {
            $o = [];
            foreach ($all as $q) if ($q[$idKey]) $o[$q[$idKey]] = ['id' => $q[$idKey], 'name' => $q[$nameKey], 'n' => ($o[$q[$idKey]]['n'] ?? 0) + 1, 'subject_id' => $q['subject_id'], 'chapter_id' => $q['chapter_id']];
            return array_values($o);
        };
        return ['kpis' => self::kpis($all), 'filter' => $f, 'count' => count($list),
            'subjects' => $facet('subject_id', 'subject'), 'chapters' => $facet('chapter_id', 'chapter'), 'units' => $facet('unit_id', 'unit'),
            'types' => self::TYPES, 'modes' => self::MODES, 'weak' => array_slice(self::weakUnits(array_filter($all, fn($q) => $q['status'] === 'aktiv')), 0, 8),
            'list' => array_map(fn($q) => array_intersect_key($q, array_flip(['id', 'stem', 'subject', 'chapter', 'unit', 'relevance', 'difficulty', 'type', 'n', 'quote', 'marked', 'status', 'report_note', 'label'])), array_slice($list, 0, 200))];
    }

    /** Eine Runde zusammenstellen */
    public static function session(string $mode, array $f, int $n = 10): array
    {
        if (!isset(self::MODES[$mode])) throw new InvalidArgumentException('Unbekannter Modus');
        unset($f['reported']);
        $list = self::filter(self::all(), $f);
        switch ($mode) {
            case 'fehler':
                $list = array_values(array_filter($list, fn($q) => $q['last_result'] === 'falsch' || ($q['n'] && $q['quote'] < 50)));
                break;
            case 'schwach':
                $weak = array_column(self::weakUnits($list), 'unit_id');
                $list = array_values(array_filter($list, fn($q) => in_array($q['unit_id'], $weak, true)));
                break;
        }
        if ($mode === 'ueben') {
            // fällige zuerst, dann neue, dann schwache, dann der Rest
            usort($list, fn($a, $b) => [($a['due'] && $a['due'] <= today()) ? 0 : 1, $a['n'] ? 1 : 0, $a['quote'] ?? 0, $a['id']] <=> [($b['due'] && $b['due'] <= today()) ? 0 : 1, $b['n'] ? 1 : 0, $b['quote'] ?? 0, $b['id']]);
        } else {
            shuffle($list);
        }
        $n = $mode === 'schnell' ? 10 : max(1, min(50, $n));
        $pick = array_slice($list, 0, $n);
        return ['mode' => $mode, 'label' => self::MODES[$mode], 'questions' => $pick, 'available' => count($list),
            'time_limit_s' => $mode === 'zeit' ? count($pick) * self::SEC_PER_Q : null,
            'empty_text' => $pick ? null : match ($mode) { 'fehler' => 'Keine falsch beantworteten Fragen für diesen Filter. Gut so.', 'schwach' => 'Keine schwachen Themen (mindestens 3 Antworten unter 60 %).', default => 'Keine Fragen für diesen Filter.' }];
    }
}
