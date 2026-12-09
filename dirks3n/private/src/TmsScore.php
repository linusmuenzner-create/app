<?php
declare(strict_types=1);

/**
 * Phase 4 (+4b): Einstufungstest und eigene Antworten auswerten → Trefferquote, Ampel und Lernbedarf
 * pro Untertest, Fach, Kapitel und Abschnitt. Reines PHP, keine KI.
 *
 * Lernbedarf = (1 − Trefferquote) × Gewicht × Umfang
 *   Gewicht: Untertest nach Aufgabenzahl im echten Test; in Nat Bio > Chemie > Physik > Mathe.
 *   Umfang:  Seiten (Nat) bzw. eine feste Größe für die Strategie-Untertests.
 * Weniger als 3 Fragen → „unsicher“ (Ampel höchstens gelb).
 */
final class TmsScore
{
    /** Feste Zuordnung der Einstufungsaufgaben (Nat) zu Buch und Abschnitt */
    public const MAP = [
        'NW-M1' => 'mathe:2.7', 'NW-M2' => 'mathe:6.5', 'NW-M3' => 'mathe:4.2', 'NW-M4' => 'mathe:6.3',
        'NW-P1' => 'physik:2.1', 'NW-P2' => 'physik:6.4', 'NW-P3' => 'physik:3.3', 'NW-P4' => 'physik:5.4', 'NW-P5' => 'physik:4.2',
        'NW-C1' => 'chemie:2.1', 'NW-C2' => 'chemie:8.2', 'NW-C3' => 'chemie:7.2', 'NW-C4' => 'chemie:8.3', 'NW-C5' => 'chemie:6.4', 'NW-C6' => 'chemie:2.3',
        'NW-B1' => 'bio:2.5', 'NW-B2' => 'bio:8.1', 'NW-B3' => 'bio:6.2', 'NW-B4' => 'bio:4.8', 'NW-B5' => 'bio:4.6', 'NW-B6' => 'bio:7.3', 'NW-B7' => 'bio:5.4',
    ];
    /** Nicht eindeutig – bitte prüfen (mit Begründung) */
    public const UNCLEAR = [
        'NW-M4' => 'Exponentieller Zerfall: Mathe 6.3 (Funktionen) oder Chemie 2.2 (Radioaktivität)?',
        'NW-B1' => 'Ort des Citratzyklus: Bio 2.5 (Zellstoffwechsel) oder 2.4 (Zellorganellen)?',
        'NW-B3' => 'Meiose: Bio 6.2 (Keimzellreifung) oder 3.1 (Zellzyklus)?',
    ];
    public const STRATEGY_SIZE = 12.0;
    private static ?array $cache = null;

    public static function map(): array
    {
        $m = self::MAP;
        foreach ((array)Settings::get('tms_map', []) as $code => $v) {
            if (isset(self::MAP[$code]) && is_string($v) && preg_match('/^(bio|chemie|physik|mathe):\d+\.\d+$/', $v)) $m[$code] = $v;
        }
        return $m;
    }

    public static function setMap(string $code, string $target): void
    {
        if (!isset(self::MAP[$code])) throw new InvalidArgumentException('Unbekannte Aufgabe');
        [$b, $c] = array_pad(explode(':', $target, 2), 2, '');
        if (!TmsStoff::byCode($b, $c)) throw new InvalidArgumentException('Abschnitt nicht gefunden');
        $m = (array)Settings::get('tms_map', []);
        $m[$code] = "$b:$c";
        $m['_checked'][$code] = true;
        Settings::set('tms_map', $m);
        self::$cache = null;
    }

    public static function unclear(): array
    {
        $m = self::map();
        $checked = (array)(Settings::get('tms_map', [])['_checked'] ?? []);
        $out = [];
        foreach (self::UNCLEAR as $code => $why) $out[] = ['code' => $code, 'why' => $why, 'target' => $m[$code], 'checked' => !empty($checked[$code])];
        return $out;
    }

