# Update 10 – Fehlerprüfung, Kalender-Regelwerk, Lern-Tab, Foto-Analyse, TMSnat-Wissensbasis

Stand: Mo, 14.12.2026. App-Version **27**. Selbsttest: **127 Prüfungen**.

Inhalt:
1. Hochladen (Schritt für Schritt)
2. Was ist neu (Changelog)
3. Bugbericht
4. Testanleitung (was du nach dem Hochladen ausprobieren solltest)
5. Die TMSnat-Wissensbasis im Überblick
6. Ehrliche Grenzen (was nicht getestet ist)

---

## 1. Hochladen (Schritt für Schritt)

1. **Vorher sichern:** Profil → „Sicherung & Selbsttest“ → „Jetzt sichern“. Die App sichert vor dem
   Datenbank-Update zusätzlich automatisch („vor-update-10“) und vor jedem Wissensbasis-Import.
2. **Dateien hochladen:** Den Inhalt des ZIP per FTP in den App-Ordner laden und bestehende Dateien
   überschreiben. Im ZIP sind **nur geänderte und neue Dateien**. `private/config.php`, Sicherungen,
   Logs und Uploads sind nicht dabei und bleiben, wie sie sind.
3. **Ordner prüfen:** `private/uploads/photo/` muss existieren und für PHP beschreibbar sein (Rechte 755 oder
   775). Die Datei `private/uploads/photo/.htaccess` muss mit hochgeladen sein. Sie sperrt den Ordner
   zusätzlich, obwohl `private/` sowieso nicht öffentlich ist.
4. **App öffnen und anmelden.** Datenbank-Update 10 läuft automatisch. Es wird **nichts gelöscht**:
   - Es legt 4 neue Tabellen an: `d3_schedule_log`, `d3_knowledge`, `d3_photo_jobs` und `d3_photo_feedback`.
   - Es ergänzt die Spalte `origin` (Herkunft) in `d3_tms_questions` und `d3_tms_cards`.
     Bisherige Fragen und Karten bekommen den Wert „chat“.
   - Es trägt die mitgelieferte Wissensbasis 1.0 ein.

   Falls das nicht automatisch klappt: `private/sql/update10.sql` in phpMyAdmin ausführen.
5. **Selbsttest starten:** Profil → „Selbsttest starten“. Alle 127 Prüfungen sollten grün sein.
   Die Testdaten werden danach vollständig zurückgesetzt.
6. **iPhone:** Die App einmal ganz schließen und neu öffnen. Sie lädt Version 27; dazu erscheint notfalls
   „Neue Version verfügbar“.
7. **Cronjob:** Der Cronjob bleibt unverändert. Er erledigt jetzt zusätzlich zwei Dinge:
   - jeden Morgen ab 4 Uhr die Neuordnung des Tages (Regelwerk);
   - wartende Foto-Analysen nachholen und alte Fotos löschen.

## 2. Was ist neu (Changelog)

### 10a – Fehlerprüfung
- 14 Fehler gefunden und behoben. Die Liste steht unten im Bugbericht, zusammen mit 5 weiteren aus 10b–10e.

### 10b – Kalender-Regelwerk (keine Überschneidungen)
- **8 Prioritäten** in deiner Reihenfolge: Termine › Arbeit › Pflicht-Vereinsplan › Krafttraining › Lernen ›
  Yoga › Zusatz › Habits. Die Reihenfolge änderst du unter Profil → Prioritäten.
- Das **Regelwerk** prüft jede Änderung. Was weichen muss, wird in dieser Reihenfolge behandelt:
  1. erst am selben Tag verschieben,
  2. dann kürzen,
  3. dann auf einen anderen Tag legen.

  Feste Termine werden nie angefasst. Zwei Blöcke liegen nie übereinander.
- **Planer-Ansicht** im Kalender (Knopf oben): Dort siehst du, was der Planer geändert hat und warum.
  Du kannst jede Änderung annehmen oder zurücknehmen.
- **Rückstände** im Lernplan werden nie still verschoben. Du bekommst einen Vorschlag und entscheidest selbst.
- **Morgendliche Neuplanung** per Cronjob ab 4 Uhr.

