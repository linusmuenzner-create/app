<?php
declare(strict_types=1);

/**
 * Update 11 – Lernphase Naturwissenschaft (Phase NW, Start bis So 31.1.2027).
 *
 * Fester, nachvollziehbarer Planer (keine KI):
 *  - Lerneinheit = ganzes Unterkapitel (nur geteilt, wenn es länger als ein Lerntag ist)
 *  - Mo–Sa neuer Stoff, Sonntag Wiederholungstest, freie Tage ohne Lernauftrag
 *  - Aufwand = Seiten × Fachfaktor × Relevanzfaktor; Verteilung in Fach-/Buchreihenfolge so,
 *    dass die höchste Tageslast (im Verhältnis zur Tageszeit) möglichst klein ist (Binärsuche)
 *  - nur ca. 92 % der Zeit fest verplant, der Rest ist Reserve; Kalenderblock = deine Sonntagszeit
 */
final class NwPlan
{
    public const DEFAULTS = [
        'start' => '2026-12-17', 'end' => '2027-02-14', 'buffer' => 0.92, 'min_per_page' => 4.0, 'test_min' => 20,
        'reserve_days' => 3, 'subtest_min' => 25, 'subtest_from' => '2027-01-11', 'repair_min' => 6, 'repair_cap' => 120, 'pensum_buffer' => 0.08, 'sunday_min' => 60,
        'rel_factor' => [1 => 0.9, 2 => 1.0, 3 => 1.1], 'factors' => [], 'order' => [], 'upload_limit' => null,
        'keep_photos' => 'bis_pruefung', 'free_tier_ok' => false,
    ];
    /** Fachfaktoren nach Fachname (konfigurierbar) */
    /** Toleranz: so viele Minuten darf ein Lerntag über deiner eingetragenen Zeit liegen, bevor Unterkapitel geteilt werden */
    public const TOLERANCE = 10;
    public const FACTOR_GUESS = ['bio' => 1.0, 'chem' => 1.15, 'phys' => 1.25, 'math' => 1.2];
    public const FREE_SEED = [
        ['2026-12-24', 'Heiligabend', 'optional', 1], ['2026-12-25', '1. Weihnachtstag', 'feiertag', 1], ['2026-12-26', '2. Weihnachtstag', 'feiertag', 1],
        ['2026-12-31', 'Silvester', 'optional', 1], ['2027-01-01', 'Neujahr', 'feiertag', 1], ['2027-01-06', 'Heilige Drei Könige', 'feiertag', 1],
    ];
    public const KINDS = ['nw_lernen' => 'Unterkapitel lernen', 'nw_test' => 'Abschlusstest 20 min', 'nw_reserve' => 'Reserve', 'nw_sonntag' => 'Sonntagstest', 'nw_final' => 'Großer Abschlusstest',
        'nw_untertest' => 'Andere Untertests', 'nw_reparatur' => 'Reparatur'];
    /** Alte Standardwerte (Update 11, erste Fassung) – werden bei Migration 13 auf die neuen Daten umgestellt */
    private const OLD_DEFAULTS = ['start' => '2026-12-16', 'end' => '2027-01-31'];

