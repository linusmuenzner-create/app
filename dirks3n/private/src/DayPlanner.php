<?php
declare(strict_types=1);

/**
 * Realistisch freie Zeit eines Tages – ohne Fragebogen, „schlau geschätzt“:
 *  - Wach-Zeit aus deinem Schlaf der letzten 14 Nächte (sonst 7:00–22:45, Wochenende später)
 *  - minus Termine inkl. Wegzeit (Fußball 35 min vor/30 min nach, Termin mit Ort 25 min, ohne Ort 10 min)
 *  - minus Mahlzeiten, Körperpflege, 10 min Puffer zwischen Blöcken
 *  - mindestens 20 % der freien Zeit bleiben unverplant
 * Benutzt für die Uhrzeit von Trainings, den Lernplan und als Kontext für Coach und Tagesplan.
 */
final class DayPlanner
{
    public const RESERVE = 0.2;
    private const GAP = 10;
    private static array $cache = [];

    /** Typische Schlafenszeit/Aufstehzeit (Minuten ab 0 Uhr) */
    public static function sleepWindow(string $day): array
    {
        $weekend = (int)(new DateTimeImmutable($day))->format('N') >= 6;
        $bed = 22 * 60 + 45;
        $wake = $weekend ? 8 * 60 + 30 : 7 * 60;
        $from = (new DateTimeImmutable($day))->modify('-14 days')->format('Y-m-d');
        $bt = array_map('floatval', array_column(Db::all("SELECT value FROM d3_daily_metrics WHERE metric = 'sleep_bedtime' AND day >= ? AND day < ?", [$from, $day]), 'value'));
        $ib = array_map('floatval', array_column(Db::all("SELECT value FROM d3_daily_metrics WHERE metric = 'sleep_inbed_min' AND day >= ? AND day < ?", [$from, $day]), 'value'));
        if (count($bt) >= 4 && count($ib) >= 4) {
            sort($bt);
            sort($ib);
            $medBed = $bt[intdiv(count($bt), 2)] * 60;          // z. B. 23.5 h → 1410 min
            $medIn = $ib[intdiv(count($ib), 2)];
            $bed = (int)max(21 * 60, min(25 * 60, $medBed));    // 21:00 … 01:00
            $wake = (int)max(5 * 60 + 30, min(11 * 60, ($medBed + $medIn) - 24 * 60 + ($weekend ? 45 : 0)));
        }
        return ['wake' => $wake, 'bed' => min($bed, 24 * 60 - 1)];
    }

    /**
     * Belegte Zeiten des Tages (Minuten ab 0 Uhr) mit Grund.
     * $excludeUids: eigene Kalendereinträge, die gerade neu platziert werden (z. B. 'plan-2026-12-08-0').
     */
    public static function busy(string $day, array $excludeUids = [], bool $withStudy = true, bool $withPlans = true, ?string $over = null): array
    {
        $sw = self::sleepWindow($day);
        $busy = [];
        // Körperpflege morgens/abends, Mahlzeiten
        $busy[] = [$sw['wake'], $sw['wake'] + 25, 'Aufstehen'];
        $busy[] = [$sw['bed'] - 20, $sw['bed'], 'Abendroutine'];
        $breakfast = max($sw['wake'] + 25, 7 * 60);
        $busy[] = [$breakfast, $breakfast + 20, 'Frühstück'];
        $busy[] = [12 * 60 + 30, 13 * 60 + 10, 'Mittagessen'];
        $busy[] = [18 * 60 + 45, 19 * 60 + 20, 'Abendessen'];
        foreach (Calendar::eventsForDay($day) as $e) {
            if ((int)$e['all_day'] === 1 || in_array($e['uid'], $excludeUids, true)) continue;
            if (!$withStudy && $e['origin'] === 'study') continue;
            if (!$withPlans && in_array($e['origin'], ['plan', 'duty'], true)) continue;
            // $over: Block dieser Gruppe darf niedrigere, automatisch geplante Blöcke verdrängen (die weichen danach aus)
            if ($over !== null && Priority::isMovable($e) && Priority::outranks($over, Priority::groupOf($e))) continue;
            [$before, $after] = self::travel($e);
            $s = self::minutesOf($e['start_at'], $day);
            $en = self::minutesOf($e['end_at'], $day);
            $busy[] = [$s - $before, $en + $after, $e['title']];
        }
        // Mahlzeiten, die mit einem Termin kollidieren, verschieben sich gedanklich – nicht doppelt blockieren
        usort($busy, fn($a, $b) => $a[0] <=> $b[0]);
        return $busy;
    }

    /** Wegzeit vor/nach einem Termin (Minuten) */
    public static function travel(array $e): array
    {
        $cat = $e['category'] ?? 'termin';
        $t = (int)($e['travel_min'] ?? 0);
        if ($t > 0) return [$t, max(self::GAP, $t)]; // selbst eingetragene Wegzeit (hin + zurück)
        if (in_array($cat, ['football_match', 'football_training'], true)) return [35, 30]; // Anfahrt + Umziehen, Rückweg + Duschen
        if (in_array($e['origin'] ?? '', ['study', 'plan'], true)) return [0, self::GAP];  // zu Hause
        if (trim((string)($e['location'] ?? '')) !== '') return [25, 25];
        return [10, 10];
    }

