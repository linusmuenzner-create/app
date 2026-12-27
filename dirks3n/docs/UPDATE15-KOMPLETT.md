# Update 15 komplett (Version 41)

Dieses eine Paket enthält drei Teile:
- **Update 15:** Datenpipeline, Bereitschaft, Läufe, Lauf-Zonen, Kraft, Strava.
- **Update 15b:** Garmin Personal API fest eingebaut.
- **Update 16:** neues Design, neue Struktur, Fragen im Lernen-Bereich, Ziele.

Du spielst nur dieses Paket auf. Ältere ZIPs von Update 15 oder 15b brauchst du nicht mehr.

- **Datenbank:** Schema 18. Update 16 ändert die Datenbank nicht. Wenn du Update 15 noch nicht aufgespielt hast, legt die App beim ersten Öffnen die neuen Tabellen an und macht vorher automatisch die Sicherung `vor-update15`.
- **Rückweg:** `private/sql/rollback18.sql`. Das Skript löscht nur die Tabellen aus Update 15. Deine alten Daten bleiben.
- Teil 15 ist ausführlich beschrieben in `docs/UPDATE15.md`. Dort stehen auch die Strava-Einrichtung, die Werte für cron-job.org und die Garmin-Einrichtung.

---

## 1. Auf den Server bringen (FTP)

1. **Sicherung:** Im KAS (ALL-INKL) unter Datenbanken > phpMyAdmin > Exportieren die Datenbank einmal herunterladen.
2. **ZIP entpacken** auf dem Computer.
3. **Mit FTP hochladen** (z. B. FileZilla), in dieselben Ordner wie bisher:
   - Ordner `public/`: den Inhalt ins Webverzeichnis (dort, wo `index.html` liegt). Vorhandene Dateien überschreiben.
   - Ordner `private/`: in den privaten Ordner außerhalb des Webverzeichnisses. Überschreiben.
   - **Nicht** überschreiben oder löschen: `private/config.php`, `private/backups/`, `private/uploads/` und `private/keys/` (falls vorhanden). Die ZIP enthält diese Dateien absichtlich nicht.
4. **App öffnen und einloggen.** In den Einstellungen zeigt „Sicherung & Selbsttest“ dann Schema 18. Dass Version 41 läuft, siehst du an der neuen Tab-Leiste mit „Mehr“ und am neuen Design.
5. **Neue Version auf dem iPhone laden (Service Worker):**
   - Die App lädt Version 41 beim nächsten Öffnen von selbst und startet einmal neu.
   - Wenn noch das alte Aussehen erscheint: die App ganz schließen (vom unteren Rand hochwischen und wegschieben) und neu öffnen.
   - Hilft das nicht: in Safari `dirks3n.munzner.net` öffnen, einmal neu laden und dann wieder die App öffnen.
6. **cron-job.org:** Es bleibt alles wie bisher (ein Eintrag, alle 5 Minuten, siehe `docs/UPDATE15.md`).

## 2. Das neue App-Icon auf den Home-Bildschirm holen

iOS merkt sich das alte Icon. Das neue Icon erscheint nur, wenn du die App neu hinzufügst. Deine Daten bleiben dabei erhalten, denn sie liegen auf dem Server.

1. Das alte dirks3n-Icon lange drücken, dann **App entfernen** und **Vom Home-Bildschirm entfernen** tippen.
2. Safari öffnen, `https://dirks3n.munzner.net` aufrufen und einloggen.
3. Unten auf das Teilen-Symbol tippen (Quadrat mit Pfeil), dann **Zum Home-Bildschirm** und **Hinzufügen**.
4. Die App vom neuen Icon aus öffnen. Die Statusleiste (Uhrzeit oben) passt sich jetzt an hell und dunkel an.

## 3. Hell, dunkel oder automatisch

Den Schalter findest du unter **Mehr > Einstellungen > Darstellung**. Dort gibt es **Automatisch**, **Hell** und **Dunkel**. Automatisch folgt deinem iPhone (Einstellungen > Anzeige & Helligkeit) und ist voreingestellt.

## 4. Fußball-Daten eintragen

Solange nichts eingetragen ist, nimmt der Coach nichts an und plant keine Vorbereitungsphase.

1. **Mehr > Ziele** öffnen und in der Karte „Fußball Rückrunde“ auf **Eintragen** tippen.
2. **Rückrundenstart** (das Datum des ersten Spiels) wählen und **Speichern** tippen.
3. Im selben Fenster auf **Trainingstage und Spieltag eintragen** tippen. Wochentage und Uhrzeiten auswählen und speichern. Die App legt sie als wiederkehrende Termine im Kalender an.