    public static function setAmpel(string $key, ?string $color): void
    {
        $a = (array)Settings::get('tms_ampel', []);
        if ($color === null || $color === '') unset($a[$key]);
        elseif (in_array($color, ['gruen', 'gelb', 'rot'], true)) $a[$key] = $color;
        else throw new InvalidArgumentException('Farbe unbekannt');
        Settings::set('tms_ampel', $a);
        self::$cache = null;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    private static function ampelOf(float $rate, bool $unsure): string
    {
        $c = $rate >= 0.8 ? 'gruen' : ($rate >= 0.5 ? 'gelb' : 'rot');
        if ($unsure && $c === 'gruen') $c = 'gelb';
        return $c;
    }

    /** Alles auf einmal: Untertests, Fächer, Kapitel, Abschnitte, Top 10 */
    public static function compute(): array
    {
        if (self::$cache !== null) return self::$cache;
        $map = self::map();
        $done = PlacementTest::available() ? PlacementTest::lastDone() : null;
        $res = $done ? (array)json_decode((string)$done['result_json'], true) : [];
        $types = [];
        if ($done) foreach (Db::all('SELECT task_id, error_type FROM d3_pt_answers WHERE run_id = ?', [(int)$done['id']]) as $a) $types[(int)$a['task_id']] = $a['error_type'];

        $sub = [];
        foreach (Tms::SUBTESTS as $k => $s) $sub[$k] = ['key' => $k, 'name' => $s[0], 'short' => $s[1], 'tasks' => $s[2], 'n' => 0, 'correct' => 0, 'sec' => 0, 'target_sec' => (int)round($s[3] * 60 / $s[2]), 'errors' => []];
        $book = [];
        foreach (TmsStoff::BOOKS as $b => $name) $book[$b] = ['book' => $b, 'name' => $name, 'n' => 0, 'correct' => 0, 'sec' => 0, 'errors' => []];
        $sec = [];   // "bio:4.6" => n/correct (Einstufung)
        $tasks = [];
        foreach ((array)($res['tasks'] ?? []) as $t) {
            $g = (string)$t['grp'];
            if (!isset($sub[$g])) continue;
            $ok = !empty($t['ok']);
            $sub[$g]['n']++; $sub[$g]['correct'] += $ok ? 1 : 0; $sub[$g]['sec'] += (int)$t['seconds'];
            $et = $ok ? null : ($types[(int)$t['task_id']] ?? $t['suggest'] ?? 'wissen');
            if ($et) $sub[$g]['errors'][$et] = ($sub[$g]['errors'][$et] ?? 0) + 1;
            $target = $map[$t['code']] ?? null;
            if ($target) {
                [$b] = explode(':', $target);
                $book[$b]['n']++; $book[$b]['correct'] += $ok ? 1 : 0; $book[$b]['sec'] += (int)$t['seconds'];
                if ($et) $book[$b]['errors'][$et] = ($book[$b]['errors'][$et] ?? 0) + 1;
                $sec[$target] ??= ['n' => 0, 'correct' => 0, 'sec' => 0];
                $sec[$target]['n']++; $sec[$target]['correct'] += $ok ? 1 : 0; $sec[$target]['sec'] += (int)$t['seconds'];
            }
            $tasks[] = ['code' => $t['code'], 'grp' => $g, 'ok' => $ok, 'target' => $target, 'seconds' => (int)$t['seconds'], 'error' => $et];
        }
        $totN = array_sum(array_column($sub, 'n'));
        $totC = array_sum(array_column($sub, 'correct'));
        $overall = $totN ? $totC / $totN : 0.5;

        // Eigene Antworten (Fragen aus deinem Chat-Import, Zwischentests) der letzten 6 Wochen – Phase 4b
        $own = [];
        if (Aggregator::hasTable('d3_tms_answers')) {
            foreach (Db::all("SELECT book, chapter, COUNT(*) n, SUM(correct) c FROM d3_tms_answers WHERE item_type = 'q' AND created_at >= ? GROUP BY book, chapter",
                [now()->modify('-42 days')->format('Y-m-d H:i:s')]) as $r) $own[$r['book'] . ':' . $r['chapter']] = ['n' => (int)$r['n'], 'c' => (int)$r['c']];
        }
        // Simulationen (letzte 3) für die Strategie-Untertests
        $sims = [];
        if (Aggregator::hasTable('d3_tms_sims')) {
            foreach (array_keys(Tms::SUBTESTS) as $k) {
                $rows = Db::all('SELECT correct, total FROM d3_tms_sims WHERE subtest = ? ORDER BY day DESC, id DESC LIMIT 3', [$k]);
                if ($rows) $sims[$k] = ['n' => count($rows), 'rate' => array_sum(array_map(fn($r) => $r['correct'] / max(1, $r['total']), $rows)) / count($rows)];
            }
        }

        foreach ($sub as $k => &$s) {
            $s['pct'] = $s['n'] ? (int)round($s['correct'] / $s['n'] * 100) : null;
            $s['avg_sec'] = $s['n'] ? (int)round($s['sec'] / $s['n']) : null;
            $s['start_rate'] = $s['n'] ? $s['correct'] / $s['n'] : $overall;
            $s['rate'] = isset($sims[$k]) ? $sims[$k]['rate'] : $s['start_rate'];
            $s['unsure'] = $s['n'] < 3 && !isset($sims[$k]);
            $s['tested'] = $s['n'] > 0;
            arsort($s['errors']);
        }
        unset($s);
        foreach ($book as $b => &$x) {
            $x['pct'] = $x['n'] ? (int)round($x['correct'] / $x['n'] * 100) : null;
            $x['avg_sec'] = $x['n'] ? (int)round($x['sec'] / $x['n']) : null;
            $x['rate'] = $x['n'] ? $x['correct'] / $x['n'] : ($sub['nw']['n'] ? $sub['nw']['correct'] / $sub['nw']['n'] : $overall);
            arsort($x['errors']);
        }
        unset($x);

        $manual = (array)Settings::get('tms_ampel', []);
        $chapters = [];
        $sections = [];
        $units = TmsStoff::all();
        $hardCh = [];
        foreach ($units as $u) if ($u['kind'] === 'abschnitt' && $u['hard']) $hardCh[$u['book'] . ':' . $u['chapter']] = true;
        foreach (TmsStoff::chapters() as $c) {
            $key = $c['key'];
            $n = 0; $cor = 0; $secSum = 0;
            foreach ($c['sections'] as $s) {
                $sk = $c['book'] . ':' . $s['code'];
                if (isset($sec[$sk])) { $n += $sec[$sk]['n']; $cor += $sec[$sk]['correct']; $secSum += $sec[$sk]['sec']; }
            }
            $o = $own[$key] ?? ['n' => 0, 'c' => 0];
            $prior = $book[$c['book']]['rate'];
            $nAll = $n + $o['n'];
            $rate = ($cor + $o['c'] + 2 * $prior) / ($nAll + 2);
            $unsure = $nAll < 3;
            $auto = self::ampelOf($rate, $unsure);
            $amp = $manual[$key] ?? $auto;
            $factor = ['rot' => 1.0, 'gelb' => 0.6, 'gruen' => 0.25][$amp];
            $need = max(1 - $rate, $factor * 0.5) * TmsStoff::WEIGHT[$c['book']] * $c['pages'] / 10 * (!empty($hardCh[$key]) ? 1.3 : 1.0);
            $chapters[$key] = ['key' => $key, 'book' => $c['book'], 'book_name' => TmsStoff::bookName($c['book']), 'chapter' => $c['chapter'], 'title' => $c['title'],
                'pages' => $c['pages'], 'n' => $nAll, 'n_test' => $n, 'n_own' => $o['n'], 'correct' => $cor + $o['c'], 'pct' => $nAll ? (int)round(($cor + $o['c']) / $nAll * 100) : null,
                'rate' => round($rate, 3), 'avg_sec' => $n ? (int)round($secSum / $n) : null, 'unsure' => $unsure, 'ampel' => $amp, 'ampel_auto' => $auto,
                'manual' => isset($manual[$key]), 'need' => round($need, 2), 'hard' => !empty($hardCh[$key])];
            foreach ($c['sections'] as $s) {
                $sk = $c['book'] . ':' . $s['code'];
                $sn = $sec[$sk]['n'] ?? 0;
                $sr = $sn ? ($sec[$sk]['correct'] + 2 * $rate) / ($sn + 2) : $rate;
                $sections[$sk] = ['key' => $sk, 'id' => $s['id'], 'book' => $c['book'], 'code' => $s['code'], 'title' => $s['title'], 'chapter' => $key,
                    'n' => $sn, 'correct' => $sec[$sk]['correct'] ?? 0, 'rate' => round($sr, 3), 'ampel' => $amp];
            }
        }
        // Strategie-Untertests als eigene Einträge in der Lernbedarf-Liste
        $strat = [];
        foreach ($sub as $k => $s) {
            if ($k === 'nw') continue;
            $w = $s['tasks'] / 40;
            $strat[$k] = ['key' => $k, 'name' => $s['name'], 'short' => $s['short'], 'rate' => round($s['rate'], 3), 'unsure' => $s['unsure'],
                'ampel' => self::ampelOf($s['rate'], $s['unsure']), 'need' => round((1 - $s['rate']) * $w * self::STRATEGY_SIZE, 2)];
        }
        $top = [];
        foreach ($chapters as $c) $top[] = ['type' => 'kapitel', 'key' => $c['key'], 'label' => $c['book_name'] . ' Kap. ' . $c['chapter'] . ' ' . $c['title'], 'need' => $c['need'], 'ampel' => $c['ampel'], 'unsure' => $c['unsure'], 'pct' => $c['pct']];
        foreach ($strat as $s) $top[] = ['type' => 'untertest', 'key' => $s['key'], 'label' => $s['name'], 'need' => $s['need'], 'ampel' => $s['ampel'], 'unsure' => $s['unsure'], 'pct' => (int)round($s['rate'] * 100)];
        usort($top, fn($a, $b) => $b['need'] <=> $a['need']);

        return self::$cache = [
            'placement_done' => (bool)$done, 'run_id' => $done ? (int)$done['id'] : null, 'overall_pct' => $totN ? (int)round($totC / $totN * 100) : null,
            'subtests' => $sub, 'books' => $book, 'chapters' => $chapters, 'sections' => $sections, 'strategy' => $strat,
            'top' => array_slice($top, 0, 10), 'tasks' => $tasks, 'unclear' => self::unclear(), 'error_names' => PlacementTest::ERROR_TYPES,
        ];
    }

    /** Lernbedarf eines Kapitels (0, wenn unbekannt) */
    public static function need(string $chapterKey): float
    {
        return (float)(self::compute()['chapters'][$chapterKey]['need'] ?? 0);
    }

    /** Prognose (Punkte von 156) – Schätzung aus aktuellem Stand, kein echter Prozentrang */
    public static function forecast(): array
    {
        $c = self::compute();
        $pts = 0.0; $var = 0.0;
        $nat = 0.0; $natW = 0.0;
        foreach ($c['chapters'] as $ch) { $nat += $ch['rate'] * $ch['pages'] * TmsStoff::WEIGHT[$ch['book']]; $natW += $ch['pages'] * TmsStoff::WEIGHT[$ch['book']]; }
        foreach ($c['subtests'] as $k => $s) {
            $rate = $k === 'nw' && $natW > 0 ? $nat / $natW : $s['rate'];
            $pts += $s['tasks'] * $rate;
            $n = max(3, $s['n']);
            $var += $s['tasks'] ** 2 * max(0.04, $rate * (1 - $rate)) / $n;
        }
        $sd = sqrt($var);
        $p = Tms::profile();
        return ['points' => (int)round($pts), 'low' => (int)max(0, floor($pts - 1.28 * $sd)), 'high' => (int)min(Tms::TOTAL_TASKS, ceil($pts + 1.28 * $sd)),
            'total' => Tms::TOTAL_TASKS, 'target' => $p['target_correct'], 'target_pct' => $p['target_pct'],
            'status' => $pts - 1.28 * $sd >= $p['target_correct'] ? 'gruen' : ($pts >= $p['target_correct'] - 10 ? 'gelb' : 'rot'),
            'note' => 'Schätzung aus Einstufung, Simulationen und deinen Antworten – kein echter Prozentrang.'];
    }
}
