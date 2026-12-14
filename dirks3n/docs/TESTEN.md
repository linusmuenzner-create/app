# dirks3n testen – Checkliste

Nach der Installation von oben nach unten abhaken. Dauer: ca. 30 Minuten (Fitbit-Verlauf und Lyfta
laufen danach im Hintergrund weiter). Wenn etwas nicht klappt: Punkt notieren und mir schicken.

## 1. Login & Sicherheit
- [ ] <https://dirks3n.munzner.net> → Login-Seite, Schloss im Browser.
- [ ] `http://dirks3n.munzner.net` (ohne s) → leitet auf https um.
- [ ] Falsches Passwort → „Benutzername oder Passwort falsch.“
- [ ] `/setup.php` → „Einrichtung bereits abgeschlossen“.
- [ ] `/private/config.php` → **nicht erreichbar** (403/404).
- [ ] `/cron.php` ohne `?key=` → „Falscher Schlüssel“.
- [ ] `/google-webhook.php` im Browser → „POST erwartet“ (kein Inhalt sichtbar).
- [ ] Profil → Server & Abruf: PHP OK, Laufzeit OK, HTTPS OK.

## 2. Aussehen, Tabs, Logo
- [ ] Unten 5 Tabs: Heute · Training · Yoga · Kalender · Statistik. Oben rechts Glocke, Sprechblase, Person.
- [ ] iPhone auf Dunkelmodus stellen → dirks3n wird dunkel; zurück → hell.
- [ ] Profil → Darstellung → „Dunkel“ / „Hell“ / „Automatisch“ funktioniert.
- [ ] App neu zum Home-Bildschirm hinzufügen → neues Logo (Limette, „d3“).

## 3. Cronjob alle 5 Minuten
- [ ] cron-job.org eingerichtet (ANLEITUNG Schritt 10), „Test-Lauf“ → Antwort z. B. „Fitbit (schnell): Fitbit aktuell“.
- [ ] Nach 10 Minuten: Profil → Server & Abruf → „Cronjob zuletzt: vor x min“.
- [ ] Cron-URL mit `&job=lyfta` / `&job=calendar` / `&job=habits` im Browser → jeweils eine Zeile Ergebnis.

## 4. Fitbit (Google Health) & 5-Minuten-Daten
- [ ] Profil → Fitbit → **Mit Google verbinden** → „Fitbit verbunden“ (alle Häkchen setzen).
- [ ] Nach 1–3 Stunden: „Verlauf (90 Tage)“ = 100 %.
- [ ] Heute: „Aktualisiert vor x min“. **Jetzt aktualisieren** → Meldung „Fitbit aktuell“.
- [ ] Heute nach unten ziehen → „Loslassen zum Aktualisieren“ → lädt neu.
- [ ] Zweimal innerhalb einer Minute aktualisieren → „Gerade erst aktualisiert“ (Schutz vor zu vielen Abrufen).
- [ ] Kacheln SpO₂, Atemfrequenz, Hauttemperatur erscheinen (nach der ersten Nacht mit Uhr).
- [ ] Kachel antippen → Tagesdetails (Schlafphasen, Puls je Minute, Schritte je Stunde).
- [ ] In den Tagesdetails einen Schritte-Balken antippen → Puls dieser Stunde Minute für Minute; „Ganzer Tag“ zurück.
- [ ] (Optional, Webhook) GOOGLE-HEALTH.md Teil D → Profil zeigt „Google-Webhook: zuletzt …“.

## 5. KI (Gemini)
- [ ] Profil → KI-Coach → „Verbindung testen“ → „Verbindung zu Gemini funktioniert“.
- [ ] Heute → **Neu planen** → Plan kommt vom „Coach“, Profil zeigt „Anfragen heute: 1 / 40“.
- [ ] Datenschutz-Schalter Körper-/Essensfotos lassen sich schalten.

## 6. Lyfta
- [ ] `lyfta_api_key` eingetragen (LYFTA.md) → Training → „Jetzt abrufen“ → „x Trainings aktualisiert“.
- [ ] Profil → Lyfta zeigt Anzahl Trainings und Übungen.
- [ ] Training-Tab: Uhrzeiten der Lyfta-Trainings stimmen (sonst `lyfta_time_utc` umstellen).
- [ ] Ein Krafttraining, bei dem die Fitbit mitlief, erscheint **einmal** mit „Lyfta + Fitbit“.
- [ ] Tagesplan mit Kraftübungen → **In Lyfta übernehmen** → in Lyfta unter Programme → „dirks3n“ ist die Vorlage.
- [ ] Gewicht in der Vorlage entspricht deinem letzten Training (bzw. +2,5 kg, wenn du alle Wdh. geschafft hast).

