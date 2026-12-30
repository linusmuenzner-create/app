# Testbericht Update 17 Lernphase (Version 44)

Stand 30.12.2026, lokale Testkopie deiner Daten (MariaDB, PHP 8). Alle Tests laufen in einer Transaktion und machen am Ende alles rückgängig.

## Neuer Test: `private/tests/lernphase.php` – 50/50 bestanden

Aufruf mit 30 Zufallsfällen: `php private/tests/lernphase.php 30` (auch mit 60 geprüft, ebenfalls 50/50). Geprüft wird:

- Stichtag: Vor dem 4.1. gelten die alten Regeln, ab dem 4.1. automatisch die neuen. Der Stichtag steht in den Einstellungen.
- Vorschau: Die Listen „gelöscht / ersetzt / bleibt“ stimmen, und die Datenbank ist danach unverändert (gleiche Prüfsumme). Übernehmen geht nur mit Bestätigung.
- Lernfreie Woche: kein Block, kein Test, kein Sonntagstest am 3.1. Freie Tage für 2.1. und 3.1., Silvester und Neujahr bleiben. Keine Sonntagsnachricht am 3.1. um 18 Uhr. Die Lernserie reißt nicht ab.
- Was bleibt: Heute, Erledigtes, selbst gesetzte Blöcke (Tag und Uhrzeit), feste Termine. Unterkapitel und Teile behalten ihre IDs.
- Alle 9 Regeln nach dem Wechsel, nach dem Puffern, am Stichtag automatisch und in 30 Zufallsständen (Chemie-Fortschritt, freie Tage, neu oder behalten).
- Puffer jede Woche bis 13.3. Ein verpasster Tag wandert in den Puffer. Ist der Samstag frei, liegt der Puffer am Freitag.
- Phasen: nur Chemie in Phase 1, Phase 2 verzahnt (mindestens zwei Fächer je Woche), kein neuer Stoff nach 13.3., Untertests erst ab 18.1. Freie Tage 6.1., 26.3., 29.3. und 1.5. ohne Block. Letzte Woche leicht, Fr 7.5. kein Test, Sa 8.5. nichts.
- Probetests: Termine, volle Länge = 298 Minuten in 2 Teilen, Blöcke im Kalender. Auswertung je Untertest. KI-Fragen sind nie ORIGINAL. Der Satz „Schätzung, keine Garantie“ steht dabei, ein Prozentrang wird nicht berechnet. Fehlende Aufgaben werden ehrlich gemeldet.
- Sonntagspensum und erste Woche: Die Vorschau wird am 2.1. einmal gerechnet und bleibt am 3.1. gleich. Keine Montag-Warnung am 4.1., aber am 11.1., wenn kein Pensum festgelegt ist.
- „Importiere heute“ für heute und den nächsten Lerntag.
- Wiederherstellen: Blöcke, Planzeilen, Kalender, freie Tage und Einstellungen sind genau wie vorher. Erledigtes bleibt. Ein zweites Wiederherstellen wird abgelehnt. Nach „Bestätigen“ gibt es kein Wiederherstellen mehr.
- Randfälle: nur 60 Minuten am Tag führt zu „passt nicht“ mit Optionen. Ist Chemie am 18.1. noch ganz offen, wird sie zuerst nachgeholt.
- Selbsteinschätzung: 1 (schwach) kommt vor 5 (stark). Leer setzt die Einschätzung zurück.

## Migration und Rollback – `migration.php` 10/10

Getestet auf einer Kopie der Datenbank:
1. Migrationen 16 bis 19 laufen durch, vorher entsteht das Backup „vor-lernphase“.
2. Dann laufen alle Rollbacks (19, 18, 17, 16).
3. Dann laufen die Migrationen noch einmal.

Danach sind die Daten identisch (Prüfsummen gleich).

## Bestehende Tests

| Test | Ergebnis | Bemerkung |
|---|---|---|
| bereitschaft | 16/16 | |
| body | 50/50 | |
| explorer | 73/73 | |
| fragen16 | 19/19 | |
| garmin | 32/32 | |
| garmin_fehler | 38/38 | |
| garmin_personal | 22/22 | |
| heute16 | 28/28 | |
| kern | 57/57 | |
| laeufe | 52/52 | |
| lernimport | 30/30 | |
| lernpool | 11/11 | |
| pipeline | 51/51 | |
| sicherheit | 58/58 | Login, Zugriffsschutz, keine Schlüssel im Frontend |
| stabil | 31/31 | |
| training16 | 35/35 | |
| ziele16 | 26/26 | |
| phasen | 14/16 | Vorher 13/16. Die zwei übrigen Fehler gibt es genauso mit Version 43 (geprüft mit einer Kopie des letzten Stands). Beide Fälle planen ab einem Tag, der heute schon vorbei ist. |
| run | 38/39 | Alter, bekannter Fehler. Der Test nimmt ein festes Datum (17.12.) und verschiebt auf einen Tag mehr als 4 Wochen danach. |

Behoben, mit dem Test gefunden: Eine heute geplante Planzeile blieb „geplant“, obwohl ihr Teil schon anders erledigt war (das ergab eine „verwaiste Zeile“). Sie wird jetzt als erledigt markiert.

## Oberfläche

- Layout-Prüfung (`tools/layout-audit`): 912 Ansichten (iPhone 393×852, 320×568, iPad 744×1133 und 1024×1366; hell und dunkel; volle, teilweise und leere Daten, Netzfehler, lange Texte, Schrift 130 %). Ergebnis: **0 Fehler**. Bericht: `docs/layout-audit/LAYOUT-BERICHT-UPDATE17-LERNPHASE.md`.
- Behoben auf dem Weg dorthin:
  - Der Zeitstrahl ragte 4 Pixel über den Rand.
  - Ein sehr langer Titel in „Importiere heute“ brach nicht um.
  - Vergangene Tage in „Tag für Tag“ waren zu blass (Kontrast).
- Ablauf im Browser durchgespielt:
  - Vorschau, Übernehmen mit Rückfrage und Warteanzeige.
  - Heute mit „Neuer Plan übernommen“ und „Plan angepasst“.
  - Probetest am 7.3. mit Uhr und einer Antwort.
  - Alten Plan wiederherstellen.
  - Keine Fehler in der Browser-Konsole. Danach wurde die Testdatenbank auf den Stand davor zurückgesetzt.
- Bilder: `screenshots/update17-lernphase/` (Heute, Plan, Tests auf iPhone, kleinem iPhone und iPad, hell und dunkel, dazu Vorschau, Rückfrage und Probetest).

## Nicht getestet

- Der Probetest-Ablauf auf deinem echten iPhone, und dein Server mit deinen echten Daten. Bitte dafür die Abnahmeliste in `docs/UPDATE17-LERNPHASE.md` durchgehen.
