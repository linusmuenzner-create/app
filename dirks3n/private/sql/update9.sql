-- dirks3n Update 9 (Lernumbau, Phase 0): alter Lernbereich ins Archiv, Einstufungstest bleibt.
-- Wird beim ersten Öffnen der App automatisch ausgeführt (Sicherung "vor-lernumbau" vorher, Migration 7).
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
UPDATE d3_settings SET v = '7' WHERE k = 'schema_version';
