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
        'start' => '2026-12-16', 'end' => '2027-01-31', 'buffer' => 0.92, 'min_per_page' => 4.0, 'test_min' => 20,
        'rel_factor' => [1 => 0.9, 2 => 1.0, 3 => 1.1], 'factors' => [], 'order' => [], 'upload_limit' => null,
        'keep_photos' => 'bis_pruefung', 'free_tier_ok' => false,
    ];
    /** Fachfaktoren nach Fachname (konfigurierbar) */
    public const FACTOR_GUESS = ['bio' => 1.0, 'chem' => 1.15, 'phys' => 1.25, 'math' => 1.2];
    public const FREE_SEED = [
        ['2026-12-24', 'Heiligabend', 'optional', 0], ['2026-12-25', '1. Weihnachtstag', 'feiertag', 1], ['2026-12-26', '2. Weihnachtstag', 'feiertag', 1],
        ['2026-12-31', 'Silvester', 'optional', 0], ['2027-01-01', 'Neujahr', 'feiertag', 1], ['2027-01-06', 'Heilige Drei Könige', 'feiertag', 1],
    ];
    public const KINDS = ['nw_lernen' => 'Unterkapitel lernen', 'nw_test' => 'Abschlusstest 20 min', 'nw_reserve' => 'Reserve', 'nw_sonntag' => 'Sonntagstest', 'nw_final' => 'Großer Abschlusstest'];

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
        return self::available() && (int)Db::value('SELECT COUNT(*) FROM d3_nw_units WHERE active = 1') > 0;
    }

    // ------------------------------------------------------------------ Einstellungen

    public static function settings(): array
    {
        $s = array_replace(self::DEFAULTS, (array)Settings::get('nw', []));
        $s['rel_factor'] = array_replace(self::DEFAULTS['rel_factor'], (array)$s['rel_factor']);
        $s['mpp_calibrated'] = Settings::get('nw_mpp_cal', null);
        $s['mpp'] = (float)($s['mpp_calibrated']['mpp'] ?? $s['min_per_page']);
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
        if ($f && $f['kind'] === 'feiertag' && !$free) throw new InvalidArgumentException('Gesetzliche Feiertage bleiben frei. Wenn du trotzdem lernen willst: im Kalender einen eigenen Block anlegen.');
        if ($f && $f['kind'] === 'optional') Db::run('UPDATE d3_free_days SET free = ? WHERE day = ?', [(int)$free, $day]);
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

    /** Zählung der Tage von $from bis Phasenende (Test: Start 16.12. → 36 Lerntage, 7 Sonntage, 4 freie Tage) */
    public static function countDays(?string $from = null): array
    {
        $s = self::settings();
        $from = max($from ?? $s['start'], $s['start']);
        $c = ['calendar' => 0, 'lern' => 0, 'sonntag' => 0, 'frei' => 0, 'lern_days' => []];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $s['end']; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $c['calendar']++;
            $t = self::dayType($day);
            $isSun = (int)$d->format('N') === 7;
            if ($t === 'frei') $c['frei']++;
            elseif ($isSun) $c['sonntag']++;   // inklusive Abschlusstag 31.1.
            else { $c['lern']++; $c['lern_days'][] = $day; }
        }
        return $c;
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
    public static function units(bool $onlyActive = true): array
    {
        $subs = self::subjects();
        $rank = [];
        foreach ($subs as $i => $s) $rank[(int)$s['id']] = $i;
        $rows = Db::all('SELECT u.*, c.nr chapter_nr, c.title chapter_title, c.relevance ch_relevance, c.relevance_src, s.name subject, s.skey, s.book
            FROM d3_nw_units u JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id' . ($onlyActive ? ' WHERE u.active = 1' : '') . ' ORDER BY u.sort, u.id');
        usort($rows, fn($a, $b) => ($rank[(int)$a['subject_id']] ?? 99) <=> ($rank[(int)$b['subject_id']] ?? 99) ?: (int)$a['sort'] <=> (int)$b['sort']);
        $bySub = [];
        foreach ($subs as $s) $bySub[(int)$s['id']] = $s;
        return array_map(fn($u) => self::presentUnit($u, $bySub[(int)$u['subject_id']] ?? ['skey' => $u['skey'], 'name' => $u['subject']]), $rows);
    }

    public static function presentUnit(array $u, array $subject): array
    {
        $st = self::settings();
        $rel = $u['relevance'] !== null ? (int)$u['relevance'] : ($u['ch_relevance'] !== null ? (int)$u['ch_relevance'] : null);
        $pages = (int)$u['page_to'] - (int)$u['page_from'] + 1;
        $fac = self::factorFor($subject);
        $rf = (float)$st['rel_factor'][$rel ?? 2];
        $effort = $pages * $fac * $rf * ($u['compact'] ? 0.35 : 1.0);
        return ['id' => (int)$u['id'], 'subject_id' => (int)$u['subject_id'], 'subject' => $u['subject'], 'skey' => $u['skey'], 'book' => $u['book'],
            'chapter_id' => (int)$u['chapter_id'], 'chapter_nr' => $u['chapter_nr'], 'chapter_title' => $u['chapter_title'], 'title' => $u['title'],
            'page_from' => (int)$u['page_from'], 'page_to' => (int)$u['page_to'], 'pages' => $pages, 'relevance' => $rel, 'relevance_known' => $rel !== null,
            'factor' => $fac, 'effort' => round($effort, 2), 'status' => $u['status'], 'pages_done_to' => $u['pages_done_to'] !== null ? (int)$u['pages_done_to'] : null,
            'learned_at' => $u['learned_at'], 'compact' => (bool)$u['compact'], 'active' => (bool)$u['active'], 'sort' => (int)$u['sort']];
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

    // ------------------------------------------------------------------ Planung

    /** Feste Lernzeit des Tages (Inhalt) = Puffer × Sonntagszeit − Abschlusstest */
    public static function contentCap(string $day): int
    {
        $s = self::settings();
        $avail = TmsPlan::availOn($day);
        return max(0, (int)floor($avail * $s['buffer']) - (int)$s['test_min']);
    }

    /**
     * Verteilung: Einheiten in fester Reihenfolge zusammenhängend auf Tage, so dass max(Last/Kapazität) minimal ist.
     * $items: [['key'=>…, 'est'=>Minuten], …], $caps: [Tag => Minuten]. Rückgabe ['days' => [Tag => [Index…]], 'ratio' => r, 'ok' => bool]
     */
    public static function partition(array $items, array $caps): array
    {
        $n = count($items);
        $days = array_keys($caps);
        if ($n === 0) return ['days' => [], 'ratio' => 0.0, 'ok' => true];
        if (!$days || max($caps) <= 0) return ['days' => [], 'ratio' => INF, 'ok' => false];
        $fill = function (float $r) use ($items, $caps, $days, $n): ?array {
            $i = 0; $out = [];
            foreach ($days as $d) {
                $lim = $r * $caps[$d] + 1e-6;
                $load = 0.0;
                while ($i < $n && $load + $items[$i]['est'] <= $lim) { $out[$d][] = $i; $load += $items[$i]['est']; $i++; }
                if ($i >= $n) break;
            }
            return $i >= $n ? $out : null;
        };
        $hi = 1.0;
        $guard = 0;
        while ($fill($hi) === null && $guard++ < 12) $hi *= 2;
        if ($fill($hi) === null) return ['days' => [], 'ratio' => INF, 'ok' => false];
        $lo = 0.0;
        for ($k = 0; $k < 40; $k++) { $mid = ($lo + $hi) / 2; if ($fill($mid) !== null) $hi = $mid; else $lo = $mid; }
        return ['days' => $fill($hi), 'ratio' => $hi, 'ok' => $hi <= 1.0 + 1e-6];
    }

    /** Offene Einheiten → Planungs-Stücke (zu lange Unterkapitel in Teile zerlegt) */
    public static function pieces(array $units, int $refCap): array
    {
        $s = self::settings();
        $out = [];
        foreach ($units as $u) {
            if ($u['status'] === 'gelernt') continue;
            $from = $u['pages_done_to'] !== null ? max($u['page_from'], $u['pages_done_to'] + 1) : $u['page_from'];
            if ($from > $u['page_to']) continue;
            $pages = $u['page_to'] - $from + 1;
            $perPage = $u['effort'] / max(1, $u['pages']);
            $est = $pages * $perPage * $s['mpp'];
            $parts = $refCap > 0 && $est > $refCap ? (int)ceil($est / $refCap) : 1;
            $parts = min($parts, $pages);
            $size = $pages / $parts;
            for ($p = 0; $p < $parts; $p++) {
                $pf = $from + (int)round($p * $size);
                $pt = $p === $parts - 1 ? $u['page_to'] : $from + (int)round(($p + 1) * $size) - 1;
                $eff = ($pt - $pf + 1) * $perPage;
                $out[] = ['unit' => $u, 'part_no' => $p + 1, 'part_of' => $parts, 'page_from' => $pf, 'page_to' => $pt, 'effort' => $eff, 'est' => $eff * $s['mpp']];
            }
        }
        return $out;
    }

    /**
     * Plan neu verteilen (ab heute bzw. morgen). Wird von TmsPlan::generate aufgerufen, solange Phase NW aktiv ist.
     * Rückgabe wie TmsPlan::generate.
     */
    public static function generate(string $reason = 'Neu geplant', ?string $from = null): array
    {
        $s = self::settings();
        self::$warnings = [];
        self::$freeCache = null;
        $start = $from !== null ? max($from, $s['start']) : max(today(), $s['start']);   // $from nur für den Selbsttest
        // Heute nur, wenn das Lernfenster noch mindestens 45 min offen ist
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
            // alles Geplante ab Start (nicht fix) entfernen – auch alte Einheiten anderer Untertests (Phase NW: nur Nat)
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0)", [$start]);
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]);
            Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND status = 'geplant'", [$start]);
            // Rückstände (Update 10) bleiben; fixe NW-Einheiten (selbst verschoben) bleiben an ihrem Tag
            $fixedUnits = []; $fixedMin = [];
            foreach (Db::all("SELECT day, minutes, kind, ref_json FROM d3_tms_sessions WHERE day >= ? AND (fix = 1 OR status = 'erledigt' OR status = 'rueckstand')", [$start]) as $f) {
                $ref = $f['ref_json'] ? (array)json_decode((string)$f['ref_json'], true) : [];
                if ($f['kind'] === 'nw_lernen' && isset($ref['unit_id'])) $fixedUnits[(int)$ref['unit_id'] . ':' . (int)($ref['part_no'] ?? 1)] = true;
                $fixedMin[$f['day']] = ($fixedMin[$f['day']] ?? 0) + (int)$f['minutes'];
            }
            $units = self::units();
            $count = self::countDays($start);
            $lastNew = (new DateTimeImmutable($s['end']))->modify('-1 day')->format('Y-m-d');
            $caps = [];
            foreach ($count['lern_days'] as $d) if ($d <= $lastNew) $caps[$d] = max(0, self::contentCap($d) - ($fixedMin[$d] ?? 0));
            $positive = array_values(array_filter($caps, fn($c) => $c > 0));
            sort($positive);
            $refCap = $positive ? $positive[(int)floor(count($positive) / 2)] : 0;
            $pieces = array_values(array_filter(self::pieces($units, $refCap), fn($p) => !isset($fixedUnits[$p['unit']['id'] . ':' . $p['part_no']])));
            $res = self::partition(array_map(fn($p) => ['est' => $p['est']], $pieces), $caps);
            Settings::set('nw_last', ['ratio' => is_finite($res['ratio']) ? round($res['ratio'], 3) : null, 'ok' => $res['ok'], 'at' => now()->format('Y-m-d H:i:s'), 'start' => $start, 'reason' => $reason]);
            if ($pieces && !$res['days']) {
                self::$warnings[] = ['day' => $start, 'text' => 'Der restliche Stoff passt nicht mehr bis ' . (new DateTimeImmutable($lastNew))->format('j.n.') . ' – es gibt keine Lernzeit an Lerntagen. Bitte Lernzeiten eintragen (Kalender → Woche planen).'];
            }
            // Plan schreiben und Tage in den Kalender legen
            $assigned = [];
            $overDays = []; $bufferDays = 0;
            foreach ($res['days'] as $day => $idx) foreach ($idx as $i) $assigned[$day][] = $pieces[$i];
            for ($d = new DateTimeImmutable($start); $d->format('Y-m-d') <= $s['end']; $d = $d->modify('+1 day')) {
                $day = $d->format('Y-m-d');
                $type = self::dayType($day);
                $avail = max(0, TmsPlan::availOn($day) - ($fixedMin[$day] ?? 0));
                $items = [];
                if ($type === 'lern' && !empty($assigned[$day])) {
                    $sum = 0;
                    foreach ($assigned[$day] as $p) {
                        $min = max(5, (int)round($p['est']));
                        Db::run('INSERT INTO d3_nw_plan (day, unit_id, part_no, part_of, page_from, page_to, effort, est_min) VALUES (?,?,?,?,?,?,?,?)',
                            [$day, $p['unit']['id'], $p['part_no'], $p['part_of'], $p['page_from'], $p['page_to'], round($p['effort'], 2), $min]);
                        $items[] = ['type' => 'nw_lernen', 'book' => 'nw', 'minutes' => $min, 'piece' => $p, 'plan_id' => (int)Db::pdo()->lastInsertId()];
                        $sum += $min;
                    }
                    $items[] = ['type' => 'nw_test', 'book' => 'nw', 'minutes' => (int)$s['test_min']];
                    $sum += (int)$s['test_min'];
                    // reine Rundungsreste (bis 5 min) beim längsten Block abziehen
                    if ($sum > $avail && $sum - $avail <= 5) {
                        $k = 0; foreach ($items as $i => $x) if ($x['type'] === 'nw_lernen' && $x['minutes'] > $items[$k]['minutes']) $k = $i;
                        $items[$k]['minutes'] -= $sum - $avail; $sum = $avail;
                    }
                    $rest = $avail - $sum;
                    if ($rest >= 10) $items[] = ['type' => 'nw_reserve', 'book' => 'nw', 'minutes' => $rest];
                    elseif ($rest > 0) $items[count($items) - 2]['minutes'] += $rest;
                    elseif ($rest < 0) $overDays[] = ['day' => $day, 'need' => $sum, 'avail' => $avail];
                    if ($rest >= 0 && $rest < $avail * (1 - $s['buffer']) - 1) $bufferDays++;
                } elseif ($type === 'lern' && $avail > 0 && $pieces === [] && self::imported()) {
                    // Stoff schon fertig: Reserve-Tag (Wiederholung)
                    $items[] = ['type' => 'nw_reserve', 'book' => 'nw', 'minutes' => $avail, 'done_all' => true];
                } elseif ($type === 'lern' && $avail > 0 && self::imported() && $day > max(array_keys($assigned) ?: [$start])) {
                    $items[] = ['type' => 'nw_reserve', 'book' => 'nw', 'minutes' => $avail, 'spare' => true];
                } elseif (in_array($type, ['sonntag', 'final'], true) && self::imported() && self::learnedBefore($day)) {
                    if ($avail >= 15) $items[] = ['type' => $type === 'final' ? 'nw_final' : 'nw_sonntag', 'book' => 'nw', 'minutes' => $avail];
                    elseif ($day > today()) self::$warnings[] = ['day' => $day, 'text' => 'Für den Sonntagstest ist keine Zeit eingetragen (mindestens 15 min).'];
                }
                if ($items) {
                    $r = TmsPlan::placeItems($day, $items);
                    $placed += $r['count']; $minutes += $r['minutes'];
                    if ($r['left'] && $day > today()) self::$warnings[] = ['day' => $day, 'text' => count($r['left']) . ' Block/Blöcke passen nicht in deine freien Zeiten (Termine, Training, Schlaf) – Lernfenster erweitern oder Termin verschieben.'];
                }
            }
            // Ehrliche Meldung: Puffer genutzt (ok) / Zeit reicht nicht (Optionen)
            if ($overDays) {
                $o = $overDays[0];
                self::$warnings[] = ['day' => $o['day'], 'type' => 'zu_voll', 'days' => $overDays, 'text' => 'An ' . count($overDays) . ' Lerntag(en) reicht deine Zeit nicht für den Stoff (z. B. ' . (new DateTimeImmutable($o['day']))->format('j.n.') . ": {$o['need']} min nötig, {$o['avail']} min eingetragen). Optionen: an diesen Tagen mehr Zeit eintragen, einen freien Tag zum Lerntag machen oder – nur mit deiner Bestätigung – Unterkapitel mit niedriger Relevanz im Kompaktmodus lernen."];
            }
            Settings::set('nw_last', (array)Settings::get('nw_last', []) + ['buffer_days' => $bufferDays, 'over_days' => count($overDays)]);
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
        // Kalibrierung: echte Minuten je Aufwandsseite (ab 3 Blöcken)
        $eff = (float)($ref['effort'] ?? 0);
        if ($eff > 0 && $upTo >= $pt) {
            $samples = (array)Settings::get('nw_mpp_samples', []);
            $samples[] = round($used / $eff, 3);
            $samples = array_slice($samples, -20);
            Settings::set('nw_mpp_samples', $samples);
            if (count($samples) >= 3) {
                $x = $samples; sort($x);
                $med = $x[intdiv(count($x), 2)];
                Settings::set('nw_mpp_cal', ['mpp' => round(max(2.0, min(10.0, $med)), 2), 'n' => count($samples), 'at' => today()]);
            }
        }
        return ['read_to' => $upTo, 'pages' => max(0, $upTo - $pf + 1), 'unit_status' => $unitStatus, 'replan' => !$full];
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
        foreach (Db::all('SELECT p.*, u.title, s.name subject, c.nr chapter_nr FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.day >= ? ORDER BY p.day, p.id', [$s['start']]) as $p) {
            $plan[$p['day']][] = ['unit_id' => (int)$p['unit_id'], 'title' => $p['title'], 'subject' => $p['subject'], 'chapter_nr' => $p['chapter_nr'], 'part_no' => (int)$p['part_no'], 'part_of' => (int)$p['part_of'],
                'page_from' => (int)$p['page_from'], 'page_to' => (int)$p['page_to'], 'est_min' => (int)$p['est_min'], 'status' => $p['status']];
        }
        $futurePlanned = array_filter(array_keys($plan), fn($d) => $d >= $from);
        $lastPlanned = $futurePlanned ? max($futurePlanned) : null;
        $spare = $lastPlanned ? count(array_filter($count['lern_days'], fn($d) => $d > $lastPlanned && $d <= $lastNew)) : $remDays;
        $remPages = $pagesTotal - $pagesDone;
        $last = Settings::get('nw_last', null);
        $relUnknown = $imported ? (int)Db::value('SELECT COUNT(*) FROM d3_nw_chapters c WHERE c.relevance IS NULL AND EXISTS (SELECT 1 FROM d3_nw_units u WHERE u.chapter_id = c.id AND u.active = 1)') : 0;
        return [
            'enabled' => self::enabled(), 'imported' => $imported, 'settings' => $s, 'today' => today(),
            'days' => ['total' => self::countDays($s['start']), 'remaining_learn' => $remDays, 'spare_days' => $spare],
            'progress' => ['pages_total' => $pagesTotal, 'pages_done' => $pagesDone, 'units_total' => count($units), 'units_done' => $unitsDone,
                'pages_per_day' => $remDays ? round($remPages / $remDays, 1) : null],
            'subjects' => array_map(function ($sub) use ($units) {
                $mine = array_values(array_filter($units, fn($u) => $u['subject_id'] === (int)$sub['id']));
                return ['id' => (int)$sub['id'], 'name' => $sub['name'], 'book' => $sub['book'], 'factor' => self::factorFor($sub), 'units' => count($mine),
                    'pages' => array_sum(array_column($mine, 'pages')), 'done' => count(array_filter($mine, fn($u) => $u['status'] === 'gelernt'))];
            }, $imported ? self::subjects() : []),
            'plan' => $plan, 'last_run' => $last, 'load_ratio' => $last['ratio'] ?? null,
            'free_days' => array_values(self::freeDays()), 'upload' => self::uploadLimit(), 'relevance_unknown' => $relUnknown,
            'today_plan' => $plan[today()] ?? [], 'warnings' => TmsPlan::conflicts(),
        ];
    }
}
