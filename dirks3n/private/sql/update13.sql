-- dirks3n Update 10 (Version 2) / intern Migration 13: Lernphase bis 14.2.2027, Wochenpensum in Minuten, Untertests ab 11.1.
-- Läuft beim ersten Öffnen der App automatisch (vorher Sicherung "vor-wochenpensum"). Es wird nichts gelöscht.
-- Zusätzlich (im Code): neue Spalten unit_nr, learn, end_missing in d3_nw_units; 24.12. und 31.12. werden freie Tage.
-- Rückgängig: private/sql/rollback13.sql

-- Wochenpensum (lern_wochenpensum): berechnete Minuten mit Aufschlüsselung und deine eingeplanten Minuten
CREATE TABLE IF NOT EXISTS d3_nw_weeks (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  monday           DATE         NOT NULL,
  minutes_total    SMALLINT     NOT NULL DEFAULT 0,
  minutes_planned  SMALLINT     NOT NULL DEFAULT 0,
  breakdown_json   MEDIUMTEXT   NULL,
  accepted_at      DATETIME     NULL,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_week (monday)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
