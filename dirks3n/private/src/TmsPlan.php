<?php
declare(strict_types=1);

/**
 * Phase 5: Regelbasierter Lernplan vom Planstart (14.12.2026) bis zum Testtag – reines PHP, keine KI.
 *
 * Phasen:  A (bis 28.2.)  alle Nat-Bücher Seite für Seite (~75 Seiten/Woche) + 2–3 kurze Strategie-Einheiten + Fakten lernen 1–2×
 *          B (1.3.–11.4.) rot/gelb wiederholen, mehr Simulationen
 *          C (12.4.–7.5.)  kein neuer Stoff, zwei Generalproben in echter Reihenfolge (reservierte Simulationen), letzte 2 Tage locker
 * Tagesregeln: Einheiten 25–60 min mit Pausen, Fächer abwechseln, fällige Wiederholungen zuerst, 12 % Puffer.
 * Verpasstes kommt automatisch zurück in die Warteschlange (der Plan wird ab heute neu verteilt).
 * Prioritäten (Phase 2) bestimmen, wem Lernen ausweicht und was Lernen verdrängen darf.
 */
final class TmsPlan
{
    public const PHASE_B = '2027-03-01';
    public const PHASE_C = '2027-04-12';
    public const ZT_START = '2026-12-27';
    public const DEFAULT_AVAIL = [1 => 120, 2 => 120, 3 => 120, 4 => 120, 5 => 120, 6 => 180, 7 => 150];
    public const DEFAULT_WINDOW = [1 => ['14:00', '21:30'], 2 => ['14:00', '21:30'], 3 => ['14:00', '21:30'], 4 => ['14:00', '21:30'], 5 => ['14:00', '21:00'], 6 => ['09:00', '20:00'], 7 => ['09:00', '20:00']];
    public const BUFFER = 0.12;
    public const BREAK = 10;
    public const SIM_MIN = ['mng' => 50, 'qfp' => 50, 'tv' => 50, 'dt' => 50, 'aps' => 25];
    public const KINDS = [
        'hinweise' => 'Hinweise lesen', 'lesen' => 'Lesen', 'einleitung' => 'Strategie lernen', 'simulation' => 'Simulation',
        'fl_ein' => 'Fakten lernen: Einprägen', 'fl_wieder' => 'Fakten lernen: Wiedergabe', 'karten' => 'Karteikarten', 'wiederholen' => 'Wiederholen',
        'natfragen' => 'Nat-Fragen', 'strategie' => 'Strategie-Training',
        'nw_lernen' => 'Unterkapitel lernen', 'nw_test' => 'Abschlusstest 20 min', 'nw_reserve' => 'Reserve', 'nw_sonntag' => 'Sonntagstest', 'nw_final' => 'Großer Abschlusstest', 'nw_untertest' => 'Andere Untertests', 'nw_reparatur' => 'Reparatur', 'nw_puffer' => 'Puffer', 'nw_wdh' => 'Wiederholung', 'nw_probe' => 'Probetest', 'zwischentest' => 'Zwischentest', 'boss' => 'Wochen-Boss', 'generalprobe' => 'Generalprobe', 'pause' => 'Pause', 'leicht' => 'Locker wiederholen',
    ];
    private const STRAT = ['mng', 'qfp', 'dt', 'aps', 'tv'];

