-- Rollback Migration 16 (Update 13). Entfernt NUR die neuen Tabellen von Update 13.
-- Lernfortschritt, Training, Kalender, Habits und alle älteren Tabellen bleiben unverändert.
-- Vorher: Sicherung "vor-update13" liegt in private/backups.
DROP TABLE IF EXISTS d3_garmin_raw;
DROP TABLE IF EXISTS d3_garmin_discovery;

DROP TABLE IF EXISTS d3_lern_imports;
DROP TABLE IF EXISTS d3_lern_extras;
DROP TABLE IF EXISTS d3_tag_kennzahlen;
-- Zusätzliche Spalten (ext_id, import_id, origin, weight, hint, qtyp, workings, label, goal_ids, import_status, stage) bleiben stehen:
-- sie stören ältere Versionen nicht, und so gehen keine Karten-/Fragen-Statistiken verloren.
UPDATE d3_settings SET v = '15' WHERE k = 'schema_version';
