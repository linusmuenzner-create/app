<?php
declare(strict_types=1);

/**
 * Übungen: Bewegungsmuster erkennen, Alternativen vorschlagen, Vorlieben/Abneigungen merken.
 * Ohne KI: Alternativen = gleiches Bewegungsmuster + passende Geräte, deine Favoriten zuerst.
 * Grundlage: deine Lyfta-Übungen + ein kleiner eingebauter Katalog (englische Namen wie in Lyfta).
 */
final class Exercises
{
    /** Muster => [Schlüsselwörter im Namen] */
    private const PATTERNS = [
        'squat' => ['squat', 'leg press', 'hack', 'goblet', 'beinpresse', 'kniebeuge'],
        'lunge' => ['lunge', 'split squat', 'step up', 'step-up', 'ausfallschritt', 'bulgarian'],
        'hinge' => ['deadlift', 'rdl', 'good morning', 'hip thrust', 'glute bridge', 'kreuzheben', 'swing', 'hyperextension', 'back extension'],
        'knee_flexion' => ['leg curl', 'nordic', 'beinbeuger'],
        'knee_extension' => ['leg extension', 'beinstrecker'],
        'horizontal_push' => ['bench press', 'push up', 'push-up', 'pushup', 'chest press', 'floor press', 'dip', 'bankdrücken', 'liegestütz'],
        'chest_fly' => ['fly', 'flye', 'crossover', 'pec deck', 'butterfly'],
        'vertical_push' => ['overhead press', 'shoulder press', 'military press', 'arnold', 'pike push', 'handstand', 'schulterdrücken'],
        'lateral_raise' => ['lateral raise', 'front raise', 'rear delt', 'face pull', 'upright row', 'seitheben'],
        'horizontal_pull' => ['row', 'rudern', 'inverted'],
        'vertical_pull' => ['pull up', 'pull-up', 'pullup', 'chin up', 'chin-up', 'pulldown', 'lat pull', 'klimmzug', 'latzug'],
        'biceps' => ['curl'],
        'triceps' => ['triceps', 'tricep', 'skull crusher', 'pushdown', 'kickback', 'close grip', 'french press'],
        'core' => ['plank', 'crunch', 'sit up', 'sit-up', 'leg raise', 'ab wheel', 'rollout', 'pallof', 'dead bug', 'russian twist', 'hollow', 'woodchop', 'mountain climber'],
        'calf' => ['calf', 'wade'],
        'plyo_lower' => ['jump', 'bound', 'hop', 'sprung'],
        'plyo_upper' => ['clap push', 'medicine ball', 'med ball', 'slam'],
        'carry' => ['carry', 'farmer'],
    ];

