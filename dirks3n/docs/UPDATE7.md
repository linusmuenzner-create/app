# Update 7 (Phase 1) – Einstufungstest 90 min und neue Zielabfrage

Stand: 07.12.2026. Ziel: Einstufungstest am **Mittwoch, 09.12.2026** auf dem iPhone.

Inhalt dieser Datei:
1. Was ist neu (Changelog)
2. Anleitung: Sicherung, Hochladen, Datenbank, Cronjobs, Testen
3. Checkliste vor Mittwoch
4. Ablauf am Mittwoch
5. Wenn etwas schiefgeht
6. Übersicht aller Aufgaben

---

## 1. Was ist neu (Changelog)

**Bereichsfarben**
- Jeder Bereich hat jetzt eine eigene, kräftigere Farbe: Training, Lernen, Mobility, Kalender, Statistik, Ernährung, Coach.
  Überschriften, Hauptknöpfe und ein leichter Farbschimmer oben passen sich dem Bereich an.

**Zielabfrage (Lernen-Tab)**
- Neue Fragen im Chat-Stil: Testtermin, Uni, Ziel in Prozent (wird in Punkte von 156 umgerechnet, z. B. 80 % = 125 Punkte),
  Startdatum für intensives Lernen, Lernzeit pro Woche und pro Tag (Höchstwert), feste Zeiten, Fahrtzeit,
  bisherige Vorbereitung und Gefühl 1–5 pro Untertest.
- Erklärung „Rohpunkte, Standardwert, Prozentrang“ mit Link zur offiziellen Seite.
- Alles bleibt änderbar: Knopf **„Ziel ändern“** auf der Prognose-Karte. Beim Schieben siehst du sofort Punkte, Prognose und Abstand.

**Einstufungstest 90 min (neu)**
- 48 Aufgaben in 5 Gruppen, jede Gruppe mit eigener Zeit (wie im echten Test, startet automatisch nacheinander):
  NW 20 Aufgaben/30 min (4 Mathe, 5 Physik, 5 Chemie, 6 Bio), MNG 6/15, QFP 6/15, DT 6/15, APS 10/15.
- Alle Aufgaben sind **eigene Nachbauten im TMSnat-Stil** (Label NACHBAU), mit geprüfter Lösung und Lösungsweg.
- Vor dem Start: Themenliste, „kenne ich“ tauscht eine Aufgabe gegen eine Reserveaufgabe.
- Im Test: eine Aufgabe pro Bildschirm, A–E, Sicherheit (sicher / eher sicher / geraten), Markieren,
  innerhalb der Gruppe zurückspringen, Zeit pro Aufgabe wird gemessen. Nicht pausierbar.
- **Absturzsicher:** jede Antwort wird sofort gespeichert. Die Uhr läuft auf dem Server.
  App zu, Akku leer, neu geladen → du landest wieder bei derselben Aufgabe, mit der richtigen Restzeit.
  Ohne Netz werden Antworten auf dem iPhone gesammelt und nachgeschickt; sie zählen zum Zeitpunkt, an dem du geantwortet hast.
- Vor dem Start legt die App automatisch eine Datenbank-Sicherung an.

**Auswertung**
- Richtige Antworten, Wissens-Wert nach Ratekorrektur (richtig minus 0,2 × geraten), ehrliche Bandbreite,
  Hochrechnung auf 156 Punkte, Abstand zum Ziel, Ampel.
- Netzdiagramm der Gruppen, Zeit Soll/Ist, Naturwissenschaft nach Fach und Thema, Fehlertypen.
- Alle Aufgaben mit Lösung, „Warum deine Antwort falsch ist“ und Fehlertyp (Vorschlag, änderbar).
- Kurze Zusammenfassung (3–5 Sätze), Export zum Kopieren (für den Chat mit Claude) oder als JSON-Datei.
- Falsche und geratene Aufgaben landen im Fehler-Speicher, mit Knopf „Aufgabe nochmal lösen“.
- Das Ergebnis fließt in Prognose und Lernplan ein.
- **Die Auswertung braucht keine KI.** Wenn Gemini ausfällt oder das Tageslimit erreicht ist, funktioniert der Test trotzdem vollständig.

