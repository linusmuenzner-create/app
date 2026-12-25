-- Update 13 (Migration 16): Garmin, Tageskennzahlen, neuer Lern-Tab.
-- Nur neue Tabellen. Bestehende Daten werden nicht verändert. Wiederholbar (IF NOT EXISTS).

-- Garmin: Rohantworten (unbegrenzt aufbewahrt, Export als ZIP), Entdeckungsläufe
CREATE TABLE IF NOT EXISTS d3_garmin_raw (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dtype VARCHAR(24) NOT NULL,
  endpoint VARCHAR(255) NOT NULL,
  day DATE NOT NULL,
  natural_id VARCHAR(255) NOT NULL,
  json MEDIUMTEXT NOT NULL,
  hash CHAR(40) NOT NULL,
  fetched_at DATETIME NOT NULL,
  UNIQUE KEY uq_nat (natural_id),
  KEY k_type_day (dtype, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_garmin_discovery (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id VARCHAR(16) NOT NULL,
  endpoint VARCHAR(255) NOT NULL,
  label VARCHAR(160) NOT NULL DEFAULT '',
  http_status SMALLINT NULL,
  fields TEXT NULL,
  records INT NOT NULL DEFAULT 0,
  oldest DATE NULL,
  max_days SMALLINT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  KEY k_run (run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