    /** Eingebauter Katalog: Name, Muster, Gerät */
    private const CATALOG = [
        ['Back Squat', 'squat', 'langhantel'], ['Front Squat', 'squat', 'langhantel'], ['Goblet Squat', 'squat', 'kurzhantel'], ['Leg Press', 'squat', 'maschine'],
        ['Hack Squat', 'squat', 'maschine'], ['Bodyweight Squat', 'squat', 'koerper'],
        ['Bulgarian Split Squat', 'lunge', 'kurzhantel'], ['Walking Lunge', 'lunge', 'kurzhantel'], ['Reverse Lunge', 'lunge', 'koerper'], ['Step Up', 'lunge', 'kurzhantel'],
        ['Romanian Deadlift', 'hinge', 'langhantel'], ['Dumbbell Romanian Deadlift', 'hinge', 'kurzhantel'], ['Deadlift', 'hinge', 'langhantel'], ['Hip Thrust', 'hinge', 'langhantel'],
        ['Glute Bridge', 'hinge', 'koerper'], ['Kettlebell Swing', 'hinge', 'kettlebell'], ['Back Extension', 'hinge', 'maschine'], ['Single Leg Romanian Deadlift', 'hinge', 'kurzhantel'],
        ['Lying Leg Curl', 'knee_flexion', 'maschine'], ['Seated Leg Curl', 'knee_flexion', 'maschine'], ['Nordic Hamstring Curl', 'knee_flexion', 'koerper'],
        ['Leg Extension', 'knee_extension', 'maschine'],
        ['Bench Press', 'horizontal_push', 'langhantel'], ['Dumbbell Bench Press', 'horizontal_push', 'kurzhantel'], ['Incline Dumbbell Press', 'horizontal_push', 'kurzhantel'],
        ['Push Up', 'horizontal_push', 'koerper'], ['Chest Press Machine', 'horizontal_push', 'maschine'], ['Dips', 'horizontal_push', 'koerper'], ['Incline Bench Press', 'horizontal_push', 'langhantel'],
        ['Cable Fly', 'chest_fly', 'kabel'], ['Dumbbell Fly', 'chest_fly', 'kurzhantel'], ['Pec Deck', 'chest_fly', 'maschine'],
        ['Overhead Press', 'vertical_push', 'langhantel'], ['Dumbbell Shoulder Press', 'vertical_push', 'kurzhantel'], ['Arnold Press', 'vertical_push', 'kurzhantel'],
        ['Machine Shoulder Press', 'vertical_push', 'maschine'], ['Pike Push Up', 'vertical_push', 'koerper'],
        ['Lateral Raise', 'lateral_raise', 'kurzhantel'], ['Cable Lateral Raise', 'lateral_raise', 'kabel'], ['Face Pull', 'lateral_raise', 'kabel'], ['Rear Delt Fly', 'lateral_raise', 'kurzhantel'],
        ['Bent Over Row', 'horizontal_pull', 'langhantel'], ['Dumbbell Row', 'horizontal_pull', 'kurzhantel'], ['Seated Cable Row', 'horizontal_pull', 'kabel'],
        ['Chest Supported Row', 'horizontal_pull', 'kurzhantel'], ['Inverted Row', 'horizontal_pull', 'koerper'], ['T-Bar Row', 'horizontal_pull', 'langhantel'],
        ['Pull Up', 'vertical_pull', 'stange'], ['Chin Up', 'vertical_pull', 'stange'], ['Lat Pulldown', 'vertical_pull', 'kabel'], ['Close Grip Lat Pulldown', 'vertical_pull', 'kabel'],
        ['Assisted Pull Up', 'vertical_pull', 'maschine'],
        ['Dumbbell Curl', 'biceps', 'kurzhantel'], ['Barbell Curl', 'biceps', 'langhantel'], ['Hammer Curl', 'biceps', 'kurzhantel'], ['Cable Curl', 'biceps', 'kabel'],
        ['Incline Dumbbell Curl', 'biceps', 'kurzhantel'], ['Preacher Curl', 'biceps', 'maschine'],
        ['Triceps Pushdown', 'triceps', 'kabel'], ['Overhead Triceps Extension', 'triceps', 'kurzhantel'], ['Skull Crusher', 'triceps', 'langhantel'],
        ['Close Grip Bench Press', 'triceps', 'langhantel'], ['Bench Dips', 'triceps', 'koerper'],
        ['Plank', 'core', 'koerper'], ['Hanging Leg Raise', 'core', 'stange'], ['Ab Wheel Rollout', 'core', 'koerper'], ['Pallof Press', 'core', 'kabel'],
        ['Dead Bug', 'core', 'koerper'], ['Cable Crunch', 'core', 'kabel'], ['Side Plank', 'core', 'koerper'],
        ['Standing Calf Raise', 'calf', 'maschine'], ['Seated Calf Raise', 'calf', 'maschine'], ['Single Leg Calf Raise', 'calf', 'koerper'],
        ['Box Jump', 'plyo_lower', 'box'], ['Broad Jump', 'plyo_lower', 'koerper'], ['Squat Jump', 'plyo_lower', 'koerper'], ['Lateral Bound', 'plyo_lower', 'koerper'],
        ['Pogo Hops', 'plyo_lower', 'koerper'], ['Medicine Ball Chest Pass', 'plyo_upper', 'ball'], ['Clap Push Up', 'plyo_upper', 'koerper'], ['Medicine Ball Slam', 'plyo_upper', 'ball'],
        ['Farmer Carry', 'carry', 'kurzhantel'],
    ];

    public const EQUIPMENT = ['langhantel' => 'Langhantel', 'kurzhantel' => 'Kurzhanteln', 'kabel' => 'Kabelzug', 'maschine' => 'Maschinen', 'stange' => 'Klimmzugstange',
        'kettlebell' => 'Kettlebell', 'box' => 'Box', 'ball' => 'Medizinball', 'koerper' => 'Körpergewicht'];

    public static function pattern(string $name): ?string
    {
        $n = mb_strtolower($name);
        // spezifische Muster zuerst (z. B. "Close Grip Bench Press" = Trizeps, "Leg Curl" ≠ Bizeps)
        foreach (['triceps', 'knee_flexion', 'knee_extension', 'chest_fly', 'lateral_raise', 'calf', 'lunge', 'plyo_upper', 'vertical_pull', 'core', 'carry'] as $p) {
            foreach (self::PATTERNS[$p] as $k) if (str_contains($n, $k)) return $p;
        }
        foreach (self::PATTERNS as $p => $keys) {
            foreach ($keys as $k) if (str_contains($n, $k)) return $p;
        }
        return null;
    }