**Behoben**
- Wiederholungs-Spanne im Trainingsplan („3 × 8–12“) zeigte nur die obere Zahl.

**Technik**
- Datenbank-Version 5: neue Tabellen `d3_pt_tasks`, `d3_pt_runs`, `d3_pt_answers` (keine bestehende Tabelle wird verändert oder gelöscht).
- Selbsttest: **51/51** (neu: Aufgabenbank, Speichern, Zeit-Kaskade nach Absturz, Offline-Antworten, Auswertung, Fehler-Speicher, 80 % = 125 Punkte).

---

## 2. Anleitung

### Schritt 1 – Sicherung (vor dem Hochladen)
1. App öffnen → **Profil** → Karte **„Sicherung & Selbsttest“** → **„Jetzt sichern“** → danach die neue Zeile **„Laden“** antippen und die Datei aufbewahren.
2. Zusätzlich (doppelt hält besser): ALL-INKL **KAS** → **Datenbanken** → bei deiner Datenbank **phpMyAdmin** →
   links die Datenbank anklicken → **Exportieren** → **OK**. Die Datei auf dem Computer speichern.

### Schritt 2 – Dateien hochladen (FTP)
1. ZIP entpacken. Darin liegt der Ordner `dirks3n`.
2. Per FTP (z. B. FileZilla) die Ordner **`public`**, **`private/src`**, **`private/data`**, **`private/sql`**,
   **`private/cron`**, **`private/tests`** und **`docs`** auf den Server kopieren und **überschreiben**.
3. **Nicht überschreiben / nicht löschen:** `private/config.php` (deine Passwörter und Schlüssel),
   `private/backups`, `private/logs`, `private/sessions`, `private/uploads`, `private/cache`.
   Die ZIP enthält absichtlich **keine** `config.php` – nur die Vorlage `private/config.example.php`.

### Schritt 3 – Datenbank aktualisieren
- **Automatisch:** einfach die App öffnen. Beim ersten Aufruf legt sie eine Sicherung an (`vor-update-5`)
  und erstellt die drei neuen Tabellen. Die Aufgaben werden beim ersten Öffnen des Tests eingelesen.
- **Nur falls die App einen Datenbankfehler zeigt:** phpMyAdmin → Datenbank → **SQL** →
  Inhalt von `private/sql/update7.sql` einfügen → **OK**. Die Datei ändert nur neue Tabellen und kann gefahrlos mehrmals laufen.

### Schritt 4 – Cronjobs
- **Keine Änderung nötig.** Der bestehende Cronjob (`private/cron/run.php`, alle 5 Minuten) bleibt wie er ist.

### Schritt 5 – Testen
1. iPhone: App **ganz schließen** und neu öffnen (damit die neue Version geladen wird). Zur Sicherheit zweimal.
2. **Profil** → **Selbsttest starten** → es muss **51/51** erscheinen.
   (Läuft gerade ein Einstufungstest, werden dessen Prüfungen übersprungen – dann sind es weniger, das ist richtig so.)
3. **Lernen** → die neuen Zielfragen beantworten (oder „Ziel ändern“).
4. **Lernen** → Karte **Einstufungstest** → Einführung und Themenliste ansehen. **Noch nicht starten**, außer zum Probelauf (siehe Checkliste).

---

## 3. Checkliste vor Mittwoch

- [ ] Sicherung im Profil angelegt und heruntergeladen
- [ ] phpMyAdmin-Export gespeichert
- [ ] Dateien hochgeladen, `config.php` **nicht** überschrieben
- [ ] App zweimal komplett geschlossen und neu geöffnet
- [ ] Selbsttest **51/51**
- [ ] Zielfragen beantwortet (Testtermin, Ziel in %, Lernzeit)
- [ ] Lernen → Einstufungstest → Einführung öffnet sich, 48 Aufgaben / 90 min / 5 Gruppen
- [ ] Themenliste: nur Aufgaben antippen, die du **wirklich genau so** schon geübt hast
- [ ] Bildschirmsperre: iPhone → Einstellungen → Anzeige & Helligkeit → Automatische Sperre → „Nie“ (für den Test; danach zurückstellen).
      Die App hält den Bildschirm zwar wach, aber iOS lässt das nicht immer zu.
