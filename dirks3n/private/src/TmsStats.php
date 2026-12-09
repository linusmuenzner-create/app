<?php
declare(strict_types=1);

/** Phase 7b: Statistik im Lernen-Tab (Zahlen für Chart.js) – reines PHP */
final class TmsStats
{
    public static function all(): array
    {
        $prof = Tms::profile();
        $score = TmsScore::compute();
        $start = $prof['plan_start'];
        $today = today();

        // Übersicht
        $mon = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
        $week = TmsPlan::week($mon);
        $planned = (int)Db::value("SELECT COALESCE(SUM(minutes),0) FROM d3_tms_sessions WHERE day >= ? AND day <= ? AND kind <> 'pause'", [$start, $today]);
        $done = (int)Db::value("SELECT COALESCE(SUM(COALESCE(used_min, minutes)),0) FROM d3_tms_sessions WHERE status = 'erledigt' AND kind <> 'pause'");

        // Leistungsverlauf
        $hist = [];
        foreach (Db::all("SELECT kind, DATE(finished_at) d, result_json FROM d3_tms_quizzes WHERE status = 'fertig' AND kind IN ('zwischentest','boss') ORDER BY finished_at") as $q) {
            $r = (array)json_decode((string)$q['result_json'], true);
            $hist[] = ['day' => $q['d'], 'type' => $q['kind'], 'pct' => (int)($r['pct'] ?? 0)];
        }
        foreach (Db::all('SELECT day, subtest, correct, total FROM d3_tms_sims ORDER BY day, id') as $s) {
            $hist[] = ['day' => $s['day'], 'type' => 'sim_' . $s['subtest'], 'pct' => (int)round($s['correct'] / max(1, $s['total']) * 100)];
        }

        // Radar: Start (Einstufung) gegen jetzt
        $radar = [];
        $natNow = 0.0; $natW = 0.0;
        foreach ($score['chapters'] as $c) { $natNow += $c['rate'] * $c['pages'] * TmsStoff::WEIGHT[$c['book']]; $natW += $c['pages'] * TmsStoff::WEIGHT[$c['book']]; }
        foreach ($score['subtests'] as $k => $s) {
            $radar[] = ['key' => $k, 'short' => $s['short'], 'start' => $s['tested'] ? (int)round($s['start_rate'] * 100) : null,
                'now' => (int)round(($k === 'nw' && $natW ? $natNow / $natW : $s['rate']) * 100)];
        }

        // Simulationen
        $sims = [];
        foreach (['mng', 'qfp', 'fl', 'tv', 'dt', 'aps'] as $k) {
            $rows = Db::all('SELECT correct, total, day FROM d3_tms_sims WHERE subtest = ? ORDER BY day, id', [$k]);
            if (!$rows) { $sims[] = ['key' => $k, 'short' => Tms::SUBTESTS[$k][1], 'n' => 0]; continue; }
            $p = array_map(fn($r) => $r['correct'] / max(1, $r['total']) * 100, $rows);
            $last3 = array_slice($p, -3);
            $prev3 = array_slice($p, -6, 3);
            $sims[] = ['key' => $k, 'short' => Tms::SUBTESTS[$k][1], 'n' => count($p), 'best' => (int)round(max($p)), 'avg3' => (int)round(array_sum($last3) / count($last3)),
                'trend' => $prev3 ? (int)round(array_sum($last3) / count($last3) - array_sum($prev3) / count($prev3)) : null, 'last' => end($rows)['day']];
        }

        // Karteikarten
        $cardStats = TmsCards::counts();
        $since = now()->modify('-30 days')->format('Y-m-d H:i:s');
        $ret = Db::one("SELECT COUNT(*) n, SUM(correct) c FROM d3_tms_answers WHERE item_type = 'c' AND created_at >= ?", [$since]);
        $cardStats['retention'] = (int)$ret['n'] ? (int)round($ret['c'] / $ret['n'] * 100) : null;
        $cardStats['reviews_30'] = (int)$ret['n'];
        $perDay = [];
        foreach (Db::all("SELECT DATE(created_at) d, COUNT(*) n FROM d3_tms_answers WHERE created_at >= ? GROUP BY DATE(created_at)", [now()->modify('-13 days')->format('Y-m-d') . ' 00:00:00']) as $r) $perDay[$r['d']] = (int)$r['n'];
        $cardStats['per_day'] = [];
        for ($i = 13; $i >= 0; $i--) { $d = now()->modify("-$i days")->format('Y-m-d'); $cardStats['per_day'][] = ['day' => $d, 'n' => $perDay[$d] ?? 0]; }

        // Lernzeit nach Uhrzeit und Wochentag
        $byHour = array_fill(0, 24, 0);
        $byWd = array_fill(1, 7, 0);
        foreach (Db::all("SELECT day, start_time, started_at, COALESCE(used_min, minutes) m FROM d3_tms_sessions WHERE status = 'erledigt' AND kind <> 'pause'") as $r) {
            $t = $r['started_at'] ? substr((string)$r['started_at'], 11, 2) : substr((string)$r['start_time'], 0, 2);
            $byHour[(int)$t] += (int)$r['m'];
            $byWd[(int)(new DateTimeImmutable($r['day']))->format('N')] += (int)$r['m'];
        }
        // Simulationen: Ergebnis nach Tageszeit (wann bist du am besten?)
        $simHour = [];
        foreach (Db::all('SELECT s.correct, s.total, t.started_at, t.start_time FROM d3_tms_sims s LEFT JOIN d3_tms_sessions t ON t.id = s.session_id') as $r) {
            $h = $r['started_at'] ? (int)substr((string)$r['started_at'], 11, 2) : ($r['start_time'] ? (int)substr((string)$r['start_time'], 0, 2) : 12);
            $b = $h < 12 ? 'vormittags' : ($h < 17 ? 'nachmittags' : 'abends');
            $simHour[$b] ??= ['n' => 0, 'sum' => 0];
            $simHour[$b]['n']++; $simHour[$b]['sum'] += $r['correct'] / max(1, $r['total']) * 100;
        }

        // Fehleranalyse
        $wrongCh = [];
        foreach (Db::all("SELECT book, chapter, COUNT(*) n, SUM(1 - correct) w FROM d3_tms_answers WHERE item_type = 'q' AND created_at >= ? GROUP BY book, chapter HAVING w > 0 ORDER BY w DESC LIMIT 8", [$since]) as $r) {
            $k = $r['book'] . ':' . $r['chapter'];
            $wrongCh[] = ['key' => $k, 'book' => $r['book'], 'chapter' => $r['chapter'], 'label' => TmsStoff::bookName($r['book']) . ' Kap. ' . $r['chapter'] . ' ' . ($score['chapters'][$k]['title'] ?? ''), 'wrong' => (int)$r['w'], 'n' => (int)$r['n']];
        }
        $causes = [];
        foreach (Tms::mistakes() as $m) $causes[$m['cause_name']] = ($causes[$m['cause_name']] ?? 0) + 1;
        $simWrong = [];
        foreach (Db::all('SELECT subtest, wrong_json FROM d3_tms_sims WHERE day >= ?', [now()->modify('-30 days')->format('Y-m-d')]) as $r) $simWrong[$r['subtest']] = ($simWrong[$r['subtest']] ?? 0) + count((array)json_decode((string)$r['wrong_json'], true));

        return [
            'overview' => ['days_left' => max(0, (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($prof['test_date']))->days), 'test_date' => $prof['test_date'],
                'week_planned' => $week['planned_min'], 'week_done' => $week['done_min'], 'planned_min' => $planned, 'done_min' => $done, 'pages' => TmsStoff::progress()],
            'history' => $hist, 'radar' => $radar, 'heatmap' => array_values($score['chapters']), 'sims' => $sims, 'cards' => $cardStats,
            'forecast' => TmsScore::forecast(), 'time' => ['by_hour' => $byHour, 'by_weekday' => array_values($byWd),
                'sim_by_daytime' => array_map(fn($v) => (int)round($v['sum'] / $v['n']), $simHour)],
            'errors' => ['chapters' => $wrongCh, 'causes' => $causes, 'sim_wrong' => $simWrong], 'on_track' => TmsPlan::onTrack(),
        ];
    }
}