## 7. Training-Tab
- [ ] 4 Wochen / 3 Monate / Jahr umschalten; Diagramm „Minuten pro Woche“ nach Art.
- [ ] „Belastung akut/chronisch“ zeigt Verhältnis und Einschätzung.
- [ ] Ein Training antippen → Puls je Minute, Pulszonen, Sätze mit 1RM, „Plan vs. gemacht“.
- [ ] Eine Übung antippen → Verlauf (1RM, schwerster Satz, Volumen); „mag ich“/„lieber nicht“ setzen.
- [ ] Ein Lauf (Strava-App → Apple Health → Kurzbefehl) erscheint mit km, Pace und Puls.
- [ ] Einen Lauf **auf der Charge 6 starten** (Übung „Laufen“) → nach dem Sync: Training → Lauf antippen →
      Karte „Kilometer-Splits“ mit Pace je km, Kadenz, Höhenmetern. Läuft Strava parallel, steht der Lauf nur einmal da.
- [ ] Intervall-Tag: bei jedem Intervall auf der Uhr „Runde“ drücken → „Plan vs. gemacht“ zeigt jedes Intervall mit Ziel-Pace.

## 7b. Trainingsbewertung & Laufzonen
- [ ] Training antippen → Karte **„Bewertung“** mit Note, Teilnoten, „Gut gemacht“ / „Verbessern“ / „Nächstes Mal“.
- [ ] Anstrengung 1–10 antippen (+ Notiz) → „Bewertung aktualisiert“. Passt sie nicht zum Plan, steht ein Hinweis dabei.
- [ ] Training-Liste, Heute und Statistik zeigen die Note als farbiges Kästchen.
- [ ] Profil → Darstellung → „1–10“ → Noten erscheinen als z. B. 7,1.
- [ ] Training-Tab: Karten **„Trainingsbewertungen“** und **„Deine Laufzonen“** (Pace + Puls je Zone, 80/20-Verteilung, Effizienz).
- [ ] Nach einem als zu hart empfundenen Training (Anstrengung 9–10 bei „leicht/mittel“): „Neu planen“ → Plan ist vorsichtiger und erwähnt das.
- [ ] Lauf-Plan: Tempos stimmen mit deinen Zonen überein (locker = Zone „Locker“, Intervalle = Zone „Intervall“).

## 8. Fußball, Kalender, Coach
- [ ] Heute → „Spielst du Fußball?“ → Trainingstage + Spieltag eintragen → stehen jede Woche im Kalender (wiederholt sich).
- [ ] Kalender: Tag mit Spiel zeigt **MD**, Tag davor **MD-1**, danach **MD+1**.
- [ ] „+ Termin“ → Fußballspiel morgen eintragen → Hinweis „Coach hat einen Vorschlag“ (falls der Plan anders wird)
      → im Kalender/auf Heute: Grund, alt → neu, **Übernehmen** / **Ablehnen**.
- [ ] Serien-Termin antippen → „Nur am … entfernen“ entfernt genau diesen einen Termin.
- [ ] Coach-Chat : „Samstag 15 Uhr Spiel, Donnerstag 19 Uhr Training“ → beide Termine eingetragen, im Chat bestätigt.
- [ ] Coach-Chat: „Heute lieber Laufen statt Kraft“ → Plan wird **sofort** geändert, Kalender zeigt „Deine Änderung: … → …“.
- [ ] Sonntag: Heute zeigt „Woche planen“ → öffnet den Coach mit vorbereitetem Text.

## 9. Yoga
- [ ] Yoga-Tab: Einheit vom Coach (Fokus + Minuten); Fokus/Dauer umschalten ändert die Posen.
- [ ] Pose in der Liste antippen → Strichfigur, Anleitung, „Leichter“-Variante.
- [ ] **Einheit starten** (Ton an!) → Ansage der Pose, 10 s Vorbereitung, Signalton, Countdown mit Ring.
- [ ] Seitige Posen: erst rechte, dann linke Seite (Figur gespiegelt).
- [ ] Pause / Zurück / Überspringen funktionieren; Bildschirm bleibt an.
- [ ] Nach dem Ende: „Geschafft!“ mit Serie; Training-Tab zeigt „Yoga · …“; Heute-Karte „Heute erledigt OK“.
- [ ] Beweglichkeitstest eintragen (z. B. Sitz-Reichweite) → zweiter Wert → Diagramm erscheint.