    private static array $slotsCache = [];
    private static array $conflicts = [];

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_tms_sessions') && TmsStoff::available();
    }

    // ------------------------------------------------------------------ Einstellungen

    public static function settings(): array
    {
        $s = (array)Settings::get('tms_plan', []);
        $avail = self::DEFAULT_AVAIL;
        foreach ((array)($s['avail'] ?? []) as $d => $m) if ($d >= 1 && $d <= 7) $avail[(int)$d] = max(0, min(600, (int)$m));
        $win = self::DEFAULT_WINDOW;
        foreach ((array)($s['windows'] ?? []) as $d => $w) {
            if ($d >= 1 && $d <= 7 && preg_match('/^\d{2}:\d{2}$/', (string)($w[0] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string)($w[1] ?? '')) && $w[1] > $w[0]) $win[(int)$d] = [$w[0], $w[1]];
        }
        return ['avail' => $avail, 'windows' => $win, 'week_avail' => (array)($s['week_avail'] ?? []), 'week_windows' => (array)($s['week_windows'] ?? [])];
    }

    public static function saveSettings(array $in): array
    {
        $s = (array)Settings::get('tms_plan', []);
        if (isset($in['avail'])) foreach ((array)$in['avail'] as $d => $m) if ((int)$d >= 1 && (int)$d <= 7) $s['avail'][(int)$d] = max(0, min(600, (int)$m));
        if (isset($in['windows'])) foreach ((array)$in['windows'] as $d => $w) {
            if ((int)$d < 1 || (int)$d > 7) continue;
            $f = (string)($w[0] ?? $w['from'] ?? ''); $t = (string)($w[1] ?? $w['to'] ?? '');
            if (!preg_match('/^\d{2}:\d{2}$/', $f) || !preg_match('/^\d{2}:\d{2}$/', $t) || $t <= $f) throw new InvalidArgumentException('Lernfenster: „bis“ muss nach „von“ liegen.');
            $s['windows'][(int)$d] = [$f, $t];
        }
        Settings::set('tms_plan', $s);
        self::markDirty('Lernzeiten geändert');
        return self::settings();
    }

    /** Verfügbare Minuten für eine bestimmte Woche (Sonntags-Check-in) überschreiben */
    public static function setWeekAvail(string $monday, array $avail, ?array $windows = null): void
    {
        $s = (array)Settings::get('tms_plan', []);
        $w = [];
        foreach ($avail as $d => $m) if ((int)$d >= 1 && (int)$d <= 7) $w[(int)$d] = max(0, min(600, (int)$m));
        $s['week_avail'][$monday] = $w;
        // Update 10: Lernfenster nur für diese Woche (z. B. „Di 17–18:30“)
        if ($windows !== null) {
            $ww = [];
            foreach ($windows as $d => $x) {
                $f = (string)($x[0] ?? $x['from'] ?? ''); $t = (string)($x[1] ?? $x['to'] ?? '');
                if ((int)$d < 1 || (int)$d > 7 || $f === '' || $t === '') continue;
                if (!preg_match('/^\d{2}:\d{2}$/', $f) || !preg_match('/^\d{2}:\d{2}$/', $t) || $t <= $f) throw new InvalidArgumentException('Lernfenster ' . (['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int)$d] ?? $d) . ': „bis“ muss nach „von“ liegen.');
                $ww[(int)$d] = [$f, $t];
            }
            $s['week_windows'][$monday] = $ww;
        }
        // alte Wochen aufräumen
        $old = (new DateTimeImmutable('monday this week'))->modify('-21 days')->format('Y-m-d');
        foreach (['week_avail', 'week_windows'] as $key) foreach (array_keys((array)($s[$key] ?? [])) as $k) if ($k < $old) unset($s[$key][$k]);
        Settings::set('tms_plan', $s);
    }

    /** Lernfenster eines Tages: Wochen-Ausnahme vom Sonntag, sonst das feste Fenster */
    public static function windowOn(string $day): array
    {
        $s = self::settings();
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        $mon = (new DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
        return $s['week_windows'][$mon][$wd] ?? $s['windows'][$wd];
    }

    /**
     * Update 10: Freitext → Minuten/Fenster je Wochentag. Versteht z. B. „Mo 90, Di 17-18:30, Mi 1,5 h, Sa frei, Mo–Fr 60, So 2 Stunden“.
     * Regelbasiert (keine KI). Rückgabe: avail[1..7] (nur erkannte Tage), windows[1..7], unparsed (nicht verstandene Teile).
     */
    public static function parseAvail(string $text): array
    {
        $names = ['montag' => 1, 'mo' => 1, 'dienstag' => 2, 'di' => 2, 'mittwoch' => 3, 'mi' => 3, 'donnerstag' => 4, 'do' => 4, 'freitag' => 5, 'fr' => 5,
            'samstag' => 6, 'sa' => 6, 'sonnabend' => 6, 'sonntag' => 7, 'so' => 7];
        $alt = implode('|', array_map('preg_quote', array_keys($names)));
        $t = mb_strtolower(str_replace(["\r", "\n", ';'], [' ', ',', ','], $text));
        $t = preg_replace('/\b(wochenende)\b/u', 'sa-so', $t);
        $t = preg_replace('/\b(werktags|unter der woche)\b/u', 'mo-fr', $t);
        $t = preg_replace('/\b(täglich|jeden tag|alle tage)\b/u', 'mo-so', $t);
        $avail = []; $windows = []; $unparsed = [];
        // in Abschnitte je Tag (oder Tagesbereich) zerlegen
        $re = '/(?<![a-zäöü])((?:' . $alt . ')\.?(?:\s*(?:-|–|bis)\s*(?:' . $alt . ')\.?)?(?:\s*(?:,|und|\+|&)\s*(?:' . $alt . ')\.?(?![a-zäöü]))*)(?![a-zäöü])/u';
        $parts = preg_split($re, $t, -1, PREG_SPLIT_DELIM_CAPTURE);
        $lead = trim((string)array_shift($parts), " ,.:");
        if ($lead !== '') $unparsed[] = $lead;
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $daysTxt = $parts[$i]; $val = trim((string)$parts[$i + 1], " ,.:");
            $days = [];
            foreach (preg_split('/\s*(?:,|und|\+|&)\s*/u', $daysTxt) as $chunk) {
                if (preg_match('/(' . $alt . ')\.?\s*(?:-|–|bis)\s*(' . $alt . ')/u', $chunk, $m)) {
                    for ($d = $names[$m[1]]; ; $d = $d % 7 + 1) { $days[] = $d; if ($d === $names[$m[2]] || count($days) > 7) break; }
                } elseif (preg_match('/(' . $alt . ')/u', $chunk, $m)) $days[] = $names[$m[1]];
            }
            if ($val === '') {
                // „Mo, Di 60“: Tag ohne eigenen Wert übernimmt den nächsten Wert
                if ($i + 2 < count($parts)) { $parts[$i + 2] = $daysTxt . ',' . $parts[$i + 2]; continue; }
                $unparsed[] = $daysTxt; continue;
            }
            $min = null; $win = null;
            if (preg_match('/\b(frei|nichts|keine?|0)\b/u', $val) && !preg_match('/\d{1,2}[:.]\d{2}|\d+\s*(h|std|min)/u', $val)) $min = 0;
            elseif (preg_match('/(\d{1,2})(?:[:.](\d{2}))?\s*(?:uhr)?\s*(?:-|–|bis)\s*(\d{1,2})(?:[:.](\d{2}))?\s*(?:uhr)?/u', $val, $m) && (int)$m[1] <= 23 && (int)$m[3] <= 24) {
                $f = sprintf('%02d:%02d', (int)$m[1], (int)($m[2] ?? 0)); $to = sprintf('%02d:%02d', min(23, (int)$m[3]), (int)$m[3] >= 24 ? 59 : (int)($m[4] ?? 0));
                if ($to > $f) { $win = [$f, $to]; $len = self::toMin($to) - self::toMin($f); $min = $len - self::BREAK * intdiv(max(0, $len - 1), 60); }
            } elseif (preg_match('/(\d+(?:[.,]\d+)?)\s*(h|std|stunden?)\b(?:\s*(\d+)\s*(?:min|minuten)?)?/u', $val, $m)) {
                $min = (int)round((float)str_replace(',', '.', $m[1]) * 60) + (int)($m[3] ?? 0);
            } elseif (preg_match('/(\d+)\s*(?:min|minuten|m\b)?/u', $val, $m)) {
                $min = (int)$m[1];
            }
            if ($min === null || !$days) { $unparsed[] = trim($daysTxt . ' ' . $val); continue; }
            foreach ($days as $d) {
                $avail[$d] = max(0, min(600, $min));
                if ($win) $windows[$d] = $win; else unset($windows[$d]);
            }
        }
        ksort($avail); ksort($windows);
        return ['avail' => $avail, 'windows' => $windows, 'unparsed' => array_values(array_filter($unparsed, fn($x) => trim($x) !== ''))];
    }

    public static function availOn(string $day): int
    {
        $s = self::settings();
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        $mon = (new DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
        return (int)($s['week_avail'][$mon][$wd] ?? $s['avail'][$wd]);
    }

    public static function phaseOf(string $day): string
    {
        return $day >= self::PHASE_C ? 'C' : ($day >= self::PHASE_B ? 'B' : 'A');
    }

    public static function isZtDay(string $day): bool
    {
        if ($day < self::ZT_START) return false;
        $diff = (int)(new DateTimeImmutable(self::ZT_START))->diff(new DateTimeImmutable($day))->days;
        return $diff % 14 === 0 && $day < (new DateTimeImmutable(Tms::profile()['test_date']))->modify('-3 days')->format('Y-m-d');
    }

    public static function markDirty(string $why): void
    {
        if (!self::available()) return;
        Settings::set('tms_dirty', ['why' => $why, 'at' => now()->format('Y-m-d H:i:s')]);
    }

    /** Beim Öffnen: Verpasstes markieren und neu verteilen, wenn nötig (einmal am Tag oder nach Änderungen) */
    public static function ensureFresh(): ?array
    {
        if (!self::available()) return null;
        // Update 17 Lernphase: am Stichtag wird der neue Plan automatisch aktiv (falls du ihn nicht vorher übernommen hast)
        if (class_exists('LernPhase')) LernPhase::autoActivate();
        $dirty = Settings::get('tms_dirty', null);
        $last = (string)Settings::get('tms_regen_day', '');
        $missed = (int)Db::value("SELECT COUNT(*) FROM d3_tms_sessions WHERE day < ? AND status = 'geplant'", [today()]);
        // Lernphase NW: neu geplant wird nur bei einem Ereignis (Änderung, Import, Wochenpensum, verpasster Tag, „Neu verteilen“).
        // Ein neuer Tag allein ändert den Plan nicht – dann wird nur geprüft (und Eindeutiges repariert, mit Protokoll).
        if (class_exists('NwPlan') && NwPlan::enabled() && NwPlan::partsReady()) {
            if ($dirty || $missed) return self::generate(null, $missed ? 'Verpasster Tag: offene Teile neu verteilt' : ($dirty['why'] ?? 'Änderung'));
            if ($last !== today()) Settings::set('tms_regen_day', today());
            NwPlan::dailyCheck();
            return null;
        }
        if (!$dirty && $last === today() && !$missed) return null;
        $why = $missed ? 'Verpasste Einheiten neu verteilt' : ($dirty['why'] ?? 'Täglicher Abgleich');
        return self::generate(null, $why);
    }

    // ------------------------------------------------------------------ Zeitfenster eines Tages

    private static function toMin(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5)));
        return $h * 60 + $m;
    }

    private static function hm(int $m): string
    {
        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    /**
     * Freie Lern-Intervalle [von, bis] in Minuten. $fallback: niedrigere, nicht fixe Termine/Arbeit ignorieren (→ Konflikt).
     * $meals=false für die Generalprobe (die Pause ist das Mittagessen).
     */
    public static function slots(string $day, bool $fallback = false, bool $meals = true): array
    {
        $key = $day . (int)$fallback . (int)$meals;
        if (isset(self::$slotsCache[$key])) return self::$slotsCache[$key];
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        $w = self::windowOn($day);
        $sw = DayPlanner::sleepWindow($day);
        $start = max(self::toMin($w[0]), $sw['wake'] + 30);
        $end = min(self::toMin($w[1]), $sw['bed'] - 30);
        if ($day === today()) $start = max($start, (int)now()->format('G') * 60 + (int)now()->format('i') + 10);
        $busy = [];
        if ($meals) { $busy[] = [12 * 60 + 30, 13 * 60 + 10]; $busy[] = [18 * 60 + 45, 19 * 60 + 20]; }
        foreach (self::busyEvents($day, $fallback) as $e) $busy[] = [$e['s'], $e['e']];
        usort($busy, fn($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        $cur = $start;
        foreach ($busy as [$s, $e]) {
            if ($e <= $cur) continue;
            if ($s - $cur >= 15) $out[] = [$cur, min($s, $end)];
            $cur = max($cur, $e);
            if ($cur >= $end) break;
        }
        if ($end - $cur >= 15) $out[] = [$cur, $end];
        $out = array_values(array_filter($out, fn($x) => $x[1] - $x[0] >= 15));
        return self::$slotsCache[$key] = $out;
    }

    /** Kalendereinträge, denen das Lernen ausweicht (mit Wegzeit), nach Prioritäten */
    private static function busyEvents(string $day, bool $fallback): array
    {
        $out = [];
        foreach (Calendar::eventsForDay($day) as $e) {
            if ((int)$e['all_day'] === 1) continue;
            if ($e['origin'] === 'study' && !str_starts_with((string)$e['uid'], 'tms-')) continue;
            $g = Priority::groupOf($e);
            $fixed = Priority::isFixed($e);
            if ($e['origin'] === 'study') $include = true; // feste eigene Lerneinheiten
            elseif ($fixed || !Priority::isMovable($e) || Priority::outranks($g, 'lernen')) $include = true; // eigene Termine, fixe und wichtigere Blöcke
            else $include = !$fallback; // niedrigere, automatisch geplante Blöcke: nur im Notfall überdecken (sie weichen dann aus)
            if (!$include) continue;
            [$before, $after] = DayPlanner::travel($e);
            $s = substr($e['start_at'], 0, 10) < $day ? 0 : self::toMin(substr($e['start_at'], 11, 5));
            $en = substr($e['end_at'], 0, 10) > $day ? 24 * 60 : self::toMin(substr($e['end_at'], 11, 5));
            $out[] = ['s' => $s - $before, 'e' => $en + $after, 'title' => $e['title'], 'group' => $g, 'fixed' => $fixed, 'origin' => $e['origin'], 'uid' => $e['uid']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ Inhalt (Warteschlangen)

    /** Lese-Häppchen je Buch (25–60 min, Reihenfolge nach Regeln und Lernbedarf) */
    private static function readingQueues(array $units, array $skipTo): array
    {
        $score = TmsScore::compute();
        $q = [];
        $chOrder = [];
        foreach ($units as $u) {
            if ($u['kind'] !== 'abschnitt') continue;
            $ck = $u['book'] . ':' . $u['chapter'];
            if (!isset($chOrder[$ck])) $chOrder[$ck] = count($chOrder);
        }
        foreach (array_keys(TmsStoff::BOOKS) as $b) {
            $secs = array_values(array_filter($units, fn($u) => $u['book'] === $b && $u['kind'] === 'abschnitt' && !$u['done']));
            // Frühe Pflicht: Mathe Kap. 2 (Potenzen, Log, Dreisatz, Prozent) und Physik Kap. 2 zuerst
            $key = function (array $u) use ($score, $chOrder): float {
                $ck = $u['book'] . ':' . $u['chapter'];
                if ($u['book'] === 'mathe' && in_array($u['code'], ['2.6', '2.7', '2.10', '2.11'], true)) return -100 + $u['sort'] / 1000;
                if ($u['book'] === 'physik' && $u['chapter'] === '2') return -90 + $u['sort'] / 1000;
                $amp = $score['chapters'][$ck]['ampel'] ?? 'gelb';
                $shift = ['rot' => 2.5, 'gelb' => 0.8, 'gruen' => 0][$amp] + (!empty($score['chapters'][$ck]['hard']) ? 1 : 0);
                // Update 10: Wichtigkeit laut Wissensbasis (5 = früher, 1 = ans Ende)
                $imp = Knowledge::importance($u['book'], (string)$u['code']) ?? 3;
                $shift += [1 => -3.0, 2 => -0.8, 3 => 0.0, 4 => 0.6, 5 => 1.2][$imp];
                return ($chOrder[$ck] ?? 0) - $shift + $u['sort'] / 1000;
            };
            usort($secs, fn($a, $c) => $key($a) <=> $key($c));
            $mpp = TmsStoff::MIN_PER_PAGE[$b];
            $chunks = [];
            $intro = current(array_filter($units, fn($u) => $u['book'] === $b && $u['kind'] === 'hinweise' && !$u['done']));
            if ($intro) $chunks[] = ['kind' => 'hinweise', 'unit' => $intro, 'from' => $intro['page_from'], 'to' => $intro['page_to'], 'minutes' => 15, 'book' => $b, 'pages' => 0];
            foreach ($secs as $u) {
                $from = max((int)$u['page_from'], ($u['pages_done_to'] ?? 0) + 1, ($skipTo[$u['id']] ?? 0) + 1);
                $to = (int)$u['page_to'];
                if ($from > $to) continue;
                $pages = $to - $from + 1;
                $min = $pages * $mpp;
                $k = max(1, (int)ceil($min / 50));
                $per = (int)ceil($pages / $k);
                for ($p = $from; $p <= $to; $p += $per) {
                    $e = min($to, $p + $per - 1);
                    $chunks[] = ['kind' => 'lesen', 'unit' => $u, 'from' => $p, 'to' => $e, 'pages' => $e - $p + 1, 'minutes' => (int)max(25, min(60, round(($e - $p + 1) * $mpp / 5) * 5)), 'book' => $b];
                }
            }
            // kleine Abschnitte zusammenlegen (gleiches Kapitel, zusammen höchstens 60 min)
            $merged = [];
            foreach ($chunks as $c) {
                $last = $merged ? $merged[count($merged) - 1] : null;
                if ($last && $c['kind'] === 'lesen' && $last['kind'] === 'lesen' && $last['unit']['chapter'] === $c['unit']['chapter']
                    && ($last['pages'] + $c['pages']) * $mpp <= 60 && $last['pages'] * $mpp < 25) {
                    $last['parts'] = $last['parts'] ?? [[$last['unit'], $last['from'], $last['to']]];
                    $last['parts'][] = [$c['unit'], $c['from'], $c['to']];
                    $last['pages'] += $c['pages'];
                    $last['minutes'] = (int)max(25, min(60, round($last['pages'] * $mpp / 5) * 5));
                    $merged[count($merged) - 1] = $last;
                    continue;
                }
                $merged[] = $c;
            }
            $q[$b] = $merged;
        }
        return $q;
    }

    private static function remainingPages(array $q): int
    {
        $n = 0;
        foreach ($q as $list) foreach ($list as $c) $n += $c['pages'];
        return $n;
    }

    // ------------------------------------------------------------------ Planen

    /**
     * Plan ab $from (Standard: heute bzw. Planstart) neu verteilen. Erledigtes und „fix“ bleibt.
     * Gibt eine kurze Zusammenfassung zurück.
     */
    public static function generate(?string $from = null, string $reason = 'Neu geplant'): array
    {
        if (!self::available()) throw new InvalidArgumentException('Der Lernplan ist noch nicht eingerichtet (Datenbank-Update fehlt).');
        $prof = Tms::profile();
        $start = max($from ?? today(), today(), $prof['plan_start']);
        $testDay = $prof['test_date'];
        $end = (new DateTimeImmutable($testDay))->modify('-1 day')->format('Y-m-d');
        self::$slotsCache = [];
        self::$conflicts = [];
        DayPlanner::clearCache();
        TmsScore::reset();
        // Update 11: Lernphase Naturwissenschaft – fester Unterkapitel-Plan bis 31.1., danach (bis Phase 3) nichts
        if (class_exists('NwPlan') && NwPlan::enabled()) return NwPlan::generate($reason);

        Db::begin();
        try {
            Db::run("UPDATE d3_tms_sessions SET status = 'verpasst' WHERE day < ? AND status = 'geplant'", [today()]);
            $old = [];
            foreach (Db::all("SELECT id, day, start_time, title, plan_key FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]) as $o) {
                $old[$o['plan_key']] = $o;
            }
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0)", [$start]);
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]);

            $units = TmsStoff::all();
            $byId = [];
            foreach ($units as $u) $byId[$u['id']] = $u;
            // Inhalte, die schon fest eingeplant sind (fix) oder heute erledigt wurden, nicht doppelt planen
            $skipTo = [];
            $usedUnits = [];
            $fixedByDay = [];
            // Rückstände (Regelwerk: an ihrem Tag kein Platz) warten auf deine Entscheidung – Inhalt nicht still woanders einplanen
            foreach (Db::all("SELECT * FROM d3_tms_sessions WHERE (day >= ? AND (fix = 1 OR status = 'erledigt')) OR status = 'rueckstand'", [$start]) as $f) {
                if ($f['unit_id']) {
                    $usedUnits[(int)$f['unit_id']] = true;
                    if ($f['page_to'] !== null) $skipTo[(int)$f['unit_id']] = max($skipTo[(int)$f['unit_id']] ?? 0, (int)$f['page_to']);
                }
                if ($f['status'] !== 'rueckstand') $fixedByDay[$f['day']][] = $f;
            }
            $queues = self::readingQueues($units, $skipTo);

            $pool = [];
            foreach (self::STRAT as $st) $pool[$st] = array_values(array_filter($units, fn($u) => $u['kind'] === 'simulation' && $u['subtest'] === $st && !$u['done'] && !isset($usedUnits[$u['id']])));
            $fl = array_values(array_filter($units, fn($u) => $u['kind'] === 'simulation' && $u['subtest'] === 'fl' && !$u['done'] && !isset($usedUnits[$u['id']])));
            $intros = [];
            foreach ($units as $u) if ($u['kind'] === 'einleitung' && !$u['done'] && !isset($usedUnits[$u['id']])) $intros[$u['subtest']] = $u;
            // zuletzt geplante/erledigte Simulation je Untertest (für die 2-Wochen-Regel vor dem Zwischentest)
            $lastSim = [];
            foreach (Db::all('SELECT subtest, MAX(day) d FROM d3_tms_sims GROUP BY subtest') as $r) $lastSim[$r['subtest']] = $r['d'];
            $readSec = [];   // gelesene/geplante Abschnitte (für TV-Freigabe)
            foreach ($units as $u) if ($u['kind'] === 'abschnitt' && $u['done']) $readSec[$u['book'] . ':' . $u['code']] = $u['done_at'] ? substr((string)$u['done_at'], 0, 10) : $start;
            $score = TmsScore::compute();
            $repeatList = self::repeatList($score);
            $repIdx = 0;
            $drillIdx = 0;
            $doneSims = [];
            foreach ($units as $u) if ($u['kind'] === 'simulation' && $u['done']) $doneSims[$u['subtest']][] = $u;

            $placedCount = 0;
            $minutes = 0;
            $carry = [];
            $gpDone = [];
            $d = new DateTimeImmutable($start);
            $endD = new DateTimeImmutable($end);
            $weekIdx = 0;
            while ($d <= $endD) {
                $mon = $d->modify('monday this week');
                $days = [];
                for ($i = 0; $i < 7; $i++) {
                    $x = $mon->modify("+$i days");
                    if ($x >= $d && $x <= $endD) $days[] = $x->format('Y-m-d');
                }
                $phase = self::phaseOf($days[0]);
                $items = $carry;
                $carry = [];
                $weekCap = 0;
                foreach ($days as $dd) $weekCap += self::availOn($dd);
                $frac = count($days) / 7;

                // --- Nat lesen
                $remaining = self::remainingPages($queues);
                if ($remaining > 0 && $phase !== 'C') {
                    $weeksLeftA = max($frac, ((new DateTimeImmutable(self::PHASE_B))->getTimestamp() - $mon->getTimestamp()) / (7 * 86400));
                    $target = $phase === 'A' ? (int)ceil($remaining / max(1, $weeksLeftA) * min(1, $frac + 0.0001)) : (int)min($remaining, 110 * $frac);
                    $target = (int)min($target, $weekCap * 0.7 / 6.5);
                    $taken = array_fill_keys(array_keys($queues), 0);
                    $rem = [];
                    foreach ($queues as $b => $list) $rem[$b] = array_sum(array_column($list, 'pages'));
                    $sumRem = max(1, array_sum($rem));
                    $got = 0;
                    $guard = 0;
                    while ($got < $target && $guard++ < 200) {
                        $best = null; $bestDef = -INF;
                        foreach ($queues as $b => $list) {
                            if (!$list) continue;
                            $def = $target * $rem[$b] / $sumRem - $taken[$b];
                            if ($list[0]['kind'] === 'hinweise') $def += 1000;
                            if ($def > $bestDef) { $bestDef = $def; $best = $b; }
                        }
                        if ($best === null) break;
                        $c = array_shift($queues[$best]);
                        $items[] = ['type' => $c['kind'], 'chunk' => $c, 'book' => $best, 'minutes' => $c['minutes']];
                        $taken[$best] += $c['pages'];
                        $got += $c['pages'];
                        foreach ($c['parts'] ?? [[$c['unit'], $c['from'], $c['to']]] as $pt) if ($pt[2] >= $pt[0]['page_to']) $readSec[$pt[0]['book'] . ':' . $pt[0]['code']] = $days[min(count($days) - 1, 3)];
                    }
                }
                if ($phase === 'C' && self::remainingPages($queues) > 0 && $weekIdx === 0) {
                    foreach ($queues as $b => $list) if ($list) self::$conflicts[] = ['day' => $days[0], 'text' => TmsStoff::bookName($b) . ': ' . array_sum(array_column($list, 'pages')) . ' Seiten nicht geschafft – in Phase C kommt kein neuer Stoff mehr. Lernzeit erhöhen oder selbst entscheiden, was du weglässt.'];
                }
                if ($phase === 'C') $queues = array_map(fn() => [], $queues);

                // --- Strategie: Einleitung vor der ersten Simulation, dann Simulationen
                $nSims = $phase === 'A' ? ($weekIdx % 2 === 0 ? 2 : 3) : ($phase === 'B' ? 3 : 1);
                $nSims = (int)round($nSims * min(1, $frac + 0.25));
                $ztInWeek = array_values(array_filter($days, fn($x) => self::isZtDay($x)));
                $chosen = [];
                $pickSim = function (bool $mustMissing) use (&$pool, &$lastSim, $score, $readSec, $phase, $days, &$chosen, $ztInWeek) {
                    $cands = [];
                    foreach (self::STRAT as $st) {
                        if (in_array($st, $chosen, true)) continue;
                        $avail = array_values(array_filter($pool[$st], function ($u) use ($readSec, $days) {
                            if ($u['reserved']) return false;
                            foreach ((array)($u['extra']['after'] ?? []) as $sec) if (!isset($readSec['bio:' . $sec]) || $readSec['bio:' . $sec] > end($days)) return false;
                            return true;
                        }));
                        if (!$avail) continue;
                        $nonRes = count(array_filter($pool[$st], fn($u) => !$u['reserved']));
                        // In Phase A höchstens die Hälfte der freien Simulationen verbrauchen (Rest für B)
                        $total = count(TmsStoff::SIM_TASKS) ? max(1, $nonRes) : 1;
                        if ($phase === 'A' && $days[0] < '2027-02-01' && $nonRes <= 2 && $st !== 'tv') continue;
                        if ($mustMissing && $ztInWeek) {
                            $ld = $lastSim[$st] ?? '0000-00-00';
                            if ($ld >= (new DateTimeImmutable($ztInWeek[0]))->modify('-14 days')->format('Y-m-d')) continue;
                        }
                        $need = $score['strategy'][$st]['need'] ?? 1;
                        $age = isset($lastSim[$st]) ? (new DateTimeImmutable($lastSim[$st]))->diff(new DateTimeImmutable($days[0]))->days : 60;
                        $cands[$st] = $need * (1 + min(60, $age) / 14) + $total * 0;
                    }
                    if (!$cands) return null;
                    arsort($cands);
                    $st = array_key_first($cands);
                    $chosen[] = $st;
                    // Reihenfolge: nächste freie (TV: erste freigegebene)
                    foreach ($pool[$st] as $i => $u) {
                        if ($u['reserved']) continue;
                        $ok = true;
                        foreach ((array)($u['extra']['after'] ?? []) as $sec) if (!isset($readSec['bio:' . $sec]) || $readSec['bio:' . $sec] > end($days)) $ok = false;
                        if (!$ok) continue;
                        array_splice($pool[$st], $i, 1);
                        $lastSim[$st] = $days[count($days) - 1];
                        return $u;
                    }
                    return null;
                };
                $sims = [];
                for ($i = 0; $i < $nSims; $i++) { $u = $pickSim(false); if ($u) $sims[] = $u; }
                if ($ztInWeek && $phase !== 'C') for ($i = 0; $i < 2; $i++) { $u = $pickSim(true); if ($u) $sims[] = $u; }
                foreach ($sims as $u) {
                    if (isset($intros[$u['subtest']])) {
                        $items[] = ['type' => 'einleitung', 'unit' => $intros[$u['subtest']], 'book' => $u['subtest'], 'minutes' => 25];
                        unset($intros[$u['subtest']]);
                    }
                    $items[] = ['type' => 'simulation', 'unit' => $u, 'book' => $u['subtest'], 'minutes' => self::SIM_MIN[$u['subtest']] + ($u['subtest'] === 'aps' ? 10 : 15)];
                }
                // --- Fakten lernen: 1–2× pro Woche (A/B), in C die reservierten außerhalb der Generalproben
                $nFl = $phase === 'A' ? ($weekIdx % 2 === 0 ? 1 : 2) : ($phase === 'B' ? 2 : 1);
                if ($frac < 0.5) $nFl = 1;
                for ($i = 0; $i < $nFl; $i++) {
                    $pick = null;
                    foreach ($fl as $k => $u) {
                        $isGp = in_array((int)$u['sim_no'], [21, 22], true);
                        if (($phase !== 'C' && $u['reserved']) || $isGp) continue;
                        if ($phase === 'C' && !$u['reserved']) { /* übrige auch in C erlaubt */ }
                        $pick = $u; array_splice($fl, $k, 1); break;
                    }
                    if (!$pick) break;
                    if (isset($intros['fl'])) { $items[] = ['type' => 'einleitung', 'unit' => $intros['fl'], 'book' => 'fl', 'minutes' => 25]; unset($intros['fl']); }
                    $items[] = ['type' => 'fl', 'unit' => $pick, 'book' => 'fl', 'minutes' => 13];
                }
                // --- Wiederholen (B, C) und Nat-Fragen (C)
                if ($phase !== 'A' && $repeatList) {
                    $nRep = $phase === 'B' ? 3 : 4;
                    for ($i = 0; $i < $nRep; $i++) { $items[] = ['type' => 'wiederholen', 'chapter' => $repeatList[$repIdx % count($repeatList)], 'book' => explode(':', $repeatList[$repIdx % count($repeatList)])[0], 'minutes' => 40]; $repIdx++; }
                }
                if ($phase === 'C') for ($i = 0; $i < 3; $i++) $items[] = ['type' => 'natfragen', 'book' => 'nat', 'minutes' => 30];

                // --- Tage füllen
                $weekItems = $items;
                $lastTwo = [(new DateTimeImmutable($testDay))->modify('-2 days')->format('Y-m-d'), (new DateTimeImmutable($testDay))->modify('-1 day')->format('Y-m-d')];
                foreach ($days as $di => $day) {
                    $wd = (int)(new DateTimeImmutable($day))->format('N');
                    // Update 10: genau die am Sonntag eingetragenen Minuten (kein Puffer-Abzug mehr)
                    $cap = self::availOn($day);
                    foreach ($fixedByDay[$day] ?? [] as $f) $cap -= (int)$f['minutes'];
                    $dayItems = [];
                    if (in_array($day, $lastTwo, true)) {
                        $dayItems[] = ['type' => 'leicht', 'book' => 'karten', 'minutes' => 20];
                    } else {
                        // Generalproben (Phase C): erster Samstag ab 17.4. und Samstag 1.5. (oder nächster Tag mit genug Zeit)
                        $gpNo = self::gpFor($day, $gpDone);
                        if ($gpNo) {
                            $gp = self::placeGeneralprobe($day, $gpNo, $units);
                            if ($gp) { foreach ($gp as $row) { self::insert($row); $placedCount++; $minutes += $row['minutes']; } $gpDone[$gpNo] = true; continue; }
                        }
                        if ($day > $start || self::hasCards()) $dayItems[] = ['type' => 'karten', 'book' => 'karten', 'minutes' => $phase === 'A' ? 15 : ($phase === 'B' ? 20 : 25)];
                        if (self::isZtDay($day)) $dayItems[] = ['type' => 'zwischentest', 'book' => 'nat', 'minutes' => 50];
                        elseif ($wd === 7) $dayItems[] = ['type' => 'boss', 'book' => 'nat', 'minutes' => 15];
                        $used = array_sum(array_column($dayItems, 'minutes'));
                        // Wochen-Inhalte gleichmäßig verteilen: Anteil dieses Tages
                        $restDays = array_slice($days, $di);
                        $restCap = 0;
                        foreach ($restDays as $rd) $restCap += self::availOn($rd);
                        $share = $restCap > 0 ? $cap / $restCap : 1;
                        $want = array_sum(array_column($weekItems, 'minutes')) * $share;
                        $lastBook = null;
                        $guard = 0;
                        while ($weekItems && $used < $cap && $guard++ < 40) {
                            // nächster Eintrag: anderes Fach als zuvor, lange Simulationen lieber an Tagen mit viel Zeit
                            $idx = null;
                            foreach ($weekItems as $k => $it) {
                                if ($it['minutes'] + $used > $cap) continue;
                                if ($it['type'] === 'simulation' && $it['minutes'] > 45 && $cap < 100 && count($restDays) > 1) continue;
                                if ($it['book'] === $lastBook && count($weekItems) > 1) continue;
                                $idx = $k; break;
                            }
                            if ($idx === null) {
                                foreach ($weekItems as $k => $it) if ($it['minutes'] + $used <= $cap) { $idx = $k; break; }
                            }
                            if ($idx === null) break;
                            if ($used >= $want && count($restDays) > 1 && $used > 0) break;
                            // Einleitung immer vor der ersten Simulation des Untertests
                            if (in_array($weekItems[$idx]['type'], ['simulation', 'fl'], true)) {
                                foreach ($weekItems as $k => $it2) if ($it2['type'] === 'einleitung' && $it2['unit']['subtest'] === $weekItems[$idx]['unit']['subtest']) { $idx = $k; break; }
                            }
                            $it = $weekItems[$idx];
                            array_splice($weekItems, $idx, 1);
                            $dayItems[] = $it;
                            $used += $it['minutes'];
                            $lastBook = $it['book'];
                        }
                        // Rest der eingetragenen Zeit genau auffüllen (Kurzübungen, sonst Karteikarten verlängern)
                        $dayItems = self::fillGap($dayItems, $cap - $used, $score, $drillIdx, $doneSims);
                    }
                    $before = $minutes;
                    $left = self::placeDay($day, $dayItems, $old, $placedCount, $minutes, max(0, $cap));
                    $placedDay = $minutes - $before;
                    if ($cap > 0 && $placedDay < $cap - 5 && $day > today() && !in_array($day, $lastTwo, true)) {
                        self::$conflicts[] = ['day' => $day, 'text' => 'Nur ' . $placedDay . ' von ' . $cap . ' Minuten Lernzeit passen in deine freien Zeiten (Termine, Training, Schlaf). Lernfenster für diesen Tag erweitern?'];
                    }
                    // nicht untergebracht → zurück an den Anfang (Lesen in die Warteschlange, Rest in die Woche)
                    foreach (array_reverse($left) as $it) {
                        if (in_array($it['type'], ['karten', 'boss', 'leicht', 'strategie'], true)) continue;
                        if ($it['type'] === 'zwischentest') { self::$conflicts[] = ['day' => $day, 'text' => 'Zwischentest hatte keinen Platz – bitte selbst einen Termin wählen.']; continue; }
                        array_unshift($weekItems, $it);
                    }
                }
                // Was in der Woche übrig bleibt, kommt in die nächste Woche (Lesen zurück in die Warteschlange)
                foreach (array_reverse($weekItems) as $it) {
                    if (in_array($it['type'], ['lesen', 'hinweise'], true)) array_unshift($queues[$it['book']], $it['chunk']);
                    elseif ($it['type'] === 'simulation') { array_unshift($pool[$it['unit']['subtest']], $it['unit']); }
                    elseif ($it['type'] === 'fl') array_unshift($fl, $it['unit']);
                    elseif ($it['type'] === 'einleitung') $intros[$it['unit']['subtest']] = $it['unit'];
                }
                $d = $mon->modify('+7 days');
                $weekIdx++;
            }
            if (self::remainingPages($queues) > 0) self::$conflicts[] = ['day' => $end, 'text' => 'Nicht alle Seiten passen in den Plan (' . self::remainingPages($queues) . ' Seiten übrig). Mehr Lernzeit pro Tag eintragen?'];
            foreach ([1, 2] as $g) if (empty($gpDone[$g]) && $start < '2027-05-02') self::$conflicts[] = ['day' => $g === 1 ? '2027-04-17' : '2027-05-01', 'text' => "Generalprobe $g (ca. 6 h am Stück) hatte keinen Platz – an einem Wochenende Zeit freihalten."];

            // Verschiebungen der nächsten 7 Tage protokollieren (mit Rückgängig)
            $lim = (new DateTimeImmutable(today()))->modify('+7 days')->format('Y-m-d');
            foreach (Db::all("SELECT id, day, start_time, title, plan_key FROM d3_tms_sessions WHERE day >= ? AND status = 'geplant' AND fix = 0", [$start]) as $n) {
                $o = $old[$n['plan_key']] ?? null;
                if (!$o || ($o['day'] > $lim && $n['day'] > $lim)) continue;
                // Kleine Verschiebungen am selben Tag (Reihenfolge) nicht melden – nur echte Verschiebungen
                if ($o['day'] === $n['day'] && abs(self::toMin((string)$o['start_time']) - self::toMin((string)$n['start_time'])) < 60) continue;
                Db::run('INSERT INTO d3_tms_moves (item_type, title, from_json, to_json, reason, undo_json) VALUES (?,?,?,?,?,?)', ['lernen', $n['title'],
                    json_encode(['day' => $o['day'], 'time' => substr((string)$o['start_time'], 0, 5)]), json_encode(['day' => $n['day'], 'time' => substr((string)$n['start_time'], 0, 5)]),
                    mb_substr($reason, 0, 200), json_encode(['plan_key' => $n['plan_key'], 'day' => $o['day'], 'time' => substr((string)$o['start_time'], 0, 5)])]);
            }
            Settings::set('tms_conflicts', array_slice(self::$conflicts, 0, 30));
            Settings::set('tms_regen_day', today());
            Settings::set('tms_dirty', null);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        // Update 10: das Regelwerk prüft die nächsten 14 Tage auf Überschneidungen (statt nur Training gegen Lernen)
        $trainMoves = class_exists('Scheduler') && Scheduler::available()
            ? count(Scheduler::resolveRange($start, (new DateTimeImmutable($start))->modify('+13 days')->format('Y-m-d'), 'Lernplan neu verteilt'))
            : self::yieldTraining($start);
        app_log("Lernplan neu verteilt ($reason): $placedCount Einheiten");
        return ['sessions' => $placedCount, 'minutes' => $minutes, 'conflicts' => count(self::$conflicts), 'training_moved' => $trainMoves, 'reason' => $reason];
    }

    private static function hasCards(): bool
    {
        return Aggregator::hasTable('d3_tms_cards') && (int)Db::value('SELECT COUNT(*) FROM d3_tms_cards') > 0;
    }

    /** Kapitel zum Wiederholen (rot doppelt so oft wie gelb), nach Lernbedarf */
    private static function repeatList(array $score): array
    {
        $ch = array_values(array_filter($score['chapters'], fn($c) => $c['ampel'] !== 'gruen'));
        usort($ch, fn($a, $b) => $b['need'] <=> $a['need']);
        $out = [];
        foreach ($ch as $c) { $out[] = $c['key']; if ($c['ampel'] === 'rot') $out[] = $c['key']; }
        // nicht zweimal direkt hintereinander
        $res = [];
        foreach ($out as $k) {
            if ($res && end($res) === $k) { array_splice($res, max(0, count($res) - 2), 0, [$k]); continue; }
            $res[] = $k;
        }
        return $res ?: array_map(fn($c) => $c['key'], array_slice($score['chapters'], 0, 8));
    }

    /** Ist an diesem Tag eine Generalprobe dran? */
    private static function gpFor(string $day, array $gpDone): ?int
    {
        if ($day < self::PHASE_C) return null;
        $wd = (int)(new DateTimeImmutable($day))->format('N');
        if ($wd < 6) return null;
        if (empty($gpDone[1]) && $day >= '2027-04-17' && $day < '2027-04-30') return 1;
        if (empty($gpDone[2]) && $day >= '2027-05-01' && $day <= '2027-05-05') return 2;
        return null;
    }

    /** Generalprobe in echter Reihenfolge am Stück (ca. 6 h). Gibt Zeilen zurück oder null, wenn kein Platz ist. */
    private static function placeGeneralprobe(string $day, int $no, array $units): ?array
    {
        $sim = fn(string $st, int $n) => current(array_filter($units, fn($u) => $u['kind'] === 'simulation' && $u['subtest'] === $st && (int)$u['sim_no'] === $n)) ?: null;
        $set = $no === 1 ? ['mng' => 6, 'qfp' => 6, 'tv' => 11, 'dt' => 6, 'aps' => 9, 'fl' => 21] : ['mng' => 7, 'qfp' => 7, 'tv' => 12, 'dt' => 7, 'aps' => 10, 'fl' => 22];
        $flU = $sim('fl', $set['fl']);
        $parts = [
            ['natfragen', 60, null, 'Nat: 40 Fragen aus deiner Datenbank, 60 min'],
            ['simulation', 50, $sim('mng', $set['mng']), null], ['simulation', 50, $sim('qfp', $set['qfp']), null],
            ['pause', 60, null, 'Pause wie im Test (60 min) – essen, kurz raus, kein Handy-Stress'],
            ['fl_ein', 6, $flU, null], ['simulation', 50, $sim('tv', $set['tv']), null], ['fl_wieder', 7, $flU, null],
            ['simulation', 50, $sim('dt', $set['dt']), null], ['simulation', 25, $sim('aps', $set['aps']), null],
        ];
        $total = array_sum(array_column($parts, 1)) + 2 * (count($parts) - 1);
        foreach (self::slots($day, false, false) as [$s, $e]) {
            if ($e - $s < $total) continue;
            $t = max($s, 9 * 60);
            if ($t + $total > $e) $t = $s;
            $rows = [];
            foreach ($parts as $i => [$kind, $min, $u, $txt]) {
                $row = $u ? self::rowFor($kind === 'simulation' ? ['type' => 'simulation', 'unit' => $u, 'minutes' => $min] : ['type' => $kind, 'unit' => $u, 'minutes' => $min], $day, $t)
                    : ['day' => $day, 'start' => $t, 'minutes' => $min, 'kind' => $kind, 'unit_id' => null, 'subtest' => $kind === 'natfragen' ? 'nw' : '', 'book' => '',
                        'title' => self::KINDS[$kind] . ($kind === 'natfragen' ? ' (Generalprobe)' : ''), 'detail' => $txt, 'page_from' => null, 'page_to' => null, 'ref' => null];
                $row['minutes'] = $min;
                $row['kind_gp'] = true;
                $row['title'] = "Generalprobe $no · " . $row['title'];
                $row['ref'] = ['gp' => $no, 'part' => $i + 1] + (array)($row['ref'] ?? []);
                $row['plan_key'] = "gp$no:" . ($i + 1);
                $rows[] = $row;
                $t += $min + 2;
            }
            return $rows;
        }
        return null;
    }

    /**
     * Update 10: Lücke bis zur eingetragenen Tageszeit füllen. Ab 10 min Kurzübungen (Strategie-Training, schwächster Untertest zuerst),
     * kleinere Reste verlängern Karteikarten bzw. die letzte Übung.
     */
    private static function fillGap(array $dayItems, int $gap, array $score, int &$drillIdx, array $doneSims): array
    {
        if ($gap <= 0) return $dayItems;
        $drills = self::drillOrder($score, $doneSims);
        $guard = 0;
        while ($gap >= 10 && $drills && $guard++ < 8) {
            $d = $drills[$drillIdx % count($drills)];
            $drillIdx++;
            $m = min($d['minutes'], $gap);
            if ($gap - $m > 0 && $gap - $m < 10) $m = $gap;   // kein Mini-Rest
            $dayItems[] = ['type' => 'strategie', 'book' => 'drill:' . $d['subtest'], 'drill' => $d, 'minutes' => $m];
            $gap -= $m;
        }
        if ($gap > 0) {
            foreach (['karten', 'strategie', 'natfragen', 'wiederholen'] as $kind) {
                foreach (array_reverse(array_keys($dayItems)) as $k) if ($dayItems[$k]['type'] === $kind) { $dayItems[$k]['minutes'] += $gap; return $dayItems; }
            }
            $dayItems[] = ['type' => 'karten', 'book' => 'karten', 'minutes' => max(5, $gap)];
        }
        return $dayItems;
    }

    /** Kurzübungen nach Bedarf sortiert; Übungen mit Material nur, wenn es schon bearbeitete Simulationen gibt */
    private static function drillOrder(array $score, array $doneSims): array
    {
        if (!class_exists('Knowledge')) return [];
        $needsSim = ['kopf90', 'nachrechnen', 'skizze', 'achsen'];
        $out = [];
        foreach (Knowledge::drills() as $x) {
            $st = $x[0];
            $mat = $doneSims[$st] ?? [];
            if (in_array($x[1], $needsSim, true) && !$mat) continue;
            $need = $st === 'nw' ? 1.5 : (float)($score['strategy'][$st]['need'] ?? 1);
            $out[] = ['subtest' => $st, 'key' => $x[1], 'title' => $x[2], 'minutes' => $x[3], 'text' => $x[4], 'steps' => $x[5], 'sources' => $x[6], 'need' => $need,
                'material' => array_map(fn($u) => 'Simulation ' . $u['sim_no'] . ' (S. ' . $u['page_from'] . '–' . $u['page_to'] . ')', array_slice(array_reverse($mat), 0, 3))];
        }
        usort($out, fn($a, $b) => $b['need'] <=> $a['need']);
        return $out;
    }

    /** Einträge eines Tages in freie Zeit legen. Rückgabe: was nicht passte. */
    private static function placeDay(string $day, array $items, array $old, int &$count, int &$minutes, ?int $target = null): array
    {
        if (!$items) return [];
        $slots = self::slots($day);
        $left = [];
        $rows = [];
        // bereits feste Einheiten des Tages blockieren ihre Zeit (stehen als study-Termin im Kalender → in slots enthalten)
        // Reihenfolge: Karteikarten zuerst, dann der Rest abwechselnd
        $prio = fn($i) => match ($i['type']) { 'karten', 'leicht' => 0, 'hinweise' => 1, 'einleitung' => 2, default => 3 };
        usort($items, fn($a, $b) => $prio($a) <=> $prio($b));
        $first = array_values(array_filter($items, fn($i) => $prio($i) < 3));
        $items = array_values(array_filter($items, fn($i) => $prio($i) === 3));
        foreach ($first as $it) {
            $at = self::take($slots, $it['minutes']);
            if ($at === null) { $left[] = $it; continue; }
            $rows[] = self::rowFor($it, $day, $at);
        }
        // Fakten lernen: Einprägen → anderes (am liebsten TV) → Wiedergabe als Block
        $flItems = array_values(array_filter($items, fn($i) => $i['type'] === 'fl'));
        $items = array_values(array_filter($items, fn($i) => $i['type'] !== 'fl'));
        foreach ($flItems as $f) {
            $mid = null;
            foreach ($items as $k => $it) if ($it['type'] === 'simulation' && $it['unit']['subtest'] === 'tv') { $mid = $it; array_splice($items, $k, 1); break; }
            if (!$mid) foreach ($items as $k => $it) if ($it['type'] === 'strategie' && $it['minutes'] >= 10) { $mid = $it; array_splice($items, $k, 1); break; }
            if (!$mid) foreach ($items as $k => $it) if (!in_array($it['type'], ['karten', 'leicht', 'zwischentest', 'strategie'], true) && $it['minutes'] >= 25 && $it['minutes'] <= 60) { $mid = $it; array_splice($items, $k, 1); break; }
            if (!$mid) $mid = ['type' => 'karten', 'book' => 'karten', 'minutes' => 20, 'between' => true];
            $total = 6 + 2 + $mid['minutes'] + 2 + 7;
            $at = self::take($slots, $total);
            if ($at === null) { $left[] = $f; if (empty($mid['between'])) $left[] = $mid; continue; }
            $rows[] = self::rowFor(['type' => 'fl_ein', 'unit' => $f['unit'], 'minutes' => 6], $day, $at);
            $rows[] = self::rowFor($mid, $day, $at + 8);
            $rows[] = self::rowFor(['type' => 'fl_wieder', 'unit' => $f['unit'], 'minutes' => 7], $day, $at + 8 + $mid['minutes'] + 2);
        }
        foreach ($items as $it) {
            $at = self::take($slots, $it['minutes']);
            if ($at === null && $it['type'] === 'lesen' && $it['minutes'] > 25) {
                // kürzen: so viele Seiten, wie in die größte Lücke passen (mindestens 25 min)
                $gap = 0;
                foreach ($slots as [$s, $e]) $gap = max($gap, $e - $s);
                if ($gap >= 25 && empty($it['chunk']['parts'])) {
                    $c = $it['chunk'];
                    $mpp = TmsStoff::MIN_PER_PAGE[$it['book']];
                    $pages = max(1, (int)floor($gap / $mpp));
                    if ($pages < $c['pages']) {
                        $first = $c; $first['to'] = $c['from'] + $pages - 1; $first['pages'] = $pages; $first['minutes'] = (int)max(25, min($gap, round($pages * $mpp)));
                        $rest = $c; $rest['from'] = $first['to'] + 1; $rest['pages'] = $c['pages'] - $pages; $rest['minutes'] = (int)max(25, round($rest['pages'] * $mpp / 5) * 5);
                        $it = ['type' => 'lesen', 'chunk' => $first, 'book' => $it['book'], 'minutes' => $first['minutes']];
                        $at = self::take($slots, $it['minutes']);
                        $left[] = ['type' => 'lesen', 'chunk' => $rest, 'book' => $it['book'], 'minutes' => $rest['minutes']];
                    }
                }
            }
            if ($at === null && in_array($it['type'], ['lesen', 'simulation', 'wiederholen', 'zwischentest', 'nw_lernen', 'nw_test', 'nw_sonntag', 'nw_final'], true)) {
                // Notlösung: niedrigere, nicht fixe Termine/Arbeit überdecken → Konflikt melden
                $fb = self::slots($day, true);
                foreach ($rows as $r) $fb = self::cut($fb, $r['start'], $r['start'] + $r['minutes'] + self::BREAK);
                $at2 = self::take($fb, $it['minutes']);
                if ($at2 !== null) {
                    $at = $at2;
                    $slots = self::cut($slots, $at, $at + $it['minutes'] + self::BREAK);
                    $over = array_filter(self::busyEvents($day, false), fn($e) => $e['s'] < $at + $it['minutes'] && $e['e'] > $at && !$e['fixed'] && $e['origin'] !== 'study');
                    foreach ($over as $e) self::$conflicts[] = ['day' => $day, 'text' => 'Lernen (' . self::hm($at) . ') überschneidet „' . $e['title'] . '“ – ' . Priority::GROUPS[$e['group']] . ' steht in deinen Prioritäten unter Lernen. Termin verschieben oder als fix markieren?'];
                }
            }
            if ($at === null) { $left[] = $it; continue; }
            $rows[] = self::rowFor($it, $day, $at);
        }
        // Update 10: nie mehr als die eingetragene Zeit (z. B. Karteikarten zwischen Fakten lernen) – kürzbare Einträge kürzen
        if ($target !== null) {
            $over = array_sum(array_column($rows, 'minutes')) - $target;
            foreach (['strategie', 'karten', 'natfragen'] as $kind) {
                foreach ($rows as $k => $r) {
                    if ($over <= 0) break 2;
                    if ($r['kind'] !== $kind) continue;
                    if ($kind === 'strategie' && $r['minutes'] <= $over) { $over -= $r['minutes']; unset($rows[$k]); continue; }
                    $cut = min($over, $r['minutes'] - 10);
                    if ($cut <= 0) continue;
                    $rows[$k]['minutes'] -= $cut;
                    $over -= $cut;
                }
            }
            $rows = array_values($rows);
        }
        usort($rows, fn($a, $b) => $a['start'] <=> $b['start']);
        foreach ($rows as $r) { self::insert($r); $count++; $minutes += $r['minutes']; }
        return $left;
    }

    /** Update 11: Einträge der Lernphase NW an einem Tag einplanen (gleiche Regeln wie der übrige Lernplan) */
    public static function placeItems(string $day, array $items): array
    {
        // Reihenfolge bleibt erhalten (Unterkapitel in Buchreihenfolge, Abschlusstest danach): jeder Block beginnt nach dem vorigen
        $slots = self::slots($day);
        $cursor = 0; $rows = []; $left = []; $count = 0; $minutes = 0;
        $find = function (array $sl, int $min) use (&$cursor): ?int {
            foreach ($sl as [$s, $e]) { $at = max($s, $cursor); if ($e - $at >= $min) return $at; }
            return null;
        };
        foreach ($items as $it) {
            $at = $find($slots, (int)$it['minutes']);
            if ($at === null && $it['type'] !== 'nw_reserve') {
                // Notlösung wie im übrigen Lernplan: niedrigere, nicht fixe Blöcke überdecken (sie weichen danach aus) → Konflikt melden
                $at = $find(self::slots($day, true), (int)$it['minutes']);
                if ($at !== null) {
                    $over = array_filter(self::busyEvents($day, false), fn($e) => $e['s'] < $at + $it['minutes'] && $e['e'] > $at && !$e['fixed'] && $e['origin'] !== 'study');
                    foreach ($over as $e) self::$conflicts[] = ['day' => $day, 'text' => 'Lernen (' . self::hm($at) . ') überschneidet „' . $e['title'] . '“ – ' . Priority::GROUPS[$e['group']] . ' steht in deinen Prioritäten unter Lernen. Termin verschieben oder als fix markieren?'];
                }
            }
            if ($at === null) { $left[] = $it; continue; }
            $rows[] = self::rowFor($it, $day, $at);
            $cursor = $at + (int)$it['minutes'] + self::BREAK;
        }
        foreach ($rows as $r) { self::insert($r); $count++; $minutes += $r['minutes']; }
        return ['count' => $count, 'minutes' => $minutes, 'left' => $left];
    }

    /** Konflikte, die beim Einplanen entstanden sind (für NwPlan) */
    public static function pendingConflicts(): array
    {
        return self::$conflicts;
    }

    /** Frühestes passendes Intervall belegen (mit Pause danach) */
    private static function take(array &$slots, int $min): ?int
    {
        foreach ($slots as $i => [$s, $e]) {
            if ($e - $s >= $min) {
                $slots[$i][0] = $s + $min + self::BREAK;
                if ($slots[$i][1] - $slots[$i][0] < 15) array_splice($slots, $i, 1);
                return $s;
            }
        }
        return null;
    }

    private static function cut(array $slots, int $s, int $e): array
    {
        $out = [];
        foreach ($slots as [$a, $b]) {
            if ($e <= $a || $s >= $b) { $out[] = [$a, $b]; continue; }
            if ($s - $a >= 15) $out[] = [$a, $s];
            if ($b - $e >= 15) $out[] = [$e, $b];
        }
        return $out;
    }

    /** Zeile (Titel, genaue Anweisung) für einen Eintrag */
    private static function rowFor(array $it, string $day, int $start): array
    {
        $u = $it['unit'] ?? ($it['chunk']['unit'] ?? null);
        $r = ['day' => $day, 'start' => $start, 'minutes' => (int)$it['minutes'], 'kind' => $it['type'], 'unit_id' => $u['id'] ?? null, 'subtest' => $u['subtest'] ?? '',
            'book' => $u['book'] ?? ($it['book'] ?? ''), 'title' => '', 'detail' => '', 'page_from' => null, 'page_to' => null, 'ref' => null, 'plan_key' => ''];
        $sn = fn(string $st) => Tms::SUBTESTS[$st][1] ?? $st;
        switch ($it['type']) {
            case 'hinweise':
                $r['title'] = TmsStoff::bookName($u['book']) . ': Hinweise lesen';
                $r['detail'] = TmsStoff::bookName($u['book']) . "-Buch S. {$u['page_from']}–{$u['page_to']}: Einführung lesen (wie das Buch aufgebaut ist). Danach abhaken.";
                [$r['page_from'], $r['page_to']] = [$u['page_from'], $u['page_to']];
                $r['plan_key'] = 'h:' . $u['id'];
                break;
            case 'lesen':
                $c = $it['chunk'];
                $parts = $c['parts'] ?? [[$u, $c['from'], $c['to']]];
                $first = $parts[0][0];
                $last = $parts[count($parts) - 1];
                $r['title'] = TmsStoff::bookName($first['book']) . ' ' . implode(' + ', array_map(fn($p) => $p[0]['code'], $parts)) . ' ' . ($first['title'] ?? '');
                if (count($parts) > 1) $r['title'] = TmsStoff::bookName($first['book']) . ' ' . implode(' + ', array_map(fn($p) => $p[0]['code'], $parts));
                $r['title'] .= ' (S. ' . $parts[0][1] . '–' . $last[2] . ')';
                $est = $last[0]['est_end'] && $last[2] >= $last[0]['page_to'] ? ' (Ende geschätzt – bitte prüfen)' : '';
                $r['detail'] = TmsStoff::bookName($first['book']) . "-Buch, Kap. {$first['chapter']} {$first['chapter_title']}: "
                    . implode('; ', array_map(fn($p) => "{$p[0]['code']} {$p[0]['title']} S. {$p[1]}–{$p[2]}", $parts)) . $est
                    . '. Gründlich lesen, Wichtiges markieren. Danach „Erledigt“ und den Analyse-Prompt für deinen Claude-Chat kopieren.';
                $r['page_from'] = $parts[0][1];
                $r['page_to'] = $last[2];
                $r['ref'] = ['parts' => array_map(fn($p) => ['unit_id' => $p[0]['id'], 'from' => $p[1], 'to' => $p[2]], $parts)];
                // Update 10: konkreter Block – Wichtigkeit laut Wissensbasis, Merkpunkte, Zielzeit, Foto-Hinweis
                $pagesN = $last[2] - $parts[0][1] + 1;
                $r['ref']['pages'] = $pagesN;
                $r['ref']['min_per_page'] = round((int)$it['minutes'] / max(1, $pagesN), 1);
                $r['ref']['tasks'] = 'Nach dem Lesen: 3 eigene Fragen formulieren und ohne Buch beantworten. Formeln aus diesen Seiten auf Karteikarten.';
                if (class_exists('Knowledge')) {
                    $f = Knowledge::focusFor($first['book'], array_map(fn($p) => $p[0]['code'], $parts));
                    if ($f['importance'] !== null) { $r['ref']['importance'] = $f['importance']; $r['ref']['why'] = mb_substr($f['why'], 0, 220); }
                    if ($f['focus']) $r['ref']['focus'] = $f['focus'];
                }
                $r['ref']['photo'] = true;
                $r['plan_key'] = 'l:' . $first['id'] . ':' . $parts[0][1];
                break;
            case 'einleitung':
                $r['title'] = $sn($u['subtest']) . ': Strategie lernen';
                $r['detail'] = $sn($u['subtest']) . "-Buch Einleitung S. {$u['page_from']}–{$u['page_to']} lesen. Die Strategie danach in 3 Sätzen für dich zusammenfassen und „Strategie gelernt“ abhaken.";
                [$r['page_from'], $r['page_to']] = [$u['page_from'], $u['page_to']];
                if (class_exists('Knowledge') && ($ks = Knowledge::strategies($u['subtest']))) {
                    $k = $ks[0];
                    $r['ref'] = ['strategy' => ['title' => $k[1], 'text' => mb_substr($k[2], 0, 400), 'steps' => array_slice((array)$k[3], 0, 5), 'evidence' => $k[4],
                        'sources' => array_map(fn($x) => Knowledge::sourceName($x), (array)$k[5])], 'mini' => 'Danach 2 Aufgaben aus Simulation 1 nur mit dieser Strategie probieren (ohne Zeitdruck).'];
                }
                $r['plan_key'] = 'e:' . $u['id'];
                break;
            case 'simulation':
                $lim = self::SIM_MIN[$u['subtest']];
                $r['title'] = $sn($u['subtest']) . ' Simulation ' . $u['sim_no'];
                $texts = $u['extra']['texts'] ?? [];
                $r['detail'] = $sn($u['subtest']) . "-Buch S. {$u['page_from']}–{$u['page_to']}" . ($texts ? ' (Texte: ' . implode(', ', $texts) . ')' : '')
                    . ". Zeit: genau $lim min wie im Test, Timer in der App. Danach mit den Lösungen ab S. {$u['sol_page']} vergleichen und Ergebnis eintragen.";
                [$r['page_from'], $r['page_to']] = [$u['page_from'], $u['page_to']];
                $r['ref'] = ['limit' => $lim, 'tasks' => TmsStoff::SIM_TASKS[$u['subtest']], 'texts' => $texts, 'label' => 'NACHBAU',
                    'label_text' => 'Übungsbuch des Verlags (' . $sn($u['subtest']) . '-Buch S. ' . $u['page_from'] . '–' . $u['page_to'] . ') – keine Original-TMS-Aufgaben. Original-Aufgaben gibt es nur in den offiziellen Test-Infos.'];
                if (class_exists('Knowledge') && ($ks = Knowledge::strategies($u['subtest']))) $r['ref']['strategy_hint'] = $ks[0][1];
                $r['plan_key'] = 's:' . $u['id'];
                break;
            case 'fl_ein':
                $p = (int)($u['extra']['einpraegen'] ?? $u['page_from']);
                $r['title'] = 'Fakten lernen ' . $u['sim_no'] . ': Einprägen';
                $r['detail'] = "Fakten-lernen-Buch S. $p: genau 6 min einprägen. Danach etwas anderes machen (wie im Test), dann die Wiedergabe.";
                [$r['page_from'], $r['page_to']] = [$p, $p];
                $r['ref'] = ['limit' => 6];
                $r['plan_key'] = 'fe:' . $u['id'];
                break;
            case 'fl_wieder':
                $p = (int)($u['extra']['wiedergabe'] ?? $u['page_to']);
                $r['title'] = 'Fakten lernen ' . $u['sim_no'] . ': Wiedergabe';
                $r['detail'] = "Fakten-lernen-Buch S. $p: 7 min, 20 Fragen. Lösungen ab S. {$u['sol_page']}. Ergebnis eintragen.";
                [$r['page_from'], $r['page_to']] = [$p, $p];
                $r['ref'] = ['limit' => 7, 'tasks' => 20];
                $r['plan_key'] = 'fw:' . $u['id'];
                break;
            case 'karten':
            case 'leicht':
                $r['title'] = $it['type'] === 'leicht' ? 'Locker wiederholen' : 'Karteikarten wiederholen';
                $r['detail'] = $it['type'] === 'leicht' ? 'Nur Karteikarten, nichts Neues. Früh schlafen gehen.' : 'Fällige Karten zuerst, dann schwierige. Ehrlich bewerten.';
                $r['book'] = '';
                $r['plan_key'] = ($it['type'] === 'leicht' ? 'lk:' : 'k:') . $day . (!empty($it['between']) ? ':m' : '');
                break;
            case 'wiederholen':
                [$b, $ch] = explode(':', $it['chapter']);
                $cs = TmsScore::compute()['chapters'][$it['chapter']] ?? null;
                $r['book'] = $b;
                $r['subtest'] = 'nw';
                $r['title'] = 'Wiederholen: ' . TmsStoff::bookName($b) . ' Kap. ' . $ch . ($cs ? ' ' . $cs['title'] : '');
                $r['detail'] = 'Kapitel überfliegen, deine Markierungen lesen, dann Karteikarten und Fragen genau dieses Kapitels.' . ($cs ? ' Stand: ' . ['rot' => 'rot', 'gelb' => 'gelb', 'gruen' => 'grün'][$cs['ampel']] . '.' : '');
                $r['ref'] = ['chapter' => $it['chapter']];
                $r['plan_key'] = 'w:' . $it['chapter'] . ':' . $day;
                break;
            case 'natfragen':
                $r['title'] = 'Nat-Fragen üben';
                $r['detail'] = '20 Fragen aus deiner Datenbank, gemischt aus allen Fächern, schwache Kapitel häufiger.';
                $r['subtest'] = 'nw';
                $r['plan_key'] = 'n:' . $day . ':' . $start;
                break;
            case 'zwischentest':
                $r['title'] = 'Zwischentest';
                $r['detail'] = '30–40 Nat-Fragen (etwa 60 % aus den letzten zwei Wochen, 40 % älter) + Blick auf deine Simulationen. Danach aktualisiert die App Ampel und Plan.';
                $r['subtest'] = 'nw';
                $r['plan_key'] = 'z:' . $day;
                break;
            case 'nw_lernen':
                $p = $it['piece']; $nu = $p['unit'];
                $part = $p['part_of'] > 1 ? " (Teil {$p['part_no']} von {$p['part_of']})" : '';
                $r['subtest'] = 'nw';
                $r['book'] = 'nw';
                $r['title'] = $nu['subject'] . ': ' . $nu['title'] . $part;
                $r['detail'] = $nu['subject'] . ($nu['book'] ? ' (' . $nu['book'] . ')' : '') . ", Kap. {$nu['chapter_nr']} {$nu['chapter_title']}: „{$nu['title']}“ S. {$p['page_from']}–{$p['page_to']}"
                    . '. Im Buch lernen, dann die Seiten fotografieren und hochladen. Danach die neuen Karten (Lernziele zuerst) und zum Schluss der Abschlusstest.';
                [$r['page_from'], $r['page_to']] = [$p['page_from'], $p['page_to']];
                $r['ref'] = ['unit_id' => $nu['id'], 'plan_id' => $it['plan_id'] ?? null, 'part_id' => $p['part_id'] ?? null, 'part_no' => $p['part_no'], 'part_of' => $p['part_of'], 'page_from' => $p['page_from'], 'page_to' => $p['page_to'],
                    'pages' => $p['page_to'] - $p['page_from'] + 1, 'effort' => round($p['effort'], 2), 'est' => (int)round($p['est']), 'relevance' => $nu['relevance'], 'subject' => $nu['subject'], 'chapter' => $nu['chapter_nr'] . ' ' . $nu['chapter_title']];
                $r['plan_key'] = !empty($p['part_id']) ? 'nwp:' . $p['part_id'] : 'nw:' . $nu['id'] . ':' . $p['part_no'];
                if (!empty($it['puffer'])) { $r['title'] = 'Puffer: ' . $r['title']; $r['detail'] = 'Nachgeholt im Pufferblock (verpasst). ' . $r['detail']; $r['ref']['puffer'] = true; }
                break;
            case 'nw_puffer':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = 'Puffer (' . (int)$it['minutes'] . ' min)';
                $r['detail'] = 'Fester Puffer der Woche. Hier landet zuerst, was du verpasst hast. Ist nichts offen: fällige Karten wiederholen oder Lücken aus dem Sonntagstest schließen.';
                $r['plan_key'] = 'nwb:' . $day;
                break;
            case 'nw_wdh':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = !empty($it['light']) ? 'Ruhige Wiederholung (freiwillig)' : 'Wiederholung Naturwissenschaften';
                $r['detail'] = !empty($it['light']) ? 'Tag vor dem Test: kein Test, nur kurz fällige Karten, wenn du magst. Früh schlafen.'
                    : 'Kein neuer Stoff. Fällige Karten und Übungsfragen, danach rote und gelbe Lernziele aus der Wissenslandkarte.';
                $r['plan_key'] = 'nww:' . $day;
                break;
            case 'nw_probe':
                $pb = $it['probe'];
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = $pb['title'];
                $r['detail'] = $pb['detail'];
                $r['ref'] = ['probe' => $pb['kind'], 'part' => $pb['part'], 'subtests' => $pb['subtests'], 'limit' => (int)$it['minutes']];
                $r['plan_key'] = 'nwx:' . $day . ':' . $pb['part'];
                break;
            case 'nw_test':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = 'Abschlusstest (20 min)';
                $r['detail'] = 'Feste Zeitbox: 40 % heutiger Stoff (Lernziele zuerst), 40 % fällige Wiederholungen, 20 % deine schwächsten Themen.';
                $r['ref'] = ['limit' => (int)$it['minutes']];
                $r['plan_key'] = 'nwt:' . $day;
                break;
            case 'nw_reserve':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = !empty($it['done_all']) ? 'Wiederholen (Stoff ist durch)' : (!empty($it['spare']) ? 'Reserve-Tag' : 'Reserve');
                $r['detail'] = !empty($it['spare']) || !empty($it['done_all']) ? 'Kein neuer Stoff geplant. Fällige Karten wiederholen oder Lücken aus dem Sonntagstest schließen. Fällt ein Lerntag aus, rückt der Stoff hierher.'
                    : 'Puffer (ca. 8 % deiner Zeit): fällige Karten wiederholen oder schon mit dem Stoff von morgen anfangen. Musst du heute früher aufhören, bleibt der Plan trotzdem stabil.';
                $r['plan_key'] = 'nwr:' . $day;
                break;
            case 'nw_untertest':
                $t = $it['task'];
                $r['subtest'] = $t['subtest']; $r['book'] = 'nw';
                $r['title'] = (!empty($it['ueben']) ? 'Üben ' : '') . $t['short'] . ': ' . ($t['unit'] ? $t['unit']['title'] : 'Übung') . ' (' . (int)$it['minutes'] . ' min)';
                $tu = $t['unit'];
                $where = $tu ? ($tu['kind'] === 'einleitung' ? 'Einleitung im Übungsbuch lesen und die Strategie an den ersten Beispielen ausprobieren' : 'Simulation ' . ($tu['sim_no'] ?? '') . ($tu['page_from'] ? ' (S. ' . $tu['page_from'] . '–' . $tu['page_to'] . ')' : '') . ' aus deinem Übungsbuch: so viele Aufgaben wie in die Zeit passen, mit Stoppuhr')
                    : 'Aufgaben aus deinem Übungsbuch mit Stoppuhr';
                $r['detail'] = $t['name'] . ': ' . $where . '.' . ($t['strategy'] !== '' ? ' Strategie: ' . mb_substr($t['strategy'], 0, 300) : '') . ' Reihenfolge nach deinem Einstufungstest (schwächster Untertest zuerst, jeder mindestens einmal pro Woche).';
                $r['ref'] = ['subtest' => $t['subtest'], 'tms_unit_id' => $tu['id'] ?? null, 'label' => $t['label'], 'label_text' => 'Aufgaben aus deinem Übungsbuch (Original)'];
                $r['plan_key'] = 'nwu:' . $day;
                break;
            case 'nw_reparatur':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = 'Reparatur (Reserve-Samstag)';
                $r['detail'] = 'Kein neuer Stoff. Rote und gelbe Lernziele aus der Wissenslandkarte wiederholen (Seiten stehen in der Reparatur-Liste), danach fällige Karten. Fällt ein Lerntag aus, rückt der Stoff hierher.';
                $r['plan_key'] = 'nwp:' . $day;
                break;
            case 'nw_sonntag':
            case 'nw_final':
                $r['subtest'] = 'nw'; $r['book'] = 'nw';
                $r['title'] = $it['type'] === 'nw_final' ? 'Großer Abschlusstest Naturwissenschaften' : 'Sonntagstest: gesamter bisheriger Stoff';
                $r['detail'] = 'Kein neuer Stoff. Fragen aus allen bisher gelernten Unterkapiteln (etwa 1,5 min pro Frage), danach die Wissenslandkarte mit Ampel und Reparatur-Liste.'
                    . ($it['type'] === 'nw_final' ? ' Grundlage für den Plan ab 15.2.' : '');
                $r['ref'] = ['limit' => (int)$it['minutes'], 'questions' => max(5, (int)floor($it['minutes'] / 1.5))];
                $r['plan_key'] = ($it['type'] === 'nw_final' ? 'nwf:' : 'nws:') . $day;
                break;
            case 'strategie':
                $d = $it['drill'];
                $r['subtest'] = $d['subtest'];
                $r['book'] = '';
                $r['title'] = ($d['subtest'] === 'nw' ? 'Nat' : $sn($d['subtest'])) . ': ' . $d['title'];
                $r['detail'] = mb_substr($d['text'], 0, 590);
                $r['ref'] = ['drill' => $d['key'], 'steps' => $d['steps'], 'material' => $d['material'], 'label' => 'EIGENE ÜBUNG',
                    'label_text' => 'Übungsform aus der Wissensbasis, keine Original-TMS-Aufgabe' . ($d['material'] ? '; Material: schon bearbeitete Simulationen aus deinem Übungsbuch (Nachbau)' : ''),
                    'sources' => array_map(fn($s) => Knowledge::sourceName($s), $d['sources'])];
                $r['plan_key'] = 'd:' . $d['subtest'] . ':' . $d['key'] . ':' . $day . ':' . $start;
                break;
            case 'boss':
                $r['title'] = 'Wochen-Boss';
                $r['detail'] = '10 Fragen aus dieser Woche. Schaffst du 8?';
                $r['plan_key'] = 'b:' . $day;
                break;
        }
        return $r;
    }

    private static function insert(array $r): void
    {
        $time = self::hm((int)$r['start']);
        Db::run('INSERT INTO d3_tms_sessions (day, start_time, minutes, kind, unit_id, subtest, book, title, detail, page_from, page_to, ref_json, phase, plan_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $r['day'], $time . ':00', $r['minutes'], $r['kind'], $r['unit_id'], (string)$r['subtest'], (string)$r['book'], mb_substr($r['title'], 0, 200), mb_substr($r['detail'], 0, 600),
            $r['page_from'], $r['page_to'], $r['ref'] !== null ? json_encode($r['ref'], JSON_UNESCAPED_UNICODE) : null, self::phaseOf($r['day']), mb_substr((string)$r['plan_key'], 0, 60)]);
        $id = (int)Db::pdo()->lastInsertId();
        self::syncCalendar($id);
    }

    /** Lerneinheit im Kalender (Kategorie Lernen) */
    public static function syncCalendar(int $id): void
    {
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid = ?", ['tms-' . $id]);
        $s = Db::one('SELECT * FROM d3_tms_sessions WHERE id = ?', [$id]);
        if (!$s || $s['start_time'] === null || $s['kind'] === 'pause' || $s['status'] === 'verpasst') return;
        $start = new DateTimeImmutable($s['day'] . ' ' . $s['start_time']);
        Db::run("INSERT IGNORE INTO d3_calendar_events (origin, uid, title, start_at, end_at, all_day, category, notes) VALUES ('study', ?, ?, ?, ?, 0, 'lernen', ?)",
            ['tms-' . $id, mb_substr($s['title'], 0, 250), $start->format('Y-m-d H:i:s'), $start->modify('+' . (int)$s['minutes'] . ' minutes')->format('Y-m-d H:i:s'), mb_substr($s['detail'], 0, 500)]);
    }

    /**
     * Hat Lernen Vorrang vor Training: überlappende (nicht fixe) Trainings der nächsten 7 Tage in die nächste freie Lücke
     * am selben Tag legen – mit Rückgängig. Klappt das nicht, steht es in „Konflikte“.
     */
    private static function yieldTraining(string $from): int
    {
        if (!Plan::available()) return 0;
        $n = 0;
        $to = (new DateTimeImmutable($from))->modify('+7 days')->format('Y-m-d');
        $conf = (array)Settings::get('tms_conflicts', []);
        foreach (Db::all("SELECT day, start_time, minutes, title FROM d3_tms_sessions WHERE day BETWEEN ? AND ? AND status = 'geplant' AND start_time IS NOT NULL", [$from, $to]) as $s) {
            $ss = self::toMin(substr((string)$s['start_time'], 0, 5));
            $se = $ss + (int)$s['minutes'];
            foreach (Calendar::eventsForDay($s['day']) as $e) {
                if ($e['origin'] !== 'plan' || !empty($e['fixed']) || !Priority::outranks('lernen', Priority::groupOf($e))) continue;
                $es = self::toMin(substr($e['start_at'], 11, 5));
                $ee = self::toMin(substr($e['end_at'], 11, 5));
                if ($es >= $se || $ee <= $ss) continue;
                if (!preg_match('/^plan-(\d{4}-\d{2}-\d{2})-(\d+)$/', (string)$e['uid'], $m)) continue;
                $nr = 0;
                foreach (Plan::sessions($m[1]) as $sx) if ((int)$sx['slot'] === (int)$m[2]) $nr = (int)$sx['nr'];
                DayPlanner::clearCache();
                $time = $nr ? DayPlanner::place($s['day'], max(15, $ee - $es), '', [$e['uid']]) : null;
                if (!$time) { $conf[] = ['day' => $s['day'], 'text' => '„' . $e['title'] . '“ überschneidet „' . $s['title'] . '“ und hatte keinen anderen Platz an dem Tag.']; continue; }
                try {
                    $res = PlanOps::run([['type' => 'set_time', 'day' => $m[1], 'session' => $nr, 'time' => $time]], 'user', 'Lernen hat Vorrang (Prioritäten)');
                    Db::run('INSERT INTO d3_tms_moves (item_type, title, from_json, to_json, reason, undo_json) VALUES (?,?,?,?,?,?)', ['training', $e['title'],
                        json_encode(['day' => $s['day'], 'time' => substr($e['start_at'], 11, 5)]), json_encode(['day' => $s['day'], 'time' => $time]),
                        'Lernen hat Vorrang vor ' . Priority::GROUPS[Priority::groupOf($e)], json_encode(['batch' => $res['batch'] ?? null])]);
                    $n++;
                } catch (Throwable $ex) {
                    $conf[] = ['day' => $s['day'], 'text' => '„' . $e['title'] . '“ ließ sich nicht verschieben: ' . $ex->getMessage()];
                }
            }
        }
        Settings::set('tms_conflicts', array_slice($conf, 0, 30));
        return $n;
    }

    // ------------------------------------------------------------------ Lesen / Anzeigen

    public static function present(array $s): array
    {
        $s['id'] = (int)$s['id'];
        $s['minutes'] = (int)$s['minutes'];
        $s['time'] = $s['start_time'] ? substr((string)$s['start_time'], 0, 5) : null;
        $s['ref'] = $s['ref_json'] ? json_decode((string)$s['ref_json'], true) : null;
        $s['result'] = $s['result_json'] ? json_decode((string)$s['result_json'], true) : null;
        unset($s['ref_json'], $s['result_json']);
        $s['kind_name'] = self::KINDS[$s['kind']] ?? $s['kind'];
        $s['fix'] = (int)$s['fix'];
        $s['import_done'] = (int)$s['import_done'];
        $s['unit_id'] = $s['unit_id'] !== null ? (int)$s['unit_id'] : null;
        $s['needs_import'] = $s['kind'] === 'lesen' && $s['status'] === 'erledigt' && !$s['import_done'];
        return $s;
    }

    public static function day(string $day): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all('SELECT * FROM d3_tms_sessions WHERE day = ? ORDER BY start_time IS NULL, start_time, id', [$day]));
    }

    public static function range(string $from, string $to): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all('SELECT * FROM d3_tms_sessions WHERE day BETWEEN ? AND ? ORDER BY day, start_time, id', [$from, $to]));
    }

    public static function session(int $id): array
    {
        $s = Db::one('SELECT * FROM d3_tms_sessions WHERE id = ?', [$id]);
        if (!$s) throw new InvalidArgumentException('Einheit nicht gefunden');
        $p = self::present($s);
        if ($p['unit_id']) $p['unit'] = TmsStoff::get($p['unit_id']);
        return $p;
    }

    /** Einheit erledigt (mit Ergebnis je Art) */
    public static function complete(int $id, array $in): array
    {
        $s = self::session($id);
        if ($s['status'] === 'erledigt' && empty($in['update'])) return ['session' => $s, 'xp' => []];
        $used = isset($in['used_min']) && $in['used_min'] !== '' ? max(1, min(600, (int)$in['used_min'])) : $s['minutes'];
        $result = [];
        $replan = false;
        $xp = [];
        Db::begin();
        try {
            switch ($s['kind']) {
                case 'lesen':
                    $parts = $s['ref']['parts'] ?? [];
                    $upTo = isset($in['read_to']) && $in['read_to'] !== '' ? (int)$in['read_to'] : (int)$s['page_to'];
                    if ($upTo < (int)$s['page_from'] - 1 || $upTo > (int)$s['page_to']) throw new InvalidArgumentException('Seite muss zwischen ' . $s['page_from'] . ' und ' . $s['page_to'] . ' liegen.');
                    $pages = 0;
                    foreach ($parts as $p) {
                        $to = min((int)$p['to'], $upTo);
                        if ($to >= (int)$p['from']) { TmsStoff::markRead((int)$p['unit_id'], $to); $pages += $to - (int)$p['from'] + 1; }
                    }
                    $result = ['read_to' => $upTo, 'pages' => $pages];
                    if ($upTo < (int)$s['page_to']) $replan = true;
                    $xp[] = TmsGame::award('pages', "s$id", max(1, $pages) * 2);
                    break;
                case 'hinweise':
                case 'einleitung':
                    if ($s['unit_id']) TmsStoff::markDone($s['unit_id']);
                    $xp[] = TmsGame::award($s['kind'] === 'einleitung' ? 'strategie' : 'hinweise', "u{$s['unit_id']}", $s['kind'] === 'einleitung' ? 15 : 5);
                    break;
                case 'simulation':
                case 'fl_wieder':
                    $total = max(1, min(80, (int)($in['total'] ?? ($s['ref']['tasks'] ?? 20))));
                    $correct = max(0, min($total, (int)($in['correct'] ?? 0)));
                    $wrong = array_values(array_unique(array_filter(array_map('intval', (array)($in['wrong'] ?? [])), fn($n) => $n >= 1 && $n <= $total)));
                    $sec = isset($in['seconds']) ? max(0, min(36000, (int)$in['seconds'])) : $used * 60;
                    $u = $s['unit_id'] ? TmsStoff::get($s['unit_id']) : null;
                    Db::run('INSERT INTO d3_tms_sims (session_id, unit_id, subtest, sim_no, correct, total, seconds, wrong_json, hardest, context, day) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [
                        $id, $s['unit_id'], $u['subtest'] ?? $s['subtest'], $u['sim_no'] ?? null, $correct, $total, $sec, json_encode($wrong), mb_substr(trim((string)($in['hardest'] ?? '')), 0, 120),
                        isset($s['ref']['gp']) ? 'generalprobe' : 'uebung', today()]);
                    if ($s['unit_id']) TmsStoff::markDone($s['unit_id']);
                    $result = ['correct' => $correct, 'total' => $total, 'pct' => (int)round($correct / $total * 100), 'wrong' => $wrong, 'hardest' => (string)($in['hardest'] ?? '')];
                    $xp[] = TmsGame::award('simulation', "s$id", 20 + (int)round($correct / $total * 10));
                    TmsScore::reset();
                    break;
                case 'fl_ein':
                    break;
                case 'nw_lernen':
                    $result = NwPlan::completeBlock($s, $in, $used);
                    if ($result['replan']) $replan = true;
                    $xp[] = TmsGame::award('pages', "s$id", max(1, $result['pages']) * 2);
                    break;
                default:
                    $xp[] = TmsGame::award('einheit', "s$id", max(3, (int)round($used / 5)));
            }
            Db::run("UPDATE d3_tms_sessions SET status = 'erledigt', done_at = NOW(), used_min = ?, started_at = COALESCE(started_at, ?), result_json = ? WHERE id = ?",
                [$used, now()->modify("-$used minutes")->format('Y-m-d H:i:s'), $result ? json_encode($result, JSON_UNESCAPED_UNICODE) : null, $id]);
            $xp[] = TmsGame::award('lernzeit', "s$id", (int)min(30, round($used / 3)));
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        if ($replan) self::markDirty('Teil der Seiten offen');
        return ['session' => self::session($id), 'xp' => array_values(array_filter($xp)), 'game' => TmsGame::status()];
    }

    public static function start(int $id): array
    {
        Db::run('UPDATE d3_tms_sessions SET started_at = COALESCE(started_at, NOW()) WHERE id = ?', [$id]);
        return self::session($id);
    }

    /** Selbst verschieben → wird „fix“ (der Plan richtet sich danach) */
    public static function move(int $id, string $day, ?string $time): array
    {
        $s = self::session($id);
        if ($s['status'] !== 'geplant') throw new InvalidArgumentException('Nur geplante Einheiten lassen sich verschieben.');
        if ($day < today()) throw new InvalidArgumentException('In die Vergangenheit lässt sich nichts verschieben.');
        if ($time !== null && !preg_match('/^\d{2}:\d{2}$/', $time)) throw new InvalidArgumentException('Uhrzeit bitte als HH:MM');
        Db::run('UPDATE d3_tms_sessions SET day = ?, start_time = ?, fix = 1 WHERE id = ?', [$day, $time ? "$time:00" : null, $id]);
        self::syncCalendar($id);
        self::markDirty('Einheit selbst verschoben');
        return self::session($id);
    }

    /** Regelwerk: Uhrzeit/Länge ändern, ohne die Einheit zu „fixieren“ (du kannst sie weiter frei verschieben) */
    public static function reschedule(int $id, string $day, string $time, int $minutes): void
    {
        $s = Db::one('SELECT * FROM d3_tms_sessions WHERE id = ?', [$id]);
        if (!$s || $s['status'] !== 'geplant') throw new InvalidArgumentException('Einheit ist nicht mehr offen');
        Db::run('UPDATE d3_tms_sessions SET day = ?, start_time = ?, minutes = ? WHERE id = ?', [$day, "$time:00", max(5, $minutes), $id]);
        self::syncCalendar($id);
    }

    /** Regelwerk: an diesem Tag kein Platz → Rückstand (kein Kalendereintrag), du entscheidest über den neuen Tag */
    public static function toBacklog(int $id, string $why): void
    {
        $s = Db::one('SELECT * FROM d3_tms_sessions WHERE id = ?', [$id]);
        if (!$s || $s['status'] !== 'geplant') throw new InvalidArgumentException('Einheit ist nicht mehr offen');
        Db::run("UPDATE d3_tms_sessions SET status = 'rueckstand', start_time = NULL WHERE id = ?", [$id]);
        self::syncCalendar($id);
    }

    /** Rückstand wieder einplanen (Vorschlag angenommen oder zurückgenommen) */
    public static function fromBacklog(int $id, string $day, string $time, ?int $minutes = null): void
    {
        $s = Db::one('SELECT * FROM d3_tms_sessions WHERE id = ?', [$id]);
        if (!$s || !in_array($s['status'], ['rueckstand', 'geplant'], true)) throw new InvalidArgumentException('Einheit ist nicht mehr offen');
        if ($day < today()) throw new InvalidArgumentException('Der Tag ist vorbei – bitte einen anderen wählen.');
        Db::run("UPDATE d3_tms_sessions SET status = 'geplant', day = ?, start_time = ?, minutes = ?, fix = 1 WHERE id = ?", [$day, "$time:00", $minutes ?? (int)$s['minutes'], $id]);
        self::syncCalendar($id);
    }

    /** Offene Rückstände (für Lernen → Heute und den Kalender) */
    public static function backlog(): array
    {
        if (!self::available()) return [];
        return array_map([self::class, 'present'], Db::all("SELECT * FROM d3_tms_sessions WHERE status = 'rueckstand' ORDER BY day, id"));
    }

    /** „Heute nicht“: zurück in die Warteschlange, der Plan verteilt neu */
    public static function skip(int $id): array
    {
        $s = self::session($id);
        if ($s['status'] !== 'geplant') throw new InvalidArgumentException('Diese Einheit ist nicht mehr offen.');
        Db::run("UPDATE d3_tms_sessions SET status = 'verpasst' WHERE id = ?", [$id]);
        self::syncCalendar($id);
        return self::generate(today(), 'Einheit verschoben (heute nicht)');
    }

    public static function moves(int $limit = 20): array
    {
        if (!self::available()) return [];
        return array_map(fn($m) => ['id' => (int)$m['id'], 'type' => $m['item_type'], 'title' => $m['title'], 'from' => json_decode((string)$m['from_json'], true),
            'to' => json_decode((string)$m['to_json'], true), 'reason' => $m['reason'], 'undone' => $m['undone_at'] !== null, 'created_at' => $m['created_at']],
            Db::all('SELECT * FROM d3_tms_moves WHERE created_at >= ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), [now()->modify('-14 days')->format('Y-m-d H:i:s')]));
    }

    public static function undoMove(int $id): array
    {
        $m = Db::one('SELECT * FROM d3_tms_moves WHERE id = ?', [$id]);
        if (!$m || $m['undone_at']) throw new InvalidArgumentException('Schon rückgängig gemacht.');
        $u = (array)json_decode((string)$m['undo_json'], true);
        if ($m['item_type'] === 'training') {
            if (empty($u['batch'])) throw new InvalidArgumentException('Rückgängig nicht möglich.');
            PlanOps::undo((string)$u['batch']);
        } else {
            $s = Db::one("SELECT id FROM d3_tms_sessions WHERE plan_key = ? AND status = 'geplant' ORDER BY day LIMIT 1", [$u['plan_key'] ?? '']);
            if (!$s) throw new InvalidArgumentException('Die Einheit gibt es nicht mehr.');
            if (($u['day'] ?? '') < today()) throw new InvalidArgumentException('Der alte Termin liegt schon in der Vergangenheit.');
            self::move((int)$s['id'], (string)$u['day'], $u['time'] ?: null);
            self::generate(today(), 'Verschiebung rückgängig gemacht');
        }
        Db::run('UPDATE d3_tms_moves SET undone_at = NOW() WHERE id = ?', [$id]);
        return ['ok' => true];
    }

    public static function conflicts(): array
    {
        return array_values(array_filter((array)Settings::get('tms_conflicts', []), fn($c) => ($c['day'] ?? '') >= today()));
    }

    /** Gelernte Minuten an einem Tag */
    public static function minutesOn(string $day): float
    {
        if (!self::available()) return 0.0;
        return (float)Db::value("SELECT COALESCE(SUM(COALESCE(used_min, minutes)), 0) FROM d3_tms_sessions WHERE day = ? AND status = 'erledigt' AND kind <> 'pause'", [$day]);
    }

    /** Wochenübersicht (Plan vs. erledigt) */
    public static function week(string $monday): array
    {
        $sun = (new DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        $rows = self::range($monday, $sun);
        $plan = array_sum(array_map(fn($s) => $s['kind'] === 'pause' ? 0 : $s['minutes'], array_filter($rows, fn($s) => $s['status'] !== 'verpasst' || true)));
        $done = array_sum(array_map(fn($s) => (int)($s['used_min'] ?? $s['minutes']), array_filter($rows, fn($s) => $s['status'] === 'erledigt' && $s['kind'] !== 'pause')));
        return ['monday' => $monday, 'planned_min' => $plan, 'done_min' => $done, 'sessions' => $rows];
    }

    /** Sind wir auf Kurs zu PR 95? (Seiten, Simulationen, Prognose) */
    public static function onTrack(): array
    {
        $prog = TmsStoff::progress();
        $pages = array_sum(array_column($prog, 'pages'));
        $read = array_sum(array_column($prog, 'read'));
        $start = Tms::profile()['plan_start'];
        $shouldPct = 0.0;
        if (today() >= $start) {
            $tot = max(1, (new DateTimeImmutable($start))->diff(new DateTimeImmutable(self::PHASE_B))->days);
            $el = min($tot, (new DateTimeImmutable($start))->diff(new DateTimeImmutable(today()))->days);
            $shouldPct = $el / $tot;
        }
        $isPct = $pages ? $read / $pages : 0;
        $f = TmsScore::forecast();
        $behind = $shouldPct - $isPct;
        $status = $behind > 0.15 || $f['status'] === 'rot' ? 'rot' : ($behind > 0.05 || $f['status'] === 'gelb' ? 'gelb' : 'gruen');
        $msg = match ($status) {
            'gruen' => 'Auf Kurs: Stoff und Prognose passen zu deinem Ziel.',
            'gelb' => 'Knapp: ' . ($behind > 0.05 ? 'etwas hinter dem Seitenplan. ' : '') . 'Bleib dran – kleine Extra-Einheiten reichen.',
            default => 'Noch nicht auf Kurs: ' . ($behind > 0.15 ? 'deutlich hinter dem Seitenplan. ' : '') . 'Mehr Lernzeit eintragen oder schwache Kapitel priorisieren.',
        };
        return ['status' => $status, 'text' => $msg, 'pages' => $pages, 'read' => $read, 'should_pct' => (int)round($shouldPct * 100), 'is_pct' => (int)round($isPct * 100), 'forecast' => $f];
    }
}
