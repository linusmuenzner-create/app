# Die Module von dirks3n – kurz erklärt

Tabs unten: **Heute · Training · Lernen · Kalender · Statistik · Coach** (Yoga/Mobility liegt unter Training).
Oben rechts: Glocke = Mitteilungen, Person = Profil.

## Heute
- Bereitschaft (HRV, Schlaf, Ruhepuls, Belastung), **Plan für heute** mit Übungen/Lauf-Blöcken,
  „Neu planen“ (max. 3× pro Tag), „In Lyfta übernehmen“, „Mit dem Coach ändern“.
- **Gewohnheiten** des Tages (wie in „Structured“: morgens / mittags / abends / jederzeit), ein Tipp
  zum Abhaken, Zähler (z. B. 1,5 von 3 Liter), „3 von 5 erledigt“.
- Yoga-Karte, Ziele, Werte-Kacheln (Tippen öffnet die Tagesdetails), Puls heute, Trainings, Termine.
- **Aktualisieren:** „Jetzt aktualisieren“ oder Seite nach unten ziehen. Oben steht, wann zuletzt neue Daten kamen.
- Einmalig: **„Spielst du Fußball?“** – Trainingstage, Spieltag, Position, Saison.
  Sonntags: **„Woche planen“** öffnet den Coach-Chat.

## Fußball-Logik (ohne eigenen Fußball-Tab)
- Spiele und Mannschaftstrainings stehen im Kalender (wöchentlich wiederholend oder einzeln).
- dirks3n erkennt **MD** (Spieltag), **MD-1** (Tag davor: keine schweren Beine, keine Sprünge),
  **MD-2** (moderat), **MD+1** (Erholung) und plant drumherum. Mannschaftstraining zählt als Training.
- Kommt ein Spiel/Training für heute oder morgen dazu, schlägt der Coach automatisch einen angepassten Plan vor.

## Kalender & Coach
- Woche mit allen Terminen (eigene, vom Coach, extern per ICS), dem Plan pro Tag und allen Planänderungen.
- **Termin eintragen:** „+ Termin“ oder „+“ am Tag. Arten: Fußballspiel, Fußballtraining, Sport, Termin, Sonstiges.
  „Jede Woche wiederholen“ für feste Trainings; einzelne Termine einer Serie lassen sich entfernen.
- **Coach-Chat:** „Samstag 15 Uhr Spiel, Donnerstag fällt Training aus“ → der Coach trägt ein/löscht.
  „Heute lieber Laufen“ → **deine** Änderung wird sofort übernommen.
  Schlägt der **Coach von sich aus** etwas vor, siehst du Grund + alt → neu und tippst „Übernehmen“ oder „Ablehnen“.
- Jede Nachricht an den Coach = 1 KI-Anfrage.

## Training
- **Alle Trainings** aus Lyfta (Kraft), Apple Health (Läufe aus der Strava-App), Fitbit und dirks3n-Yoga –
  doppelte (z. B. Uhr + Lyfta gleichzeitig) werden zusammengeführt.
- Minuten pro Woche nach Art, Belastung akut/chronisch (Verletzungsrisiko), Bestwerte, Sätze pro Körperteil,
  Lauf-Pace-Verlauf, deine Lieblingsübungen („mag ich“/„lieber nicht“).
- **Training antippen:** Puls je Minute, Pulszonen, Erholungspuls, Sätze mit Gewicht/Wdh./1RM,
  Vergleich zum letzten Mal, **Plan vs. gemacht** (z. B. Lauf-Dauer und Pace).
