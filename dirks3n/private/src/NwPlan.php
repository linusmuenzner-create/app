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
        'start' => '2026-12-17', 'end' => '2027-03-14', 'buffer' => 0.92, 'min_per_page' => 4.0, 'test_min' => 20,
        'reserve_days' => 3, 'subtest_min' => 25, 'subtest_from' => '2027-01-18', 'repair_min' => 6, 'repair_cap' => 120, 'pensum_buffer' => 0.08, 'sunday_min' => 60,
        'rel_factor' => [1 => 0.9, 2 => 1.0, 3 => 1.1], 'factors' => [], 'order' => [], 'upload_limit' => null,
        'keep_photos' => 'bis_pruefung', 'free_tier_ok' => false, 'split_min' => 75,
        // Update 13: Phase 1 nur Chemie bis Sa 16.1., Phase 2 Rest NW + andere Untertests 18.1.–13.3., Phase 3 Üben 14.3.–7.5., TMSnat Sa 8.5.2027
        'phase1_end' => '2027-01-16', 'phase1_skeys' => ['chem'], 'practice_end' => '2027-05-07', 'exam' => '2027-05-08', 'day_cap' => 150, 'backlog_max' => 0.15,
        // Update 17 Lernphase: neuer Plan ab Mo 4.1.2027 (Stichtag), lernfreie Woche 31.12.–3.1., Puffer je Woche, Phase 2 verzahnt, Phase 3 Üben
        'switch_day' => '2027-01-04', 'pause_from' => '2026-12-31', 'pause_to' => '2027-01-03', 'buffer_min' => 60, 'buffer_wd' => 6, 'interleave' => true,
        'pensum_from' => '2027-01-10', 'light_from' => '2027-05-03', 'light_factor' => 0.5, 'wdh_min' => 30, 'subtest_rating' => [],
    ];
    /** Feste Teilungsregel: Grundaufwand = Seiten × Fachfaktor × 4 min (nie kalibriert, nie abhängig von Tageszeiten oder Datum) */
    public const SPLIT_MPP = 4.0;
    /** Fachfaktoren nach Fachname (konfigurierbar) */
    /** Toleranz: so viele Minuten darf ein Lerntag über deiner eingetragenen Zeit liegen, bevor Unterkapitel geteilt werden */
    public const TOLERANCE = 10;
    public const FACTOR_GUESS = ['bio' => 1.0, 'chem' => 1.15, 'phys' => 1.25, 'math' => 1.2];
    public const FREE_SEED = [
        ['2026-12-24', 'Heiligabend', 'optional', 1], ['2026-12-25', '1. Weihnachtstag', 'feiertag', 1], ['2026-12-26', '2. Weihnachtstag', 'feiertag', 1],
        ['2026-12-31', 'Silvester', 'optional', 1], ['2027-01-01', 'Neujahr', 'feiertag', 1], ['2027-01-06', 'Heilige Drei Könige', 'feiertag', 1],
        ['2027-03-26', 'Karfreitag', 'feiertag', 1], ['2027-03-29', 'Ostermontag', 'feiertag', 1], ['2027-05-01', 'Tag der Arbeit', 'feiertag', 1],
    ];
    public const KINDS = ['nw_lernen' => 'Unterkapitel lernen', 'nw_test' => 'Abschlusstest 20 min', 'nw_reserve' => 'Reserve', 'nw_sonntag' => 'Sonntagstest', 'nw_final' => 'Großer Abschlusstest',
        'nw_untertest' => 'Andere Untertests', 'nw_reparatur' => 'Reparatur', 'nw_puffer' => 'Puffer', 'nw_wdh' => 'Wiederholung', 'nw_probe' => 'Probetest'];
    /** Alte Standardwerte (Update 11, erste Fassung) – werden bei Migration 13 auf die neuen Daten umgestellt */
    private const OLD_DEFAULTS = ['start' => '2026-12-16', 'end' => '2027-01-31'];

    private static ?array $freeCache = null;
    /** true: „Neu verteilen“ von dir – komplett neu verteilen statt den bisherigen Plan zu behalten */
    public static bool $fresh = false;
    /** Sekunden, die eine Neuplanung auf eine laufende wartet */
    public static int $lockWait = 30;
    private static array $warnings = [];

    /**
     * Update 17 Lernphase: gelten die neuen Planregeln (Puffer, Verzahnung, Phase 3, Probetests) für diesen Tag?
     * Ab dem Stichtag automatisch; vorher nur, wenn du den Planwechsel in der App übernommen hast.
     */
    public static function newRules(?string $day = null): bool
    {
        $s = self::settings();
        if (empty($s['switch_day'])) return false;
        if ($day !== null && $day < $s['switch_day']) return false;
        return today() >= $s['switch_day'] || (class_exists('LernPhase') && LernPhase::applied());
    }

    /** Ist das ein Tag der lernfreien Woche (Phase 0)? */
    public static function isPause(string $day): bool
    {
        $s = self::settings();
        return !empty($s['pause_from']) && $day >= $s['pause_from'] && $day <= (string)$s['pause_to'];
    }

    public static function resetCache(): void
    {
        self::$freeCache = null;
    }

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
        if (isset($in['split_min'])) $s['split_min'] = max(30, min(240, (int)$in['split_min']));
        // Update 13: Phasen-Daten, Obergrenze je Tag (alles Konfiguration, nie fest im Code)
        foreach (['phase1_end', 'practice_end', 'exam'] as $k) if (isset($in[$k])) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in[$k])) throw new InvalidArgumentException('Datum ungültig.');
            $s[$k] = (string)$in[$k];
        }
        if (isset($in['phase2_end'])) {   // letzter Tag mit neuem Stoff in Phase 2 → Abschlusstest am Tag danach
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['phase2_end'])) throw new InvalidArgumentException('Datum ungültig.');
            $s['end'] = (new DateTimeImmutable((string)$in['phase2_end']))->modify('+1 day')->format('Y-m-d');
        }
        if (isset($in['day_cap'])) $s['day_cap'] = max(0, min(480, (int)$in['day_cap']));
        if (isset($in['subtest_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['subtest_from'])) $s['subtest_from'] = (string)$in['subtest_from'];
        // Update 17 Lernphase
        if (isset($in['switch_day'])) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['switch_day'])) throw new InvalidArgumentException('Stichtag ungültig.');
            $s['switch_day'] = (string)$in['switch_day'];
        }
        if (isset($in['buffer_min'])) $s['buffer_min'] = max(0, min(180, (int)$in['buffer_min']));
        if (isset($in['buffer_wd'])) $s['buffer_wd'] = max(1, min(6, (int)$in['buffer_wd']));
        if (isset($in['interleave'])) $s['interleave'] = (bool)$in['interleave'];
        if (isset($in['wdh_min'])) $s['wdh_min'] = max(0, min(120, (int)$in['wdh_min']));
        if (isset($in['subtest_rating'])) foreach ((array)$in['subtest_rating'] as $k => $v) if (isset(Tms::SUBTESTS[$k]) && $k !== 'nw') {
            if ($v === '' || $v === null || (int)$v === 0) unset($s['subtest_rating'][$k]);   // leer = keine Einschätzung
            else $s['subtest_rating'][$k] = max(1, min(5, (int)$v));
        }
        $chk = array_replace(self::DEFAULTS, $s);
        if (!empty($chk['phase1_end']) && !($chk['start'] <= $chk['phase1_end'] && $chk['phase1_end'] < $chk['end'] && $chk['end'] <= $chk['practice_end'] && $chk['practice_end'] < $chk['exam']))
            throw new InvalidArgumentException('Die Reihenfolge stimmt nicht: Start ≤ Ende Phase 1 < Ende Phase 2 ≤ Ende Üben < Prüfung.');
        $old = (array)Settings::get('nw', []);
        Settings::set('nw', $s);
        $diff = [];
        foreach (['start', 'phase1_end', 'end', 'practice_end', 'exam', 'day_cap', 'subtest_from'] as $k) if (($old[$k] ?? self::DEFAULTS[$k] ?? null) !== ($s[$k] ?? self::DEFAULTS[$k] ?? null)) $diff[] = $k . ': ' . ($old[$k] ?? self::DEFAULTS[$k] ?? '–') . ' → ' . ($s[$k] ?? '–');
        TmsPlan::markDirty($diff ? 'Lernphasen geändert (' . implode(', ', $diff) . ')' : 'Lernphase-Einstellungen geändert');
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
        if ($day < $s['start']) return 'aus';
        if ($day > $s['end']) {
            // Update 17 Lernphase: Phase 3 (Üben) bis practice_end, dann der Testtag
            if (!self::newRules($day)) return 'aus';
            if ($day === $s['exam']) return 'pruefung';
            if ($day > $s['practice_end']) return 'aus';
            if (self::isFree($day)) return 'frei';
            return (int)(new DateTimeImmutable($day))->format('N') === 7 ? 'sonntag' : 'ueben';
        }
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
        // Update 13: Fächer der Phase 1 (Chemie) zuerst, dann die eingestellte Fach-Reihenfolge, dann Buchreihenfolge
        usort($rows, fn($a, $b) => self::phaseOfUnit($a) <=> self::phaseOfUnit($b) ?: ($rank[(int)$a['subject_id']] ?? 99) <=> ($rank[(int)$b['subject_id']] ?? 99) ?: (int)$a['sort'] <=> (int)$b['sort'] ?: (int)$a['id'] <=> (int)$b['id']);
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

    /** Update 13: Median der letzten 8 Messungen je Fach (Ausreißer zählen so nicht), Ergebnis 2–10 min je Seite */
    public static function calibrate(array $samples, float $default = 4.0): array
    {
        $x = array_slice(array_values(array_map('floatval', $samples)), -8);
        if (!$x) return ['mpp' => $default, 'n' => 0];
        sort($x);
        $n = count($x);
        $med = $n % 2 ? $x[intdiv($n, 2)] : ($x[$n / 2 - 1] + $x[$n / 2]) / 2;
        return ['mpp' => round(max(2.0, min(10.0, $med)), 2), 'n' => count($samples)];
    }

    // ------------------------------------------------------------------ Phasen (Update 13)

    /** Phase eines Tages: 1 = nur Chemie (bis phase1_end), 2 = Rest NW; 0 = Phasen aus */
    public static function phaseOfDay(string $day): int
    {
        $e = self::settings()['phase1_end'] ?? null;
        return $e ? ($day <= $e ? 1 : 2) : 0;
    }

    /** Phase eines Unterkapitels nach Fach (Chemie = 1, sonst 2) */
    public static function phaseOfUnit(array $u): int
    {
        $s = self::settings();
        if (empty($s['phase1_end'])) return 0;
        $k = (string)($u['skey'] ?? '');
        foreach ((array)$s['phase1_skeys'] as $p) if ($p !== '' && str_starts_with($k, (string)$p)) return 1;   // „chem“ trifft „chemie“
        return 2;
    }

    /** Phase eines Stücks ab einem Planungsstart: Chemie, die nach Phase 1 noch offen ist, wird in Phase 2 zuerst nachgeholt */
    public static function phaseOfPiece(array $p, string $start): int
    {
        $u = self::phaseOfUnit($p['unit']);
        return $u === 0 ? 0 : max($u, self::phaseOfDay($start));
    }

    /** Verteilung je Phase getrennt: Chemie nur auf Tage bis 16.1., der Rest erst ab 18.1. (Items mit 'ph') */
    public static function partitionPhased(array $items, array $caps): array
    {
        $groups = [];
        foreach ($items as $i => $it) $groups[(int)($it['ph'] ?? 0)][] = $i;
        if (count($groups) <= 1 && array_key_first($groups) === 0) return self::partition($items, $caps);
        $out = ['days' => [], 'ratio' => 0.0, 'ok' => true, 'groups' => []];
        ksort($groups);
        foreach ($groups as $ph => $idx) {
            $c = $ph === 0 ? $caps : array_filter($caps, fn($d) => self::phaseOfDay((string)$d) === $ph, ARRAY_FILTER_USE_KEY);
            $r = self::partition(array_map(fn($i) => $items[$i], $idx), $c);
            $out['groups'][$ph] = ['ok' => $r['ok'], 'ratio' => $r['ratio']];
            if (!$r['days']) return ['days' => [], 'ratio' => INF, 'ok' => false, 'groups' => $out['groups']];
            foreach ($r['days'] as $d => $list) foreach ($list as $j) $out['days'][$d][] = $idx[$j];
            $out['ratio'] = max($out['ratio'], $r['ratio']);
            $out['ok'] = $out['ok'] && $r['ok'];
        }
        ksort($out['days']);
        return $out;
    }

    /** Wie fillAt, aber je Phase. Rückgabe [Zuordnung, Liste der untergebrachten Indizes] */
    public static function fillPhased(array $items, array $caps, float $r): array
    {
        $groups = [];
        foreach ($items as $i => $it) $groups[(int)($it['ph'] ?? 0)][] = $i;
        ksort($groups);
        $out = []; $placed = [];
        foreach ($groups as $ph => $idx) {
            $c = $ph === 0 ? $caps : array_filter($caps, fn($d) => self::phaseOfDay((string)$d) === $ph, ARRAY_FILTER_USE_KEY);
            // Tage, die schon belegt sind, nicht doppelt füllen
            [$as, $n] = self::fillAt(array_map(fn($i) => $items[$i], $idx), $c, $r);
            foreach ($as as $d => $list) foreach ($list as $j) $out[$d][] = $idx[$j];
            for ($j = 0; $j < $n; $j++) $placed[] = $idx[$j];
        }
        ksort($out);
        return [$out, $placed];
    }

    /** Phasen für Plan-Ansicht und Einstellungen: Zeiträume, Lerntage, Sonntage, Seiten offen/erledigt, Pensum je Lerntag (aus der DB gerechnet) */
    public static function phases(?string $today = null): array
    {
        $s = self::settings();
        $today ??= today();
        $units = self::units();
        $from = max($today, $s['start']);
        $defs = [
            1 => ['name' => 'Phase 1: Chemie', 'from' => $s['start'], 'to' => $s['phase1_end'] ?: self::lastNewDay()],
            2 => ['name' => 'Phase 2: Rest NW und andere Untertests', 'from' => (new DateTimeImmutable($s['phase1_end'] ?: $s['start']))->modify('+2 days')->format('Y-m-d'), 'to' => self::lastNewDay()],
            3 => ['name' => 'Phase 3: Üben und Wiederholen', 'from' => self::newRules($s['end']) ? (new DateTimeImmutable($s['end']))->modify('+1 day')->format('Y-m-d') : $s['end'], 'to' => $s['practice_end']],
        ];
        $out = [];
        foreach ($defs as $no => $d) {
            $days = 0; $sun = 0; $left = 0;
            for ($x = new DateTimeImmutable($d['from']); $x->format('Y-m-d') <= $d['to']; $x = $x->modify('+1 day')) {
                $day = $x->format('Y-m-d');
                if (self::isFree($day)) continue;
                if ($x->format('N') === '7') $sun++; else { $days++; if ($day >= $from) $left++; }
            }
            $mine = $no === 3 ? [] : array_filter($units, fn($u) => self::phaseOfUnit($u) === $no || (empty($s['phase1_end']) && $no === 1));
            $pages = array_sum(array_map(fn($u) => $u['pages'], $mine));
            $done = 0; $openMin = 0.0;
            foreach ($mine as $u) {
                $dp = $u['status'] === 'gelernt' ? $u['pages'] : ($u['pages_done_to'] !== null ? max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1) : 0);
                $done += $dp;
                $openMin += ($u['pages'] - $dp) * ($u['effort'] / max(1, $u['pages'])) * self::mppFor($u['skey']);
            }
            $out[] = $d + ['no' => $no, 'learn_days' => $days, 'sundays' => $sun, 'days_left' => $left, 'pages' => $pages, 'pages_done' => $done, 'pages_open' => $pages - $done,
                'pages_per_day' => $left > 0 ? round(($pages - $done) / $left, 1) : null, 'min_per_day' => $left > 0 ? (int)round($openMin / $left) : null,
                'subjects' => array_values(array_unique(array_map(fn($u) => $u['subject'], $mine))), 'active' => $today >= $d['from'] && $today <= $d['to']];
        }
        if (self::newRules($s['start']) && !empty($s['pause_from'])) {
            $free = []; for ($x = new DateTimeImmutable($s['pause_from']); $x->format('Y-m-d') <= $s['pause_to']; $x = $x->modify('+1 day')) $free[] = $x->format('Y-m-d');
            array_unshift($out, ['no' => 0, 'name' => 'Phase 0: Lernfreie Woche', 'from' => $s['pause_from'], 'to' => $s['pause_to'], 'learn_days' => 0, 'sundays' => 0, 'days_left' => 0, 'pages' => 0, 'pages_done' => 0, 'pages_open' => 0,
                'pages_per_day' => null, 'min_per_day' => null, 'subjects' => [], 'active' => $today >= $s['pause_from'] && $today <= $s['pause_to'], 'free' => $free]);
        }
        return ['phases' => $out, 'exam' => $s['exam'], 'day_cap' => (int)$s['day_cap'], 'settings' => ['phase1_end' => $s['phase1_end'], 'practice_end' => $s['practice_end'], 'end' => $s['end'], 'start' => $s['start']], 'mpp' => self::mppFor(), 'mpp_by_subject' => array_map(fn($x) => $x['mpp'] ?? null, (array)(((array)Settings::get('nw_mpp_cal', []))['subjects'] ?? []))];
    }

    /** Tageszeit fürs Lernen, gedeckelt auf day_cap (Standard 150 min) */
    public static function availCapped(string $day): int
    {
        $cap = (int)(self::settings()['day_cap'] ?? 0);
        $a = TmsPlan::availOn($day);
        return $cap > 0 ? min($a, $cap) : $a;
    }

    /** Untertest-Anteil an diesem Tag? (ab 11.1., jeder Lerntag) */
    public static function subtestOn(string $day): bool
    {
        return $day >= self::settings()['subtest_from'] && in_array(self::dayType($day), ['lern', 'ueben'], true);
    }

    /** Feste Zeit für neuen Stoff an einem Lerntag = eingetragene Minuten − Abschlusstest − Untertest-Anteil */
    public static function contentCap(string $day): int
    {
        $s = self::settings();
        return max(0, self::availCapped($day) - (int)$s['test_min'] - (self::subtestOn($day) ? (int)$s['subtest_min'] : 0) - self::bufferOn($day));
    }

    /**
     * Update 17 Lernphase: Pufferblock je Woche (Standard 60 min am Samstag). Ist der Samstag frei, nimmt der letzte Lerntag der Woche den Puffer.
     * Gibt die Minuten zurück (0 = kein Puffertag).
     */
    public static function bufferOn(string $day): int
    {
        $s = self::settings();
        if ((int)$s['buffer_min'] <= 0 || !self::newRules($day) || self::dayType($day) !== 'lern' || $day > self::lastNewDay()) return 0;
        $mon = (new DateTimeImmutable($day))->modify('monday this week');
        $pick = null; $last = null;
        for ($i = 0; $i < 6; $i++) {
            $d = $mon->modify("+$i days")->format('Y-m-d');
            if ($d < $s['start'] || $d > self::lastNewDay() || self::dayType($d) !== 'lern') continue;
            $last = $d;
            if ($i + 1 === (int)$s['buffer_wd']) $pick = $d;
        }
        return ($pick ?? $last) === $day ? (int)$s['buffer_min'] : 0;
    }

    /**
     * Update 17 Lernphase: Phase 2 verzahnt (Biologie, Mathematik, Physik im Wechsel). Innerhalb eines Fachs bleibt die Buchreihenfolge;
     * zwischen den Fächern entscheidet der Fortschritt im Fach (Anteil am Fach-Aufwand), so dass alle Fächer etwa gleichmäßig vorankommen.
     * Phase 1 (Chemie) und alles ohne Phase bleiben in der bisherigen Reihenfolge vorne. Deterministisch.
     */
    public static function orderPieces(array $pieces): array
    {
        $s = self::settings();
        if (empty($s['interleave']) || empty($s['phase1_end']) || !self::newRules($s['switch_day'] ?? null)) return $pieces;
        // feste Schlüssel aus dem ganzen Stoff (auch Erledigtes), damit sich die Reihenfolge durch Fortschritt oder Kalibrierung nicht verschiebt
        $cum = []; $tot = []; $rank = [];
        foreach (self::units() as $u) {
            if (self::phaseOfUnit($u) !== 2) continue;
            $sid = (int)$u['subject_id'];
            $rank[$sid] ??= count($rank);
            $cum[(int)$u['id']] = $tot[$sid] ?? 0.0;
            $tot[$sid] = ($tot[$sid] ?? 0.0) + (float)$u['effort'];
        }
        if (count($tot) < 2) return $pieces;
        $front = []; $keyed = [];
        foreach ($pieces as $i => $p) {
            $u = $p['unit']; $sid = (int)$u['subject_id']; $uid = (int)$u['id'];
            if (self::phaseOfUnit($u) !== 2 || !isset($cum[$uid])) { $front[] = $p; continue; }
            $per = (float)$u['effort'] / max(1, (int)$u['pages']);
            $pf = (int)($p['part_from'] ?? $p['page_from']);
            $mid = $cum[$uid] + $per * ($pf - (int)$u['page_from']) + $per * ((int)$p['page_to'] - $pf + 1) / 2;
            $keyed[] = [$mid / max(1e-9, $tot[$sid]), $rank[$sid], $i, $p];
        }
        usort($keyed, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1] ?: $a[2] <=> $b[2]);
        return array_merge($front, array_map(fn($k) => $k[3], $keyed));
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
        $pieces = self::orderPieces(self::pieces($units ?? self::units(), 100000));
        $p = self::partitionPhased(array_map(fn($x) => ['est' => $x['est'], 'ph' => self::phaseOfPiece($x, $from)], $pieces), array_fill_keys($days, 1.0));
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
        // Update 17: Größe des Untertests (Aufgaben) und deine Selbsteinschätzung 1–5 (1 = schwach → öfter zuerst, 5 = stark → später); ohne Einschätzung Faktor 1
        $rate = (array)(self::settings()['subtest_rating'] ?? []);
        $avg = array_sum(array_map(fn($k) => (int)Tms::SUBTESTS[$k][2], $keys)) / max(1, count($keys));
        foreach ($keys as $k) $need[$k] *= ((int)Tms::SUBTESTS[$k][2] / max(1, $avg)) * (isset($rate[$k]) ? (6 - (int)$rate[$k]) / 3 : 1.0);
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
        $today = $from ?? today();
        $start = $from !== null ? max($from, $s['start']) : max(today(), $s['start']);   // $from nur für den Selbsttest
        if ($from === null && $start === today()) {
            $w = TmsPlan::windowOn($start);
            $endMin = (int)substr($w[1], 0, 2) * 60 + (int)substr($w[1], 3, 2);
            if ((int)now()->format('G') * 60 + (int)now()->format('i') > $endMin - 45) $start = (new DateTimeImmutable($start))->modify('+1 day')->format('Y-m-d');
        }
        $placed = 0; $minutes = 0;
        $useParts = self::partsReady();
        // nur eine Neuplanung gleichzeitig (Cron und Öffnen der App können sich sonst überschneiden)
        $locked = (int)Db::value('SELECT GET_LOCK(?, ?)', ['d3_nw_generate', self::$lockWait]) === 1;
        if (!$locked) throw new RuntimeException('Der Plan wird gerade schon neu verteilt – bitte gleich noch einmal öffnen.');
        Db::begin();
        try {
            if ($useParts) self::ensureParts();
            Db::run("UPDATE d3_tms_sessions SET status = 'verpasst' WHERE day < ? AND status = 'geplant'", [today()]);
            Db::run("UPDATE d3_nw_plan SET status = 'verpasst' WHERE day < ? AND status = 'geplant'", [today()]);
            // Was bleibt, wie es ist: selbst verschobene (fix), erledigte, im Rückstand und heute schon Geplantes vor dem Planungsstart.
            // Erkannt wird ein Teil über seine feste ID (part_id) – nie über die Teilnummer.
            $fixedParts = []; $fixedMin = []; $fixedKinds = []; $keepPlan = [];
            // Update 17 Lernphase: was vor dem Start ab der lernfreien Woche automatisch geplant war, wird gleich entfernt – nicht festhalten
            $clearFrom = self::newRules($s['start']) && !empty($s['pause_from']) && $s['pause_from'] > today() ? $s['pause_from'] : today();
            foreach (Db::all("SELECT id, day, minutes, kind, status, fix, ref_json FROM d3_tms_sessions WHERE day >= ? AND (fix = 1 OR status IN ('erledigt','rueckstand') OR (status = 'geplant' AND day < ?)) ORDER BY day, id", [min($today, $start), $start]) as $f) {
                if ($from === null && (int)$f['fix'] === 0 && $f['status'] === 'geplant' && $f['day'] >= $clearFrom && $f['day'] < $start) continue;
                $ref = $f['ref_json'] ? (array)json_decode((string)$f['ref_json'], true) : [];
                if ($f['kind'] === 'nw_lernen' && $f['status'] !== 'erledigt') {
                    $pid = $useParts ? self::partIdForRef($ref) : null;
                    if ($pid && !isset($fixedParts[$pid])) {
                        $fixedParts[$pid] = ['day' => $f['day'], 'session' => (int)$f['id'], 'plan_id' => (int)($ref['plan_id'] ?? 0), 'status' => $f['status']];
                        if (!empty($ref['plan_id'])) $keepPlan[] = (int)$ref['plan_id'];
                    }
                }
                if ($f['day'] < $start) continue;
                $fixedKinds[$f['day']][$f['kind']] = true;
                if (!in_array($f['kind'], ['nw_test', 'nw_untertest'], true)) $fixedMin[$f['day']] = ($fixedMin[$f['day']] ?? 0) + (int)$f['minutes'];
            }
            // bisherige Zuordnung merken: sie bleibt, solange sie noch passt (stabiler Plan)
            $prevDay = [];
            if ($useParts) foreach (Db::all("SELECT part_id, day FROM d3_nw_plan WHERE day >= ? AND status = 'geplant' AND part_id IS NOT NULL ORDER BY day, id", [$start]) as $r) $prevDay[(int)$r['part_id']] ??= $r['day'];
            // Update 17 Lernphase: Teile, die schon im Pufferblock liegen, bleiben dort; Durchschnitt je Lerntag vorher (für das Protokoll)
            $hasSlot = Migrate::hasColumn('d3_nw_plan', 'slot');
            $bufRows = [];
            if ($hasSlot && $useParts) foreach (Db::all("SELECT p.id, p.part_id, p.day, p.est_min FROM d3_nw_plan p JOIN d3_nw_parts t ON t.id = p.part_id AND t.status = 'offen' WHERE p.day >= ? AND p.status = 'geplant' AND p.slot = 'puffer'", [$start]) as $r) {
                $bufRows[(int)$r['part_id']] = ['plan_id' => (int)$r['id'], 'day' => $r['day'], 'min' => (int)$r['est_min']];
                $keepPlan[] = (int)$r['id'];
            }
            // heute schon geplante Zeilen, deren Teil inzwischen anders erledigt wurde (z. B. vorgezogen): als erledigt markieren statt verwaist stehen lassen
            if ($useParts && $keepPlan) Db::run("UPDATE d3_nw_plan p JOIN d3_nw_parts t ON t.id = p.part_id SET p.status = 'erledigt' WHERE p.status = 'geplant' AND t.status <> 'offen' AND p.id IN (" . implode(',', array_map('intval', $keepPlan)) . ')');
            $avgBefore = self::avgPlanned($start);
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0)", [$start]);
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]);
            // nur noch nicht begonnene, automatisch geplante Einträge werden ersetzt (ihr Stand steht in der Planversion)
            Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND status = 'geplant'" . ($keepPlan ? ' AND id NOT IN (' . implode(',', array_map('intval', $keepPlan)) . ')' : ''), [$start]);
            // alte NW-Blöcke vor dem (neuen) Start, z. B. aus der ersten Plan-Version, entfernen
            // Update 17 Lernphase: mit Planwechsel erst ab dem ersten Tag der lernfreien Woche (heute Geplantes bleibt, bis du es erledigst)
            if ($from === null && $clearFrom < $s['start']) {
                Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND day < ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0)", [$clearFrom, $s['start']]);
                Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND day < ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0", [$clearFrom, $s['start']]);
                Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND day < ? AND status = 'geplant'" . ($keepPlan ? ' AND id NOT IN (' . implode(',', array_map('intval', $keepPlan)) . ')' : ''), [$clearFrom, $s['start']]);
            }
            // Planzeilen der festgehaltenen Teile: auf den Tag der Einheit setzen, fehlende ergänzen
            if ($useParts) foreach ($fixedParts as $pid => $fp) self::syncFixedRow($pid, $fp);
            $units = self::units();
            $lastNew = self::lastNewDay();
            $days = self::learnDaysBetween($start, $lastNew);
            $reserve = array_values(array_intersect(self::reserveDays(), $days));
            $caps = [];
            foreach ($days as $d) $caps[$d] = max(0, self::contentCap($d) - ($fixedMin[$d] ?? 0));
            $normal = array_diff_key($caps, array_flip($reserve));
            $pos = array_values(array_filter($normal ?: $caps, fn($c) => $c > 0)); sort($pos);
            $maxCap = $pos ? (int)$pos[intdiv(count($pos), 2)] : 0;
            // feste Teile (nie neu geschnitten); ohne Teile-Tabelle (vor Migration 14) wie bisher
            $all = $useParts ? self::openParts($units) : self::pieces($units, $maxCap);
            // Puffer-Zeilen auf den aktuellen Stand bringen (teilweise Gelesenes: Rest ab der nächsten Seite)
            foreach ($all as $op) {
                $pid = (int)($op['part_id'] ?? 0);
                if (!isset($bufRows[$pid])) continue;
                $m = max(5, (int)round($op['est']));
                Db::run('UPDATE d3_nw_plan SET page_from = ?, page_to = ?, est_min = ? WHERE id = ?', [$op['page_from'], $op['page_to'], $m, $bufRows[$pid]['plan_id']]);
                $bufRows[$pid]['min'] = $m;
            }
            $pieces = array_values(array_filter($all, fn($p) => !isset($fixedParts[$p['part_id'] ?? 0]) && !isset($bufRows[$p['part_id'] ?? 0])));
            // Update 17 Lernphase: Pufferblock je Woche. Verpasste Teile kommen zuerst dorthin (nächster Puffer mit genug Platz);
            // passt ein verpasster Teil nicht in einen Puffer, wird neu verteilt (mit Protokoll „Neue Verteilung …“).
            $bufCap = []; $bufAssign = []; $bufLog = [];
            foreach ($days as $d) { $b = self::bufferOn($d); if ($b > 0) $bufCap[$d] = $b; }
            foreach ($bufRows as $pid => $br) if (isset($bufCap[$br['day']])) $bufCap[$br['day']] = max(0, $bufCap[$br['day']] - $br['min']);
            if ($bufCap && $useParts && $hasSlot && !self::$fresh) {
                $missed = array_flip(array_map('intval', array_column(Db::all("SELECT DISTINCT part_id FROM d3_nw_plan WHERE status = 'verpasst' AND part_id IS NOT NULL AND day < ? AND day >= ?", [$start, $s['switch_day']]), 'part_id')));
                $keepIdx = [];
                foreach ($pieces as $i => $p) {
                    $pid = (int)($p['part_id'] ?? 0);
                    if (!$pid || !isset($missed[$pid]) || isset($prevDay[$pid])) { $keepIdx[] = $i; continue; }
                    $put = null;
                    $horizon = (new DateTimeImmutable($start))->modify('+13 days')->format('Y-m-d');   // Puffer dieser und der nächsten Woche
                    foreach ($bufCap as $d => $left) if ($d <= $horizon && $left + 1e-6 >= $p['est'] && self::phaseOfDay($d) >= self::phaseOfUnit($p['unit'])) { $put = $d; break; }
                    if ($put === null) { $keepIdx[] = $i; continue; }
                    $bufCap[$put] -= $p['est'];
                    $bufAssign[$put][] = $p;
                    $bufLog[] = $p['unit']['code'] . ' ' . $p['unit']['title'] . ' in den Puffer am ' . (new DateTimeImmutable($put))->format('j.n.');
                }
                $pieces = array_values(array_map(fn($i) => $pieces[$i], $keepIdx));
            }
            foreach ($pieces as $i => $p) $pieces[$i]['ph'] = self::phaseOfPiece($p, $start);
            $items = array_map(fn($p) => ['est' => $p['est'], 'ph' => $p['ph']], $pieces);
            $kept = !self::$fresh && $pieces ? self::keepPrevious($pieces, $prevDay, $caps, $reserve) : null;
            $res = $kept ?? self::partitionPhased($items, $normal);
            $usedReserve = $kept ? array_values(array_filter($reserve, fn($d) => !empty($kept['days'][$d]))) : [];
            $left = []; $knapp = false; $over = [];
            $overMax = function (array $r, array $its, array $cp): float {   // größte Überschreitung in Minuten
                $m = 0.0;
                foreach ($r['days'] as $d => $idx) $m = max($m, array_sum(array_map(fn($i) => $its[$i]['est'], $idx)) - $cp[$d]);
                return $m;
            };
            if (!$res['ok']) {
                $allRes = self::partitionPhased($items, $caps);
                if (!$allRes['ok'] && $allRes['days'] && $overMax($allRes, $items, $caps) <= self::TOLERANCE) {
                    $allRes['ok'] = true; $knapp = true;   // höchstens 10 min über deiner Zeit an einzelnen Tagen: Unterkapitel bleiben ganz
                    self::$warnings[] = ['day' => $start, 'type' => 'knapp', 'text' => 'Der Plan ist knapp: an einzelnen Tagen etwa ' . (int)ceil($overMax($allRes, $items, $caps)) . ' min mehr als eingetragen, und die Reserve-Samstage werden für Stoff gebraucht. Mit etwas mehr Zeit im Wochenpensum bleibt die Reserve frei.'];
                }
                if ($allRes['ok']) {
                    $res = $allRes;
                    $usedReserve = array_values(array_filter($reserve, fn($d) => !empty($allRes['days'][$d])));
                } else {
                    // Ein Teil ist länger als jeder Lerntag: er bleibt ganz und füllt einen Tag allein (ehrlicher Hinweis statt neuem Zerschneiden)
                    $cm = $caps ? max($caps) : 0;
                    $clip = array_map(fn($x) => ['est' => min($x['est'], (float)$cm), 'ph' => $x['ph']], $items);
                    $cr = $cm > 0 ? self::partitionPhased($clip, $caps) : ['ok' => false, 'days' => [], 'ratio' => INF];
                    if ($cr['ok']) {
                        $res = $cr;
                        $usedReserve = array_values(array_filter($reserve, fn($d) => !empty($cr['days'][$d])));
                    } else {
                        // passt nicht: Tage nur bis zu deiner eingetragenen Zeit füllen, Rest ehrlich melden
                        [$assign, $placedIdx] = self::fillPhased($clip, $caps, 1.0);
                        $res = ['days' => $assign, 'ratio' => $allRes['ratio'], 'ok' => false];
                        $left = array_values(array_diff_key($pieces, array_flip($placedIdx)));
                        if (array_filter($left, fn($p) => $p['ph'] === 1)) self::$warnings[] = ['day' => $s['phase1_end'], 'type' => 'phase1',
                            'text' => 'Chemie passt mit deinen eingetragenen Zeiten nicht ganz bis Sa ' . (new DateTimeImmutable($s['phase1_end']))->format('j.n.') . '. Der Rest wird ab Montag in Phase 2 zuerst nachgeholt, wenn du nichts änderst. Besser: mehr Minuten im Wochenpensum eintragen.'];
                        $usedReserve = $reserve;
                    }
                    foreach ($res['days'] as $d => $idx) {
                        $sum = array_sum(array_map(fn($i) => $items[$i]['est'], $idx));
                        if ($sum - $caps[$d] > self::TOLERANCE) $over[$d] = (int)ceil($sum - $caps[$d]);
                    }
                    if ($over) self::$warnings[] = ['day' => array_key_first($over), 'type' => 'lang', 'text' => 'An ' . count($over) . ' Tag(en) ist ein Unterkapitel länger als deine eingetragene Zeit (bis ' . max($over) . ' min mehr). Es bleibt ganz, damit nichts zerrissen wird. Mehr Zeit eintragen oder in den Einstellungen „Teilen ab“ senken.'];
                }
            }
            $sum = array_sum($caps); $cnt = count(array_filter($caps, fn($c) => $c > 0));
            $missing = array_sum(array_column($left, 'est'));
            $newEnd = $left ? self::estimateEnd($missing, $cnt ? $sum / $cnt : 0) : null;
            Settings::set('nw_last', ['ratio' => is_finite($res['ratio']) ? round($res['ratio'], 3) : null, 'ok' => $res['ok'], 'at' => now()->format('Y-m-d H:i:s'), 'start' => $start, 'reason' => $reason,
                'reserve' => $reserve, 'reserve_used' => $usedReserve, 'left' => count($left), 'left_min' => (int)round($missing), 'new_end' => $newEnd,
                'left_parts' => array_values(array_filter(array_map(fn($p) => $p['part_id'] ?? null, $left))), 'left_pages' => array_sum(array_map(fn($p) => $p['page_to'] - $p['page_from'] + 1, $left)), 'over' => $over, 'kept' => $kept !== null]);
            if ($usedReserve && !$left && !$knapp) self::$warnings[] = ['day' => $usedReserve[0], 'type' => 'reserve', 'text' => 'Der Stoff passt nur mit Reserve-Samstag(en) (' . implode(', ', array_map(fn($d) => (new DateTimeImmutable($d))->format('j.n.'), $usedReserve)) . '). Das Enddatum hält noch.'];
            if ($left) {
                $titles = array_slice(array_unique(array_map(fn($p) => $p['unit']['code'] . ' ' . $p['unit']['title'], $left)), 0, 6);
                self::$warnings[] = ['day' => $lastNew, 'type' => 'zu_voll', 'left' => count($left), 'new_end' => $newEnd,
                    'text' => 'Mit deinen eingetragenen Zeiten passen ' . count($left) . ' Unterkapitel-Teile (etwa ' . (int)round($missing) . ' min) nicht mehr bis ' . (new DateTimeImmutable($lastNew))->format('j.n.') . ': ' . implode(', ', $titles) . (count($left) > 6 ? ' …' : '') . '. '
                        . ($newEnd ? 'Bei gleicher Tageszeit wärst du etwa am ' . (new DateTimeImmutable($newEnd))->format('j.n.Y') . ' fertig. ' : '')
                        . 'Optionen: mehr Minuten im Wochenpensum eintragen, einen freien Tag zum Lerntag machen oder – nur mit deiner Bestätigung – Unterkapitel mit Relevanz 1 im Kompaktmodus lernen.'];
            }
            $assigned = [];
            foreach ($res['days'] as $day => $idx) foreach ($idx as $i) $assigned[$day][] = $pieces[$i];
            $loopEnd = self::newRules($s['practice_end']) ? $s['practice_end'] : $s['end'];
            $ueben = [];
            if ($loopEnd > $s['end']) for ($x = (new DateTimeImmutable($s['end']))->modify('+1 day'); $x->format('Y-m-d') <= $loopEnd; $x = $x->modify('+1 day')) if (self::dayType($x->format('Y-m-d')) === 'ueben' && $x->format('Y-m-d') >= $start) $ueben[] = $x->format('Y-m-d');
            $subFor = self::subtestsForDays(array_merge($days, $ueben));
            $probes = class_exists('Probetest') && self::newRules($s['switch_day']) ? Probetest::days() : [];
            for ($d = new DateTimeImmutable($start); $d->format('Y-m-d') <= $loopEnd; $d = $d->modify('+1 day')) {
                $day = $d->format('Y-m-d');
                $type = self::dayType($day);
                $avail = max(0, ($type === 'lern' ? self::availCapped($day) : TmsPlan::availOn($day)) - ($fixedMin[$day] ?? 0));
                $dayItems = [];
                if ($type === 'lern' && self::imported() && $day <= $lastNew) {
                    $sumMin = 0;
                    foreach ($assigned[$day] ?? [] as $p) {
                        $min = max(5, (int)round($p['est']));
                        Db::run('INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, effort, est_min' . ($useParts ? ', part_id' : '') . ') VALUES (?,?,?,?,?,?,?,?' . ($useParts ? ',?' : '') . ')',
                            array_merge([$day, $p['unit']['id'], $p['part_no'], $p['part_of'], $p['page_from'], $p['page_to'], round($p['effort'], 2), $min], $useParts ? [$p['part_id'] ?? null] : []));
                        $dayItems[] = ['type' => 'nw_lernen', 'book' => 'nw', 'minutes' => $min, 'piece' => $p, 'plan_id' => (int)Db::pdo()->lastInsertId()];
                        $sumMin += $min;
                    }
                    // Pufferblock: zuerst verpasste Teile (Planzeile mit slot = 'puffer'), der Rest bleibt als Puffer frei
                    $buf = self::bufferOn($day);
                    if ($buf > 0) {
                        $bufUsed = 0;
                        foreach ($bufRows as $pid => $br) if ($br['day'] === $day) {
                            $bp = null; foreach ($all as $op) if ((int)($op['part_id'] ?? 0) === $pid) { $bp = $op; break; }
                            if (!$bp) continue;
                            $dayItems[] = ['type' => 'nw_lernen', 'book' => 'nw', 'minutes' => max(5, $br['min']), 'piece' => $bp, 'plan_id' => $br['plan_id'], 'puffer' => true];
                            $bufUsed += max(5, $br['min']);
                        }
                        foreach ($bufAssign[$day] ?? [] as $p) {
                            $min = max(5, (int)round($p['est']));
                            Db::run('INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, effort, est_min, part_id, slot) VALUES (?,?,?,?,?,?,?,?,?,?)',
                                [$day, $p['unit']['id'], $p['part_no'], $p['part_of'], $p['page_from'], $p['page_to'], round($p['effort'], 2), $min, $p['part_id'] ?? null, 'puffer']);
                            $dayItems[] = ['type' => 'nw_lernen', 'book' => 'nw', 'minutes' => $min, 'piece' => $p, 'plan_id' => (int)Db::pdo()->lastInsertId(), 'puffer' => true];
                            $bufUsed += $min;
                        }
                        $sumMin += $bufUsed;
                        if ($buf - $bufUsed >= 10) { $dayItems[] = ['type' => 'nw_puffer', 'book' => 'nw', 'minutes' => $buf - $bufUsed]; $sumMin += $buf - $bufUsed; }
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
                } elseif ($type === 'ueben' && self::imported()) {
                    // Phase 3: kein neuer Stoff. Abschlusstest 20 min (nicht am Tag vor dem Test), Untertest-Üben, NW-Wiederholung; letzte Woche leicht
                    $cap = self::availCapped($day);
                    if ($day >= $s['light_from']) $cap = (int)round($cap * (float)$s['light_factor']);
                    $isLast = $day === $s['practice_end'];
                    if ($isLast) { if ($cap >= 15) $dayItems[] = ['type' => 'nw_wdh', 'book' => 'nw', 'minutes' => min(30, $cap), 'light' => true]; }
                    else {
                        $t = min((int)$s['test_min'], $cap); $wdh = min((int)$s['wdh_min'], max(0, $cap - $t));
                        $prac = $cap - $t - $wdh;
                        if ($t >= 10) $dayItems[] = ['type' => 'nw_test', 'book' => 'nw', 'minutes' => $t];
                        if ($prac >= 15 && isset($subFor[$day])) $dayItems[] = ['type' => 'nw_untertest', 'book' => 'nw', 'minutes' => $prac, 'task' => self::subtestTask($subFor[$day]), 'ueben' => true];
                        elseif ($prac > 0) $wdh += $prac;
                        if ($wdh >= 10) $dayItems[] = ['type' => 'nw_wdh', 'book' => 'nw', 'minutes' => $wdh];
                    }
                } elseif (in_array($type, ['sonntag', 'final'], true) && self::imported() && (self::learnedBefore($day) || isset($probes[$day]))) {
                    $isProbeSunday = isset($probes[$day]) && $day > $s['end'];
                    if (!$isProbeSunday) {
                        $len = $type === 'final' ? $avail : min($avail, (int)$s['sunday_min']);
                        if ($len >= 15) $dayItems[] = ['type' => $type === 'final' ? 'nw_final' : 'nw_sonntag', 'book' => 'nw', 'minutes' => $len];
                        elseif ($day > today()) self::$warnings[] = ['day' => $day, 'text' => 'Für den Sonntagstest ist keine Zeit eingetragen (mindestens 15 min, Standard 60 min).'];
                    }
                    if (isset($probes[$day])) foreach (Probetest::blocks($probes[$day], $day) as $pb) $dayItems[] = ['type' => 'nw_probe', 'book' => 'nw', 'minutes' => $pb['minutes'], 'probe' => $pb];
                }
                if ($dayItems) {
                    $r = TmsPlan::placeItems($day, $dayItems);
                    $placed += $r['count']; $minutes += $r['minutes'];
                    if ($r['left'] && $day > today()) self::$warnings[] = ['day' => $day, 'text' => count($r['left']) . ' Block/Blöcke passen nicht in deine freien Zeiten (Termine, Training, Schlaf) – Lernfenster erweitern oder Termin verschieben.'];
                }
            }
            // Update 17 Lernphase: Protokoll der Neuverteilung in Minuten je Lerntag
            $avgAfter = self::avgPlanned($start);
            $delta = (int)round($avgAfter - $avgBefore);
            $deltaText = $kept === null && $avgBefore > 0 && $delta !== 0 && self::newRules($start) ? 'Neue Verteilung: ' . ($delta > 0 ? '+' : '−') . abs($delta) . ' Min. pro Tag' : '';
            $last2 = (array)Settings::get('nw_last', []);
            $last2['delta_text'] = $deltaText; $last2['buffer_log'] = $bufLog;
            Settings::set('nw_last', $last2);
            if ($bufLog) $reason .= ' · Verpasstes in den Puffer: ' . implode('; ', array_slice($bufLog, 0, 3));
            if ($deltaText !== '') $reason .= ' · ' . $deltaText;
            Settings::set('tms_conflicts', array_slice(array_merge(self::$warnings, TmsPlan::pendingConflicts()), 0, 30));
            Settings::set('tms_regen_day', today());
            Settings::set('tms_dirty', null);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            Db::value("SELECT RELEASE_LOCK('d3_nw_generate')");
            throw $e;
        }
        $moved = class_exists('Scheduler') && Scheduler::available() ? count(Scheduler::resolveRange($start, (new DateTimeImmutable($start))->modify('+13 days')->format('Y-m-d'), 'Lernplan neu verteilt')) : 0;
        $version = null;
        if ($useParts) {
            try { $version = self::saveVersion($reason, $start, $from ?? today()); } catch (Throwable $e) { app_log('Planversion: ' . $e->getMessage()); }
        }
        Db::value("SELECT RELEASE_LOCK('d3_nw_generate')");
        app_log("Lernphase NW neu verteilt ($reason): $placed Blöcke");
        return ['sessions' => $placed, 'minutes' => $minutes, 'conflicts' => count(self::$warnings), 'training_moved' => $moved, 'reason' => $reason, 'phase' => 'NW', 'version' => $version];
    }

    // ------------------------------------------------------------------ Feste Teile (Update 11 Hotfix)

    /**
     * Stabilität: Die bisherige Zuordnung bleibt, wenn jeder offene Teil schon einen gültigen Lerntag ab Planungsstart hat,
     * die Reihenfolge stimmt, kein Reserve-Samstag belegt ist und kein Tag über deiner Zeit liegt. Sonst null (dann wird neu verteilt).
     */
    public static function keepPrevious(array $pieces, array $prevDay, array $caps, array $reserve = []): ?array
    {
        $days = []; $load = []; $last = ''; $k = count($pieces);
        foreach ($pieces as $i => $p) {
            $d = $prevDay[$p['part_id'] ?? 0] ?? null;
            if ($d === null) { $k = $i; break; }
            if (!isset($caps[$d]) || $d < $last || in_array($d, $reserve, true)) return null;   // Reserve-Samstage: neu entscheiden
            $last = $d;
            $days[$d][] = $i;
            $load[$d] = ($load[$d] ?? 0) + $p['est'];
        }
        // Teile ohne bisherigen Tag (neu oder bisher „passt nicht“) nur am Ende anhängen – und nur, wenn alle passen
        for ($i = $k; $i < count($pieces); $i++) if (isset($prevDay[$pieces[$i]['part_id'] ?? 0])) return null;
        if ($k < count($pieces)) {
            $rest = [];
            foreach ($caps as $d => $c) if ($d >= $last && !in_array($d, $reserve, true)) $rest[$d] = max(0, $c - ($load[$d] ?? 0));
            if ($last !== '' && isset($rest[$last]) && $rest[$last] < 1) unset($rest[$last]);
            $items = array_map(fn($p) => ['est' => $p['est']], array_slice($pieces, $k));
            [$as, $n] = self::fillAt($items, $rest, 1.0);
            if ($n < count($items)) return null;
            foreach ($as as $d => $idx) foreach ($idx as $j) { $days[$d][] = $k + $j; $load[$d] = ($load[$d] ?? 0) + $items[$j]['est']; }
            ksort($days);
        }
        foreach ($days as $d => $idx) foreach ($idx as $i) if (!empty($pieces[$i]['ph']) && self::phaseOfDay((string)$d) !== $pieces[$i]['ph']) return null;   // Phase passt nicht mehr
        $ratio = 0.0;
        foreach ($load as $d => $l) {
            if ($l > $caps[$d] + 1e-6) return null;   // nur behalten, was ohne Überziehen passt
            $ratio = max($ratio, $caps[$d] > 0 ? $l / $caps[$d] : INF);
        }
        return ['days' => $days, 'ratio' => $ratio, 'ok' => true, 'kept' => true];
    }

    /** Durchschnitt der geplanten Stoff-Minuten je Lerntag ab $from (für das Protokoll „Neue Verteilung: +x Min. pro Tag“) */
    public static function avgPlanned(string $from): float
    {
        if (!self::available()) return 0.0;
        $r = Db::one("SELECT COALESCE(SUM(est_min), 0) m, COUNT(DISTINCT day) d FROM d3_nw_plan WHERE status = 'geplant' AND day >= ?", [$from]);
        return (int)$r['d'] > 0 ? (float)$r['m'] / (int)$r['d'] : 0.0;
    }

    public static function partsReady(): bool
    {
        return Aggregator::hasTable('d3_nw_parts') && Migrate::hasColumn('d3_nw_plan', 'part_id');
    }

    /**
     * Feste Teilungsregel (deterministisch): Grundaufwand = Seiten × Fachfaktor × 4 min.
     * Bis „Teilen ab“ (Standard 75 min) bleibt ein Unterkapitel ganz, sonst gleich große Teile nach Seitengrenzen.
     * Hängt NICHT von Tageszeiten, Datum, Uhrzeit oder Kalibrierung ab – gleiche Eingabe, gleiche Teile.
     */
    public static function splitRule(array $u, ?int $splitMin = null): array
    {
        $splitMin ??= (int)self::settings()['split_min'];
        $pf = (int)$u['page_from']; $pt = (int)$u['page_to'];
        $pages = max(1, $pt - $pf + 1);
        $base = $pages * (float)($u['factor'] ?? 1.0) * self::SPLIT_MPP;
        $parts = $splitMin > 0 && $base > $splitMin ? (int)ceil($base / $splitMin) : 1;
        $parts = max(1, min($parts, $pages));
        $size = $pages / $parts; $out = [];
        for ($p = 0; $p < $parts; $p++) {
            $a = $pf + (int)round($p * $size);
            $b = $p === $parts - 1 ? $pt : $pf + (int)round(($p + 1) * $size) - 1;
            $out[] = ['part_no' => $p + 1, 'part_of' => $parts, 'page_from' => $a, 'page_to' => $b];
        }
        return $out;
    }

    /**
     * Teile anlegen bzw. nur dann neu schneiden, wenn sich Seitenbereich, Fachfaktor oder „Teilen ab“ geändert haben.
     * Alte Teile bleiben mit status = 'alt' erhalten, Erledigtes bleibt erledigt. Rückgabe: Protokoll der Änderungen.
     */
    public static function ensureParts(): array
    {
        if (!self::partsReady()) return [];
        $log = [];
        $split = (int)self::settings()['split_min'];
        $cur = [];
        foreach (Db::all("SELECT * FROM d3_nw_parts WHERE status <> 'alt' ORDER BY unit_id, part_no") as $p) $cur[(int)$p['unit_id']][] = $p;
        foreach (self::units() as $u) {
            if ($u['end_missing']) continue;
            $want = self::splitRule($u, $split);
            $have = $cur[$u['id']] ?? [];
            $same = count($have) === count($want);
            if ($same) foreach ($want as $i => $w) if ((int)$have[$i]['page_from'] !== $w['page_from'] || (int)$have[$i]['page_to'] !== $w['page_to']) { $same = false; break; }
            if ($same) continue;
            $gen = (int)Db::value('SELECT COALESCE(MAX(gen), 0) FROM d3_nw_parts WHERE unit_id = ?', [$u['id']]) + 1;
            if ($have) Db::run("UPDATE d3_nw_parts SET status = 'alt' WHERE unit_id = ? AND status <> 'alt'", [$u['id']]);
            foreach ($want as $w) {
                $done = $u['status'] === 'gelernt' || ($u['pages_done_to'] !== null && $u['pages_done_to'] >= $w['page_to']);
                Db::run('INSERT INTO d3_nw_parts (unit_id, gen, part_no, part_of, page_from, page_to, status, done_at) VALUES (?,?,?,?,?,?,?,?)',
                    [$u['id'], $gen, $w['part_no'], $w['part_of'], $w['page_from'], $w['page_to'], $done ? 'erledigt' : 'offen', $done ? now()->format('Y-m-d H:i:s') : null]);
            }
            if ($have) $log[] = $u['code'] . ' ' . $u['title'] . ': Teile neu geschnitten (' . count($have) . ' → ' . count($want) . ', S. ' . $u['page_from'] . '–' . $u['page_to'] . ')';
        }
        self::syncParts();
        return $log;
    }

    /** Teile, deren Seiten schon gelesen sind, als erledigt markieren (Erledigtes wird nie wieder offen) */
    public static function syncParts(): void
    {
        if (!self::partsReady()) return;
        Db::run("UPDATE d3_nw_parts p JOIN d3_nw_units u ON u.id = p.unit_id SET p.status = 'erledigt', p.done_at = COALESCE(p.done_at, NOW())
            WHERE p.status = 'offen' AND (u.status = 'gelernt' OR (u.pages_done_to IS NOT NULL AND u.pages_done_to >= p.page_to))");
    }

    /** Offene Teile in Lernreihenfolge (Fach, Kapitel/Buchreihenfolge, Unterkapitel, Teil). Teilweise Gelesenes: Rest ab der nächsten Seite. */
    public static function openParts(?array $units = null): array
    {
        $units ??= self::units();
        $byUnit = [];
        foreach (Db::all("SELECT * FROM d3_nw_parts WHERE status = 'offen' ORDER BY unit_id, part_no") as $p) $byUnit[(int)$p['unit_id']][] = $p;
        $out = [];
        foreach ($units as $u) {
            if ($u['status'] === 'gelernt' || $u['end_missing']) continue;
            foreach ($byUnit[$u['id']] ?? [] as $p) {
                $from = max((int)$p['page_from'], $u['pages_done_to'] !== null ? (int)$u['pages_done_to'] + 1 : 0);
                $to = (int)$p['page_to'];
                if ($from > $to) continue;
                $perPage = $u['effort'] / max(1, $u['pages']);
                $eff = ($to - $from + 1) * $perPage;
                $out[] = ['unit' => $u, 'part_id' => (int)$p['id'], 'part_no' => (int)$p['part_no'], 'part_of' => (int)$p['part_of'], 'page_from' => $from, 'page_to' => $to,
                    'part_from' => (int)$p['page_from'], 'effort' => $eff, 'est' => $eff * self::mppFor($u['skey'])];
            }
        }
        return self::orderPieces($out);
    }

    /** Teil-ID zu einem Lernblock: direkt aus dem Block, sonst (ältere Blöcke) der aktuelle Teil, der die Startseite enthält */
    public static function partIdForRef(array $ref): ?int
    {
        if (!self::partsReady()) return null;
        if (!empty($ref['part_id']) && Db::value("SELECT id FROM d3_nw_parts WHERE id = ? AND status <> 'alt'", [(int)$ref['part_id']])) return (int)$ref['part_id'];
        $uid = (int)($ref['unit_id'] ?? 0);
        if (!$uid) return null;
        $pf = (int)($ref['page_from'] ?? 0);
        $id = Db::value("SELECT id FROM d3_nw_parts WHERE unit_id = ? AND status <> 'alt' AND ? BETWEEN page_from AND page_to ORDER BY part_no LIMIT 1", [$uid, $pf])
            ?: Db::value("SELECT id FROM d3_nw_parts WHERE unit_id = ? AND status <> 'alt' ORDER BY part_no LIMIT 1", [$uid]);
        return $id ? (int)$id : null;
    }

    /** Planzeile eines festgehaltenen Teils (selbst verschoben, Rückstand, heute schon geplant) auf den Tag der Einheit setzen bzw. ergänzen */
    private static function syncFixedRow(int $pid, array $fp): void
    {
        $part = Db::one('SELECT p.*, u.pages_done_to FROM d3_nw_parts p JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.id = ?', [$pid]);
        if (!$part) return;
        $row = $fp['plan_id'] ? Db::one('SELECT id, status FROM d3_nw_plan WHERE id = ?', [$fp['plan_id']]) : null;
        $day = $fp['status'] === 'rueckstand' ? null : $fp['day'];
        if ($row && $row['status'] === 'geplant') {
            if ($day) Db::run('UPDATE d3_nw_plan SET day = ?, part_id = ? WHERE id = ?', [$day, $pid, $row['id']]);
            else Db::run('UPDATE d3_nw_plan SET part_id = ? WHERE id = ?', [$pid, $row['id']]);
            return;
        }
        if (!$day) return;
        $from = max((int)$part['page_from'], $part['pages_done_to'] !== null ? (int)$part['pages_done_to'] + 1 : 0);
        Db::run('INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, effort, est_min, part_id) VALUES (?,?,?,?,?,?,?,?,?)',
            [$day, $part['unit_id'], $part['part_no'], $part['part_of'], min($from, (int)$part['page_to']), $part['page_to'], 0, 0, $pid]);
        $nid = (int)Db::pdo()->lastInsertId();
        $s = Db::one('SELECT ref_json FROM d3_tms_sessions WHERE id = ?', [$fp['session']]);
        $ref = $s && $s['ref_json'] ? (array)json_decode((string)$s['ref_json'], true) : [];
        $ref['plan_id'] = $nid; $ref['part_id'] = $pid;
        Db::run('UPDATE d3_tms_sessions SET ref_json = ? WHERE id = ?', [json_encode($ref, JSON_UNESCAPED_UNICODE), $fp['session']]);
    }

    // ------------------------------------------------------------------ Planversionen

    /** Aktuelle Zuordnung Teil → Tag (alles Geplante ab heute) */
    public static function assignment(?string $today = null): array
    {
        $out = [];
        foreach (Db::all("SELECT part_id, day, page_from, page_to FROM d3_nw_plan WHERE status = 'geplant' AND day >= ? AND part_id IS NOT NULL ORDER BY day, id", [$today ?? today()]) as $r)
            $out[(int)$r['part_id']] = ['day' => $r['day'], 'from' => (int)$r['page_from'], 'to' => (int)$r['page_to']];
        return $out;
    }

    /** Neue Planversion: Zuordnung, Änderungsprotokoll (was wurde von wann nach wann verschoben, und warum) und Planprüfung */
    public static function saveVersion(string $reason, string $start, ?string $today = null): array
    {
        $assign = self::assignment($today);
        $prev = Db::one('SELECT id, assign_json FROM d3_nw_plan_versions ORDER BY id DESC LIMIT 1');
        $old = $prev ? (array)json_decode((string)$prev['assign_json'], true) : [];
        $changes = self::diffAssign($old, $assign, $reason);
        $check = self::check(false, $today);
        $pages = array_sum(array_map(fn($a) => $a['to'] - $a['from'] + 1, $assign));
        Db::run('INSERT INTO d3_nw_plan_versions (reason, start_day, parts_planned, pages_planned, assign_json, changes_json, check_json) VALUES (?,?,?,?,?,?,?)',
            [mb_substr($reason, 0, 200), $start, count($assign), $pages, json_encode($assign), json_encode(array_slice($changes, 0, 400), JSON_UNESCAPED_UNICODE), json_encode($check, JSON_UNESCAPED_UNICODE)]);
        return ['id' => (int)Db::pdo()->lastInsertId(), 'changes' => count($changes), 'check' => $check['status']];
    }

    /** Änderungen zwischen zwei Zuordnungen in Worten */
    public static function diffAssign(array $old, array $new, string $reason): array
    {
        $ids = array_unique(array_merge(array_map('intval', array_keys($old)), array_map('intval', array_keys($new))));
        if (!$ids) return [];
        $info = [];
        foreach (Db::all('SELECT p.id, p.part_no, p.part_of, p.status, u.title, u.unit_nr, c.nr chapter_nr, s.name subject FROM d3_nw_parts p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.id IN (' . implode(',', $ids) . ')') as $r) $info[(int)$r['id']] = $r;
        $left = array_flip(array_map('intval', (array)(Settings::get('nw_last', [])['left_parts'] ?? [])));
        $fmt = fn(string $d) => (new DateTimeImmutable($d))->format('j.n.');
        $out = [];
        foreach ($ids as $id) {
            $i = $info[$id] ?? null;
            $name = $i ? $i['subject'] . ' ' . trim((string)$i['chapter_nr']) . ($i['unit_nr'] !== null ? '.' . (int)$i['unit_nr'] : '') . ' ' . $i['title'] . ((int)$i['part_of'] > 1 ? ' (Teil ' . $i['part_no'] . '/' . $i['part_of'] . ')' : '') : 'Teil #' . $id;
            $o = $old[$id] ?? null; $n = $new[$id] ?? null;
            if ($o && $n && $o['day'] !== $n['day']) $out[] = ['part_id' => $id, 'type' => 'verschoben', 'text' => "$name: " . $fmt($o['day']) . ' → ' . $fmt($n['day']), 'why' => $reason, 'from' => $o['day'], 'to' => $n['day']];
            elseif (!$o && $n) $out[] = ['part_id' => $id, 'type' => 'neu', 'text' => "$name: eingeplant am " . $fmt($n['day']), 'why' => $reason, 'to' => $n['day']];
            elseif ($o && !$n) {
                $done = $i && $i['status'] === 'erledigt';
                $out[] = ['part_id' => $id, 'type' => $done ? 'erledigt' : (isset($left[$id]) ? 'passt_nicht' : 'heraus'), 'from' => $o['day'],
                    'text' => "$name: " . ($done ? 'erledigt' : (isset($left[$id]) ? 'passt mit deinen Zeiten nicht mehr bis zum Ende (siehe Hinweis)' : 'nicht mehr ab heute geplant')), 'why' => $reason];
            }
        }
        usort($out, fn($a, $b) => strcmp($a['to'] ?? $a['from'] ?? '', $b['to'] ?? $b['from'] ?? ''));
        return $out;
    }

    public static function versions(int $limit = 20): array
    {
        if (!Aggregator::hasTable('d3_nw_plan_versions')) return [];
        return array_map(function ($v) {
            $ch = (array)json_decode((string)$v['changes_json'], true);
            $c = (array)json_decode((string)$v['check_json'], true);
            return ['id' => (int)$v['id'], 'at' => $v['created_at'], 'reason' => $v['reason'], 'parts' => (int)$v['parts_planned'], 'pages' => (int)$v['pages_planned'],
                'changes' => $ch, 'moved' => count(array_filter($ch, fn($x) => $x['type'] === 'verschoben')), 'check' => $c['status'] ?? null, 'check_text' => $c['summary'] ?? ''];
        }, Db::all('SELECT * FROM d3_nw_plan_versions ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))));
    }

    // ------------------------------------------------------------------ Planprüfung (8 Regeln)

    /**
     * Prüft den gespeicherten Plan gegen die Datenbank. $repair: eindeutige Fehler automatisch beheben (mit Protokoll).
     * Nichts verschwindet still: alles, was nicht eingeplant ist, ist entweder erledigt oder wird ausdrücklich gemeldet.
     */
    public static function check(bool $repair = false, ?string $today = null): array
    {
        if (!self::partsReady() || !self::imported()) return ['status' => 'aus', 'summary' => 'Noch kein Lernplan importiert.', 'checks' => [], 'repairs' => [], 'at' => now()->format('Y-m-d H:i:s')];
        $today ??= today();
        $r = self::runChecks($today);
        $repairs = [];
        if ($repair && $r['status'] !== 'ok') {
            $why = [];
            $byId = array_column($r['checks'], null, 'id');
            if (!$byId[2]['ok']) { $l = self::ensureParts(); $repairs[] = 'Teile neu angelegt' . ($l ? ': ' . implode('; ', array_slice($l, 0, 3)) : ''); $why[] = 'Teile ergänzt'; }
            if (!empty($r['orphans'])) {
                Db::run("UPDATE d3_nw_plan SET status = 'verwaist' WHERE status = 'geplant' AND id IN (" . implode(',', array_map('intval', $r['orphans'])) . ')');
                $repairs[] = count($r['orphans']) . ' verwaiste Planzeile(n) stillgelegt (Status „verwaist“, nichts gelöscht)'; $why[] = 'verwaiste Zeilen';
            }
            if (!$byId[1]['ok'] || !$byId[4]['ok'] || !$byId[5]['ok'] || !$byId[8]['ok'] || !$byId[2]['ok'] || !($byId[9]['ok'] ?? true) || !($byId[10]['ok'] ?? true) || !($byId[11]['ok'] ?? true)) {
                $why[] = implode(', ', array_map(fn($c) => $c['short'], array_filter($r['checks'], fn($c) => !$c['ok'] && in_array($c['id'], [1, 4, 5, 8, 9, 10, 11], true))));
                self::generate('Planprüfung: automatisch repariert (' . implode(', ', array_filter($why)) . ')', $today === today() ? null : $today);
                $repairs[] = 'Plan neu verteilt, damit jeder offene Teil genau einmal eingeplant ist';
            }
            $r = self::runChecks($today);
            if ($repairs) app_log('Planprüfung repariert: ' . implode(' | ', $repairs));
            if ($r['status'] === 'ok' && $repairs) { $r['status'] = 'repariert'; $r['summary'] = 'Automatisch repariert: ' . implode('; ', $repairs) . '. ' . $r['summary']; }
        }
        $r['repairs'] = $repairs;
        unset($r['orphans']);
        Settings::set('nw_check_last', $r);
        return $r;
    }

    /** Einmal am Tag (Cron oder erstes Öffnen): prüfen und Eindeutiges reparieren */
    public static function dailyCheck(): ?array
    {
        if (!self::partsReady() || !self::imported() || Settings::get('nw_check_day') === today()) return null;
        Settings::set('nw_check_day', today());
        return self::check(true);
    }

    private static function runChecks(string $today): array
    {
        $units = self::units();
        $byUnit = [];
        foreach ($units as $u) $byUnit[$u['id']] = $u;
        $parts = [];
        foreach (Db::all("SELECT * FROM d3_nw_parts WHERE status <> 'alt' ORDER BY unit_id, part_no") as $p) $parts[(int)$p['unit_id']][] = $p;
        $partUnit = [];
        foreach ($parts as $uid => $list) foreach ($list as $p) $partUnit[(int)$p['id']] = $uid;
        $rows = Db::all("SELECT p.*, u.active, u.learn FROM d3_nw_plan p LEFT JOIN d3_nw_units u ON u.id = p.unit_id WHERE p.status = 'geplant' AND p.day >= ? ORDER BY p.day, p.id", [$today]);
        $sess = [];
        foreach (Db::all("SELECT id, day, start_time, minutes, fix, status, ref_json FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND (day >= ? OR status = 'rueckstand')", [$today]) as $x) {
            $ref = (array)json_decode((string)$x['ref_json'], true);
            $sess[] = $x + ['part' => self::partIdForRef($ref), 'plan_id' => (int)($ref['plan_id'] ?? 0)];
        }
        $fixedPart = []; $backlog = [];
        foreach ($sess as $x) {
            if ((int)$x['fix'] === 1 && $x['status'] === 'geplant' && $x['part']) $fixedPart[$x['part']] = true;
            if ($x['status'] === 'rueckstand' && $x['part']) $backlog[$x['part']] = true;
        }
        $last = (array)Settings::get('nw_last', []);
        $leftParts = array_flip(array_map('intval', (array)($last['left_parts'] ?? [])));
        $open = self::openParts($units);
        $orderIdx = [];
        foreach ($open as $i => $p) $orderIdx[$p['part_id']] = $i;
        $checks = []; $orphans = [];
        $fmtU = fn(array $u) => $u['subject'] . ' ' . $u['code'] . ' ' . $u['title'];

        // 1) jedes Unterkapitel genau einmal im Plan (bzw. mit allen offenen Teilen)
        $cnt = [];
        foreach ($rows as $row) if ($row['part_id'] !== null) $cnt[(int)$row['part_id']] = ($cnt[(int)$row['part_id']] ?? 0) + 1;
        $missing = []; $dupes = []; $reported = [];
        foreach ($open as $p) {
            $n = $cnt[$p['part_id']] ?? 0;
            if ($n === 0 && isset($backlog[$p['part_id']])) continue;
            if ($n === 0 && isset($leftParts[$p['part_id']])) { $reported[] = $p; continue; }
            if ($n === 0) $missing[] = $fmtU($p['unit']) . ($p['part_of'] > 1 ? ' Teil ' . $p['part_no'] . '/' . $p['part_of'] : '') . ' (S. ' . $p['page_from'] . '–' . $p['page_to'] . ')';
            if ($n > 1) $dupes[] = $fmtU($p['unit']) . ($p['part_of'] > 1 ? ' Teil ' . $p['part_no'] : '') . " ({$n}×)";
        }
        $checks[] = ['id' => 1, 'name' => 'Jedes Unterkapitel genau einmal im Plan', 'short' => 'fehlende oder doppelte Teile', 'ok' => !$missing && !$dupes,
            'detail' => $missing || $dupes ? trim(($missing ? count($missing) . ' fehlen: ' . implode(', ', array_slice($missing, 0, 5)) . '. ' : '') . ($dupes ? count($dupes) . ' doppelt: ' . implode(', ', array_slice($dupes, 0, 5)) . '.' : ''))
                : count($open) . ' offene Teile, alle eingeplant' . ($reported ? ', davon ' . count($reported) . ' ausdrücklich als „passt nicht bis zum Ende“ gemeldet' : '') . ($backlog ? ', ' . count($backlog) . ' im Rückstand' : '') . '.',
            'items' => array_slice(array_merge($missing, $dupes), 0, 30)];

        // 2) Teile decken den Seitenbereich lückenlos und ohne Überschneidung ab
        $bad = [];
        foreach ($units as $u) {
            if ($u['end_missing']) continue;
            $list = $parts[$u['id']] ?? [];
            if (!$list) { $bad[] = $fmtU($u) . ': keine Teile'; continue; }
            $expect = $u['page_from'];
            foreach ($list as $i => $p) {
                if ((int)$p['page_from'] !== $expect) { $bad[] = $fmtU($u) . ': ' . ((int)$p['page_from'] > $expect ? 'Lücke vor S. ' . $p['page_from'] : 'Überschneidung bei S. ' . $p['page_from']); break; }
                if ((int)$p['part_no'] !== $i + 1 || (int)$p['part_of'] !== count($list)) { $bad[] = $fmtU($u) . ': Teilnummern nicht fortlaufend'; break; }
                $expect = (int)$p['page_to'] + 1;
            }
            if ($expect !== $u['page_to'] + 1 && !in_array($fmtU($u), array_map(fn($b) => explode(':', $b)[0], $bad), true)) $bad[] = $fmtU($u) . ': Teile enden bei S. ' . ($expect - 1) . ' statt ' . $u['page_to'];
        }
        $checks[] = ['id' => 2, 'name' => 'Teile lückenlos, ohne Überschneidung', 'short' => 'Teile mit Lücke', 'ok' => !$bad, 'detail' => $bad ? implode('; ', array_slice($bad, 0, 5)) : 'Alle Teile decken ihr Unterkapitel Seite für Seite ab.', 'items' => array_slice($bad, 0, 30)];

        // 3) Seitensumme: erledigt + geplant + Rückstand + gemeldet = Import
        $total = 0; $done = 0;
        foreach ($units as $u) {
            $total += $u['pages'];
            if ($u['status'] === 'gelernt') $done += $u['pages'];
            elseif ($u['pages_done_to'] !== null) $done += max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1);
        }
        $openPages = array_sum(array_map(fn($p) => $p['page_to'] - $p['page_from'] + 1, $open));
        $planned = 0; $seen = [];
        foreach ($rows as $row) { $pid = (int)$row['part_id']; if (!$pid || isset($seen[$pid]) || !isset($orderIdx[$pid])) continue; $seen[$pid] = true; $planned += $open[$orderIdx[$pid]]['page_to'] - $open[$orderIdx[$pid]]['page_from'] + 1; }
        $back = 0; foreach (array_keys($backlog) as $pid) if (isset($orderIdx[$pid]) && !isset($seen[$pid])) $back += $open[$orderIdx[$pid]]['page_to'] - $open[$orderIdx[$pid]]['page_from'] + 1;
        $rep = array_sum(array_map(fn($p) => $p['page_to'] - $p['page_from'] + 1, $reported));
        $imp = (array)Settings::get('nw_import', []);
        $impPages = isset($imp['pages']) ? (int)$imp['pages'] : null;
        $sumOk = $done + $openPages === $total && $planned + $back + $rep === $openPages && ($impPages === null || $impPages === $total);
        $checks[] = ['id' => 3, 'name' => 'Seitensumme stimmt mit dem Import', 'short' => 'Seitensumme', 'ok' => $sumOk,
            'detail' => "Import: " . ($impPages ?? $total) . " Seiten / " . count($units) . " Unterkapitel. Erledigt $done + geplant $planned" . ($back ? " + Rückstand $back" : '') . ($rep ? " + gemeldet $rep" : '') . ' = ' . ($done + $planned + $back + $rep) . ($sumOk ? '.' : ' – stimmt nicht mit ' . $total . ' überein.')];

        // 4) nichts an Sonntagen/freien Tagen, keine Doppelbuchung mit festen Terminen
        $badDays = []; $ownDays = 0;
        $stStart = self::settings()['start'];
        $oldToday = 0;
        foreach ($rows as $row) {
            $t = self::dayType($row['day']);
            if ($t === 'lern') continue;
            if ($row['day'] < $stStart) { $oldToday++; continue; }   // Update 17: heute noch aus dem alten Plan (vor dem neuen Start) – bleibt, bis du es erledigst
            if (isset($fixedPart[(int)$row['part_id']])) { $ownDays++; continue; }   // von dir selbst dorthin verschoben: erlaubt, nur erwähnt
            $badDays[] = (new DateTimeImmutable($row['day']))->format('j.n.') . ' (' . ($t === 'frei' ? 'frei' : ($t === 'sonntag' ? 'Sonntag' : $t)) . ')';
        }
        $clash = [];
        $horizon = (new DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d');
        foreach (Db::all("SELECT id, day, start_time, minutes, title FROM d3_tms_sessions WHERE day >= ? AND day <= ? AND status = 'geplant' AND kind LIKE 'nw\\_%' AND start_time IS NOT NULL", [$today, $horizon]) as $x) {
            $a = strtotime($x['day'] . ' ' . $x['start_time']); $b = $a + 60 * (int)$x['minutes'];
            foreach (Calendar::eventsForDay($x['day']) as $e) {
                if ($e['origin'] === 'study' || $e['all_day'] || !$e['fixed']) continue;
                if (strtotime($e['start_at']) < $b && strtotime($e['end_at']) > $a) $clash[] = (new DateTimeImmutable($x['day']))->format('j.n.') . ' ' . substr($x['start_time'], 0, 5) . ' ' . $x['title'] . ' / ' . $e['title'];
            }
        }
        $checks[] = ['id' => 4, 'name' => 'Nichts an Sonntagen, freien Tagen oder auf festen Terminen', 'short' => 'Sonntag/frei/Termin', 'ok' => !$badDays && !$clash,
            'detail' => $badDays || $clash ? trim(($badDays ? 'Stoff an: ' . implode(', ', array_slice(array_unique($badDays), 0, 5)) . '. ' : '') . ($clash ? 'Überschneidung: ' . implode(', ', array_slice($clash, 0, 3)) : '')) : 'Keine Lernblöcke an Sonntagen oder freien Tagen, keine Überschneidung mit festen Terminen (nächste 14 Tage).' . ($ownDays ? " $ownDays selbst verschobene(r) Block/Blöcke an einem Sonntag oder freien Tag – von dir so gewollt." : '')];

        // 5) Reihenfolge folgt der Fach- und Buchreihenfolge (selbst verschobene Blöcke ausgenommen)
        $prev = -1; $wrong = []; $bufN = 0;
        foreach ($rows as $row) {
            $pid = (int)$row['part_id'];
            if (($row['slot'] ?? '') === 'puffer') { $bufN++; continue; }
            if ($row['day'] < $stStart) continue;   // Update 17: Rest des alten Plans vor dem neuen Start   // Update 17: verpasste Teile im Pufferblock sind bewusst außer der Reihe
            if (!$pid || isset($fixedPart[$pid]) || !isset($orderIdx[$pid])) continue;
            if ($orderIdx[$pid] < $prev) $wrong[] = $fmtU($open[$orderIdx[$pid]]['unit']) . ' am ' . (new DateTimeImmutable($row['day']))->format('j.n.');
            $prev = max($prev, $orderIdx[$pid]);
        }
        $checks[] = ['id' => 5, 'name' => 'Reihenfolge wie eingestellt (Fach, Kapitel, Unterkapitel, Teil)', 'short' => 'Reihenfolge', 'ok' => !$wrong, 'detail' => $wrong ? 'Außer der Reihe: ' . implode(', ', array_slice($wrong, 0, 5)) : 'Die Reihenfolge stimmt' . ($fixedPart ? ' (' . count($fixedPart) . ' selbst verschobene Blöcke ausgenommen)' : '') . ($bufN ? ' (' . $bufN . ' verpasste Teile im Pufferblock ausgenommen)' : '') . (self::newRules(self::settings()['switch_day']) && !empty(self::settings()['interleave']) ? ' Phase 2: Biologie, Mathematik und Physik im Wechsel, je Fach in Buchreihenfolge.' : '')];

        // 6) Erledigtes bleibt erledigt
        $snap = (array)Settings::get('nw_done_snap', []);
        $drop = []; $newSnap = [];
        foreach ($units as $u) {
            $d = $u['status'] === 'gelernt' ? $u['pages'] : ($u['pages_done_to'] !== null ? max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1) : 0);
            $newSnap[$u['id']] = $d;
            if (isset($snap[$u['id']]) && $d < (int)$snap[$u['id']]) $drop[] = $fmtU($u) . ': ' . $snap[$u['id']] . ' → ' . $d . ' Seiten';
        }
        $doneParts = (int)Db::value("SELECT COUNT(*) FROM d3_nw_parts WHERE status = 'erledigt'");
        $checks[] = ['id' => 6, 'name' => 'Erledigtes bleibt erledigt', 'short' => 'Erledigtes', 'ok' => !$drop, 'detail' => $drop ? 'Weniger erledigte Seiten als zuletzt: ' . implode(', ', array_slice($drop, 0, 5)) . '. Wurde der Plan neu importiert oder ein Seitenende geändert?' : "$done Seiten erledigt ($doneParts Teile), nichts ist zurückgefallen."];
        if (!$drop) Settings::set('nw_done_snap', $newSnap);

        // 7) Anzeige = Datenbank (getrennt gerechnet)
        $sql = Db::one("SELECT COUNT(*) n, COALESCE(SUM(IF(u.end_missing = 1, 0, u.page_to - u.page_from + 1)), 0) pages,
            COALESCE(SUM(CASE WHEN u.end_missing = 1 THEN 0 WHEN u.status = 'gelernt' THEN u.page_to - u.page_from + 1 WHEN u.pages_done_to IS NULL THEN 0 ELSE GREATEST(0, LEAST(u.page_to, u.pages_done_to) - u.page_from + 1) END), 0) done,
            SUM(u.status = 'gelernt') units_done
            FROM d3_nw_units u JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE u.active = 1 AND u.learn = 1 AND s.phase = 'NW'");
        $ov = self::overview(false);
        $p = $ov['progress'];
        $planSql = (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE day >= ? AND status IN ('geplant','erledigt','verpasst')", [self::settings()['start']]);
        $planOv = array_sum(array_map('count', $ov['plan']));
        $diff = [];
        if ((int)$sql['n'] !== $p['units_total']) $diff[] = "Unterkapitel {$p['units_total']} statt {$sql['n']}";
        if ((int)$sql['pages'] !== $p['pages_total']) $diff[] = "Seiten {$p['pages_total']} statt {$sql['pages']}";
        if ((int)$sql['done'] !== $p['pages_done']) $diff[] = "erledigte Seiten {$p['pages_done']} statt {$sql['done']}";
        if ((int)$sql['units_done'] !== $p['units_done']) $diff[] = "erledigte Unterkapitel {$p['units_done']} statt {$sql['units_done']}";
        if ($planSql !== $planOv) $diff[] = "Planzeilen $planOv statt $planSql";
        $checks[] = ['id' => 7, 'name' => 'Anzeige stimmt mit der Datenbank', 'short' => 'Anzeige', 'ok' => !$diff, 'detail' => $diff ? 'Abweichung: ' . implode(', ', $diff) : "Angezeigt: {$p['pages_done']} von {$p['pages_total']} Seiten, {$p['units_done']} von {$p['units_total']} Unterkapiteln – identisch mit der Datenbank."];

        // 8) keine doppelten oder verwaisten Einträge
        $orph = []; $orphTxt = [];
        foreach ($rows as $row) {
            $pid = $row['part_id'] !== null ? (int)$row['part_id'] : 0;
            $why = null;
            if (!(int)$row['active'] || !(int)$row['learn']) $why = 'Unterkapitel nicht mehr im Import';
            elseif (!$pid) $why = 'ohne Teil-ID';
            elseif (!isset($partUnit[$pid])) $why = 'Teil gibt es nicht mehr';
            elseif (!isset($orderIdx[$pid])) $why = 'Teil ist schon erledigt';
            if ($why) { $orph[] = (int)$row['id']; $orphTxt[] = (new DateTimeImmutable($row['day']))->format('j.n.') . ' S. ' . $row['page_from'] . '–' . $row['page_to'] . ": $why"; }
        }
        $sDup = [];
        foreach ($sess as $x) if ($x['status'] === 'geplant' && $x['day'] >= $today && $x['part']) $sDup[$x['part']] = ($sDup[$x['part']] ?? 0) + 1;
        $sDup = array_filter($sDup, fn($n) => $n > 1);
        $noRow = count(array_filter($sess, fn($x) => $x['status'] === 'geplant' && $x['day'] >= $today && $x['plan_id'] && !in_array($x['plan_id'], array_map(fn($r) => (int)$r['id'], $rows), true)));
        $checks[] = ['id' => 8, 'name' => 'Keine doppelten oder verwaisten Einträge', 'short' => 'verwaiste Einträge', 'ok' => !$orph && !$sDup && !$noRow,
            'detail' => $orph || $sDup || $noRow ? trim(($orph ? count($orph) . ' verwaiste Planzeile(n): ' . implode(', ', array_slice($orphTxt, 0, 3)) . '. ' : '') . ($sDup ? count($sDup) . ' Teil(e) doppelt im Kalender. ' : '') . ($noRow ? "$noRow Lernblock/-blöcke ohne Planzeile." : '')) : 'Keine Dubletten, keine verwaisten Einträge.'];
        $orphans = $orph;

        // 9) Update 13: Phase 1 nur Chemie (bis phase1_end), übrige Fächer erst in Phase 2; offene Chemie darf in Phase 2 nachgeholt werden
        $st = self::settings();
        $phBad = []; $catchUp = 0;
        if (!empty($st['phase1_end'])) foreach ($rows as $row) {
            $u = $byUnit[(int)$row['unit_id']] ?? null;
            if (!$u || isset($fixedPart[(int)$row['part_id']])) continue;
            $up = self::phaseOfUnit($u); $dp = self::phaseOfDay($row['day']);
            if ($up === 2 && $dp === 1) $phBad[] = $fmtU($u) . ' am ' . (new DateTimeImmutable($row['day']))->format('j.n.') . ' (Phase 1 ist nur Chemie)';
            if ($row['day'] > self::lastNewDay()) $phBad[] = $fmtU($u) . ' am ' . (new DateTimeImmutable($row['day']))->format('j.n.') . ' (in Phase 3 kein neuer Stoff)';
            elseif ($up === 1 && $dp === 2) $catchUp++;
        }
        $checks[] = ['id' => 9, 'name' => 'Phasen: bis ' . (!empty($st['phase1_end']) ? (new DateTimeImmutable($st['phase1_end']))->format('j.n.') : '–') . ' nur Chemie, danach der Rest', 'short' => 'Phasen', 'ok' => !$phBad,
            'detail' => $phBad ? implode(', ', array_slice($phBad, 0, 5)) : (empty($st['phase1_end']) ? 'Phasen sind ausgeschaltet.' : 'Phase 1 enthält nur Chemie.' . ($catchUp ? " $catchUp Chemie-Teil(e) werden in Phase 2 nachgeholt." : ''))];

        // 10) Update 13: Obergrenze je Lerntag (day_cap) und Woche – selbst verschobene Blöcke zählen als von dir bestätigt
        $capBad = [];
        if ((int)$st['day_cap'] > 0) {
            $perDay = [];
            foreach (Db::all("SELECT day, SUM(minutes) m FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0 AND kind IN ('nw_lernen','nw_test','nw_untertest','nw_reserve','nw_reparatur','nw_puffer','nw_wdh') GROUP BY day", [$today]) as $x) $perDay[$x['day']] = (int)$x['m'];
            $weeks = [];
            foreach ($perDay as $d => $m) {
                if ($m > (int)$st['day_cap'] + self::TOLERANCE) $capBad[] = (new DateTimeImmutable($d))->format('j.n.') . " $m min";
                $w = (new DateTimeImmutable($d))->modify('monday this week')->format('Y-m-d');
                $weeks[$w]['m'] = ($weeks[$w]['m'] ?? 0) + $m; $weeks[$w]['n'] = ($weeks[$w]['n'] ?? 0) + 1;
            }
            // Wochen, deren Pensum du ausdrücklich übernommen hast (d3_nw_weeks), gelten als bestätigt
            $accepted = Aggregator::hasTable('d3_nw_weeks') ? array_flip(array_column(Db::all('SELECT monday FROM d3_nw_weeks WHERE accepted_at IS NOT NULL'), 'monday')) : [];
            foreach ($weeks as $w => $x) if ($x['m'] > $x['n'] * ((int)$st['day_cap'] + self::TOLERANCE) && !isset($accepted[$w])) $capBad[] = 'Woche ab ' . (new DateTimeImmutable($w))->format('j.n.') . ': ' . $x['m'] . ' min';
        }
        $checks[] = ['id' => 10, 'name' => 'Obergrenze ' . (int)$st['day_cap'] . ' min je Lerntag eingehalten', 'short' => 'Obergrenze', 'ok' => !$capBad,
            'detail' => $capBad ? 'Über der Obergrenze: ' . implode(', ', array_slice($capBad, 0, 5)) : ((int)$st['day_cap'] > 0 ? 'Kein Lerntag und keine Woche über der Obergrenze.' : 'Keine Obergrenze eingestellt.')];

        // 11) Update 17 Lernphase: lernfreie Woche ohne Planblock, neuer Plan erst ab dem Stichtag, kein neuer Stoff an Sonntagen
        if (self::newRules($st['switch_day'] ?? null) && !empty($st['pause_from'])) {
            $pb = [];
            foreach (Db::all("SELECT day, kind FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND day >= ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0", [$st['pause_from'], $st['pause_to'], $today]) as $x) $pb[] = (new DateTimeImmutable($x['day']))->format('j.n.') . ' ' . (self::KINDS[$x['kind']] ?? $x['kind']);
            $early = (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE status = 'geplant' AND day >= ? AND day < ? AND day >= ?", [$st['pause_from'], $st['switch_day'], $today]);
            $sun = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE kind = 'nw_lernen' AND status = 'geplant' AND fix = 0 AND day >= ? AND DAYOFWEEK(day) = 1", [$today]);
            $ok11 = !$pb && !$early && !$sun;
            $checks[] = ['id' => 11, 'name' => 'Lernfreie Woche ' . (new DateTimeImmutable($st['pause_from']))->format('j.n.') . '–' . (new DateTimeImmutable($st['pause_to']))->format('j.n.') . ' frei, neuer Plan ab ' . (new DateTimeImmutable($st['switch_day']))->format('j.n.'), 'short' => 'Lernfreie Woche', 'ok' => $ok11,
                'detail' => $ok11 ? 'Kein Lernblock in der lernfreien Woche, kein neuer Stoff an Sonntagen, der neue Plan beginnt am Stichtag.' : trim(($pb ? 'Blöcke in der lernfreien Woche: ' . implode(', ', array_slice($pb, 0, 5)) . '. ' : '') . ($early ? "$early Planzeile(n) vor dem Stichtag. " : '') . ($sun ? "$sun Lernblock/-blöcke an Sonntagen." : ''))];
        }

        $bad = array_values(array_filter($checks, fn($c) => !$c['ok']));
        $summary = $bad ? count($bad) . ' von ' . count($checks) . ' Prüfungen mit Befund: ' . implode(', ', array_map(fn($c) => $c['name'], $bad)) . '.'
            : 'Plan vollständig: ' . count($units) . ' Unterkapitel, ' . $total . ' Seiten – ' . $done . ' erledigt, ' . $planned . ' geplant' . ($rep ? ', ' . $rep . ' passen nicht bis zum Ende (gemeldet)' : '') . '.';
        return ['status' => $bad ? 'problem' : 'ok', 'summary' => $summary, 'checks' => $checks, 'at' => now()->format('Y-m-d H:i:s'), 'orphans' => $orphans,
            'counts' => ['units' => count($units), 'pages' => $total, 'done' => $done, 'planned' => $planned, 'backlog' => $back, 'reported' => $rep, 'parts' => array_sum(array_map('count', $parts)), 'open_parts' => count($open)]];
    }

    /** Vollständigkeit je Fach und Kapitel: Seiten im Import / im Plan / erledigt */
    public static function completeness(): array
    {
        $units = self::units();
        $planned = [];
        if (self::partsReady()) {
            $open = self::openParts($units);
            $byPart = [];
            foreach ($open as $p) $byPart[$p['part_id']] = $p;
            foreach (Db::all("SELECT DISTINCT part_id FROM d3_nw_plan WHERE status = 'geplant' AND day >= ? AND part_id IS NOT NULL", [today()]) as $r) {
                $p = $byPart[(int)$r['part_id']] ?? null;
                if ($p) $planned[$p['unit']['id']] = ($planned[$p['unit']['id']] ?? 0) + $p['page_to'] - $p['page_from'] + 1;
            }
        }
        $out = [];
        foreach ($units as $u) {
            $done = $u['status'] === 'gelernt' ? $u['pages'] : ($u['pages_done_to'] !== null ? max(0, min($u['page_to'], $u['pages_done_to']) - $u['page_from'] + 1) : 0);
            $s = &$out[$u['subject_id']];
            $s['name'] ??= $u['subject'];
            $s['pages'] = ($s['pages'] ?? 0) + $u['pages']; $s['planned'] = ($s['planned'] ?? 0) + ($planned[$u['id']] ?? 0); $s['done'] = ($s['done'] ?? 0) + $done;
            $s['units'] = ($s['units'] ?? 0) + 1; $s['units_done'] = ($s['units_done'] ?? 0) + (int)($u['status'] === 'gelernt');
            $c = &$s['chapters'][$u['chapter_id']];
            $c['nr'] ??= $u['chapter_nr']; $c['title'] ??= $u['chapter_title'];
            $c['pages'] = ($c['pages'] ?? 0) + $u['pages']; $c['planned'] = ($c['planned'] ?? 0) + ($planned[$u['id']] ?? 0); $c['done'] = ($c['done'] ?? 0) + $done;
            $c['units'] = ($c['units'] ?? 0) + 1;
            $c['missing'] = ($c['missing'] ?? 0) + max(0, $u['pages'] - $done - ($planned[$u['id']] ?? 0));
            unset($s, $c);
        }
        foreach ($out as &$s) { $s['chapters'] = array_values($s['chapters']); $s['missing'] = array_sum(array_column($s['chapters'], 'missing')); }
        unset($s);
        $list = array_values($out);
        return ['subjects' => $list, 'total' => ['pages' => array_sum(array_column($list, 'pages')), 'planned' => array_sum(array_column($list, 'planned')), 'done' => array_sum(array_column($list, 'done')),
            'missing' => array_sum(array_column($list, 'missing')), 'units' => array_sum(array_column($list, 'units'))], 'left_pages' => (int)(Settings::get('nw_last', [])['left_pages'] ?? 0)];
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
            'accepted_at' => $saved['accepted_at'] ?? null, 'planned_text' => self::fmtMin($planned), 'total_text' => self::fmtMin($p['total'])] + self::weekCaps($rows, (int)$p['total'], $planned);
    }

    /** Update 13 (B4): Obergrenze je Tag, Rückstand höchstens +15 % je Woche, Zähler „geplant x von y“ */
    public static function weekCaps(array $rows, int $total, int $planned): array
    {
        $st = self::settings();
        $cap = (int)($st['day_cap'] ?? 0);
        $maxTotal = (int)round($total * (1 + (float)($st['backlog_max'] ?? 0.15)));
        $over = [];
        foreach ($rows as $r) if ($cap > 0 && $r['learn'] && $r['minutes'] > $cap) $over[] = $r['day'];
        $learnDays = count(array_filter($rows, fn($r) => $r['learn']));
        return ['day_cap' => $cap, 'over_cap_days' => $over, 'max_total' => $maxTotal, 'cap_total' => $cap > 0 ? $cap * $learnDays : null,
            'counter_text' => 'geplant ' . self::fmtMin($planned) . ' von ' . self::fmtMin($total),
            'cap_note' => $cap > 0 && $total > $cap * $learnDays ? 'Mehr als ' . $cap . ' min je Lerntag wären nötig. Der Rest wird höchstens bis +15 % auf spätere Wochen verteilt; darüber warnt der Plan ehrlich.' : null];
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
            || (int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE day < ? AND status IN ('geplant','erledigt')", [$day]) > 0;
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
        // Planzeile: erledigt mit den wirklich gelesenen Seiten; nichts gelesen = verpasst. Der Teil bleibt offen, bis seine letzte Seite gelesen ist.
        if (isset($ref['plan_id'])) {
            if ($upTo >= $pf) Db::run("UPDATE d3_nw_plan SET status = 'erledigt', page_to = ? WHERE id = ?", [min($pt, $upTo), (int)$ref['plan_id']]);
            else Db::run("UPDATE d3_nw_plan SET status = 'verpasst' WHERE id = ?", [(int)$ref['plan_id']]);
        }
        $pid = self::partIdForRef($ref);
        if ($pid) Db::run("UPDATE d3_nw_parts SET status = 'erledigt', done_at = NOW() WHERE id = ? AND status = 'offen' AND page_to <= ?", [$pid, $done]);
        self::syncParts();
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
        Settings::set('nw_done_snap', null);   // von dir geändert: Vergleichsstand für „Erledigtes bleibt erledigt“ neu setzen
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

    public static function overview(bool $full = true): array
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
        // Anzeige liest nur den gespeicherten Plan (nie neu rechnen); feste Reihenfolge: Tag, Fach, Kapitel, Unterkapitel, Teil
        $rank = [];
        foreach ($imported ? self::subjects() : [] as $i => $sub) $rank[(int)$sub['id']] = $i;
        $rows = Db::all("SELECT p.*, u.title, u.unit_nr, u.sort usort, u.subject_id, s.name subject, c.nr chapter_nr FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.day >= ? AND p.status IN ('geplant','erledigt','verpasst') ORDER BY p.day, p.id", [$s['start']]);
        usort($rows, fn($a, $b) => strcmp($a['day'], $b['day']) ?: ($rank[(int)$a['subject_id']] ?? 99) <=> ($rank[(int)$b['subject_id']] ?? 99) ?: (int)$a['usort'] <=> (int)$b['usort'] ?: (int)$a['part_no'] <=> (int)$b['part_no'] ?: (int)$a['id'] <=> (int)$b['id']);
        foreach ($rows as $p) {
            $plan[$p['day']][] = ['id' => (int)$p['id'], 'unit_id' => (int)$p['unit_id'], 'part_id' => isset($p['part_id']) ? (int)$p['part_id'] : null, 'title' => $p['title'], 'code' => trim((string)$p['chapter_nr']) . ($p['unit_nr'] !== null ? '.' . (int)$p['unit_nr'] : ''), 'subject' => $p['subject'], 'chapter_nr' => $p['chapter_nr'], 'part_no' => (int)$p['part_no'], 'part_of' => (int)$p['part_of'],
                'page_from' => (int)$p['page_from'], 'page_to' => (int)$p['page_to'], 'est_min' => (int)$p['est_min'], 'status' => $p['status']];
        }
        $futurePlanned = array_filter(array_keys($plan), fn($d) => $d >= $from);
        $lastPlanned = $futurePlanned ? max($futurePlanned) : null;
        $spare = $lastPlanned ? count(array_filter($count['lern_days'], fn($d) => $d > $lastPlanned && $d <= $lastNew)) : $remDays;
        $remPages = $pagesTotal - $pagesDone;
        $last = Settings::get('nw_last', null);
        $reserve = self::reserveDays();
        $week = null;
        if ($imported && $full) { try { $w = self::week(); $week = ['monday' => $w['monday'], 'total' => $w['total'], 'planned' => $w['planned'], 'ampel' => $w['ampel'], 'text' => $w['text'], 'accepted_at' => $w['accepted_at'], 'deficit' => $w['deficit']]; } catch (Throwable $e) { app_log('Wochenpensum: ' . $e->getMessage()); } }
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
            'check' => Settings::get('nw_check_last', null), 'version' => $full && Aggregator::hasTable('d3_nw_plan_versions') ? Db::one('SELECT id, created_at, reason, parts_planned, pages_planned FROM d3_nw_plan_versions ORDER BY id DESC LIMIT 1') : null,
        ];
    }
}