Danach zeigt die Ziele-Seite einen Countdown und drei Phasen, rückwärts vom Start gerechnet: Grundlage, Aufbau, wettkampfnah. Sie zeigt auch, in welcher Phase du gerade bist.

---

## 5. Was neu ist (Update 16), einfach erklärt

| Wo | Was du siehst |
|---|---|
| **Überall** | Neues ruhiges Design in Off-White oder Schwarz, mit einer Akzentfarbe (Koralle), runden Tasten und neuem Logo. Unten gibt es 5 Tabs: Heute, Lernen, Training, Körper, Mehr. |
| **Heute** | Wochenleiste (Mo bis So), Hinweis bei alten Daten, Bereitschaft mit Body Battery, Körperdaten und das, was heute ansteht. Die App erkennt erledigte Trainings selbst, also Garmin, Strava und Lyfta. Garmin und Strava zählen dabei als ein Training. Jede Zuordnung kannst du korrigieren. |
| **Training** | Untertabs: Heute, Mobility, Plan, Läufe, Lauf-Zonen, Kraft, Belastung & Erholung, Wochenberichte. |
| Training > Heute | Wochenring (Minuten und Last gegenüber deinem Schnitt), 7 Tagesbalken, die heutigen Einheiten und Mobility. |
| Training > Plan | Woche und Monat. Einheiten verschiebst du per Ziehen oder über „Verschieben“. Pflicht-Einheiten sind gesperrt. Konflikte stehen gut sichtbar da, zum Beispiel ein harter Tag vor dem Spiel oder drei harte Tage in Folge. |
| Training > Läufe | Zeitraum wählen (7 Tage bis alles, auch frei) mit Vergleich zum Vorzeitraum, Lauftyp je Lauf, Easy-Check (waren lockere Läufe wirklich locker?), Bestzeiten 1, 5 und 10 km, viele Diagramme und CSV. |
| Training > Lauf-Zonen | Eine Tabelle mit Puls, Tempo, Prozentwerten, deinem Anteil der letzten 28 Tage und dem Zielanteil. |
| Training > Kraft | Unterseiten Überblick, Übungen, Muskeln und Rekorde. |
| Training > Belastung & Erholung | Fitness (CTL), Ermüdung (ATL) und Form (TSB) als Kurve, dazu Steigerung pro Woche und Erholungszeit. |
| Training > Wochenberichte | Die letzten 8 Wochen mit Fakten und einer Empfehlung nach festen Regeln. |
| **Körper** | Untertabs: Überblick, Training, Erholung, Lernen, Schlaf, Verlauf, Zusammenhänge & Muster. Jede Kennzahl hat einen Zeitraum, einen Vergleich, einen Normalbereich, eine Tabelle und CSV. Ein Tipp auf einen Tag öffnet dessen Details. |
| **Lernen > Fragen** | Neu neben Karten. Übungsfragen im TMSnat-Stil mit 5 Antworten, davon genau eine richtig, gekennzeichnet als „Übungsfrage (KI, aus Buchseite)“. Filter: Fach, Kapitel, Unterkapitel, Relevanz, Schwierigkeit, Typ, Trefferquote, markiert, gemeldet. Modi: Üben (mit Erklärung und Quelle), Schnellrunde (10), Fehler-Runde, schwache Themen, Zeit-Modus (etwa 1 Minute je Frage). Bei jeder Frage gibt es „Fehler melden“ und „Markieren“. Antworten zählen für Wiederholung, Statistik und Zielnähe. |
| **Mehr > Ziele** | VO2max, Gewicht und Körperfett, Fußball-Rückrunde, TMSnat am 8.5.2027, Wochenfokus und die Regeln des Coaches. Siehe Abschnitt 6. |
| **Mehr > Tagesprotokoll** | Die frühere Startseite mit Kurz-Check, Wasser, „Eine Zeile am Tag“ und Puls-Verlauf. Sie ist vollständig erhalten. |

## 6. Deine Ziele, ehrlich eingeordnet

