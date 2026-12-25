-- Rückgängig für Migration 17 (Update 14). Löscht nur die Befunde-Tabelle, die Update 14 angelegt hat. Alle anderen Daten bleiben.
DROP TABLE IF EXISTS d3_insights;
UPDATE d3_settings SET v = '16' WHERE k = 'schema_version';