    private static function equipmentOf(string $name, string $lyftaEquip = ''): string
    {
        foreach (self::CATALOG as [$n, , $eq]) if (strcasecmp($n, $name) === 0) return $eq;
        $s = mb_strtolower($name . ' ' . $lyftaEquip);
        foreach (['kurzhantel' => ['dumbbell', 'kurzhantel'], 'kabel' => ['cable', 'kabel'], 'kettlebell' => ['kettlebell'], 'maschine' => ['machine', 'maschine', 'leg press', 'pec deck'],
            'langhantel' => ['barbell', 'langhantel', 'bench press', 'deadlift', 'squat'], 'stange' => ['pull up', 'chin up', 'hanging'], 'koerper' => ['körpergewicht', 'bodyweight', 'push up', 'plank']] as $eq => $keys) {
            foreach ($keys as $k) if (str_contains($s, $k)) return $eq;
        }
        return 'koerper';
    }

    // ------------------------------------------------------------------ Vorlieben

    public static function prefs(): array
    {
        $p = (array)Settings::get('exercise_prefs', []);
        $dislike = array_values((array)($p['dislike'] ?? []));
        $like = array_values(array_filter((array)($p['like'] ?? []), fn($n) => !in_array(mb_strtolower($n), array_map('mb_strtolower', $dislike), true)));
        return ['dislike' => $dislike, 'like' => $like, 'swaps' => (array)($p['swaps'] ?? [])];
    }

    /** Abneigung + gewählter Ersatz merken (gilt für alle künftigen Pläne) */
    public static function rememberSwap(string $old, string $new, bool $dislike = true): void
    {
        $p = self::prefs();
        if ($dislike && !in_array($old, $p['dislike'], true)) $p['dislike'][] = $old;
        if ($dislike) $p['like'] = array_values(array_filter($p['like'], fn($n) => strcasecmp($n, $old) !== 0)); // nie gleichzeitig mögen und ablehnen
        $p['dislike'] = array_values(array_filter($p['dislike'], fn($n) => strcasecmp($n, $new) !== 0));
        if (!in_array($new, $p['like'], true)) $p['like'][] = $new;
        $p['swaps'][$old] = $new;
        Settings::set('exercise_prefs', $p);
        if (Aggregator::hasTable('d3_lyfta_exercises')) {
            Db::run('UPDATE d3_lyfta_exercises SET preference = -1 WHERE name = ?', [$old]);
            Db::run('UPDATE d3_lyfta_exercises SET preference = 1 WHERE name = ? AND preference = 0', [$new]);
        }
    }

    public static function setPreference(string $name, int $pref): void
    {
        $p = self::prefs();
        $p['dislike'] = array_values(array_filter($p['dislike'], fn($n) => strcasecmp($n, $name) !== 0));
        $p['like'] = array_values(array_filter($p['like'], fn($n) => strcasecmp($n, $name) !== 0));
        if ($pref < 0) $p['dislike'][] = $name;
        if ($pref > 0) $p['like'][] = $name;
        Settings::set('exercise_prefs', $p);
        if (Aggregator::hasTable('d3_lyfta_exercises')) Db::run('UPDATE d3_lyfta_exercises SET preference = ? WHERE name = ?', [max(-1, min(1, $pref)), $name]);
    }

    public static function isDisliked(string $name): bool
    {
        foreach (self::prefs()['dislike'] as $n) if (strcasecmp($n, $name) === 0) return true;
        return Aggregator::hasTable('d3_lyfta_exercises') && (int)Db::value('SELECT preference FROM d3_lyfta_exercises WHERE name = ?', [$name]) < 0;
    }

    /** Verfügbare Geräte (Profil → Training; leer = Studio, alles verfügbar) */
    public static function equipment(): array
    {
        $eq = (array)(Settings::get('athlete', [])['equipment'] ?? []);
        return array_values(array_intersect(array_keys(self::EQUIPMENT), $eq));
    }

    // ------------------------------------------------------------------ Alternativen

