<?php
declare(strict_types=1);

/**
 * Update 16: Startseite „Heute“ in fünf festen Blöcken plus Kopf.
 *  1 Bereitschaft / Body Battery   2 Körperdaten (6 Kacheln)   3 Training heute (mit automatischer Erkennung)
 *  4 Kalender heute (Zeitleiste)   5 Habits
 * Dazu: Wochenleiste (Mo bis So), Sync-Punkt, Hinweisstreifen (nur bei Bedarf).
 * Nichts wird erfunden: fehlt ein Wert, steht null im Ergebnis und die Oberfläche zeigt „keine Daten“.
 */
final class Home
{
    /** Kacheln Block 2 in dieser Reihenfolge */
    public const TILES = [
        ['key' => 'sleep_min', 'name' => 'Schlaf', 'link' => '#/koerper/schlaf', 'extra' => 'sleep_score'],
        ['key' => 'hrv', 'name' => 'HRV', 'link' => '#/koerper/erholung'],
        ['key' => 'resting_hr', 'name' => 'Ruhepuls', 'link' => '#/koerper/erholung'],
        ['key' => 'training_load', 'name' => 'Belastung', 'link' => '#/training/last'],
        ['key' => 'stress', 'name' => 'Stress', 'link' => '#/koerper/erholung'],
        ['key' => 'steps', 'name' => 'Schritte', 'link' => '#/koerper/m/steps'],
    ];

    public static function get(string $day): array
    {
        $isToday = $day === today();
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $workouts = Analysis::trainings($day, $next);
        $events = array_map(fn($e) => ['id' => $e['id'], 'title' => $e['title'], 'location' => $e['location'], 'all_day' => (bool)$e['all_day'], 'category' => $e['category'],
            'start' => substr($e['start_at'], 11, 5), 'end' => substr($e['end_at'], 11, 5)], Calendar::eventsForDay($day));
        $study = class_exists('TmsPlan') ? TmsPlan::day($day) : [];
        $agenda = Explore::agenda($events, $study, $workouts);
        $sync = self::sync();
        return [
            'day' => $day,
            'is_today' => $isToday,
            'now' => now()->format('H:i'),
            'week' => self::week($day),
            'sync' => $sync,
            'readiness' => self::readiness($day),
            'tiles' => self::tiles($day),
            'training' => TrainToday::forDay($day),
            'agenda' => $agenda,
            'habits' => Habits::today($day),
            'alerts' => $isToday ? self::alerts($sync, $study) : [],
            'unread' => Notify::unread(),
        ];
    }

    /** Wochenleiste: erledigt = mindestens ein gezähltes Training (ab 15 min, kein Spaziergang) */
    public static function week(string $day): array
    {
        $mon = (new DateTimeImmutable($day))->modify('monday this week');
        $sun = $mon->modify('+7 days')->format('Y-m-d');
        $by = [];
        foreach (Analysis::trainings($mon->format('Y-m-d'), $sun) as $t) {
            if ((float)$t['duration_min'] >= 15 && ($t['category'] ?? '') !== 'walk') $by[$t['day']] = ($by[$t['day']] ?? 0) + 1;
        }
        $out = [];
        $wd = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        for ($i = 0; $i < 7; $i++) {
            $d = $mon->modify("+$i days")->format('Y-m-d');
            $state = $d === today() ? 'today' : ($d > today() ? 'future' : (!empty($by[$d]) ? 'done' : 'past'));
            $out[] = ['day' => $d, 'wd' => $wd[$i], 'dnum' => (int)substr($d, 8, 2), 'state' => $state, 'done' => !empty($by[$d]), 'trainings' => $by[$d] ?? 0];
        }
        return $out;
    }

    /** Sync-Punkt: grün bis 2 h, gelb bis 12 h, sonst rot (wie Update 14) */
    public static function sync(): array
    {
        $garminRaw = Aggregator::hasTable('d3_garmin_raw') ? Db::value('SELECT MAX(fetched_at) FROM d3_garmin_raw') : null;
        $other = Db::value("SELECT MAX(received_at) FROM d3_sync_log WHERE kind IN ('google','google_fast','health','lyfta')");
        $last = max((string)$garminRaw, (string)$other) ?: null;
        $band = GarminSync::configured() ? GarminSync::bandSync() : null;
        if ($band && !empty($band['ts'])) $last = max((string)$other, (string)$band['ts']) ?: null;
        return Explore::syncState($last) + ['garmin' => GarminSync::configured()];
    }

