<?php
declare(strict_types=1);

/**
 * Lernen für den TMSnat: Format, Ziele (Onboarding), Quellen mit Label (Original/Nachbau) und Material-Struktur.
 *
 * Grundsätze:
 *  - Die App enthält KEINE Aufgaben und erfindet keine. Sie sagt dir, welche echten Aufgaben du machst
 *    (Quelle, Untertest, Aufgabennummern, Zeit) und wertet deine Ergebnisse aus.
 *  - Inhalte von MedGurus/TMS werden nicht ausgelesen oder gespeichert – nur die Struktur (Kapitel-/Modulnamen,
 *    Aufgabenanzahl), die du selbst einträgst, und deine Ergebnisse.
 *  - An Gemini gehen nur Untertest-/Kapitelnamen und Zahlen.
 */
final class Study
{
    /**
     * TMSnat-Format laut offizieller Planung (tms-info.org, "geplante TMSnat-Aufgaben", Stand 26.06.2026).
     * key => [Name, Kurzname, Aufgaben, Minuten, Art]
     */
    public const SUBTESTS = [
        'nw'  => ['Naturwissenschaften', 'NW', 40, 60.0, 'wissen'],
        'mng' => ['Medizinisch-naturwissenschaftliches Grundverständnis', 'MNG', 20, 50.0, 'logik'],
        'qfp' => ['Quantitative und formale Probleme', 'QFP', 20, 50.0, 'logik'],
        'fl'  => ['Fakten lernen', 'FL', 20, 13.0, 'merken'],   // 6 min einprägen + 7 min wiedergeben
        'tv'  => ['Textverständnis', 'TV', 20, 50.0, 'logik'],
        'dt'  => ['Diagramme und Tabellen', 'DT', 20, 50.0, 'logik'],
        'aps' => ['Arithmetisches Problemlösen', 'APS', 16, 25.0, 'logik'],
    ];
    public const TOTAL_TASKS = 156;
    public const NET_MINUTES = 298;
    public const FORMAT_SOURCE = 'tms-info.org – geplante TMSnat-Aufgaben (Stand 26.06.2026, Planungsstand)';
    /** Untertests des alten TMS, die im TMSnat entfallen */
    public const DROPPED = ['Muster zuordnen', 'Schlauchfiguren', 'Figuren lernen', 'Konzentriertes und sorgfältiges Arbeiten'];
    public const CAUSES = ['wissen' => 'Wissenslücke', 'rechnen' => 'Rechenfehler', 'verstaendnis' => 'Aufgabe falsch verstanden', 'zeit' => 'Zeit', 'fluechtigkeit' => 'Flüchtigkeit', 'taktik' => 'Falsche Strategie'];
    public const ITEM_KINDS = ['kapitel' => 'Buchkapitel', 'modul' => 'E-Learning-Modul', 'vorlesung' => 'Vorlesung', 'tutorium' => 'Tutorium',
        'aufgaben' => 'Aufgabenset', 'probetest' => 'Probetest', 'simulation' => 'Simulation', 'thema' => 'Thema'];
    public const STATUS = ['offen' => 'nicht begonnen', 'in_arbeit' => 'in Arbeit', 'sicher' => 'sicher', 'wiederholen' => 'wiederholen', 'entfaellt' => 'entfällt'];

    private static bool $ready = false;

    public static function subtestName(string $k): string
    {
        return self::SUBTESTS[$k][0] ?? ($k === 'alt' ? 'Entfällt im TMSnat' : 'Allgemein');
    }

    /** Prozentziel → Punkte von 156 (jede Aufgabe 1 Punkt) */
    public static function pctToPoints(float $pct): int
    {
        return (int)round(self::TOTAL_TASKS * $pct / 100);
    }

    /** Sekunden pro Aufgabe im echten Test */
    public static function secPerTask(string $k): float
    {
        $s = self::SUBTESTS[$k] ?? null;
        return $s ? $s[3] * 60 / $s[2] : 90.0;
    }

