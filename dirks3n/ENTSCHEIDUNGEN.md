# Entscheidungen – Update 12+13

Hier stehen alle Entscheidungen, die ich (Claude) beim Bau getroffen habe, mit Grund.
Neueste Einträge unten. Was du anders willst, sag mir einfach.

## E0 – Bestandsaufnahme (25.12.2026)

**Stand des Codes:** Update 11 Hotfix (Commit 19226db) ist drin und läuft laut dir auf dem Server.
Stabiler Lernplan mit festen Teil-IDs (`d3_nw_parts`), Planversionen (`d3_nw_plan_versions`) und
`NwPlan::check()` mit 8 Prüfungen (das ist `plan_pruefen()` aus dem Auftrag). Datenbank-Version 14.

**Bereiche der App heute:**

| Bereich | Dateien (Frontend) | Aufbau heute |
|---|---|---|
| Heute | heute.js, gewohnheiten.js | Liste aus Karten: Bereitschaft (Ring), Tagesplan, Habits, Ernährung |
| Training | training.js, trainhub.js, verein.js, workouts.js, yoga.js, wochenplan.js | Unterleiste: Heute, Verein, Woche, Plan, Übungen, Verlauf, Mobility |
| Lernen | lernen.js, nw.js, karten.js, lernstat.js, wissen.js, foto.js, einstufung.js | Unterleiste; Naturwissenschaft-Plan (Update 11), Karten, Tests, Wissen, Foto-Upload |
| Kalender | kalender.js | Wochen-/Tagesraster mit Ziehen, Kalender-Planer (Update 9/10) |
| Statistik | statistik.js | Diagramme (Chart.js), Zeiträume |
| Coach | coach.js | Chat mit Gemini |
| Profil/Einstellungen | profil.js, ernaehrung.js | lange Liste mit allen Einstellungen |

Unten 6 Tabs (Heute, Training, Lernen, Kalender, Statistik, Coach), oben Glocke und Profil.
Ein CSS (`app.css`, 1.335 Zeilen), eigene Linien-Icons in `core.js`.

## Entscheidungen

1. **Reihenfolge:** Erst TEIL 1 Schritte a bis d (Design, Rahmen, Heute, Kalender), dann Zwischen-ZIP.
   Danach Garmin-Etappe A0 mit Pause für deine Rückmeldung. *(Deine Antwort vom 25.12.)*
2. **Teil-C-Dateien** (Schema, Beispiel, Projektanweisungen) hast du hochgeladen. Sie liegen unverändert
   in `docs/lern-import/`, das Schema zusätzlich in `private/data/schema/` (für die Prüfung beim Import).
   Das Beispiel wurde mit einem Draft-2020-12-Prüfer getestet: gültig.
3. **Garmin:** Du hast einen Personal-API-Schlüssel. Du trägst ihn später selbst in der App ein,
   nie im Chat. Ich baue die Seite so, dass er nur verschlüsselt gespeichert und danach nur maskiert angezeigt wird.
4. **Schriften (alle OFL, lokal):**
   - Fließtext und Bedienung: **Inter** (war schon da),
   - Kleinbeschriftung in Großbuchstaben: **JetBrains Mono** (Gewicht 500),
   - große Zahlen: **Barlow Condensed** (Gewicht 600, schmal, sehr gut lesbare Ziffern).

   Space Grotesk wird nicht mehr geladen. Nur je ein Schnitt pro Rolle, damit die Seite schnell bleibt.
5. **Symbole:** Lucide (ISC-Lizenz) als eingebettetes SVG-Sprite (ein unsichtbares `<svg>` mit `<symbol>`s,
   Aufruf über `<use>`). Keine zusätzliche Datei-Anfrage, funktioniert offline.
6. **Keine Datenbank-Änderung für das Design:** Farbstil, Hell/Dunkel, Animationen, Dichte und
   Dashboard-Karten speichere ich in der bestehenden Einstellungs-Tabelle (`d3_settings`) und zusätzlich
   im Browser (damit beim Start nichts aufblitzt). Deshalb braucht TEIL 1 keine Migration und kein Rollback.
7. **Alte Farbnamen bleiben als Verweise** (`--bg`, `--surface-1`, `--lime` …) und zeigen auf die neuen Tokens.
   So sieht jeder Bildschirm sofort im neuen Stil aus, auch bevor ich ihn einzeln umbaue. Kein Bildschirm geht dabei kaputt.
