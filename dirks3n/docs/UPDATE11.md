# Update 11: Lernphase Naturwissenschaft (Zwischenstand Teil a–e)

Vom Start (Mi, 16.12.2026) bis So, 31.1.2027 lernst du nur die vier Nat-Bücher.
Mo–Sa gibt es neuen Stoff, sonntags einen Wiederholungstest, am 31.1. den großen Abschlusstest.
Feiertage (25.12., 26.12., 1.1., 6.1.) sind frei. 24.12. und 31.12. kannst du per Schalter freigeben.

## Einspielen auf ALL-INKL (Schritt für Schritt)

1. **Sicherung:** In der App unter Profil → Sicherung & Selbsttest eine Sicherung anlegen.
   Zusätzlich im KAS (ALL-INKL) unter Datenbanken → phpMyAdmin → Exportieren die Datenbank herunterladen.
2. **Dateien hochladen:** ZIP auf dem Computer entpacken. Mit FileZilla die Ordner `private` und `public`
   in deinen dirks3n-Ordner hochladen und vorhandene Dateien überschreiben.
   `config.php` ist nicht im ZIP, deine Einstellungen bleiben.
3. **Datenbank:** Nichts von Hand ausführen. Beim nächsten Öffnen der App läuft Migration 11 automatisch.
   Vorher legt die App selbst noch eine Sicherung an („vor-lernphase-nw“).
4. **App neu laden:** Auf dem iPhone die App schließen und neu öffnen (ggf. zweimal). Unter Profil → Sicherung & Selbsttest sollte „Schema 11“ stehen. Dort kannst du auch den Selbsttest starten (147 von 147).
5. **Lernplan anlegen:** Lernen → „Lernplan fehlt“ → **Vorhandenen Stoff laden** → Vorschau prüfen → **Übernehmen und planen**.
6. **Einstellungen prüfen:** Lernen → Einstellungen & freie Tage:
   - 24.12. / 31.12. frei oder nicht,
   - Puffer (92 %),
   - Zustimmung zum kostenlosen Gemini-Tarif (nur dann werden Seitenzahlen gelesen).
7. **Optional, empfohlen:** In `config.php` `'gemini_daily_limit' => 150` eintragen (Begründung in `docs/limits.md`).

## Täglicher Ablauf

1. Lernen → Heute: die Unterkapitel des Tages im Buch lernen.
2. Pro Unterkapitel auf das Kamera-Symbol tippen → Seiten fotografieren → „Fertig – Seiten prüfen“.
   Fehlt eine Seite oder ist eine Seitenzahl unlesbar, zeigt die App das an.
3. Den Lernblock im Kalender mit „Erledigt“ abschließen und eintragen, bis zu welcher Seite du gekommen bist.
   Bist du nicht fertig geworden, verteilt der Plan den Rest automatisch neu und sagt dir das.

## Zurück (Rollback), falls etwas schiefgeht
In phpMyAdmin die Datei `private/sql/rollback11.sql` ausführen. Sie entfernt nur die neuen Tabellen.
Danach die alten Dateien wieder hochladen. Deine Sicherung aus Schritt 1 bleibt der sichere Weg zurück.

## Noch nicht enthalten (folgt)
Analyse der Fotos (Lernziele, Karten, MC-Fragen), Wiederholung nach Relevanz, Inhalte für Abschlusstest und Sonntagstest.
Details: `PROGRESS.md`.