- **VO2max 80:** Das ist Weltklasse-Niveau. Die besten Langstreckenläufer und Langläufer liegen dort. Für fast alle Menschen ist dieser Wert nicht erreichbar, weil die Obergrenze zu einem großen Teil genetisch ist. Dein Wunsch bleibt gespeichert. Die Seite zeigt drei Wege für die nächsten 12 Monate (vorsichtig, wahrscheinlich, ehrgeizig). Der Coach plant mit „wahrscheinlich“.
- **85 kg bei 11 % Körperfett:** Das bedeutet etwa 75,7 kg fettfreie Masse. Die App rechnet aus deinen Waagenwerten aus, wie viel fettfreie Masse dir dafür fehlt und wie lange das ungefähr dauert. Wichtig: Waagen mit Körperfett-Messung schwanken um 3 bis 5 Prozentpunkte. Miss deshalb immer gleich (morgens, nüchtern) und schau nur auf den Trend über Wochen.
- **Hinweis zum Gewicht:** Im Profil stehen 81 kg. Die Waage in den Testdaten zeigt einen anderen Wert. Auf deinem Server nimmt die App immer den neuesten Waagenwert. Ohne Waage nimmt sie das Profil und schreibt „Profil (keine Messung)“ dazu.
- **Regeln des Coaches:**
  - Pflicht-Einheiten werden nie verändert.
  - Bei niedriger Bereitschaft senkt der Coach die Intensität, die Pflicht bleibt.
  - Zusätzliche Einheiten kommen nur als Entwurf, du entscheidest.
  - Keine schädlichen Ratschläge, also kein Training trotz Schmerz und keine Crash-Diät.

---

## 7. Alt und neu: wo ist was jetzt?

