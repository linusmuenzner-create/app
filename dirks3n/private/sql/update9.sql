-- dirks3n Update 9 (Lernbereich neu): alter Lernbereich ins Archiv, Einstufungstest bleibt.
-- Wird beim ersten Öffnen der App automatisch ausgeführt (Sicherung "vor-lernumbau" vorher, Migration 7 und 8).
-- Nur falls das nicht klappt: in phpMyAdmin ausführen. Es wird nichts gelöscht – die alten Tabellen
-- bekommen nur einen neuen Namen (d3_alt_study_...). Fehler bei RENAME = schon umbenannt, einfach weiter.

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

-- Neuer Lernbereich: Fehler (vorerst aus dem Einstufungstest)
CREATE TABLE IF NOT EXISTS d3_tms_mistakes (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  source     VARCHAR(12)  NOT NULL DEFAULT 'einstufung',
  run_id     INT UNSIGNED NULL,
  task_code  VARCHAR(20)  NOT NULL DEFAULT '',
  subtest    VARCHAR(5)   NOT NULL DEFAULT '',
  topic      VARCHAR(120) NOT NULL DEFAULT '',
  cause      VARCHAR(14)  NOT NULL DEFAULT 'wissen',
  note       VARCHAR(300) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_run (source, run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stoff: Bücher, Kapitel, Abschnitte, Simulationen, Einleitungen (Seed aus private/data/tms_stoff.php, in der Prüfansicht änderbar)
CREATE TABLE IF NOT EXISTS d3_tms_units (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind          VARCHAR(12)  NOT NULL,                 -- hinweise | abschnitt | einleitung | simulation
  subtest       VARCHAR(5)   NOT NULL,
  book          VARCHAR(10)  NOT NULL,                 -- bio | chemie | physik | mathe | mng | qfp | fl | tv | dt | aps
  chapter       VARCHAR(10)  NOT NULL DEFAULT '',
  chapter_title VARCHAR(120) NOT NULL DEFAULT '',
  code          VARCHAR(12)  NOT NULL,                 -- z. B. 4.6, S3, E, H
  title         VARCHAR(160) NOT NULL DEFAULT '',
  page_from     SMALLINT     NULL,
  page_to       SMALLINT     NULL,
  est_end       TINYINT(1)   NOT NULL DEFAULT 0,       -- Ende geschätzt (Quelle sagte „Ende?“)
  sim_no        SMALLINT     NULL,
  sol_page      SMALLINT     NULL,
  extra_json    TEXT         NULL,
  reserved      TINYINT(1)   NOT NULL DEFAULT 0,       -- für die Generalproben (Phase C) reserviert
  sort          INT          NOT NULL DEFAULT 0,
  pages_done_to SMALLINT     NULL,                     -- bis zu dieser Seite gelesen
  done          TINYINT(1)   NOT NULL DEFAULT 0,
  done_at       DATETIME     NULL,
  hard          TINYINT(1)   NOT NULL DEFAULT 0,       -- im Sonntags-Check-in als schwer markiert
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_unit (book, code),
  KEY idx_kind (kind, subtest)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernplan: einzelne Einheiten Tag für Tag
CREATE TABLE IF NOT EXISTS d3_tms_sessions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day         DATE         NOT NULL,
  start_time  TIME         NULL,
  minutes     SMALLINT     NOT NULL,
  kind        VARCHAR(14)  NOT NULL,
  unit_id     INT UNSIGNED NULL,
  subtest     VARCHAR(5)   NOT NULL DEFAULT '',
  book        VARCHAR(10)  NOT NULL DEFAULT '',
  title       VARCHAR(200) NOT NULL DEFAULT '',
  detail      VARCHAR(600) NOT NULL DEFAULT '',
  page_from   SMALLINT     NULL,
  page_to     SMALLINT     NULL,
  ref_json    TEXT         NULL,
  phase       CHAR(1)      NOT NULL DEFAULT 'A',
  plan_key    VARCHAR(60)  NOT NULL DEFAULT '',
  status      VARCHAR(10)  NOT NULL DEFAULT 'geplant', -- geplant | erledigt | verpasst
  fix         TINYINT(1)   NOT NULL DEFAULT 0,
  started_at  DATETIME     NULL,
  done_at     DATETIME     NULL,
  used_min    SMALLINT     NULL,
  import_done TINYINT(1)   NOT NULL DEFAULT 0,
  result_json TEXT         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (day, status),
  KEY idx_unit (unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Automatische Verschiebungen (mit Rückgängig)
CREATE TABLE IF NOT EXISTS d3_tms_moves (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_type  VARCHAR(10)  NOT NULL,                    -- lernen | training
  title      VARCHAR(200) NOT NULL DEFAULT '',
  from_json  TEXT         NOT NULL,
  to_json    TEXT         NOT NULL,
  reason     VARCHAR(200) NOT NULL DEFAULT '',
  undo_json  TEXT         NULL,
  seen       TINYINT(1)   NOT NULL DEFAULT 0,
  undone_at  DATETIME     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Simulationen: Ergebnis (richtig von X, Zeit, falsche Nummern)
CREATE TABLE IF NOT EXISTS d3_tms_sims (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NULL,
  unit_id    INT UNSIGNED NULL,
  subtest    VARCHAR(5)   NOT NULL,
  sim_no     SMALLINT     NULL,
  correct    SMALLINT     NOT NULL,
  total      SMALLINT     NOT NULL,
  seconds    INT          NOT NULL DEFAULT 0,
  wrong_json TEXT         NULL,
  hardest    VARCHAR(120) NOT NULL DEFAULT '',
  context    VARCHAR(12)  NOT NULL DEFAULT 'uebung',  -- uebung | generalprobe
  day        DATE         NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sub (subtest, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernfragen (aus deinem Claude-Chat importiert) – werden nie automatisch gelöscht
CREATE TABLE IF NOT EXISTS d3_tms_questions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NULL,
  book        VARCHAR(10)  NOT NULL,
  chapter     VARCHAR(10)  NOT NULL DEFAULT '',
  typ         VARCHAR(8)   NOT NULL,                   -- mc | frei | rechnen
  frage       TEXT         NOT NULL,
  optionen_json TEXT       NULL,
  loesung     TEXT         NOT NULL,
  erklaerung  TEXT         NULL,
  norm        VARCHAR(190) NOT NULL DEFAULT '',
  difficult   TINYINT(1)   NOT NULL DEFAULT 0,
  flagged     TINYINT(1)   NOT NULL DEFAULT 0,          -- „falsch generiert“ gemeldet
  ef          DOUBLE       NOT NULL DEFAULT 2.5,
  interval_d  SMALLINT     NOT NULL DEFAULT 0,
  reps        SMALLINT     NOT NULL DEFAULT 0,
  due         DATE         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_book (book, chapter),
  KEY idx_norm (book, norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Karteikarten (SM-2) – werden nie automatisch gelöscht
CREATE TABLE IF NOT EXISTS d3_tms_cards (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NULL,
  book        VARCHAR(10)  NOT NULL,
  chapter     VARCHAR(10)  NOT NULL DEFAULT '',
  art         VARCHAR(8)   NOT NULL DEFAULT 'begriff',  -- begriff | formel | regel
  vorne       TEXT         NOT NULL,
  hinten      TEXT         NOT NULL,
  norm        VARCHAR(190) NOT NULL DEFAULT '',
  difficult   TINYINT(1)   NOT NULL DEFAULT 0,
  flagged     TINYINT(1)   NOT NULL DEFAULT 0,
  ef          DOUBLE       NOT NULL DEFAULT 2.5,
  interval_d  SMALLINT     NOT NULL DEFAULT 0,
  reps        SMALLINT     NOT NULL DEFAULT 0,
  lapses      SMALLINT     NOT NULL DEFAULT 0,
  due         DATE         NULL,
  last_review DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_due (due),
  KEY idx_book (book, chapter),
  KEY idx_norm (book, norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jede Antwort (Karten, Fragen, Zwischentest, Boss) – für Ampel, Statistik, Fehleranalyse
CREATE TABLE IF NOT EXISTS d3_tms_answers (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_type  CHAR(1)      NOT NULL,                     -- q = Frage, c = Karte
  item_id    INT UNSIGNED NOT NULL,
  book       VARCHAR(10)  NOT NULL DEFAULT '',
  chapter    VARCHAR(10)  NOT NULL DEFAULT '',
  correct    TINYINT(1)   NOT NULL,
  grade      TINYINT      NULL,
  mode       VARCHAR(12)  NOT NULL DEFAULT '',
  ms         INT          NULL,
  ref_id     INT UNSIGNED NULL,                         -- Zwischentest/Boss
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_item (item_type, item_id),
  KEY idx_created (created_at),
  KEY idx_book (book, chapter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zwischentests und Wochen-Boss
CREATE TABLE IF NOT EXISTS d3_tms_quizzes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        VARCHAR(12)  NOT NULL,                    -- zwischentest | boss | uebung
  session_id  INT UNSIGNED NULL,
  status      VARCHAR(10)  NOT NULL DEFAULT 'offen',    -- offen | fertig
  items_json  MEDIUMTEXT   NOT NULL,
  result_json MEDIUMTEXT   NULL,
  started_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_kind (kind, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Motivation: XP-Ereignisse (jede Sache zählt nur einmal)
CREATE TABLE IF NOT EXISTS d3_tms_xp (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  kind       VARCHAR(20)  NOT NULL,
  ref        VARCHAR(60)  NOT NULL,
  xp         SMALLINT     NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_xp (kind, ref),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nur von Hand (die App macht das selbst): alte Tabellen ins Archiv
RENAME TABLE d3_study_sources TO d3_alt_study_sources;
RENAME TABLE d3_study_items TO d3_alt_study_items;
RENAME TABLE d3_study_usage TO d3_alt_study_usage;
RENAME TABLE d3_study_tests TO d3_alt_study_tests;
RENAME TABLE d3_study_answers TO d3_alt_study_answers;
RENAME TABLE d3_study_weeks TO d3_alt_study_weeks;
RENAME TABLE d3_study_blocks TO d3_alt_study_blocks;
RENAME TABLE d3_study_sessions TO d3_alt_study_sessions;
RENAME TABLE d3_study_errors TO d3_alt_study_errors;
RENAME TABLE d3_study_daily TO d3_alt_study_daily;
DELETE FROM d3_calendar_events WHERE origin = 'study';
UPDATE d3_settings SET k = 'alt_study' WHERE k = 'study';
ALTER TABLE d3_calendar_events ADD COLUMN fixed TINYINT(1) NOT NULL DEFAULT 0;
UPDATE d3_settings SET v = '8' WHERE k = 'schema_version';
