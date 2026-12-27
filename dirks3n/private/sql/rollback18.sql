-- Rückweg von Update 15 (Migration 18). Löscht nur die neuen Tabellen, alte Daten bleiben.
DROP TABLE IF EXISTS d3_garmin_fetch_log;
DROP TABLE IF EXISTS d3_garmin_fields;
DROP TABLE IF EXISTS d3_garmin_reports;
DROP TABLE IF EXISTS d3_activity_samples;
UPDATE d3_settings SET v = '17' WHERE k = 'schema_version';