    /** Freie Fenster (wach, ohne Termine/Wege/Essen), ab jetzt wenn heute */
    public static function free(string $day, array $excludeUids = [], int $minLen = 20, bool $withStudy = true, bool $withPlans = true, ?string $over = null): array
    {
        $key = $day . '|' . implode(',', $excludeUids) . "|$minLen|" . (int)$withStudy . (int)$withPlans . '|' . $over;
        if (isset(self::$cache[$key])) return self::$cache[$key];
        $sw = self::sleepWindow($day);
        $start = $sw['wake'];
        if ($day === today()) $start = max($start, (int)now()->format('G') * 60 + (int)now()->format('i') + 15);
        $end = $sw['bed'] - 20;
        $cursor = $start;
        $out = [];
        foreach (self::busy($day, $excludeUids, $withStudy, $withPlans, $over) as [$s, $e]) {
            if ($e <= $cursor) continue;
            if ($s - self::GAP - $cursor >= $minLen) $out[] = [$cursor, $s - self::GAP];
            $cursor = max($cursor, $e + self::GAP);
        }
        if ($end - $cursor >= $minLen) $out[] = [$cursor, $end];
        return self::$cache[$key] = $out;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /** Wie viel darf an diesem Tag insgesamt verplant werden (80 % der freien Zeit) */
    public static function plannableMinutes(string $day): int
    {
        $sum = 0;
        foreach (self::free($day, [], 20, false, false) as [$s, $e]) $sum += $e - $s;
        return (int)floor($sum * (1 - self::RESERVE));
    }

    /**
     * Uhrzeit für eine Einheit finden. $prefer: 'HH:MM' (Wunsch), 'morgens' | 'mittags' | 'nachmittags' | 'abends' | ''.
     * Training nicht direkt vor einem Fußballspiel/-training (mind. 3 h Abstand) und nicht direkt vor einem Lerntest.
     */
    public static function place(string $day, int $minutes, string $prefer = '', array $excludeUids = [], ?string $group = null): ?string
    {
        // Prioritäten: Hat Lernen Vorrang vor Training, sind Lernblöcke belegt; sonst darf Training sie überdecken (der Lernplan weicht dann aus)
        // Erst eine wirklich freie Lücke suchen; gibt es keine, darf ein wichtigerer Block niedrigere, automatisch geplante verdrängen
        $wins = self::fits(self::free($day, $excludeUids, 20, true), $minutes) ? self::free($day, $excludeUids, 20, true)
            : ($group !== null ? self::free($day, $excludeUids, 20, true, true, $group) : []);
        if (!$wins) return null;
        $avoid = [];
        foreach (Calendar::eventsForDay($day) as $e) {
            if ((int)$e['all_day'] === 1 || in_array($e['uid'], $excludeUids, true)) continue;
            if (in_array($e['category'], ['football_match', 'football_training'], true)) {
                $s = self::minutesOf($e['start_at'], $day);
                $avoid[] = [$s - 180, $s];
            }
        }
        $want = null;
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($prefer), $m)) $want = (int)$m[1] * 60 + (int)$m[2];
        $target = $want ?? ['morgens' => 8 * 60, 'mittags' => 12 * 60, 'nachmittags' => 16 * 60, 'abends' => 18 * 60][$prefer] ?? 17 * 60;
        $best = null;
        foreach ($wins as [$s, $e]) {
            for ($t = $s; $t + $minutes <= $e; $t += 15) {
                $clash = false;
                foreach ($avoid as [$a, $b]) if ($t < $b && $t + $minutes > $a) $clash = true;
                $cost = abs($t - $target) + ($clash ? 600 : 0);
                if ($best === null || $cost < $best[1]) $best = [$t, $cost];
            }
        }
        if ($best === null) return null;
        $t = (int)(ceil($best[0] / 15) * 15);
        return sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
    }

    private static function fits(array $wins, int $minutes): bool
    {
        foreach ($wins as [$s, $e]) if ($e - $s >= $minutes) return true;
        return false;
    }

    /** Kompakt für die KI: freie Fenster + wie viel verplant werden darf */
    public static function forPrompt(string $day): array
    {
        $fmt = fn($m) => sprintf('%02d:%02d', intdiv((int)$m, 60), (int)$m % 60);
        $sw = self::sleepWindow($day);
        return [
            'awake' => $fmt($sw['wake']) . '–' . $fmt($sw['bed']),
            'free_windows' => array_map(fn($w) => $fmt($w[0]) . '–' . $fmt($w[1]), self::free($day, [], 20, false, false)),
            'max_planned_min' => self::plannableMinutes($day),
            'note' => 'Wegzeiten, Essen und Puffer sind schon abgezogen; mind. 20 % frei lassen',
        ];
    }

    private static function minutesOf(string $dt, string $day): int
    {
        $d = substr($dt, 0, 10);
        $m = (int)substr($dt, 11, 2) * 60 + (int)substr($dt, 14, 2);
        if ($d < $day) return 0;
        if ($d > $day) return 24 * 60;
        return $m;
    }
}