## 10. Gewohnheiten
- [ ] Profil → „Gewohnheiten verwalten“ → **Neu**: z. B. „Wasser“, täglich, Ziel 3 Liter, Erinnerung 09:00.
- [ ] Weitere: „Dehnen“ an Mo/Mi/Fr morgens; „Lesen“ 3× pro Woche; „Yoga“ automatisch (Yoga gemacht).
- [ ] Heute zeigt die Liste nach Tageszeit, „x von y erledigt“; ein Tipp hakt ab, nochmal tippen hebt auf.
- [ ] Zähler +/− bei „Wasser“; bei 3 Liter wird es automatisch erledigt.
- [ ] Nach einer Yoga-Einheit ist „Yoga“ automatisch abgehakt („automatisch“).
- [ ] Gewohnheit antippen (Verwalten-Liste) → Serie, Erfolgsquote, 90-Tage-Kalender.
- [ ] „Diesen Monat bisher ansehen“ → Quoten-Tabelle und Diagramm.
- [ ] Monatsbericht sofort testen: Cron-URL mit `&job=report&force=1` → Glocke zeigt „Deine Gewohnheiten im …“.

## 11. Mitteilungen (Push)
- [ ] App vom **Home-Bildschirm** öffnen → Profil → **Mitteilungen aktivieren** → erlauben.
- [ ] „Test senden“ → Mitteilung „Mitteilungen funktionieren“ erscheint (auch bei geschlossener App).
- [ ] Gewohnheit mit Erinnerung auf in 5 Minuten stellen → Push kommt (innerhalb von 5–10 Minuten).
- [ ] Mitteilung antippen → App öffnet die passende Seite.

## 12. Statistik
- [ ] Woche / Monat / 3 Mon. / Jahr / **Eigener** (Zeitraum wählen) funktionieren.
- [ ] Karten zeigen Ø, min, max mit Datum und Vergleich zum Zeitraum davor.
- [ ] „Auffällig“, „Bestwerte“ und (ab ca. 2 Wochen Daten) „Zusammenhänge“ erscheinen.
- [ ] Balken/Punkt antippen → Tagesdetails dieses Tages.

## 13. Ziele & Apple Health
- [ ] Ziel-Chat (Profil → Ziele → „Im Chat ändern“) funktioniert wie bisher.
- [ ] Kurzbefehl „dirks3n Sync“ → „… Werte gespeichert“; zweimal ausführen → keine doppelten Werte.

## 14. Lernen (TMSnat) – Update 4
- [ ] Unten gibt es 6 Tabs; „Lernen“ öffnet beim ersten Mal die Einrichtung (6 Fragen im Chat-Stil).
- [ ] Nach der Einrichtung: Tabelle „Passung deiner Materialien“ (OK / nur Nachbau / Lücke, „entfällt“-Untertests genannt).
- [ ] Quellen & Material: Bei „Offizielle Lernplattform 2“ → „Liste einfügen“ → z. B. `Beispiele TV | TV | 18` → erscheint mit „18 Aufg.“.
- [ ] Überall stehen die Labels **Original** (grün) bzw. **Nachbau** (orange).
- [ ] Tests → Einstufung → Vorschau nennt pro Untertest Quelle + Aufgabennummern → „Test anlegen“.
- [ ] Im Test: Start → Timer läuft rückwärts; A–E antippen; Lösungsschlüssel (genau so viele Buchstaben wie Aufgaben) → „Abgleichen“ → grün/rot; bei Rot Ursache wählen.
- [ ] „Test auswerten“ → Prozent je Untertest, Zeit pro Aufgabe, Stärken/Schwächen; Fehler stehen im Fehler-Log.
- [ ] Startseite Lernen: Prognose mit Spanne + Ampel; bei „gefährdet“ ein Plan B.
- [ ] „Lernwoche planen“ → Blöcke mit genauer Anweisung (Quelle, Aufgaben x–y, Zielzeit) erscheinen, auch im Kalender (lila).
- [ ] Block: „Starten“ → Lerntimer (Pause zählt nicht) → „Beenden“ → Ergebnis eintragen → Toast; nach demselben Fehlergrund 2× kommt ein Extra-Block.
- [ ] „Verschieben“ → Block wandert auf den gewählten Tag (auch im Kalender).
- [ ] Heute fällig: Fehler „Gekonnt/Nochmal“, Kapitel mit Sicherheit 1–5.
- [ ] Auswertung Woche/Monat: Lernzeit vs. Plan, je Untertest, Schlaf und Trefferquote.
- [ ] Coach: „Verschieb den Lernblock von Freitag auf Samstag“ → Vorschlag mit Alt/Neu → bestätigen.

