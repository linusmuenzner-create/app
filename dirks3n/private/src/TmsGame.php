<?php
declare(strict_types=1);

/**
 * Phase 8: Motivation – XP, Level, Serie (1 Joker-Tag pro Woche), Abzeichen, Wochenring.
 * Belohnen statt bestrafen: Verpasstes kostet nichts, es wird einfach neu verteilt.
 */
final class TmsGame
{
    public const BADGES = [
        'erste_seite' => ['Erste Seite', 'Die erste Lese-Einheit erledigt'],
        'seiten_100' => ['100 Seiten', '100 Seiten gelesen'],
        'seiten_400' => ['400 Seiten', 'Halbzeit bei den Büchern'],
        'buch_bio' => ['Biologie durch', 'Das ganze Bio-Buch gelesen'],
        'buch_chemie' => ['Chemie durch', 'Das ganze Chemie-Buch gelesen'],
        'buch_physik' => ['Physik durch', 'Das ganze Physik-Buch gelesen'],
        'buch_mathe' => ['Mathe durch', 'Das ganze Mathe-Buch gelesen'],
        'erste_sim' => ['Erste Simulation', 'Eine Simulation unter echter Zeit gemacht'],
        'strategien' => ['Stratege', 'Alle sechs Einleitungen gelernt'],
        'serie_7' => ['7 Tage Serie', 'Eine Woche am Stück gelernt'],
        'serie_30' => ['30 Tage Serie', 'Einen Monat drangeblieben'],
        'karten_100' => ['100 Karten', '100 Karteikarten-Antworten'],
        'karten_1000' => ['1000 Karten', '1000 Karteikarten-Antworten'],
        'zt_80' => ['Zwischentest 80 %', 'Im Zwischentest mindestens 80 %'],
        'boss' => ['Boss besiegt', 'Den Wochen-Boss geschafft (8 von 10)'],
        'level_5' => ['Level 5', 'Level 5 erreicht'],
        'level_10' => ['Level 10', 'Level 10 erreicht'],
        'generalprobe' => ['Generalprobe', 'Eine komplette Generalprobe gemacht'],
    ];

    public static function threshold(int $level): int
    {
        return 50 * $level * ($level - 1);
    }

    public static function levelOf(int $xp): int
    {
        $l = 1;
        while (self::threshold($l + 1) <= $xp) $l++;
        return $l;
    }

    /** XP vergeben – jede Sache (kind+ref) nur einmal */
    public static function award(string $kind, string $ref, int $xp): ?array
    {
        if (!Aggregator::hasTable('d3_tms_xp') || $xp <= 0) return null;
        $n = Db::run('INSERT IGNORE INTO d3_tms_xp (day, kind, ref, xp) VALUES (?,?,?,?)', [today(), mb_substr($kind, 0, 20), mb_substr($ref, 0, 60), $xp])->rowCount();
        return $n ? ['kind' => $kind, 'xp' => $xp] : null;
    }

    public static function totalXp(): int
    {
        return Aggregator::hasTable('d3_tms_xp') ? (int)Db::value('SELECT COALESCE(SUM(xp), 0) FROM d3_tms_xp') : 0;
    }

    /** Aktive Lerntage (Einheit erledigt oder mind. 10 Karten/Fragen beantwortet) */
    private static function activeDays(string $from): array
    {
        $d = [];
        if (Aggregator::hasTable('d3_tms_sessions')) foreach (Db::all("SELECT DISTINCT DATE(COALESCE(done_at, day)) d FROM d3_tms_sessions WHERE status = 'erledigt' AND COALESCE(done_at, day) >= ?", [$from]) as $r) $d[$r['d']] = true;
        if (Aggregator::hasTable('d3_tms_answers')) foreach (Db::all('SELECT DATE(created_at) d FROM d3_tms_answers WHERE created_at >= ? GROUP BY DATE(created_at) HAVING COUNT(*) >= 10', [$from . ' 00:00:00']) as $r) $d[$r['d']] = true;
        return $d;
    }

    /** Serie mit einem Joker-Tag pro Woche (Mo–So) */
    public static function streak(): array
    {
        $from = (new DateTimeImmutable(today()))->modify('-120 days')->format('Y-m-d');
        $act = self::activeDays($from);
        $d = new DateTimeImmutable(today());
        if (!isset($act[today()])) $d = $d->modify('-1 day'); // heute zählt erst, wenn du etwas gemacht hast
        $streak = 0;
        $jokers = [];
        $usedThisWeek = false;
        for ($i = 0; $i < 120; $i++) {
            $day = $d->format('Y-m-d');
            $week = $d->format('o-W');
            if (isset($act[$day])) { $streak++; }
            elseif (!isset($jokers[$week])) { $jokers[$week] = $day; }
            else break;
            $d = $d->modify('-1 day');
        }
        // Joker am Ende der Serie (vor dem ersten aktiven Tag) zählen nicht
        $streakDays = $streak;
        $usedThisWeek = isset($jokers[(new DateTimeImmutable(today()))->format('o-W')]) && $streakDays > 0;
        return ['days' => $streakDays, 'today_done' => isset($act[today()]), 'joker_used_this_week' => $usedThisWeek];
    }

