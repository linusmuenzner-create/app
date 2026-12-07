# Update 8 – Pflicht-Vereinsplan, Lyfta-Routinen, Trainings von Hand

Stand: 07.12.2026. Der Einstufungstest am **Mittwoch, 09.12.2026** (Update 7) ist davon nicht betroffen und hat Vorrang.

Inhalt:
1. Was ist neu (Changelog)
2. Anleitung: Sicherung, Hochladen, Datenbank, Testen
3. So testest du jeden Teil (Schritt für Schritt)
4. Faustregeln: Warum der Coach so plant
5. Wenn etwas schiefgeht
6. Bekannte Grenzen

---

## 1. Was ist neu (Changelog)

**Vereinsplan „Wintervorbereitung 2026/2027“ (ASC Neuenheim, 07.12.–28.12. inkl.)**
- Neuer Bereich **Training → Verein**. Pflicht-Einheiten:
  - Di: 30 min Lauf in 4:20–4:50 min/km (mit Einlaufen, Lauf-ABC, Steigerungen, Auslaufen)
  - Do: Sprints + High Speed Running 6 × 60 m (Ziel 9,5 s), Ein- und Auslaufen
  - Fr: 45 min Lauf in 5:00–5:15 min/km
  - So: Ruhetag
- Statt Kraft A/B/C vom Verein machst du deine drei **Lyfta-Routinen**: Mo Arme/Schultern, Mi Brust/Rücken, Sa Beine.
  Keine Plyometrie, kein Rumpf-Workout (wie besprochen). Bis 28.12. Winterpause: kein Mannschaftstraining, keine Spiele.
- Pflicht ist überall mit einem ruhigen Schild-Symbol und „Pflicht“ markiert: Startseite, Training, Kalender („Pflicht · …“).
- **Erfüllung:** pro Woche erledigt / offen / verschoben / verpasst, Ampel (auf Kurs / offen / verpasst), Fortschrittsbalken und Countdown bis 28.12.
- **Archiv:** Jeder Plan bleibt mit deiner Erfüllung gespeichert, auch wenn ein neuer kommt.

**Coach plant um die Pflicht herum**
- Pflicht-Einheiten stehen fest. Der Coach entscheidet täglich nur über Extras (Yoga/Mobility, lockere zweite Einheit) –
  und nur bei guten Werten und genug freier Zeit. Jede Entscheidung wird begründet.
- Er darf eine Pflicht-Einheit **innerhalb derselben Woche** verschieben, wenn z. B. kein Zeitfenster frei ist – du bekommst eine Mitteilung.
- Gesundheit: Sieht er Warnzeichen (niedrige Bereitschaft, erhöhter Ruhepuls, wenig Schlaf, zu hohe Belastung oder du schreibst, dass du krank bist),
  sagt er klar was auffällt, bietet eine **leichtere Variante** oder eine Alternative an und empfiehlt, mit dem Trainer zu sprechen. Du entscheidest.
- Im Coach-Chat kann eine Pflicht-Einheit nicht gelöscht oder umgebaut werden (nur Übungen tauschen bei deinen Kraft-Routinen).

**Lyfta-Routinen**
- Lyfta bietet über die Schnittstelle **keine Routinen** an. Die drei Routinen sind deshalb in der App hinterlegt (so wie in deiner Lyfta-App)
  und werden mit deinen bisherigen Lyfta-Trainings verglichen (Karte „Deine Kraft-Routinen“: letzte Gewichte, Unterschiede).
- Wadenheben: Wiederholungen werden aus deinen Lyfta-Trainings übernommen.
- Die Krafttrainings trackst du weiter in Lyfta – sie werden wie bisher abgerufen.

**Abgleich mit deinen Trainings**
- Läufe aus Google Health (Fitbit) und Apple Health (Strava) werden automatisch mit den Pflicht-Läufen verglichen:
  Dauer des Hauptteils und Pace (erster und letzter Kilometer zählen nicht, weil das Ein-/Auslaufen ist).
