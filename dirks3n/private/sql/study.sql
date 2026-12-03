-- dirks3n – Lernen (TMSnat), Wochenplanung, Bewertungsversionen
-- Diese Tabellen legt die App beim ersten Öffnen des Lern-Tabs selbst an (kein phpMyAdmin nötig).

-- Quellen mit Label: original (offiziell) oder nachbau (testnah, z. B. MedGurus)
CREATE TABLE IF NOT EXISTS d3_study_sources (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  label       VARCHAR(10)  NOT NULL,                 -- original | nachbau
  name        VARCHAR(150) NOT NULL,
  publisher   VARCHAR(100) NOT NULL DEFAULT '',
  link        VARCHAR(300) NOT NULL DEFAULT '',
  subtests    VARCHAR(60)  NOT NULL DEFAULT '',      -- Kürzel, z. B. "nw,aps"
  notes       VARCHAR(500) NOT NULL DEFAULT '',
  reserve_sim TINYINT(1)   NOT NULL DEFAULT 0,       -- für Probedurchläufe reservieren
  active      TINYINT(1)   NOT NULL DEFAULT 1,
  sort        SMALLINT     NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Struktur deiner Materialien (nur Titel und Umfang, keine Inhalte) – zugleich Themen-Landkarte
CREATE TABLE IF NOT EXISTS d3_study_items (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_id    INT UNSIGNED NOT NULL,
  subtest      VARCHAR(5)   NOT NULL,                -- nw, mng, qfp, fl, tv, dt, aps, alt (entfällt), allg
  title        VARCHAR(160) NOT NULL,
  kind         VARCHAR(12)  NOT NULL DEFAULT 'kapitel',
  task_count   SMALLINT     NOT NULL DEFAULT 0,      -- Anzahl Aufgaben (bei Aufgabensets/Tests)
  minutes      SMALLINT     NOT NULL DEFAULT 0,
  status       VARCHAR(12)  NOT NULL DEFAULT 'offen',-- offen | in_arbeit | sicher | wiederholen | entfaellt
  confidence   TINYINT      NULL,                    -- Sicherheitsgefühl 1–5
  reserved     TINYINT(1)   NOT NULL DEFAULT 0,      -- für Probedurchläufe zurückgehalten
  srs_due      DATE         NULL,                    -- Wiederholung fällig am
  srs_interval SMALLINT     NOT NULL DEFAULT 0,
  last_done    DATE         NULL,
  notes        VARCHAR(300) NOT NULL DEFAULT '',
  sort         SMALLINT     NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_source (source_id),
  KEY idx_due (srs_due)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welche Aufgaben (Nummernbereich) wofür schon verwendet wurden – damit kein Original doppelt kommt
CREATE TABLE IF NOT EXISTS d3_study_usage (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id    INT UNSIGNED NOT NULL,
  from_no    SMALLINT     NOT NULL,
  to_no      SMALLINT     NOT NULL,
  test_id    INT UNSIGNED NULL,
  block_id   INT UNSIGNED NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tests: Einstufung, Kurztest (90 min), Probedurchlauf (298 min)
CREATE TABLE IF NOT EXISTS d3_study_tests (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        VARCHAR(12)  NOT NULL,                 -- einstufung | kurz | simulation
  status      VARCHAR(10)  NOT NULL DEFAULT 'geplant', -- geplant | laeuft | fertig
  planned_day DATE         NULL,
  parts_json  MEDIUMTEXT   NOT NULL,                 -- Teile: Untertest, Quelle, Label, Aufgaben-Nr., Minuten
  result_json MEDIUMTEXT   NULL,
  started_at  DATETIME     NULL,
  finished_at DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (planned_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Digitaler Antwortbogen: eine Zeile pro Aufgabe
CREATE TABLE IF NOT EXISTS d3_study_answers (
  test_id   INT UNSIGNED NOT NULL,
  part_no   SMALLINT     NOT NULL,
  task_no   SMALLINT     NOT NULL,
  subtest   VARCHAR(5)   NOT NULL,
  answer    CHAR(1)      NULL,                       -- A–E
  correct   TINYINT      NULL,                       -- 1 richtig, 0 falsch, NULL offen
  seconds   SMALLINT     NULL,
  flagged   TINYINT(1)   NOT NULL DEFAULT 0,
  cause     VARCHAR(14)  NOT NULL DEFAULT '',
  PRIMARY KEY (test_id, part_no, task_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernplan: Wochen
CREATE TABLE IF NOT EXISTS d3_study_weeks (
  week_start  DATE         NOT NULL,
  phase       VARCHAR(20)  NOT NULL,
  goal_hours  DOUBLE       NOT NULL DEFAULT 0,
  focus_json  MEDIUMTEXT   NULL,                     -- Schwerpunkte & Begründung
  engine      VARCHAR(8)   NOT NULL DEFAULT 'rules', -- ai | rules
  review_json MEDIUMTEXT   NULL,                     -- Wochenreview (Soll/Ist)
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernblöcke (Tag für Tag) – mit Ergebnis nach dem Block
CREATE TABLE IF NOT EXISTS d3_study_blocks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day         DATE         NOT NULL,
  start_time  TIME         NULL,
  minutes     SMALLINT     NOT NULL,
  subtest     VARCHAR(5)   NOT NULL,
  kind        VARCHAR(14)  NOT NULL,                 -- neu | aufgaben | wiederholung | fehleranalyse | zeitdruck | test | minimum | zusatz
  item_id     INT UNSIGNED NULL,
  label       VARCHAR(10)  NOT NULL DEFAULT '',      -- original | nachbau | ''
  title       VARCHAR(200) NOT NULL,
  instruction VARCHAR(400) NOT NULL DEFAULT '',
  task_target SMALLINT     NOT NULL DEFAULT 0,
  task_from   SMALLINT     NULL,
  task_to     SMALLINT     NULL,
  test_id     INT UNSIGNED NULL,
  status      VARCHAR(12)  NOT NULL DEFAULT 'geplant', -- geplant | erledigt | ausgelassen | verschoben
  reason      VARCHAR(300) NOT NULL DEFAULT '',      -- Grund einer Änderung
  correct     SMALLINT     NULL,
  total       SMALLINT     NULL,
  used_min    SMALLINT     NULL,
  confidence  TINYINT      NULL,
  cause       VARCHAR(14)  NOT NULL DEFAULT '',
  unclear     VARCHAR(300) NOT NULL DEFAULT '',
  done_at     DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_day (day, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernzeit (Fokus-Timer), Pausen zählen nicht
CREATE TABLE IF NOT EXISTS d3_study_sessions (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  started_at DATETIME     NOT NULL,
  minutes    DOUBLE       NOT NULL,
  subtest    VARCHAR(5)   NOT NULL DEFAULT 'allg',
  item_id    INT UNSIGNED NULL,
  block_id   INT UNSIGNED NULL,
  note       VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY idx_start (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fehler-Log mit Wiederholung (verteilte Wiederholung: 1, 3, 7, 14, 30 Tage)
CREATE TABLE IF NOT EXISTS d3_study_errors (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  subtest    VARCHAR(5)   NOT NULL,
  item_id    INT UNSIGNED NULL,
  label      VARCHAR(10)  NOT NULL DEFAULT '',
  task_ref   VARCHAR(80)  NOT NULL DEFAULT '',
  cause      VARCHAR(14)  NOT NULL,
  note       VARCHAR(300) NOT NULL DEFAULT '',
  due        DATE         NOT NULL,
  reps       TINYINT      NOT NULL DEFAULT 0,
  resolved   TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_due (resolved, due)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernscore & Prognose pro Tag (für Verlaufsdiagramm)
CREATE TABLE IF NOT EXISTS d3_study_daily (
  day          DATE         NOT NULL,
  minutes      DOUBLE       NOT NULL DEFAULT 0,
  plan_minutes DOUBLE       NOT NULL DEFAULT 0,
  score        SMALLINT     NULL,
  forecast_low SMALLINT     NULL,
  forecast_mid SMALLINT     NULL,
  forecast_high SMALLINT    NULL,
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sonntags-Planung: Wochenentwurf zum Bestätigen
CREATE TABLE IF NOT EXISTS d3_week_plans (
  week_start   DATE         NOT NULL,
  status       VARCHAR(12)  NOT NULL DEFAULT 'entwurf', -- entwurf | bestaetigt
  study_hours  DOUBLE       NOT NULL DEFAULT 0,
  notes        TEXT         NULL,
  draft_json   MEDIUMTEXT   NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  confirmed_at DATETIME     NULL,
  PRIMARY KEY (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trainingsbewertung: Versionen (alt/neu) und deine Korrekturen
CREATE TABLE IF NOT EXISTS d3_rating_versions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  workout_id  BIGINT UNSIGNED NOT NULL,
  version     SMALLINT     NOT NULL,
  score       TINYINT      NULL,
  check_score TINYINT      NULL,                     -- unabhängige Zweitprüfung
  status      VARCHAR(12)  NOT NULL DEFAULT 'ok',    -- ok | abweichung | geklaert
  reason      VARCHAR(300) NOT NULL DEFAULT '',
  analysis_json MEDIUMTEXT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_workout (workout_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_workout_overrides (
  workout_id   BIGINT UNSIGNED NOT NULL,
  duration_min DOUBLE       NULL,
  rpe          TINYINT      NULL,
  plan_day     DATE         NULL,                    -- falsche Zuordnung korrigieren
  aborted      TINYINT(1)   NOT NULL DEFAULT 0,      -- Training abgebrochen
  excluded     TINYINT(1)   NOT NULL DEFAULT 0,      -- falsche Daten → nicht bewerten
  note         VARCHAR(300) NOT NULL DEFAULT '',
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (workout_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
