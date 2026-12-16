-- dirks3n Update 11, Teil f–k (Migration 12) rückgängig machen – nur im Notfall, vorher Sicherung!
-- Löscht nur die Tabellen von Teil f–k (Analyse-Inhalte, Karten, Übungsfragen, Antworten).
-- Plan, Fotos und alles Ältere bleiben. Danach: UPDATE d3_settings SET v = '11' WHERE k = 'schema_version';
-- Die zusätzlichen Spalten an d3_nw_uploads/d3_nw_units/d3_nw_goals stören nicht und bleiben.

DROP TABLE IF EXISTS d3_nw_answers;
DROP TABLE IF EXISTS d3_nw_questions;
DROP TABLE IF EXISTS d3_nw_cards;
DROP TABLE IF EXISTS d3_nw_items;