### 10c – TMSnat-Wissensbasis (Lernen → Wissen)
- 47 Themen mit Wichtigkeit 1–5 und Begründung.
- 74 Formeln, Konstanten, Begriffe und Regeln. Jeder Eintrag ist bewertet: „unbedingt“, „lohnt sich“ oder „optional“.
- 13 Strategien, 9 Kurzübungen, 19 Quellen und 7 Widersprüche.
- Jeder Buchabschnitt hat eine Wichtigkeit. Der Lernplan liest wichtige Abschnitte früher.
- Karten-Vorschläge übernimmst du mit einem Tipp; Doppelte werden erkannt.
- **Update-Funktion:** Eine neue Version importierst du als JSON. Du siehst vorher eine Vorschau mit Unterschieden
  und Fehlern. Alte Versionen bleiben und lassen sich zurückholen.
- Ist die Wissensbasis älter als 4 Monate, erscheint eine Warnung.
- Der Coach bekommt eine Kurzfassung der Wissensbasis.

### 10d – Foto-Analyse (Lernen → Foto-Analyse oder aus einer Einheit)
- **Nat-Seite fotografieren:** Daraus werden Lernfragen. Formeln und Reaktionsgleichungen werden geprüft,
  dann wird daraus eine Lernfrage („Lernfrage (KI)“) und, wenn es passt, eine Karte.
- **Lösungen einer Simulation fotografieren:** Du trägst den Lösungsschlüssel ein (z. B. „1A 2C 3D“).
  Der Schlüssel zählt immer mehr als die KI. Falsche Aufgaben landen im Fehler-Speicher.
- **Qualitätsprüfung**, bevor etwas an die KI geht:
  - auf dem Handy: hell, Kontrast, scharf, gerade;
  - auf dem Server noch einmal.

  Schlechte Fotos werden mit Grund abgelehnt. Du kannst drehen, den Kontrast verbessern,
  mehrere Fotos aufnehmen und einen Ausschnitt wählen.
- **Prüfung in 2 Stufen plus feste Regeln:**
  1. Gemini liest das Foto.
  2. Ein zweites, leichteres Modell prüft das Ergebnis.
  3. Feste Regeln prüfen ohne KI: Sie rechnen nach, vergleichen Einheiten und prüfen,
     ob Reaktionsgleichungen ausgeglichen sind.

  Jeder Punkt bekommt eine Sicherheit in %. Unsichere Punkte sind farbig markiert.
- Du siehst **Foto und Ergebnis nebeneinander**. Jede Formel musst du bestätigen, bevor gespeichert wird.
  Mit „Melden“ sperrst du einen Punkt. Der **Genauigkeitsbericht** zählt deine Rückmeldungen.
- **Probemodus** (speichert nichts) und **Testsammlung** mit 9 erzeugten Testbildern.
- **Nur Gemini kostenlos.** Ist das Tageslimit erreicht, wartet die Analyse bis zum nächsten Tag.
  Der Cronjob holt sie dann nach und du bekommst eine Benachrichtigung.
- **Fotos werden gelöscht:** sofort nach dem Speichern oder Verwerfen, sonst spätestens nach 24 Stunden.
  Sie liegen nie im öffentlichen Ordner. Vor der ersten Analyse fragt die App nach deiner Einwilligung
  (Profil → KI-Coach → Datenschutz).

### 10e – Lern-Tab
- **Genau deine Sonntagszeiten:** Trägst du am Sonntag z. B. Mo 90 min ein, plant die App am Montag genau
  90 min Lernen. Früher zog sie 12 % Puffer ab und erlaubte 10 min Überziehen.
  - Lücken füllt sie mit Kurzübungen aus der Wissensbasis, schwächster Untertest zuerst.
  - Passt die Zeit wegen Terminen nicht, meldet sie „Nur N von M Minuten …“.
  - Die Pausen zwischen den Blöcken (10 min) kommen dazu und zählen nicht als Lernzeit.
- **Einfach schreiben:** Im Lern-Check-in (Kalender → Woche planen) kannst du z. B. schreiben:
  „Mo 90, Di 17-18:30, Mi 1,5 h, Sa frei, So 2 h“. Mit „Übernehmen“ füllt die App die Felder aus.
  Kurzformen wie „werktags“, „Wochenende“ und „Mo–Fr“ versteht sie auch.
- **Uhrzeiten nur für diese Woche:** Pro Tag ein eigenes Lernfenster, z. B. Di 17:00–18:30. In der Woche
  danach gilt wieder dein normales Fenster.
- **Coach-Chat:** Schreibst du dem Coach z. B. „Lernzeit nächste Woche: Mo 90, Di frei“, erkennt er das
  **ohne KI-Anfrage**. Er trägt nichts selbst ein. Du bekommst den Knopf „Im Lern-Check-in prüfen“:
  Das Formular wird vorausgefüllt und du bestätigst dort.