8. **Selbsttest in der frischen Testumgebung:** 206/213. Die 7 Fehler sind alle in den alten
   Lernplan-Tests (Update 10/11) und hängen am heutigen Datum: Die Tests rechnen mit Lerntagen ab 17./18.12.,
   die jetzt in der Vergangenheit liegen. Gegenprobe: Mit auf den 17.12.2026 gestellter Uhr laufen alle 213/213. Da TEIL 2 (B) den Lern-Tab
   ohnehin umbaut (Phasen, Wochenpensum), stelle ich diese Tests dort auf ein festes Testdatum um.

## 9. Neue Tabelle für Wasser, Stimmung, Energie und Tageszeile (Migration 15)
Die Vorgabe sagt: Datenbank nur für Einstellungen ändern. Die Karten Wasser, Stimmung/Energie und „Eine Zeile am Tag“ stehen aber im selben Prompt und brauchen einen Speicherort; vorher gab es dafür nichts.
Entscheidung: eine kleine neue Tabelle `d3_day_log` (ein Eintrag je Tag). Bestehende Tabellen werden nicht verändert. Vorher läuft automatisch die Sicherung „vor-update12-design“.
Rückweg: `private/sql/rollback15.sql`. Die Werte gehen nicht an die KI. Leere Felder bleiben leer, es wird nichts geschätzt.
Wasserziel: Standard 2 l, in der Karte änderbar (Einstellung `water_goal_ml`).

## 10. Wiederholung an Wochentagen als `wd:135` (Update 12, Schritt d)
Die Spalte `repeat_rule` ist nur 10 Zeichen lang. Statt sie zu verbreitern (eine weitere Migration), speichern wir Wochentage kompakt: `wd:` plus Ziffern 1–7 (1 = Montag). Das passt immer, auch für alle 7 Tage (`wd:1234567`); 7 Tage werden aber zu `daily`. Alte Regeln (`weekly`, `daily` …) bleiben unverändert.

## 11. Schnelleingabe: erst Regeln, KI nur als Rückfall (Update 12, Schritt d)
Der Satz wird im Browser mit festen Regeln gelesen (sofort, offline, keine Daten nach außen). Nur wenn der Parser unsicher ist (kein Tag, kein Titel oder Sicherheit unter 0,6), geht der eine Satz an Gemini. Die Antwort wird geprüft; einen Tag erfindet sie nie: Fehlt er, öffnet sich das Formular.

## 12. Einstufungstest: „Verlassen“ statt Sackgasse (Update 12, 3b)
Im Test sind Tab-Leiste und Zurück-Geste gesperrt, damit man nicht versehentlich hinausfällt. Damit es trotzdem keine Sackgasse gibt, steht oben ein sichtbares „Verlassen“ mit kurzer Rückfrage. Die Antworten sind gespeichert. Die Zeit läuft weiter wie in der echten Prüfung; anhalten würde den Test verfälschen.

## 13. Zeitzonen: Messwerte in deutscher Zeit, Garmin-Rohdaten in UTC (Update 13, E6)
Alle bisherigen Messwerte stehen in deutscher Zeit (Europe/Berlin). Neue Garmin-Werte werden genauso gespeichert, damit Tage, Diagramme und die Bereitschaft zusammenpassen.
Die unveränderten Garmin-Antworten (`d3_garmin_raw`) bekommen ihren Abrufzeitpunkt in UTC. So bleibt nachvollziehbar, was Garmin wann geliefert hat, auch über die Zeitumstellung hinweg.
Schlaf zählt für den Aufwachtag.

## 14. Reihenfolge der Quellen: Garmin vor Fitbit vor Apple Health vor Strava vor Hand-Eingabe (E6)
Liefern mehrere Quellen denselben Wert, nimmt die App die genaueste. Die Quelle steht unter Körper → Datenquellen.

## 15. KI-Schalter für Gesundheitswerte: Standard aus (E6)
Der Auftrag sagt „standardmäßig aus“. Das heißt aber auch: Die Tagesentscheidung mit KI und der Coach bekommen ab jetzt **keine** Schlaf-, HRV- und Pulswerte mehr, solange du den Schalter nicht einschaltest.
Vorher bekamen sie diese Werte. Die Regeln ohne KI (Bereitschaft, Tagesplan) rechnen weiter mit allen Werten auf deinem Server.
Sicher vor schnell: Ich habe den Standard nicht auf „an“ gesetzt. Einschalten unter Einstellungen → KI und Gesundheitswerte.

