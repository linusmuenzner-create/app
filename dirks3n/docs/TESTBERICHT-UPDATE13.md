# Testbericht Update 12+13

Stand: 25.12.2026, Version 35, Datenbank-Schema 16. Getestet lokal mit PHP 8, MariaDB und Chromium (Playwright).
Alle Testdateien liegen in `private/tests/`. Die meisten laufen in einer Transaktion und hinterlassen keine Daten.

## 1. Ergebnisse

| Nr. (TEIL D) | Test | Befehl | Ergebnis |
|---|---|---|---|
| 1 | Migration: Prüfsummen vor/nach, Rollback, erneute Migration | `php private/tests/migration.php` | **10/10** |
| 2 | Plan: Invarianten B10 und Update 11, Property-Tests, Randfälle | `php private/tests/phasen.php 100` und `php private/tests/stabil.php 200` | **16/16** und **31/31** |
| 3 | Sonntagsberechnung, Wochenpensum, Obergrenze | im Selbsttest und in `lernpool.php` | grün |
| 4 | Import (Beispiel, jede Prüfregel, mehrteilig, Reimport, Rückgängig, Fehlerbericht, Unicode/LaTeX) | `php private/tests/lernimport.php` | **30/30** |
| 5 | Fragen-Auswahl, 70-Tage-Simulation (keine Doppelten, nichts vergessen, nie nach 7.5.) | `php private/tests/lernpool.php` | **11/11** |
| 6 | Karten-Modi (Zustand bei Abbruch, Tippfehler, Wischen, Tastatur) | Playwright (`modes.js`) + `lernpool.php` | ohne Fehler |
| 7 | Garmin: Token, 429, 5xx, Doppelte, nachträgliche Änderung, Zeitzonen/Sommerzeit, fehlende Felder, leere Tage, Entdeckungslauf, Sperrdatei, FIT/CSV, Kurzbefehl 401 | `php private/tests/garmin.php` und `body.php` | **32/32** und **50/50** |
| 8 | Analyse: Normalwerte mit Lücken, Bereitschaft mit festen Werten, „unvollständig“, Fitness-Alter mit Randwerten, keine Zahl ohne Profil | `body.php` | in den 50/50 enthalten |
| 9 | Sicherheit (siehe Abschnitt 3) | `php private/tests/sicherheit.php http://127.0.0.1:8080 BENUTZER PASSWORT` | **30/30** |
| 10 | Bildschirme: 9 Größen × 19 Seiten × 2 Stile = 342 Ansichten | Playwright (`matrix.js`) | **342/342** ohne Überlauf und ohne Konsolenfehler |
| 11 | Vorher/Nachher | `screenshots/vorher-nachher.html` | 11 Paare (iPhone und iPad) |
| – | Selbsttest (auch in der App) | `php private/tests/run.php` | **215/215**, jetzt mit festem Datum 17.12.2026 |
| – | Kalender-Schnelleingabe | `node private/tests/nlparse.test.js` | **101/101** Sätze |

Hinweise:
- `body.php` erwartet ein festes Datum: `faketime '2027-03-10 12:00:00' php private/tests/body.php` (die Testdaten liegen im März 2027).
- `migration.php` braucht das Recht, eine Datenbank anzulegen. Das geht nur lokal, nicht auf ALL-INKL. Es arbeitet auf einer Kopie und löscht sie danach.
- `sicherheit.php` prüft den laufenden Server von außen. Es ändert nur den Zähler des Rate-Limits und setzt ihn am Ende zurück.

### Was beim Testen gefunden und behoben wurde
1. **Ingest-Endpunkt ohne Token gab Fehler 500 statt 401.** Ursache: fehlender Token wurde nicht abgefangen. Behoben, Test ergänzt.
2. **Datei-Upload prüfte Typ und Größe nicht.** Jetzt: nur FIT oder CSV/Text, höchstens 15 MB je Datei, Binärdateien mit falscher Endung werden abgelehnt.
3. **Garmin-Link in den Einstellungen führte nach dem Umbau ins Leere.** Behoben.
4. **Große Zahlen auf Körper und Lernen hatten keine Formatierung** (falscher Klassenname). Behoben.
5. **Schmale zweite Spalte auf dem iPhone** (Körper-Seite). Behoben.
6. **Zu kleine Tippflächen** (Heute: Tag vor/zurück, Aktualisieren, Wasserziel; Import-Liste; Kalender-Ebenen; Darstellung). Jetzt mindestens 44 px auf Touch-Geräten.
7. **Kontrast** (axe): Status-Schilder „offen“ und aktive Unternavigation. Von 248 auf 3 Stellen reduziert (Rest knapp unter 4,5 : 1).
8. **Kalender-Barrierefreiheit:** falsche Rolle „tablist“ für die Wochenleiste, scrollbarer Bereich nicht per Tastatur erreichbar. Behoben.
9. **Selbsttest war datumsabhängig** (7 Tests rot mit heutigem Datum). Jetzt festes Testdatum 17.12.2026: 215/215 an jedem Tag.

