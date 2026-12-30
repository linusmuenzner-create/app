-- Rückweg von Update 17 Lernphase (Migration 19). Vorher bitte „Alten Plan wiederherstellen“ in der App nutzen,
-- solange der neue Plan nicht bestätigt ist. Danach löscht dieses Skript nur die neue Tabelle und die neue Spalte.
-- Alte Daten (Einheiten, Fortschritt, Karten, Fragen, Tests) bleiben unverändert.
DROP TABLE IF EXISTS d3_nw_switch;
ALTER TABLE d3_nw_plan DROP COLUMN IF EXISTS slot;
DELETE FROM d3_free_days WHERE kind = 'eigen' AND reason = 'Lernfreie Woche';
UPDATE d3_settings SET v = '18' WHERE k = 'schema_version';
