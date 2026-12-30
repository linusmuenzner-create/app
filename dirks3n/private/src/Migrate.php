<?php
declare(strict_types=1);

/**
 * Saubere Datenbank-Updates: nummerierte Schritte, jeder genau einmal.
 * Vor dem ersten fälligen Schritt wird automatisch eine Sicherung angelegt (private/backups/).
 * Bestehende Daten werden nie gelöscht – nur Tabellen/Spalten ergänzt.
 */
final class Migrate
{
    public const LATEST = 19;
    /** Name der Sicherung vor dem jeweils neuesten Umbau */
    private const BACKUP_LABEL = [7 => 'vor-lernumbau', 8 => 'vor-lernumbau', 11 => 'vor-lernphase-nw', 12 => 'vor-nw-analyse', 13 => 'vor-wochenpensum', 14 => 'vor-stabiler-plan', 15 => 'vor-update12-design', 16 => 'vor-update13', 17 => 'vor-update14', 18 => 'vor-update15', 19 => 'vor-lernphase'];
    private static bool $checked = false;

    public const SQL_NUTRITION = "CREATE TABLE IF NOT EXISTS d3_nutrition (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        day DATE NOT NULL,
        eaten_at DATETIME NOT NULL,
        label VARCHAR(160) NOT NULL DEFAULT '',
        kcal INT NOT NULL DEFAULT 0,
        protein_g DOUBLE NOT NULL DEFAULT 0,
        carbs_g DOUBLE NULL,
        fat_g DOUBLE NULL,
        source VARCHAR(10) NOT NULL DEFAULT 'quick',
        note VARCHAR(300) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_day (day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_TEMPLATES = "CREATE TABLE IF NOT EXISTS d3_train_templates (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(160) NOT NULL,
        source VARCHAR(10) NOT NULL DEFAULT 'history',
        ext_id VARCHAR(64) NOT NULL DEFAULT '',
        exercises_json MEDIUMTEXT NOT NULL,
        used_count INT NOT NULL DEFAULT 0,
        last_used DATE NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_PT_TASKS = "CREATE TABLE IF NOT EXISTS d3_pt_tasks (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(20) NOT NULL,
        grp VARCHAR(8) NOT NULL,
        subject VARCHAR(12) NOT NULL DEFAULT '',
        topic VARCHAR(120) NOT NULL DEFAULT '',
        difficulty TINYINT NOT NULL DEFAULT 2,
        label VARCHAR(10) NOT NULL DEFAULT 'nachbau',
        source VARCHAR(200) NOT NULL DEFAULT '',
        stem MEDIUMTEXT NOT NULL,
        options_json TEXT NOT NULL,
        correct CHAR(1) NOT NULL,
        solution MEDIUMTEXT NOT NULL,
        wrong_json TEXT NULL,
        reserve TINYINT NOT NULL DEFAULT 0,
        active TINYINT NOT NULL DEFAULT 1,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_code (code), KEY idx_grp (grp)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_PT_RUNS = "CREATE TABLE IF NOT EXISTS d3_pt_runs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        kind VARCHAR(20) NOT NULL DEFAULT 'einstufung90',
        status VARCHAR(12) NOT NULL DEFAULT 'bereit',
        groups_json MEDIUMTEXT NOT NULL,
        cur_group TINYINT NOT NULL DEFAULT 0,
        started_at DATETIME NULL,
        finished_at DATETIME NULL,
        result_json MEDIUMTEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_PT_ANSWERS = "CREATE TABLE IF NOT EXISTS d3_pt_answers (
        run_id INT UNSIGNED NOT NULL,
        task_id INT UNSIGNED NOT NULL,
        grp VARCHAR(8) NOT NULL,
        pos SMALLINT NOT NULL,
        answer CHAR(1) NULL,
        confidence VARCHAR(8) NULL,
        seconds INT NOT NULL DEFAULT 0,
        flagged TINYINT NOT NULL DEFAULT 0,
        error_type VARCHAR(16) NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (run_id, task_id), KEY idx_run (run_id, grp, pos)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_CLUB_PLANS = "CREATE TABLE IF NOT EXISTS d3_club_plans (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(160) NOT NULL,
        club VARCHAR(120) NOT NULL DEFAULT '',
        valid_from DATE NOT NULL,
        valid_to DATE NOT NULL,
        source VARCHAR(300) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'entwurf',
        plan_json MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_status (status, valid_from)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_DUTY_UNITS = "CREATE TABLE IF NOT EXISTS d3_duty_units (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        plan_id INT UNSIGNED NOT NULL,
        unit_key VARCHAR(30) NOT NULL,
        duty TINYINT(1) NOT NULL DEFAULT 1,
        planned_day DATE NOT NULL,
        day DATE NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'offen',
        workout_id BIGINT UNSIGNED NULL,
        confirmed TINYINT(1) NOT NULL DEFAULT 0,
        match_json TEXT NULL,
        manual_json TEXT NULL,
        variant VARCHAR(20) NOT NULL DEFAULT '',
        moved_by VARCHAR(10) NOT NULL DEFAULT '',
        moved_reason VARCHAR(300) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_unit (plan_id, planned_day, unit_key), KEY idx_day (day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public const SQL_WORKOUT_PAIRS = "CREATE TABLE IF NOT EXISTS d3_workout_pairs (
        a_id BIGINT UNSIGNED NOT NULL,
        b_id BIGINT UNSIGNED NOT NULL,
        same TINYINT(1) NOT NULL,
        decided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (a_id, b_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public static function run(): array
    {
        if (self::$checked) return [];
        self::$checked = true;
        $cur = (int)Settings::get('schema_version', 0);
        if ($cur >= self::LATEST) return [];
        $done = [];
        try {
            Backup::create(self::BACKUP_LABEL[self::LATEST] ?? 'vor-update-' . self::LATEST);
        } catch (Throwable $e) {
            app_log('Sicherung vor Migration fehlgeschlagen: ' . $e->getMessage());
            return []; // ohne Sicherung kein Umbau
        }
        for ($v = $cur + 1; $v <= self::LATEST; $v++) {
            self::step($v);
            Settings::set('schema_version', $v);
            $done[] = $v;
            app_log("Datenbank-Update $v ausgeführt");
        }
        Aggregator::resetTableCache();
        return $done;
    }

    private static function step(int $v): void
    {
        switch ($v) {
            case 1: // Update 5: mehrere Einheiten pro Tag, Änderungsprotokoll mit Rückgängig + Prüfung
                Db::run("CREATE TABLE IF NOT EXISTS d3_plan_extra (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    day DATE NOT NULL,
                    origin VARCHAR(10) NOT NULL DEFAULT 'coach',
                    plan_json MEDIUMTEXT NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id), KEY idx_day (day)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                self::addColumn('d3_plan_changes', 'batch', "VARCHAR(16) NULL AFTER id");
                self::addColumn('d3_plan_changes', 'op', "VARCHAR(20) NOT NULL DEFAULT 'set_plan' AFTER batch");
                self::addColumn('d3_plan_changes', 'slot', "INT NOT NULL DEFAULT 0 AFTER day");
                self::addColumn('d3_plan_changes', 'verify_json', "TEXT NULL");
                self::addColumn('d3_plan_changes', 'undone_at', "DATETIME NULL");
                self::addIndex('d3_plan_changes', 'idx_batch', '(batch)');
                break;
            case 2: // Update 5: keine Emojis mehr – Gewohnheiten bekommen Linien-Icons, gespeicherte Texte werden bereinigt
                if (Aggregator::hasTable('d3_habits')) {
                    foreach (Db::all('SELECT id, emoji FROM d3_habits') as $h) {
                        Db::run('UPDATE d3_habits SET emoji = ? WHERE id = ?', [Habits::iconOf((string)$h['emoji']), $h['id']]);
                    }
                    Db::run("ALTER TABLE d3_habits MODIFY emoji VARCHAR(16) NOT NULL DEFAULT 'habit'");
                }
                foreach ([['d3_calendar_events', ['title', 'notes']], ['d3_notifications', ['title', 'body']], ['d3_chat_messages', ['content']]] as [$t, $cols]) {
                    if (!Aggregator::hasTable($t)) continue;
                    foreach ($cols as $c) {
                        if (!self::hasColumn($t, $c)) continue;
                        foreach (Db::all("SELECT id, $c AS v FROM $t WHERE $c IS NOT NULL AND $c <> ''") as $r) {
                            $clean = trim(Ai::stripEmoji((string)$r['v']));
                            if ($clean !== (string)$r['v']) Db::run("UPDATE $t SET $c = ? WHERE id = ?", [$clean, $r['id']]);
                        }
                    }
                }
                break;
            case 3: // Update 5: Kalender wie Apple – Wiederholungsregel, Erinnerung, Wegzeit
                self::addColumn('d3_calendar_events', 'repeat_rule', "VARCHAR(10) NOT NULL DEFAULT '' AFTER repeat_weekly");
                self::addColumn('d3_calendar_events', 'reminder_min', "INT NULL");
                self::addColumn('d3_calendar_events', 'travel_min', "INT NOT NULL DEFAULT 0");
                Db::run("UPDATE d3_calendar_events SET repeat_rule = 'weekly' WHERE repeat_weekly = 1 AND repeat_rule = ''");
                break;
            case 4: // Update 5: Ernährung (Schnelleingabe + Foto-Schätzung) und Trainingsvorlagen
                Db::run(self::SQL_NUTRITION);
                Db::run(self::SQL_TEMPLATES);
                break;
            case 5: // Update 7: Einstufungstest 90 min mit eigener Aufgabenbank, Sicherheit und Zeit je Aufgabe
                Db::run(self::SQL_PT_TASKS);
                Db::run(self::SQL_PT_RUNS);
                Db::run(self::SQL_PT_ANSWERS);
                break;
            case 6: // Update 8: Vereinsplan (Pflicht), Erfüllung, manuelle/bearbeitete Trainings, Dubletten
                Db::run(self::SQL_CLUB_PLANS);
                Db::run(self::SQL_DUTY_UNITS);
                Db::run(self::SQL_WORKOUT_PAIRS);
                // Bearbeitete Version eines Trainings liegt ÜBER dem Original (d3_workouts bleibt unverändert)
                self::addColumn('d3_workout_overrides', 'activity', "VARCHAR(80) NULL");
                self::addColumn('d3_workout_overrides', 'category', "VARCHAR(20) NULL");
                self::addColumn('d3_workout_overrides', 'start_at', "DATETIME NULL");
                self::addColumn('d3_workout_overrides', 'distance_km', "DOUBLE NULL");
                self::addColumn('d3_workout_overrides', 'avg_hr', "DOUBLE NULL");
                self::addColumn('d3_workout_overrides', 'location', "VARCHAR(120) NULL");
                self::addColumn('d3_workout_overrides', 'intervals_json', "TEXT NULL");
                self::addColumn('d3_workout_overrides', 'hidden', "TINYINT(1) NOT NULL DEFAULT 0");
                self::addColumn('d3_workout_overrides', 'merged_into', "BIGINT UNSIGNED NULL");
                self::addColumn('d3_workout_overrides', 'edited', "TINYINT(1) NOT NULL DEFAULT 0");
                break;
            case 7: // Lernumbau: alter Lernbereich ins Archiv (umbenennen, nichts löschen), Einstufungstest bleibt
                self::lernumbau();
                break;
            case 8: // Lernbereich neu: Stoff, Lernplan, Fragen, Karteikarten, Motivation; Kalender „fix“
                self::runCreates();
                self::addColumn('d3_calendar_events', 'fixed', "TINYINT(1) NOT NULL DEFAULT 0");
                TmsStoff::seed();
                break;
            case 9: // Deine Angaben nach Update 9: echte Seitenenden, Zuordnungen bestätigt, Prioritäten
                foreach ([['bio', '8.5', 322], ['chemie', '10.5', 212], ['physik', '7.5', 141], ['mathe', '6.5', 153]] as [$b, $c, $p]) {
                    Db::run('UPDATE d3_tms_units SET page_to = ?, est_end = 0 WHERE book = ? AND code = ? AND est_end = 1', [$p, $b, $c]);
                }
                $m = (array)Settings::get('tms_map', []);
                foreach (array_keys(TmsScore::UNCLEAR) as $code) $m['_checked'][$code] = true;
                Settings::set('tms_map', $m);
                Settings::set('priorities', Priority::DEFAULT);
                TmsPlan::markDirty('Seiten und Prioritäten übernommen');
                break;
            case 10: // Update 10: Regelwerk (Protokoll), Wissensbasis, Foto-Analyse; feinere Prioritäten (deine Wahl: Training vor Lernen)
                self::runCreates('update10.sql');
                self::addColumn('d3_tms_questions', 'origin', "VARCHAR(8) NOT NULL DEFAULT 'chat'");
                self::addColumn('d3_tms_cards', 'origin', "VARCHAR(8) NOT NULL DEFAULT 'chat'");
                Settings::set('priorities', Priority::DEFAULT);
                if (class_exists('Knowledge')) Knowledge::seed();
                TmsPlan::markDirty('Update 10: Regelwerk und genaue Lernzeiten');
                break;
            case 11: // Update 11: Lernphase Naturwissenschaft bis 31.1.2027 (Unterkapitel-Plan, freie Tage, Foto-Upload, Tests)
                self::runCreates('update11.sql');
                self::addColumn('d3_tms_cards', 'nw_unit_id', 'INT UNSIGNED NULL');
                self::addColumn('d3_tms_questions', 'nw_unit_id', 'INT UNSIGNED NULL');
                NwPlan::seedFreeDays();
                Settings::set('nw_enabled', true);
                TmsPlan::markDirty('Update 11: Lernphase Naturwissenschaft');
                break;
            case 12: // Update 11, Teil f–k: Foto-Analyse, Karten, Übungsfragen, Wiederholung nach Relevanz, Tests
                self::runCreates('update12.sql');
                self::addColumn('d3_nw_uploads', 'step', "VARCHAR(12) NOT NULL DEFAULT ''");
                self::addColumn('d3_nw_uploads', 'attempts', 'TINYINT NOT NULL DEFAULT 0');
                self::addColumn('d3_nw_uploads', 'next_try', 'DATETIME NULL');
                self::addColumn('d3_nw_uploads', 'analysis_json', 'MEDIUMTEXT NULL');
                self::addColumn('d3_nw_units', 'coverage', 'TINYINT NULL');
                self::addColumn('d3_nw_units', 'analysed_at', 'DATETIME NULL');
                self::addColumn('d3_nw_goals', 'source', "VARCHAR(20) NOT NULL DEFAULT 'foto'");
                self::addColumn('d3_nw_tests', 'session_id', 'INT UNSIGNED NULL');
                self::addColumn('d3_nw_tests', 'status', "VARCHAR(10) NOT NULL DEFAULT 'offen'");
                self::addColumn('d3_nw_tests', 'items_json', 'MEDIUMTEXT NULL');
                break;
            case 13: // Update 10 Version 2: Lernphase bis 14.2., Wochenpensum, Zuordnung über Unterkapitel-Nr., Einheiten ohne Lernstoff
                self::runCreates('update13.sql');
                self::addColumn('d3_nw_units', 'unit_nr', 'SMALLINT NULL');
                self::addColumn('d3_nw_units', 'learn', 'TINYINT(1) NOT NULL DEFAULT 1');
                self::addColumn('d3_nw_units', 'end_missing', 'TINYINT(1) NOT NULL DEFAULT 0');
                NwPlan::migrateV2();
                break;
            case 14: // Update 11 Hotfix: feste Teile je Unterkapitel, Planversionen, Planprüfung
                self::runCreates('update14.sql');
                self::addColumn('d3_nw_plan', 'part_id', 'INT UNSIGNED NULL');
                Aggregator::resetTableCache();
                if (NwPlan::imported()) NwPlan::ensureParts();
                TmsPlan::markDirty('Update 11: stabiler Lernplan mit festen Teilen');
                break;
            case 15: // Update 12: Tageswerte für die Startseite (Wasser, Stimmung, Energie, Tageszeile)
                self::runCreates('update15.sql');
                self::addColumn('d3_calendar_events', 'done_days', 'TEXT NULL');
                Aggregator::resetTableCache();
                break;
            case 16: // Update 13: Garmin, Tageskennzahlen, neuer Lern-Tab (nur neue Tabellen)
                self::runCreates('update16.sql');
                Aggregator::resetTableCache();
                self::update16Columns();
                self::update13Defaults();
                break;
            case 17: // Update 14: Garmin-Daten-Explorer (nur neue Tabelle d3_insights)
                self::runCreates('update17.sql');
                Aggregator::resetTableCache();
                break;
            case 18: // Update 15: Garmin-Datenpipeline (Abruf-Protokoll, Felderkatalog, Abweichungen, Aktivitäts-Zeitreihen)
                self::runCreates('update18.sql');
                Aggregator::resetTableCache();
                // Schnell-Check: Muskelkater (1 keiner bis 5 stark) und wo
                if (Aggregator::hasTable('d3_day_log')) { self::addColumn('d3_day_log', 'soreness', 'TINYINT NULL'); self::addColumn('d3_day_log', 'sore_where', "VARCHAR(20) NULL"); }
                // Takt auf 5 Min. (tagsüber) / 30 Min. (nachts), aber nur wenn noch die alten Standardwerte gespeichert sind
                $gc = (array)Settings::get('garmin_cfg', []);
                if ($gc && (int)($gc['interval_day_min'] ?? 15) === 15 && (int)($gc['interval_night_min'] ?? 60) === 60) {
                    $gc['interval_day_min'] = 5; $gc['interval_night_min'] = 30;
                    Settings::set('garmin_cfg', $gc);
                }
                break;
            case 19: // Update 17 Lernphase: Planwechsel ab 4.1. (Schnappschuss-Tabelle, Puffer-Kennzeichen an Planzeilen)
                self::runCreates('update19.sql');
                if (Aggregator::hasTable('d3_nw_plan')) self::addColumn('d3_nw_plan', 'slot', "VARCHAR(10) NOT NULL DEFAULT ''");
                Aggregator::resetTableCache();
                break;
        }
    }


    /** Update 13: Profilwerte, die du vorab genannt hast – nur dort eintragen, wo noch nichts steht */
    /** Update 13: zusätzliche Spalten für den Lern-Import (nur ADD COLUMN bzw. Verbreitern, nichts wird gelöscht) */
    public static function update16Columns(): void
    {
        foreach (['d3_nw_cards', 'd3_nw_questions'] as $t) {
            if (!Aggregator::hasTable($t)) continue;
            self::addColumn($t, 'ext_id', "VARCHAR(16) NULL");
            self::addColumn($t, 'import_id', "INT UNSIGNED NULL");
            self::addColumn($t, 'origin', "VARCHAR(10) NOT NULL DEFAULT 'foto'");
            self::addColumn($t, 'weight', "TINYINT NULL");
        }
        if (Aggregator::hasTable('d3_nw_cards')) {
            Db::run("ALTER TABLE d3_nw_cards MODIFY ctype VARCHAR(16) NOT NULL DEFAULT 'frage'");
            self::addColumn('d3_nw_cards', 'hint', "VARCHAR(500) NOT NULL DEFAULT ''");
            self::addColumn('d3_nw_cards', 'unsure_flag', "TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (Aggregator::hasTable('d3_nw_questions')) {
            self::addColumn('d3_nw_questions', 'qtyp', "VARCHAR(14) NOT NULL DEFAULT 'verstaendnis'");
            self::addColumn('d3_nw_questions', 'workings', "TEXT NULL");
            self::addColumn('d3_nw_questions', 'label', "VARCHAR(60) NOT NULL DEFAULT 'Übungsfrage (KI, aus Buchseite)'");
            self::addColumn('d3_nw_questions', 'difficulty', "TINYINT NOT NULL DEFAULT 2");
            self::addColumn('d3_nw_questions', 'goal_ids', "VARCHAR(200) NOT NULL DEFAULT ''");
        }
        if (Aggregator::hasTable('d3_nw_cards')) self::addColumn('d3_nw_cards', 'goal_ids', "VARCHAR(200) NOT NULL DEFAULT ''");
        if (Aggregator::hasTable('d3_nw_questions')) {   // Wiederholungsplan auch für Übungsfragen (B7)
            self::addColumn('d3_nw_questions', 'sr_stage', "TINYINT NOT NULL DEFAULT 0");
            self::addColumn('d3_nw_questions', 'due', "DATE NULL");
            self::addColumn('d3_nw_questions', 'reps', "SMALLINT NOT NULL DEFAULT 0");
            self::addColumn('d3_nw_questions', 'lapses', "SMALLINT NOT NULL DEFAULT 0");
            self::addColumn('d3_nw_questions', 'last_result', "VARCHAR(10) NULL");
            self::addColumn('d3_nw_questions', 'last_at', "DATETIME NULL");
        }
        if (Aggregator::hasTable('d3_nw_tests')) self::addColumn('d3_nw_tests', 'unit_id', "INT UNSIGNED NULL");
        if (Aggregator::hasTable('d3_nw_goals')) {
            self::addColumn('d3_nw_goals', 'ext_id', "VARCHAR(16) NULL");
            self::addColumn('d3_nw_goals', 'import_id', "INT UNSIGNED NULL");
        }
        if (Aggregator::hasTable('d3_nw_units')) {
            self::addColumn('d3_nw_units', 'import_status', "VARCHAR(12) NOT NULL DEFAULT 'offen'");   // offen | teilimport | importiert | fehler
            self::addColumn('d3_nw_units', 'stage', "VARCHAR(10) NOT NULL DEFAULT ''");                // '' | gelesen | geuebt | gesichert
            self::addColumn('d3_nw_units', 'relevance_src', "VARCHAR(12) NULL");
        }
    }

    private static function update13Defaults(): void
    {
        $p = Settings::profile();
        $given = ['birth_year' => 2007, 'sex' => 'm', 'height_cm' => 190, 'weight_kg' => 81];
        $changed = false;
        foreach ($given as $k => $v) if (($p[$k] ?? null) === null || ($p[$k] ?? '') === '') { $p[$k] = $v; $changed = true; }
        if ($changed) Settings::set('profile', $p);
        // Lernphasen (Update 13): alte Standarddaten auf den neuen Phasenplan umstellen, selbst eingetragene Daten bleiben
        $nw = (array)Settings::get('nw', []);
        if (($nw['end'] ?? '2027-02-14') === '2027-02-14') $nw['end'] = '2027-03-14';
        if (($nw['subtest_from'] ?? '2027-01-11') === '2027-01-11') $nw['subtest_from'] = '2027-01-18';
        Settings::set('nw', $nw);
        if (class_exists('NwPlan') && NwPlan::available()) { NwPlan::seedFreeDays(); TmsPlan::markDirty('Update 13: neuer Phasenplan'); }
    }

    /** Alte Lern-Tabellen, die ins Archiv umbenannt werden (d3_study_x → d3_alt_study_x) */
    public const OLD_STUDY_TABLES = ['sources', 'items', 'usage', 'tests', 'answers', 'weeks', 'blocks', 'sessions', 'errors', 'daily'];

    /** Alle CREATE TABLE aus update9.sql (idempotent) */
    private static function runCreates(string $file = 'update9.sql'): void
    {
        $sql = (string)file_get_contents(D3_PRIVATE . '/sql/' . $file);
        $sql = preg_replace('/--[^\n]*/', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if (stripos($stmt, 'CREATE TABLE') === 0) Db::pdo()->exec($stmt);
        }
    }

    private static function lernumbau(): void
    {
        // 1) Tabellen, die bisher nur der alte Lernbereich angelegt hat, gehören zur App selbst
        self::runCreates();
        foreach ([['d3_workout_overrides', 'activity', 'VARCHAR(80) NULL'], ['d3_workout_overrides', 'category', 'VARCHAR(20) NULL'],
            ['d3_workout_overrides', 'start_at', 'DATETIME NULL'], ['d3_workout_overrides', 'distance_km', 'DOUBLE NULL'],
            ['d3_workout_overrides', 'avg_hr', 'DOUBLE NULL'], ['d3_workout_overrides', 'location', 'VARCHAR(120) NULL'],
            ['d3_workout_overrides', 'intervals_json', 'TEXT NULL'], ['d3_workout_overrides', 'hidden', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['d3_workout_overrides', 'merged_into', 'BIGINT UNSIGNED NULL'], ['d3_workout_overrides', 'edited', 'TINYINT(1) NOT NULL DEFAULT 0']] as [$t, $c, $d]) {
            self::addColumn($t, $c, $d);
        }
        // 2) Fehler aus dem 90-min-Einstufungstest übernehmen (nur diese)
        if (Aggregator::hasTable('d3_study_errors') && !(int)Db::value("SELECT COUNT(*) FROM d3_tms_mistakes WHERE source = 'einstufung'")) {
            foreach (Db::all("SELECT subtest, task_ref, cause, note, created_at FROM d3_study_errors WHERE note LIKE 'pt:%' ORDER BY id") as $e) {
                if (!preg_match('/^pt:([^:]+):(\d+)\s*(.*)$/', (string)$e['note'], $m)) continue;
                $topic = preg_replace('/^Einstufung \S+ · /u', '', (string)$e['task_ref']);
                Db::run("INSERT INTO d3_tms_mistakes (source, run_id, task_code, subtest, topic, cause, note, created_at) VALUES ('einstufung',?,?,?,?,?,?,?)",
                    [(int)$m[2], $m[1], $e['subtest'], $topic, $e['cause'], trim($m[3], ' ()'), $e['created_at']]);
            }
        }
        // 3) Alte Tabellen umbenennen (Daten bleiben vollständig erhalten)
        foreach (self::OLD_STUDY_TABLES as $t) {
            if (Aggregator::hasTable("d3_study_$t") && !Aggregator::hasTable("d3_alt_study_$t")) Db::run("RENAME TABLE d3_study_$t TO d3_alt_study_$t");
        }
        Aggregator::resetTableCache();
        // 4) Einstellungen: Ziel übernehmen, alte Schlüssel ins Archiv
        $old = Settings::get('study', null);
        if ($old !== null) {
            Settings::set('alt_study', $old);
            $tms = (array)Settings::get('tms', []);
            if (!empty($old['target_pct']) && !isset($tms['target_pct'])) $tms['target_pct'] = (int)$old['target_pct'];
            if (!empty($old['test_date']) && !isset($tms['test_date'])) $tms['test_date'] = (string)$old['test_date'];
            Settings::set('tms', $tms);
        }
        Settings::flush();
        Db::run("DELETE FROM d3_settings WHERE k = 'study' OR k IN ('study_adapt_day', 'study_review_week') OR k LIKE 'study\\_place\\_warnings%'");
        if (Aggregator::hasTable('d3_push_sent')) Db::run("DELETE FROM d3_push_sent WHERE sent_key LIKE 'study-%' OR sent_key LIKE 'studytest-%'");
        // 5) Nur automatisch geplante Lerneinheiten aus dem Kalender entfernen
        Db::run("DELETE FROM d3_calendar_events WHERE origin = 'study'");
    }

    public static function hasColumn(string $table, string $col): bool
    {
        return (int)Db::value('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $col]) > 0;
    }

    private static function addColumn(string $table, string $col, string $def): void
    {
        if (!self::hasColumn($table, $col)) Db::run("ALTER TABLE `$table` ADD COLUMN `$col` $def");
    }

    private static function addIndex(string $table, string $name, string $cols): void
    {
        $has = (int)Db::value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$table, $name]);
        if (!$has) Db::run("ALTER TABLE `$table` ADD INDEX `$name` $cols");
    }
}
