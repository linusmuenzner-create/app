# dirks3n – Update 12+13: Anleitung

Stand: 25.12.2026. Diese Anleitung erklärt Schritt für Schritt, was du tun musst.
Abnahmeliste zum Abhaken: `docs/ABNAHME-UPDATE13.md`. Grenzen und offene Fragen: `docs/GRENZEN-UPDATE13.md`.
Testbericht: `docs/TESTBERICHT-UPDATE13.md`. Entscheidungen: `ENTSCHEIDUNGEN.md`.

---

## 1. Update einspielen (FTP, Datenbank, Cron)

### 1.1 Sicherung (unbedingt zuerst)
1. In der App: **Einstellungen → Sicherung & Selbsttest → „Sicherung jetzt“**.
2. Zusätzlich im KAS: **Datenbanken → phpMyAdmin** → deine Datenbank anklicken → **Exportieren → OK**.
   Die `.sql`-Datei auf deinem Rechner aufheben.

### 1.2 Dateien hochladen (FileZilla)
1. ZIP entpacken.
2. Diese Ordner und Dateien in deinen `dirks3n`-Ordner auf dem Server hochladen, vorhandene überschreiben:
   - `private/` und `public/`
   - `docs/`
   - `CHANGELOG.md`, `PROGRESS.md`, `ENTSCHEIDUNGEN.md`
3. **Nicht** hochladen: den Ordner `screenshots/`. Der ist nur zum Anschauen.
4. `config.php` ist nicht in der ZIP. Deine Zugangsdaten bleiben also, wie sie sind.

### 1.3 Datenbank (läuft von allein)
1. Die App öffnen. Am iPhone die App vorher einmal ganz schließen (nach oben wischen) und neu öffnen.
2. Die App sieht „Schema 15“ und macht automatisch:
   - eine Sicherung mit dem Namen **„vor-update13“** (in `private/backups`);
   - **Migration 16**: neue Tabellen für Garmin-Rohdaten, Lern-Importe, Zusatzfragen und Tageskennzahlen;
     zusätzliche Spalten in den Karten- und Fragen-Tabellen.
3. Gelöscht oder geändert wird dabei nichts an deinen Daten. Bewusst angepasst werden nur:
   - die Lernphasen-Enddaten, falls sie noch auf den alten Standardwerten stehen (13.2. → 13.3., Untertests ab 18.1.);
   - leere Profilfelder (Geburtsjahr, Größe, Gewicht, Geschlecht), weil Bereitschaft und Fitness-Alter sie brauchen;
   - die Feiertage in Baden-Württemberg als freie Tage (abschaltbar).
4. Kontrolle: **Einstellungen → Sicherung & Selbsttest** zeigt „Schema 16“.
5. Dort **„Selbsttest starten“**. Erwartet: **215 von 215**.
   Neu: Der Selbsttest rechnet immer mit dem festen Datum 17.12.2026. Deshalb ist er jetzt an jedem Tag grün.

**Zurück, falls etwas schiefgeht (Rollback):**
- In phpMyAdmin den Reiter **SQL** öffnen, den Inhalt von `private/sql/rollback16.sql` einfügen und **OK** klicken.
  Das entfernt nur die neuen Tabellen. Lernfortschritt, Training und Kalender bleiben.
- Danach die alten Dateien (Update-12-Zwischenstand) wieder hochladen.
- Notfalls die Sicherung „vor-update13“ oder deinen phpMyAdmin-Export zurückspielen.

### 1.4 Cron-Job im KAS (genau so eintragen)
Die App braucht **einen** Cron-Job alle 5 Minuten. Er entscheidet selbst, was gerade dran ist:
- Garmin tagsüber alle 15 Minuten (6–23 Uhr), nachts stündlich. Das kannst du unter Einstellungen → Garmin ändern.
- Tageskennzahlen (Bereitschaft usw.) alle 30 Minuten.
- Alles Bisherige wie gehabt.

**Hast du schon den Cron-Job von früher (cron-job.org oder KAS)?** Dann musst du **nichts** ändern.

**Neu im KAS anlegen:**
1. KAS öffnen → **Tools → Cronjobs → Cronjob hinzufügen**.
2. Eintragen:

| Feld im KAS | Wert |
|---|---|
| Beschreibung | `dirks3n` |
| Protokoll | `https://` |
| Adresse (URL) | `dirks3n.munzner.net/cron.php?key=GEHEIMNIS-NR-3` |
| Minute | `*/5` |
| Stunde | `*` |
| Tag | `*` |
| Monat | `*` |
| Wochentag | `*` |
| E-Mail bei Ausgabe | leer lassen (sonst bekommst du alle 5 Minuten eine E-Mail) |

3. Statt `GEHEIMNIS-NR-3` den Wert `cron_key` aus deiner `config.php` einsetzen.
4. **Speichern**.

Hinweise:
- Manche ALL-INKL-Tarife erlauben nur seltenere Cron-Jobs. Lässt der KAS `*/5` nicht zu, nimm wie bisher
  **cron-job.org** mit derselben Adresse (Anleitung in `docs/ANLEITUNG.md`, Abschnitt Cron).
- Optional, nur zum Testen: `https://dirks3n.munzner.net/cron.php?key=GEHEIMNIS-NR-3&job=garmin`
  startet sofort einen Garmin-Abruf. Bitte **nicht** als zweiten Cron-Job eintragen. Der normale Job reicht.
- Es laufen nie zwei Abrufe gleichzeitig (Sperrdatei). Ein Lauf bricht vor dem Zeitlimit des Servers ab und macht beim nächsten Mal weiter.

---

## 2. Anleitung (a): Garmin-Schlüssel erzeugen und eintragen

**Wichtig vorab:** Du hattest deinen Garmin-Schlüssel einmal in den Chat kopiert. Ich habe ihn nirgends gespeichert.
Bitte erzeuge trotzdem **einen neuen Schlüssel** und lösche den alten bei Garmin. So ist er sicher nirgends mehr gültig.

1. **Neuen Schlüssel erzeugen:** Am Computer im Browser bei Garmin anmelden, dort wo du deinen persönlichen API-Schlüssel erzeugt hast
   (Garmin Connect bzw. Garmin Developer, Bereich „Personal API“). Den alten Schlüssel widerrufen, einen neuen erzeugen.
   Das Ablaufdatum notieren (30, 90, 180 Tage oder 1 Jahr). Der Schlüssel wird nur einmal angezeigt.
   - Ehrlicher Hinweis: Ich konnte die Garmin-Seiten von hier aus nicht öffnen. Die Menünamen bei Garmin können anders heißen.
2. **In der App eintragen:** **Einstellungen → Garmin** (am iPhone über **Mehr → Einstellungen → Garmin**).
   - Schlüssel ins Feld „Schlüssel einfügen“ kopieren, das Ablaufdatum wählen, **Speichern**.
   - Die App zeigt danach nur noch die letzten Zeichen, der Rest ist verdeckt. Der Schlüssel liegt verschlüsselt auf dem Server,
     der Schlüssel zum Entschlüsseln liegt außerhalb des Web-Ordners. Er steht nie im Protokoll und nie im Browser.
   - Den Schlüssel **nie** in einen Chat, eine E-Mail oder eine Notiz kopieren.
   - Meldet die Seite „Verschlüsselung fehlt“: In `private/config.php` fehlt `encryption_key`. Du hast ihn sehr wahrscheinlich schon
     (Fitbit nutzt ihn). Nur wenn er wirklich leer ist: am Mac im Terminal `openssl rand -hex 32` eingeben, die 64 Zeichen bei
     `'encryption_key' => '…'` eintragen und `config.php` per FileZilla hochladen. **Einen vorhandenen Schlüssel nie ändern**,
     sonst kann die App die gespeicherten Fitbit-Zugänge nicht mehr lesen.
3. **API-Beschreibung einlesen:** Bei Garmin (Personal API) die Swagger-/OpenAPI-Datei (JSON) herunterladen.
   In der App unter **Garmin → API-Beschreibung → Datei auswählen**. Die App liest daraus die Adressen.
4. **Entdeckungslauf:** **Garmin → „Verbindung testen“**. Die App fragt jede Datenart einmal für die letzten 30 Tage ab (dauert bis zu 2 Minuten)
   und zeigt eine Liste: welche Werte Garmin liefert, wie viele Datensätze, und was fehlt.
5. **Erster Abruf:** **„Jetzt abrufen“**. Beim ersten Mal holt die App die letzten 30 Tage, danach nur noch Neues.
6. **Kontrolle:** **Körper** (unten in der Leiste). Bei „Datenquellen“ steht Garmin mit einer Ampel:
   grün = alles gut, gelb = verzögert, rot = Fehler (Text steht daneben), grau = nicht eingerichtet.