## 16. Bereitschaft: eigene Gewichtung, ändert den Plan nicht (E6)
HRV 35 %, Schlaf 30 %, Ruhepuls 20 %, Belastung 15 %, jeweils gegen deinen eigenen Normalwert (Median der 28 Tage davor, mindestens 14 Tage).
Fehlen Kernwerte, steht „zu wenig Daten“ mit Grund. Die Zahl gibt nur einen Hinweis. Den Trainingsplan ändert sie nie von allein.

## 17. Fitness-Alter: drei Wege, Spanne statt einer Zahl (E6)
(a) Garmins Wert, falls geliefert, (b) VO2max gegen die HUNT-Normtabelle, (c) Jackson-Formel ohne Messung. Angezeigt wird die Spanne.
Die Normwerte stehen in `private/data/vo2max-normen.json` und sind als „bitte prüfen“ markiert (siehe `docs/QUELLEN.md`).
Ohne Geburtsjahr, Geschlecht und Größe erscheint keine Zahl. Migration 16 hat leere Profilfelder mit deinen Angaben aus dem Auftrag gefüllt (Jahrgang 2007, 190 cm, 81 kg). Ändern unter Einstellungen → Profil.

## 18. Navigation: 4 Tabs + „Mehr“ statt 6 Tabs (E7)
Der Auftrag erlaubt höchstens 5 Plätze. Heute, Lernen, Training und Körper nutzt du täglich, deshalb stehen sie unten.
Kalender, Coach, Statistik und Einstellungen liegen hinter „Mehr“. Am iPad (ab 700 px Breite) zeigt die Seitenleiste alles direkt.

## 19. Heute: höchstens 6 Karten (E7)
Es zählen die ersten 6 eingeschalteten Karten, die gerade etwas zu zeigen haben. Die Reihenfolge stellst du unter „Karten anpassen“ ein.
Sind mehr eingeschaltet, steht unten, wie viele ausgeblendet sind. Nichts wird gelöscht.

## 20. Selbsttest mit festem Datum (E8)
Im Update-12-Zwischenstand waren mit dem echten Datum bis zu 7 Lernplan-Tests rot, weil Plantage in der Vergangenheit lagen.
Jetzt rechnet der Selbsttest mit dem 17.12.2026 (zentral über `now()`). Nach dem Test gilt wieder die echte Zeit. Den echten Plan prüft weiterhin die tägliche Planprüfung.

## 21. Upload-Prüfung und Rate-Limit (E8)
Datei-Import: nur FIT oder CSV/Text, höchstens 15 MB je Datei, höchstens 20 Dateien auf einmal.
Kurzbefehl-Endpunkt: höchstens 60 Aufrufe pro Stunde, danach 429. Der Kurzbefehl braucht normalerweise einen pro Tag.

## 22. Migration: bewusst geänderte Einstellungen (E8)
Der Migrationstest vergleicht alle Tabellen bit-genau. Bewusst geändert werden nur: der Merker „Plan neu berechnen“, die Phasen-Enddaten (nur wenn sie noch auf den alten Standardwerten stehen),
leere Profilfelder und die Feiertage Baden-Württemberg als freie Tage.

## Update 14 Teil 0 (Design-Korrektur)
- **Neue Datei `design.css` statt Umbau aller alten Stildateien.** Sie wird als letzte geladen und überschreibt nur Werte. Das ist weniger riskant: keine Funktion wird angefasst, und sie lässt sich mit einer Datei zurücknehmen.
- **Bereitschaft:** Heute und Körper nutzen jetzt dieselbe Karte und denselben Score (`Readiness::forDay`). Der alte Körper-Score (`Body::readiness`) bleibt für die Tageskennzahlen-Tabelle und den Verlauf erhalten, sein Statuswort folgt denselben Regeln.
- **Statuszeile:** Sie kann nie besser sein als der schlechteste Einzelwert erlaubt. Die Zahl (Score) bleibt wie bisher, damit sich die Trainingsentscheidungen nicht ändern.
- **„Später“ bei der Fußball-Karte:** 7 Tage Ruhe (neue Einstellung `football_later`, keine Tabellenänderung).
- **320-px-Ausnahme:** Kalender-Wochenleiste und Statistik-Heatmap bleiben 7-spaltig. Ein anderes Layout wäre schlechter lesbar als 38 bzw. 35 px breite Tasten.