- **Läufe auf der Charge 6 starten** (Übung „Laufen“): Dann liefert Fitbit über Google Health kostenlos
  **Kilometer-Splits** (Zeit, Pace, Puls, Höhenmeter), **Runden** (Taste/Runde auf der Uhr), Kadenz, Schrittlänge,
  Bodenkontaktzeit, Höhenmeter, Pausen und VO₂max. dirks3n zeigt eine km-Tabelle mit Pace-Balken, schnellsten/langsamsten km,
  ob die zweite Hälfte schneller war, und bei Intervall-Plänen **jedes Intervall gegen das Ziel-Tempo**
  (dafür bei jedem Intervall auf der Uhr „Runde“ drücken). Der Coach nutzt deine echten Split-Zeiten für die nächsten Tempovorgaben.
  Die Strava-App kann parallel laufen – der Lauf wird nur einmal gezählt (Fitbit-Daten haben Vorrang).
- Strava: Die Strava-API wird nicht genutzt (deren Regeln verbieten KI-Auswertung). Läufe kommen über
  Strava-App → Apple Health → Kurzbefehl. Splits/Runden gibt es so nicht, aber Dauer, Distanz, Pace und Puls.

## Trainingsbewertung & Laufzonen
- **Jedes Training bekommt eine Note** (1–100; im Profil → Darstellung auf 1–10 umstellbar). Berechnet ohne KI aus:
  Plan umgesetzt (30 %), Intensität passend laut Pulszonen (25 %), Ausführung (25 %: Lauf-Tempo/Splits/Kadenz/Intervalle,
  Kraft-Fortschritt je Übung, Yoga-Dauer), Bereitschaft beachtet (10 %), Erholungspuls 2 min nach Ende (10 %).
- Dazu **„Gut gemacht“, „Verbessern“, „Nächstes Mal“** und deine **gefühlte Anstrengung (1–10)** mit Notiz.
- **Laufzonen** (Training-Tab): Pace-Zonen aus deinen besten 5 km am Stück (bzw. hochgerechnet), Pulszonen über
  Ruhepuls und Maximalpuls (Herzfrequenz-Reserve), Verteilung locker/mittel/hart der letzten 4 Wochen (Ziel ca. 80 % locker)
  und aerobe Effizienz (Meter pro Herzschlag – steigt, wenn du fitter wirst).
- **Anpassung:** Der Tagesplan bekommt die letzten Bewertungen, deine Anstrengung und die Zonen. Lauftempos kommen aus deinen
  Zonen; war das letzte Training zu hart oder schwach bewertet, plant dirks3n vorsichtiger; lief es leicht, wird gesteigert.
- Bewertet wird automatisch stündlich (Cronjob) und beim Öffnen eines Trainings. Die Datenbank-Tabelle legt dirks3n selbst an.

## Yoga & Mobility
- Täglich ca. 30 Minuten, Fokus für Fußballer (Beinbeuger, Hüftbeuger, Waden, Sprunggelenke,
  unterer Rücken, Hüfte). Der Coach wählt Fokus und Dauer passend zur Belastung
  (harte Tage 10–15 min, Ruhetag/nach dem Spiel länger, vor dem Spiel „Aktivierung“).
  Fokus und Dauer kannst du auch selbst wählen.
- **Geführter Timer:** Ansage der Pose (Sprache), Signalton bei Start/Ende, Haltezeit mit Ring,
  Seitenwechsel, Übergänge, Pause/Zurück/Überspringen, Bildschirm bleibt an.
  Achtung: iPhone nicht auf lautlos, Lautstärke an.
- 36 Posen als **eigene Strichfiguren** mit Kurzanleitung und „Leichter“-Variante (Posen-Bibliothek).
- Serie (Tage in Folge), Verlauf, **Beweglichkeitstests** (z. B. Sitz-Reichweite, Knie zur Wand) mit Diagramm.
- Eine Yoga-Einheit zählt als Mobility-Training; läuft die Uhr mit, wird nichts doppelt gezählt.

## Gewohnheiten
- Profil → „Gewohnheiten verwalten“ (oder auf Heute „Verwalten“): Name, Symbol, Farbe, Häufigkeit
  (täglich, bestimmte Wochentage, X-mal pro Woche), Tageszeit/Uhrzeit, Erinnerung, Tagesziel mit Einheit.