- **Konkrete Lernblöcke:**
  - **Lesen:** Wichtigkeit (1–5) mit Begründung, die wichtigsten Merkpunkte aus der Wissensbasis,
    Zielzeit pro Seite und eine Aufgabe nach dem Lesen.
  - **Simulation:** Kennzeichnung **NACHBAU** (Übungsbuch des Verlags, keine Original-TMS-Aufgaben)
    mit Buch und Seiten, dazu ein Strategie-Hinweis.
  - **Strategie lernen:** Strategie aus der Wissensbasis mit Schritten, Quelle, Belegstärke und einer Mini-Übung.
  - **Strategie-Training (neu):** Kurzübung mit Schritten und Material. Material sind nur schon bearbeitete
    Simulationen, nie die für die Generalproben reservierten. Kennzeichnung **EIGENE ÜBUNG**.
- Die Kurzübungen stehen auch unter Lernen → Wissen → Strategien.

## 3. Bugbericht

| Nr | Bereich | Fehler | Ursache | Behebung | Status |
|---|---|---|---|---|---|
| 1 | Cronjobs | Zwei gleichzeitige Cron-Aufrufe (z. B. ALL-INKL + cron-job.org) arbeiteten doppelt | keine Sperre | Datenbank-Sperre `GET_LOCK('d3_cron')`, zweiter Aufruf bricht sofort ab | behoben, getestet |
| 2 | Cronjobs | Ein Fehler in der Tagesentscheidung oder bei Gewohnheiten brach den ganzen Cron ab | kein try/catch | Fehler werden protokolliert, die übrigen Aufgaben laufen weiter | behoben |
| 3 | Zeitumstellung | Vereinsplan: „noch X Tage“ war in der Woche der Zeitumstellung um 1 Tag falsch | Tage über Sekunden/86400 gerechnet | Kalendertage mit DateTime::diff | behoben |
| 4 | Zeitumstellung | Training von Hand: Dubletten-Prüfung fand am 25. Oktober (25-h-Tag) nichts | Tagesende über +86400 s | Tagesende mit „+1 day“ | behoben |
| 5 | Yoga/Einstufungstest | Zurück-Geste während des Vollbild-Players führte danach auf eine falsche Seite | Adresswechsel ignoriert, aber nicht zurückgesetzt | Adresse wird während Vollbild zurückgesetzt | behoben |
| 6 | Trainingsentscheidung | Lernlast des Tages fehlte in der Trainingsentscheidung | las noch die archivierte Tabelle `d3_study_blocks` | liest den neuen Lernplan `d3_tms_sessions` | behoben |
| 7 | Lyfta-Import | Nachträglich geänderte Startzeit in Lyfta löschte deine Änderungen (RPE, Notiz) | Eintrag gelöscht und neu angelegt | Eintrag wird verschoben statt gelöscht | behoben |
| 8 | Gewohnheiten | PHP-Warnung beim Speichern einer Gewohnheit ohne Auto-Quelle | leerer Schlüssel | sauber abgefragt | behoben |
| 9 | Verbindung | Bei schlechter Verbindung nur „Load failed“ | roher Netzwerkfehler | verständliche deutsche Meldung | behoben |
| 10 | Rückkehr nach Pause | Speichern scheiterte mit „Ungültiges Sicherheits-Token“ | veraltetes CSRF-Token | Token wird erneuert und die Aktion einmal wiederholt | behoben |
| 11 | iPhone-PWA | Nach einem Update lief manchmal die alte Version | kein Versionsabgleich | Versionsabgleich mit dem Server, Hinweis „Neue Version verfügbar“ | behoben |
| 12 | Kalender/Training | Training mit fester Uhrzeit konnte Termine oder Fußball überschneiden | keine Prüfung bei fester Uhrzeit | Regelwerk prüft vor dem Speichern und lehnt mit Grund ab | behoben, getestet |
| 13 | Vereinsplan | Ohne freies Fenster bekam eine Pflicht-Einheit 17:00 als Platzhalter, auch über anderen Blöcken | Platzhalter ohne Prüfung | Regelwerk verschiebt oder meldet Konflikt | behoben |
| 14 | Lernplan | Bei Platzmangel wurden Lerneinheiten still auf andere Tage geschoben | automatische Restverteilung | Rückstand mit Vorschlag, du entscheidest | behoben |
| 15 | Lernplan | Eingetragene Sonntagszeiten wurden nicht genau eingehalten (minus 12 % Puffer, bis zu 10 min mehr erlaubt) | Puffer und Toleranz im Planer | genau die eingetragenen Minuten, Lücken mit Kurzübungen, Meldung bei Platzmangel | behoben, getestet |
| 16 | Lernplan | Zwischen „Fakten lernen: Einprägen“ und „Wiedergabe“ kamen 20 min Karteikarten dazu, die nicht mitgezählt wurden | Zwischenblock außerhalb der Tagesrechnung | Kurzübung als Zwischenblock, Tagessumme wird genau gehalten | behoben, getestet |
| 17 | Wissensbasis | Link „Exportieren“ führte ins Leere | falscher Parameter (`action` statt `a`) | korrigiert | behoben |
| 18 | Design | Einige neue Ansichten nutzten Farbvariablen, die es nicht gibt (`--success`, `--danger`) | Tippfehler | auf `--good`/`--critical` umgestellt | behoben |
| 19 | Foto-Regeln | Nachrechnen lieferte bei Wurzel-Ausdrücken Unsinn, MnO4- wurde als Ladung 4- gelesen | Ersetzungsliste verrutscht; Ladungsregel zu einfach | Liste korrigiert, Regel für Ein-Element- und mehratomige Ionen | behoben, getestet |

