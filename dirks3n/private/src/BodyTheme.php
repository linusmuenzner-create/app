<?php
/**
 * Update 16: Körper-Tab – Themenseiten (Training, Erholung, Lernen, Schlaf, Verlauf).
 * Je Kennzahl: Zeitraum, Vergleich mit dem Vorzeitraum, Normalbereich (Baseline), Tagesreihe mit Lücken (null), Quelle.
 * Rechnet über Explore::metric; nichts wird aufgefüllt. Körperzusammensetzung nur Gewicht und Körperfett.
 */
declare(strict_types=1);

final class BodyTheme
{
    public const THEMES = [
        'training' => ['title' => 'Training', 'intro' => 'Wie viel und wie hart du trainierst.', 'keys' => ['training_min', 'training_load', 'run_km', 'strength_min', 'acwr', 'vo2max'],
            'links' => [['#/training/last', 'Belastung & Erholung'], ['#/training/laeufe', 'Läufe'], ['#/training/kraft', 'Kraft']]],
        'erholung' => ['title' => 'Erholung', 'intro' => 'Bereitschaft, HRV, Ruhepuls, Body Battery und Stress.', 'keys' => ['readiness', 'hrv', 'resting_hr', 'bb_start', 'body_battery', 'stress'],
            'links' => [['#/training/bereitschaft', 'Bereitschaft im Detail'], ['#/training/last', 'Belastung & Erholung']]],
        'lernen' => ['title' => 'Lernen', 'intro' => 'Lernzeit und Lernquote neben deinen Körperwerten.', 'keys' => ['learn_min', 'learn_pct'],
            'links' => [['#/lernen', 'Lernen öffnen'], ['#/koerper/zusammenhaenge', 'Zusammenhänge mit Schlaf und Training']]],
        'schlaf' => ['title' => 'Schlaf', 'intro' => 'Dauer, Qualität und Phasen.', 'keys' => ['sleep_min', 'sleep_score', 'sleep_deep_min', 'sleep_rem_min', 'sleep_awake_min', 'sleep_debt_min'],
            'links' => [['#/koerper/m/sleep_bedtime', 'Einschlafzeit'], ['#/koerper/m/sleep_wake', 'Aufwachzeit']]],
        'verlauf' => ['title' => 'Verlauf', 'intro' => 'Langfristig: Gewicht, Körperfett, Fitness. Kein Ernährungs-Tracking für die Körperzusammensetzung.', 'keys' => ['weight', 'body_fat', 'vo2max', 'resting_hr', 'steps'],
            'links' => [['#/ziele', 'Ziele: Gewicht und Körperfett'], ['#/koerper/werte', 'Alle Werte'], ['#/statistik', 'Alte Statistik']]],
    ];

    public static function view(string $theme, string $range = 'monat', ?string $end = null): array
    {
        $t = self::THEMES[$theme] ?? null;
        if (!$t) throw new InvalidArgumentException('Unbekannte Seite');
        $range = in_array($range, ['woche', 'monat', '3monate', 'jahr', 'alles'], true) ? $range : 'monat';
        $out = [];
        foreach ($t['keys'] as $k) {
            if (!Metrics::get($k)) continue;
            $m = Explore::metric($k, $range, $end);
            unset($m['list'], $m['by'], $m['affects']);
            $out[] = $m;
        }
        return ['theme' => $theme, 'title' => $t['title'], 'intro' => $t['intro'], 'range' => $range, 'links' => $t['links'], 'metrics' => $out];
    }
}
