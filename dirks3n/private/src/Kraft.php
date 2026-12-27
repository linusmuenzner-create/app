<?php
declare(strict_types=1);

/**
 * Update 15, Etappe 3: Lyfta komplett analysieren.
 * Grundlage sind die Sätze aus Lyfta (d3_lyfta_sets, je Satz: Übung, Satznummer, Gewicht, Wiederholungen, RIR, Reihenfolge).
 * - Zuordnungstabelle Übung → Muskeln (primär/sekundär) und Bewegungsmuster. Startwerte aus Regeln (Übungsname),
 *   unbekannte Übungen werden vorgeschlagen (z. B. aus den Lyfta-Angaben) und zählen erst nach deiner Bestätigung.
 * - 1RM nach Epley und Brzycki, Volumen, harte Sätze je Muskelgruppe und Woche, Intensitätsverteilung, Häufigkeit, Dichte, Satz-Qualität.
 * - Fortschritt, Rekorde, Plateau-Erkennung, Empfehlung je Übung mit sichtbarer Regel.
 * - Balance (Druck zu Zug, oben zu unten, Muskelgruppen), Bezug zu deinen Zielen, Verknüpfung mit Garmin, Wochenbericht.
 */
final class Kraft
{
    /** Muskel => [Name, Gruppe] (Gruppe wie in der Bereitschaft) */
    public const MUSCLES = [
        'quadrizeps' => ['Quadrizeps', 'beine'], 'beinbeuger' => ['Beinbeuger', 'beine'], 'gesaess' => ['Gesäß', 'beine'], 'waden' => ['Waden', 'beine'], 'adduktoren' => ['Adduktoren', 'beine'],
        'brust' => ['Brust', 'brust'],
        'latissimus' => ['Latissimus', 'ruecken'], 'oberer_ruecken' => ['Oberer Rücken', 'ruecken'], 'unterer_ruecken' => ['Unterer Rücken', 'ruecken'],
        'schulter_vorn' => ['Schulter vorn', 'schultern'], 'schulter_seite' => ['Schulter seitlich', 'schultern'], 'schulter_hinten' => ['Schulter hinten', 'schultern'],
        'bizeps' => ['Bizeps', 'arme'], 'trizeps' => ['Trizeps', 'arme'], 'unterarme' => ['Unterarme', 'arme'],
        'bauch' => ['Bauch und Rumpf', 'rumpf'],
    ];
    public const MOVEMENTS = ['druck' => 'Druck', 'zug' => 'Zug', 'kniebeuge' => 'Kniebeuge', 'hueftbeuge' => 'Hüftbeuge', 'rumpf' => 'Rumpf', 'unterarme' => 'Unterarme'];
    /** Bewegungsmuster aus Exercises::pattern → [primär, sekundär, Bewegung] */
    public const PATTERN_MAP = [
        'squat' => [['quadrizeps', 'gesaess'], ['unterer_ruecken', 'adduktoren'], 'kniebeuge'],
        'lunge' => [['quadrizeps', 'gesaess'], ['beinbeuger', 'adduktoren'], 'kniebeuge'],
        'hinge' => [['beinbeuger', 'gesaess'], ['unterer_ruecken'], 'hueftbeuge'],
        'knee_flexion' => [['beinbeuger'], [], 'hueftbeuge'],
        'knee_extension' => [['quadrizeps'], [], 'kniebeuge'],
        'horizontal_push' => [['brust'], ['trizeps', 'schulter_vorn'], 'druck'],
        'chest_fly' => [['brust'], ['schulter_vorn'], 'druck'],
        'vertical_push' => [['schulter_vorn', 'schulter_seite'], ['trizeps'], 'druck'],
        'lateral_raise' => [['schulter_seite'], ['schulter_hinten'], 'druck'],
        'horizontal_pull' => [['oberer_ruecken', 'latissimus'], ['bizeps', 'schulter_hinten'], 'zug'],
        'vertical_pull' => [['latissimus'], ['bizeps', 'oberer_ruecken'], 'zug'],
        'biceps' => [['bizeps'], ['unterarme'], 'zug'],
        'triceps' => [['trizeps'], [], 'druck'],
        'core' => [['bauch'], [], 'rumpf'],
        'calf' => [['waden'], [], 'kniebeuge'],
        'plyo_lower' => [['quadrizeps', 'waden'], ['gesaess'], 'kniebeuge'],
        'plyo_upper' => [['brust'], ['trizeps'], 'druck'],
        'carry' => [['unterarme'], ['bauch', 'oberer_ruecken'], 'unterarme'],
    ];
    /** Wochenziel harte Sätze je Muskel (Richtwert für Muskelaufbau, deine Ziele verschieben den Fokus) */
    public const TARGET_MIN = 8;
    public const TARGET_MAX = 20;
    /** Zerfall der Belastung in Stunden je Gruppe (für die Teilbereitschaft) */
    public const TAU = ['beine' => 40, 'ruecken' => 36, 'brust' => 32, 'schultern' => 30, 'arme' => 26, 'rumpf' => 24];