## 15. Sonntags-Planung
- [ ] Sonntag: Banner „Woche planen“ auf der Startseite (und Push ab 17 Uhr).
- [ ] Termine frei eintippen → „Termine erkennen“ → Liste; Unklares wird nachgefragt; „x“ entfernt, „Termin ergänzen“ fügt hinzu.
- [ ] Stunden eingeben → „Wochenplan erstellen“ → Vorschau pro Tag (Termine, Lernen, Trainingsrichtung, Yoga).
- [ ] Vor „Bestätigen“ steht noch nichts Neues im Kalender; danach schon.

## 16. Bewertung neu & Startseite nach dem Training
- [ ] Training öffnen → Bewertung zeigt „Doppelt geprüft …“ oder bei Widerspruch einen gelben Kasten mit Frage (+ ggf. Zweitmeinung der KI).
- [ ] „Bewertung neu starten / korrigieren“ → Dauer, Anstrengung, Plan-Tag, abgebrochen, falsche Daten → „Neu bewerten“ → Toast alt → neu; „Versionen“ zeigt die Historie.
- [ ] „Falsche Daten“ → Bewertung „Nicht bewertet“.
- [ ] Coach: „Mein Lauf gestern war nur 30 Minuten, bitte neu bewerten“ → Vorschlag → bestätigen.
- [ ] Nach dem Haupttraining (≥ 15 min, kein Yoga) zeigt die Startseite statt des Plans die **Bewertung** (Score, gut/besser, Belastung, Erholungstipp); der Plan ist aufklappbar.
- [ ] Ohne Uhr: „Training erledigt (ohne Uhr)“ → Minuten → Startseite zeigt die Bewertung.

## 17. Coach-Zuverlässigkeit – Update 5, Schritt 1

**Automatischer Test (am wichtigsten):**
- In der App: **Profil → Sicherung & Selbsttest → „Selbsttest starten“**. Es erscheint „31/31 bestanden“.
  Der Test probiert Tauschen, Verschieben, Löschen, Intensität, zweite Einheit, Fehlerfälle und Rückgängig in einer
  Probe-Transaktion aus und setzt danach **alles zurück** – deine echten Daten bleiben unberührt.
- Alternativ per SSH/Terminal: `php private/tests/run.php` (Ausgabe `[OK]`/`[FEHL]`, Rückgabewert 1 bei Fehlern).

**Von Hand im Coach-Chat:**
1. „Tausch die Kniebeuge gegen Frontkniebeuge“ → Karte „Deine Änderung · Übung getauscht“, darunter
   „Geprüft: Plan, Kalender und Startseite stimmen“. Auf der Startseite steht die neue Übung.
2. „Rückgängig“ auf der Karte → alter Plan ist wieder da (auch im Kalender).
3. „Gib mir Alternativen für Bankdrücken“ → 2–3 Buttons mit Übungen. Antippen = sofort eingeplant, die alte Übung wird
   künftig nicht mehr eingeplant (in Profil → Training & Coach wieder entfernbar).
4. „Verschieb das Training auf morgen 18 Uhr“ → heute frei, morgen 18:00 im Kalender.
5. „Heute zusätzlich 20 min locker laufen“ → zweite Einheit-Karte auf der Startseite mit eigener Uhrzeit.
6. Etwas Unmögliches („Verschieb Einheit 5“) → rote Antwort „Das konnte ich nicht umsetzen … Es wurde nichts geändert.“
7. Fragt der Coach von sich aus etwas vor (z. B. „Wäre morgen Oberkörper sinnvoll?“) → Vorschlag mit
   „Übernehmen / Ablehnen“. Erst nach „Übernehmen“ ändert sich der Plan.

**Startseite:** Pfeil-Symbol neben jeder Übung → Alternativen → antippen → sofort getauscht.

**Sicherungen:** Profil → „Jetzt sichern“ legt eine Datenbank-Sicherung an („Laden“ lädt sie als .sql.gz herunter).
Vor jedem Datenbank-Umbau macht dirks3n das automatisch (Ordner `private/backups/`, nicht aus dem Internet erreichbar).