7. **Wenn der Schlüssel abläuft:** Die App zeigt das Ablaufdatum 14 Tage vorher gelb und 3 Tage vorher rot. Neuen Schlüssel erzeugen und wie in Schritt 2 eintragen.

**Ohne Garmin-API (Rückfall):**
- **Dateien:** In Garmin Connect (Browser) Aktivitäten als FIT oder CSV exportieren.
  In der App: **Einstellungen → Dateien importieren**. Doppelte Einträge erkennt die App.
- **Apple Health:** Garmin Connect schreibt Werte nach Apple Health. Der Kurzbefehl schickt sie an die App.
  Den Zugangs-Token findest du unter **Einstellungen → Apple-Health-Kurzbefehl**. Er wird nur einmal angezeigt.
  Danach steht er nur noch im Kurzbefehl (Anleitung `docs/KURZBEFEHL.md`).

---

## 3. Anleitung (b): Claude-Projekt einrichten und eine Lerneinheit importieren

### Einmalig: Projekt anlegen
1. Auf claude.ai links **Projekte → Neues Projekt**. Name zum Beispiel „TMSnat Lern-Import“.
2. **Projektanweisungen:** den ganzen Text aus `docs/lern-import/projektanweisungen-lern-import.md` hineinkopieren.
3. **Projektwissen:** die Dateien `docs/lern-import/lerneinheit.schema.json` und `docs/lern-import/beispiel-lerneinheit.json` hochladen.
   (Das Beispiel ist als `nur_beispiel: true` markiert. Die App übernimmt es nie in deinen echten Fragenpool.)

### Jedes Mal: eine Einheit importieren
1. In der App **Lernen → Import**. Bei „Auftrag für Claude“ die Einheit wählen (zum Beispiel `bio-02-01`) und **„Auftrag kopieren“** tippen.
2. Im Claude-Projekt einen neuen Chat öffnen. Den Auftrag einfügen und die Fotos der Buchseiten dieser Einheit anhängen.
3. Claude antwortet mit einem JSON-Block. Den ganzen Block kopieren (oder als Datei speichern).
4. In der App **Lernen → Import**: einfügen oder die Datei wählen, **„Prüfen“** tippen.
5. Die App zeigt eine Vorschau: wie viele Karten und Fragen, und welche Fehler es gibt.
   Fehler stehen mit Stelle und Grund da. Den Fehlertext kannst du kopieren und Claude zurückgeben.
6. **„Importieren“** tippen.
   Ist dieser Teil schon einmal importiert, fragt die App:
   - **„Ersetzen“** = die alten Karten und Fragen dieses Teils werden ersetzt. Der Lernstand gleicher Karten bleibt;
   - **„Als Ergänzung“** = neue dazu, vorhandene bleiben.
7. Falls etwas nicht stimmt: **„Rückgängig“** beim letzten Import.
8. Große Einheiten darf Claude in mehrere Teile aufteilen (Teil 1 von 3 …). Die App setzt sie zusammen.

Alle KI-Fragen tragen das Label **„Übungsfrage (KI, aus Buchseite)“**. Es sind keine echten Prüfungsaufgaben.
Die Buchinhalte sind nur für dich. Bitte nicht weitergeben.

---

## 4. Anleitung (c): Wochenablauf

**Jeden Sonntag (etwa 15 Minuten):**
1. **Lernen → Tests → Sonntagstest** machen. Der Test geht über alles, was du bisher gelernt hast.
2. **Lernen → Plan → „Wochenpensum“**: Dort steht, wie viele Minuten Stoff die neue Woche hat, zum Beispiel „geplant 420 von 480 Min“.
   - Die Obergrenze pro Tag ist 150 Minuten. Mehr verteilt die App nicht ohne deine Bestätigung.
   - **„Automatisch verteilen“** macht einen Vorschlag für jeden Tag. Erst mit **„Übernehmen“** wird er gültig.
3. **Kalender** (am iPhone unter **Mehr**): Die Lernblöcke stehen in der Woche. Termine eintragen, zum Beispiel „Zahnarzt Dienstag 16 Uhr“.
   Die App schiebt Lernblöcke um deine Termine herum. Selbst verschobene Blöcke behalten eine Nadel und bleiben, wo du sie hingelegt hast.