    // ================================================================== 1RM
    public static function epley(float $w, int $r): float
    {
        if ($w <= 0 || $r <= 0) return 0.0;
        return $r === 1 ? $w : $w * (1 + $r / 30);
    }

    public static function brzycki(float $w, int $r): ?float
    {
        if ($w <= 0 || $r <= 0 || $r >= 37) return null;
        return $r === 1 ? $w : $w * 36 / (37 - $r);
    }

    /** Geschätztes 1RM eines Satzes: bis 10 Wiederholungen Brzycki, darüber Epley (beide Werte werden mitgeliefert). Über 20 Wiederholungen: keine Schätzung. */
    public static function e1rm(float $w, int $r): ?array
    {
        if ($w <= 0 || $r <= 0 || $r > 20) return null;
        $e = self::epley($w, $r); $b = self::brzycki($w, $r);
        $method = $r <= 10 && $b !== null ? 'Brzycki' : 'Epley';
        return ['value' => round($method === 'Brzycki' ? $b : $e, 1), 'method' => $method, 'epley' => round($e, 1), 'brzycki' => $b !== null ? round($b, 1) : null];
    }

    // ================================================================== Zuordnung
    public static function mapping(): array
    {
        $out = [];
        if (Aggregator::hasTable('d3_exercise_map')) foreach (Db::all('SELECT * FROM d3_exercise_map') as $r) {
            $out[mb_strtolower($r['name'])] = ['name' => $r['name'], 'primary' => json_decode((string)$r['primary_json'], true) ?: [], 'secondary' => json_decode((string)$r['secondary_json'], true) ?: [],
                'movement' => $r['movement'], 'source' => $r['source'], 'confirmed' => (bool)$r['confirmed']];
        }
        return $out;
    }

    /** Zuordnung für eine Übung: gespeichert, sonst Regel über den Namen, sonst Vorschlag aus den Lyfta-Angaben (zählt erst nach Bestätigung) */
    public static function mapFor(string $name, ?array $map = null, string $lyftaParts = ''): array
    {
        $map ??= self::mapping();
        $k = mb_strtolower(trim($name));
        if (isset($map[$k])) return $map[$k];
        $p = Exercises::pattern($name);
        if ($p !== null && isset(self::PATTERN_MAP[$p])) {
            [$pri, $sec, $mov] = self::PATTERN_MAP[$p];
            return ['name' => $name, 'primary' => $pri, 'secondary' => $sec, 'movement' => $mov, 'source' => 'regel', 'confirmed' => true, 'pattern' => $p];
        }
        $sug = self::fromLyftaParts($lyftaParts);
        return ['name' => $name, 'primary' => $sug['primary'], 'secondary' => [], 'movement' => $sug['movement'], 'source' => $sug['primary'] ? 'vorschlag' : 'unbekannt', 'confirmed' => false];
    }

    /** Vorschlag aus Lyftas Körperteil- und Muskelangaben (englisch) */
    public static function fromLyftaParts(string $txt): array
    {
        $t = mb_strtolower($txt);
        $m = [];
        foreach (['quadrizeps' => ['quad', 'thigh'], 'beinbeuger' => ['hamstring'], 'gesaess' => ['glute'], 'waden' => ['calf', 'calves'], 'adduktoren' => ['adductor'],
            'brust' => ['chest', 'pector'], 'latissimus' => ['lat', 'back'], 'oberer_ruecken' => ['trap', 'rhomboid', 'upper back'], 'unterer_ruecken' => ['lower back', 'erector'],
            'schulter_vorn' => ['front delt', 'anterior delt', 'shoulder'], 'schulter_seite' => ['lateral delt', 'side delt'], 'schulter_hinten' => ['rear delt', 'posterior delt'],
            'bizeps' => ['bicep'], 'trizeps' => ['tricep'], 'unterarme' => ['forearm', 'grip'], 'bauch' => ['abs', 'abdom', 'core', 'oblique', 'waist']] as $mus => $keys) {
            foreach ($keys as $k) if ($t !== '' && str_contains($t, $k)) { $m[] = $mus; break; }
        }
        $groups = array_unique(array_map(fn($x) => self::MUSCLES[$x][1], $m));
        $mov = in_array('rumpf', $groups, true) && count($groups) === 1 ? 'rumpf' : (in_array('beine', $groups, true) ? 'kniebeuge' : (array_intersect(['latissimus', 'oberer_ruecken', 'bizeps'], $m) ? 'zug' : ($m ? 'druck' : null)));
        return ['primary' => array_values(array_slice($m, 0, 3)), 'movement' => $mov];
    }

    public static function saveMapping(string $name, array $primary, array $secondary, string $movement): array
    {
        $name = trim(mb_substr($name, 0, 160));
        if ($name === '') throw new InvalidArgumentException('Übungsname fehlt.');
        $primary = array_values(array_filter($primary, fn($m) => isset(self::MUSCLES[$m])));
        $secondary = array_values(array_diff(array_filter($secondary, fn($m) => isset(self::MUSCLES[$m])), $primary));
        if (!$primary) throw new InvalidArgumentException('Mindestens ein Hauptmuskel.');
        if (!isset(self::MOVEMENTS[$movement])) throw new InvalidArgumentException('Unbekanntes Bewegungsmuster.');
        Db::run('INSERT INTO d3_exercise_map (name, primary_json, secondary_json, movement, source, confirmed) VALUES (?,?,?,?,?,1)
                 ON DUPLICATE KEY UPDATE primary_json = VALUES(primary_json), secondary_json = VALUES(secondary_json), movement = VALUES(movement), source = VALUES(source), confirmed = 1',
            [$name, json_encode($primary), json_encode($secondary), $movement, 'manuell']);
        return self::mapFor($name);
    }

