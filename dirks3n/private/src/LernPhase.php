<?php
declare(strict_types=1);

/**
 * Update 17 Lernphase: neuer Gesamt-Lernplan ab Mo 4.1.2027 (ersetzt den bisherigen Plan), lernfreie Woche 31.12.–3.1.
 *
 * Ablauf (nichts geschieht ohne dich):
 *  1. Vorschau: Liste „gelöscht / ersetzt / bleibt“ und der neue Plan – gerechnet in einer Transaktion, die danach zurückgerollt wird.
 *  2. Übernehmen (nur mit Bestätigung): Sicherung, Schnappschuss des alten Plans, Einträge „Lernfreie Woche“, Start auf den Stichtag, neu verteilen.
 *  3. Bis du den neuen Plan bestätigst: „Alten Plan wiederherstellen“ (aus dem Schnappschuss, Erledigtes bleibt erledigt).
 *  4. Ohne Übernahme gelten die neuen Regeln ab dem Stichtag automatisch (nur Einstellungen; Erledigtes und Selbstgesetztes bleibt).
 * Der neue Plan ist eine neue Version desselben Planobjekts mit denselben Einheiten- und Teil-IDs; der alte bleibt archiviert sichtbar.
 */
final class LernPhase
{
    /** Nur für Tests (laufen in einer Transaktion, die zurückgerollt wird) */
    public static bool $noBackup = false;
    private static ?array $latest = null;
    private static bool $loaded = false;

    public static function available(): bool
    {
        return NwPlan::available() && Aggregator::hasTable('d3_nw_switch');
    }

    public static function reset(): void
    {
        self::$loaded = false; self::$latest = null;
    }

    public static function latest(): ?array
    {
        if (self::$loaded) return self::$latest;
        self::$loaded = true;
        return self::$latest = self::available() ? Db::one('SELECT * FROM d3_nw_switch ORDER BY id DESC LIMIT 1') : null;
    }

    /** Ist der Planwechsel übernommen (oder am Stichtag automatisch aktiv geworden)? */
    public static function applied(): bool
    {
        $l = self::latest();
        return $l !== null && in_array($l['state'], ['aktiv', 'bestaetigt', 'auto'], true);
    }

    private static function fmt(string $d): string
    {
        return (new DateTimeImmutable($d))->format('j.n.');
    }

