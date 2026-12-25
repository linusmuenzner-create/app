<?php
/**
 * dirks3n – Update 14, Etappe 2: Befunde (Auffälligkeiten) aus deinen Daten, regelbasiert und ohne KI.
 *
 * Regeln:
 *  - Jeder Befund nennt Zahlen, Zeitraum und Normalwert und verlinkt auf die Detailansicht.
 *  - Stufen: „hinweis“ und „achtung“. Keine Diagnosen, keine medizinischen Ratschläge.
 *    Hält etwas lange an (7 Tage und mehr), kommt der Satz „ärztlich abklären lassen, wenn du dich krank fühlst“ dazu.
 *  - Solange für eine Datenart weniger als 14 Tage Normalwert da sind, gibt es dazu keinen Befund.
 *  - „Nicht mehr zeigen“ blendet den Befund aus, solange er ohne Unterbrechung weiter besteht. Verschwindet er
 *    einen Tag lang und kommt dann wieder, wird er wieder gezeigt.
 *  - Berechnet nachts (Cron, stündlich für heute und gestern) und gespeichert in d3_insights.
 */
declare(strict_types=1);

final class Insights
{
    public const DOCTOR = 'Wenn das anhält oder du dich krank fühlst, lass es ärztlich abklären.';
    public const SEV_ORDER = ['achtung' => 0, 'hinweis' => 1];

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_insights');
    }

    /** Wie viele Tage in Folge (bis einschließlich $day) erfüllt $test(Wert, Tag) die Bedingung – Tage ohne Wert beenden die Serie */
    private static function run(array $series, string $day, callable $test, int $max = 30): int
    {
        $d = new DateTimeImmutable($day); $n = 0;
        for ($i = 0; $i < $max; $i++) {
            $k = $d->modify("-$i days")->format('Y-m-d');
            if (!isset($series[$k]) || !$test((float)$series[$k], $k)) break;
            $n++;
        }
        return $n;
    }

    private static function fmtDay(string $d): string
    {
        return (new DateTimeImmutable($d))->format('j.n.');
    }

    private static function span(string $day, int $n): string
    {
        $from = (new DateTimeImmutable($day))->modify('-' . ($n - 1) . ' days')->format('Y-m-d');
        return $n <= 1 ? 'am ' . self::fmtDay($day) : self::fmtDay($from) . ' bis ' . self::fmtDay($day);
    }

    /** Alle Befunde für einen Tag berechnen (ohne Speichern) */
    public static function detect(string $day): array
    {
        $d = new DateTimeImmutable($day);
        $from = $d->modify('-60 days')->format('Y-m-d');
        $s = Links::values($from, $day, ['resting_hr', 'hrv', 'sleep_min', 'stress', 'stress_high_min', 'weight', 'sleep_spo2', 'spo2_min', 'skin_temp', 'body_battery', 'bb_start']);
        $out = [];
        // Normalwert je Tag: Median der 28 Tage davor, nur ab 14 Messtagen (wie Body::baselines)
        $baseAt = function (string $k, string $at) use ($s): ?array {
            $a = (new DateTimeImmutable($at))->modify('-28 days')->format('Y-m-d');
            $v = array_filter($s[$k] ?? [], fn($x, $dd) => $dd >= $a && $dd < $at, ARRAY_FILTER_USE_BOTH);
            return count($v) >= Body::BASE_MIN ? ['value' => Body::median($v), 'n' => count($v)] : null;
        };
        $base = fn(string $k) => $baseAt($k, $day);
        $add = function (string $ikey, string $kind, string $metric, string $sev, string $title, string $text, array $data, int $len = 1) use (&$out, $day) {
            if ($len >= 7) $text .= ' ' . self::DOCTOR;
            $out[$ikey] = ['day' => $day, 'ikey' => $ikey, 'kind' => $kind, 'metric' => $metric, 'severity' => $sev, 'title' => $title, 'text' => $text, 'data' => $data, 'link' => "#/koerper/m/$metric"];
        };

        // Ruhepuls erhöht (gegen den Normalwert des jeweiligen Tages)
        if (($b = $base('resting_hr')) && isset($s['resting_hr'][$day])) {
            $n5 = self::run($s['resting_hr'], $day, fn($v, $k) => ($bb = $baseAt('resting_hr', $k)) && $v - $bb['value'] >= 5);
            $n3 = self::run($s['resting_hr'], $day, fn($v, $k) => ($bb = $baseAt('resting_hr', $k)) && $v - $bb['value'] >= 3);
            $v = $s['resting_hr'][$day];
            if ($n5 >= 3) $add('rhr_high', 'erholung', 'resting_hr', 'achtung', 'Ruhepuls seit ' . $n5 . ' Tagen erhöht', 'Ruhepuls ' . self::span($day, $n5) . ' mindestens 5 Schläge über deinem Normalwert (' . round($b['value']) . '), heute ' . round($v) . '. Das kann auf Erschöpfung, Stress oder einen beginnenden Infekt hinweisen.', ['value' => $v, 'baseline' => $b['value'], 'days' => $n5, 'n' => $b['n']], $n5);
            elseif ($n3 >= 2) $add('rhr_high', 'erholung', 'resting_hr', 'hinweis', 'Ruhepuls etwas erhöht', 'Ruhepuls ' . self::span($day, $n3) . ' mindestens 3 Schläge über deinem Normalwert (' . round($b['value']) . '), heute ' . round($v) . '.', ['value' => $v, 'baseline' => $b['value'], 'days' => $n3, 'n' => $b['n']], $n3);
        }
        // HRV niedrig
        if (($b = $base('hrv')) && isset($s['hrv'][$day])) {
            $low = self::run($s['hrv'], $day, fn($v, $k) => ($bb = $baseAt('hrv', $k)) && $v <= 0.85 * $bb['value']);
            $v = $s['hrv'][$day];
            if ($low >= 3) $add('hrv_low', 'erholung', 'hrv', 'achtung', 'HRV seit ' . $low . ' Tagen niedrig', 'HRV ' . self::span($day, $low) . ' mindestens 15 % unter deinem Normalwert (' . round($b['value']) . ' ms), heute ' . round($v) . ' ms.', ['value' => $v, 'baseline' => $b['value'], 'days' => $low, 'n' => $b['n']], $low);
            else {
                $high = self::run($s['hrv'], $day, fn($v, $k) => ($bb = $baseAt('hrv', $k)) && $v >= 1.10 * $bb['value']);
                if ($high >= 5) $add('hrv_high', 'erholung', 'hrv', 'hinweis', 'HRV seit ' . $high . ' Tagen über dem Normalwert', 'HRV ' . self::span($day, $high) . ' mindestens 10 % über deinem Normalwert (' . round($b['value']) . ' ms). Gute Erholungslage.', ['value' => $v, 'baseline' => $b['value'], 'days' => $high, 'n' => $b['n']]);
            }
        }
        // Wenig Schlaf: mindestens 3 der letzten 5 Nächte unter 6 h (nur Nächte mit Daten, Normalwert nötig)
        if ($base('sleep_min')) {
            $short = []; $known = 0;
            for ($i = 0; $i < 5; $i++) { $k = $d->modify("-$i days")->format('Y-m-d'); if (!isset($s['sleep_min'][$k])) continue; $known++; if ($s['sleep_min'][$k] < 360) $short[] = $k; }
            if (count($short) >= 3) $add('sleep_short', 'schlaf', 'sleep_min', count($short) >= 4 ? 'achtung' : 'hinweis', 'Wenig Schlaf in ' . count($short) . ' von ' . $known . ' Nächten', count($short) . ' der letzten ' . $known . ' Nächte (mit Daten) unter 6 Stunden: ' . implode(', ', array_map(fn($k) => self::fmtDay($k) . ' ' . Metrics::format('sleep_min', $s['sleep_min'][$k]), array_reverse($short))) . '.', ['nights' => $short, 'known' => $known]);
        }
        // Schlafschuld
        $debt = Body::sleepDebt($day, ['sleep_min' => $s['sleep_min']]);
        if ($base('sleep_min') && $debt['minutes'] !== null && $debt['nights'] >= 10 && $debt['minutes'] > 300) $add('sleep_debt', 'schlaf', 'sleep_debt_min', $debt['minutes'] > 600 ? 'achtung' : 'hinweis', 'Schlafschuld ' . Body::hm($debt['minutes']), $debt['text'], ['minutes' => $debt['minutes'], 'nights' => $debt['nights']]);

        // Stress hoch
        if (($b = $base('stress_high_min')) && isset($s['stress_high_min'][$day]) && $b['value'] > 0) {
            $n = self::run($s['stress_high_min'], $day, fn($v, $k) => ($bb = $baseAt('stress_high_min', $k)) && $bb['value'] > 0 && $v >= 1.5 * $bb['value']);
            if ($n >= 3) $add('stress_high', 'erholung', 'stress_high_min', 'hinweis', 'Viel hoher Stress seit ' . $n . ' Tagen', 'Zeit mit hohem Stress ' . self::span($day, $n) . ' mindestens anderthalbmal so lang wie sonst (Normalwert ' . Metrics::format('stress_high_min', $b['value']) . ', heute ' . Metrics::format('stress_high_min', $s['stress_high_min'][$day]) . ').', ['value' => $s['stress_high_min'][$day], 'baseline' => $b['value'], 'days' => $n], $n);
        }
        // Belastung
        $lc = Links::loadControl($day);
        if ($lc['acwr'] !== null && $lc['acwr'] > 1.3) $add('acwr', 'belastung', 'acwr', $lc['acwr'] > 1.5 ? 'achtung' : 'hinweis', 'Belastung ' . ($lc['acwr'] > 1.5 ? 'deutlich' : 'etwas') . ' über dem Gewohnten', 'Letzte 7 Tage im Schnitt ' . round((float)$lc['acute']) . ' Punkte Last am Tag, 4-Wochen-Schnitt ' . round((float)$lc['chronic']) . ' (Verhältnis ' . str_replace('.', ',', (string)$lc['acwr']) . '). Mehr als 1,3 erhöht das Verletzungsrisiko.', ['acwr' => $lc['acwr'], 'acute' => $lc['acute'], 'chronic' => $lc['chronic']]);
        if ($lc['hard_warn']) $add('hard_streak', 'belastung', 'training_load', 'hinweis', 'Zu viele harte Tage in Folge', $lc['hard_streak'] . ' harte Trainingstage hintereinander (' . self::span($day, $lc['hard_streak']) . '). Ein leichter Tag oder ein Ruhetag hilft der Erholung.', ['days' => $lc['hard_streak']]);

        // Gewicht: mehr als 2 kg in 14 Tagen (nur bei mindestens 4 Messungen)
        $w = array_filter($s['weight'], fn($x, $k) => $k >= $d->modify('-14 days')->format('Y-m-d'), ARRAY_FILTER_USE_BOTH);
        if (count($w) >= 4) {
            $first = reset($w); $last = end($w); $diff = $last - $first;
            if (abs($diff) >= 2) $add('weight_change', 'koerper', 'weight', 'hinweis', 'Gewicht ' . ($diff > 0 ? '+' : '−') . str_replace('.', ',', (string)round(abs($diff), 1)) . ' kg in 14 Tagen', 'Von ' . str_replace('.', ',', (string)round($first, 1)) . ' kg (' . self::fmtDay((string)array_key_first($w)) . ') auf ' . str_replace('.', ',', (string)round($last, 1)) . ' kg (' . self::fmtDay((string)array_key_last($w)) . '), ' . count($w) . ' Messungen.', ['first' => $first, 'last' => $last, 'n' => count($w)]);
        }
        // Sauerstoff in der Nacht: Tiefstwert unter 90 % in mindestens 2 der letzten 7 Nächte
        $spo = $s['spo2_min'];
        $lowN = array_filter($spo, fn($x, $k) => $k > $d->modify('-7 days')->format('Y-m-d') && $x < 90, ARRAY_FILTER_USE_BOTH);
        if (count($lowN) >= 2 && $base('spo2_min')) $add('spo2_low', 'herz', 'spo2_min', 'hinweis', 'Sauerstoff nachts zeitweise unter 90 %', 'In ' . count($lowN) . ' der letzten 7 Nächte lag der Tiefstwert unter 90 % (' . implode(', ', array_map(fn($k, $x) => self::fmtDay($k) . ' ' . round($x) . ' %', array_keys($lowN), $lowN)) . '). Einzelne Tiefstwerte sind bei Uhren oft Messfehler (Armhaltung).', ['nights' => array_keys($lowN)], count($lowN) >= 4 ? 7 : 1);
        // Hauttemperatur: Abweichung ≥ 1,0 °C an 2 Tagen in Folge
        if ($base('skin_temp') && isset($s['skin_temp'][$day])) {
            $n = self::run($s['skin_temp'], $day, fn($v) => abs($v) >= 1.0);
            if ($n >= 2) $add('skin_temp', 'erholung', 'skin_temp', 'hinweis', 'Hauttemperatur ' . $n . ' Tage abweichend', 'Hauttemperatur ' . self::span($day, $n) . ' mindestens 1 °C von deinem Normalwert entfernt (heute ' . str_replace('.', ',', (string)round($s['skin_temp'][$day], 1)) . ' °C).', ['value' => $s['skin_temp'][$day], 'days' => $n], $n);
        }
        uasort($out, fn($a, $b) => self::SEV_ORDER[$a['severity']] <=> self::SEV_ORDER[$b['severity']]);
        return array_values($out);
    }

    /** Berechnen und speichern. Ausgeblendete bleiben ausgeblendet, solange der Befund ohne Unterbrechung besteht. */
    public static function compute(string $day): int
    {
        if (!self::available()) return 0;
        $found = self::detect($day);
        $prev = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $dismissedPrev = array_flip(array_column(Db::all('SELECT ikey FROM d3_insights WHERE day = ? AND dismissed = 1', [$prev]), 'ikey'));
        $keep = [];
        foreach ($found as $f) {
            $keep[] = $f['ikey'];
            Db::run('INSERT INTO d3_insights (day, ikey, kind, metric, severity, title, text, data_json, link, dismissed, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE kind = VALUES(kind), metric = VALUES(metric), severity = VALUES(severity), title = VALUES(title), text = VALUES(text), data_json = VALUES(data_json), link = VALUES(link), dismissed = GREATEST(dismissed, VALUES(dismissed))',
                [$day, $f['ikey'], $f['kind'], $f['metric'], $f['severity'], mb_substr($f['title'], 0, 160), mb_substr($f['text'], 0, 600), json_encode($f['data'], JSON_UNESCAPED_UNICODE), $f['link'], isset($dismissedPrev[$f['ikey']]) ? 1 : 0]);
        }
        // nicht mehr zutreffende Befunde dieses Tages entfernen
        if ($keep) Db::run('DELETE FROM d3_insights WHERE day = ? AND ikey NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')', array_merge([$day], $keep));
        else Db::run('DELETE FROM d3_insights WHERE day = ?', [$day]);
        return count($found);
    }

    /** Sichtbare Befunde eines Tages (ohne ausgeblendete), wichtigste zuerst */
    public static function forDay(string $day, bool $withDismissed = false): array
    {
        if (!self::available()) return [];
        $rows = Db::all('SELECT id, day, ikey, kind, metric, severity, title, text, data_json, link, dismissed FROM d3_insights WHERE day = ?' . ($withDismissed ? '' : ' AND dismissed = 0'), [$day]);
        usort($rows, fn($a, $b) => (self::SEV_ORDER[$a['severity']] ?? 9) <=> (self::SEV_ORDER[$b['severity']] ?? 9) ?: strcmp($a['ikey'], $b['ikey']));
        return array_map(fn($r) => ['id' => (int)$r['id'], 'day' => $r['day'], 'ikey' => $r['ikey'], 'kind' => $r['kind'], 'metric' => $r['metric'], 'severity' => $r['severity'], 'title' => $r['title'], 'text' => $r['text'],
            'data' => json_decode((string)$r['data_json'], true), 'link' => $r['link'], 'dismissed' => (bool)$r['dismissed']], $rows);
    }

    public static function dismiss(int $id): void
    {
        Db::run('UPDATE d3_insights SET dismissed = 1 WHERE id = ?', [$id]);
    }

    /** Warum gibt es (noch) keine Befunde? – ehrlich statt leer */
    public static function readiness(string $day): array
    {
        $from = (new DateTimeImmutable($day))->modify('-28 days')->format('Y-m-d');
        $prev = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $s = Aggregator::series($from, $prev, ['resting_hr', 'hrv', 'sleep_min']);
        $n = max(array_map('count', $s));
        return ['ready' => $n >= Body::BASE_MIN, 'days' => $n, 'text' => $n >= Body::BASE_MIN ? 'Keine Auffälligkeiten.' : 'Befunde gibt es ab ' . Body::BASE_MIN . ' Tagen mit Daten (Normalwert). Bisher: ' . $n . '.'];
    }
}