- [ ] Mitteilungen aus: Fokus „Nicht stören“
- [ ] Akku über 50 % oder Ladekabel
- [ ] Kein Taschenrechner (im TMSnat nicht erlaubt). Papier und Stift für Notizen sind okay.

**Probelauf (optional, nur wenn du willst):** Ein Probelauf verbraucht die Aufgaben – sie wären am Mittwoch nicht mehr neu.
Deshalb lieber **keinen** Probelauf mit dem echten Test machen. Getestet ist alles schon:
Absturz mitten im Test, Neu laden, Zeit abgelaufen, Netz weg, Auswertung, Export.

---

## 4. Ablauf am Mittwoch

1. Ruhiger Ort, 95 Minuten Zeit einplanen.
2. **Lernen** → **Einstufungstest** → **Test vorbereiten** → Themenliste prüfen → **Test jetzt starten**.
3. Pro Gruppe: alle Aufgaben beantworten (falsche Antworten kosten nichts – **immer raten statt leer lassen**),
   Sicherheit angeben, unsichere Aufgaben markieren und am Ende der Gruppe nochmal ansehen.
4. Ist die Zeit einer Gruppe um, startet die nächste automatisch. Früher fertig? **„Gruppe abgeben“** – die nächste startet sofort.
5. Nach der letzten Gruppe erscheint dein Ergebnis automatisch.
6. **Ergebnis kopieren** → im Chat mit Claude einfügen, damit dein Lernplan darauf abgestimmt wird.

**Wenn die App abstürzt oder du sie aus Versehen schließt:** einfach wieder öffnen → Lernen → Einstufungstest.
Du bist sofort wieder in der Aufgabe. Die Zeit ist auf dem Server weitergelaufen (wie im echten Test).

---

## 5. Wenn etwas schiefgeht

- **App zeigt die alte Oberfläche:** App komplett schließen und neu öffnen (bis zu zweimal).
- **„Keine Verbindung“-Hinweis im Test:** weiter machen. Antworten werden auf dem iPhone gesammelt und nachgeschickt.
  Nicht die App löschen und den Browser-Speicher nicht leeren, solange der Hinweis da ist.
- **Datenbankfehler nach dem Update:** Schritt 3 (update7.sql) ausführen.
- **Zurück zum alten Stand:** phpMyAdmin → Datenbank → **Importieren** → Sicherung (`.sql` oder `.sql.gz`) auswählen → OK.
  Dann die alten Dateien wieder hochladen.
- Fehlertexte stehen in `private/logs/app.log` – die letzten Zeilen (ohne Passwörter/Schlüssel) an Claude schicken.

**Ehrliche Hinweise zur Aussagekraft**
- Die Aufgaben sind eigene Nachbauten, keine Originalaufgaben. Niveau und Stil sind am TMSnat orientiert, aber nicht offiziell geeicht.
- Pro Gruppe gibt es nur 6–20 Aufgaben. Eine Aufgabe mehr oder weniger verschiebt das Ergebnis deutlich – deshalb die Bandbreite.
- Textverständnis und Fakten lernen werden nicht getestet; für die Hochrechnung auf 156 wird dein Durchschnitt angenommen.
- Es gibt noch keine offizielle Umrechnung von Rohpunkten in Standardwert/Prozentrang. Die App rechnet deshalb in Rohpunkten.

---

## 6. Übersicht aller Aufgaben

48 Testaufgaben + 6 Reserveaufgaben. Schwierigkeit der 48: 14 leicht, 20 mittel, 14 schwer.
Die Reihenfolge im Test ist gemischt; die Codes siehst du in der Auswertung.