## Update 14 – Explorer und Startseite (25.12.2026)
- **Körper und Statistik zusammengelegt:** Beide zeigten dieselben Daten aus verschiedenen Blickwinkeln. Jetzt gibt es einen Tab „Körper“ mit Unterleiste. Die Tab-Leiste hat dadurch einen Platz weniger, und alte Links leiten weiter.
- **Startseite:**
  - Feste Reihenfolge statt frei sortierbarer Karten, damit das Wichtigste immer an derselben Stelle steht.
  - Alles, was man nur einträgt (Wasser, Stimmung, Gewohnheiten …), liegt im aufklappbaren Bereich „Eintragen und mehr“. So bleibt der obere Teil ruhig.
- **Datenpunkt:** grün bis 2 Stunden alt, gelb bis 12 Stunden, danach rot. Gewählt, weil Garmin bei dir etwa stündlich liefert.
- **Training heute:**
  - Die Empfehlung kommt aus der Bereitschaft (70/50 als Grenzen).
  - Pflichteinheiten werden nie verändert, es gibt nur einen Hinweis. Das hattest du so festgelegt.
  - Ohne Plan zeigt die App keine Empfehlung, damit „Ruhetag“ und „Noch kein Plan“ sich nicht widersprechen.
- **Auffällig:**
  - Auffällig ist ein Wert erst, wenn er um mehr als die Breite des Normalbereichs (mindestens 10 % des Medians) daneben liegt.
  - Tagessummen sind ausgenommen, weil sie tagsüber noch wachsen.

## Update 16 – Neues Design, neue Struktur, Coach-Fokus (27.12.2026)

Wird mit Update 15 und 15b als **ein** Paket „Update 15 komplett“ ausgeliefert (deine Wahl).

**E0 Bestandsaufnahme (was ist da):**

