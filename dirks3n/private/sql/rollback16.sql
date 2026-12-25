-- Rollback Migration 16 (Update 13). Entfernt NUR die neuen Tabellen von Update 13.
-- Lernfortschritt, Training, Kalender, Habits und alle älteren Tabellen bleiben unverändert.
-- Vorher: Sicherung "vor-update13" liegt in private/backups.
DROP TABLE IF EXISTS d3_garmin_raw;
DROP TABLE IF EXISTS d3_garmin_discovery;
UPDATE d3_settings SET v = '15' WHERE k = 'schema_version';