    // ------------------------------------------------------------------ Tabellen (legt die App selbst an)

    public static function ensureTables(): void
    {
        if (self::$ready) return;
        if (Aggregator::hasTable('d3_study_sources') && Aggregator::hasTable('d3_week_plans')) { self::$ready = true; return; }
        $sql = (string)file_get_contents(D3_PRIVATE . '/sql/study.sql');
        foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
            Db::pdo()->exec($stmt);
        }
        self::$ready = true;
        if (!(int)Db::value('SELECT COUNT(*) FROM d3_study_sources')) self::seedSources();
    }

    // ------------------------------------------------------------------ Profil / Onboarding

    public static function profile(): array
    {
        $p = (array)Settings::get('study', []);
        return $p + [
            'onboarding_done' => false, 'test_date' => '2027-05-08', 'target_correct' => null, 'target_note' => '', 'uni' => '',
            'start_date' => (new DateTimeImmutable('monday next week'))->format('Y-m-d'), 'weekly_hours' => 12,
            'windows' => [], 'materials' => [], 'confidence' => [], 'history' => '', 'max_block_min' => 90,
            'target_pct' => null, 'daily_max_min' => 180, 'fixed_note' => '', 'commute_min' => 0, 'goal_version' => 0,
        ];
    }

    public static function saveProfile(array $in): array
    {
        $p = self::profile();
        foreach (['test_date', 'start_date'] as $k) {
            if (isset($in[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in[$k])) $p[$k] = $in[$k];
        }
        if (isset($in['target_pct']) && $in['target_pct'] !== '' && $in['target_pct'] !== null) {
            $p['target_pct'] = max(10, min(100, (int)$in['target_pct']));
            $p['target_correct'] = self::pctToPoints($p['target_pct']);
        }
        if (isset($in['daily_max_min'])) $p['daily_max_min'] = max(15, min(600, (int)$in['daily_max_min']));
        if (isset($in['commute_min'])) $p['commute_min'] = max(0, min(180, (int)$in['commute_min']));
        if (isset($in['fixed_note'])) $p['fixed_note'] = mb_substr(trim((string)$in['fixed_note']), 0, 600);
        if (!empty($in['goal_done'])) $p['goal_version'] = 7;
        if (isset($in['target_correct']) && !isset($in['target_pct'])) $p['target_correct'] = $in['target_correct'] === '' || $in['target_correct'] === null ? null : max(1, min(self::TOTAL_TASKS, (int)$in['target_correct']));
        foreach (['target_note' => 300, 'uni' => 120, 'history' => 600] as $k => $len) {
            if (isset($in[$k])) $p[$k] = mb_substr(trim((string)$in[$k]), 0, $len);
        }
        if (isset($in['weekly_hours'])) $p['weekly_hours'] = max(1, min(60, (float)$in['weekly_hours']));
        if (isset($in['max_block_min'])) $p['max_block_min'] = max(20, min(180, (int)$in['max_block_min']));
        if (isset($in['windows'])) {
            $w = [];
            foreach (array_slice((array)$in['windows'], 0, 21) as $x) {
                $wd = (int)($x['weekday'] ?? 0);
                if ($wd >= 1 && $wd <= 7 && preg_match('/^\d{2}:\d{2}$/', (string)($x['from'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string)($x['to'] ?? '')) && $x['to'] > $x['from']) {
                    $w[] = ['weekday' => $wd, 'from' => $x['from'], 'to' => $x['to']];
                }
            }
            $p['windows'] = $w;
        }
        if (isset($in['materials'])) $p['materials'] = array_values(array_filter(array_map('strval', (array)$in['materials'])));
        if (isset($in['confidence'])) {
            foreach ((array)$in['confidence'] as $k => $v) {
                if (isset(self::SUBTESTS[$k])) $p['confidence'][$k] = max(1, min(5, (int)$v));
            }
        }
        if (!empty($in['onboarding_done'])) {
            $p['onboarding_done'] = true;
            self::applyMaterials($p['materials']);
        }
        Settings::set('study', $p);
        return $p;
    }

    /** Lernzeit-Fenster eines Wochentags (Standard, falls nichts eingetragen) */
    public static function windowsFor(int $weekday): array
    {
        $w = array_values(array_filter(self::profile()['windows'], fn($x) => (int)$x['weekday'] === $weekday));
        if ($w) return $w;
        return $weekday >= 6 ? [['weekday' => $weekday, 'from' => '09:30', 'to' => '12:30'], ['weekday' => $weekday, 'from' => '14:00', 'to' => '17:00']]
            : [['weekday' => $weekday, 'from' => '15:30', 'to' => '18:00'], ['weekday' => $weekday, 'from' => '19:30', 'to' => '21:00']];
    }

    // ------------------------------------------------------------------ Quellen

    /** Startliste: offizielle Quellen (Original) und deine Materialien (Nachbau). Pflegbar in der App. */
    private static function seedSources(): void
    {
        $o = 'original';
        $n = 'nachbau';
        $rows = [
            [$o, 'Offizielle Lernplattform 1 (TMSnat)', 'tmsnat.org', 'https://testaufsichten.tmsnat.org/info/vorbereitung/training', 'nw,aps',
                'Echte Prüfungsfragen vergangener Jahre (Naturwissenschaften), Probetests, Beispielaufgaben Arithmetisches Problemlösen. Link zur Plattform auf der Seite.', 0],
            [$o, 'Offizielle Lernplattform 2 (ITB)', 'tmsnat.org / ITB', 'https://testaufsichten.tmsnat.org/info/vorbereitung/training', 'mng,qfp,tv,dt,fl',
                'Beispielaufgaben MNG, QFP, Textverständnis, Diagramme & Tabellen, Fakten lernen. Link stand bei der Recherche noch als Platzhalter auf der Seite.', 0],
            [$o, 'TMS-Info: Beispielaufgaben / Informationsbroschüre', 'tms-info.org', 'https://www.tms-info.org/vorbereitung-auf-den-tms/', 'mng,qfp,tv,dt,fl',
                'Offizielle Beispielaufgaben des alten TMS (nur Untertests, die es weiter gibt).', 0],
            [$o, 'TMS Originalversion I', 'Hogrefe (ITB)', 'https://www.hogrefe.com/de/shop/test-fuer-medizinische-studiengaenge-i-75294.html', 'mng,qfp,tv,dt,fl',
                'Komplette alte TMS-Version. Reserviert für Probedurchläufe.', 1],
            [$o, 'TMS Originalversion II', 'Hogrefe (ITB)', 'https://www.schweitzer-online.de/en/buch/ITB-Consulting-GmbH/Test-medizinische-Studiengaenge-II/9783801727789/A36440592/', 'mng,qfp,tv,dt,fl',
                'Komplette alte TMS-Version. Reserviert für Probedurchläufe.', 1],
            [$o, 'TMS/EMS Originalversion III', 'Hogrefe (ITB)', 'https://www.hogrefe.com/de/shop/test-fuer-medizinische-studiengaenge-und-eignungstest-fuer-das-medizinstudium-iii-89306.html', 'mng,qfp,tv,dt,fl',
                'Alte TMS-/EMS-Version. Reserviert für Probedurchläufe.', 1],
            [$n, 'MedGurus E-Learning', 'MedGurus', 'https://medgurus.de', 'nw,mng,qfp,fl,tv,dt,aps', 'Module bitte als Struktur eintragen.', 0],
            [$n, 'MedGurus Kompendium-Plus', 'MedGurus', 'https://medgurus.de', 'nw', 'Kapitel bitte als Struktur eintragen.', 0],
            [$n, 'MedGurus Vorlesungen & Tutorien', 'MedGurus', 'https://medgurus.de', 'nw,mng,qfp,fl,tv,dt,aps', '', 0],
            [$n, 'MedGurus Probetests', 'MedGurus', 'https://medgurus.de', 'nw,mng,qfp,fl,tv,dt,aps', 'Testnahe Nachbauten, keine Originale.', 0],
            [$n, 'MedGurus Bücher (Leitfaden, Übungsbücher)', 'MedGurus', 'https://medgurus.de', 'mng,qfp,fl,tv,dt', 'Bücher zu Muster zuordnen, Schlauchfiguren, Figuren lernen, Konzentration: entfällt.', 0],
            [$n, 'MedGurus Simulation', 'MedGurus', 'https://medgurus.de', 'mng,qfp,fl,tv,dt', 'Komplette Simulation (Nachbau) – Ersatz, wenn Originale fehlen.', 0],
            [$n, 'Profiling-Institut TMSnat-Übungstest', 'Profiling-Institut', 'https://www.profiling-institut.de/medizinertest/', 'nw,mng,qfp,fl,tv,dt,aps',
                'Kostenlos, eigene Aufgaben des Anbieters (inoffiziell).', 0],
        ];
        foreach ($rows as $i => [$label, $name, $pub, $link, $subs, $note, $res]) {
            Db::run('INSERT INTO d3_study_sources (label, name, publisher, link, subtests, notes, reserve_sim, sort) VALUES (?,?,?,?,?,?,?,?)', [$label, $name, $pub, $link, $subs, $note, $res, $i + 1]);
        }
    }

    public static function sources(): array
    {
        self::ensureTables();
        $items = [];
        foreach (Db::all('SELECT * FROM d3_study_items ORDER BY source_id, sort, id') as $it) {
            $items[(int)$it['source_id']][] = self::presentItem($it);
        }
        return array_map(function ($s) use ($items) {
            $its = $items[(int)$s['id']] ?? [];
            return [
                'id' => (int)$s['id'], 'label' => $s['label'], 'name' => $s['name'], 'publisher' => $s['publisher'], 'link' => $s['link'],
                'subtests' => array_values(array_filter(explode(',', (string)$s['subtests']))), 'notes' => $s['notes'],
                'reserve_sim' => (bool)$s['reserve_sim'], 'active' => (bool)$s['active'], 'items' => $its,
                'tasks_total' => array_sum(array_column($its, 'task_count')),
            ];
        }, Db::all('SELECT * FROM d3_study_sources ORDER BY active DESC, label, sort, id'));
    }

    public static function saveSource(array $in): array
    {
        self::ensureTables();
        $id = (int)($in['id'] ?? 0);
        $label = ($in['label'] ?? '') === 'original' ? 'original' : 'nachbau';
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 150));
        if ($name === '') throw new InvalidArgumentException('Name fehlt');
        $link = trim((string)($in['link'] ?? ''));
        if ($link !== '' && !preg_match('#^https?://#i', $link)) throw new InvalidArgumentException('Link muss mit https:// beginnen');
        $subs = implode(',', array_values(array_intersect(array_map('strval', (array)($in['subtests'] ?? [])), array_keys(self::SUBTESTS))));
        $vals = [$label, $name, mb_substr(trim((string)($in['publisher'] ?? '')), 0, 100), mb_substr($link, 0, 300), $subs,
            mb_substr(trim((string)($in['notes'] ?? '')), 0, 500), !empty($in['reserve_sim']) ? 1 : 0, isset($in['active']) ? (!empty($in['active']) ? 1 : 0) : 1];
        if ($id > 0) {
            Db::run('UPDATE d3_study_sources SET label=?, name=?, publisher=?, link=?, subtests=?, notes=?, reserve_sim=?, active=? WHERE id = ?', array_merge($vals, [$id]));
        } else {
            Db::run('INSERT INTO d3_study_sources (label, name, publisher, link, subtests, notes, reserve_sim, active, sort) VALUES (?,?,?,?,?,?,?,?,999)', $vals);
            $id = (int)Db::pdo()->lastInsertId();
        }
        StudyTest::reserveForSimulations();
        return ['id' => $id];
    }

    public static function deleteSource(int $id): void
    {
        if ((int)Db::value('SELECT COUNT(*) FROM d3_study_usage u JOIN d3_study_items i ON i.id = u.item_id WHERE i.source_id = ?', [$id])) {
            throw new InvalidArgumentException('Aus dieser Quelle hast du schon Aufgaben gemacht – bitte stattdessen deaktivieren.');
        }
        Db::run('DELETE FROM d3_study_items WHERE source_id = ?', [$id]);
        Db::run('DELETE FROM d3_study_sources WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ Material-Struktur (Kapitel, Module, Aufgabensets)

    public static function presentItem(array $it): array
    {
        return [
            'id' => (int)$it['id'], 'source_id' => (int)$it['source_id'], 'subtest' => $it['subtest'], 'title' => $it['title'], 'kind' => $it['kind'],
            'task_count' => (int)$it['task_count'], 'minutes' => (int)$it['minutes'], 'status' => $it['status'], 'confidence' => $it['confidence'] !== null ? (int)$it['confidence'] : null,
            'reserved' => (bool)$it['reserved'], 'srs_due' => $it['srs_due'], 'last_done' => $it['last_done'], 'notes' => $it['notes'],
            'used' => (int)Db::value('SELECT COALESCE(SUM(to_no - from_no + 1), 0) FROM d3_study_usage WHERE item_id = ?', [$it['id']]),
        ];
    }

    public static function saveItem(array $in): array
    {
        self::ensureTables();
        $id = (int)($in['id'] ?? 0);
        $src = (int)($in['source_id'] ?? 0);
        if (!Db::value('SELECT id FROM d3_study_sources WHERE id = ?', [$src])) throw new InvalidArgumentException('Quelle fehlt');
        $title = trim(mb_substr((string)($in['title'] ?? ''), 0, 160));
        if ($title === '') throw new InvalidArgumentException('Titel fehlt');
        $sub = isset(self::SUBTESTS[$in['subtest'] ?? '']) ? $in['subtest'] : (($in['subtest'] ?? '') === 'alt' ? 'alt' : 'allg');
        $kind = isset(self::ITEM_KINDS[$in['kind'] ?? '']) ? $in['kind'] : 'kapitel';
        $status = $sub === 'alt' ? 'entfaellt' : (isset(self::STATUS[$in['status'] ?? '']) ? $in['status'] : 'offen');
        $vals = [$src, $sub, $title, $kind, max(0, min(500, (int)($in['task_count'] ?? 0))), max(0, min(600, (int)($in['minutes'] ?? 0))), $status,
            isset($in['confidence']) && $in['confidence'] !== '' && $in['confidence'] !== null ? max(1, min(5, (int)$in['confidence'])) : null, mb_substr(trim((string)($in['notes'] ?? '')), 0, 300)];
        if ($id > 0) {
            Db::run('UPDATE d3_study_items SET source_id=?, subtest=?, title=?, kind=?, task_count=?, minutes=?, status=?, confidence=?, notes=? WHERE id = ?', array_merge($vals, [$id]));
        } else {
            $sort = (int)Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM d3_study_items WHERE source_id = ?', [$src]);
            Db::run('INSERT INTO d3_study_items (source_id, subtest, title, kind, task_count, minutes, status, confidence, notes, sort) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$sort]));
            $id = (int)Db::pdo()->lastInsertId();
        }
        StudyTest::reserveForSimulations();
        return self::presentItem(Db::one('SELECT * FROM d3_study_items WHERE id = ?', [$id]));
    }

    public static function deleteItem(int $id): void
    {
        if ((int)Db::value('SELECT COUNT(*) FROM d3_study_usage WHERE item_id = ?', [$id])) throw new InvalidArgumentException('Dazu gibt es schon Ergebnisse – Status auf „entfällt“ setzen statt löschen.');
        Db::run('DELETE FROM d3_study_items WHERE id = ?', [$id]);
    }

    /**
     * Mehrere Einträge auf einmal, eine Zeile pro Eintrag:  Titel | Untertest | Aufgaben | Minuten | Art
     * Untertest als Kürzel (NW, MNG, QFP, FL, TV, DT, APS, ALT) oder Name.
     */
    public static function importLines(int $sourceId, string $text): array
    {
        $added = 0;
        $skipped = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            $p = array_map('trim', explode('|', $line));
            $sub = self::guessSubtest($p[1] ?? $p[0]);
            try {
                self::saveItem(['source_id' => $sourceId, 'title' => $p[0], 'subtest' => $sub, 'task_count' => (int)($p[2] ?? 0), 'minutes' => (int)($p[3] ?? 0),
                    'kind' => isset($p[4]) && $p[4] !== '' ? self::guessKind($p[4]) : ((int)($p[2] ?? 0) > 0 ? (str_contains(mb_strtolower($p[0]), 'probetest') ? 'probetest' : 'aufgaben') : self::guessKind($p[0]))]);
                $added++;
            } catch (InvalidArgumentException $e) {
                $skipped[] = $line;
            }
        }
        return ['added' => $added, 'skipped' => $skipped];
    }

    public static function guessSubtest(string $s): string
    {
        $t = mb_strtolower(trim($s));
        $map = ['aps' => ['aps', 'arithmet'], 'mng' => ['mng', 'grundverst', 'medizinisch-nat'], 'qfp' => ['qfp', 'quantitativ', 'formal'],
            'fl' => ['fl', 'fakten'], 'tv' => ['tv', 'textverst'], 'dt' => ['dt', 'diagramm', 'tabelle'], 'nw' => ['nw', 'naturwiss', 'biologie', 'chemie', 'physik', 'mathe'],
            'alt' => ['alt', 'muster', 'schlauch', 'figuren lernen', 'konzentr', 'entfällt']];
        foreach ($map as $k => $needles) {
            foreach ($needles as $n) {
                if ($t === $n || (strlen($n) > 3 && str_contains($t, $n))) return $k;
            }
        }
        return 'allg';
    }

    private static function guessKind(string $s): string
    {
        $t = mb_strtolower($s);
        foreach (['modul' => 'modul', 'vorlesung' => 'vorlesung', 'tutor' => 'tutorium', 'probetest' => 'probetest', 'simulation' => 'simulation', 'aufgab' => 'aufgaben', 'thema' => 'thema', 'kapitel' => 'kapitel'] as $n => $k) {
            if (str_contains($t, $n)) return $k;
        }
        return 'kapitel';
    }

    /**
     * Foto eines Inhaltsverzeichnisses → Liste von Kapiteln (nur Titel, Untertest, Aufgabenanzahl).
     * Nur mit Freigabe „Inhaltsverzeichnis-Fotos“. Gemini bekommt das Foto, gespeichert werden nur die Titel.
     */
    public static function importPhoto(int $sourceId, string $mime, string $base64): array
    {
        if (!Ai::photosAllowed('toc_photo')) throw new InvalidArgumentException('Bitte im Profil „Inhaltsverzeichnis-Fotos an die KI senden“ freigeben – oder die Kapitel als Text eintragen.');
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic'], true)) throw new InvalidArgumentException('Bitte ein Foto (JPG/PNG) hochladen');
        if (strlen($base64) > 8_000_000) throw new InvalidArgumentException('Foto zu groß');
        $schema = ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'title' => ['type' => 'string'], 'subtest' => ['type' => 'string', 'enum' => array_merge(array_keys(self::SUBTESTS), ['alt', 'allg'])],
            'task_count' => ['type' => 'integer']], 'required' => ['title', 'subtest']]]], 'required' => ['items']];
        $sys = 'Du liest ein Inhaltsverzeichnis eines Vorbereitungsbuchs für den Medizinertest ab. Gib NUR die Kapitel-/Abschnittstitel zurück (keine Aufgabeninhalte), '
            . 'ordne jeden einem Untertest zu (nw Naturwissenschaften, mng Med.-nat. Grundverständnis, qfp Quantitative und formale Probleme, fl Fakten lernen, tv Textverständnis, '
            . 'dt Diagramme und Tabellen, aps Arithmetisches Problemlösen; alt = Muster zuordnen, Schlauchfiguren, Figuren lernen, Konzentration; allg = Einleitung/Sonstiges) '
            . 'und nenne die Aufgabenanzahl nur, wenn sie im Verzeichnis steht (sonst 0).';
        $res = Ai::structured('toc_photo', $sys, [['type' => 'image', 'mime' => $mime, 'data' => $base64], ['type' => 'text', 'text' => 'Bitte Kapitel auslesen.']], $schema, 3000);
        if (!$res['ok']) throw new InvalidArgumentException('Foto konnte nicht gelesen werden: ' . $res['error']);
        $lines = [];
        foreach (array_slice((array)($res['data']['items'] ?? []), 0, 120) as $it) {
            $title = trim(str_replace('|', '/', (string)($it['title'] ?? '')));
            if ($title !== '') $lines[] = $title . ' | ' . ($it['subtest'] ?? 'allg') . ' | ' . (int)($it['task_count'] ?? 0);
        }
        // Vorschau zurückgeben – gespeichert wird erst nach deiner Bestätigung (importLines)
        return ['preview' => implode("\n", $lines), 'count' => count($lines)];
    }

    /** Onboarding: ausgewählte Materialien aktivieren, nicht vorhandene deaktivieren */
    private static function applyMaterials(array $names): void
    {
        if (!$names) return;
        foreach (Db::all('SELECT id, name, label FROM d3_study_sources') as $s) {
            if ($s['label'] === 'original') continue; // offizielle Quellen bleiben immer aktiv
            Db::run('UPDATE d3_study_sources SET active = ? WHERE id = ?', [in_array($s['name'], $names, true) ? 1 : 0, $s['id']]);
        }
    }

    // ------------------------------------------------------------------ Passung der Materialien zum TMSnat

    public static function coverage(): array
    {
        self::ensureTables();
        $out = [];
        $sources = array_filter(self::sources(), fn($s) => $s['active']);
        foreach (self::SUBTESTS as $k => [$name, $short, $n, $min]) {
            $orig = array_values(array_filter($sources, fn($s) => $s['label'] === 'original' && in_array($k, $s['subtests'], true)));
            $nach = array_values(array_filter($sources, fn($s) => $s['label'] === 'nachbau' && in_array($k, $s['subtests'], true)));
            $origTasks = (int)Db::value("SELECT COALESCE(SUM(i.task_count),0) FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id
                                         WHERE s.label = 'original' AND s.active = 1 AND i.subtest = ? AND i.kind IN ('aufgaben','probetest','simulation')", [$k]);
            $hint = '';
            if ($k === 'nw') $hint = 'Schulwissen Biologie, Chemie, Physik, Mathematik (Oberstufe) wiederholen – Lernvideos und echte Altfragen in der offiziellen Lernplattform 1.';
            if ($k === 'aps') $hint = 'Mathematik der Mittelstufe (Dreisatz, Prozent, Brüche, Gleichungen, Einheiten) ohne Taschenrechner üben – Beispielaufgaben in Lernplattform 1.';
            $out[] = ['key' => $k, 'name' => $name, 'short' => $short, 'tasks' => $n, 'minutes' => $min,
                'original_sources' => array_column($orig, 'name'), 'nachbau_sources' => array_column($nach, 'name'),
                'original_tasks_entered' => $origTasks,
                'status' => !$orig && !$nach ? 'luecke' : (!$orig ? 'nur_nachbau' : ($origTasks === 0 ? 'anzahl_fehlt' : 'ok')),
                'hint' => $hint];
        }
        $dropped = Db::all("SELECT i.title, s.name FROM d3_study_items i JOIN d3_study_sources s ON s.id = i.source_id WHERE i.subtest = 'alt'");
        return ['subtests' => $out, 'dropped_items' => $dropped, 'dropped_subtests' => self::DROPPED, 'format_source' => self::FORMAT_SOURCE];
    }
}