| Bereich | Seiten heute | Datei |
|---|---|---|
| Heute | 18 frei sortierbare Blöcke (Bereitschaft, Training, Lernen, Schlaf, Wasser, Kurz-Check, Habits, …) | heute.js |
| Training | Heute, Bereitschaft, Plan, Woche, Läufe, Lauf-Zonen, Kraft, Übungen, Verlauf, Verein, Mobility (#/yoga) | trainhub.js, training.js, analyse.js, verein.js, yoga.js |
| Körper | Überblick, Alle Werte, Verlauf, Training, Lernen, Ernährung, Zusammenhänge, Muster | koerper.js, explore.js, statistik.js |
| Lernen | Heute, Plan, Karten, Tests, Wissen (Update 13) | lern.js, nw.js, karten.js, … |
| Kalender | Woche/Tag mit Ziehen, Eingabe (Update 12) | kalender.js |
| Coach | Chat, Zielabfrage (#/ziele) | coach.js |
| Sonst | Gewohnheiten, Mitteilungen, Einstellungen (Garmin, Strava, Darstellung, …), Ernährung, Wochenplanung, Einstufungstest, Styleguide | diverse |

**Entscheidungen:**
1. **Stilvorbild fehlt als Bild.** Gebaut nach deiner Beschreibung (Off-White, schwarze Pillen, Koralle #E8614A, Kreise, Halbring). Kein Nachbau einer bestimmten App.
2. **Eine Akzentfarbe.** Die alten Bereichsfarben (Violett, Blau, Pink usw.) sind weg. Alle Bereiche nutzen Koralle. Für Kategorien im Kalender und Datenreihen gibt es eine ruhige Palette (Schwarz/Weiß, Koralle, drei Grautöne, gedämpftes Grün und Blau). Der Schalter „Farbstil bunt/ruhig“ entfällt.
3. **Schrift.** Zahlen jetzt in Inter fett und eng statt Barlow Condensed (näher an „groß, eng, fett“). Labels bleiben Monospace in Großbuchstaben, Abstand etwas kleiner.
4. **Statusleiste iPhone.** Neu `default` statt `black-translucent`, damit die Uhr im hellen Theme lesbar ist; die Farbe kommt aus `theme-color` je Theme. Gilt erst, wenn das Icon neu zum Home-Bildschirm hinzugefügt wird (das ist wegen des neuen Icons ohnehin nötig).
5. **Alte Startseite.** Die bisherige Startseite mit Kurz-Check, Wasser, „Eine Zeile am Tag“, Ernährung und Puls-Verlauf bleibt vollständig erhalten unter **Mehr > Tagesprotokoll** (#/tagebuch). Die neue Startseite hat nur die 5 festen Blöcke.
6. **„Mehr“ ist eine eigene Seite** (#/mehr) statt eines Blatts, damit Zurück und Deep-Links funktionieren und das iPad dieselben Einträge zeigt.
7. **Zielabfrage-Chat** (früher #/ziele) liegt jetzt unter #/ziele/chat. #/ziele ist die neue Ziele-Seite.
8. **Fußball:** Den Rückrundenstart trägst du unter Mehr > Ziele > Fußball Rückrunde > Eintragen ein (gespeichert in der Einstellung `goals16`, keine Datenbank-Änderung). Trainingstage und Spieltag bleiben in den bisherigen Fußball-Einstellungen, die Ziele-Seite öffnet sie. Leer heißt: keine Phase und keine Annahme.
9. **Keine neue Migration.** Markierungen bei den Fragen (`nw_q_marked`), Lauftyp-Korrekturen (`run_types`) und die Ziele (`goals16`) liegen in der Einstellungs-Tabelle. Das Schema bleibt bei 18.
10. **Trainings-Erkennung (Heute):** Eine geplante Einheit gilt als erledigt, wenn ein Training derselben Art im Zeitfenster von 3 Stunden liegt und mindestens die halbe geplante Dauer hat. Garmin und Strava zählen als ein Training. Du kannst jede Zuordnung von Hand korrigieren.
11. **Lauftyp automatisch** aus Titel, Zeit in den Zonen, Länge und Puls. Ohne Puls bleibt der Typ leer. Du kannst ihn bei jedem Lauf ändern, die App merkt sich das.
12. **Belastung (CTL/ATL/TSB):** Sie nutzt die Trainingslast, die Garmin pro Training liefert, mit den üblichen Zeitkonstanten 42 und 7 Tage. Unter 42 Tagen Verlauf steht „Aufwärmphase“ dabei.
13. **Fragen (Lernen):** Antworten zählen wie eine Wiederholung (`wdh`). Sie fließen also in Wiederholungsplan, Statistik und Zielnähe ein. Gemeldete Fragen kommen nicht mehr in Runden. Schwaches Thema heißt: mindestens 3 Antworten und unter 60 % richtig.
14. **VO2max-Wege:** Die drei Wege rechnen mit 3, 6 und 10 % Steigerung pro Jahr. Das sind vorsichtige Annahmen für bereits trainierte junge Menschen. Der Coach plant mit „wahrscheinlich“. Dein Wunsch 80 bleibt gespeichert.
15. **Körperzusammensetzung:** Gerechnet wird mit fettfreier Masse = Gewicht × (1 − Körperfett). Als Muskelzuwachs gelten 0,25 / 0,4 / 0,6 kg pro Monat (vorsichtig, wahrscheinlich, ehrgeizig). Gewicht und Körperfett kommen von der Waage. Fehlt die Waage, nimmt die App das Profil und sagt das dazu.
16. **Fußball-Phasen rückwärts vom Start:** Grundlage von Woche 12 bis 7 vor dem Start, Aufbau von Woche 6 bis 3, wettkampfnah in den letzten 2 Wochen, mit Entlastung in der letzten Woche. In der Saison gilt: Tag vor dem Spiel locker, zwei Tage vorher nichts Hartes, Tag danach Erholung.
17. **Wochenfokus:** Ein Satz nach festen Regeln in dieser Reihenfolge: niedrige Bereitschaft, wettkampfnahe Fußballphase, TMSnat in 6 Wochen oder weniger, Aufbauphase, Muskelaufbau, Grundlage. Ohne KI, damit er immer da ist.
18. **Kontrast:** Vergangene Tage werden nicht mehr durchsichtig gemacht, sondern grau hinterlegt, damit die Schrift lesbar bleibt (axe: 0 Fehler in hell und dunkel).