- **Automatisch abhaken** (optional): Yoga gemacht (ab 10 min), Training (ab 20 min), Schritte (ab 10.000),
  Schlaf (ab 7,5 h) – Schwelle änderbar.
- Antippen → Serie (aktuell/längste), Erfolgsquote, Kalender der letzten 90 Tage.
- **Monatsbericht** am 1. des Monats: Quote je Gewohnheit, beste/schwächste, längste Serien, Wochentage mit
  den meisten Auslassern, Vergleich zum Vormonat, Diagramm + kurzes Fazit mit Tipps von Gemini
  (**1 KI-Anfrage pro Monat**, es gehen nur Zahlen und Gewohnheits-Namen raus). Mitteilung in der App + Push.

## Mitteilungen aufs iPhone (Push)
- Nur mit der App **vom Home-Bildschirm** (iOS 16.4+). Profil → „Mitteilungen aktivieren“ → erlauben → „Test senden“.
- Kommen für: Gewohnheits-Erinnerungen (zur eingestellten Uhrzeit, Cronjob prüft alle 5 Minuten),
  Vorschläge vom Coach, Monatsbericht.
- Technik: Web-Push mit eigener Verschlüsselung, Schlüssel liegen nur auf deinem Server.

## Statistik
- Woche / Monat / 3 Monate / Jahr / **eigener Zeitraum**. Ø, min, max (mit Datum), Vergleich zum Zeitraum davor.
- Neu: SpO₂, Hauttemperatur, Atemfrequenz, VO₂max, Trainingsminuten, Laufkilometer, Yoga-Minuten.
- **Auffälligkeiten** (z. B. Ruhepuls deutlich höher als sonst), **Bestwerte**, **Zusammenhänge**
  (Schlaf und HRV und Ruhepuls und Belastung und Kraft-Volumen).
- **Antippen** eines Balkens/Punkts → Tagesdetails: Schlafphasen, Puls je Minute, Schritte je Stunde →
  Stunde antippen → Puls dieser Stunde Minute für Minute.

## Lernen (TMSnat) – 6. Tab
- Einrichtung im Chat-Stil, Quellen-Liste mit Labels **Original (offiziell)** / **Nachbau (testnah)** (DB-Tabelle, pflegbar).
- Material nur als Struktur (Kapitel, Aufgabensets mit Anzahl) – Text-Liste oder Inhaltsverzeichnis-Foto (Freigabe nötig).
- Einstufungstest, Kurztest alle 2 Wochen, 3 Probedurchläufe: App nennt echte Aufgaben + Nummern, Timer pro Untertest, Antwortbogen.
- Lernplan Woche für Woche (Phasen, Wiederholung, Mischen, Zeitdruck), Blöcke mit genauer Anweisung, Ergebnis nach jedem Block.
- Fehler-Log, Wiederholungs-Warteschlange, Themen-Landkarte, Lerntimer, Lernkraft, ehrliche Prognose mit Ampel und Plan B.
- Details: [LERNEN.md](LERNEN.md).

## Sonntags-Planung
- Termine frei eintippen → KI erkennt sie → Lernstunden → Vorschau (Termine, Lernen, Training, Yoga, Gewohnheiten) → Bestätigen → Kalender.
- Änderungen danach über den Coach (zeigt Alt/Neu).

## Trainingsbewertung – doppelt geprüft
- Regeln + unabhängige Gegenrechnung/Plausibilität; KI-Zweitmeinung nur bei Widerspruch. Bei Abweichung fragt die App nach.
- „Bewertung neu starten“ mit Korrekturen (Dauer, Anstrengung, abgebrochen, falsche Daten, Plan-Zuordnung), Versionen alt/neu.
- Startseite zeigt nach dem Training die Bewertung statt des Plans.

