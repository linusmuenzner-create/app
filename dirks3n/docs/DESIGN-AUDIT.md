# Design-Audit (Update 14, Version 36)

Geprüft wurden alle Seiten, wichtige Pop-ups und Editoren:
- Seiten: Heute, Lernen (Heute, Plan, Karten, Tests, Wissen, Import, Statistik, Karten-Modus), Training (Heute, Verein, Woche, Plan, Übungen, Verlauf, Mobility), Körper, Kalender, Coach, Statistik (Überblick, Körper, Lernen), Profil, Prioritäten, Ziele, Gewohnheiten, Essen, Mitteilungen, Wochenplanung, alle Einstellungsseiten, Einstufung, Styleguide.
- Pop-ups und Editoren: Karten anpassen, Fußball, Bereitschafts-Erklärung, Termin-Eingabe im Kalender, Training eintragen, Import „Antwort einfügen“.

Prüfumfang: 4 Größen (iPhone 393 × 852, kleinstes iPhone 320 × 568, iPad mini 744 × 1133, iPad 1024 × 1366), jeweils mit 3 Datenzuständen:
- mit Beispieldaten;
- ohne Daten (leere Datenbank: kein Garmin, kein Plan, keine Lerneinheiten);
- mit Serverfehler (künstlich erzeugt).

Dazu das helle Design auf dem iPhone und dem kleinsten iPhone.

## Ergebnis der automatischen Prüfung

| Prüfung | vorher | nachher |
|---|---|---|
| Seitenaufrufe geprüft | 432 | 526 (inkl. Pop-ups, leere Daten, Fehler, hell) |
| Seite scrollt seitlich | 3 | 0 |
| Element ragt über den Bildschirm | 24 | 0 |
| Element im Elternbereich abgeschnitten | 33 | 0 |
| SVG ragt aus seiner Box | 16 | 0 |
| Text mit Weichzeichner, text-shadow oder backdrop-filter | 432 (Tab-Leiste) | 0 |
| Letzter Inhalt unter der Tab-Leiste | 10 | 0 |
| Kontrast (axe-core) | 39 Stellen auf 9 Seiten | 0 |
| Tippflächen unter 44 px | 230 Seitenaufrufe | nur noch die Ausnahme unten |

**Ausnahme (bewusst, ehrlich):** Auf dem kleinsten iPhone (320 px) haben zwei 7-Spalten-Raster schmalere Tasten:
- die Wochenleiste im Kalender: 38 px breit, 74 px hoch;
- die Monats-Heatmap in der Statistik: etwa 35 px breit, 44 px hoch.

Sieben Spalten zu je 44 px brauchen 308 px, auf dem 320er-Gerät stehen aber nur 288 px zur Verfügung. Auf allen anderen Größen erfüllen beide Raster die 44 px.

## Liste: Seite, Fehler, Fix

