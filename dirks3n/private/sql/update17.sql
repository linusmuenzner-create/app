-- Update 14 (Migration 17): Garmin-Daten-Explorer.
-- Nur eine neue Tabelle für „Auffälligkeiten“ (Befunde). Bestehende Daten werden nicht verändert. Wiederholbar.
CREATE TABLE IF NOT EXISTS d3_insights (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  day DATE NOT NULL,
  ikey VARCHAR(80) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  metric VARCHAR(40) NOT NULL DEFAULT '',
  severity VARCHAR(10) NOT NULL DEFAULT 'hinweis',
  title VARCHAR(160) NOT NULL,
  text VARCHAR(600) NOT NULL,
  data_json TEXT NULL,
  link VARCHAR(160) NOT NULL DEFAULT '',
  dismissed TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_day_key (day, ikey),
  KEY k_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