## 18. Kalender wie Apple – Update 5, Schritt 4

**Automatisch:** Profil → „Selbsttest starten“ → jetzt **34/34**. Neu geprüft: Serie „alle 2 Wochen“, Überschneidung
inklusive Wegzeit, „nur diesen Termin“ einer Serie verschieben.

**Von Hand (am iPhone):**
1. Tab **Kalender** → oben „Tag · Woche · Monat · Jahr · Liste“. Wischen nach links/rechts blättert, „Heute“ springt zurück.
   In Tag/Woche zeigt eine rote Linie die aktuelle Uhrzeit.
2. **Neuer Termin:** auf eine freie Stelle im Raster tippen (oder lange drücken) → Formular mit Titel, Ort, Ganztägig,
   Beginn/Ende, Wiederholen, Wegzeit, Erinnerung, Kalender, Notiz. Speichern → Termin steht im Raster.
   Mit Wegzeit siehst du einen schraffierten Streifen davor.
3. **Verschieben:** Termin ca. eine halbe Sekunde gedrückt halten, dann ziehen (in der Woche auch auf einen anderen Tag).
   **Länge ändern:** am kleinen Strich unten am Termin ziehen. Bei Serien fragt die App „Nur diesen / Alle“.
4. **Training/Lernblöcke** lassen sich genauso ziehen. Training wird dabei als Planänderung gespeichert
   (mit Rückgängig im Coach), Lernblöcke wandern im Lernplan mit. Vergangenes lässt sich nicht verschieben.
5. **Ebenen:** die farbigen Knöpfe (Termine, Training, Yoga, Lernen, Fußball, Importiert) blenden Ebenen aus/ein.
6. **Überschneidungen:** roter Hinweis „… Überschneidung ab heute“ → öffnet die Liste. Überlappende Termine stehen im
   Raster nebeneinander.
7. **Erinnerung:** Termin mit „15 min vorher“ anlegen → zur Zeit kommt eine Mitteilung (läuft über den Cron alle 5 min,
   kann also bis zu 5 min später kommen).
8. **Coach-Vorschläge:** der grüne Streifen „Ein Vorschlag vom Coach – ansehen“ öffnet die Karten zum Übernehmen/Ablehnen.
9. **Zahnrad-Symbol** (Tacho oben rechts): Fußball-Rhythmus, Apple-Kalender neu laden, Woche planen,
   **dirks3n im iPhone-Kalender abonnieren** (Schalter an → Link kopieren → iPhone: Einstellungen → Kalender → Accounts →
   Account hinzufügen → Andere → Kalenderabo hinzufügen → Link einfügen).

## 19. Training-Tab und Ernährung – Update 5, Schritt 5

**Automatisch:** Profil → „Selbsttest starten“ → **40/40** (neu: Ernährung, Vorlagen aus CSV einplanen, Ringe/Level/Challenge).

**Training-Tab** – oben die Leiste „Heute · Woche · Plan · Übungen · Verlauf · Mobility“:
1. **Heute:** dein heutiges Training, drei Wochenringe (Einheiten, Minuten, Mobility), Wochen-Serie, Level,
   Belastung & Erholung (inkl. welche Muskeln noch müde sind), Monats-Challenge, Bestleistungen und Meilensteine.
   „Ziele“ stellt die Ringe ein (gelten nur, wenn für die Woche nichts geplant ist).
2. **Woche:** jeder Tag mit Plan und Erledigtem, grüner Haken = gemacht. „Vorher/Nächste“ blättert.
3. **Plan:** die nächsten 14 Tage. Unten **Vorlagen**: „Aus Lyfta + Verlauf holen“ oder „CSV importieren“
   (Lyfta-App → Profil → Einstellungen → Daten exportieren). Plus-Zeichen an einem Tag → Vorlage wählen → „Einplanen“.
   Danach steht sie im Plan, im Kalender und auf der Startseite (Rückgängig über den Coach-Verlauf).
4. **Übungen:** suchen, nach Körperteil filtern, Daumen hoch/runter (der Coach richtet sich danach), antippen = Verlauf.
5. **Verlauf:** alle Trainings mit Bewertungen und Diagrammen (wie bisher).

