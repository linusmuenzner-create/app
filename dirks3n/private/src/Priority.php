<?php
declare(strict_types=1);

/**
 * Prioritäten (Profil → Prioritäten, per Ziehen sortierbar). Bei einer Überschneidung gewinnt der höhere Bereich.
 * Update 10: feinere Liste mit 8 Stufen. Schlaf, Essen und Wege sind keine Stufe, sondern feste Regeln (werden nie überplant).
 *
 * Was passiert mit dem Verlierer? Das entscheidet das Regelwerk in Scheduler.php:
 *  - automatisch geplante Blöcke (Training aus dem Plan, Lernen, Vereinsplan) werden verschoben, gekürzt oder – nur wenn
 *    nichts anderes geht – gestrichen bzw. als Vorschlag gezeigt; du siehst immer was und warum
 *  - deine eigenen Termine/Schichten/Importe werden nie automatisch bewegt
 */
final class Priority
{
    public const GROUPS = [
        'termine' => 'Termine',
        'arbeit' => 'Arbeit / Schicht',
        'verein' => 'Pflicht-Vereinsplan und Fußball',
        'kraft' => 'Krafttraining (Lyfta)',
        'lernen' => 'Lernen',
        'yoga' => 'Yoga / Mobility',
        'zusatz' => 'Zusatztraining',
        'habits' => 'Gewohnheiten',
    ];
    public const DEFAULT = ['termine', 'arbeit', 'verein', 'kraft', 'lernen', 'yoga', 'zusatz', 'habits'];
    /** alte Namen (bis Update 9) */
    private const ALIAS = ['training' => 'kraft'];
    /** Gruppen, die zum Training gehören */
    public const TRAINING = ['verein', 'kraft', 'yoga', 'zusatz'];

    public static function order(): array
    {
        $raw = array_map(fn($g) => self::ALIAS[$g] ?? $g, (array)Settings::get('priorities', []));
        $o = array_values(array_unique(array_filter($raw, fn($g) => isset(self::GROUPS[$g]))));
        // fehlende Gruppen an der Stelle einfügen, an der sie in der Standard-Reihenfolge stehen
        foreach (self::DEFAULT as $i => $g) {
            if (in_array($g, $o, true)) continue;
            $before = self::DEFAULT[$i - 1] ?? null;
            $pos = $before !== null && ($p = array_search($before, $o, true)) !== false ? $p + 1 : count($o);
            array_splice($o, $pos, 0, [$g]);
        }
        return $o;
    }

    public static function setOrder(array $order): array
    {
        $o = array_values(array_unique(array_filter(array_map(fn($g) => self::ALIAS[(string)$g] ?? (string)$g, $order), fn($g) => isset(self::GROUPS[$g]))));
        if (count($o) !== count(self::GROUPS)) throw new InvalidArgumentException('Bitte alle ' . count(self::GROUPS) . ' Bereiche in eine Reihenfolge bringen.');
        Settings::set('priorities', $o);
        return $o;
    }

    public static function rank(string $group): int
    {
        $group = self::ALIAS[$group] ?? $group;
        $i = array_search($group, self::order(), true);
        return $i === false ? 99 : (int)$i;
    }

    /** Hat $a Vorrang vor $b? */
    public static function outranks(string $a, string $b): bool
    {
        return self::rank($a) < self::rank($b);
    }

    /** Bereich eines Kalendereintrags */
    public static function groupOf(array $e): string
    {
        $cat = (string)($e['category'] ?? 'termin');
        $origin = (string)($e['origin'] ?? '');
        if ($cat === 'lernen' || $origin === 'study') return 'lernen';
        if ($cat === 'arbeit') return 'arbeit';
        if (in_array($cat, ['football_match', 'football_training'], true)) return 'verein';
        if ($origin === 'duty') return str_starts_with((string)($e['title'] ?? ''), 'Pflicht') ? 'verein' : 'kraft';
        if ($origin === 'plan') {
            if ($cat === 'yoga') return 'yoga';
            return preg_match('/^(Kraft|Calisthenics)\b/u', (string)($e['title'] ?? '')) ? 'kraft' : 'zusatz';
        }
        return 'termine'; // eigene Termine (auch eigene Sport-Termine) und Importe
    }

    /** Wird nie automatisch bewegt: „fix“, Importe, Vereinsplan-Pflicht, Fußball (Mannschaft) */
    public static function isFixed(array $e): bool
    {
        return !empty($e['fixed']) || in_array($e['origin'] ?? '', ['ics', 'duty'], true)
            || in_array($e['category'] ?? '', ['football_match', 'football_training'], true);
    }

    /** Darf das Regelwerk diesen Block verschieben? Nur automatisch geplante Blöcke, nie deine eigenen Termine. */
    public static function isMovable(array $e): bool
    {
        return in_array($e['origin'] ?? '', ['plan', 'study', 'duty'], true) && empty($e['fixed']);
    }
}