- Das Ergebnis ist **nur ein Vorschlag** („Passendes Training gefunden“ mit Häkchen oder Warnung). Erledigt ist die Einheit erst, wenn du bestätigst.
- „Nicht dieses Training“ löst den Vorschlag – er kommt nicht wieder. „Training zuordnen“ wählt selbst ein Training der Woche.
- 60 m und Sprints: GPS ist zu ungenau. Du trägst die gestoppten Zeiten ein (6 Felder) und wie viele Sprints du geschafft hast.

**Trainings von Hand eintragen und bearbeiten**
- **Training → Verlauf → Eintragen:** Art (Krafttraining, Lauf, Sprints, High Speed Running, Fußball Training, Fußballspiel, Yoga/Mobility, Rumpf, Sonstiges),
  Beginn, Dauer, Distanz, Pace, Ø Puls, Anstrengung (1–10), Ort, Notiz, Intervalle (z. B. 6 × 60 m mit Zeiten) und Verknüpfung mit einer Pflicht-Einheit.
- **Jedes Training bearbeiten** (Training antippen → „Deine Daten“ → Bearbeiten): Das Original der Quelle bleibt unverändert gespeichert,
  deine Version liegt darüber und ist mit **„bearbeitet“** markiert. „Original wiederherstellen“ macht es rückgängig.
  Eine neue Synchronisation überschreibt deine Änderung **nicht**.
- **Ausblenden** (importierte Trainings) bzw. **Löschen** (von Hand eingetragene). Ausgeblendete findest du unter „Ausgeblendete“ im Verlauf.
- **Mögliche Doppelte** (z. B. derselbe Lauf aus Fitbit und Strava, oder ein Training, das du zusätzlich von Hand eingetragen hast):
  Sie zählen automatisch nur einmal. Oben im Verlauf entscheidest du: „Dasselbe – X gilt“ oder „Zwei Trainings“. Trennen geht jederzeit wieder.
- Von Hand eingetragene und bearbeitete Trainings zählen für Erfüllung, Belastung, Statistik und Coach.
  Der Coach weiß, dass sie nicht von der Uhr kommen, und rechnet vorsichtiger.

**Coach-Chat: „Ich bin heute 45 Minuten gelaufen“**
- Der Coach schlägt den Eintrag vor und zeigt **bisher / neu**. Gespeichert wird erst mit **„Speichern“**. Danach gibt es **„Rückgängig“**.
- Gibt es zur selben Zeit schon ein Training, warnt er vor einer Doppelung. Jede Änderung wird protokolliert (`private/logs/app.log`).

**Neuer Plan ab 29.12. importieren**
- **Training → Verein → Plan importieren:** Fotos der Seiten oder die PDF wählen, Einverständnis anhaken, „Plan auslesen“.
- Gemini bekommt **nur die Plan-Seiten** und deinen Hinweis – keine Gesundheitsdaten, kein Name.
- Du siehst eine **Vorschau**: Wochenraster, Ablauf jeder Einheit, Hinweise des Trainers. Unleserliche oder geschwärzte Stellen sind gelb markiert.
- Unter **„Korrigieren“** änderst du Name, Zeitraum, Ruhetage, Einheiten (Titel, Dauer, Tage, Pflicht, Ablauf) und klärst die offenen Fragen.
  Speichern geht erst, wenn alle unklaren Stellen geklärt sind.
- Du wählst das Startdatum und ob der Plan den alten **ersetzt** (offene Einheiten des alten Plans ab dem Tag entfallen, Erledigtes bleibt im Archiv)
  oder **ergänzt**.

**Technik**
- Datenbank: Migration 6 (automatisch mit Sicherung vorher). Neue Tabellen `d3_club_plans`, `d3_duty_units`, `d3_workout_pairs`,
  neue Spalten in `d3_workout_overrides`. Es wird nichts gelöscht. SQL zum Nachlesen: `private/sql/update8.sql`.
- Neue Dateien: `private/src/ClubPlan.php`, `private/src/Workouts.php`, `private/data/vereinsplan_winter2026.php`, `private/data/lyfta_routinen.php`,
  `public/assets/js/verein.js`, `public/assets/js/workouts.js`.
