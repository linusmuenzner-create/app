<?php
declare(strict_types=1);

/**
 * Neuer Lernbereich für den TMSnat – Grunddaten (Format, Ziel, Fehler aus dem Einstufungstest).
 *
 * Grundsatz Kosten: Der Lernbereich ruft KEINE bezahlte KI auf. Alles läuft regelbasiert in PHP;
 * wo KI hilft, geht das über deinen eigenen Claude-Chat (Prompt kopieren, JSON zurück einfügen).
 */
final class Tms
{
    /**
     * TMSnat-Format in der Reihenfolge am Testtag.
     * key => [Name, Kurzname, Aufgaben, Minuten]
     */
    public const SUBTESTS = [
        'nw'  => ['Naturwissenschaften', 'Nat', 40, 60.0],
        'mng' => ['Medizinisch-naturwissenschaftliches Grundverständnis', 'MedNat', 20, 50.0],
        'qfp' => ['Quantitative und formale Probleme', 'Quanti', 20, 50.0],
        'fl'  => ['Fakten lernen', 'FL', 20, 13.0],   // 6 min einprägen + 7 min Wiedergabe
        'tv'  => ['Textverständnis', 'TV', 20, 50.0],
        'dt'  => ['Diagramme und Tabellen', 'DiaTab', 20, 50.0],
        'aps' => ['Arithmetisches Problemlösen', 'AP', 16, 25.0],
    ];
    public const TOTAL_TASKS = 156;
    public const TEST_DATE = '2027-05-08';
    public const CAUSES = ['wissen' => 'Wissenslücke', 'rechnen' => 'Rechenfehler', 'verstaendnis' => 'Aufgabe falsch verstanden',
        'zeit' => 'Zeit', 'fluechtigkeit' => 'Flüchtigkeit', 'taktik' => 'Falsche Strategie'];

    public static function subtestName(string $k): string
    {
        return self::SUBTESTS[$k][0] ?? 'Allgemein';
    }

    /** Prozent → Punkte von 156 */
    public static function pctToPoints(float $pct): int
    {
        return (int)round(self::TOTAL_TASKS * $pct / 100);
    }

    /** Ziel und Testtag (Einstellungen-Schlüssel 'tms') */
    public static function profile(): array
    {
        $p = (array)Settings::get('tms', []);
        $p += ['test_date' => self::TEST_DATE, 'target_pct' => 85, 'plan_start' => '2026-12-14'];
        $p['plan_start'] = '2026-12-14';
        $p['target_correct'] = self::pctToPoints((float)$p['target_pct']);
        return $p;
    }

    public static function saveProfile(array $in): array
    {
        $p = (array)Settings::get('tms', []);
        if (isset($in['target_pct']) && $in['target_pct'] !== '') $p['target_pct'] = max(10, min(100, (int)$in['target_pct']));
        if (isset($in['test_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in['test_date'])) $p['test_date'] = $in['test_date'];
        Settings::set('tms', $p);
        TmsPlan::markDirty('Ziel geändert');
        return self::profile();
    }

    /** Gelernte Minuten an einem Tag (für die Gewohnheit „Gelernt (TMSnat)“) – kommt mit dem Lernplan (Phase 5) */
    public static function minutesOn(string $day): float
    {
        return TmsPlan::minutesOn($day);
    }

    // ------------------------------------------------------------------ Fehler (vorerst nur aus dem Einstufungstest)

    public static function addMistake(string $source, ?int $runId, string $code, string $subtest, string $topic, string $cause, string $note): void
    {
        Db::run('INSERT INTO d3_tms_mistakes (source, run_id, task_code, subtest, topic, cause, note) VALUES (?,?,?,?,?,?,?)',
            [$source, $runId, mb_substr($code, 0, 20), mb_substr($subtest, 0, 5), mb_substr($topic, 0, 120), mb_substr($cause, 0, 14), mb_substr($note, 0, 300)]);
    }

    public static function setMistakeCause(int $runId, string $code, string $cause): void
    {
        if (!Aggregator::hasTable('d3_tms_mistakes')) return;
        Db::run("UPDATE d3_tms_mistakes SET cause = ? WHERE source = 'einstufung' AND run_id = ? AND task_code = ?", [$cause, $runId, $code]);
    }

    public static function mistakes(): array
    {
        if (!Aggregator::hasTable('d3_tms_mistakes')) return [];
        return array_map(fn($r) => $r + ['subtest_name' => self::subtestName((string)$r['subtest']), 'cause_name' => self::CAUSES[$r['cause']] ?? $r['cause']],
            Db::all('SELECT id, source, run_id, task_code, subtest, topic, cause, note, created_at FROM d3_tms_mistakes ORDER BY created_at DESC, id DESC LIMIT 300'));
    }
}