    /** Block 1: Gesamtbereitschaft + Body Battery + drei kurze Gründe */
    public static function readiness(string $day): array
    {
        $r = Readiness::forDay($day);
        $card = $r['card'] ?? [];
        $f = $r['facts'] ?? [];
        $reasons = [];
        $hrv = $f['hrv'] ?? null;
        if ($hrv && isset($hrv['change_pct']) && $hrv['today'] !== null) {
            $p = (int)round((float)$hrv['change_pct']);
            $reasons[] = ['t' => $p === 0 ? 'HRV wie dein Schnitt (' . (int)round((float)$hrv['today']) . ' ms)' : 'HRV ' . abs($p) . ' Prozent ' . ($p > 0 ? 'über' : 'unter') . ' deinem Schnitt', 'tone' => $p >= 0 ? 'pos' : 'neg'];
        }
        $rhr = $f['resting_hr'] ?? null;
        if ($rhr && isset($rhr['diff_bpm']) && $rhr['today'] !== null) {
            $d = (int)round((float)$rhr['diff_bpm']);
            $reasons[] = ['t' => $d === 0 ? 'Ruhepuls wie dein Schnitt (' . (int)round((float)$rhr['today']) . ')' : 'Ruhepuls ' . abs($d) . ' ' . (abs($d) === 1 ? 'Schlag' : 'Schläge') . ' ' . ($d > 0 ? 'über' : 'unter') . ' deinem Schnitt', 'tone' => $d <= 0 ? 'pos' : 'neg'];
        }
        foreach ((array)($card['metrics'] ?? []) as $m) {
            if (($m['key'] ?? '') === 'sleep') {
                $reasons[] = $m['value'] === null ? ['t' => 'Schlaf letzte Nacht: keine Daten', 'tone' => ''] : ['t' => 'Schlaf ' . $m['value_text'] . ', ' . $m['cmp'], 'tone' => ($m['level'] ?? '') === 'good' ? 'pos' : (($m['level'] ?? '') === 'bad' ? 'neg' : '')];
            }
        }
        $load = $f['load'] ?? null;
        if (count($reasons) < 3 && $load && isset($load['acwr'])) {
            $a = (float)$load['acwr'];
            $reasons[] = ['t' => 'Belastung 7 zu 28 Tage ' . str_replace('.', ',', (string)round($a, 2)) . ($a > 1.3 ? ', erhöht' : ($a < 0.8 ? ', eher wenig' : ', im üblichen Bereich')), 'tone' => $a > 1.3 ? 'neg' : 'pos'];
        }
        // Body Battery: jetzt (letzter Tageswert) und Morgenwert
        $now = Aggregator::hasTable('d3_intraday') ? Db::one("SELECT value, ts FROM d3_intraday WHERE metric = 'body_battery' AND ts >= ? AND ts < ? ORDER BY ts DESC LIMIT 1",
            ["$day 00:00:00", (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d 00:00:00')]) : null;
        $vals = Links::values($day, $day, ['bb_start', 'bb_max', 'body_battery']);
        $morning = $vals['bb_start'][$day] ?? ($vals['bb_max'][$day] ?? null);
        return [
            'score' => $card['score'] ?? null,
            'status' => $card['status']['text'] ?? ($r['label'] ?? 'Unvollständig'),
            'level' => $card['status']['cls'] ?? 'none',
            'incomplete' => !empty($card['incomplete']) || ($card['score'] ?? null) === null,
            'missing' => $card['missing'] ?? [],
            'summary' => $card['summary'] ?? null,
            'reasons' => array_slice($reasons, 0, 3),
            'bb' => ['now' => $now ? (int)round((float)$now['value']) : null, 'now_at' => $now ? substr($now['ts'], 11, 5) : null,
                'morning' => $morning !== null ? (int)round((float)$morning) : null, 'avg' => isset($vals['body_battery'][$day]) ? (int)round((float)$vals['body_battery'][$day]) : null],
        ];
    }

    /** Block 2: sechs Kacheln mit 7 Tagesbalken und Vergleich zum eigenen Schnitt (Baseline 28 Tage) */
    public static function tiles(string $day): array
    {
        $keys = array_merge(array_column(self::TILES, 'key'), ['sleep_score']);
        $from = (new DateTimeImmutable($day))->modify('-35 days')->format('Y-m-d');
        $vals = Links::values($from, $day, $keys);
        $out = [];
        foreach (self::TILES as $t) {
            $k = $t['key'];
            $s = $vals[$k] ?? [];
            $v = $s[$day] ?? null;
            $b = Explore::baseline($s, $day);
            $bars = [];
            for ($i = 6; $i >= 0; $i--) { $d = (new DateTimeImmutable($day))->modify("-$i days")->format('Y-m-d'); $bars[] = isset($s[$d]) ? (float)$s[$d] : null; }
            $cmp = null;
            if ($v !== null && $b && $b['value'] > 0) {
                $pct = (int)round(((float)$v - $b['value']) / $b['value'] * 100);
                $cmp = abs($pct) < 3 ? 'wie dein Schnitt' : abs($pct) . ' % ' . ($pct > 0 ? 'über' : 'unter') . ' deinem Schnitt';
            } elseif ($v !== null) {
                $cmp = 'Schnitt: noch zu wenig Tage';
            }
            $extra = null;
            if (!empty($t['extra'])) { $ev = $vals[$t['extra']][$day] ?? null; $extra = $ev !== null ? 'Score ' . (int)round((float)$ev) : null; }
            $out[] = ['key' => $k, 'name' => $t['name'], 'link' => $t['link'], 'value' => $v, 'text' => $v !== null ? Metrics::format($k, (float)$v) : null,
                'extra' => $extra, 'cmp' => $cmp, 'bars' => $bars, 'baseline' => $b ? $b['value'] : null];
        }
        return $out;
    }

    /** Hinweisstreifen – nur, wenn wirklich etwas dringend ist */
    public static function alerts(array $sync, array $study): array
    {
        $a = [];
        $exp = Settings::get('garmin_key_expires');
        if ($exp && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$exp)) {
            $days = (int)floor((strtotime((string)$exp) - strtotime(today())) / 86400);
            if ($days <= 14) $a[] = ['id' => 'garmin-key-' . $exp, 'text' => $days < 0 ? 'Garmin-Schlüssel ist abgelaufen. Neuen Schlüssel eintragen.' : "Garmin-Schlüssel läuft in $days " . ($days === 1 ? 'Tag' : 'Tagen') . ' ab.', 'link' => '#/einstellungen/garmin'];
        }
        if (!empty($sync['garmin']) && $sync['min'] !== null && $sync['min'] > 180) {
            $h = (int)floor($sync['min'] / 60);
            $a[] = ['id' => 'sync-' . today(), 'text' => "Keine neuen Daten seit $h Stunden. Band in der Garmin-Connect-App synchronisieren.", 'link' => '#/einstellungen/garmin/vollstaendigkeit'];
        }
        foreach ($study as $s) {
            $k = mb_strtolower((string)($s['kind'] ?? '') . ' ' . (string)($s['kind_name'] ?? ''));
            if (str_contains($k, 'test') && !in_array($s['status'] ?? '', ['erledigt', 'verpasst'], true)) {
                $a[] = ['id' => 'test-' . ($s['id'] ?? today()), 'text' => 'Lern-Test heute fällig: ' . ($s['title'] ?: ($s['kind_name'] ?? 'Test')), 'link' => '#/lernen'];
                break;
            }
        }
        if (Aggregator::hasTable('d3_notifications')) {
            $n = (int)Db::value("SELECT COUNT(*) FROM d3_notifications WHERE read_at IS NULL AND kind = 'coach'");
            if ($n > 0) $a[] = ['id' => 'coach-' . $n . '-' . today(), 'text' => $n === 1 ? 'Ein ungelesener Coach-Hinweis.' : "$n ungelesene Coach-Hinweise.", 'link' => '#/mitteilungen'];
        }
        return $a;
    }
}
