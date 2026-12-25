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

-- Lern-Import (B6): Protokoll jedes Imports mit Versionsstand – Grundlage für „Rückgängig“
CREATE TABLE IF NOT EXISTS d3_lern_imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unit_id INT UNSIGNED NOT NULL,
  einheit_id VARCHAR(40) NOT NULL,
  part_no TINYINT NOT NULL DEFAULT 1,
  part_of TINYINT NOT NULL DEFAULT 1,
  mode VARCHAR(12) NOT NULL DEFAULT 'neu',          -- neu | ersetzen | ergaenzung
  version INT NOT NULL DEFAULT 1,
  file_name VARCHAR(160) NOT NULL DEFAULT '',
  payload MEDIUMTEXT NOT NULL,
  summary_json TEXT NOT NULL,
  changes_json MEDIUMTEXT NULL,                     -- angelegte/geänderte Einträge (für Rückgängig)
  status VARCHAR(12) NOT NULL DEFAULT 'aktiv',      -- aktiv | rueckgaengig | ersetzt
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_unit (unit_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Begriffe, Formeln, Regeln aus dem Import (Wissen und Formel-Modus)
CREATE TABLE IF NOT EXISTS d3_lern_extras (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unit_id INT UNSIGNED NOT NULL,
  import_id INT UNSIGNED NULL,
  kind VARCHAR(8) NOT NULL,                         -- begriff | formel | regel
  ext_id VARCHAR(16) NOT NULL,
  data_json TEXT NOT NULL,
  page SMALLINT NULL,
  weight TINYINT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'aktiv',      -- aktiv | ersetzt | geloescht
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ext (unit_id, kind, ext_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Update 13 (A4): Tageskennzahlen (berechnet, jederzeit neu erzeugbar)
CREATE TABLE IF NOT EXISTS d3_tag_kennzahlen (
  day            DATE        NOT NULL,
  readiness      TINYINT UNSIGNED NULL,
  sleep_debt_min INT         NULL,
  load_acute     DOUBLE      NULL,
  load_chronic   DOUBLE      NULL,
  ramp           DOUBLE      NULL,
  data_json      MEDIUMTEXT  NULL,
  updated_at     DATETIME    NOT NULL,
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