**Ernährung** (Startseite, Training → Heute, oder Seite „Details“):
1. „Eintragen“ → Name, Kalorien, Eiweiß → Speichern. Früher gegessenes lässt sich oben antippen.
2. „Foto schätzen“ → beim ersten Mal Freigabe bestätigen → Foto aufnehmen → die KI schlägt Werte vor →
   prüfen/korrigieren → Speichern. Gespeichert wird nur das Ergebnis, nicht das Foto.
3. Ist das KI-Tageslimit erreicht, steht das im Fenster – dann Zahlen direkt eintragen.
4. Details-Seite: letzte 14 Tage und Ziele (automatisch aus dem Gewicht oder selbst einstellen).

## 20. Lernen-Tab und Einstufung – Update 5, Schritt 6

**Automatisch:** Selbsttest → **41/41** (neu: kein Lernplan ohne Einstufung, Einstufung ca. 1 h mit allen 7 Untertests).

1. Oben im Lernen-Tab: **Heute · Plan · Themen · Tests · Auswertung**.
2. **Einstufung ist Pflicht:** Solange kein Einstufungstest abgeschlossen ist, zeigt der Tab nur die Seite „Einstufung“
   (ca. 1 h, alle 7 Untertests, Aufgaben aus deinen echten Quellen). Offen bleiben nur Quellen, Timer und der Test selbst.
   Dein alter langer Test (2,5 h) zählt – deshalb siehst du die Sperre bei dir wahrscheinlich nicht.
3. Nach dem Abschluss plant der Coach die Lernwoche automatisch nach deinen Ergebnissen (Mitteilung „Einstufung ausgewertet“).
   Die Sonntags-Planung legt vorher keine Lernblöcke an, sondern weist auf den Test hin.
4. **Dranbleiben-Karte:** Lerntage in Folge (freie Tage ohne Plan brechen nichts), Minuten diese Woche gegen Plan,
   Level (1 Punkt je Lernminute, 2 je richtige Testaufgabe), nächste Meilensteine.
5. Unter **Tests** gibt es jetzt „Einstufung (~1 h)“ und weiterhin die lange Version.

## 21. Mobility & Yoga – Update 5, Schritt 7

**Automatisch:** Selbsttest → **42/42** (neu: Programm zählt höchstens eine Einheit pro Tag, alle Stufen vollständig).

Training → **Mobility**, oben „Heute · Programme · Bibliothek · Tests“:
1. **Heute:** Einheit des Tages. Hat der Coach etwas vorgesehen, steht „Tipp vom Coach“; läuft ein Programm, „aus Programm“.
   Die Figur oben bewegt sich: Posen in Bewegung (z. B. Katze-Kuh) wechseln fließend, gehaltene Posen „atmen“ sanft.
   Mit „Bewegung reduzieren“ am iPhone bleiben die Figuren still.
2. **Programme:** z. B. „Hüfte frei in 2 Wochen“ → Starten. Jede Einheit ab 5 min zählt (max. eine pro Tag).
   Am Ende kommt eine Mitteilung mit dem Hinweis, neu zu messen.
3. **Bibliothek:** filtern nach Stufen, Position oder Ziel. Pose antippen → große, bewegte Figur, Anleitung,
   „Leichter“ / „Nächste Stufe“. Die nächste Stufe ist frei, wenn du die vorige 3-mal gehalten hast.
4. **Tests:** Beweglichkeit messen (monatlich), Diagramm „Fortschritt seit der ersten Messung“ und letzte Einheiten.

## 22. Statistik – Update 5, Schritt 8

**Automatisch:** Selbsttest → **43/43** (neu: Statistik-Überblick mit Kacheln, Zielen und Tageswerten).

Statistik-Tab, oben „Überblick · Körper · Training · Lernen · Ernährung“, darunter der Zeitraum (Woche bis Eigener):
1. **Überblick:** „Heute auf einen Blick“ (antippen → Tagesdetails), Kacheln mit Vergleich zum gleich langen Zeitraum davor
   (grün = besser, orange = schlechter), Kachel antippen → passender Abschnitt.
2. **Erkenntnisse:** kurze Sätze aus deinen Daten (ohne KI), z. B. „Du hast 1,5 h mehr gelernt als davor“.
3. **Ziele im Zeitraum:** deine Wochenziele (Training-Tab) auf den Zeitraum hochgerechnet, plus Lernplan und Eiweißziel.
4. **Aktive Tage:** Kalender-Raster, je dunkler desto mehr Training + Mobility + Lernen. Tag antippen → Tagesdetails.
5. **Körper / Training:** die bekannten Diagramme (Balken/Punkt antippen → Tag). **Lernen:** Minuten pro Tag und nach Untertest.
   **Ernährung:** Kalorien und Eiweiß pro Tag mit gestrichelter Ziellinie (leere Tage = nichts eingetragen).