## 4. Testanleitung

Siehe auch `docs/TESTEN.md`, Abschnitt 26. Kurzfassung:

1. Profil → Selbsttest: 127/127 grün.
2. **Kalender:** Einen Termin über ein geplantes Training legen. Das Training rückt aus, und oben erscheint
   der Planer-Knopf mit dem Grund. Probier dort einmal „Zurück“.
3. **Profil → Prioritäten:** Die Reihenfolge stimmt (Termine › Arbeit › Verein › Kraft › Lernen › Yoga › Zusatz › Habits).
4. **Kalender → Woche planen:** Im Lern-Check-in „Mo 90, Di 17-18:30, Sa frei“ schreiben, „Übernehmen“,
   prüfen, „Lernwoche planen“. Danach unter Lernen → Woche nachsehen: Jeder Tag hat genau diese Minuten,
   Di liegt zwischen 17:00 und 18:30.
5. **Coach:** „Lernzeit nächste Woche: Mo 60, Di frei“ schreiben → „Im Lern-Check-in prüfen“ → Werte stimmen →
   bestätigen.
6. **Lernen → eine Lese-Einheit öffnen:** Wichtigkeit, Merkpunkte, Zielzeit. **Eine Simulation öffnen:** Hinweis NACHBAU.
   **Ein „Strategie-Training“ öffnen:** Schritte und EIGENE ÜBUNG.
7. **Lernen → Wissen:** alle Tabs durchsehen. Unter „Strategien“ stehen unten die Kurzübungen.
   Unter „Themen“ 2–3 Karten-Vorschläge übernehmen.
8. **Foto-Analyse:**
   - Profil → KI-Coach → Datenschutz → „Lern-Fotos (Buchseiten, Lösungen)“ freigeben.
   - Dann Lernen → Foto-Analyse → **Probemodus** mit einer echten Buchseite.
   - Danach eine Simulationslösung mit Lösungsschlüssel.
   - Jeden Punkt mit „stimmt“ oder „falsch“ bewerten. Der Genauigkeitsbericht zeigt deine Rückmeldungen.
9. Zum Schluss: Hell/Dunkel umschalten und die neuen Seiten ansehen.

## 5. Die TMSnat-Wissensbasis im Überblick

**Was drin ist:**
- Aufbau des TMSnat: 7 Untertests, 156 Aufgaben (erster Termin 8./9. Mai 2027).
- Anteile der Fächer im Untertest Naturwissenschaften (geschätzt): Bio 34 %, Chemie 28 %, Physik 23 %, Mathe 15 %.
- 47 Themen. Jedes Thema hat:
  - eine Wichtigkeit (5 = sehr wichtig);
  - eine Begründung;
  - eine Angabe, wie sicher die Einschätzung ist;
  - die Zuordnung zu deinen Buchabschnitten.
- Verteilung der Wichtigkeit:
  - **5 (10 Themen):** z. B. Zellbiologie, Zellzyklus/Mitose/Meiose, Molekulargenetik, Klassische Genetik,
    Stöchiometrie, Säuren/Basen/Puffer, Größen und Einheiten, Mechanik;
  - **4 (14 Themen):** z. B. Stoffwechsel/Enzyme, Nerven/Hormone, Atombau, Gleichgewicht, Bindung, Redox, Organik;
  - **3 (10), 2 (8), 1 (5):** z. B. Vektoren, Mengen, Vitamine, Metallbindung (wenig lohnend).