**Jeden Lerntag:**
1. **Heute** zeigt deinen Block. **„Block starten“** öffnet das Unterkapitel.
2. Nach dem Lesen: **Karten** (Modi Umdrehen, Lernen, Schreiben, Zuordnen, Test, Blitz, Formeln).
3. **20-Minuten-Test** (Lernen → Tests). Fällige Wiederholungen kommen automatisch dazu.

**Verpasst?** Kein Problem. Die App verteilt den Rest neu und sagt dir, was sich ändert, zum Beispiel „+12 Min. pro Tag“.
Freie Tage (24.–26.12., 31.12., 1.1., 6.1. und die Feiertage) zählen nicht.

**Körper und Training:**
- **Körper** zeigt die Bereitschaft (0–100) mit Gründen, Schlafschuld, Belastung und Fitness-Alter.
  Das sind **Schätzungen, keine medizinische Beratung**. Die Bereitschaft ändert deinen Trainingsplan nie von allein. Sie gibt nur einen Hinweis.
- **KI und Gesundheitswerte:** Standard ist **aus**. Dann bekommt der Coach keine Gesundheitszahlen.
  Unter **Einstellungen → KI und Gesundheitswerte** siehst du genau, was gesendet würde, bevor du es einschaltest.

---

## 5. Anleitung (d): Wenn etwas schiefgeht

| Was du siehst | Was du tust |
|---|---|
| Weißer Bildschirm oder alte Ansicht | App ganz schließen und neu öffnen. Hilft das nicht: Safari → Einstellungen → Website-Daten für munzner.net löschen, dann neu anmelden. Deine Daten liegen auf dem Server, nicht im iPhone. |
| „Server nicht erreichbar“ | Internet prüfen. Offline zeigt die App nur die Hülle, keine Gesundheitsdaten (die werden aus Sicherheitsgründen nie im iPhone gespeichert). |
| Selbsttest nicht 215/215 | Den Text der roten Zeile abfotografieren und mir schicken. Nichts löschen. |
| Garmin-Seite: „Verschlüsselung fehlt“ | `encryption_key` in `config.php` fehlt (siehe Abschnitt 2, Schritt 2). |
| Garmin-Ampel rot, „Schlüssel ungültig“ | Schlüssel abgelaufen oder widerrufen. Neuen erzeugen (Abschnitt 2). |
| Garmin-Ampel gelb, „Pause bis …“ | Garmin hat zu viele Anfragen gemeldet. Die App wartet von allein (15 Minuten bis höchstens 6 Stunden) und macht dann weiter. Nichts tun. |
| Garmin liefert einen Wert nicht | Im Entdeckungslauf nachsehen. Fehlt der Wert dort, liefert Garmin ihn für deinen Schlüssel nicht. Dann Datei-Import oder Apple Health nutzen. |
| Kurzbefehl meldet „Token falsch“ (401) | Unter Einstellungen → Apple-Health-Kurzbefehl einen neuen Token erzeugen und im Kurzbefehl ersetzen. |
| Kurzbefehl meldet 429 | Mehr als 60 Aufrufe in einer Stunde. Eine Stunde warten. Den Kurzbefehl höchstens einmal pro Stunde laufen lassen. |
| Import zeigt rote Fehler | Den Fehlertext kopieren, im Claude-Chat einfügen und um eine korrigierte Fassung bitten. |
| Eine Karte oder Frage ist falsch | In der Karte „Fehler melden“ tippen. Sie kommt dann in keinen Test mehr. Später Lernen → Import → „Fehlerbericht kopieren“ und im Claude-Chat um Korrektur bitten. |
| Lernplan sieht falsch aus | Lernen → Plan zeigt das Ergebnis der Planprüfung. Für eine neue Prüfung: Lernen → Plan → „Tag für Tag“ → „Plan prüfen“. Die App repariert eindeutige Fehler selbst und schreibt ins Protokoll, was sie getan hat. |
| Etwas ging ganz kaputt | Rollback (Abschnitt 1.3) und mir schreiben. Die Sicherung „vor-update13“ liegt in `private/backups`. |

Protokolle für mich (nicht öffentlich erreichbar): `private/logs/app.log` und `private/logs/php-error.log`.
Darin stehen nie Schlüssel oder Tokens.
