-- Rückgängig für Migration 15 (Update 12). Vorher bitte die alten Dateien (Update 11 Hotfix) wieder hochladen.
-- Entfernt nur die Tabelle der Tageswerte (Wasser, Stimmung, Energie, Tageszeile). Alles andere bleibt.
-- Achtung: Die dort eingetragenen Werte sind danach weg. Wer sie behalten will, sichert vorher die Tabelle d3_day_log.
DROP TABLE IF EXISTS d3_day_log;
UPDATE d3_settings SET v = '14' WHERE k = 'schema_version';
-- Die Spalte done_days in d3_calendar_events stört die alte Version nicht und bleibt.