- Cronjob: keine Änderung nötig. Der bestehende `private/cron/run.php` prüft jetzt stündlich auch den Vereinsplan (verpasst, verschieben, Abgleich).
- Selbsttest: 64 Prüfungen (13 neue für Update 8).
- `public/.user.ini`: Upload-Grenze auf 16 MB / 20 MB (für mehrere Plan-Fotos).

---

## 2. Anleitung

### Schritt 1 – Sicherung (vor dem Hochladen)
1. App öffnen → **Profil** → Karte **„Sicherung & Selbsttest“** → **„Jetzt sichern“** → die neue Zeile **„Laden“** antippen und die Datei aufbewahren.
   (Vor der Migration legt die App zusätzlich automatisch eine Sicherung an: `vor-update-6`.)
2. Zusätzlich: ALL-INKL **KAS** → **Datenbanken** → **phpMyAdmin** → links die Datenbank anklicken → **Exportieren** → **OK**. Datei auf dem Computer speichern.

### Schritt 2 – Dateien hochladen (FTP)
1. ZIP entpacken.
2. Per FTP (z. B. FileZilla) die Ordner **`public`**, **`private/src`**, **`private/data`**, **`private/sql`**, **`private/cron`**, **`private/tests`** und **`docs`**
   auf den Server kopieren und **überschreiben**.
3. **Nicht überschreiben / nicht löschen:** `private/config.php` (deine Schlüssel – ist in der ZIP gar nicht enthalten),
   `private/backups`, `private/logs`, `private/sessions`, `private/uploads`, `private/cache`.

### Schritt 3 – Datenbank aktualisieren
1. App auf dem iPhone öffnen und einmal **neu laden** (nach unten ziehen). Die Migration 6 läuft automatisch, vorher wird gesichert.
2. Prüfen: **Profil** → **„Sicherung & Selbsttest“** → **„Selbsttest starten“** → „64/64 bestanden“. Oben steht „Schema 6“.
3. Nur falls die App einen Datenbankfehler meldet: `private/sql/update8.sql` in phpMyAdmin ausführen (Reiter SQL, Inhalt einfügen, OK).

### Schritt 4 – App-Update auf dem iPhone
- Die App lädt die neuen Dateien beim nächsten Öffnen (Version 23). Falls du noch das alte Aussehen siehst: App schließen (wegwischen) und neu öffnen.

### Schritt 5 – Vereinsplan aktivieren
- **Training → Verein**. Ist der Plan noch nicht aktiv: „Wintervorbereitung 2026/2027 ansehen“ → prüfen → „Speichern und aktivieren“ (gilt ab heute, ersetzt).
  Die Einheiten erscheinen danach im Kalender.

---

## 3. So testest du jeden Teil

**a) Einstufungstest (Vorrang)** – unverändert. Checkliste in `docs/UPDATE7.md` gilt weiter.

**b) Vereinsplan**
1. Training → Verein: Countdown „noch … Tage“, Woche ab 7.12. mit Mo–So, Pflicht-Einheiten mit Schild.
2. Startseite: Am Dienstag steht „Pflicht · Vereinsplan“ beim Lauf.
3. Kalender: Di/Do/Fr „Pflicht · …“. Antippen → Verschieben geht nur über den Vereinsplan; Löschen ist gesperrt („bewusst auslassen“).

**c) Lyfta + Coach**
1. Training → Verein → „Deine Kraft-Routinen“: drei Routinen mit Übungen; wo Lyfta-Daten da sind, letzte Gewichte.
2. Training → Heute am Montag: Arme/Schultern-Routine. Samstag: Beine.
3. Eine Einheit antippen → „Verschieben“: Tage mit roter Begründung sind gesperrt (z. B. Beine direkt vor den schnellen Läufen), gelb sind Hinweise.

**d) Erfüllung + Abgleich**
1. Am Dienstag nach dem Lauf (Strava → Apple Health → Kurzbefehl bzw. Fitbit-Abruf): Training → Verein → Dienstag zeigt „Passendes Training gefunden“.
2. Antippen: Prüfungen (Dauer Hauptteil, Pace). Stimmt es → „Erledigt“. Die Ampel und „x/9 Pflicht“ zählen hoch.
3. Donnerstag: Zeiten der 6 × 60 m eintragen, „Sprints geschafft“, „Erledigt“.

