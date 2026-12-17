-- Rückgängig für Migration 14 (Update 11 Hotfix). Vorher bitte die alten Dateien (Update 10 V2) wieder hochladen.
-- Entfernt nur die neuen Tabellen. Die Spalte part_id in d3_nw_plan stört die alte Version nicht und bleibt.
-- Fortschritt, Karten, Antworten und Tests sind davon nicht betroffen.
DROP TABLE IF EXISTS d3_nw_plan_versions;
DROP TABLE IF EXISTS d3_nw_parts;
UPDATE d3_settings SET v = '13' WHERE k = 'schema_version';