6. **Tagesdetails** zeigen jetzt auch Lernminuten und Gegessenes (kcal, Eiweiß).
7. Fortschrittsbalken in Training und Ernährung sind jetzt sichtbar (die Farbe fehlte vorher).

## 23. Zielabfrage und Einstufungstest 90 min – Update 7

**Automatisch:** Selbsttest → **51/51** (neu: Aufgabenbank 48 + Reserve, Antwort/Sicherheit/Markierung/Zeit gespeichert,
Gruppen laufen nach Absturz automatisch weiter, zu späte Antwort abgelehnt, offline rechtzeitig gegebene angenommen,
Auswertung mit Bandbreite, Fehler-Speicher, 80 % = 125 Punkte). Läuft gerade ein echter Test, werden diese Prüfungen übersprungen.

**Zielabfrage (Lernen-Tab):**
1. Ziel-Schieber auf 80 % → es steht „125 von 156 Punkten“. Abstand zur Prognose ändert sich beim Schieben sofort.
2. „Was sind Rohpunkte?“ aufklappen → Erklärung und Link zur offiziellen Seite.
3. Prognose-Karte → „Ziel ändern“ → ändern → speichern → Prognose-Karte zeigt das neue Ziel.

**Einstufungstest (nicht mit dem echten Durchgang testen – der verbraucht die Aufgaben):**
Alles unten ist in der Entwicklungsumgebung im iPhone-Format durchgespielt (hell und dunkel):
1. Einführung → „Test vorbereiten“ → Themenliste → „kenne ich“ tauscht gegen Reserve (Zähler „Reserve übrig“ sinkt).
2. Start → Timer 30:00, Punkte-Leiste oben, Antwort antippen (lila), Sicherheit, Markieren (oranger Punkt).
3. **Absturz:** Seite neu laden → gleiche Aufgabe, Antworten und Markierungen noch da, Restzeit stimmt.
4. **Zeitablauf:** Startzeit in der Datenbank um 46 min zurückgesetzt → App springt direkt in QFP mit ca. 14 min.
5. **Netz weg:** Flugmodus → Hinweis „Keine Verbindung“, Antworten weiter möglich → Netz an → Hinweis weg, alles gespeichert.
6. Gruppe abgeben → nächste Gruppe startet sofort. Nach der letzten → Ergebnis erscheint automatisch.
7. Ergebnis: Gesamt, ohne Raten, Bereich, Hochrechnung, Netzdiagramm, Zeit, Fächer, Fehlertypen, alle Aufgaben mit Lösung.
8. „Ergebnis kopieren“ → Text in der Zwischenablage. „Als Datei speichern“ → JSON.
9. Lernen → Fehler-Log → „Aufgabe nochmal lösen“ → Aufgabe mit Richtig/Falsch und Lösungsweg.
10. Alle 54 Aufgaben einzeln geöffnet: keine Fehler, nichts ragt seitlich heraus (Tabellen und Diagramme passen aufs iPhone).

## 24. Vereinsplan, Abgleich, Trainings von Hand – Update 8

**Automatisch:** Selbsttest → **64/64** (neu: Plan anlegen und aktivieren, Pflicht als Tagesplan, Verschieben nach Faustregeln,
Planwechsel mit Archiv, Plan-Import mit unklaren Stellen, Lauf-Abgleich Dauer/Pace, Bearbeiten ohne Überschreiben durch Sync,
Belastung aus deiner Version, Doppelte erkennen/bestätigen, Ausblenden, Coach-Vorschlag erst nach Bestätigung mit Rückgängig).
Der Test legt einen Plan in der Zukunft an und setzt danach alles zurück – dein echter Plan bleibt unberührt.

