# Quellen (Update 12+13)

Was in den Rechnungen der App steckt und woher es kommt. „Bitte prüfen“ heißt: Ich konnte die Zahl nicht gegen das Original abgleichen.

## Körper

| Thema | Quelle | Wo in der App | Status |
|---|---|---|---|
| VO2max-Referenzwerte (Mittelwert je Altersgruppe, Männer und Frauen) | Loe H, Rognmo Ø, Saltin B, Wisløff U (2013): *Aerobic Capacity Reference Data in 3816 Healthy Men and Women 20–90 Years.* PLoS ONE 8(5): e64319. HUNT Fitness Study, Norwegen, Laufband-Messung. | `private/data/vo2max-normen.json`, Fitness-Alter | **bitte prüfen** (Werte aus der Erinnerung übernommen, nicht gegen die Tabelle im Artikel abgeglichen) |
| VO2max ohne Messung (Formel mit Alter, BMI, Geschlecht, Aktivität) | Jackson AS, Blair SN, Mahar MT, Wier LT, Ross RM, Stuteville JE (1990): *Prediction of functional aerobic capacity without exercise testing.* Med Sci Sports Exerc 22(6): 863–870. | Fitness-Alter, dritter Weg | Formel aus der Veröffentlichung; die Zuordnung „Trainingsminuten pro Woche → Aktivitätsstufe PA-R“ habe ich vereinfacht festgelegt |
| Belastung akut (7 Tage) zu chronisch (28 Tage) | Gabbett TJ (2016): *The training–injury prevention paradox: should athletes be training smarter and harder?* Br J Sports Med 50: 273–280. | Körper → Belastung | Nur das Prinzip (Verhältnis akut/chronisch). Grenzwerte als grobe Orientierung, kein Verletzungsrisiko-Rechner |
| Normalwert als Median der letzten 28 Tage, mindestens 14 Tage | eigene Festlegung (Median ist robust gegen einzelne Ausreißer) | Körper → Normalwerte, Bereitschaft | Festlegung |
| Gewichte der Bereitschaft (HRV 35 %, Schlaf 30 %, Ruhepuls 20 %, Belastung 15 %) | eigene Festlegung, angelehnt an die Gewichtung, die Sport-Uhren typischerweise beschreiben | Körper → Bereitschaft | Festlegung, nicht wissenschaftlich geeicht |
| Schlafziel 8 h | eigene Festlegung (Jugendliche/junge Erwachsene: Empfehlungen meist 7–9 h) | Schlafschuld | Festlegung |
| FIT-Dateiformat | Garmin FIT SDK, Protokollbeschreibung (developer.garmin.com/fit/protocol) | `private/src/FitParser.php` | nach Spezifikation gebaut, mit selbst erzeugten FIT-Dateien getestet |
| Garmin-Daten-Felder | Garmin Health API (Dailies, Sleeps, HRV, User Metrics, Body Composition, Activities) | `private/src/GarminSync.php` | gegen nachgebaute Antworten getestet, nicht gegen echte |

## Lernen

| Thema | Quelle | Wo in der App | Status |
|---|---|---|---|
| Wiederholungsabstände 1, 3, 7, 14, 30 Tage | Prinzip der verteilten Wiederholung (Leitner-Kartenkasten). Die genauen Abstände habe ich festgelegt. | Karten, Fragen | Festlegung; spätestens am 7.5.2027 ist jede Frage noch einmal dran |
| Tippfehler-Toleranz im Modus „Schreiben“ | Levenshtein-Abstand (bis 20 % = richtig, bis 35 % = fast richtig) | Karten → Schreiben | Festlegung |
| Feiertage Baden-Württemberg | Feiertagsgesetz Baden-Württemberg (Neujahr, Heilige Drei Könige, Karfreitag, Ostermontag, 1. Mai, Christi Himmelfahrt, Pfingstmontag, Fronleichnam, …) | freie Tage im Lernplan | abschaltbar |
| Lerninhalte | deine Bücher, über deinen Claude-Chat in Lerneinheiten umgewandelt | Import | nur privat, keine Weitergabe |

## Software und Gestaltung
Lizenzen der Schriften und Symbole: `docs/licenses.md`.