| Früher | Jetzt |
|---|---|
| iPhone: Heute, Lernen, Training, Körper und ein „Mehr“-Blatt (Kalender, Coach) | 5 Tabs: Heute, Lernen, Training, Körper, Mehr. „Mehr“ ist jetzt eine eigene Seite mit allen weiteren Bereichen |
| Kalender und Coach im „Mehr“-Blatt | Kalender-Symbol oben rechts auf Heute, Mehr > Kalender, Mehr > Coach |
| Einstellungen unten in der Leiste | Mehr > Einstellungen |
| Startseite mit 18 Blöcken (Wasser, Kurz-Check, Zeile am Tag …) | Neue Startseite mit 5 festen Blöcken. Die alten Blöcke liegen unter Mehr > Tagesprotokoll |
| Training > Bereitschaft | Antippen der Bereitschaft auf Heute (#/training/bereitschaft bleibt erreichbar) |
| Training > Woche / Verlauf | Training > Plan (Woche, Monat) und Training > Wochenberichte |
| Training > Plan (Vorlagen, Lyfta-Routinen) | Training > Plan > Vorlagen |
| Training > Übungen | Training > Kraft > Übungen |
| Yoga / Mobility | Training > Mobility |
| Körper > Alle Werte, Verlauf, Statistik | Körper > Überblick (Link „Alle Werte“) und Körper > Verlauf |
| Körper > Zusammenhänge und Körper > Muster getrennt | Körper > Zusammenhänge & Muster (eine Seite mit Umschalter) |
| Lernen: Karten, Tests | Lernen: Karten, **Fragen (neu)**, Tests |
| Coach > Zielabfrage (#/ziele) | Mehr > Zielabfrage (#/ziele/chat). #/ziele ist jetzt die neue Ziele-Seite |
| Bereichsfarben (Violett, Blau, Pink …) | Eine Akzentfarbe (Koralle), dazu ruhige Grautöne |
| Zahlen in Barlow Condensed | Zahlen in Inter fett |

---

## 8. Abnahmeliste (zum Abhaken auf dem iPhone)

**Teil 15 und 15b** (Einzelheiten in `docs/UPDATE15.md`, Abschnitt 5):

| Nr. | Prüfen | Erwartet |
|---|---|---|
| 1 | Mehr > Einstellungen > Sicherung & Selbsttest | Schema 18 |
| 2 | Mehr > Garmin > Verbindung testen | Liste mit Status je Datenart, kein Schlüssel im Klartext |
| 3 | Mehr > Strava | Verbinden klappt, Status „verbunden“ |
| 4 | Läufe nach dem Strava-Abruf | Kein Lauf doppelt |

**Teil 16:**

| Nr. | Prüfen | Erwartet |
|---|---|---|
| 5 | Neues Icon hinzufügen (Abschnitt 2) | Neues Logo auf dem Home-Bildschirm, Uhrzeit oben lesbar |
| 6 | Mehr > Einstellungen > Darstellung: Hell, Dunkel, Automatisch | Alles bleibt lesbar, nichts verrutscht |
| 7 | Heute | Wochenleiste, Bereitschaft, Körperdaten, „Heute ansteht“ |
| 8 | Ein Training mit der Uhr machen, danach Heute öffnen | Die geplante Einheit ist als erledigt markiert. Falls nicht, lässt sie sich zuordnen |
| 9 | Training > Plan > Woche: eine freie Einheit verschieben | Sie landet am neuen Tag. Pflicht-Einheiten lassen sich nicht verschieben |
| 10 | Training > Plan > Monat | Kalenderraster mit Wochensummen, ein Tipp auf einen Tag öffnet ihn |
| 11 | Training > Läufe: Zeitraum wechseln | Kacheln und Vergleich ändern sich |
| 12 | Einen Lauf öffnen und den Lauftyp ändern | Der Typ bleibt nach dem Neuladen gespeichert |
| 13 | Training > Belastung & Erholung | Kurve mit CTL, ATL und TSB, CSV lädt eine Datei |
| 14 | Körper > Schlaf: Zeitraum „Monat“ | Diagramme mit Normalbereich, ein Tipp auf einen Tag öffnet ihn |
| 15 | Lernen > Fragen > Üben | Frage mit 5 Antworten, nach dem Tippen Erklärung und Quelle |
| 16 | Eine Frage „Fehler melden“ | Sie verschwindet aus den Runden und steht unter Filter „gemeldet“ |
| 17 | Lernen > Fragen > Zeit-Modus | Uhr läuft rückwärts, am Ende die Auswertung |
| 18 | Mehr > Ziele | VO2max mit ehrlichem Hinweis, Körper mit Messwarnung, TMSnat-Countdown |
| 19 | Mehr > Ziele > Fußball > Rückrundenstart eintragen | Countdown und drei Phasen erscheinen |
| 20 | iPad hoch und quer | Seitenleiste links, nichts abgeschnitten |

---

## 9. Ehrliche Grenzen

- **Echte Konten:** Garmin, Strava und Lyfta konnte ich nicht mit deinen echten Konten testen. Getestet wurde gegen Nachbildungen und Testdaten. Die Trainings-Erkennung hängt davon ab, dass Garmin oder Strava Art, Startzeit und Dauer liefern.
- **Screenshots:** Sie entstanden mit Testdaten. In den Testdaten sind fast alle Läufe hart. Deshalb zeigt der Easy-Check dort „keine lockeren Läufe“. Auf deinem Server stehen deine echten Werte.
- **Fragen:** Es gibt nur so viele Fragen, wie beim Import deiner Buchseiten entstanden sind. Die App erfindet keine neuen. Die Fragen sind von der KI erstellt und geprüft. Trotzdem können Fehler vorkommen, dafür gibt es „Fehler melden“. Echte TMSnat-Prüfungsfragen sind es nicht.
- **Lauftyp:** Die automatische Einordnung ist eine Schätzung aus Titel, Zonen, Länge und Puls. Ohne Puls bleibt der Typ leer. Du kannst ihn ändern.
- **Belastung (CTL/ATL/TSB):** Sie braucht die Trainingslast von Garmin. Fehlt sie bei einem Training, zählt dieses Training mit 0. Unter 42 Tagen Verlauf steht „Aufwärmphase“ dabei.
- **Schuhe:** Garmin und Strava liefern über die genutzten Schnittstellen keine Schuhdaten. Deshalb steht dort „nicht geliefert“.
- **Erholungszeit:** Sie erscheint nur, wenn Garmin sie zu einem Training mitliefert.
- **VO2max- und Körperwege:** Das sind Faustwerte aus der Trainingslehre, keine Vorhersage für dich persönlich. Die Körperfett-Werte von Waagen sind ungenau.
- **Fußball:** Ohne Rückrundenstart, Trainingstage und Spieltag gibt es keine Phasen und keine Entlastung vor Spielen.
- **Medizin:** Die Bereitschaft und alle Empfehlungen sind Schätzungen aus deinen eigenen Werten, keine medizinische Aussage.

## 10. Offene Fragen an dich

1. **Wann ist der Rückrundenstart** (erstes Spiel)?
2. **An welchen Tagen und zu welchen Uhrzeiten** ist Fußballtraining?
3. **An welchem Wochentag und um wie viel Uhr** ist normalerweise der Spieltag?

Du kannst alles selbst unter Mehr > Ziele eintragen (Abschnitt 4) oder mir die Antworten schicken.

## 11. Datenschutz

- Alle neuen Seiten mit Gesundheitsdaten antworten mit `Cache-Control: private, no-store`. Das gilt für Heute, Läufe, Belastung, Wochenring, Plan, Körper-Themen, Fragen und Ziele. Der Test `sicherheit.php` prüft das (58 von 58 Punkten).
- Schreibende Aktionen sind gegen fremde Anfragen geschützt (CSRF). Das gilt für Lauftyp, Fragen-Runde, Markieren, Ziele speichern und Training zuordnen.
- Der Service Worker speichert `api.php` nie zwischen.
- Der Coach (Gemini) bekommt Gewicht, Körperfett und VO2max nur, wenn der Schalter „KI darf meine Gesundheitskennzahlen sehen“ an ist, und dann nur zusammengefasst. Die Ziele selbst und der Wochenfokus brauchen keine KI.
