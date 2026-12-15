-- dirks3n Update 11 rückgängig machen (nur im Notfall, vorher Sicherung!).
-- Löscht AUSSCHLIESSLICH die Tabellen, die Update 11 neu angelegt hat. Alle älteren Daten bleiben.
-- Danach die Dateien von Update 10 wieder hochladen und in der Tabelle d3_settings den Eintrag
-- 'schema_version' auf 10 setzen:  UPDATE d3_settings SET v = '10' WHERE k = 'schema_version';
-- (Lerneinheiten der Phase NW im Kalender verschwinden beim nächsten Neuplanen von selbst.)

DROP TABLE IF EXISTS d3_nw_tests;
DROP TABLE IF EXISTS d3_nw_pages;
DROP TABLE IF EXISTS d3_nw_uploads;
DROP TABLE IF EXISTS d3_free_days;
DROP TABLE IF EXISTS d3_nw_plan;
DROP TABLE IF EXISTS d3_nw_goals;
DROP TABLE IF EXISTS d3_nw_units;
DROP TABLE IF EXISTS d3_nw_chapters;
DROP TABLE IF EXISTS d3_nw_subjects;
