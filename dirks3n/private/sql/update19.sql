-- Update 17 Lernphase (Migration 19): Planwechsel ab Mo 4.1.2027. Nur neue Tabelle und eine neue Spalte, bestehende Daten bleiben. Wiederholbar.

-- Planwechsel: Schnappschuss des alten Plans (für „Alten Plan wiederherstellen“), Vorschau-Liste und Zustand
CREATE TABLE IF NOT EXISTS d3_nw_switch (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  state VARCHAR(12) NOT NULL DEFAULT 'aktiv',
  switch_day DATE NOT NULL,
  pause_from DATE NULL,
  pause_to DATE NULL,
  old_version_id INT UNSIGNED NULL,
  new_version_id INT UNSIGNED NULL,
  snapshot_json LONGTEXT NULL,
  preview_json MEDIUMTEXT NULL,
  applied_at DATETIME NULL,
  confirmed_at DATETIME NULL,
  restored_at DATETIME NULL,
  note VARCHAR(300) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