**Von Hand (Schritt-für-Schritt in `docs/UPDATE8.md`, Abschnitt 3):**
1. Training → Verein: Woche, Ampel, Countdown, Pflicht-Schild. Einheit antippen → Ablauf, Verschieben (rote/gelbe Hinweise), leichtere Variante.
2. Kalender: „Pflicht · …“ nicht löschbar, Verschieben geht über den Vereinsplan.
3. Nach einem Lauf: „Passendes Training gefunden“ → Prüfungen ansehen → Erledigt. „Nicht dieses Training“ testen.
4. Verlauf → Eintragen (Lauf, HSR mit 6 Zeiten). Fitbit-Training bearbeiten → „bearbeitet“ → Original wiederherstellen.
5. Mögliche Doppelte → „Zwei Trainings“ / „Dasselbe“. Ausblenden → „Ausgeblendete“ → Einblenden.
6. Coach: „Ich bin heute 20 Minuten gelaufen“ → Speichern → Rückgängig.
7. Plan importieren mit einem Foto → Vorschau → unklare Stelle klären → Speichern erst danach möglich.

Getestet in der Entwicklungsumgebung (Chromium, 390 × 844, dunkel; KI simuliert) – nicht auf einem echten iPhone.

## 25. Lernbereich TMSnat – Update 9
1. Profil → Selbsttest: 83/83 grün.
2. Lernen → Heute: Countdown, Level, „Dein erster Lerntag“ (vor dem 14.12.) bzw. „Heute“.
3. Lernen → Stoff: 4 geschätzte Enden prüfen und speichern → Plan wird angepasst.
4. Lernen → Stärken: Prognose, Top 10, Ampel antippen und ändern, unklare Zuordnungen bestätigen.
5. Eine Lese-Einheit öffnen → Start → „Erledigt“ (bis Seite) → Prompt kopieren → in Claude einfügen → JSON zurück → Vorschau → Importieren.
6. Lernen → Karten: alle 5 Modi einmal durchspielen; eine Karte als „schwierig“ markieren, eine bearbeiten.
7. „Fragen üben“ → Fragen beantworten → Auswerten → Zusammenfassung.
8. Eine Simulation öffnen → Timer → falsche Nummern antippen → Speichern → Statistik zeigt sie.
9. Profil → Prioritäten: Reihenfolge ziehen, speichern. Lernen → Heute: „Automatisch verschoben“ → „Zurück“.
10. Kalender: Termin „Arbeit / Schicht“ anlegen (fix ist an), wöchentlich wiederholen.
11. Kalender → Woche planen: Lern-Check-in ausfüllen → „Lernwoche planen“.
12. Profil → Passwort ändern (danach mit neuem Passwort anmelden).
13. Hell/Dunkel umschalten: Lernen, Karten, Statistik gut lesbar.

Getestet in der Entwicklungsumgebung (Chromium, 390 × 844) – nicht auf einem echten iPhone.

## 26. Regelwerk, Wissensbasis, Foto-Analyse, Lern-Tab – Update 10
1. Profil → Selbsttest: 127/127 grün.
2. Kalender: einen Termin über ein geplantes Training legen → das Training rückt aus, oben steht der Planer-Knopf mit Grund → einmal „Zurück“.
3. Kalender → Woche planen → Lern-Check-in: „Mo 90, Di 17-18:30, Sa frei“ → „Übernehmen“ → „Lernwoche planen“ → Lernen → Woche: jeder Tag hat genau diese Minuten.
4. Coach: „Lernzeit nächste Woche: Mo 60, Di frei“ → „Im Lern-Check-in prüfen“ → Werte stimmen → bestätigen.
5. Lernen: eine Lese-Einheit (Wichtigkeit, Merkpunkte, Zielzeit), eine Simulation (NACHBAU) und ein Strategie-Training (EIGENE ÜBUNG) öffnen.
6. Lernen → Wissen: alle Tabs; 2 Karten-Vorschläge übernehmen; „Exportieren“ lädt eine JSON-Datei.
7. Profil → KI-Coach → Datenschutz: „Lern-Fotos“ freigeben. Lernen → Foto-Analyse → Probemodus mit einer echten Buchseite → jeden Punkt bewerten.
8. Eine Simulationslösung mit Lösungsschlüssel auswerten → falsche Aufgaben stehen im Fehler-Speicher.
9. Absichtlich ein unscharfes Foto → wird mit Grund abgelehnt.

Getestet in der Entwicklungsumgebung (Chromium, 390 × 844) mit nachgebauter Gemini-Antwort – nicht auf einem echten iPhone und nicht mit echtem Gemini-Schlüssel.

## Wenn etwas nicht klappt
- Fehlertexte stehen in `private/logs/app.log` und `private/logs/php-error.log` (per FTP herunterladen).
- Schick mir die letzten Zeilen (ohne Passwörter/Tokens/Schlüssel).
