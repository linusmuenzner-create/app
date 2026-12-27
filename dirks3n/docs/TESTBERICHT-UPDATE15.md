# Testbericht Update 15 (Version 40, Schema 18)

Lokal getestet mit PHP 8, MariaDB, nachgebautem Garmin- und Strava-Server und Chromium (Playwright).

| Kategorie | Testdatei | Ergebnis |
|---|---|---|
| 1. Pipeline (Abruf, Staffel, Rohdaten, Felder, FIT, Lücken) | `pipeline.php`, `garmin.php` | 51/51, 32/32 |
| 1b. Garmin Connect Personal API (eingebaute Beschreibung, ApiKey-Token, Zeitraum im Pfad, Parameter-Suche, Feldnamen, ZIP) | `garmin_personal.php` | 22/22 |
| 2. Rechenkern (Korrelationen, Zeitversatz, Bereitschaft, Vorschläge, Kraft) | `kern.php`, `bereitschaft.php` | 57/57, 16/16 |
| 3. Läufe, Strava, Zonen (GAP, EF, Entkopplung, Zusammenführung, OAuth-Mock, Stabilitätsregel) | `laeufe.php` | 52/52 |
| 4. Bestehende Funktionen (Plan, Lernen, Kalender, Körper) | `run.php` (festes Datum 17.12.2026), `body.php`, `explorer.php` | 215/215, 50/50, 73/73 |
| 5. Migration und Rückweg (Schema 18, rollback18) | `migration.php` | 10/10 |
| 6. Sicherheit und Datenschutz (no-store auf allen Gesundheitsseiten, CSRF auf allen neuen Schreibaktionen, keine Strava-Secrets in Antworten, Service Worker ohne api.php) | `sicherheit.php` | 44/44 |
| 7. Oberfläche (393×852, 320×568, 744×1133, 1024×1366, hell und dunkel) | Playwright-Skript | kein seitliches Überlaufen, keine JS-Fehler, alle neuen Tippflächen mindestens 44 px |

Hinweis zu Kategorie 7: Auf „Heute“ meldet das Prüfskript zwei ältere, kleinere Flächen (Tageswahl-Pfeil 30 px breit, Wochenbalken 31 px breit). Sie sind 44 bzw. 150 px hoch und stammen nicht aus diesem Update.

Testdaten: Die Kraft-Screenshots verwenden synthetische Lyfta-Sätze nur in der lokalen Testdatenbank.
