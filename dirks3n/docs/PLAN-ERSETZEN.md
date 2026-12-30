# Planwechsel zur neuen Lernphase ab Mo 4.1.2027

Stand: Mi 30.12.2026, App-Version 44, Datenbank-Schema 19. Die Zahlen stammen aus der lokalen Testkopie deiner Daten (d3test). Auf dem Server können sie etwas anders sein. Die App zeigt dir vor dem Übernehmen die echten Zahlen in der Vorschau.

## 1. Bestandsaufnahme vor dem Wechsel

| Bereich | Stand |
|---|---|
| Lernplan-Einstellungen | Start 17.12.2026, Ende neuer Stoff 14.3.2027, Untertests ab 18.1.2027, Reihenfolge Chemie, Biologie, Physik, Mathematik |
| Stoff | 810 Seiten in 4 Fächern: Biologie 35 Unterkapitel / 321 Seiten, Chemie 30 / 209 (29 davon zum Lernen), Physik 30 / 137, Mathematik 28 / 151 |
| Offene Teile | 120 Teile, alle eingeplant (28.12.2026–12.3.2027, zusammen 3619 Minuten) |
| Lernblöcke im Kalender | 55 Leseblöcke erledigt (3233 Minuten), dazu geplante Blöcke ab 28.12. |
| Blöcke in der lernfreien Woche | Alter Plan: Blöcke am 2.1. und ein Sonntagstest am 3.1. (6 Blöcke, 210 Minuten) |
| Kalender | 293 Lern-Termine (Herkunft „study“), davon 6 in der lernfreien Woche. Vereinsplan, Fußball und eigene Termine sind getrennt und werden nicht angefasst. |
| Karten und Fragen | 5 Karten, 3 Übungsfragen (alle als KI-Übungsfrage gekennzeichnet) |
| Plan-Versionen | 4 Versionen, die neueste ist die alte Planung, die archiviert bleibt |
| Untertest-Simulationen aus deinen Büchern | AP 10, DiaTab 7, FL 24, MedNat 7, Quanti 7, TV 12 (noch keine erledigt) |
| Import-Stand | 1 Unterkapitel importiert, 122 offen |

## 2. Was beim Übernehmen passiert

Vorher legt die App automatisch ein Backup an (`private/backups/…-vor-planwechsel.sql.gz`).

| Bereich | gelöscht | ersetzt | bleibt |
|---|---|---|---|
| Automatisch geplante Lernblöcke vom 31.12. bis 3.1. | ja (lernfreie Woche) | | |
| Automatisch geplante Lernblöcke ab 4.1. | | ja, durch den neuen Plan | |
| Heutige Blöcke (30.12.) | | | ja |
| Erledigte Blöcke, Blöcke im Rückstand | | | ja |
| Selbst verschobene Blöcke (fest) | | | ja, Tag und Uhrzeit |
| Vereinsplan, Fußball, eigene Termine | | | ja, nie verändert |
| Karten, Fragen, Antworten, Statistik | | | ja |
| Freie Tage | | | ja, dazu neu: 2.1. und 3.1. „Lernfreie Woche“ (31.12. und 1.1. waren schon frei) |

In der Vorschau siehst du jede Zeile mit Tag, Uhrzeit und Minuten, getrennt nach „gelöscht“, „ersetzt“ und „bleibt“. Nichts wird geändert, bis du „Neuen Plan übernehmen“ bestätigst.

Der neue Plan ist eine neue Version desselben Planobjekts. Die Unterkapitel und Teile behalten ihre IDs. Der alte Plan bleibt als Plan-Version archiviert und sichtbar.

## 3. Wann der neue Plan gilt

- Vorschau: ab sofort (Lernen > Plan > „Vorschau ansehen“).
- Übernehmen: jederzeit vor dem 4.1. mit Bestätigung.
- Automatisch: am Stichtag 4.1. wird der neue Plan aktiv, falls du ihn vorher nicht übernommen hast. Der Stichtag steht in den Einstellungen (`switch_day`), nicht fest im Code.

## 4. Zurück zum alten Plan

„Alten Plan wiederherstellen“ gibt es, bis du „Neuen Plan bestätigen“ tippst. Dabei:

1. Die App legt zuerst ein Backup an.
2. Die neu geplanten Blöcke, ihre Kalender-Einträge und Planzeilen werden entfernt.
3. Alle Blöcke, Kalender-Einträge, Planzeilen, freien Tage und Einstellungen von vor dem Wechsel kommen zurück, mit denselben IDs.
4. Was du in der Zwischenzeit erledigt hast, bleibt erledigt.
5. Eine Plan-Version „Alter Plan wiederhergestellt“ wird angelegt.

Wichtig: Wenn du den alten Plan wiederherstellst und nichts weiter tust, wird der neue Plan am 4.1. trotzdem automatisch aktiv. So steht es auch in der App.

## 5. Datenbank

- Migration 19 (`private/sql/update19.sql`): neue Tabelle `d3_nw_switch` (Zustand des Wechsels mit Schnappschuss) und neue Spalte `d3_nw_plan.slot` (markiert Puffer-Zeilen). Läuft automatisch beim ersten Öffnen nach dem Hochladen. Vorher legt die App ein Backup `…-vor-lernphase` an. Die Migration kann man mehrmals laufen lassen, ohne dass etwas doppelt entsteht.
- Rollback (`private/sql/rollback19.sql`): entfernt Tabelle und Spalte wieder und setzt das Schema auf 18. Vorher bitte in der App „Alten Plan wiederherstellen“ benutzen, falls der neue Plan schon übernommen ist.
- Getestet: Migration 15 bis 19 auf einer Kopie, dann alle Rollbacks, dann wieder Migration. Die Daten waren danach identisch (Prüfsummen gleich).