**e) Von Hand eintragen und bearbeiten**
1. Training → Verlauf → „Eintragen“ → Art „Lauf“, Dauer 30, Distanz 6 → Eintragen. Das Training erscheint mit „von Hand“.
2. Ein Fitbit-Training öffnen → Bearbeiten → Dauer ändern → Speichern. Oben steht „bearbeitet“, unter „Deine Daten“ alt → neu.
3. „Original wiederherstellen“ → wieder die Werte von Fitbit.
4. Coach: „Ich bin heute 20 Minuten locker gelaufen“ → Karte „Training eintragen?“ → Speichern → „Rückgängig“ testen.
5. Ein Training zur gleichen Zeit wie ein vorhandenes eintragen → oben im Verlauf „Mögliche Doppelte“ → entscheiden.

**f) Plan-Import** (wenn der neue Plan da ist)
1. Training → Verein → Plan importieren → Fotos wählen → Einverständnis → „Plan auslesen“ (bis 1 Minute).
2. Vorschau prüfen. Unklare Stellen gelb → unter „Korrigieren“ klären → „Änderungen in die Vorschau übernehmen“.
3. „Gilt ab“ 29.12., „Ersetzt alten Plan“ → Speichern. Der alte Plan steht im Archiv mit deiner Erfüllung.

---

## 4. Faustregeln: Warum der Coach so plant
- **Schnelle Läufe frisch laufen:** Zwischen Beintraining und schnellen Läufen (Sprints, 6 × 60 m) möglichst 48 Stunden.
  Deshalb Beine am **Samstag** – danach Sonntag Ruhe, Dienstag erst der nächste Lauf, Donnerstag die schnellen Läufe.
- **Nie Beine am Tag vor oder am Tag der schnellen Läufe** (gesperrt). Am Tag danach geht es, ist aber nicht ideal (Hinweis).
- **Höchstens ein Lauf pro Tag, höchstens zwei Einheiten pro Tag.**
- **Ruhetag Sonntag** bleibt frei – höchstens lockeres Mobility.
- **Extras nur bei guten Werten:** Bereitschaft ab ca. 70, Ruhepuls normal, genug Schlaf, Belastung im grünen Bereich, genug freie Zeit.
- **Nichts Hartes in den 48 Stunden vor schnellen Läufen.**

---

## 5. Wenn etwas schiefgeht
- **Selbsttest rot:** Screenshot vom Selbsttest (Profil → Sicherung & Selbsttest) machen. Die App läuft trotzdem weiter.
- **Vereinsplan fehlt / Tabellenfehler:** einmal neu laden. Hilft das nicht: `private/sql/update8.sql` in phpMyAdmin ausführen.
- **Falsches Training zugeordnet:** Einheit antippen → „Nicht dieses Training“ oder „Doch nicht erledigt“.
- **Versehentlich ausgeblendet:** Verlauf → „Ausgeblendete“ → Einblenden.
- **Ganz zurück:** Sicherung aus `private/backups` (oder deinen phpMyAdmin-Export) in phpMyAdmin importieren und die Dateien von Update 7 wieder hochladen.

---

## 6. Bekannte Grenzen
- Die Pace-Prüfung braucht km-Abschnitte (Splits). Kommen nur Gesamtwerte (manche Strava-Läufe über Apple Health), ist die Prüfung grob
  (Ein-/Auslaufen ziehen den Schnitt nach unten) – dann selbst beurteilen.
- Der Abgleich läuft beim Öffnen von „Verein“ und stündlich per Cronjob. Läufe von heute erscheinen erst nach dem Abruf aus Fitbit/Apple Health.
- Lyfta-Routinen: Änderst du eine Routine in Lyfta, muss sie in `private/data/lyfta_routinen.php` angepasst werden (oder sag dem Coach Bescheid).
- Plan-Import: Handschrift und sehr schräge Fotos werden schlechter erkannt – immer die Vorschau prüfen.
- Getestet in Chromium im iPhone-Format (390 × 844, hell und dunkel), nicht auf einem echten iPhone.