| Seite | Fehler | Fix |
|---|---|---|
| Heute | Bereitschafts-Ring unten abgeschnitten, kein Kreis, Zahl nicht mittig | Neuer Baustein „Ring“: quadratischer Container (`aspect-ratio: 1`), `viewBox 0 0 120 120`, runde Enden, `overflow: visible`, Größe `clamp(112px, 34vw, 148px)`, Zahl per Flexbox mittig. Karte ohne feste Höhe, 20 px Innenabstand. |
| Heute | Datum und Hintergrund verschwommen | Unscharfe Hintergrund-Flecken entfernt. Stattdessen ein ruhiger, großer Verlauf hinter dem Inhalt. Kein `blur`/`text-shadow`/`backdrop-filter` auf Text, auch nicht hinter der Tab-Leiste. |
| Heute | Nebentexte zu blass („Aktualisiert …“) | Nebentext-Farbe heller (#BEC3D2 bzw. #A4AABD, über 4,5:1). |
| Heute | Tageswechsel-Pfeile übergroß neben der Begrüßung | Kleines Segment rechts neben dem Datum: zwei Tasten (44 × 44 Tippfläche, 36 sichtbar). Dazwischen „Heute“ bzw. ein Kalender-Symbol, das ein Datum-Pop-up öffnet. |
| Heute | Begrüßung zu groß | 28 bis 32 px. Datum darüber als kleine Mono-Zeile (12 px). |
| Heute | Fußball-Karte: Icon schwebt, Text gequetscht, Volleyball-Symbol | Icon-Kachel 44 px links oben, Text volle Breite, „Eintragen“ volle Breite. „Später“ (7 Tage Ruhe) und „Nie wieder fragen“ darunter, X oben rechts. Eigenes Fußball-Symbol. Die Karte verschwindet, sobald Fußball eingetragen ist (wie bisher). |
| Heute | Bereitschaft widersprüchlich („Top erholt“ neben Belastung 90, Balken ohne Skala) | Jede Kennzahl zeigt Name, Wert mit Einheit („66 bpm“), Vergleich zu deinem Schnitt („+3 über deinem Schnitt (63 bpm)“) und eine Skala mit deinem Schnitt in der Mitte. „Belastung“ heißt jetzt „Trainingslast gestern: hoch · 118 Punkte“. Die Statuszeile wird aus allen Kennzahlen abgeleitet (Regeln siehe unten). Fehlen Kernwerte, steht „Unvollständig“ ohne Score. Tippen öffnet die Erklärung. |
| Heute | Plan-Karte: „Lauf“ doppelt, 45 Min. im Titel gegen 75 min in den Chips | Kleines Label = Kategorie („LAUFEN“), Titel ohne Dauer, Dauer nur im Chip: „45 Min. Lauf + 30 Min. Rahmen“, wenn der Kalenderblock länger ist. Icon-Kachel 48 px, „Pflicht · Vereinsplan“ bleibt. |
| Alle (iPhone) | Aktiver Tab stößt links an den Rand, letzter Text unter der Leiste | Fünf gleich breite Spalten, 8 px Seitenabstand, aktiver Hintergrund 4 px vom Rand. Leiste über `safe-area-inset-bottom`. Inhalt unten mit Abstand = Leistenhöhe + Safe-Area + 16 px. |
| Alle | Zeilenhöhen zu locker | Typografie-Skala: Titel 28/32, Karten-Titel 18/24, Fließtext 15/22, Nebentext 13/18, Label 12 Mono mit 0,12 em Abstand. |
| Alle | Uneinheitliche Abstände und Radien | 8-Punkt-Raster als Variablen `--space-1` bis `--space-6`. Radien: Karte 20, Kachel/Chip 12, Button 14, Pille 999. Alte Variablen zeigen auf die neuen Werte. |
| Alle Unter-Navigationen (Lernen, Training, Statistik) | Tabs 40 px hoch | 44 px. |
| Körper | Bereitschaft „zu wenig Daten“, während „Heute“ 76 zeigte (zwei Rechenwege) | Körper nutzt jetzt dieselbe Bereitschaftskarte und dieselbe Berechnung wie Heute. Die Empfehlung kommt aus demselben Score. |
| Körper, Heute | Schlaf 6 h 40 gegen 6 h 42 (Rundung auf Zehntelstunden) | Die Bereitschaft rechnet mit exakten Minuten. Beide Karten zeigen dieselbe Zahl. |
| Körper | Statuswort „gut erholt“ auch bei auffälligen Gründen | Gleiche Regeln wie auf Heute (Test mit 3000 Zufallsfällen). |
| Körper | „Du bist 19. etwa 50 Jahre“ | „Du bist 19 Jahre alt. Dein Fitness-Alter: etwa 50 Jahre.“ |
| Körper | Ring als eigenes SVG mit Text im SVG | Gemeinsamer Ring-Baustein. |
| Lernen | Phasenbalken: Text der letzten Phase lief über den Rand | Breite begrenzt, Text mit „…“ gekürzt, voller Name als Tooltip. |
| Lernen, alle Karten | Zu große Lücke zwischen Text und Button (Absatz-Ränder plus gap) | Abstände in Karten nur noch über das 12-px-gap. |
| Heute (320 px) | Halbe Karten zu schmal: „Schritte“ und „Ziel 2 l“ abgeschnitten, Glas-Taste angeschnitten | Unter 360 px einspaltiges Kartenraster. |
| Heute (320 px) | Datum brach in zwei Zeilen | Eine Zeile, notfalls mit „…“. |
| Prioritäten (320 px) | Liste 15 px breiter als der Bildschirm (lange Wörter) | Texte dürfen schrumpfen und trennen. |
| KI-Freigabe (320 px) | Titel „Gesundheitskennzahlen“ breiter als der Bildschirm | Silbentrennung für Titel (`hyphens: auto`, Sprache de). |
| iPad mini | Seitenleiste: nach einer ersten Fassung der neuen Tab-Leisten-Regeln abgeschnitten | Die Regeln gelten nur bis 699 px. Die Seitenleiste ab 700 px bleibt unverändert und hat 44-px-Einträge. |
| Training (Verlauf, Übungen) | Filter-Tasten 40 px | 44 px. |
| Training | Link „Details“ 20 px hoch | Kleine Links haben 44 px Tippfläche. |
| Yoga | Fokus-Tasten unter 44 px | 44 px. |
| Wochenplanung | 7 Zahlenfelder nebeneinander, je 31 bis 42 px | Felder brechen um, mindestens 48 px. |
| Statistik | Heatmap-Zellen 40 px hoch | 44 px hoch (Breite siehe Ausnahme). |
| Statistik, Wochenplanung | Klappbereiche („Als Tabelle“) unter 44 px | Alle `summary` mindestens 44 px. |
| Einstellungen › Garmin | Speichern-Knopf im Klappbereich abgeschnitten (nur im geschlossenen Zustand gemessen) | Kein Fehler im geöffneten Zustand. Die Prüfung ignoriert jetzt geschlossene Klappbereiche. |
| Hell (Training, Yoga, Kalender, Coach, Essen) | Aktive Tabs und Filter knapp unter 4,5:1 | Bereichsfarben im hellen Design etwas dunkler. Aktive Tab-Beschriftung gemischt mit der Textfarbe. |
| Styleguide | Vorschau hell/dunkel mit falschen Akzentfarben (Kontrast 1,3:1) | Akzent wird in den Vorschau-Boxen neu berechnet. Erledigte Einträge ohne Transparenz. |
| Laden/Fehler (Heute, Körper) | Skelett ungleich hoch, Fehler als nackter Text | Bausteine „Ladezustand“ (Skelett mit festen Höhen) und „Fehlerzustand“ (Text und „Nochmal versuchen“). |

## Regeln der Bereitschafts-Statuszeile

Getestet in `private/tests/bereitschaft.php`: 5000 Zufallsfälle für Heute und 3000 für Körper.
- **„Top erholt“** nur, wenn kein Wert auffällig ist.
- **„Gut“** nur, wenn kein Wert deutlich auffällig ist.
- **„Mittel“** nur, wenn mindestens ein Wert auffällig ist.
- **„Erholung nötig“** nur, wenn mindestens ein Wert deutlich auffällig ist.
- **„Unvollständig“** (kein Score), wenn Schlaf fehlt oder weder HRV noch Ruhepuls einen Schnitt aus mindestens 3 Tagen haben.

Schwellen (auffällig / deutlich auffällig):
- HRV: unter −5 % / bis −15 % unter deinem Schnitt;
- Ruhepuls: ab +3 / ab +5 Schlägen über deinem Schnitt;
- Schlaf: unter Ziel −0,5 h / unter Ziel −1,5 h;
- Trainingslast: gestern hoch oder 7-Tage-Faktor über 1,3 / Faktor über 1,5.

## Komponenten (Datei `public/assets/js/ui.js`, Stil in `public/assets/css/design.css`)
- `D.ui.card`: Karte. Label links mit Icon-Kachel, rechts optional Status oder Aktion.
- `D.ui.ring`: Ring in den Größen S, M und L.
- `D.ui.metric`: Kennzahl mit Name, Wert und Einheit, Vergleich zum Schnitt, Skala mit Marker.
- `D.ui.chip`: Chip, 36 px hoch.
- `D.ui.row`: Zeile, mindestens 56 px hoch.
- `D.ui.secHead`: Abschnittskopf.
- `D.ui.empty`: Leerer Zustand mit Text und einer Aktion.
- `D.ui.error`: Fehlerzustand.
- `D.ui.skeleton`: Ladezustand.
- `D.ui.readiness`: Bereitschaftskarte (Heute und Körper).

Ältere Seiten nutzen weiter ihre bisherigen HTML-Klassen (`.card`, `.bcard`, `.lbl`, `.chip`). Diese Klassen bekommen über `design.css` dieselben Abstände, Radien, Schriftgrößen und Tippflächen wie die neuen Bausteine. Deshalb sehen alle Seiten gleich aus, ohne dass jede Seite neu geschrieben wurde.