    /** Erreichte Abzeichen (aus Zahlen berechnet) */
    public static function badges(): array
    {
        $have = [];
        $prog = TmsStoff::progress();
        $read = array_sum(array_column($prog, 'read'));
        if ($read >= 1) $have[] = 'erste_seite';
        if ($read >= 100) $have[] = 'seiten_100';
        if ($read >= 400) $have[] = 'seiten_400';
        foreach ($prog as $p) if ($p['pages'] > 0 && $p['read'] >= $p['pages']) $have[] = 'buch_' . $p['book'];
        if (Aggregator::hasTable('d3_tms_sims') && (int)Db::value('SELECT COUNT(*) FROM d3_tms_sims')) $have[] = 'erste_sim';
        if (TmsStoff::available() && (int)Db::value("SELECT COUNT(*) FROM d3_tms_units WHERE kind = 'einleitung' AND done = 0") === 0) $have[] = 'strategien';
        $st = self::streak()['days'];
        $best = max($st, (int)Settings::get('tms_best_streak', 0));
        if ($best > (int)Settings::get('tms_best_streak', 0)) Settings::set('tms_best_streak', $best);
        if ($best >= 7) $have[] = 'serie_7';
        if ($best >= 30) $have[] = 'serie_30';
        $cards = Aggregator::hasTable('d3_tms_answers') ? (int)Db::value("SELECT COUNT(*) FROM d3_tms_answers WHERE item_type = 'c'") : 0;
        if ($cards >= 100) $have[] = 'karten_100';
        if ($cards >= 1000) $have[] = 'karten_1000';
        if (Aggregator::hasTable('d3_tms_quizzes')) {
            foreach (Db::all("SELECT kind, result_json FROM d3_tms_quizzes WHERE status = 'fertig'") as $q) {
                $r = (array)json_decode((string)$q['result_json'], true);
                if ($q['kind'] === 'zwischentest' && ($r['pct'] ?? 0) >= 80) $have[] = 'zt_80';
                if ($q['kind'] === 'boss' && ($r['correct'] ?? 0) >= 8) $have[] = 'boss';
            }
        }
        $lvl = self::levelOf(self::totalXp());
        if ($lvl >= 5) $have[] = 'level_5';
        if ($lvl >= 10) $have[] = 'level_10';
        if (Aggregator::hasTable('d3_tms_sims') && (int)Db::value("SELECT COUNT(DISTINCT subtest) FROM d3_tms_sims WHERE context = 'generalprobe'") >= 5) $have[] = 'generalprobe';
        return array_values(array_unique($have));
    }

    /** Alles für die Anzeige; meldet neue Abzeichen und Level-Aufstieg (für Konfetti) */
    public static function status(): array
    {
        $xp = self::totalXp();
        $lvl = self::levelOf($xp);
        $badges = self::badges();
        $seen = (array)Settings::get('tms_badges_seen', []);
        $new = array_values(array_diff($badges, $seen));
        if ($new) Settings::set('tms_badges_seen', $badges);
        $lastLvl = (int)Settings::get('tms_level_seen', 1);
        $levelUp = $lvl > $lastLvl;
        if ($levelUp) Settings::set('tms_level_seen', $lvl);
        $mon = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
        $wk = TmsPlan::available() ? TmsPlan::week($mon) : ['planned_min' => 0, 'done_min' => 0];
        $todayXp = Aggregator::hasTable('d3_tms_xp') ? (int)Db::value('SELECT COALESCE(SUM(xp),0) FROM d3_tms_xp WHERE day = ?', [today()]) : 0;
        return [
            'xp' => $xp, 'level' => $lvl, 'level_from' => self::threshold($lvl), 'level_to' => self::threshold($lvl + 1), 'today_xp' => $todayXp,
            'streak' => self::streak(), 'badges' => array_map(fn($k) => ['key' => $k, 'name' => self::BADGES[$k][0], 'text' => self::BADGES[$k][1]], $badges),
            'badges_all' => array_map(fn($k, $b) => ['key' => $k, 'name' => $b[0], 'text' => $b[1], 'have' => in_array($k, $badges, true)], array_keys(self::BADGES), self::BADGES),
            'new_badges' => array_map(fn($k) => self::BADGES[$k][0], $new), 'level_up' => $levelUp,
            'week' => ['planned' => (int)$wk['planned_min'], 'done' => (int)$wk['done_min']],
            'days_left' => max(0, (int)(new DateTimeImmutable(today()))->diff(new DateTimeImmutable(Tms::profile()['test_date']))->days),
        ];
    }
}
