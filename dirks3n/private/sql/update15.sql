-- dirks3n Update 12 / intern Migration 15: Tageswerte für die neuen Startseiten-Karten.
-- Läuft beim ersten Öffnen der App automatisch (vorher Sicherung "vor-update12-design"). Es wird nichts gelöscht.
-- Nur eine neue Tabelle, keine Änderung an bestehenden Tabellen. Rückgängig: private/sql/rollback15.sql

-- Ein Eintrag je Tag: Wasser, Stimmung, Energie und "Eine Zeile am Tag".
-- Nur was du selbst einträgst. Leere Felder bleiben NULL (nichts wird geschätzt oder erfunden).
CREATE TABLE IF NOT EXISTS d3_day_log (
  day        DATE         NOT NULL,
  water_ml   SMALLINT UNSIGNED NULL,
  mood       TINYINT      NULL,      -- 1 (mies) bis 5 (super)
  energy     TINYINT      NULL,      -- 1 (leer) bis 5 (voll)
  line       VARCHAR(280) NULL,      -- ein Satz zum Tag
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zusätzlich (im Code): Spalte done_days (TEXT NULL) in d3_calendar_events – an welchen Tagen ein eigener Termin erledigt ist.
