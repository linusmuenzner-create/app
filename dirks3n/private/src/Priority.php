<?php
declare(strict_types=1);

/**
 * Phase 2: Reihenfolge der Bereiche (Einstellungen → Prioritäten). Bei Überschneidung gewinnt der höhere.
 * Der niedrigere wird – wenn er automatisch geplant ist – gekürzt (Lernen min. 25 min), in die nächste Lücke am selben Tag,
 * auf den nächsten passenden Tag verschoben oder als Konflikt gemeldet. Einträge mit „fix“ werden nie bewegt.
 * Eigene Termine/Schichten werden nie automatisch verschoben – überschneidet sich etwas damit, steht es in „Konflikte“.
 */
final class Priority
{
    public const GROUPS = ['termine' => 'Termine', 'lernen' => 'Lernen', 'training' => 'Training', 'arbeit' => 'Arbeit'];
    public const DEFAULT = ['termine', 'arbeit', 'training', 'lernen'];

    public static function order(): array
    {
        $o = array_values(array_filter((array)Settings::get('priorities', []), fn($g) => isset(self::GROUPS[$g])));
        foreach (self::DEFAULT as $g) if (!in_array($g, $o, true)) $o[] = $g;
        return array_values(array_unique($o));
    }

    public static function setOrder(array $order): array
    {
        $o = array_values(array_unique(array_filter(array_map('strval', $order), fn($g) => isset(self::GROUPS[$g]))));
        if (count($o) !== count(self::GROUPS)) throw new InvalidArgumentException('Bitte alle vier Bereiche in eine Reihenfolge bringen.');
        Settings::set('priorities', $o);
        return $o;
    }

    public static function rank(string $group): int
    {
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
        if ($cat === 'lernen' || ($e['origin'] ?? '') === 'study') return 'lernen';
        if ($cat === 'arbeit') return 'arbeit';
        if (in_array($e['origin'] ?? '', ['plan', 'duty'], true) || in_array($cat, ['sport', 'yoga', 'football_match', 'football_training'], true)) return 'training';
        return 'termine';
    }

    /** Wird nie automatisch bewegt: „fix“, Importe, Vereinsplan-Pflicht, Fußball (Mannschaft) */
    public static function isFixed(array $e): bool
    {
        return !empty($e['fixed']) || in_array($e['origin'] ?? '', ['ics', 'duty'], true)
            || in_array($e['category'] ?? '', ['football_match', 'football_training'], true);
    }
}
