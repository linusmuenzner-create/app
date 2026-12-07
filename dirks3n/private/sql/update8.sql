-- dirks3n Update 8: Vereinsplan (Pflicht-Einheiten), Trainings von Hand / bearbeitet, Doppelte
-- Wird beim ersten Öffnen der App automatisch ausgeführt (mit Sicherung vorher, Migration 6).
-- Nur falls das nicht klappt: in phpMyAdmin ausführen. Es wird nichts gelöscht, bestehende Daten bleiben.

CREATE TABLE IF NOT EXISTS d3_club_plans (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_duty_units (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_workout_pairs (
    a_id BIGINT UNSIGNED NOT NULL,
    b_id BIGINT UNSIGNED NOT NULL,
    same TINYINT(1) NOT NULL,
    decided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (a_id, b_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Deine Version über importierten Trainings (Original bleibt in d3_workouts unverändert).
-- Meldet phpMyAdmin „Duplicate column“, sind die Spalten schon da – dann ist alles in Ordnung.
ALTER TABLE d3_workout_overrides
  ADD COLUMN activity VARCHAR(80) NULL,
  ADD COLUMN category VARCHAR(20) NULL,
  ADD COLUMN start_at DATETIME NULL,
  ADD COLUMN distance_km DOUBLE NULL,
  ADD COLUMN avg_hr DOUBLE NULL,
  ADD COLUMN location VARCHAR(120) NULL,
  ADD COLUMN intervals_json TEXT NULL,
  ADD COLUMN hidden TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN merged_into BIGINT UNSIGNED NULL,
  ADD COLUMN edited TINYINT(1) NOT NULL DEFAULT 0;