## Darstellung
- Hell & dunkel folgen automatisch der iPhone-Einstellung; Profil → Darstellung zum festen Umschalten.
- Logo: Variante A (Limette) ist installiert. Varianten B und C liegen in `docs/logo/`.
  Wechseln: gewünschte `logo-X.svg` als `public/assets/icons/favicon.svg` verwenden und die PNGs neu
  erzeugen (oder sag mir Bescheid, dann liefere ich die Dateien).

## KI-Anfragen pro Tag (Gemini, kostenloser Tarif)
| Wofür | Wie oft |
|---|---|
| Tagesplan | 1× morgens (+ „Neu planen“, max. 3×) |
| Coach-Chat | 1 pro Nachricht |
| Neuplanung nach Kalenderänderung (Fußball heute/morgen) | 1 pro Änderung |
| Ziel-Chat | 1 pro Nachricht |
| Monatsbericht Gewohnheiten | 1 pro Monat |
| Yoga-Einheit, Gewichte, Auswertungen, Zusammenhänge | 0 (rechnet dirks3n selbst) |
| Lernplan der Woche | 1× pro Woche |
| Sonntags-Planung (Termine erkennen) | 1 pro Eingabe |
| Bewertung: Zweitmeinung | nur bei Widerspruch |
| Coach: ungültige Befehle | höchstens 1 automatische Wiederholung |
| Übungs-Alternativen, Prüfung, Rückgängig | 0 (rechnet dirks3n selbst) |

## Coach-Zuverlässigkeit (Update 5)
- **PlanOps.php** – jede Planänderung ist ein Befehl (`set_plan`, `swap_exercise`, `move_session`, `delete_session`,
  `set_intensity`, `add_session`, `set_time`). Ablauf: prüfen → im Speicher durchspielen → in einer Datenbank-Transaktion
  speichern (alles oder nichts) → Kalender abgleichen → **Nachprüfung** (Plan, Kalender, Startseite). Jede Änderung
  steht mit alt/neu/Grund/Zeit in `d3_plan_changes` und lässt sich rückgängig machen.
- **Plan.php** – ein Tag kann mehrere Einheiten haben (Haupteinheit + bis zu 2 weitere in `d3_plan_extra`), jede mit
  Kalendereintrag und Uhrzeit.
- **DayPlanner.php** – schätzt die freie Zeit: Schlaf (aus deinen Daten), Essen, Hygiene, Wegzeiten, Puffer;
  mindestens 20 % der freien Zeit bleiben unverplant.
- **Exercises.php** – Bewegungsmuster, Alternativen (gleiches Muster, deine Geräte, keine abgelehnten Übungen),
  gemerkte Vorlieben.
- **CoachContext.php** – das kleine Kontextpaket (ca. 7 KB) für den Coach: Ziele, Geräte, Verletzungen, Trends,
  Training, Lernstand, Woche, letzte Änderungen.
- **Backup.php / Migrate.php** – vor jedem Datenbank-Umbau automatische Sicherung; Umbauten sind nummeriert
  (`schema_version`) und laufen genau einmal.
- **SelfTest.php** + `private/tests/run.php` – automatischer Test aller Änderungsarten (Profil → Selbsttest).

## Kalender (Update 5)
- **Calendar.php** – Ansichten holen sich alles über `calendar_range` (Termine inkl. Wiederholungen, Ebene, Überschneidungen
  mit Wegzeit, Fußball-Phasen). Wiederholung: täglich, wöchentlich, alle 2 Wochen, monatlich, jährlich, optional „bis“.
  `move` verschiebt: eigener Termin direkt (Serie: nur dieser oder alle), Training über PlanOps (rückgängig machbar),
  Lernblock über den Lernplan. `sendReminders` schickt Erinnerungen (Cron).
- **kalender.js** – Tag/Woche (Zeitraster, 15-Minuten-Raster, Ziehen/Länge ändern), Monat, Jahr, Liste.
- **public/kalender.ics.php** – Export-Abo (nur lesen), geschützt durch einen langen Zufallsschlüssel im Link.
  Schalter aus = Schlüssel gelöscht = Link sofort ungültig.