## 2. Bildschirme und Barrierefreiheit
- Größen: iPhone 393×852, iPad mini 744×1133, iPad 820×1180, iPad Pro 11" 834×1194, iPad Pro 13" 1024×1366, geteilte Breiten 320, 375, 507, 678.
- Seiten: Heute, Lernen (Heute, Plan, Karten, Tests, Wissen, Import), Karten-Modi (Umdrehen, Test), Training, Körper, Kalender, Coach, Statistik,
  Einstellungen, Garmin, Datei-Import, Kurzbefehl, KI-Freigabe.
- Hell und dunkel: alle Ansichten.
- axe (WCAG 2 A/AA) auf allen Seiten am iPhone: 3 Kontrast-Stellen knapp unter Norm, sonst keine Befunde.
- Tippflächen (Touch-Emulation): alle Knöpfe ≥ 44 px, außer 3 Text-Links im Fließtext.
- Ladezeit lokal: Anmeldung bis Startseite etwa 1,9 s. JS und CSS zusammen etwa 1,25 MB (nicht komprimiert). Danach kommen sie aus dem Service Worker.

## 3. Sicherheit
| Prüfung | Ergebnis |
|---|---|
| Ohne Anmeldung: Körper, KI-Freigabe, Garmin, Token, Lernen, Tag → 401 | ok |
| `Cache-Control: no-store` auf allen Gesundheits-Antworten | ok |
| CSRF-Token fehlt → 403 bei allen schreibenden Aktionen (7 geprüft, gilt zentral für alle POST) | ok |
| Upload: falscher Typ, Binärdatei mit .csv, kaputte FIT-Datei → verständlich abgelehnt | ok |
| Ingest: ohne Token 401, falscher Token 401, ab Aufruf 61 pro Stunde 429 | ok |
| Service Worker: alle `.php`-Aufrufe gehen am Cache vorbei | ok |
| Schlüssel aus `config.php` stehen in keiner öffentlichen Datei und keinem Protokoll | ok |
| Garmin-Schlüssel: verschlüsselt (libsodium, sonst OpenSSL AES-256-GCM), Schlüssel zum Entschlüsseln außerhalb des Web-Ordners, Anzeige nur maskiert | ok |
| Kurzbefehl-Token: nur als Hash gespeichert, einmal sichtbar | ok |
| `private/` nicht über das Web erreichbar | ok |
| Offline: keine Gesundheitsdaten im Gerät | ok |

## 4. Alt/Neu: wo ist was hin?

| Vorher (Update 11) | Jetzt (Update 12+13) |
|---|---|
| Unten 6 Tabs: Heute, Training, Lernen, Kalender, Statistik, Coach | iPhone: Heute, Lernen, Training, Körper, **Mehr**. iPad: Seitenleiste mit allen Bereichen |
| Kalender (Tab) | iPhone: Mehr → Kalender. iPad: Seitenleiste |
| Statistik (Tab) | iPhone: Mehr → Statistik. iPad: Seitenleiste |
| Coach (Tab) | iPhone: Mehr → Coach. iPad: Seitenleiste |
| Profil (oben rechts) | **Einstellungen** (Mehr → Einstellungen, iPad unten in der Seitenleiste). Profilsymbol oben bleibt |
| Bereitschaft auf Heute | bleibt auf Heute, Details auf der neuen Seite **Körper** |
| Heute: lange Liste mit allen Karten | Heute: höchstens 6 Karten, Reihenfolge über „Karten anpassen“ |
| Lernen: Heute, Plan, Woche, Karten, Statistik, Stärken, Stoff, Wissen, Einstellungen | Lernen: **Heute, Plan, Karten, Tests, Wissen, Import** |
| Lernen → Woche | Lernen → Plan → „Woche“ |
| Lernen → Plan (Tag für Tag) | Lernen → Plan → „Tag für Tag“ |
| Lernen → Wochenpensum | Lernen → Plan → „Wochenpensum“ |
| Lernen → Statistik, Stärken | Lernen → Wissen (Zielnähe, Serie, 14 Tage, Stufen). Unten auf Wissen: Links „Statistik (alt)“ und „Stärken“ |
| Lernen → Stoff, Einstellungen | Lernen → Plan (Links „Stoff“ und Einstellungen) |
| Foto-Upload je Unterkapitel | unverändert, in der Einheit (Lernen → Plan → Tag für Tag → Einheit) |
| Einstufungstest | unverändert, über Heute |
| Profil → Garmin | Einstellungen → Garmin, zusätzlich „Jetzt abrufen“ |
| Profil → iPhone-Kurzbefehl (Token in config.php) | Einstellungen → Apple-Health-Kurzbefehl (Token in der App erzeugen; der alte Token aus config.php gilt weiter) |
| – | neu: Einstellungen → Dateien importieren (FIT/CSV) |
| – | neu: Einstellungen → KI und Gesundheitswerte (Standard aus) |
| Training: Heute, Verein, Woche, Plan, Übungen, Verlauf, Mobility | unverändert (neues Design) |
