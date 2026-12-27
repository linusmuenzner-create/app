-- Rückweg von Update 15 (Migration 18). Löscht nur die neuen Tabellen, alte Daten bleiben.
DROP TABLE IF EXISTS d3_garmin_fetch_log;
DROP TABLE IF EXISTS d3_garmin_fields;
DROP TABLE IF EXISTS d3_garmin_reports;
DROP TABLE IF EXISTS d3_strava_activities;
DROP TABLE IF EXISTS d3_run_metrics;
DROP TABLE IF EXISTS d3_activity_samples;
DROP TABLE IF EXISTS d3_readiness_days;
DROP TABLE IF EXISTS d3_suggestions;
DROP TABLE IF EXISTS d3_exercise_map;
ALTER TABLE d3_day_log DROP COLUMN IF EXISTS soreness;
ALTER TABLE d3_day_log DROP COLUMN IF EXISTS sore_where;
UPDATE d3_settings SET v = '17' WHERE k = 'schema_version';