    private static function wd(string $d): string
    {
        return ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int)(new DateTimeImmutable($d))->format('N') - 1];
    }

    private static function clearFrom(array $s): string
    {
        return !empty($s['pause_from']) && $s['pause_from'] > today() ? $s['pause_from'] : today();
    }

    public static function status(): array
    {
        $s = NwPlan::settings();
        $l = self::latest();
        $state = $l['state'] ?? 'offen';
        $auto = today() >= $s['switch_day'];
        return ['state' => $state, 'switch_day' => $s['switch_day'], 'pause_from' => $s['pause_from'], 'pause_to' => $s['pause_to'], 'today' => today(),
            'applied' => self::applied(), 'auto' => $auto, 'can_apply' => self::available() && NwPlan::imported() && !self::applied(),
            'can_rollback' => in_array($state, ['aktiv', 'auto'], true), 'can_confirm' => in_array($state, ['aktiv', 'auto'], true),
            'applied_at' => $l['applied_at'] ?? null, 'confirmed_at' => $l['confirmed_at'] ?? null, 'restored_at' => $l['restored_at'] ?? null,
            'old_version_id' => isset($l['old_version_id']) ? (int)$l['old_version_id'] : null, 'new_version_id' => isset($l['new_version_id']) ? (int)$l['new_version_id'] : null,
            'text' => match ($state) {
                'aktiv' => 'Neuer Plan übernommen am ' . self::fmt((string)$l['applied_at']) . ' um ' . substr((string)$l['applied_at'], 11, 5) . ' Uhr. Du kannst den alten Plan noch wiederherstellen, bis du den neuen bestätigst.',
                'auto' => 'Der neue Plan ist seit dem Stichtag ' . self::fmt($s['switch_day']) . ' automatisch aktiv. Bitte einmal ansehen und bestätigen.',
                'bestaetigt' => 'Neuer Plan bestätigt am ' . self::fmt((string)$l['confirmed_at']) . ' um ' . substr((string)$l['confirmed_at'], 11, 5) . ' Uhr. Der alte Plan ist archiviert (Plan-Version ' . ($l['old_version_id'] ?? '–') . ').',
                'zurueck' => 'Alter Plan wiederhergestellt am ' . self::fmt((string)$l['restored_at']) . ' um ' . substr((string)$l['restored_at'], 11, 5) . ' Uhr. Der neue Plan wird am Stichtag ' . self::fmt($s['switch_day']) . ' trotzdem automatisch aktiv, wenn du ihn vorher nicht übernimmst.',
                default => 'Der neue Plan ab ' . self::fmt($s['switch_day']) . ' ist bereit. Sieh dir die Vorschau an und übernimm ihn – oder er wird am Stichtag automatisch aktiv.',
            }];
    }

    // ------------------------------------------------------------------ Vorschau

    /** Liste „gelöscht / ersetzt / bleibt“ (liest nur) */
    public static function previewList(): array
    {
        $s = NwPlan::settings();
        $from = self::clearFrom($s);
        $out = ['geloescht' => [], 'ersetzt' => [], 'bleibt' => []];
        foreach (Db::all("SELECT id, day, start_time, minutes, kind, title, status, fix FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\_%' ORDER BY day, start_time, id", [today()]) as $x) {
            $e = ['id' => (int)$x['id'], 'day' => $x['day'], 'time' => $x['start_time'] ? substr($x['start_time'], 0, 5) : null, 'minutes' => (int)$x['minutes'], 'title' => $x['title'], 'kind' => $x['kind']];
            if ($x['status'] !== 'geplant') { $out['bleibt'][] = $e + ['why' => $x['status'] === 'erledigt' ? 'erledigt' : 'im Rückstand']; continue; }
            if ((int)$x['fix'] === 1) { $out['bleibt'][] = $e + ['why' => 'von dir gesetzt']; continue; }
            if ($x['day'] < $from) { $out['bleibt'][] = $e + ['why' => 'heute, bleibt bis erledigt']; continue; }
            if ($x['day'] < $s['switch_day']) $out['geloescht'][] = $e + ['why' => NwPlan::isPause($x['day']) ? 'Lernfreie Woche' : 'vor dem neuen Plan'];
            else $out['ersetzt'][] = $e + ['why' => 'wird neu verteilt'];
        }
        // feste Termine, Training, Vereinsplan: bleiben unverändert
        $other = Db::all("SELECT origin, COUNT(*) n FROM d3_calendar_events WHERE origin <> 'study' AND start_at >= ? AND start_at < ? GROUP BY origin", [$from . ' 00:00:00', $s['exam'] . ' 23:59:59']);
        $duty = Aggregator::hasTable('d3_duty_units') ? (int)Db::value('SELECT COUNT(*) FROM d3_duty_units WHERE day >= ? AND day <= ?', [$from, $s['exam']]) : 0;
        $originName = ['manual' => 'eigene Termine', 'ics' => 'Kalender-Abo', 'plan' => 'Trainingsplan', 'coach' => 'Coach', 'google' => 'Google', 'club' => 'Vereinsplan'];
        $kept = array_map(fn($r) => ['what' => $originName[$r['origin']] ?? $r['origin'], 'n' => (int)$r['n']], $other);
        if ($duty) $kept[] = ['what' => 'Pflicht-Einheiten (Vereinsplan, Fußball)', 'n' => $duty];
        $min = fn(array $l) => array_sum(array_column($l, 'minutes'));
        return ['from' => $from, 'switch_day' => $s['switch_day'], 'pause' => [$s['pause_from'], $s['pause_to']],
            'counts' => ['geloescht' => count($out['geloescht']), 'ersetzt' => count($out['ersetzt']), 'bleibt' => count($out['bleibt'])],
            'minutes' => ['geloescht' => $min($out['geloescht']), 'ersetzt' => $min($out['ersetzt'])],
            'lists' => array_map(fn($l) => array_slice($l, 0, 300), $out), 'kept_other' => $kept,
            'free_days_new' => array_values(array_filter(self::pauseDays($s), fn($d) => !NwPlan::isFree($d)))];
    }

    private static function pauseDays(array $s): array
    {
        $out = [];
        if (empty($s['pause_from'])) return $out;
        for ($d = new DateTimeImmutable($s['pause_from']); $d->format('Y-m-d') <= $s['pause_to']; $d = $d->modify('+1 day')) $out[] = $d->format('Y-m-d');
        return $out;
    }

    /**
     * Vorschau des neuen Plans: der Wechsel wird in einer Transaktion gerechnet und danach komplett zurückgerollt.
     * Rückgabe: Liste, Wochenübersicht, Planprüfung und Machbarkeit des neuen Plans.
     */
    /** Daten für die Plan-Ansicht. Vor dem Übernehmen: Wochen, Machbarkeit und Phasen aus der Vorschau (nichts wird geändert). */
    public static function plan17(): array
    {
        $pv = null;
        if (self::available() && !self::applied() && NwPlan::imported()) { try { $pv = self::preview()['plan'] ?? null; } catch (Throwable $e) { app_log('Plan-Vorschau: ' . $e->getMessage()); } }
        return ['is_preview' => $pv !== null, 'weeks' => $pv['weeks'] ?? self::weekOverview(), 'feasibility' => $pv['feasibility'] ?? self::feasibility(), 'phases' => $pv['phases']['phases'] ?? NwPlan::phases()['phases'],
            'rating' => (object)(NwPlan::settings()['subtest_rating'] ?? []), 'status' => self::status(), 'invariants' => $pv['invariants'] ?? self::invariants(), 'versions' => NwPlan::versions(30), 'probes' => Probetest::overview()];
    }

    public static function preview(): array
    {
        if (!NwPlan::imported()) throw new InvalidArgumentException('Noch kein Lernplan importiert.');
        $list = self::previewList();
        if (self::applied()) return ['list' => $list, 'plan' => null, 'status' => self::status(), 'note' => 'Der neue Plan ist schon übernommen.'];
        Db::begin();
        try {
            self::applyCore('Vorschau');
            $plan = ['weeks' => self::weekOverview(), 'check' => NwPlan::check(false), 'feasibility' => self::feasibility(), 'phases' => NwPlan::phases(), 'invariants' => self::invariants()];
        } finally {
            Db::rollBack();
            Settings::flush(); NwPlan::resetCache(); self::reset();
        }
        return ['list' => $list, 'plan' => $plan, 'status' => self::status()];
    }

    // ------------------------------------------------------------------ Übernehmen, Wiederherstellen, Bestätigen

    /** Planwechsel übernehmen – nur mit ausdrücklicher Bestätigung */
    public static function apply(bool $confirm): array
    {
        if (!$confirm) throw new InvalidArgumentException('Bitte die Vorschau bestätigen.');
        if (self::applied()) throw new InvalidArgumentException('Der neue Plan ist schon übernommen.');
        if (!NwPlan::imported()) throw new InvalidArgumentException('Noch kein Lernplan importiert.');
        if (!self::$noBackup) try { Backup::create('vor-planwechsel'); } catch (Throwable $e) { throw new RuntimeException('Sicherung fehlgeschlagen – ohne Sicherung kein Planwechsel: ' . $e->getMessage()); }
        $list = self::previewList();
        Db::begin();
        try {
            $r = self::applyCore('aktiv', $list);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack(); Settings::flush(); NwPlan::resetCache(); self::reset();
            throw $e;
        }
        app_log('Planwechsel übernommen: ' . $list['counts']['geloescht'] . ' gelöscht, ' . $list['counts']['ersetzt'] . ' ersetzt, ' . $list['counts']['bleibt'] . ' bleiben');
        return ['status' => self::status(), 'generate' => $r, 'check' => Settings::get('nw_check_last', null)];
    }

    /** Kern des Wechsels (läuft immer in einer Transaktion des Aufrufers) */
    private static function applyCore(string $state, ?array $list = null): array
    {
        $s = NwPlan::settings();
        $from = self::clearFrom($s);
        $sess = Db::all("SELECT * FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\_%'", [$from]);
        $ids = array_map(fn($x) => (int)$x['id'], $sess);
        $cal = $ids ? Db::all("SELECT * FROM d3_calendar_events WHERE origin = 'study' AND uid IN ('" . implode("','", array_map(fn($i) => 'tms-' . $i, $ids)) . "')") : [];
        $plan = Db::all('SELECT * FROM d3_nw_plan WHERE day >= ?', [$from]);
        $free = [];
        foreach (self::pauseDays($s) as $d) $free[$d] = Db::one('SELECT * FROM d3_free_days WHERE day = ?', [$d]);
        $oldVersion = Aggregator::hasTable('d3_nw_plan_versions') ? Db::value('SELECT MAX(id) FROM d3_nw_plan_versions') : null;
        $snap = ['from' => $from, 'sessions' => $sess, 'calendar' => $cal, 'plan' => $plan, 'free' => $free, 'settings_nw' => Settings::get('nw', null), 'nw_last' => Settings::get('nw_last', null),
            'tms_conflicts' => Settings::get('tms_conflicts', null)];
        // lernfreie Woche als freie Tage (bestehende Feiertage bleiben, wie sie heißen)
        foreach (self::pauseDays($s) as $d) {
            if ($free[$d] === null) Db::run("INSERT INTO d3_free_days (day, reason, kind, free) VALUES (?, 'Lernfreie Woche', 'eigen', 1)", [$d]);
            elseif (!(int)$free[$d]['free']) Db::run('UPDATE d3_free_days SET free = 1 WHERE day = ?', [$d]);
        }
        NwPlan::resetCache();
        $st = (array)Settings::get('nw', []);
        $st['start'] = max((string)($st['start'] ?? $s['start']), $s['switch_day']);
        $st['reserve_days'] = 0;   // statt ganzer Reserve-Samstage: Pufferblock jede Woche
        Settings::set('nw', $st);
        Db::run('INSERT INTO d3_nw_switch (state, switch_day, pause_from, pause_to, old_version_id, snapshot_json, preview_json, applied_at, note) VALUES (?,?,?,?,?,?,?,NOW(),?)',
            [$state === 'Vorschau' ? 'aktiv' : $state, $s['switch_day'], $s['pause_from'], $s['pause_to'], $oldVersion, json_encode($snap, JSON_UNESCAPED_UNICODE),
                $list ? json_encode($list['counts'] + ['minutes' => $list['minutes']], JSON_UNESCAPED_UNICODE) : null, $state === 'auto' ? 'automatisch am Stichtag' : '']);
        $sid = (int)Db::pdo()->lastInsertId();
        self::reset();
        $r = ['sessions' => 0];
        if ($state !== 'auto') {
            NwPlan::$fresh = true;
            try { $r = NwPlan::generate('Planwechsel: neue Lernphase ab ' . self::fmt($s['switch_day']) . ' (lernfreie Woche ' . self::fmt($s['pause_from']) . '–' . self::fmt($s['pause_to']) . ')'); }
            finally { NwPlan::$fresh = false; }
        } else TmsPlan::markDirty('Neuer Plan am Stichtag automatisch aktiv');
        $newVersion = Aggregator::hasTable('d3_nw_plan_versions') ? Db::value('SELECT MAX(id) FROM d3_nw_plan_versions') : null;
        Db::run('UPDATE d3_nw_switch SET new_version_id = ? WHERE id = ?', [$newVersion !== $oldVersion ? $newVersion : null, $sid]);
        self::reset();
        return $r;
    }

    /** Am Stichtag: neue Regeln automatisch aktiv (ohne Löschen über die normale Neuverteilung hinaus) */
    public static function autoActivate(): ?array
    {
        if (!self::available() || !NwPlan::enabled() || !NwPlan::imported()) return null;
        $s = NwPlan::settings();
        if (today() < $s['switch_day'] || self::applied()) return null;
        $l = self::latest();
        if ($l && $l['state'] === 'bestaetigt') return null;
        Db::begin();
        try { self::applyCore('auto'); Db::commit(); }
        catch (Throwable $e) { Db::rollBack(); Settings::flush(); app_log('Planwechsel automatisch: ' . $e->getMessage()); return null; }
        app_log('Planwechsel am Stichtag automatisch aktiv');
        return self::status();
    }

    /** Alten Plan wiederherstellen (bis zur Bestätigung des neuen). Erledigtes bleibt erledigt. */
    public static function rollback(): array
    {
        $l = self::latest();
        if (!$l || !in_array($l['state'], ['aktiv', 'auto'], true)) throw new InvalidArgumentException('Es gibt keinen Planwechsel, der sich zurücknehmen lässt (schon bestätigt oder nie übernommen).');
        if (!self::$noBackup) try { Backup::create('vor-plan-wiederherstellen'); } catch (Throwable $e) { throw new RuntimeException('Sicherung fehlgeschlagen – ohne Sicherung keine Wiederherstellung: ' . $e->getMessage()); }
        $snap = (array)json_decode((string)$l['snapshot_json'], true);
        $from = (string)($snap['from'] ?? today());
        $restored = ['sessions' => 0, 'plan' => 0, 'calendar' => 0];
        Db::begin();
        try {
            // 1) neue, noch nicht begonnene Blöcke und Planzeilen ab dem Wechsel entfernen (Erledigtes und Selbstgesetztes bleibt)
            Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study' AND uid IN (SELECT CONCAT('tms-', id) FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0)", [$from]);
            Db::run("DELETE FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\_%' AND status = 'geplant' AND fix = 0", [$from]);
            Db::run("DELETE FROM d3_nw_plan WHERE day >= ? AND status = 'geplant'", [$from]);
            // 2) alte Einträge mit ihren alten IDs zurückschreiben (nur, was es nicht mehr gibt)
            $ins = function (string $table, array $row): bool {
                if (Db::value("SELECT COUNT(*) FROM `$table` WHERE id = ?", [$row['id']])) return false;
                $cols = array_values(array_filter(array_keys($row), fn($c) => Migrate::hasColumn($table, $c)));
                Db::run("INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_map(fn($c) => $row[$c], $cols));
                return true;
            };
            foreach ((array)($snap['sessions'] ?? []) as $r) if ($ins('d3_tms_sessions', $r)) $restored['sessions']++;
            foreach ((array)($snap['plan'] ?? []) as $r) if ($ins('d3_nw_plan', $r)) $restored['plan']++;
            foreach ((array)($snap['calendar'] ?? []) as $r) if ($ins('d3_calendar_events', $r)) $restored['calendar']++;
            // 3) freie Tage und Einstellungen wie vorher
            foreach ((array)($snap['free'] ?? []) as $d => $f) {
                if ($f === null) Db::run("DELETE FROM d3_free_days WHERE day = ? AND kind = 'eigen' AND reason = 'Lernfreie Woche'", [$d]);
                else Db::run('UPDATE d3_free_days SET free = ? WHERE day = ?', [(int)$f['free'], $d]);
            }
            Settings::set('nw', $snap['settings_nw'] ?? []);
            Settings::set('nw_last', $snap['nw_last'] ?? null);
            Settings::set('tms_conflicts', $snap['tms_conflicts'] ?? null);
            Settings::set('tms_dirty', null);
            Settings::set('tms_regen_day', today());
            Settings::set('nw_done_snap', null);
            Db::run("UPDATE d3_nw_switch SET state = 'zurueck', restored_at = NOW() WHERE id = ?", [$l['id']]);
            NwPlan::resetCache(); self::reset();
            $v = NwPlan::partsReady() ? NwPlan::saveVersion('Alter Plan wiederhergestellt (Planwechsel zurückgenommen)', (string)(($snap['settings_nw']['start'] ?? null) ?: NwPlan::settings()['start'])) : null;
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack(); Settings::flush(); NwPlan::resetCache(); self::reset();
            throw $e;
        }
        app_log('Planwechsel zurückgenommen: ' . json_encode($restored));
        return ['status' => self::status(), 'restored' => $restored, 'version' => $v ?? null];
    }

    /** Neuen Plan bestätigen: danach gibt es kein „Alten Plan wiederherstellen“ mehr (der alte bleibt archiviert sichtbar) */
    public static function confirm(): array
    {
        $l = self::latest();
        if (!$l || !in_array($l['state'], ['aktiv', 'auto'], true)) throw new InvalidArgumentException('Es gibt keinen offenen Planwechsel zum Bestätigen.');
        Db::run("UPDATE d3_nw_switch SET state = 'bestaetigt', confirmed_at = NOW() WHERE id = ?", [$l['id']]);
        self::reset();
        app_log('Neuer Lernplan bestätigt');
        return ['status' => self::status()];
    }

    // ------------------------------------------------------------------ Übersichten

    /** Einfache Wochenübersicht vom Stichtag bis zum Testtag (aus dem gespeicherten Plan) */
    public static function weekOverview(): array
    {
        $s = NwPlan::settings();
        $probes = Probetest::days();
        $mon = (new DateTimeImmutable($s['switch_day']))->modify('monday this week');
        $plan = [];
        foreach (Db::all("SELECT p.day, p.est_min, p.slot, u.subject_id, s.name subject FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_subjects s ON s.id = u.subject_id WHERE p.day >= ? AND p.status IN ('geplant','erledigt')", [$s['switch_day']]) as $r) $plan[$r['day']][] = $r;
        $sess = [];
        foreach (Db::all("SELECT day, kind, minutes FROM d3_tms_sessions WHERE day >= ? AND kind LIKE 'nw\\_%' AND status IN ('geplant','erledigt')", [$s['switch_day']]) as $r) $sess[$r['day']][] = $r;
        $weeks = [];
        for ($w = $mon; $w->format('Y-m-d') <= $s['exam']; $w = $w->modify('+7 days')) {
            $row = ['monday' => $w->format('Y-m-d'), 'sunday' => $w->modify('+6 days')->format('Y-m-d'), 'phase' => [], 'learn_days' => 0, 'free' => [], 'stoff_min' => 0, 'total_min' => 0,
                'subjects' => [], 'tests' => [], 'units' => 0, 'buffer_min' => 0];
            for ($i = 0; $i < 7; $i++) {
                $d = $w->modify("+$i days")->format('Y-m-d');
                if ($d < $s['switch_day'] || $d > $s['exam']) continue;
                $t = NwPlan::dayType($d);
                $ph = $d === $s['exam'] ? 'Test' : ($d > $s['end'] ? '3' : ($d === $s['end'] ? 'Abschlusstest' : (string)NwPlan::phaseOfDay($d)));
                if ($t !== 'frei' && !in_array($ph, $row['phase'], true)) $row['phase'][] = $ph;
                if ($t === 'frei') $row['free'][] = ['day' => $d, 'reason' => NwPlan::freeDays()[$d]['reason'] ?? 'frei'];
                if (in_array($t, ['lern', 'ueben'], true)) $row['learn_days']++;
                foreach ($plan[$d] ?? [] as $p) { $row['stoff_min'] += (int)$p['est_min']; $row['units']++; $row['subjects'][$p['subject']] = ($row['subjects'][$p['subject']] ?? 0) + (int)$p['est_min']; }
                foreach ($sess[$d] ?? [] as $x) {
                    if (!in_array($x['kind'], ['nw_sonntag', 'nw_final', 'nw_probe'], true)) $row['total_min'] += (int)$x['minutes'];
                    if ($x['kind'] === 'nw_puffer') $row['buffer_min'] += (int)$x['minutes'];
                }
                if (isset($probes[$d])) $row['tests'][] = ['day' => $d, 'kind' => 'probe', 'text' => 'Probetest ' . ['halb' => 'NW halbe Länge', 'teil' => 'Teilsimulation', 'voll' => 'volle Länge'][$probes[$d]]];
                if ($t === 'sonntag' && !isset($probes[$d]) && $d >= $s['pensum_from']) $row['tests'][] = ['day' => $d, 'kind' => 'sonntag', 'text' => 'Sonntagstest 60 min'];
                if ($t === 'sonntag' && isset($probes[$d]) && $d <= $s['end']) $row['tests'][] = ['day' => $d, 'kind' => 'sonntag', 'text' => 'Sonntagstest 60 min'];
                if ($t === 'final') $row['tests'][] = ['day' => $d, 'kind' => 'final', 'text' => 'Großer Abschlusstest NW'];
                if ($d === $s['exam']) $row['tests'][] = ['day' => $d, 'kind' => 'pruefung', 'text' => 'TMSnat'];
            }
            $row['light'] = $row['monday'] >= (new DateTimeImmutable($s['light_from']))->modify('monday this week')->format('Y-m-d');
            arsort($row['subjects']);
            $weeks[] = $row;
        }
        return $weeks;
    }

    /**
     * Ehrliche Machbarkeit: offener Stoff (Minuten) gegen deine verfügbare Stoffzeit je Phase (deine Tageszeit, gedeckelt auf 150 min,
     * abzüglich 20-min-Test, Untertest-Anteil und Puffer). Ab 10 % Abweichung: Optionen – die App entscheidet nie allein.
     */
    public static function feasibility(): array
    {
        if (!NwPlan::imported()) return ['ready' => false, 'text' => 'Noch kein Lernplan importiert.'];
        $s = NwPlan::settings();
        $from = max(today(), $s['start']);
        $open = NwPlan::partsReady() ? NwPlan::openParts() : NwPlan::pieces(NwPlan::units(), 100000);
        $need = [1 => 0.0, 2 => 0.0];
        foreach ($open as $p) $need[max(1, NwPlan::phaseOfUnit($p['unit']))] += $p['est'];
        // offene Chemie nach Phase 1 zählt zu Phase 2
        if ($from > $s['phase1_end']) { $need[2] += $need[1]; $need[1] = 0.0; }
        $phases = [];
        foreach ([1 => [$s['start'], $s['phase1_end']], 2 => [(new DateTimeImmutable($s['phase1_end']))->modify('+1 day')->format('Y-m-d'), NwPlan::lastNewDay()]] as $no => [$a, $b]) {
            $days = array_values(array_filter(NwPlan::learnDaysBetween(max($from, $a), $b), fn($d) => $d >= $a));
            $avail = 0; foreach ($days as $d) $avail += NwPlan::contentCap($d);
            $n = $need[$no];
            $dev = $avail > 0 ? ($n - $avail) / $avail : ($n > 0 ? INF : 0.0);
            $phases[] = ['no' => $no, 'from' => $a, 'to' => $b, 'learn_days' => count($days), 'need_min' => (int)round($n), 'avail_min' => $avail,
                'per_day_need' => count($days) ? (int)round($n / count($days)) : null, 'per_day_avail' => count($days) ? (int)round($avail / count($days)) : null,
                'deviation_pct' => is_finite($dev) ? (int)round(100 * $dev) : null, 'status' => $n <= 0 ? 'fertig' : (!is_finite($dev) ? 'rot' : ($dev > 0.10 ? 'rot' : ($dev > 0 ? 'gelb' : 'gruen')))];
        }
        $worst = null; foreach ($phases as $p) if ($p['status'] === 'rot' || ($p['status'] === 'gelb' && !$worst)) $worst = $p;
        $options = [];
        if ($worst && $worst['status'] === 'rot') {
            $miss = $worst['need_min'] - $worst['avail_min'];
            $perDay = $worst['learn_days'] ? (int)ceil($miss / $worst['learn_days']) : null;
            $atCap = $worst['learn_days'] && count(array_filter(NwPlan::learnDaysBetween(max($from, $worst['from']), $worst['to']), fn($d) => NwPlan::availCapped($d) >= (int)$s['day_cap'])) === $worst['learn_days'];
            $options[] = ['key' => 'zeit', 'text' => $perDay ? "Mehr Zeit eintragen: etwa $perDay Min. mehr je Lerntag" . ($atCap ? ' – du bist aber schon an der Obergrenze von ' . $s['day_cap'] . ' Min. (nur mit deiner Bestätigung darüber)' : '') . '.' : 'Mehr Zeit eintragen.'];
            $freeIn = array_values(array_filter(array_keys(NwPlan::freeDays()), fn($d) => $d >= max($from, $worst['from']) && $d <= $worst['to'] && NwPlan::isFree($d) && (int)(new DateTimeImmutable($d))->format('N') !== 7));
            if ($freeIn) $options[] = ['key' => 'freitag', 'text' => 'Einen freien Tag zum Lerntag machen (' . implode(', ', array_map(fn($d) => self::fmt($d), $freeIn)) . ').'];
            $rel1 = array_filter($open, fn($p) => (int)($p['unit']['relevance'] ?? 2) === 1 && max(1, NwPlan::phaseOfUnit($p['unit'])) === $worst['no']);
            if ($rel1) $options[] = ['key' => 'kompakt', 'text' => count($rel1) . ' Teile mit Relevanz 1 (zusammen etwa ' . (int)round(array_sum(array_column($rel1, 'est'))) . ' Min.) im Kompaktmodus lernen – nur mit deiner Bestätigung je Unterkapitel.'];
            if ($worst['no'] === 1) $options[] = ['key' => 'grenze', 'text' => 'Phasengrenze verschieben: Chemie bis Sa 23.1. (dann wird Phase 2 kürzer).'];
            if ((int)$s['buffer_min'] > 30) $options[] = ['key' => 'puffer', 'text' => 'Puffer verkleinern (60 → 30 Min. je Woche). Dann fehlt Platz für Verpasstes.'];
        }
        $z = class_exists('Lern') ? Lern::zielnaehe() : ['ready' => false];
        $goal = Tms::profile();
        return ['ready' => true, 'phases' => $phases, 'status' => $worst['status'] ?? 'gruen', 'options' => $options,
            'text' => !$worst ? 'Der Plan passt in deine eingetragenen Zeiten.' : ($worst['status'] === 'gelb'
                ? 'Knapp: In Phase ' . $worst['no'] . ' fehlen etwa ' . max(0, $worst['need_min'] - $worst['avail_min']) . ' Min. (' . $worst['deviation_pct'] . ' %). Das fängt der Puffer meist auf.'
                : 'Ehrlich: In Phase ' . $worst['no'] . ' passt der Stoff mit deinen Zeiten nicht (' . $worst['need_min'] . ' Min. nötig, ' . $worst['avail_min'] . ' Min. verfügbar, ' . ($worst['deviation_pct'] ?? '–') . ' % zu viel). Wähle eine Option – die App entscheidet nicht allein.'),
            'goal' => ['target' => 'Prozentrang über 95', 'target_pct' => (int)$goal['target_pct'], 'zielnaehe' => $z,
                'text' => 'Ziel Prozentrang über 95: Die App kann nur schätzen, wie viel Prozent du richtig hast (' . (($z['ready'] ?? false) ? 'aktuell ' . $z['low'] . '–' . $z['high'] . ' % in NW' : 'noch zu wenig Daten') . '). Einen Prozentrang rechnet sie nicht aus.'],
            'assumptions' => 'Annahmen: ' . number_format(NwPlan::mppFor(), 1, ',', '') . ' Min. je Seite (dein Faktor, Start 4), Fach- und Relevanzfaktor, deine eingetragenen Tageszeiten (höchstens ' . $s['day_cap'] . ' Min.), 20-min-Test, ab ' . self::fmt($s['subtest_from']) . ' Untertest-Anteil ' . $s['subtest_min'] . ' Min., Puffer ' . $s['buffer_min'] . ' Min. je Woche.'];
    }

    /** Importplan: Für welche Unterkapitel brauchst du heute den JSON-Import (spätestens am Vortag des Lerntags) */
    public static function importPlan(?string $day = null): array
    {
        $day ??= today();
        if (!NwPlan::imported() || !Migrate::hasColumn('d3_nw_units', 'import_status')) return ['items' => [], 'text' => ''];
        // nächster Lerntag nach heute (übersprungen werden freie Tage und Sonntage)
        $next = null;
        for ($d = (new DateTimeImmutable($day))->modify('+1 day'), $g = 0; $g < 14; $d = $d->modify('+1 day'), $g++) {
            $x = $d->format('Y-m-d');
            if ((int)Db::value("SELECT COUNT(*) FROM d3_nw_plan WHERE day = ? AND status = 'geplant'", [$x])) { $next = $x; break; }
        }
        $days = array_values(array_filter([$day, $next]));
        if (!$days) return ['items' => [], 'text' => '', 'next_day' => null];
        $rows = Db::all("SELECT DISTINCT p.day, u.id, u.title, u.unit_nr, u.import_status, c.nr chapter_nr, s.name subject FROM d3_nw_plan p JOIN d3_nw_units u ON u.id = p.unit_id JOIN d3_nw_chapters c ON c.id = u.chapter_id JOIN d3_nw_subjects s ON s.id = u.subject_id
            WHERE p.day IN ('" . implode("','", $days) . "') AND p.status = 'geplant' AND COALESCE(u.import_status, 'offen') <> 'importiert' ORDER BY p.day, p.id");
        $items = []; $seen = [];
        foreach ($rows as $r) {
            if (isset($seen[$r['id']])) continue;
            $seen[$r['id']] = true;
            $items[] = ['unit_id' => (int)$r['id'], 'day' => $r['day'], 'late' => $r['day'] === $day, 'code' => trim((string)$r['chapter_nr']) . ($r['unit_nr'] !== null ? '.' . (int)$r['unit_nr'] : ''), 'title' => $r['title'], 'subject' => $r['subject']];
        }
        return ['items' => $items, 'next_day' => $next, 'text' => $items ? 'Importiere heute: ' . implode(', ', array_map(fn($i) => $i['subject'] . ' ' . $i['code'] . ' ' . $i['title'], array_slice($items, 0, 4))) . (count($items) > 4 ? ' …' : '') : ''];
    }

    /** Zusätze für „Heute“ im Lern-Tab */
    public static function homeExtras(): array
    {
        $s = NwPlan::settings();
        $t = today();
        $pause = NwPlan::isPause($t) && (self::applied() || $t >= $s['switch_day']);
        $out = ['switch' => self::available() ? self::status() : null, 'pause' => $pause ? ['from' => $s['pause_from'], 'to' => $s['pause_to'], 'switch_day' => $s['switch_day'],
            'text' => 'Lernfreie Woche bis ' . self::wd($s['pause_to']) . ' ' . self::fmt($s['pause_to']) . '. Keine Lernblöcke, keine Tests. Karten und Fragen sind freiwillig und zählen nicht für die Serie. Der neue Plan beginnt ' . self::wd($s['switch_day']) . ' ' . self::fmt($s['switch_day']) . '.'] : null];
        $out['import'] = self::importPlan($t);
        // erste Woche: einmal am Sa/So vor dem Stichtag als Vorschau gerechnet und gespeichert
        $prevSat = (new DateTimeImmutable($s['switch_day']))->modify('-2 days')->format('Y-m-d');
        if ($t >= $prevSat && $t < (new DateTimeImmutable($s['switch_day']))->modify('+6 days')->format('Y-m-d') && NwPlan::imported()) {
            $fw = Settings::get('nw_first_week', null);
            if (!$fw && $t < $s['switch_day']) { try { $w = NwPlan::week($s['switch_day']); $fw = ['at' => $t, 'monday' => $w['monday'], 'total' => $w['total'], 'text' => $w['text'], 'units' => array_slice($w['units'], 0, 20)]; Settings::set('nw_first_week', $fw); } catch (Throwable $e) { app_log('Erste Woche: ' . $e->getMessage()); } }
            $out['first_week'] = $fw;
        }
        // Montag-Warnung: Wochenpensum dieser Woche nicht festgelegt (ab dem ersten echten Sonntag mit Pensum)
        if ((int)(new DateTimeImmutable($t))->format('N') === 1 && $t > $s['pensum_from'] && $t <= NwPlan::lastNewDay() && Aggregator::hasTable('d3_nw_weeks')
            && !Db::value('SELECT accepted_at FROM d3_nw_weeks WHERE monday = ?', [$t])) $out['monday_warning'] = 'Für diese Woche ist noch kein Wochenpensum festgelegt. Der Plan nutzt deine Standardzeiten. Unter Plan → Wochenpensum kannst du es jetzt übernehmen.';
        $f = self::feasibility();
        if (($f['status'] ?? 'gruen') !== 'gruen') $out['honesty'] = ['status' => $f['status'], 'text' => $f['text'], 'options' => $f['options']];
        $last = (array)Settings::get('nw_last', []);
        if (!empty($last['delta_text'])) $out['delta_text'] = $last['delta_text'];
        return $out;
    }

    /** Die 9 Regeln aus dem Auftrag, abgebildet auf die Planprüfung (plan_pruefen) */
    public static function invariants(?string $today = null): array
    {
        $today ??= today();
        $r = NwPlan::check(false, $today);
        $by = array_column($r['checks'] ?? [], null, 'id');
        $s = NwPlan::settings();
        // 1) jeder Tag gehört zu genau einer Phase (lückenlos, ohne Überschneidung)
        $ph = NwPlan::phases($today)['phases'];
        $bad1 = [];
        usort($ph, fn($a, $b) => strcmp($a['from'], $b['from']));
        for ($i = 1; $i < count($ph); $i++) if ($ph[$i]['from'] <= $ph[$i - 1]['to']) $bad1[] = $ph[$i - 1]['name'] . ' / ' . $ph[$i]['name'];
        $ok = fn(int $id) => (bool)($by[$id]['ok'] ?? true);
        $det = fn(int $id) => (string)($by[$id]['detail'] ?? '');
        $list = [
            ['id' => 1, 'name' => 'Phase und Datum eindeutig', 'ok' => !$bad1, 'detail' => $bad1 ? 'Überschneidung: ' . implode(', ', $bad1) : 'Jeder Tag gehört zu genau einer Phase.'],
            ['id' => 2, 'name' => 'Phaseninhalt (Phase 1 nur Chemie, Phase 3 kein neuer Stoff)', 'ok' => $ok(9), 'detail' => $det(9)],
            ['id' => 3, 'name' => 'Keine Blöcke an freien Tagen, kein neuer Stoff sonntags', 'ok' => $ok(4) && $ok(11), 'detail' => trim($det(4) . ' ' . (isset($by[11]) && !$ok(11) ? $det(11) : ''))],
            ['id' => 4, 'name' => 'Seitensumme stimmt', 'ok' => $ok(3), 'detail' => $det(3)],
            ['id' => 5, 'name' => 'Reihenfolge', 'ok' => $ok(5), 'detail' => $det(5)],
            ['id' => 6, 'name' => 'Erledigtes bleibt erledigt', 'ok' => $ok(6), 'detail' => $det(6)],
            ['id' => 7, 'name' => 'Gültige Verweise (keine verwaisten Einträge)', 'ok' => $ok(8) && $ok(1), 'detail' => trim($det(8) . ' ' . $det(1))],
            ['id' => 8, 'name' => 'Wochenminuten unter der Obergrenze ohne Bestätigung', 'ok' => $ok(10), 'detail' => $det(10)],
            ['id' => 9, 'name' => 'Kein Planblock ' . self::fmt($s['pause_from']) . '–' . self::fmt($s['pause_to']) . ', neuer Plan ab ' . self::fmt($s['switch_day']), 'ok' => $ok(11), 'detail' => isset($by[11]) ? $det(11) : 'Planwechsel noch nicht aktiv.'],
        ];
        return ['ok' => !array_filter($list, fn($x) => !$x['ok']), 'list' => $list, 'check_status' => $r['status'] ?? null];
    }
}