### Apple-Kalender: Import oder Abo – Vor- und Nachteile
| Weg | Vorteile | Nachteile |
|---|---|---|
| **Apple → dirks3n** (iCloud-Link „Öffentlicher Kalender“, so wie bisher) | Coach sieht Schule/Termine und plant drumherum; kein Passwort nötig | Link ist öffentlich lesbar, wer ihn kennt, sieht die Termine; Apple aktualisiert verzögert (bis ca. 1 h); nur lesen |
| **dirks3n → Apple** (Abo des Export-Links, neu) | Training, Lernen, Yoga direkt im iPhone-Kalender und auf der Uhr; nichts muss doppelt gepflegt werden | iPhone holt Änderungen nur alle 15–60 min; im iPhone nicht bearbeitbar; Link geheim halten (Schalter aus = sofort ungültig) |
| **Echte Zwei-Wege-Synchronisation (CalDAV)** | Änderungen in beide Richtungen | braucht Apple-ID-App-Passwort auf dem Server, viel fehleranfälliger – **bewusst nicht gebaut** |

Empfehlung: beide Einweg-Wege kombinieren. Importierte Termine werden nicht zurück exportiert (keine Doppelungen).

## Training-Tab und Ernährung (Update 5)
- **TrainingHub.php** – Ringe (Ziel = Wochenplan, sonst eigene Ziele), Wochen-Serie (volle Wochen, Ruhetage brechen nichts),
  Level (1 Punkt je Trainingsminute, 15 je Mobility-Einheit, 25 je Bestleistung), Meilensteine, Monats-Challenge
  (wechselt monatlich, Ziel = eigener Schnitt der letzten 3 Monate + 10 %), Belastung (akut/chronisch) und Muskel-Erholung.
- **Templates.php** – Vorlagen aus der Lyfta-API (falls Lyfta sie liefert), aus dem Verlauf (Trainings mit gleichem Namen,
  mind. 2-mal) oder aus dem CSV-Export. Einplanen läuft über PlanOps (geprüft, rückgängig machbar).
- **Nutrition.php** – Kalorien und Eiweiß pro Tag; Foto-Schätzung über die KI nur mit Freigabe, das Foto wird nicht gespeichert.
  Der Coach bekommt nur den 7-Tage-Schnitt (Zahlen).
- Datenbank-Update 4: Tabellen `d3_nutrition` und `d3_train_templates` (vorher automatische Sicherung).

## Lernen-Tab (Update 5)
- **StudyTest.php** – neue Testart `einstufung1h` (8 NW, 3 MNG, 3 QFP, 20 FL, 3 TV, 3 DT, 3 APS ≈ 60 min).
  `placementDone()` = kurze oder lange Einstufung abgeschlossen. Danach plant `StudyPlan::generateWeek` automatisch.
- **StudyPlan / WeekPlan / Cron** – planen keine Lernblöcke, solange die Einstufung fehlt.
- **StudyTrack::game()** – Lerntage in Folge, Wochenminuten gegen Plan, Level, Meilensteine.
- API `study_gate` – kleine Abfrage, ob Onboarding und Einstufung erledigt sind (sperrt die übrigen Seiten).

## Mobility & Yoga (Update 5)
- **YogaPoses.php** – `ALT` (zweite Stellung für Posen in Bewegung) und `PROGRESSIONS` (9 Familien, leicht → schwer).
- **Yoga.php** – `PROGRAMS` (5 Programme), `program()/setProgram()`, Zählung nach jeder Einheit, `library()` mit freigeschalteten Stufen.
  Reihenfolge für die Tages-Einheit: deine Auswahl → Coach → Programm → Standard.
- **core.js `figureAnim`** – eigene SVG-Animation der Strichfiguren (SMIL), still bei „Bewegung reduzieren“.
- Fix: `Aggregator::recomputeDay` nutzt verschachtelbare Transaktionen (`Db::begin`).