    public static function resetMapping(string $name): void
    {
        Db::run('DELETE FROM d3_exercise_map WHERE name = ?', [$name]);
    }

    // ================================================================== Sätze laden
    /** Arbeitssätze (keine Aufwärmsätze), doppelte Sätze (gleiches Training, gleiche Übung, gleiche Satznummer) nur einmal */
    public static function sets(string $from, string $to): array
    {
        if (!Aggregator::hasTable('d3_lyfta_sets')) return [];
        $rows = Db::all('SELECT s.workout_id, s.ex_order, s.exercise_id, s.exercise_name, s.set_no, s.set_type, s.weight, s.reps, s.rir, w.performed_at, w.duration_min, e.body_parts, e.target_muscles
                         FROM d3_lyfta_sets s JOIN d3_lyfta_workouts w ON w.id = s.workout_id LEFT JOIN d3_lyfta_exercises e ON e.id = s.exercise_id
                         WHERE w.performed_at >= ? AND w.performed_at < ? + INTERVAL 1 DAY AND s.set_type = 0 ORDER BY w.performed_at, s.ex_order, s.set_no', [$from, $to]);
        return self::dedupe($rows);
    }

    public static function dedupe(array $rows): array
    {
        $seen = []; $out = [];
        foreach ($rows as $r) {
            $k = $r['workout_id'] . '|' . mb_strtolower((string)$r['exercise_name']) . '|' . $r['set_no'];
            if (isset($seen[$k])) continue;
            $seen[$k] = true; $out[] = $r;
        }
        return $out;
    }

    /**
     * Harter Satz: Arbeitssatz mit 1 bis 30 Wiederholungen und
     * – RIR bekannt: höchstens 4 Wiederholungen in Reserve,
     * – RIR unbekannt: Gewicht mindestens 60 % deines besten 1RM dieser Übung (bei Körpergewicht: mindestens 5 Wiederholungen).
     */
    public static function isHard(array $s, ?float $best1rm): bool
    {
        $r = (int)($s['reps'] ?? 0); $w = (float)($s['weight'] ?? 0);
        if ($r < 1 || $r > 30) return false;
        if (isset($s['rir']) && $s['rir'] !== null && $s['rir'] !== '') return (float)$s['rir'] <= 4;
        if ($w <= 0) return $r >= 5;
        return $best1rm === null || $w >= 0.6 * $best1rm;
    }

    /** Je Satz: Übung, Muskeln, 1RM, hart ja/nein. Unbestätigte Übungen zählen nicht für Muskeln. */
    public static function enrich(array $sets, ?array $map = null): array
    {
        $map ??= self::mapping();
        $best = [];
        foreach ($sets as $s) { $e = self::e1rm((float)$s['weight'], (int)$s['reps']); if ($e) { $k = mb_strtolower($s['exercise_name']); $best[$k] = max($best[$k] ?? 0, $e['value']); } }
        $out = [];
        foreach ($sets as $s) {
            $k = mb_strtolower($s['exercise_name']);
            $m = self::mapFor($s['exercise_name'], $map, trim(($s['body_parts'] ?? '') . ' ' . ($s['target_muscles'] ?? '')));
            $e = self::e1rm((float)$s['weight'], (int)$s['reps']);
            $out[] = $s + ['day' => substr((string)$s['performed_at'], 0, 10), 'map' => $m, 'e1rm' => $e, 'hard' => self::isHard($s, $best[$k] ?? null), 'best' => $best[$k] ?? null,
                'volume' => (float)$s['weight'] * (int)$s['reps']];
        }
        return $out;
    }

    // ================================================================== Kennzahlen
    /** Harte Sätze je Muskel und Gruppe (primär 1, sekundär 0,5) */
    public static function hardSetsByMuscle(array $enriched): array
    {
        $mus = array_fill_keys(array_keys(self::MUSCLES), 0.0);
        foreach ($enriched as $s) {
            if (!$s['hard'] || !$s['map']['confirmed']) continue;
            foreach ($s['map']['primary'] as $m) if (isset($mus[$m])) $mus[$m] += 1;
            foreach ($s['map']['secondary'] as $m) if (isset($mus[$m])) $mus[$m] += 0.5;
        }
        $groups = array_fill_keys(array_keys(Bereitschaft::GROUPS), 0.0);
        foreach ($mus as $m => $v) $groups[self::MUSCLES[$m][1]] = max($groups[self::MUSCLES[$m][1]], $v);
        return ['muscles' => $mus, 'groups' => $groups];
    }

    /** Harte Sätze der letzten 7 Tage je Gruppe (für Vorschläge) */
    public static function weekHardSets(string $day): array
    {
        $e = self::enrich(self::sets(Kern::addDays($day, -7), Kern::addDays($day, -1)));
        $h = self::hardSetsByMuscle($e);
        return ['has_data' => (bool)self::sets(Kern::addDays($day, -60), $day), 'groups' => $h['groups'], 'muscles' => $h['muscles']];
    }

    /** Belastung je Gruppe aus harten Sätzen der letzten 72 Stunden (0 bis 1, zerfällt mit der Zeit) */
    public static function fatigue(string $day, ?array $sets = null): array
    {
        $now = (new DateTimeImmutable($day . ' 07:00'))->getTimestamp();
        $all = $sets ?? self::sets(Kern::addDays($day, -60), $day);
        $recent = array_filter($all, fn($s) => strtotime((string)$s['performed_at']) < $now && strtotime((string)$s['performed_at']) >= $now - 72 * 3600);
        $e = self::enrich(array_values($recent));
        $f = array_fill_keys(array_keys(Bereitschaft::GROUPS), 0.0); $cnt = array_fill_keys(array_keys(Bereitschaft::GROUPS), 0);
        foreach ($e as $s) {
            if (!$s['hard'] || !$s['map']['confirmed']) continue;
            $hours = max(0, ($now - strtotime((string)$s['performed_at'])) / 3600);
            $gs = [];
            foreach ($s['map']['primary'] as $m) $gs[self::MUSCLES[$m][1]] = max($gs[self::MUSCLES[$m][1]] ?? 0, 1.0);
            foreach ($s['map']['secondary'] as $m) $gs[self::MUSCLES[$m][1]] = max($gs[self::MUSCLES[$m][1]] ?? 0, 0.5);
            foreach ($gs as $g => $wt) { $f[$g] += $wt * exp(-$hours / self::TAU[$g]); $cnt[$g] += $wt >= 1 ? 1 : 0; }
        }
        // 12 harte Sätze direkt vorher = voll belastet
        return ['has_data' => (bool)$all, 'groups' => array_map(fn($v) => round(min(1.0, $v / 12), 2), $f), 'sets' => $cnt];
    }

    /** Qualität einer Kraft-Einheit für die lernenden Gewichte: 1RM der Einheit gegen den Median der letzten 6 Einheiten derselben Übung */
    public static function sessionQuality(string $from, string $to): array
    {
        $e = self::enrich(self::sets(Kern::addDays($from, -120), $to));
        $byEx = [];
        foreach ($e as $s) if ($s['e1rm']) { $k = mb_strtolower($s['exercise_name']); $byEx[$k][$s['day']] = max($byEx[$k][$s['day']] ?? 0, $s['e1rm']['value']); }
        $q = [];
        foreach ($byEx as $days) {
            ksort($days); $hist = [];
            foreach ($days as $d => $v) {
                if (count($hist) >= 3 && $d >= $from) { $m = Kern::median(array_slice($hist, -6)); if ($m > 0) $q[$d][] = ($v / $m - 1) * 10; }
                $hist[] = $v;
            }
        }
        return array_map(fn($v) => round(array_sum($v) / count($v), 3), $q);
    }

    // ================================================================== Übungen: Fortschritt, Rekorde, Plateau, Empfehlung
    public static function exercises(string $to, int $days = 365, ?array $enriched = null): array
    {
        $e = $enriched ?? self::enrich(self::sets(Kern::addDays($to, -$days), $to));
        $by = [];
        foreach ($e as $s) $by[mb_strtolower($s['exercise_name'])][] = $s;
        $out = [];
        foreach ($by as $sets) {
            $name = $sets[0]['exercise_name'];
            $sessions = [];
            foreach ($sets as $s) {
                $d = $s['day'];
                $sessions[$d] ??= ['day' => $d, 'sets' => 0, 'hard' => 0, 'volume' => 0.0, 'top_weight' => 0.0, 'reps_at_top' => 0, 'e1rm' => null, 'method' => null, 'reps' => 0];
                $x = &$sessions[$d];
                $x['sets']++; $x['hard'] += $s['hard'] ? 1 : 0; $x['volume'] += $s['volume']; $x['reps'] += (int)$s['reps'];
                if ((float)$s['weight'] > $x['top_weight'] || ((float)$s['weight'] === $x['top_weight'] && (int)$s['reps'] > $x['reps_at_top'])) { $x['top_weight'] = (float)$s['weight']; $x['reps_at_top'] = (int)$s['reps']; }
                if ($s['e1rm'] && ($x['e1rm'] === null || $s['e1rm']['value'] > $x['e1rm'])) { $x['e1rm'] = $s['e1rm']['value']; $x['method'] = $s['e1rm']['method']; }
                unset($x);
            }
            ksort($sessions);
            $list = array_values($sessions);
            $prs = self::records($list);
            $plateau = self::plateau($list, $to);
            $out[] = ['name' => $name, 'map' => $sets[0]['map'], 'sessions' => $list, 'n' => count($list), 'last' => end($list)['day'],
                'best_e1rm' => $list ? max(array_map(fn($x) => $x['e1rm'] ?? 0, $list)) ?: null : null, 'records' => $prs, 'plateau' => $plateau,
                'advice' => self::advice($list, $plateau, $name)];
        }
        usort($out, fn($a, $b) => strcmp($b['last'], $a['last']) ?: $b['n'] <=> $a['n']);
        return $out;
    }

    /** Rekorde: neues bestes 1RM, Höchstgewicht oder mehr Wiederholungen bei gleichem Gewicht */
    public static function records(array $sessions): array
    {
        $best1 = 0.0; $bestW = 0.0; $repsAt = []; $out = [];
        foreach ($sessions as $s) {
            $types = [];
            if ($s['e1rm'] !== null && $s['e1rm'] > $best1 * 1.001 && $best1 > 0) $types[] = '1RM ' . self::kg($s['e1rm']);
            if ($s['top_weight'] > $bestW && $bestW > 0) $types[] = 'Gewicht ' . self::kg($s['top_weight']);
            $k = (string)$s['top_weight'];
            if (isset($repsAt[$k]) && $s['reps_at_top'] > $repsAt[$k]) $types[] = $s['reps_at_top'] . ' Wdh. mit ' . self::kg($s['top_weight']);
            if ($types) $out[] = ['day' => $s['day'], 'what' => $types];
            $best1 = max($best1, (float)($s['e1rm'] ?? 0)); $bestW = max($bestW, $s['top_weight']); $repsAt[$k] = max($repsAt[$k] ?? 0, $s['reps_at_top']);
        }
        return $out;
    }

    /**
     * Plateau: mindestens 6 Wochen Verlauf und 3 Einheiten in den letzten 4 Wochen; das beste 1RM der letzten 4 Wochen
     * liegt nicht mindestens 1 % über dem besten 1RM der 4 Wochen davor.
     */
    public static function plateau(array $sessions, string $to): array
    {
        $s = array_values(array_filter($sessions, fn($x) => $x['e1rm'] !== null));
        if (!$s || $s[0]['day'] > Kern::addDays($to, -42)) return ['is' => false, 'text' => 'Für eine Plateau-Prüfung braucht es 6 Wochen Verlauf.', 'checked' => false];
        $a = array_filter($s, fn($x) => $x['day'] > Kern::addDays($to, -28));
        $b = array_filter($s, fn($x) => $x['day'] > Kern::addDays($to, -56) && $x['day'] <= Kern::addDays($to, -28));
        if (count($a) < 3 || !$b) return ['is' => false, 'text' => 'Zu wenige Einheiten in den letzten 4 Wochen für eine Plateau-Prüfung.', 'checked' => false];
        $ma = max(array_column($a, 'e1rm')); $mb = max(array_column($b, 'e1rm'));
        $is = $ma < $mb * 1.01;
        // wie lange schon: Wochen seit dem letzten Bestwert
        $bestDay = null; $best = 0;
        foreach ($s as $x) if ($x['e1rm'] > $best * 1.01) { $best = $x['e1rm']; $bestDay = $x['day']; }
        $weeks = $bestDay ? intdiv((int)(new DateTimeImmutable($bestDay))->diff(new DateTimeImmutable($to))->days, 7) : null;
        return ['is' => $is, 'checked' => true, 'weeks' => $weeks, 'recent' => $ma, 'before' => $mb,
            'text' => $is ? 'Plateau: Seit ' . $weeks . ' Wochen kein neuer Bestwert (1RM zuletzt ' . self::kg($ma) . ', davor ' . self::kg($mb) . ').' : 'Kein Plateau: 1RM steigt (' . self::kg($mb) . ' → ' . self::kg($ma) . ').'];
    }

    /** Empfehlung je Übung mit der angewendeten Regel */
    public static function advice(array $sessions, array $plateau, string $name): array
    {
        if (!$sessions) return ['action' => 'keine', 'text' => 'Keine Daten.', 'rule' => ''];
        $last = end($sessions);
        if ($plateau['is'] && ($plateau['weeks'] ?? 0) >= 6) {
            $alt = array_column(Exercises::alternatives($name, [], 2), 'name');
            return ['action' => 'wechseln', 'text' => 'Übung wechseln' . ($alt ? ' (zum Beispiel ' . implode(' oder ', $alt) . ')' : '') . ' oder eine leichtere Woche einlegen.',
                'rule' => 'Regel: Plateau seit 6 Wochen oder länger → Reiz ändern.'];
        }
        if ($plateau['is']) return ['action' => 'deload', 'text' => 'Eine Woche mit etwa der Hälfte der Sätze (Deload), danach wieder steigern.', 'rule' => 'Regel: Plateau seit 4 Wochen → Deload.'];
        $n = count($sessions);
        if ($n >= 2) {
            $prev = $sessions[$n - 2];
            if ($last['e1rm'] !== null && $prev['e1rm'] !== null && $last['e1rm'] < $prev['e1rm'] * 0.95)
                return ['action' => 'halten', 'text' => 'Gewicht halten und auf Schlaf und Erholung achten.', 'rule' => 'Regel: 1RM über 5 % unter der Einheit davor → nicht steigern.'];
        }
        if ($last['top_weight'] <= 0) return ['action' => 'wdh', 'text' => 'Eine Wiederholung mehr pro Satz oder eine schwerere Variante.', 'rule' => 'Regel: Körpergewicht → Wiederholungen oder Variante steigern.'];
        if ($last['reps_at_top'] >= 12) {
            $step = $last['top_weight'] >= 40 ? 2.5 : 1.0;
            return ['action' => 'gewicht', 'text' => 'Gewicht erhöhen: ' . self::kg($last['top_weight'] + $step) . ' und mit 8 Wiederholungen neu anfangen.', 'rule' => 'Regel (doppelte Progression): 12 Wiederholungen im schwersten Satz erreicht → Gewicht erhöhen.'];
        }
        return ['action' => 'wdh', 'text' => 'Gleiches Gewicht (' . self::kg($last['top_weight']) . '), eine Wiederholung mehr: ' . ($last['reps_at_top'] + 1) . '.', 'rule' => 'Regel (doppelte Progression): unter 12 Wiederholungen → erst Wiederholungen steigern.'];
    }

    public static function kg(float $v): string
    {
        return str_replace('.', ',', (string)round($v, 1)) . ' kg';
    }

    // ================================================================== Übersicht, Balance, Garmin, Wochenbericht
    public static function weeks(string $to, int $weeks = 12, ?array $enriched = null): array
    {
        $mon = (new DateTimeImmutable($to))->modify('monday this week');
        $from = $mon->modify('-' . ($weeks - 1) . ' weeks')->format('Y-m-d');
        $e = $enriched ?? self::enrich(self::sets($from, $to));
        $out = [];
        for ($i = 0; $i < $weeks; $i++) {
            $a = $mon->modify('-' . ($weeks - 1 - $i) . ' weeks')->format('Y-m-d'); $b = Kern::addDays($a, 6);
            $w = array_values(array_filter($e, fn($s) => $s['day'] >= $a && $s['day'] <= $b));
            $h = self::hardSetsByMuscle($w);
            $sessions = array_unique(array_column($w, 'workout_id'));
            $mins = 0.0; $seenW = [];
            foreach ($w as $s) if (!isset($seenW[$s['workout_id']])) { $seenW[$s['workout_id']] = true; $mins += (float)($s['duration_min'] ?? 0); }
            $vol = array_sum(array_column($w, 'volume'));
            $int = ['<60' => 0, '60-75' => 0, '75-85' => 0, '>85' => 0];
            foreach ($w as $s) if ($s['best'] && (float)$s['weight'] > 0) { $p = (float)$s['weight'] / $s['best'] * 100; $int[$p < 60 ? '<60' : ($p < 75 ? '60-75' : ($p < 85 ? '75-85' : '>85'))]++; }
            $out[] = ['from' => $a, 'to' => $b, 'sessions' => count($sessions), 'sets' => count($w), 'hard' => count(array_filter($w, fn($s) => $s['hard'])), 'volume' => round($vol),
                'density' => $mins > 0 ? round($vol / $mins, 1) : null, 'groups' => array_map(fn($v) => round($v, 1), $h['groups']), 'muscles' => array_map(fn($v) => round($v, 1), $h['muscles']),
                'intensity' => $int, 'quality' => count($w) ? round(count(array_filter($w, fn($s) => $s['hard'])) / count($w) * 100) : null];
        }
        return $out;
    }

    /** Fokus-Muskeln aus deinen Zielen (Fußball, Laufen, Beweglichkeit, Hüfte, Verletzungsprävention) */
    public static function goalFocus(): array
    {
        $txt = '';
        if (class_exists('Goals') && Goals::available()) foreach (Goals::active() as $g) $txt .= ' ' . mb_strtolower($g['title'] . ' ' . $g['category'] . ' ' . $g['notes']);
        $profile = Settings::profile();
        $txt .= ' ' . mb_strtolower(json_encode($profile['goals'] ?? '') . ' ' . ($profile['sport'] ?? ''));
        $focus = [];
        $add = function (string $why, array $m) use (&$focus) { foreach ($m as $x) $focus[$x][] = $why; };
        if (preg_match('/fu(ß|ss)ball|soccer|verein/u', $txt) || (class_exists('ClubPlan') && ClubPlan::available() && ClubPlan::plans())) $add('Fußball', ['beinbeuger', 'gesaess', 'adduktoren', 'bauch']);
        if (preg_match('/lauf|run|marathon|10 ?k|5 ?k/u', $txt)) $add('Laufen', ['waden', 'gesaess', 'beinbeuger', 'bauch']);
        if (preg_match('/beweglich|mobil|hüfte|huefte|hip/u', $txt)) $add('Beweglichkeit und Hüfte', ['gesaess', 'adduktoren', 'bauch']);
        if (preg_match('/verletz|präven|praeven|injur/u', $txt)) $add('Verletzungsprävention', ['beinbeuger', 'waden', 'bauch', 'schulter_hinten']);
        return $focus;
    }

    public static function balance(array $week, array $focus): array
    {
        $mus = $week['muscles'];
        $push = 0.0; $pull = 0.0; $upper = 0.0; $lower = 0.0;
        // Druck/Zug über die Hauptmuskeln der Bewegungsmuster
        $push = ($mus['brust'] ?? 0) + ($mus['schulter_vorn'] ?? 0) + ($mus['trizeps'] ?? 0) * 0.5;
        $pull = ($mus['latissimus'] ?? 0) + ($mus['oberer_ruecken'] ?? 0) + ($mus['bizeps'] ?? 0) * 0.5;
        foreach ($mus as $m => $v) { $g = self::MUSCLES[$m][1]; if ($g === 'beine') $lower += $v; elseif ($g !== 'rumpf') $upper += $v; }
        $rows = [];
        foreach (self::MUSCLES as $m => [$name, $g]) {
            $v = (float)($mus[$m] ?? 0);
            $min = isset($focus[$m]) ? self::TARGET_MIN + 2 : self::TARGET_MIN;
            $rows[] = ['key' => $m, 'name' => $name, 'group' => $g, 'sets' => $v, 'target_min' => $min, 'target_max' => self::TARGET_MAX, 'focus' => $focus[$m] ?? [],
                'status' => $v < $min / 2 ? 'zu wenig' : ($v < $min ? 'knapp' : ($v > self::TARGET_MAX ? 'sehr viel' : 'gut'))];
        }
        $ratio = fn($a, $b) => $b > 0 ? round($a / $b, 2) : null;
        $pp = $ratio($push, $pull);
        $notes = [];
        if ($pp !== null && $pp > 1.3) $notes[] = 'Deutlich mehr Druck als Zug (Faktor ' . str_replace('.', ',', (string)$pp) . '). Für gesunde Schultern mehr Rudern und Ziehen.';
        if ($pp !== null && $pp < 0.7) $notes[] = 'Deutlich mehr Zug als Druck (Faktor ' . str_replace('.', ',', (string)$pp) . ').';
        $under = array_values(array_filter($rows, fn($r) => $r['status'] === 'zu wenig' && $r['focus']));
        if ($under) $notes[] = 'Für deine Ziele zu wenig: ' . implode(', ', array_map(fn($r) => $r['name'] . ' (' . implode(', ', array_unique($r['focus'])) . ')', $under)) . '.';
        return ['push' => round($push, 1), 'pull' => round($pull, 1), 'push_pull' => $pp, 'upper' => round($upper, 1), 'lower' => round($lower, 1), 'upper_lower' => $ratio($upper, $lower),
            'muscles' => $rows, 'notes' => $notes, 'rule' => 'Richtwert: ' . self::TARGET_MIN . ' bis ' . self::TARGET_MAX . ' harte Sätze je Muskel und Woche, für Ziel-Muskeln mindestens ' . (self::TARGET_MIN + 2) . '. Hauptmuskel zählt 1, Nebenmuskel 0,5.',
            'left_right' => 'Links/rechts liefert Lyfta nicht getrennt.'];
    }

    /** Verknüpfung mit Garmin: harte Sätze gegen HRV/Ruhepuls am nächsten Morgen, Kraftleistung gegen Schlaf der Nacht davor */
    public static function garminLink(string $to, int $days = 180): array
    {
        $from = Kern::addDays($to, -$days);
        $e = self::enrich(self::sets($from, $to));
        $byDay = [];
        foreach ($e as $s) if ($s['hard'] && $s['map']['confirmed']) {
            $byDay[$s['day']]['total'] = ($byDay[$s['day']]['total'] ?? 0) + 1;
            $low = (bool)array_filter($s['map']['primary'], fn($m) => self::MUSCLES[$m][1] === 'beine');
            $byDay[$s['day']][$low ? 'lower' : 'upper'] = ($byDay[$s['day']][$low ? 'lower' : 'upper'] ?? 0) + 1;
        }
        $s = Aggregator::series(Kern::addDays($from, -Kern::BASE_DAYS), Kern::addDays($to, 1), ['hrv', 'resting_hr', 'sleep_min']);
        $x = []; $yh = []; $yr = [];
        foreach ($byDay as $d => $v) {
            $n = Kern::addDays($d, 1);
            $bh = Kern::baseline($s['hrv'] ?? [], $n); $br = Kern::baseline($s['resting_hr'] ?? [], $n);
            if (isset($s['hrv'][$n]) && $bh['ready']) { $x['hrv'][] = $v['total']; $yh[] = ($s['hrv'][$n] - $bh['median']) / $bh['median'] * 100; }
            if (isset($s['resting_hr'][$n]) && $br['ready']) { $x['rhr'][] = $v['total']; $yr[] = $s['resting_hr'][$n] - $br['median']; }
        }
        $q = self::sessionQuality($from, $to); $xs = []; $ys = [];
        foreach ($q as $d => $v) if (isset($s['sleep_min'][$d])) { $xs[] = (float)$s['sleep_min'][$d]; $ys[] = $v; }
        $res = function (array $a, array $b, string $what) {
            $n = count($a);
            if ($n < Kern::CORR_MIN) return ['n' => $n, 'rho' => null, 'text' => "$what: noch zu wenig Daten ($n von " . Kern::CORR_MIN . ' Einheiten).'];
            $r = Kern::spearman($a, $b); $c = Kern::confidence((float)$r, $n);
            return ['n' => $n, 'rho' => $r !== null ? round($r, 2) : null, 'p' => round($c['p'], 3),
                'text' => "$what: " . ($r === null ? 'kein Zusammenhang messbar' : (abs($r) < 0.2 || $c['p'] > 0.05 ? 'kein klarer Zusammenhang' : ($r > 0 ? 'mehr geht mit höher einher' : 'mehr geht mit niedriger einher'))) . " (ρ = " . str_replace('.', ',', (string)round((float)$r, 2)) . ", $n Einheiten). Muster, keine Ursache."];
        };
        return ['hrv' => $res($x['hrv'] ?? [], $yh, 'Harte Sätze und HRV am nächsten Morgen'), 'rhr' => $res($x['rhr'] ?? [], $yr, 'Harte Sätze und Ruhepuls am nächsten Morgen'),
            'sleep' => $res($xs, $ys, 'Schlaf der Nacht davor und Kraftleistung'), 'recovery' => Kern::trainingEffects($to, $days)['items']];
    }

    /** Unbekannte oder nur vorgeschlagene Übungen (zählen noch nicht) */
    public static function unknown(string $to, int $days = 365): array
    {
        $out = [];
        foreach (self::enrich(self::sets(Kern::addDays($to, -$days), $to)) as $s) {
            if ($s['map']['confirmed']) continue;
            $k = mb_strtolower($s['exercise_name']);
            $out[$k] ??= ['name' => $s['exercise_name'], 'sets' => 0, 'suggest' => $s['map']];
            $out[$k]['sets']++;
        }
        return array_values($out);
    }

    public static function weekReport(string $day): array
    {
        $mon = (new DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
        $weeks = self::weeks($day, 2);
        [$prev, $cur] = [$weeks[0], $weeks[1]];
        $ex = self::exercises($day, 120);
        $prs = [];
        foreach ($ex as $x) foreach ($x['records'] as $r) if ($r['day'] >= $mon) $prs[] = $x['name'] . ': ' . implode(', ', $r['what']);
        $bal = self::balance($cur['sets'] ? $cur : $prev, self::goalFocus());
        // Ohne Kraftdaten in beiden Wochen keine Schwachstellen behaupten (nichts erfinden)
        $weak = $cur['sets'] || $prev['sets'] ? array_values(array_filter($bal['muscles'], fn($m) => $m['status'] === 'zu wenig' || $m['status'] === 'knapp')) : [];
        usort($weak, fn($a, $b) => (count($b['focus']) <=> count($a['focus'])) ?: ($a['sets'] <=> $b['sets']));
        $plateaus = array_values(array_filter($ex, fn($x) => $x['plateau']['is']));
        $next = [];
        foreach (array_slice($weak, 0, 2) as $w) $next[] = $w['name'] . ': 2 bis 4 harte Sätze mehr' . ($w['focus'] ? ' (wichtig für ' . implode(', ', array_unique($w['focus'])) . ')' : '') . '.';
        foreach (array_slice($plateaus, 0, 2) as $p) $next[] = $p['name'] . ': ' . $p['advice']['text'];
        return ['week' => $cur, 'prev' => $prev, 'records' => $prs, 'weak' => array_slice($weak, 0, 4), 'plateaus' => array_map(fn($p) => ['name' => $p['name'], 'text' => $p['plateau']['text']], $plateaus),
            'balance' => $bal, 'next' => $next ?: [$cur['sets'] || $prev['sets'] ? 'Weiter so: Alle Muskeln im Zielbereich.' : 'Noch keine Kraftdaten aus Lyfta in den letzten zwei Wochen, deshalb keine Empfehlung.'],
            'text' => $cur['sessions'] ? $cur['sessions'] . ' Kraft-Einheiten, ' . $cur['hard'] . ' harte Sätze, ' . number_format($cur['volume'], 0, ',', '.') . ' kg Volumen' . ($prev['hard'] ? ' (Vorwoche ' . $prev['hard'] . ' harte Sätze)' : '') . '.' : 'Diese Woche noch keine Kraft-Einheit aus Lyfta.'];
    }

    public static function overview(string $day): array
    {
        $from = Kern::addDays($day, -365);
        $e = self::enrich(self::sets($from, $day));
        $weeks = self::weeks($day, 12, $e);
        $last = end($weeks);
        return ['has_data' => (bool)$e, 'weeks' => $weeks, 'exercises' => self::exercises($day, 365, $e), 'balance' => self::balance($last, self::goalFocus()),
            'report' => self::weekReport($day), 'unknown' => self::unknown($day), 'fatigue' => self::fatigue($day),
            'muscles' => array_map(fn($k, $v) => ['key' => $k, 'name' => $v[0], 'group' => $v[1]], array_keys(self::MUSCLES), self::MUSCLES), 'movements' => self::MOVEMENTS,
            'formulas' => 'Epley: Gewicht × (1 + Wiederholungen / 30). Brzycki: Gewicht × 36 / (37 − Wiederholungen). Bis 10 Wiederholungen gilt Brzycki, darüber Epley, über 20 keine Schätzung.'];
    }
}
