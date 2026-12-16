-- Rückgängig für Migration 13 (Update 10, Version 2). Entfernt nur die neue Tabelle.
-- Die neuen Spalten (unit_nr, learn, end_missing) stören die alte Version nicht und bleiben.
DROP TABLE IF EXISTS d3_nw_weeks;
UPDATE d3_settings SET v = '12' WHERE k = 'schema_version';