## Statistik (Update 5)
- `private/src/StatsOverview.php`: baut den Überblick für die Statistik (Kacheln mit Vorzeitraum-Vergleich, Ziele hochgerechnet,
  Tageswerte für Raster und Tageszusammenfassung, Lernen nach Untertest, Ernährung pro Tag, Erkenntnisse als Regeln – keine KI).
- API `stats` liefert zusätzlich `overview`; `day_detail` liefert zusätzlich `study_min` und `nutrition`.
- `public/assets/js/statistik.js`: Abschnitte über `#/statistik/<abschnitt>` (koerper, training, lernen, ernaehrung).

## Einstufungstest 90 min (Update 7)
- **private/data/einstufung90.php** – 54 eigene Aufgaben (48 + 6 Reserve) mit Lösung, Lösungsweg, „Warum falsch“, Thema, Schwierigkeit.
  Tabellen und Diagramme als HTML/SVG (keine Bilder, passt aufs iPhone).
- **PlacementTest.php** – Aufgabenbank einlesen (`sync`), Durchgang anlegen, starten (mit Sicherung), Antworten speichern,
  Gruppen-Zeit auf dem Server (abgelaufene Gruppen enden automatisch, die nächste startet), Auswertung
  (Ratekorrektur, 80-%-Bandbreite, Hochrechnung auf 156, Fehlertypen, Zusammenfassung), Export, Fehler-Speicher.
  Braucht keine KI.
- **einstufung.js** – Oberfläche: Einführung, Themenliste, Test (eine Aufgabe pro Bildschirm, Warteschlange für Offline-Antworten),
  Ergebnis, Aufgabe wiederholen.
- Tabellen: `d3_pt_tasks`, `d3_pt_runs`, `d3_pt_answers` (Datenbank-Version 5).
- **Study.php** – Ziel in Prozent (`target_pct` → `target_correct`), Tages-Höchstzeit, Fahrtzeit, feste Zeiten.

## Vereinsplan und Trainings von Hand (Update 8)
- **private/data/vereinsplan_winter2026.php** – Pflicht-Plan Wintervorbereitung 2026/2027 (Einheiten, Ablauf, Wochenraster, Abgleich-Regeln).
- **private/data/lyfta_routinen.php** – deine drei Lyfta-Routinen (die Lyfta-Schnittstelle liefert keine Routinen).
- **ClubPlan.php** – Pläne prüfen/aktivieren (ersetzen/ergänzen, Archiv), Einheiten pro Tag, Tagesplan für den Coach (`planFor`),
  Faustregeln fürs Verschieben (`check`, `options`, `move`), Wochen-Check per Cronjob (`rebalance`), Erfüllung (`overview`),
  Abgleich mit Läufen (`matchRecent`, `checkRun`, `assign`), Import aus PDF/Fotos über Gemini (`importFiles`, `fromImport`).
- **Workouts.php** – Trainings von Hand (`add`), deine Version über importierten Trainings (`update`, `reset`, `hide`, `delete`),
  Doppelte (`duplicates`, `decidePair`, `split`), Coach-Vorschläge mit Bestätigung und Rückgängig (`propose`, `decideProposal`, `undoProposal`).
  `apply` legt deine Version über die Rohdaten; `Aggregator::dedupedWorkouts` nutzt sie überall (Belastung, Statistik, Coach, Vereinsplan).
- **Decision.php** – `computeClub`: Pflicht fest, Extras nur bei guten Werten; `dutyHealth` für Warnzeichen.
- **verein.js** – Bereich Training → Verein (Woche, Einheit, Verschieben, Zuordnen, Vorschau, Import mit Korrektur, Archiv).
- **workouts.js** – Formular „Training eintragen/bearbeiten“, Karte „Deine Daten“, Doppelte, Coach-Vorschlagskarte.
- Tabellen: `d3_club_plans`, `d3_duty_units`, `d3_workout_pairs`, neue Spalten in `d3_workout_overrides` (Datenbank-Version 6).