    /**
     * 2–3 Alternativen zu einer Übung: gleiches Bewegungsmuster, passende Geräte, nicht unbeliebt, nicht schon im Plan.
     * $exclude: Namen, die schon in der Einheit vorkommen.
     */
    public static function alternatives(string $name, array $exclude = [], int $n = 3): array
    {
        $pattern = self::pattern($name);
        if ($pattern === null) return [];
        $equip = self::equipment();
        $prefs = self::prefs();
        $cands = [];
        $add = function (string $cn, ?int $id, string $eq, int $sessions) use (&$cands, $name, $exclude, $equip, $prefs) {
            if (strcasecmp($cn, $name) === 0 || isset($cands[mb_strtolower($cn)])) return;
            foreach ($exclude as $x) if (strcasecmp($x, $cn) === 0) return;
            $disliked = false;
            foreach ($prefs['dislike'] as $x) if (strcasecmp($x, $cn) === 0) $disliked = true;
            if ($equip && $eq !== 'koerper' && !in_array($eq, $equip, true)) return;
            // Abgelehnte nur als Notlösung ganz hinten (wenn sonst nichts passt) – deutlich markiert
            $score = $sessions * 3 + (in_array($cn, $prefs['like'], true) ? 20 : 0) + ($eq === self::equipmentOf($name) ? 2 : 0) - ($disliked ? 1000 : 0);
            $cands[mb_strtolower($cn)] = ['name' => $cn, 'lyfta_id' => $id, 'equipment' => self::EQUIPMENT[$eq] ?? $eq, 'known' => $sessions > 0, 'disliked' => $disliked, 'score' => $score];
        };
        if (Aggregator::hasTable('d3_lyfta_exercises')) {
            $stats = [];
            foreach (Lyfta::exerciseStats(500) as $e) $stats[$e['id']] = $e;
            foreach (Db::all('SELECT id, name, equipment, preference FROM d3_lyfta_exercises') as $e) {
                if ((int)$e['preference'] < 0 || self::pattern($e['name']) !== $pattern) continue;
                $add($e['name'], (int)$e['id'], self::equipmentOf($e['name'], (string)$e['equipment']), (int)($stats[(int)$e['id']]['sessions'] ?? 0));
            }
        }
        foreach (self::CATALOG as [$cn, $p, $eq]) {
            if ($p === $pattern) $add($cn, self::lyftaId($cn), $eq, 0);
        }
        usort($cands, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));
        $good = array_values(array_filter($cands, fn($c) => !$c['disliked']));
        $cands = count($good) >= 2 ? $good : array_merge($good, array_slice(array_values(array_filter($cands, fn($c) => $c['disliked'])), 0, $n - count($good)));
        return array_map(function ($c) use ($pattern) {
            unset($c['score']);
            return $c + ['pattern' => self::PATTERN_NAMES[$pattern] ?? $pattern];
        }, array_slice(array_values($cands), 0, $n));
    }

    public const PATTERN_NAMES = ['squat' => 'Kniebeuge-Muster', 'lunge' => 'Einbeinig/Ausfallschritt', 'hinge' => 'Hüftstreckung', 'knee_flexion' => 'Beinbeuger',
        'knee_extension' => 'Beinstrecker', 'horizontal_push' => 'Drücken waagerecht (Brust)', 'chest_fly' => 'Brust-Isolation', 'vertical_push' => 'Drücken über Kopf (Schulter)',
        'lateral_raise' => 'Schulter-Isolation', 'horizontal_pull' => 'Rudern (Rücken)', 'vertical_pull' => 'Ziehen von oben (Rücken)', 'biceps' => 'Bizeps', 'triceps' => 'Trizeps',
        'core' => 'Rumpf', 'calf' => 'Waden', 'plyo_lower' => 'Sprünge', 'plyo_upper' => 'Explosiv Oberkörper', 'carry' => 'Tragen'];

    public static function lyftaId(string $name): ?int
    {
        if (!Aggregator::hasTable('d3_lyfta_exercises')) return null;
        $id = Db::value('SELECT id FROM d3_lyfta_exercises WHERE name = ?', [$name]);
        return $id !== null ? (int)$id : null;
    }

    /** Gemerkte Tausche auf einen neuen Plan anwenden (unbeliebte Übung → deine gewählte Alternative) */
    public static function applySwaps(array $session): array
    {
        $prefs = self::prefs();
        if (!$prefs['swaps'] && !$prefs['dislike']) return $session;
        $names = array_column($session, 'name');
        foreach ($session as &$it) {
            if (($it['block'] ?? '') !== 'uebung') continue;
            $new = null;
            foreach ($prefs['swaps'] as $old => $to) if (strcasecmp($old, $it['name']) === 0) $new = $to;
            if ($new === null && self::isDisliked($it['name'])) $new = self::alternatives($it['name'], $names, 1)[0]['name'] ?? null;
            if ($new && !in_array($new, $names, true)) {
                $it['detail'] = trim(($it['detail'] ?? '') . '');
                $it['swapped_from'] = $it['name'];
                $it['name'] = $new;
                $id = self::lyftaId($new);
                if ($id) $it['lyfta_id'] = $id; else { unset($it['lyfta_id']); $it['lyfta_name'] = $new; }
                $names[] = $new;
            }
        }
        unset($it);
        return $session;
    }

    public static function forPrompt(): array
    {
        $p = self::prefs();
        return array_filter(['dislike' => array_values(array_unique(array_merge($p['dislike'], Lyfta::available() ? Lyfta::dislikedForPrompt() : []))),
            'like' => $p['like'], 'swapped' => $p['swaps'] ?: null, 'equipment' => array_map(fn($e) => self::EQUIPMENT[$e], self::equipment()) ?: null]);
    }
}