| Code | Fach | Thema | Schwierigkeit | Art |
| --- | --- | --- | --- | --- |
| NW-M1 | Mathe | Logarithmen und Potenzen | leicht | Test |
| NW-M2 | Mathe | Ableitung (Produktregel) | mittel | Test |
| NW-M3 | Mathe | Wahrscheinlichkeit (Gegenereignis) | mittel | Test |
| NW-M4 | Mathe | Exponentieller Zerfall (Halbwertszeit) | schwer | Test |
| NW-P1 | Physik | SI-Einheiten | leicht | Test |
| NW-P2 | Physik | Elektrizität: Parallelschaltung | mittel | Test |
| NW-P3 | Physik | Mechanik: freier Fall | mittel | Test |
| NW-P4 | Physik | Druck und Gasgesetz (Boyle-Mariotte) | schwer | Test |
| NW-P5 | Physik | Wellen: Wellenlänge | leicht | Test |
| NW-C1 | Chemie | Atombau: Isotope | leicht | Test |
| NW-C2 | Chemie | Säuren und Basen: pH-Wert | leicht | Test |
| NW-C3 | Chemie | Redox: Oxidationszahlen | mittel | Test |
| NW-C4 | Chemie | Puffer (Henderson-Hasselbalch) | schwer | Test |
| NW-C5 | Chemie | Bindungen: Dipole und Wasserstoffbrücken | mittel | Test |
| NW-B1 | Bio | Zellatmung: Ort des Citratzyklus | leicht | Test |
| NW-B2 | Bio | Genetik: autosomal-rezessiver Erbgang | schwer | Test |
| NW-B3 | Bio | Meiose | mittel | Test |
| NW-B4 | Bio | Hormone: Blutzucker | leicht | Test |
| NW-B5 | Bio | Nerven: Aktionspotenzial | mittel | Test |
| NW-B6 | Bio | Proteinbiosynthese: Transkription | schwer | Test |
| NW-B7 | Bio | Genetik: AB0-Blutgruppen | mittel | Reserve |
| NW-C6 | Chemie | Elektronenkonfiguration: Edelgaskonfiguration | leicht | Reserve |
| MNG-1 | – | Kohlenmonoxid und Sauerstofftransport | leicht | Test |
| MNG-2 | – | Niere: Clearance | mittel | Test |
| MNG-3 | – | Enzymhemmung | mittel | Test |
| MNG-4 | – | X-chromosomal-rezessive Vererbung | schwer | Test |
| MNG-5 | – | Kreislauf: Barorezeptorreflex | mittel | Test |
| MNG-6 | – | Pharmakologie: First-Pass-Effekt | schwer | Test |
| MNG-7 | – | Osmose: Erythrozyten | mittel | Reserve |
| QFP-1 | – | Infusion: Tropfgeschwindigkeit | leicht | Test |
| QFP-2 | – | Body-Mass-Index | mittel | Test |
| QFP-3 | – | Verdünnung (c₁ · V₁ = c₂ · V₂) | leicht | Test |
| QFP-4 | – | Formel einsetzen: Kreatinin-Clearance | schwer | Test |
| QFP-5 | – | Dosierung nach Körperoberfläche | mittel | Test |
| QFP-6 | – | Proportionalität: Hagen-Poiseuille | schwer | Test |
| QFP-7 | – | Herzzeitvolumen | mittel | Reserve |
| DT-1 | – | Tabelle: Impfquote und Fallzahlen | leicht | Test |
| DT-2 | – | Liniendiagramm: Glukosetoleranztest | mittel | Test |
| DT-3 | – | Tabelle: Arzneimitteleigenschaften | mittel | Test |
| DT-4 | – | Balkendiagramm: Raucheranteil | schwer | Test |
| DT-5 | – | Tabelle: Laborwerte im Verlauf | mittel | Test |
| DT-6 | – | Studie: absolute und relative Risikoreduktion | schwer | Test |
| DT-7 | – | Tabelle: Schweißverlust beim Sport | mittel | Reserve |
| APS-1 | – | Dosierung und Tablettenbedarf | leicht | Test |
| APS-2 | – | Prozentrechnung: Erhöhung und Senkung | leicht | Test |
| APS-3 | – | Geschwindigkeit und Zeit | mittel | Test |
| APS-4 | – | Mischungsrechnung | mittel | Test |
| APS-5 | – | Antiproportionalität | mittel | Test |
| APS-6 | – | Dreisatz | leicht | Test |
| APS-7 | – | Prozentuales Wachstum rückwärts | schwer | Test |
| APS-8 | – | Bewegungsaufgabe: Einholen | schwer | Test |
| APS-9 | – | Konzentration und Einheiten | mittel | Test |
| APS-10 | – | Durchschnitt | schwer | Test |
| APS-11 | – | Flächen und Einheiten | mittel | Reserve |
