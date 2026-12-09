# Update 9 – Lernbereich neu (Phase 0: Aufräumen)

## Was passiert beim ersten Öffnen
1. Die App macht automatisch eine Sicherung: `private/backups/dirks3n-…-vor-lernumbau.sql.gz`.
2. Datenbank-Update 7 läuft:
   - Die 10 alten Lern-Tabellen werden **umbenannt** (`d3_study_…` → `d3_alt_study_…`). Es wird nichts gelöscht.
   - Die falschen und geratenen Aufgaben aus dem 90-min-Einstufungstest kommen in den neuen Fehler-Speicher (`d3_tms_mistakes`).
   - Dein Ziel (Prozent) und der Testtag werden übernommen (Einstellung `tms`), die alten Lern-Einstellungen heißen jetzt `alt_study`.
   - Im Kalender werden nur die automatisch geplanten Lernblöcke entfernt. Deine eigenen Termine bleiben.
3. Der Einstufungstest bleibt vollständig erhalten (Aufgaben, Durchläufe, Antworten, Ergebnis).

## Was neu bzw. anders ist
- Lernen-Tab: Einstufungstest-Karte, Hinweis auf den Lernplan ab 14.12.2026, Fehler-Log aus dem Einstufungstest.
- Startseite: Hinweis auf den Einstufungstest, bis er erledigt ist.
- Sonntags-Planung (Kalender → Woche planen): nur noch Termine + Training; der Lern-Schritt kommt mit dem neuen Lernplan zurück.
- Gewohnheit „Gelernt (TMSnat)“ bleibt; sie zählt wieder, sobald der neue Lernplan Lernzeit erfasst.
- Entfernt: alter Lernplan, Quellen, alte Tests, alte Prognose, Inhaltsverzeichnis-Fotos an die KI.

## Hochladen
Alle Dateien aus dem ZIP per FTP hochladen (bestehende überschreiben). Zusätzlich auf dem Server **löschen**:
`private/src/Study.php`, `StudyPlan.php`, `StudyTest.php`, `StudyTrack.php`, `private/sql/study.sql`, `docs/LERNEN.md`.
(Sie werden nicht mehr geladen; Löschen ist nur zum Aufräumen.)

Falls das automatische Update nicht klappt: `private/sql/update9.sql` in phpMyAdmin ausführen.

## Testen
1. App öffnen → Profil → „Sicherung & Selbsttest“ → „Selbsttest starten“: alles grün.
2. Lernen-Tab: Einstufungstest-Karte sichtbar, „Dein Lernplan – startet in … Tagen“.
3. Kalender: keine alten Lernblöcke mehr, deine Termine und Trainings sind noch da.
4. Kalender → „Woche planen“: Termine erkennen, „Wochenplan erstellen“, bestätigen.
