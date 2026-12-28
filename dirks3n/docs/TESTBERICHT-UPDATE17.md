# Testbericht Update 17 (Version 42 und 43)

Version 43: zusätzlich HTTP 406 (Antwortformat) im nachgebauten Garmin-Server, und die Statusleisten-Abdeckung im nachgestellten iPhone-Vollbild (iOS meldet Höhe 0): Fläche 59 px hoch, Text darunter abgedeckt. Im normalen Browser bleibt sie 0 px.

## Datensicherung

Vor dem Umbau wurde die Test-Datenbank gesichert (`d3test-vor-layout-garmin.sql`, nur lokal). Die Datenbank-Struktur ändert sich nicht (Schema bleibt 18). Es gibt keine Migration und es werden keine Daten gelöscht.

## Automatische Tests (private/tests)

| Test | Ergebnis | Inhalt |
|---|---|---|
| garmin_fehler.php (neu) | 38/38 | Schlüssel-Reinigung (Leerzeichen, Tabs, Zeilenumbrüche, Nullbreite, NBSP, Anführungszeichen, „ApiKey“ davor). Formprüfung (zu kurz, abgeschnitten, „…“). Speichern und Zurücklesen mit 2048 Zeichen. Nachgebauter Garmin-Server: gültig, abgelaufen, abgeschnitten, Leerzeichen, falsches Format (415), 429, 5xx, Netzwerkfehler, 403 „nicht freigegeben“ mit Ersatzwegen. Garmins Antwort steht im Protokoll, der Schlüssel nie. |
| garmin.php | 32/32 | |
| garmin_personal.php | 22/22 | |
| sicherheit.php | 58/58 | no-store, CSRF, keine Schlüssel im Frontend oder in Logs |
| heute16 / training16 / fragen16 / ziele16 | 28/28 · 35/35 · 19/19 · 26/26 | |
| kern / laeufe / pipeline / explorer / body | 57/57 · 52/52 · 51/51 · 73/73 · 50/50 | |
| stabil / lernimport / bereitschaft / lernpool / migration | 31/31 · 30/30 · 16/16 · 11/11 · 10/10 | |
| phasen | 15/16 | Derselbe Befund wie in Version 41 (vorher geprüft): Randfall „5 Einheiten verschoben“ meldet eine Reihenfolge-Abweichung. Er hat nichts mit diesem Update zu tun. |
| run.php | 38/39 | Derselbe Befund wie in Version 41: Der Test arbeitet mit dem festen Datum 17.12.2026, ein Plan-Schritt liegt heute mehr als 4 Wochen in der Zukunft. |
| nlparse.test.js | 101/101 | |

## Oberfläche: tools/layout-audit

- **Seiten:** 40 Seiten und Untertabs.
- **Pop-ups:** Toast, langer Toast, Meldung, Sheet, Sheet mit Tastatur, Pop-up, Dialog, Garmin-Fehler, Diagramm-Tooltip.
- **Größen:** 393×852, 320×568, 744×1133, 1024×1366, jeweils hell und dunkel.
- **Zustände:** voll, teilweise (die Hälfte der Abfragen schlägt fehl), leer, Netzwerkfehler, lange Texte, Schrift 130 %.
- **Prüfungen:** Überlappung, Abschneiden, Verdecken, Tippflächen 44×44, Kontrast (axe), Unschärfe, seitliches Scrollen, z-index-Ebenen, Pop-up-Regeln (Abdunklung, X, Escape, Tastatur, nicht über der Tab-Leiste, keine Blase).

| Lauf | Fehler | Fundstellen |
|---|---|---|
| Vorher (Version 41) | 265 | 2980 |
| Nachher (Version 43) | 0 | 0 |

Die Berichte stehen in `docs/layout-audit/LAYOUT-BERICHT-VORHER.md` und `docs/layout-audit/LAYOUT-BERICHT.md`. Die Bilder mit roter Markierung liegen in der ZIP.

Starten (nur auf dem eigenen Rechner mit Node und Playwright):

```
node tools/layout-audit/layout-audit.js --base http://127.0.0.1:8080 --empty http://127.0.0.1:8081
```

Ausnahmen mit Begründung stehen in `tools/layout-audit/layout-audit.config.json`.
