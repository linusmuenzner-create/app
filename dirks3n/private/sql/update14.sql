-- dirks3n Update 11 (Hotfix) / intern Migration 14: stabiler, lückenloser Lernplan.
-- Läuft beim ersten Öffnen der App automatisch (vorher Sicherung "vor-stabiler-plan"). Es wird nichts gelöscht.
-- Zusätzlich (im Code): Spalte part_id in d3_nw_plan; bestehende Unterkapitel bekommen ihre festen Teile.
-- Rückgängig: private/sql/rollback14.sql

-- Feste Teile je Unterkapitel (lern_einheit_teile). Einmal nach fester Regel geschnitten und gespeichert,
-- danach nie neu nummeriert. Ändert sich der Seitenbereich (Import, Seitenende), entsteht eine neue
-- Generation; die alte bleibt mit status = 'alt' erhalten.
CREATE TABLE IF NOT EXISTS d3_nw_parts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id    INT UNSIGNED NOT NULL,
  gen        SMALLINT     NOT NULL DEFAULT 1,
  part_no    TINYINT      NOT NULL,
  part_of    TINYINT      NOT NULL,
  page_from  SMALLINT     NOT NULL,
  page_to    SMALLINT     NOT NULL,
  status     VARCHAR(10)  NOT NULL DEFAULT 'offen',  -- offen | erledigt | alt
  done_at    DATETIME     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_part (unit_id, gen, part_no),
  KEY idx_unit (unit_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Planversionen (lernplan_versionen): jede Neuplanung mit Zeitpunkt, Grund, Zuordnung Teil -> Tag,
-- Änderungsprotokoll und Ergebnis der Planprüfung. Alte Versionen bleiben erhalten.
CREATE TABLE IF NOT EXISTS d3_nw_plan_versions (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reason       VARCHAR(200) NOT NULL DEFAULT '',
  start_day    DATE         NULL,
  parts_planned SMALLINT    NOT NULL DEFAULT 0,
  pages_planned SMALLINT    NOT NULL DEFAULT 0,
  assign_json  MEDIUMTEXT   NULL,
  changes_json MEDIUMTEXT   NULL,
  check_json   MEDIUMTEXT   NULL,
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