    private static ?array $freeCache = null;
    private static array $warnings = [];

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_nw_units') && Aggregator::hasTable('d3_free_days');
    }

    /** Phase NW gilt bis zum Enddatum (danach plant ein späteres Update) */
    public static function enabled(): bool
    {
        return self::available() && (bool)Settings::get('nw_enabled', false);
    }

    public static function imported(): bool
    {
        return self::available() && (int)Db::value('SELECT COUNT(*) FROM d3_nw_units WHERE active = 1' . (Migrate::hasColumn('d3_nw_units', 'learn') ? ' AND learn = 1' : '')) > 0;
    }

    // ------------------------------------------------------------------ Einstellungen

    public static function settings(): array
    {
        $s = array_replace(self::DEFAULTS, (array)Settings::get('nw', []));
        $s['rel_factor'] = array_replace(self::DEFAULTS['rel_factor'], (array)$s['rel_factor']);
        $cal = (array)Settings::get('nw_mpp_cal', []);
        $s['mpp_calibrated'] = $cal['subjects'] ?? null;
        $s['mpp'] = (float)$s['min_per_page'];
        return $s;
    }

    public static function saveSettings(array $in): array
    {
        $s = (array)Settings::get('nw', []);
        if (isset($in['start'])) {
            $d = (string)$in['start'];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d >= self::settings()['end']) throw new InvalidArgumentException('Startdatum muss vor dem Ende der Phase liegen.');
            $s['start'] = $d;
        }
        if (isset($in['buffer'])) $s['buffer'] = max(0.6, min(1.0, (float)$in['buffer']));
        if (isset($in['min_per_page'])) $s['min_per_page'] = max(1.0, min(15.0, (float)str_replace(',', '.', (string)$in['min_per_page'])));
        if (isset($in['test_min'])) $s['test_min'] = max(5, min(60, (int)$in['test_min']));
        if (isset($in['end'])) {
            $d = (string)$in['end'];   // Eingabe = letzter Tag mit neuem Stoff; der Abschlusstest ist am Tag danach
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new InvalidArgumentException('Enddatum ungültig.');
            $fin = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d');
            if ($d <= ($s['start'] ?? self::DEFAULTS['start'])) throw new InvalidArgumentException('Das Ende muss nach dem Start liegen.');
            $s['end'] = $fin;
        }
        if (isset($in['sunday_min'])) $s['sunday_min'] = max(15, min(240, (int)$in['sunday_min']));
        if (isset($in['reserve_days'])) $s['reserve_days'] = max(0, min(8, (int)$in['reserve_days']));
        if (isset($in['subtest_min'])) $s['subtest_min'] = max(15, min(45, (int)$in['subtest_min']));
        if (isset($in['repair_min'])) $s['repair_min'] = max(2, min(20, (int)$in['repair_min']));
        if (isset($in['repair_cap'])) $s['repair_cap'] = max(0, min(600, (int)$in['repair_cap']));
        if (isset($in['pensum_buffer'])) $s['pensum_buffer'] = max(0.0, min(0.3, (float)str_replace(',', '.', (string)$in['pensum_buffer']) / (((float)str_replace(',', '.', (string)$in['pensum_buffer'])) > 1 ? 100 : 1)));
        if (isset($in['phases'])) foreach ((array)$in['phases'] as $sid => $ph) Db::run('UPDATE d3_nw_subjects SET phase = ? WHERE id = ?', [in_array($ph, ['NW', 'P3', 'aus'], true) ? $ph : 'NW', (int)$sid]);
        if (isset($in['factors'])) foreach ((array)$in['factors'] as $k => $f) $s['factors'][(string)$k] = max(0.5, min(2.5, (float)str_replace(',', '.', (string)$f)));
        if (isset($in['rel_factor'])) foreach ((array)$in['rel_factor'] as $k => $f) if (in_array((int)$k, [1, 2, 3], true)) $s['rel_factor'][(int)$k] = max(0.5, min(2.0, (float)$f));
        if (isset($in['order'])) $s['order'] = array_values(array_map('intval', (array)$in['order']));
        if (array_key_exists('upload_limit', $in)) $s['upload_limit'] = $in['upload_limit'] === null || $in['upload_limit'] === '' ? null : max(5, min(80, (int)$in['upload_limit']));
        if (isset($in['keep_photos'])) $s['keep_photos'] = in_array($in['keep_photos'], ['bis_pruefung', 'immer', 'sofort'], true) ? $in['keep_photos'] : 'bis_pruefung';
        if (isset($in['free_tier_ok'])) $s['free_tier_ok'] = (bool)$in['free_tier_ok'];
        if (isset($in['reset_calibration'])) Settings::set('nw_mpp_cal', null);
        Settings::set('nw', $s);
        TmsPlan::markDirty('Lernphase-Einstellungen geändert');
        return self::settings();
    }

    public static function factorFor(array $subject): float
    {
        $s = self::settings();
        if (isset($s['factors'][$subject['skey']])) return (float)$s['factors'][$subject['skey']];
        $n = mb_strtolower($subject['name'] . ' ' . $subject['skey']);
        foreach (self::FACTOR_GUESS as $k => $f) if (str_contains($n, $k)) return $f;
        return 1.0;
    }

    // ------------------------------------------------------------------ Freie Tage und Zeitrechnung

    public static function seedFreeDays(): void
    {
        foreach (self::FREE_SEED as [$d, $r, $k, $f]) Db::run('INSERT IGNORE INTO d3_free_days (day, reason, kind, free) VALUES (?,?,?,?)', [$d, $r, $k, $f]);
        self::$freeCache = null;
    }

    public static function freeDays(): array
    {
        if (self::$freeCache !== null) return self::$freeCache;
        $out = [];
        if (self::available()) foreach (Db::all('SELECT * FROM d3_free_days ORDER BY day') as $r) $out[$r['day']] = ['day' => $r['day'], 'reason' => $r['reason'], 'kind' => $r['kind'], 'free' => (bool)$r['free']];
        return self::$freeCache = $out;
    }

    public static function setFreeDay(string $day, bool $free, string $reason = ''): array
    {
        $f = self::freeDays()[$day] ?? null;
        // Update 10 V2: du kannst jeden freien Tag hinzufügen oder entfernen (Urlaub, Krankheit, doch lernen)
        if ($f && in_array($f['kind'], ['optional', 'feiertag'], true)) Db::run('UPDATE d3_free_days SET free = ? WHERE day = ?', [(int)$free, $day]);
        elseif ($free) Db::run('INSERT INTO d3_free_days (day, reason, kind, free) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE reason = VALUES(reason), free = 1', [$day, mb_substr(trim($reason) ?: 'frei', 0, 120), 'eigen']);
        else Db::run("DELETE FROM d3_free_days WHERE day = ? AND kind = 'eigen'", [$day]);
        self::$freeCache = null;
        TmsPlan::markDirty($free ? 'Freier Tag eingetragen' : 'Freier Tag entfernt');
        return self::freeDays();
    }

    public static function isFree(string $day): bool
    {
        return (bool)(self::freeDays()[$day]['free'] ?? false);
    }

    /** Art eines Tages in der Phase: lern | sonntag | frei | final | aus (außerhalb) */
    public static function dayType(string $day): string
    {
        $s = self::settings();
        if ($day < $s['start'] || $day > $s['end']) return 'aus';
        if (self::isFree($day)) return 'frei';
        if ($day === $s['end']) return 'final';
        if ((int)(new DateTimeImmutable($day))->format('N') === 7) return 'sonntag';
        return 'lern';
    }

    /** Zählung der Tage von $from bis Phasenende (Test: 17.12.–13.2. → 45 Lerntage, 8 Sonntage, 6 freie Tage, Abschlusstest 14.2.) */
    public static function countDays(?string $from = null): array
    {
        $s = self::settings();
        $from = max($from ?? $s['start'], $s['start']);
        $c = ['calendar' => 0, 'lern' => 0, 'sonntag' => 0, 'frei' => 0, 'final' => 0, 'lern_days' => []];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $s['end']; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $c['calendar']++;
            $t = self::dayType($day);
            $isSun = (int)$d->format('N') === 7;
            if ($t === 'frei') $c['frei']++;
            elseif ($t === 'final') $c['final']++;   // Abschlusstest (Standard So 14.2.)
            elseif ($isSun) $c['sonntag']++;
            else { $c['lern']++; $c['lern_days'][] = $day; }
        }
        return $c;
    }

    /** Letzter Tag mit neuem Stoff (Standard Sa 13.2.) */
    public static function lastNewDay(): string
    {
        return (new DateTimeImmutable(self::settings()['end']))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * Reserve-Tage: gleichmäßig verteilt, jeweils ein Samstag (Standard 3 von 45 Lerntagen).
     * Ziel ist der Lerntag Nr. k·n/R (k = 1..R); genommen wird der nächstgelegene Samstag, der Lerntag ist.
     * Unabhängig vom heutigen Tag, damit sich die Reserve nicht verschiebt.
     */
    public static function reserveDays(): array
    {
        $s = self::settings();
        $r = (int)$s['reserve_days'];
        $days = self::countDays($s['start'])['lern_days'];
        $n = count($days);
        if ($r <= 0 || $n < 2 * $r) return [];
        $sats = array_values(array_filter(array_keys($days), fn($i) => (int)(new DateTimeImmutable($days[$i]))->format('N') === 6));
        $out = [];
        for ($k = 1; $k <= $r; $k++) {
            $target = (int)round($k * $n / $r) - 1;
            $best = null;
            foreach ($sats as $i) if (!in_array($days[$i], $out, true) && ($best === null || abs($i - $target) < abs($best - $target) || (abs($i - $target) === abs($best - $target) && $i < $best))) $best = $i;
            if ($best !== null) $out[] = $days[$best];
        }
        sort($out);
        return $out;
    }

    /** Migration 13: neue Daten, 24.12./31.12. frei, Zuordnung der vorhandenen Unterkapitel über Kapitel- und Unterkapitel-Nr. */
    public static function migrateV2(): void
    {
        $st = (array)Settings::get('nw', []);
        foreach (self::OLD_DEFAULTS as $k => $old) if (!isset($st[$k]) || $st[$k] === $old) $st[$k] = self::DEFAULTS[$k];
        Settings::set('nw', $st);
        if (Aggregator::hasTable('d3_free_days')) {
            Db::run("UPDATE d3_free_days SET free = 1 WHERE day IN ('2026-12-24','2026-12-31')");
            self::seedFreeDays();
        }
        // vorhandene Unterkapitel: Nr. aus „2.1 Titel“ oder aus der Reihenfolge im Kapitel; Schlüssel neu (Fach|Kapitel|#Nr)
        $bySub = [];
        foreach (Db::all('SELECT u.id, u.title, u.chapter_id, u.sort, c.nr chapter_nr, s.skey FROM d3_nw_units u JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id ORDER BY u.chapter_id, u.sort, u.id') as $u) $bySub[$u['chapter_id']][] = $u;
        foreach ($bySub as $list) foreach ($list as $i => $u) {
            $nr = preg_match('/^\s*(\d+)\.(\d+)\s+(.+)$/u', $u['title'], $m) && $m[1] === trim((string)$u['chapter_nr']) ? (int)$m[2] : $i + 1;
            $title = isset($m[3]) && $m[1] === trim((string)$u['chapter_nr']) ? trim($m[3]) : $u['title'];
            $key = NwImport::ukey($u['skey'], (string)$u['chapter_nr'], $nr);
            if (Db::value('SELECT id FROM d3_nw_units WHERE ukey = ? AND id <> ?', [$key, $u['id']])) continue;   // schon vorhanden (sehr unwahrscheinlich)
            Db::run('UPDATE d3_nw_units SET unit_nr = ?, ukey = ?, title = ? WHERE id = ?', [$nr, $key, mb_substr($title, 0, 200), $u['id']]);
            unset($m);
        }
        self::$freeCache = null;
        TmsPlan::markDirty('Update 10 V2: Lernphase bis 14.2.');
    }

    // ------------------------------------------------------------------ Stoff

    public static function subjects(): array
    {
        $rows = Db::all('SELECT * FROM d3_nw_subjects ORDER BY sort, id');
        $order = self::settings()['order'];
        if ($order) usort($rows, fn($a, $b) => (array_search((int)$a['id'], $order, true) === false ? 999 : array_search((int)$a['id'], $order, true)) <=> (array_search((int)$b['id'], $order, true) === false ? 999 : array_search((int)$b['id'], $order, true)) ?: $a['sort'] <=> $b['sort']);
        return $rows;
    }

    /** Aktive Unterkapitel in Lernreihenfolge (Fach-Reihenfolge, dann Buchreihenfolge) mit Kapitel, Relevanz, Aufwand */
    /**
     * Unterkapitel in Lernreihenfolge. Standard: nur Lernstoff der Phase NW (aktiv, lernen = ja, Fach in Phase NW).
     * $onlyActive = false: alle (auch Einleitungen, andere Phasen, nicht mehr importierte) – für Zuordnungen.
     */
    public static function units(bool $onlyActive = true): array
    {
        $subs = self::subjects();
        $rank = [];
        foreach ($subs as $i => $s) $rank[(int)$s['id']] = $i;
        $rows = Db::all('SELECT u.*, c.nr chapter_nr, c.title chapter_title, c.relevance ch_relevance, c.relevance_src, s.name subject, s.skey, s.book
            FROM d3_nw_units u JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id' . ($onlyActive ? " WHERE u.active = 1 AND u.learn = 1 AND s.phase = 'NW'" : '') . ' ORDER BY u.sort, u.id');
        usort($rows, fn($a, $b) => ($rank[(int)$a['subject_id']] ?? 99) <=> ($rank[(int)$b['subject_id']] ?? 99) ?: (int)$a['sort'] <=> (int)$b['sort']);
        $bySub = [];
        foreach ($subs as $s) $bySub[(int)$s['id']] = $s;
        return array_map(fn($u) => self::presentUnit($u, $bySub[(int)$u['subject_id']] ?? ['skey' => $u['skey'], 'name' => $u['subject']]), $rows);
    }

    public static function presentUnit(array $u, array $subject): array
    {
        $st = self::settings();
        $rel = $u['relevance'] !== null ? (int)$u['relevance'] : ($u['ch_relevance'] !== null ? (int)$u['ch_relevance'] : null);
        $pages = !empty($u['end_missing']) ? 0 : (int)$u['page_to'] - (int)$u['page_from'] + 1;
        $fac = self::factorFor($subject);
        $rf = (float)$st['rel_factor'][$rel ?? 2];
        $effort = $pages * $fac * $rf * ($u['compact'] ? 0.35 : 1.0);
        return ['id' => (int)$u['id'], 'subject_id' => (int)$u['subject_id'], 'subject' => $u['subject'], 'skey' => $u['skey'], 'book' => $u['book'],
            'chapter_id' => (int)$u['chapter_id'], 'chapter_nr' => $u['chapter_nr'], 'chapter_title' => $u['chapter_title'], 'title' => $u['title'],
            'page_from' => (int)$u['page_from'], 'page_to' => (int)$u['page_to'], 'pages' => $pages, 'relevance' => $rel, 'relevance_known' => $rel !== null,
            'factor' => $fac, 'effort' => round($effort, 2), 'status' => $u['status'], 'pages_done_to' => $u['pages_done_to'] !== null ? (int)$u['pages_done_to'] : null,
            'learned_at' => $u['learned_at'], 'compact' => (bool)$u['compact'], 'active' => (bool)$u['active'], 'sort' => (int)$u['sort'],
            'unit_nr' => isset($u['unit_nr']) ? (int)$u['unit_nr'] : null, 'code' => trim((string)$u['chapter_nr']) . (isset($u['unit_nr']) ? '.' . (int)$u['unit_nr'] : ''),
            'learn' => (bool)($u['learn'] ?? 1), 'end_missing' => (bool)($u['end_missing'] ?? 0)];
    }

    public static function unit(int $id): ?array
    {
        foreach (self::units(false) as $u) if ($u['id'] === $id) return $u;
        return null;
    }

    /** Foto-Limit pro Upload = längstes Unterkapitel + 3 (Standard 30 ohne Import, von Hand änderbar) */
    public static function uploadLimit(): array
    {
        $auto = 30;
        $longest = null;
        if (self::imported()) {
            $r = Db::one('SELECT u.title, u.page_from, u.page_to, (u.page_to - u.page_from + 1) p FROM d3_nw_units u WHERE active = 1 ORDER BY p DESC LIMIT 1');
            // Kapitelauftakt-Seiten zählen beim ersten Unterkapitel mit
            $lead = (int)Db::value('SELECT COALESCE(MAX(u.page_from - c.page_from), 0) FROM d3_nw_units u JOIN d3_nw_chapters c ON c.id = u.chapter_id WHERE u.active = 1 AND c.page_from IS NOT NULL AND u.page_from > c.page_from AND u.sort = (SELECT MIN(u2.sort) FROM d3_nw_units u2 WHERE u2.chapter_id = u.chapter_id AND u2.active = 1)');
            $longest = ['title' => $r['title'], 'pages' => (int)$r['p'], 'page_from' => (int)$r['page_from'], 'page_to' => (int)$r['page_to']];
            $auto = (int)$r['p'] + max(0, $lead) + 3;
        }
        $manual = self::settings()['upload_limit'];
        return ['limit' => $manual ?? $auto, 'auto' => $auto, 'manual' => $manual, 'longest' => $longest];
    }

    // ------------------------------------------------------------------ Planung (Update 10 V2)

    /** Minuten je Aufwandsseite für ein Fach: kalibriert (gleitender Mittelwert, Ausreißer gekappt), sonst Standard 4 */
    public static function mppFor(?string $skey = null): float
    {
        $s = self::settings();
        $cal = (array)Settings::get('nw_mpp_cal', []);
        if ($skey !== null && isset($cal['subjects'][$skey]['mpp']) && (int)($cal['subjects'][$skey]['n'] ?? 0) >= 3) return (float)$cal['subjects'][$skey]['mpp'];
        return (float)$s['min_per_page'];
    }

    /** Kalibrierung: neue Messung (Minuten je Aufwandsseite) für ein Fach. Rein rechnerisch testbar über calibrate(). */
    public static function addSample(string $skey, float $minPerEffortPage): void
    {
        $samples = (array)Settings::get('nw_mpp_samples', []);
        if (array_is_list($samples)) $samples = $samples ? ['alt' => $samples] : [];
        $samples[$skey] = array_slice(array_merge((array)($samples[$skey] ?? []), [round($minPerEffortPage, 3)]), -12);
        Settings::set('nw_mpp_samples', $samples);
        $cal = (array)Settings::get('nw_mpp_cal', []);
        $r = self::calibrate($samples[$skey], (float)self::settings()['min_per_page']);
        $cal['subjects'][$skey] = $r + ['at' => today()];
        Settings::set('nw_mpp_cal', $cal);
    }

    /** Gleitender Mittelwert der letzten 8 Messungen; Ausreißer werden auf 0,5- bis 2-fach des Medians gekappt; Ergebnis 2–10 min */
    public static function calibrate(array $samples, float $default = 4.0): array
    {
        $x = array_slice(array_values(array_map('floatval', $samples)), -8);
        if (!$x) return ['mpp' => $default, 'n' => 0];
        $sorted = $x; sort($sorted);
        $med = $sorted[intdiv(count($sorted), 2)];
        $capped = array_map(fn($v) => max(0.5 * $med, min(2.0 * $med, $v)), $x);
        return ['mpp' => round(max(2.0, min(10.0, array_sum($capped) / count($capped))), 2), 'n' => count($samples)];
    }

    /** Untertest-Anteil an diesem Tag? (ab 11.1., jeder Lerntag) */
    public static function subtestOn(string $day): bool
    {
        return $day >= self::settings()['subtest_from'] && self::dayType($day) === 'lern';
    }

    /** Feste Zeit für neuen Stoff an einem Lerntag = eingetragene Minuten − Abschlusstest − Untertest-Anteil */
    public static function contentCap(string $day): int
    {
        $s = self::settings();
        return max(0, TmsPlan::availOn($day) - (int)$s['test_min'] - (self::subtestOn($day) ? (int)$s['subtest_min'] : 0));
    }

    /** Lineare Aufteilung: füllt Tage der Reihe nach bis Faktor r × Kapazität. Rückgabe [Zuordnung, Anzahl untergebracht] */
    public static function fillAt(array $items, array $caps, float $r): array
    {
        $i = 0; $n = count($items); $out = [];
        foreach ($caps as $d => $cap) {
            $lim = $r * $cap + 1e-6; $load = 0.0;
            while ($i < $n && $load + $items[$i]['est'] <= $lim) { $out[$d][] = $i; $load += $items[$i]['est']; $i++; }
            if ($i >= $n) break;
        }
        return [$out, $i];
    }

    /**
     * Verteilung: Einheiten in fester Reihenfolge zusammenhängend auf Tage, so dass max(Last/Kapazität) minimal ist (Binärsuche).
     * Kein Unterkapitel wird zerrissen. Rückgabe ['days' => [Tag => [Index…]], 'ratio' => r, 'ok' => r ≤ 1]
     */
    public static function partition(array $items, array $caps): array
    {
        $n = count($items);
        if ($n === 0) return ['days' => [], 'ratio' => 0.0, 'ok' => true];
        if (!$caps || max($caps) <= 0) return ['days' => [], 'ratio' => INF, 'ok' => false];
        $hi = 1.0; $guard = 0;
        while (self::fillAt($items, $caps, $hi)[1] < $n && $guard++ < 14) $hi *= 2;
        if (self::fillAt($items, $caps, $hi)[1] < $n) return ['days' => [], 'ratio' => INF, 'ok' => false];
        $lo = 0.0;
        for ($k = 0; $k < 40; $k++) { $mid = ($lo + $hi) / 2; if (self::fillAt($items, $caps, $mid)[1] >= $n) $hi = $mid; else $lo = $mid; }
        return ['days' => self::fillAt($items, $caps, $hi)[0], 'ratio' => $hi, 'ok' => $hi <= 1.0 + 1e-6];
    }

    /** Offene Einheiten → Planungs-Stücke. Geteilt wird nur, was länger ist als der längste Lerntag ($maxCap). */
    public static function pieces(array $units, int $maxCap): array
    {
        $out = [];
        foreach ($units as $u) {
            if ($u['status'] === 'gelernt' || !empty($u['end_missing'])) continue;
            $from = $u['pages_done_to'] !== null ? max($u['page_from'], $u['pages_done_to'] + 1) : $u['page_from'];
            if ($from > $u['page_to']) continue;
            $pages = $u['page_to'] - $from + 1;
            $perPage = $u['effort'] / max(1, $u['pages']);
            $mpp = self::mppFor($u['skey']);
            $est = $pages * $perPage * $mpp;
            $parts = $maxCap > 0 && $est > $maxCap ? (int)ceil($est / $maxCap) : 1;
            $parts = max(1, min($parts, $pages));
            $size = $pages / $parts;
            for ($p = 0; $p < $parts; $p++) {
                $pf = $from + (int)round($p * $size);
                $pt = $p === $parts - 1 ? $u['page_to'] : $from + (int)round(($p + 1) * $size) - 1;
                $eff = ($pt - $pf + 1) * $perPage;
                $out[] = ['unit' => $u, 'part_no' => $p + 1, 'part_of' => $parts, 'page_from' => $pf, 'page_to' => $pt, 'effort' => $eff, 'est' => $eff * $mpp];
            }
        }
        return $out;
    }

    /** Lerntage (Mo–Sa, nicht frei) im Bereich, ohne den Abschlusstest-Tag */
    public static function learnDaysBetween(string $from, string $to): array
    {
        $out = [];
        foreach (self::countDays($from)['lern_days'] as $d) if ($d <= $to) $out[] = $d;
        return $out;
    }

    /** Wenn der Stoff nicht passt: geschätztes neues Ende (letzter Tag mit neuem Stoff) bei gleicher Tageszeit */
    public static function estimateEnd(float $missingMin, float $perDay): ?string
    {
        if ($missingMin <= 0) return self::lastNewDay();
        if ($perDay <= 0) return null;
        $need = (int)ceil($missingMin / $perDay);
        $d = new DateTimeImmutable(self::lastNewDay());
        $guard = 0;
        while ($need > 0 && $guard++ < 400) {
            $d = $d->modify('+1 day');
            if ((int)$d->format('N') !== 7 && !self::isFree($d->format('Y-m-d'))) $need--;
        }
        return $d->format('Y-m-d');
    }

    /**
     * Soll-Plan (Grobplan): restlicher Stoff gleichmäßig auf die restlichen Lerntage ohne Reserve-Samstage
     * (gleiche Gewichte → höchste Tageslast minimal). Grundlage für das Wochenpensum.
     */
    public static function sollPlan(?string $from = null, ?array $units = null): array
    {
        $from = max($from ?? today(), self::settings()['start']);
        $res = self::reserveDays();
        $days = array_values(array_filter(self::learnDaysBetween($from, self::lastNewDay()), fn($d) => !in_array($d, $res, true)));
        $pieces = self::pieces($units ?? self::units(), 100000);
        $p = self::partition(array_map(fn($x) => ['est' => $x['est']], $pieces), array_fill_keys($days, 1.0));
        $out = [];
        foreach ($p['days'] as $d => $idx) foreach ($idx as $i) $out[$d][] = $pieces[$i];
        return ['days' => $out, 'per_day' => $days ? array_sum(array_column($pieces, 'est')) / count($days) : 0.0, 'total' => array_sum(array_column($pieces, 'est')), 'learn_days' => $days];
    }

    /** Untertests ab 11.1.: je Woche schwächster zuerst, jeder mindestens einmal (Einstufungstest + Simulationen) */
    public static function subtestOrder(): array
    {
        $keys = array_values(array_filter(array_keys(Tms::SUBTESTS), fn($k) => $k !== 'nw'));
        $need = [];
        try { $c = TmsScore::compute(); foreach ($keys as $k) $need[$k] = (float)($c['strategy'][$k]['need'] ?? 1.0); } catch (Throwable $e) { foreach ($keys as $k) $need[$k] = 1.0; }
        usort($keys, fn($a, $b) => $need[$b] <=> $need[$a] ?: array_search($a, array_keys(Tms::SUBTESTS)) <=> array_search($b, array_keys(Tms::SUBTESTS)));
        return $keys;
    }

    /** Zuordnung Tag → Untertest für die Lerntage einer Woche */
    public static function subtestsForDays(array $days): array
    {
        $order = self::subtestOrder();
        $out = []; $byWeek = [];
        foreach ($days as $d) if (self::subtestOn($d)) $byWeek[(new DateTimeImmutable($d))->modify('monday this week')->format('Y-m-d')][] = $d;
        foreach ($byWeek as $list) foreach ($list as $i => $d) $out[$d] = $order[$i % count($order)];
        return $out;
    }

    /** Nächste Übung für einen Untertest: Einleitung (Strategie) zuerst, dann die nächste offene Simulation aus deinem Buch */
    private static function subtestTask(string $st): array
    {
        $task = ['subtest' => $st, 'name' => Tms::SUBTESTS[$st][0] ?? $st, 'short' => Tms::SUBTESTS[$st][1] ?? $st, 'unit' => null, 'label' => 'ORIGINAL'];
        if (!Aggregator::hasTable('d3_tms_units')) return $task;
        $u = Db::one("SELECT id, kind, title, sim_no, page_from, page_to, book FROM d3_tms_units WHERE subtest = ? AND done_at IS NULL ORDER BY kind = 'einleitung' DESC, sort, id LIMIT 1", [$st]);
        if ($u) $task['unit'] = ['id' => (int)$u['id'], 'kind' => $u['kind'], 'title' => $u['title'], 'sim_no' => $u['sim_no'] !== null ? (int)$u['sim_no'] : null,
            'page_from' => $u['page_from'] !== null ? (int)$u['page_from'] : null, 'page_to' => $u['page_to'] !== null ? (int)$u['page_to'] : null];
        $strat = class_exists('Knowledge') ? Knowledge::strategies($st) : [];
        $task['strategy'] = $strat ? (string)($strat[0][2] ?? $strat[0][1] ?? '') : '';
        return $task;
    }

    /**
     * Plan neu verteilen (ab heute bzw. morgen). Wird von TmsPlan::generate aufgerufen, solange Phase NW aktiv ist.
     *  1. Reihenfolge: Fach-Reihenfolge, dann Buchreihenfolge; ganze Unterkapitel
     *  2. Kapazität je Lerntag = deine Minuten − 20 min Test − (ab 11.1.) Untertest-Anteil − selbst fixierte Blöcke
     *  3. Verteilung auf die Lerntage ohne Reserve-Samstage, höchste Auslastung minimal
     *  4. passt es nicht: Reserve-Samstage mitnutzen; reicht auch das nicht: ehrliche Warnung mit neuem Enddatum
     */
    public static function generate(string $reason = 'Neu geplant', ?string $from = null): array
    {
        $s = self::settings();
        self::$warnings = [];
        self::$freeCache = null;
        $start = $from !== null ? max($from, $s['start']) : max(today(), $s['start']);   // $from nur für den Selbsttest
        if ($from === null && $start === today()) {
            $w = TmsPlan::windowOn($start);
            $endMin = (int)substr($w[1], 0, 2) * 60 + (int)substr($w[1], 3, 2);
            if ((int)now()->format('G') * 60 + (int)now()->format('i') > $endMin - 45) $start = (new DateTimeImmutable($start))->modify('+1 day')->format('Y-m-d');
        }
        $placed = 0; $minutes = 0;
        Db::begin();
        try {
            Db::run("UPDATE d3_tms_sessions SET status = 'verpasst' WHERE day < ? AND status = 'geplant'", [today()]);
            Db::run("UPDATE d3_nw_plan SET status = 'verpasst' WHERE day < ? AND status = 'geplant'", [today()]);
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0)", [$start]);
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]);
            Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND status = 'geplant'", [$start]);
            // alte NW-Blöcke vor dem (neuen) Start, z. B. aus der ersten Plan-Version, entfernen
            if ($from === null && today() < $s['start']) {
                Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND day < ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0)", [today(), $s['start']]);
                Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND day < ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0", [today(), $s['start']]);
                Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND day < ? AND status = 'geplant'", [today(), $s['start']]);
            }
            // Selbst verschobene/geteilte Blöcke (fix) und erledigte bleiben – der Planer prüft nur, er überschreibt nicht
            $fixedUnits = []; $fixedMin = []; $fixedKinds = [];
            foreach (Db::all("SELECT day, minutes, kind, ref_json FROM d3_tms_sessions WHERE day >= ? AND (fix = 1 OR status = 'erledigt' OR status = 'rueckstand')", [$start]) as $f) {
                $ref = $f['ref_json'] ? (array)json_decode((string)$f['ref_json'], true) : [];
                if ($f['kind'] === 'nw_lernen' && isset($ref['unit_id'])) $fixedUnits[(int)$ref['unit_id'] . ':' . (int)($ref['part_no'] ?? 1)] = true;
                $fixedKinds[$f['day']][$f['kind']] = true;
                if (!in_array($f['kind'], ['nw_test', 'nw_untertest'], true)) $fixedMin[$f['day']] = ($fixedMin[$f['day']] ?? 0) + (int)$f['minutes'];
            }
            $units = self::units();
            $lastNew = self::lastNewDay();
            $days = self::learnDaysBetween($start, $lastNew);
            $reserve = array_values(array_intersect(self::reserveDays(), $days));
            $caps = [];
            foreach ($days as $d) $caps[$d] = max(0, self::contentCap($d) - ($fixedMin[$d] ?? 0));
            $normal = array_diff_key($caps, array_flip($reserve));
            // geteilt wird nur, was länger ist als ein typischer Lerntag (Median der Tageszeiten) – sonst bleibt das Unterkapitel ganz
            $pos = array_values(array_filter($normal ?: $caps, fn($c) => $c > 0)); sort($pos);
            $maxCap = $pos ? (int)$pos[intdiv(count($pos), 2)] : 0;
            $pieces = array_values(array_filter(self::pieces($units, $maxCap), fn($p) => !isset($fixedUnits[$p['unit']['id'] . ':' . $p['part_no']])));
            $items = array_map(fn($p) => ['est' => $p['est']], $pieces);
            $res = self::partition($items, $normal);
            $usedReserve = [];
            $left = []; $knapp = false;
            $over = function (array $r, array $its, array $cp): float {   // größte Überschreitung in Minuten
                $m = 0.0;
                foreach ($r['days'] as $d => $idx) $m = max($m, array_sum(array_map(fn($i) => $its[$i]['est'], $idx)) - $cp[$d]);
                return $m;
            };
            if (!$res['ok']) {
                $all = self::partition($items, $caps);
                if (!$all['ok'] && $all['days'] && $over($all, $items, $caps) <= self::TOLERANCE) {
                    $all['ok'] = true; $knapp = true;   // höchstens 10 min über deiner Zeit an einzelnen Tagen: Unterkapitel bleiben ganz
                    self::$warnings[] = ['day' => $start, 'type' => 'knapp', 'text' => 'Der Plan ist knapp: an einzelnen Tagen etwa ' . (int)ceil($over($all, $items, $caps)) . ' min mehr als eingetragen, und die Reserve-Samstage werden für Stoff gebraucht. Mit etwas mehr Zeit im Wochenpensum bleibt die Reserve frei.'];
                }
                if ($all['ok']) {
                    $res = $all;
                    $usedReserve = array_values(array_filter($reserve, fn($d) => !empty($all['days'][$d])));
                } else {
                    // Notfall: lange Unterkapitel in Teile (je höchstens 40 min) zerlegen, damit Tageszeit nicht verfällt
                    $split = array_values(array_filter(self::pieces($units, 40), fn($p) => !isset($fixedUnits[$p['unit']['id'] . ':' . $p['part_no']])));
                    $sItems = array_map(fn($p) => ['est' => $p['est']], $split);
                    $sp = self::partition($sItems, $caps);
                    if ($sp['ok']) {
                        $pieces = $split; $items = $sItems; $res = $sp;
                        $usedReserve = array_values(array_filter($reserve, fn($d) => !empty($sp['days'][$d])));
                        self::$warnings[] = ['day' => $start, 'type' => 'geteilt', 'text' => 'Damit alles bis ' . (new DateTimeImmutable($lastNew))->format('j.n.') . ' passt, werden einige Unterkapitel auf zwei Tage geteilt. Mit etwas mehr Zeit im Wochenpensum bleiben sie ganz.'];
                    }
                }
                if (!$res['ok']) {
                    // passt nicht: Tage nur bis zu deiner eingetragenen Zeit füllen, Rest ehrlich melden
                    $pieces = $split; $items = $sItems;
                    [$assign, $n] = self::fillAt($items, $caps, 1.0);
                    $res = ['days' => $assign, 'ratio' => $all['ratio'], 'ok' => false];
                    $left = array_slice($pieces, $n);
                    $usedReserve = $reserve;
                }
            }
            $sum = array_sum($caps); $cnt = count(array_filter($caps, fn($c) => $c > 0));
            $missing = array_sum(array_column($left, 'est'));
            $newEnd = $left ? self::estimateEnd($missing, $cnt ? $sum / $cnt : 0) : null;
            Settings::set('nw_last', ['ratio' => is_finite($res['ratio']) ? round($res['ratio'], 3) : null, 'ok' => $res['ok'], 'at' => now()->format('Y-m-d H:i:s'), 'start' => $start, 'reason' => $reason,
                'reserve' => $reserve, 'reserve_used' => $usedReserve, 'left' => count($left), 'left_min' => (int)round($missing), 'new_end' => $newEnd]);
            if ($usedReserve && !$left && !$knapp) self::$warnings[] = ['day' => $usedReserve[0], 'type' => 'reserve', 'text' => 'Der Stoff passt nur mit Reserve-Samstag(en) (' . implode(', ', array_map(fn($d) => (new DateTimeImmutable($d))->format('j.n.'), $usedReserve)) . '). Das Enddatum hält noch.'];
            if ($left) {
                $titles = array_slice(array_unique(array_map(fn($p) => $p['unit']['code'] . ' ' . $p['unit']['title'], $left)), 0, 6);
                self::$warnings[] = ['day' => $lastNew, 'type' => 'zu_voll', 'left' => count($left), 'new_end' => $newEnd,
                    'text' => 'Mit deinen eingetragenen Zeiten passen ' . count($left) . ' Unterkapitel (etwa ' . (int)round($missing) . ' min) nicht mehr bis ' . (new DateTimeImmutable($lastNew))->format('j.n.') . ': ' . implode(', ', $titles) . (count($left) > 6 ? ' …' : '') . '. '
                        . ($newEnd ? 'Bei gleicher Tageszeit wärst du etwa am ' . (new DateTimeImmutable($newEnd))->format('j.n.Y') . ' fertig. ' : '')
                        . 'Optionen: mehr Minuten im Wochenpensum eintragen, einen freien Tag zum Lerntag machen oder – nur mit deiner Bestätigung – Unterkapitel mit Relevanz 1 im Kompaktmodus lernen.'];
            }
            $assigned = [];
            foreach ($res['days'] as $day => $idx) foreach ($idx as $i) $assigned[$day][] = $pieces[$i];
            $subFor = self::subtestsForDays($days);
            for ($d = new DateTimeImmutable($start); $d->format('Y-m-d') <= $s['end']; $d = $d->modify('+1 day')) {
                $day = $d->format('Y-m-d');
                $type = self::dayType($day);
                $avail = max(0, TmsPlan::availOn($day) - ($fixedMin[$day] ?? 0));
                $dayItems = [];
                if ($type === 'lern' && self::imported() && $day <= $lastNew) {
                    $sumMin = 0;
                    foreach ($assigned[$day] ?? [] as $p) {
                        $min = max(5, (int)round($p['est']));
                        Db::run('INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, effort, est_min) VALUES (?,?,?,?,?,?,?,?)',
                            [$day, $p['unit']['id'], $p['part_no'], $p['part_of'], $p['page_from'], $p['page_to'], round($p['effort'], 2), $min]);
                        $dayItems[] = ['type' => 'nw_lernen', 'book' => 'nw', 'minutes' => $min, 'piece' => $p, 'plan_id' => (int)Db::pdo()->lastInsertId()];
                        $sumMin += $min;
                    }
                    $isReserve = in_array($day, $reserve, true);
                    $learnedSoFar = !empty($assigned[$day]) || self::learnedBefore($day);
                    if ($learnedSoFar && empty($fixedKinds[$day]['nw_test'])) { $dayItems[] = ['type' => 'nw_test', 'book' => 'nw', 'minutes' => (int)$s['test_min']]; $sumMin += (int)$s['test_min']; }
                    if (isset($subFor[$day]) && empty($fixedKinds[$day]['nw_untertest'])) {
                        $dayItems[] = ['type' => 'nw_untertest', 'book' => 'nw', 'minutes' => (int)$s['subtest_min'], 'task' => self::subtestTask($subFor[$day])];
                        $sumMin += (int)$s['subtest_min'];
                    }
                    $rest = $avail - $sumMin;
                    if ($sumMin > $avail && $sumMin - $avail <= self::TOLERANCE && !empty($assigned[$day])) {
                        $k = 0; foreach ($dayItems as $i => $x) if ($x['type'] === 'nw_lernen' && $x['minutes'] > $dayItems[$k]['minutes']) $k = $i;
                        $dayItems[$k]['minutes'] -= $sumMin - $avail; $rest = 0;
                    }
                    if ($rest >= 10) $dayItems[] = ['type' => $isReserve && empty($assigned[$day]) ? 'nw_reparatur' : 'nw_reserve', 'book' => 'nw', 'minutes' => $rest, 'spare' => empty($assigned[$day]), 'done_all' => $pieces === []];
                    elseif ($rest > 0 && $dayItems) {
                        $k = count($dayItems) - 1;
                        foreach ($dayItems as $i => $x) if ($x['type'] === 'nw_lernen') $k = $i;
                        $dayItems[$k]['minutes'] += $rest;
                    }
                } elseif (in_array($type, ['sonntag', 'final'], true) && self::imported() && self::learnedBefore($day)) {
                    $len = $type === 'final' ? $avail : min($avail, (int)$s['sunday_min']);
                    if ($len >= 15) $dayItems[] = ['type' => $type === 'final' ? 'nw_final' : 'nw_sonntag', 'book' => 'nw', 'minutes' => $len];
                    elseif ($day > today()) self::$warnings[] = ['day' => $day, 'text' => 'Für den Sonntagstest ist keine Zeit eingetragen (mindestens 15 min, Standard 60 min).'];
                }
                if ($dayItems) {
                    $r = TmsPlan::placeItems($day, $dayItems);
                    $placed += $r['count']; $minutes += $r['minutes'];
                    if ($r['left'] && $day > today()) self::$warnings[] = ['day' => $day, 'text' => count($r['left']) . ' Block/Blöcke passen nicht in deine freien Zeiten (Termine, Training, Schlaf) – Lernfenster erweitern oder Termin verschieben.'];
                }
            }
            Settings::set('tms_conflicts', array_slice(array_merge(self::$warnings, TmsPlan::pendingConflicts()), 0, 30));
            Settings::set('tms_regen_day', today());
            Settings::set('tms_dirty', null);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        $moved = class_exists('Scheduler') && Scheduler::available() ? count(Scheduler::resolveRange($start, (new DateTimeImmutable($start))->modify('+13 days')->format('Y-m-d'), 'Lernplan neu verteilt')) : 0;
        app_log("Lernphase NW neu verteilt ($reason): $placed Blöcke");
        return ['sessions' => $placed, 'minutes' => $minutes, 'conflicts' => count(self::$warnings), 'training_moved' => $moved, 'reason' => $reason, 'phase' => 'NW'];
    }

    // ------------------------------------------------------------------ Wochenpensum (Teil 5)

    /** Lernziele mit Ampel rot/gelb (letzte 6 Antworten je Lernziel) – Grundlage für die Reparaturzeit */
    public static function weakGoals(): array
    {
        if (!Aggregator::hasTable('d3_nw_answers')) return ['rot' => 0, 'gelb' => 0];
        $by = [];
        foreach (Db::all('SELECT goal_id, result FROM d3_nw_answers WHERE goal_id IS NOT NULL ORDER BY id DESC') as $a) {
            if (count($by[$a['goal_id']] ?? []) < 6) $by[$a['goal_id']][] = $a['result'];
        }
        $c = ['rot' => 0, 'gelb' => 0];
        foreach ($by as $ans) { $sc = NwCards::score($ans); if (isset($c[$sc['ampel']])) $c[$sc['ampel']]++; }
        return $c;
    }

    public static function fmtMin(int $m): string
    {
        $h = intdiv($m, 60); $r = $m % 60;
        return $h ? ($h . ' Std' . ($r ? ' ' . $r . ' Min' : '')) : $r . ' Min';
    }

    /**
     * Wochenpensum in Minuten (Mo–Sa, ohne Sonntagstest):
     * Stoff (Soll-Plan der Woche) + 20 min Abschlusstest je Lerntag + ab 11.1. Untertest-Anteil je Lerntag
     * + Reparatur (rote/gelbe Lernziele × 6 min, gedeckelt) + Puffer 8 %. Freie Tage zählen nicht.
     * $soll: optional vorberechneter Soll-Plan (Selbsttest).
     */
    public static function pensum(string $monday, ?array $soll = null, ?array $weak = null): array
    {
        $s = self::settings();
        $mon = (new DateTimeImmutable($monday))->modify('monday this week');
        $from = max($mon->format('Y-m-d'), $s['start'], $soll === null ? today() : '0000-00-00');
        $sat = $mon->modify('+5 days')->format('Y-m-d');
        $days = array_values(array_filter(self::learnDaysBetween($from, min($sat, self::lastNewDay())), fn($d) => $d >= $mon->format('Y-m-d')));
        $soll ??= self::sollPlan(max(today(), $s['start']));
        $stoff = 0.0; $units = [];
        foreach ($days as $d) foreach ($soll['days'][$d] ?? [] as $p) { $stoff += $p['est']; $units[] = ['day' => $d, 'unit_id' => $p['unit']['id'], 'code' => $p['unit']['code'], 'title' => $p['unit']['title'], 'subject' => $p['unit']['subject'], 'min' => (int)round($p['est']), 'part_no' => $p['part_no'], 'part_of' => $p['part_of']]; }
        $nSub = count(array_filter($days, fn($d) => $d >= $s['subtest_from']));
        $weak ??= self::weakGoals();
        $b = [
            'stoff' => (int)round($stoff),
            'tests' => (int)$s['test_min'] * count($days),
            'untertests' => (int)$s['subtest_min'] * $nSub,
            'reparatur' => $days ? min((int)$s['repair_cap'], ($weak['rot'] + $weak['gelb']) * (int)$s['repair_min']) : 0,
        ];
        $b['puffer'] = (int)round(array_sum($b) * (float)$s['pensum_buffer']);
        $total = array_sum($b);
        $labels = ['stoff' => 'Stoff', 'tests' => 'Abschlusstests', 'untertests' => 'Untertests', 'reparatur' => 'Reparatur', 'puffer' => 'Puffer'];
        $text = implode(', ', array_map(fn($k) => $labels[$k] . ' ' . $b[$k] . ' Min', array_keys(array_filter($b, fn($v, $k) => $v > 0 || $k === 'stoff', ARRAY_FILTER_USE_BOTH)))) . ' = ' . $total . ' Min, etwa ' . self::fmtMin($total);
        // Vorschlag Mo–Sa: Stoff des Tages + Test + Untertest + gleicher Anteil von Reparatur und Puffer, auf 5 min gerundet
        $share = $days ? ($b['reparatur'] + $b['puffer']) / count($days) : 0;
        $suggest = [];
        foreach ($days as $d) {
            $m = array_sum(array_map(fn($p) => $p['est'], $soll['days'][$d] ?? [])) + (int)$s['test_min'] + ($d >= $s['subtest_from'] ? (int)$s['subtest_min'] : 0) + $share;
            $suggest[$d] = (int)(ceil($m / 5) * 5);
        }
        return ['monday' => $mon->format('Y-m-d'), 'days' => $days, 'breakdown' => $b, 'total' => $total, 'text' => $text, 'weak' => $weak, 'units' => $units, 'suggest' => $suggest,
            'learn_days' => count($days), 'subtest_days' => $nSub];
    }

    /** Wochenansicht: Pensum, deine Minuten je Tag, Ampel, Defizit (welche Unterkapitel rutschen) und Wirkung aufs Enddatum */
    public static function week(?string $monday = null, ?array $override = null, ?array $soll = null, ?array $weak = null): array
    {
        $monday ??= self::nextPensumMonday();
        $p = self::pensum($monday, $soll, $weak);
        $mon = new DateTimeImmutable($p['monday']);
        $rows = []; $planned = 0;
        for ($i = 0; $i < 7; $i++) {
            $d = $mon->modify("+$i days")->format('Y-m-d');
            $wd = $i + 1;
            $type = self::dayType($d);
            $min = $override !== null && isset($override[$wd]) ? max(0, min(600, (int)$override[$wd])) : TmsPlan::availOn($d);
            $isLearn = in_array($d, $p['days'], true);
            if ($isLearn) $planned += $min;
            $rows[] = ['day' => $d, 'wd' => $wd, 'type' => $type, 'learn' => $isLearn, 'minutes' => $min, 'suggest' => $p['suggest'][$d] ?? null, 'reserve' => in_array($d, self::reserveDays(), true),
                'free_reason' => self::freeDays()[$d]['reason'] ?? null];
        }
        $deficit = max(0, $p['total'] - $planned);
        $ampel = $p['total'] === 0 ? 'grau' : ($planned >= $p['total'] ? 'gruen' : ($planned >= 0.9 * $p['total'] ? 'gelb' : 'rot'));
        // Stoff, der bei zu wenig Zeit in die nächste Woche rutscht (von hinten)
        $slip = []; $acc = 0;
        if ($deficit > 0) foreach (array_reverse($p['units']) as $u) { if ($acc >= $deficit) break; $slip[] = $u; $acc += $u['min']; }
        $endNote = 'Enddatum ' . (new DateTimeImmutable(self::lastNewDay()))->format('j.n.') . ' hält.';
        if ($deficit > 0) {
            $resLeft = array_values(array_filter(self::reserveDays(), fn($d) => $d > $p['monday']));
            $last = (array)Settings::get('nw_last', []);
            if ($resLeft) $endNote = 'Das fängt der nächste Reserve-Samstag (' . (new DateTimeImmutable($resLeft[0]))->format('j.n.') . ') auf, das Enddatum hält – aber die Reserve ist dann verbraucht.';
            else $endNote = 'Es ist keine Reserve mehr übrig. Das Ende verschiebt sich dann etwa auf ' . (new DateTimeImmutable(self::estimateEnd($deficit, max(1, $planned / max(1, count($p['days'])) - 45)) ?? self::lastNewDay()))->format('j.n.') . '.';
        }
        $saved = self::available() && Aggregator::hasTable('d3_nw_weeks') ? Db::one('SELECT * FROM d3_nw_weeks WHERE monday = ?', [$p['monday']]) : null;
        return $p + ['rows' => $rows, 'planned' => $planned, 'deficit' => $deficit, 'ampel' => $ampel, 'slip' => array_reverse($slip), 'end_note' => $endNote,
            'accepted_at' => $saved['accepted_at'] ?? null, 'planned_text' => self::fmtMin($planned), 'total_text' => self::fmtMin($p['total'])];
    }

    /** Welche Woche gerade dran ist: ab Sonntag die kommende, sonst die laufende */
    public static function nextPensumMonday(): string
    {
        $t = new DateTimeImmutable(max(today(), self::settings()['start']));
        return ((int)$t->format('N') === 7 ? $t->modify('+1 day') : $t->modify('monday this week'))->format('Y-m-d');
    }

    /** Deine Minuten je Tag übernehmen (Mo–Sa; Sonntag bleibt) → Plan wird neu verteilt */
    public static function acceptWeek(string $monday, array $minutes): array
    {
        $mon = (new DateTimeImmutable($monday))->modify('monday this week');
        $avail = [];
        for ($wd = 1; $wd <= 7; $wd++) {
            $d = $mon->modify('+' . ($wd - 1) . ' days')->format('Y-m-d');
            $avail[$wd] = isset($minutes[$wd]) && $wd <= 6 ? max(0, min(600, (int)$minutes[$wd])) : TmsPlan::availOn($d);
        }
        $w = self::week($mon->format('Y-m-d'), $avail);
        TmsPlan::setWeekAvail($mon->format('Y-m-d'), $avail);
        Db::run('INSERT INTO d3_nw_weeks (monday, minutes_total, minutes_planned, breakdown_json, accepted_at) VALUES (?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE minutes_total = VALUES(minutes_total), minutes_planned = VALUES(minutes_planned), breakdown_json = VALUES(breakdown_json), accepted_at = NOW()',
            [$mon->format('Y-m-d'), $w['total'], $w['planned'], json_encode(['breakdown' => $w['breakdown'], 'avail' => $avail], JSON_UNESCAPED_UNICODE)]);
        TmsPlan::markDirty('Wochenpensum übernommen');
        return self::week($mon->format('Y-m-d'));
    }

    /** Gibt es bis zu diesem Tag schon gelernten (oder geplanten) Stoff für einen Test? */
    private static function learnedBefore(string $day): bool
    {
        return (int)Db::value("SELECT COUNT(*) FROM d3_nw_units WHERE active = 1 AND status IN ('gelernt','teil')") > 0
            || (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE day < ? AND status <> 'verpasst'", [$day]) > 0;
    }

    public static function warnings(): array
    {
        return self::$warnings;
    }

    // ------------------------------------------------------------------ Abschluss eines Lernblocks

    /** „Erledigt“ für einen Unterkapitel-Block: gelernt bis Seite → Status, Neuplanung bei Rest, Kalibrierung */
    public static function completeBlock(array $session, array $in, int $used): array
    {
        $ref = $session['ref'] ?? [];
        $uid = (int)($ref['unit_id'] ?? 0);
        $u = $uid ? self::unit($uid) : null;
        if (!$u) throw new InvalidArgumentException('Unterkapitel nicht gefunden (wurde der Lernplan neu importiert?).');
        $pf = (int)($ref['page_from'] ?? $u['page_from']); $pt = (int)($ref['page_to'] ?? $u['page_to']);
        $upTo = isset($in['read_to']) && $in['read_to'] !== '' ? (int)$in['read_to'] : $pt;
        if ($upTo < $pf - 1 || $upTo > $pt) throw new InvalidArgumentException("Seite muss zwischen " . ($pf - 1) . " und $pt liegen.");
        $done = max((int)($u['pages_done_to'] ?? 0), $upTo);
        $full = $done >= $u['page_to'];
        Db::run('UPDATE d3_nw_units SET pages_done_to = ?, status = ?, learned_at = IF(? = 1, COALESCE(learned_at, NOW()), learned_at) WHERE id = ?', [$done, $full ? 'gelernt' : ($done >= $u['page_from'] ? 'teil' : 'offen'), (int)$full, $uid]);
        if (isset($ref['plan_id'])) Db::run("UPDATE d3_nw_plan SET status = 'erledigt' WHERE id = ?", [(int)$ref['plan_id']]);
        // gelernt erst, wenn auch alle Lernziele eine bestandene Abfrage haben (Teil g)
        $unitStatus = class_exists('NwCards') && Aggregator::hasTable('d3_nw_cards') ? NwCards::refreshUnit($uid) : ($full ? 'gelernt' : 'teil');
        // Kalibrierung je Fach: echte Minuten je Aufwandsseite (gleitender Mittelwert, Ausreißer gekappt, wirkt ab 3 Blöcken)
        $eff = (float)($ref['effort'] ?? 0);
        if ($eff > 0 && $upTo >= $pt && $used > 0) self::addSample((string)$u['skey'], $used / $eff);
        return ['read_to' => $upTo, 'pages' => max(0, $upTo - $pf + 1), 'unit_status' => $unitStatus, 'replan' => !$full];
    }

    /** Fehlendes Seitenende von Hand eintragen (die App rät nicht) */
    public static function setUnitEnd(int $unitId, int $pageTo): array
    {
        $u = Db::one('SELECT id, page_from FROM d3_nw_units WHERE id = ?', [$unitId]);
        if (!$u) throw new InvalidArgumentException('Unterkapitel nicht gefunden.');
        if ($pageTo < (int)$u['page_from'] || $pageTo > 2000) throw new InvalidArgumentException('Das Ende muss auf oder nach S. ' . $u['page_from'] . ' liegen.');
        $next = Db::one('SELECT n.page_from, n.title FROM d3_nw_units n JOIN d3_nw_units u ON u.chapter_id = n.chapter_id WHERE u.id = ? AND n.sort > u.sort AND n.active = 1 ORDER BY n.sort LIMIT 1', [$unitId]);
        if ($next && $pageTo >= (int)$next['page_from']) throw new InvalidArgumentException('Überschneidet sich mit „' . $next['title'] . '“ (beginnt S. ' . $next['page_from'] . ').');
        Db::run('UPDATE d3_nw_units SET page_to = ?, end_missing = 0 WHERE id = ?', [$pageTo, $unitId]);
        TmsPlan::markDirty('Seitenende eingetragen');
        return self::unit($unitId);
    }

    /** Kompaktmodus für ein Unterkapitel (nur nach deiner Bestätigung, nur Relevanz 1 empfohlen) */
    public static function setCompact(int $unitId, bool $on): void
    {
        Db::run('UPDATE d3_nw_units SET compact = ? WHERE id = ?', [(int)$on, $unitId]);
        TmsPlan::markDirty($on ? 'Kompaktmodus eingeschaltet' : 'Kompaktmodus ausgeschaltet');
    }

    public static function setChapterRelevance(int $chapterId, ?int $rel, string $src = 'bestaetigt'): void
    {
        if ($rel !== null && !in_array($rel, [1, 2, 3], true)) throw new InvalidArgumentException('Relevanz 1, 2 oder 3.');
        Db::run('UPDATE d3_nw_chapters SET relevance = ?, relevance_src = ? WHERE id = ?', [$rel, $rel === null ? '' : $src, $chapterId]);
        TmsPlan::markDirty('Relevanz geändert');
    }

    // ------------------------------------------------------------------ Übersicht

    public static function overview(): array
    {
        $s = self::settings();
        $imported = self::imported();
        $units = $imported ? self::units() : [];
        $pagesTotal = array_sum(array_column($units, 'pages'));
        $pagesDone = 0; $unitsDone = 0;
        foreach ($units as $u) {
            if ($u['status'] === 'gelernt') { $pagesDone += $u['pages']; $unitsDone++; }
            elseif ($u['pages_done_to'] !== null) $pagesDone += max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1);
        }
        $from = max(today(), $s['start']);
        $count = self::countDays($from);
        $lastNew = (new DateTimeImmutable($s['end']))->modify('-1 day')->format('Y-m-d');
        $remDays = count(array_filter($count['lern_days'], fn($d) => $d <= $lastNew));
        $plan = [];
        foreach (Db::all('SELECT p.*, u.title, u.unit_nr, s.name subject, c.nr chapter_nr FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.day >= ? ORDER BY p.day, p.id', [$s['start']]) as $p) {
            $plan[$p['day']][] = ['unit_id' => (int)$p['unit_id'], 'title' => $p['title'], 'code' => trim((string)$p['chapter_nr']) . ($p['unit_nr'] !== null ? '.' . (int)$p['unit_nr'] : ''), 'subject' => $p['subject'], 'chapter_nr' => $p['chapter_nr'], 'part_no' => (int)$p['part_no'], 'part_of' => (int)$p['part_of'],
                'page_from' => (int)$p['page_from'], 'page_to' => (int)$p['page_to'], 'est_min' => (int)$p['est_min'], 'status' => $p['status']];
        }
        $futurePlanned = array_filter(array_keys($plan), fn($d) => $d >= $from);
        $lastPlanned = $futurePlanned ? max($futurePlanned) : null;
        $spare = $lastPlanned ? count(array_filter($count['lern_days'], fn($d) => $d > $lastPlanned && $d <= $lastNew)) : $remDays;
        $remPages = $pagesTotal - $pagesDone;
        $last = Settings::get('nw_last', null);
        $reserve = self::reserveDays();
        $week = null;
        if ($imported) { try { $w = self::week(); $week = ['monday' => $w['monday'], 'total' => $w['total'], 'planned' => $w['planned'], 'ampel' => $w['ampel'], 'text' => $w['text'], 'accepted_at' => $w['accepted_at'], 'deficit' => $w['deficit']]; } catch (Throwable $e) { app_log('Wochenpensum: ' . $e->getMessage()); } }
        $missingEnd = $imported ? array_values(array_map(fn($u) => ['id' => $u['id'], 'code' => $u['code'], 'title' => $u['title'], 'subject' => $u['subject'], 'page_from' => $u['page_from']], array_filter($units, fn($u) => $u['end_missing']))) : [];
        $relUnknown = $imported ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_chapters c WHERE c.relevance IS NULL AND EXISTS (SELECT 1 FROM d3_nw_units u WHERE u.chapter_id = c.id AND u.active = 1)') : 0;
        return [
            'enabled' => self::enabled(), 'imported' => $imported, 'settings' => $s, 'today' => today(),
            'days' => ['total' => self::countDays($s['start']), 'remaining_learn' => $remDays, 'spare_days' => count(array_filter($reserve, fn($d) => $d >= $from)), 'reserve' => $reserve, 'last_new' => $lastNew],
            'week' => $week, 'missing_end' => $missingEnd, 'reserve_used' => $last['reserve_used'] ?? [], 'new_end' => $last['new_end'] ?? null,
            'progress' => ['pages_total' => $pagesTotal, 'pages_done' => $pagesDone, 'units_total' => count($units), 'units_done' => $unitsDone,
                'pages_per_day' => $remDays ? round($remPages / $remDays, 1) : null],
            'subjects' => array_map(function ($sub) use ($units) {
                $mine = array_values(array_filter($units, fn($u) => $u['subject_id'] === (int)$sub['id']));
                return ['id' => (int)$sub['id'], 'name' => $sub['name'], 'book' => $sub['book'], 'phase' => $sub['phase'] ?? 'NW', 'factor' => self::factorFor($sub), 'units' => count($mine),
                    'pages' => array_sum(array_column($mine, 'pages')), 'done' => count(array_filter($mine, fn($u) => $u['status'] === 'gelernt'))];
            }, $imported ? self::subjects() : []),
            'plan' => $plan, 'last_run' => $last, 'load_ratio' => $last['ratio'] ?? null,
            'free_days' => array_values(self::freeDays()), 'upload' => self::uploadLimit(), 'relevance_unknown' => $relUnknown,
            'today_plan' => $plan[today()] ?? [], 'warnings' => TmsPlan::conflicts(),
        ];
    }
}