- 74 Formeln, Konstanten, Begriffe und Regeln mit Bewertung („unbedingt“, „lohnt sich“, „optional“).
- 13 Strategien für alle 7 Untertests plus allgemeine Lernmethoden. Bei jeder steht, wie gut sie belegt ist
  (Studie, offiziell oder nur Erfahrung von Anbietern).
- 9 Kurzübungen für das Auffüllen der Lernzeit.

**Quellen (19), nach Verlässlichkeit:**
- **Offiziell:**
  - TMS-Informationen (ITB Consulting / Uni Heidelberg);
  - Themenkatalog HAM-Nat der Auswahltestzentrale UKE (Juli 2024).
- **Studien zu Lerntechniken:**
  - Dunlosky u. a. 2013;
  - Yang u. a. 2021 (Testen);
  - Übersicht zu verteiltem Lernen 2017.
- **Nachschlagewerk:** Wikipedia (HAM-Nat).
- **Vorbereitungsanbieter und Infoportale** (Erfahrungswerte, keine offiziellen Angaben): Medgurus,
  TMS Buddies, Elsevier, Medirechner, tmsnatvorbereitung.de, med2university, studimed, praktischArzt,
  PreMed, howtomed, Medcoaches, hamnatvorbereitung.de, dein-medizinstudium.at.

**Lücken (offen ehrlich):**
- Kein offizieller TMSnat-Themenkatalog gefunden. Die Themen sind aus dem HAM-Nat-Katalog 2024 abgeleitet.
- Die Gewichtung der Fächer stammt nur aus Schätzungen von Anbietern.
- Ob ein Taschenrechner erlaubt ist, ist nicht offiziell bestätigt. Die App plant ohne.
- Welche Konstanten gegeben werden, ist offen. Im HAM-Nat musste man sie auswendig können.
- Beispielaufgaben der Anbieter sind Nachbauten, keine Originalaufgaben.

**Widersprüche zwischen Quellen (7)** und wie die App damit umgeht:
- **7 oder 8 Untertests / 156 oder 158 Punkte:** Die App rechnet mit 7 und 156.
- **Taschenrechner:** Die App plant ohne.
- **Gewichtung in Nat:** Mittelwert, als Schätzung markiert.
- **ATP-Ausbeute 30–32 oder 36–38:** Die Karte nennt beide Werte.
- **Skizzen in MedNat:** Beide Varianten sind beschrieben.
- **Konstanten:** als Karte mit „lohnt sich“ markiert.

**Wie sie entstanden ist:**
- Die Websuche lief am 14.12.2026.
- Die Seiten selbst konnte ich in dieser Umgebung nicht öffnen. Grundlage sind die Zusammenfassungen der
  Suchergebnisse, alles in eigenen Worten.
- Prüf deshalb wichtige Punkte selbst nach, sobald es offizielle Infos zum TMSnat 2027 gibt
  (vor allem Taschenrechner und Konstanten).
- Über Lernen → Wissen → Update kannst du eine verbesserte Version einspielen.

## 6. Ehrliche Grenzen

- **Foto-Analyse:** Sie ist nur gegen eine nachgebaute Gemini-Antwort getestet, nicht mit deinem echten
  Gemini-Schlüssel und nicht mit echten iPhone-Fotos. Die Qualitäts-Schwellen sind an erzeugten Testbildern
  eingestellt.
  - Am Anfang deshalb den **Probemodus** nutzen und jede Rückmeldung geben. Der Genauigkeitsbericht zeigt dann,
    wie verlässlich die Sicherheitswerte sind.
- **Gemini-Limits (kostenlos):** ca. 20 Anfragen/Tag für Flash und ca. 500/Tag für Flash-Lite. Google ändert das
  ohne Ankündigung. Eine Foto-Analyse braucht 2 Anfragen.
- **Lernzeit-Text:** Der Text wird mit festen Regeln gelesen, nicht mit KI. Ungewöhnliche Formulierungen
  werden als „nicht verstanden“ angezeigt; dann die Felder von Hand ausfüllen.
- **Weitere Grenzen:**
  - Die letzten zwei Tage vor dem Test bleiben absichtlich locker (20 min Wiederholen), egal was eingetragen ist.
  - Google Health, Fitbit, Lyfta und Strava sind nicht mit echten Schlüsseln getestet.
  - Alles wurde in der Entwicklungsumgebung (Chromium, iPhone-Format) getestet, nicht auf einem echten iPhone.
