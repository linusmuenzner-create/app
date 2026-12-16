# Update 11: Lernphase Naturwissenschaft (komplett, Teil a–k)

Vom Start (Mi, 16.12.2026) bis So, 31.1.2027 lernst du nur die vier Nat-Bücher.
Mo–Sa gibt es neuen Stoff, sonntags einen Wiederholungstest, am 31.1. den großen Abschlusstest.
Feiertage (25.12., 26.12., 1.1., 6.1.) sind frei. 24.12. und 31.12. kannst du per Schalter freigeben.

Neu in Teil f–k: Die App liest aus deinen Buchfotos die **Lernziele** (wörtlich) und die Inhalte,
macht daraus **Karteikarten** und **Übungsfragen**, wiederholt sie nach **Relevanz**
und füllt den **20-Minuten-Abschlusstest**, den **Sonntagstest** und den **großen Abschlusstest am 31.1.**

## Einspielen auf ALL-INKL (Schritt für Schritt)

1. **Sicherung:** In der App unter Profil → Sicherung & Selbsttest eine Sicherung anlegen.
   Zusätzlich im KAS (ALL-INKL) unter Datenbanken → phpMyAdmin → Exportieren die Datenbank herunterladen.
2. **Dateien hochladen:** ZIP auf dem Computer entpacken. Mit FileZilla die Ordner `private` und `public`
   in deinen dirks3n-Ordner hochladen und vorhandene Dateien überschreiben.
   `config.php` ist nicht im ZIP, deine Einstellungen bleiben.
3. **Datenbank:** Nichts von Hand ausführen. Beim nächsten Öffnen der App laufen die Migrationen automatisch:
   - Migration 11 (Lernphase, Plan, Fotos), vorher automatische Sicherung „vor-lernphase-nw“,
   - Migration 12 (Lernziele, Karten, Übungsfragen, Antworten, Tests), vorher automatische Sicherung „vor-nw-analyse“.
   Es werden nur **neue** Tabellen und Spalten angelegt, nichts gelöscht.
4. **App neu laden:** Auf dem iPhone die App schließen und neu öffnen (ggf. zweimal).
   Unter Profil → Sicherung & Selbsttest sollte „Schema 12“ stehen. Dort den Selbsttest starten: **172 von 172**.
5. **Lernplan anlegen** (falls noch nicht geschehen): Lernen → „Lernplan fehlt“ → **Vorhandenen Stoff laden** → Vorschau prüfen → **Übernehmen und planen**.
6. **Einstellungen prüfen:** Lernen → Einstellungen & freie Tage:
   - 24.12. / 31.12. frei oder nicht,
   - Puffer (92 %),
   - **Zustimmung zum kostenlosen Gemini-Tarif** (ohne sie werden Fotos nur gespeichert, nicht ausgewertet),
   - „Originalfotos nach der Analyse“: empfohlen „nach Analyse und Prüfung löschen“.
7. **Empfohlen:** In `config.php` `'gemini_daily_limit' => 150` eintragen (Begründung in `docs/limits.md`).
8. **Cron-Job prüfen:** Der Cron-Job aus den früheren Updates (`private/cron/run.php`, alle 5–15 Minuten) erledigt die Analyse im Hintergrund.
   Ohne Cron-Job läuft sie nur, solange die App offen ist.
9. **Genauigkeitstest (einmal, empfohlen):** Lernen → Einstellungen → ganz unten „Genauigkeitstest der Foto-Analyse“ → „Test jetzt laufen lassen“.
   Er schickt zwei mitgelieferte Testfotos (Bio-Buch S. 10 und 11) durch die echte Analyse und vergleicht mit den richtigen Antworten.
   Kostet etwa 5 Gemini-Anfragen. Danach wird alles zurückgesetzt.

## Täglicher Ablauf

1. **Lernen → Heute:** die Unterkapitel des Tages im Buch lernen.
2. **Fotos:** Pro Unterkapitel auf das Kamera-Symbol tippen → Seiten fotografieren → „Fertig – Seiten prüfen“.
   Fehlt eine Seite oder ist eine Seitenzahl nicht sichtbar, zeigt die App das an. Dann „Seitenzahl“ antippen und von Hand eintragen.
3. **Analyse (läuft im Hintergrund):** Lernziele und Inhalte erfassen → Lückenprüfung → Karten und Übungsfragen → unabhängige Prüfung.
   Den Stand siehst du, wenn du im Plan auf den Namen des Unterkapitels tippst.
4. **Lernziele abfragen:** Lernen → Wiederholen. Karte ansehen, selbst antworten, umdrehen, ehrlich bewerten:
   **Falsch**, **Richtig, aber unsicher** oder **Richtig**.
5. **20-Minuten-Abschlusstest:** Im Kalender auf „Abschlusstest“ tippen → „Test starten“. Der Termin wird beim Beenden automatisch abgehakt.
6. **Lernblock abschließen:** Mit „Erledigt“ eintragen, bis zu welcher Seite du gekommen bist. Der Rest wird neu verteilt.

Auf der Startseite zeigt eine Checkliste, ob der Lerntag geschafft ist:
Seiten hochgeladen, Lernziele abgefragt, Abschlusstest beendet.

## Was die einzelnen Teile machen

- **Lernziele:** werden wörtlich aus dem Kasten „Lernziele“ übernommen, mit Operator (z. B. erläutern, benennen).
  Ein Unterkapitel gilt erst als **gelernt**, wenn alle Seiten gelesen sind **und** jedes Lernziel mindestens einmal richtig abgefragt wurde.
- **Relevanz:** wird vom Kapitelauftakt gelesen (Punkte und Text, z. B. „Hohe Relevanz“). Beim ersten Mal fragt die App einmal, ob die Zuordnung stimmt.
- **Karten:** mindestens 3 je Lernziel, dann Karten zu allen übrigen Inhalten. Jede Karte hat Quelle (Satz aus dem Buch) und Seite.
  Buchaufgaben werden als **NACHBAU** gekennzeichnet. Doppelte Karten werden aussortiert.
  Du kannst jede Karte bearbeiten, löschen oder **melden**. Gemeldete Karten pausieren, bis sie geprüft oder von dir bearbeitet sind.
- **Übungsfragen:** 5 Antworten, genau eine richtig. Sie sind gekennzeichnet als „Übungsfrage (KI, aus Buchseite)“.
  Eine Frage wird erst benutzt, wenn die zweite, unabhängige Prüfung dieselbe Lösung findet. Sie zählen **nie** für Prozentrang-Aussagen.
- **Wiederholung:** Abstände in Lerntagen. Relevanz hoch: 1, 2, 4, 7, 12, 21 · mittel: 1, 3, 6, 11, 19, 32 · niedrig: 2, 4, 9, 16, 28, 45.
  Falsch → morgen wieder. Unsicher → halber Abstand. Freie Tage zählen nicht und bringen keine Strafe.
- **20-Minuten-Test:** 40 % Stoff von heute (Lernziele zuerst), 40 % fällige Karten, 20 % Schwachstellen.
- **Sonntagstest:** Länge = Minuten / 1,5 Fragen. Rote Unterkapitel sind immer dabei. Was in den letzten 14 Tagen schon im Sonntagstest war, kommt nach hinten.
- **Wissenskarte:** Ampel je Unterkapitel (ab 85 % grün, ab 60 % gelb, darunter rot), „richtig, aber unsicher“ getrennt, Reparaturliste.
- **31.1.:** großer Abschlusstest über alles, rote Themen zuerst.

## Zurück (Rollback), falls etwas schiefgeht
In phpMyAdmin zuerst `private/sql/rollback12.sql`, bei Bedarf danach `private/sql/rollback11.sql` ausführen.
Sie entfernen nur die neuen Tabellen. Danach die alten Dateien wieder hochladen.
Deine Sicherung aus Schritt 1 bleibt der sichere Weg zurück.

## Ehrliche Grenzen
Siehe `docs/TESTBERICHT-UPDATE11.md`. Kurz: Die Analyse ist mit einer nachgebauten Gemini-Antwort getestet.
Wie gut das echte Gemini deine Seiten liest, zeigt erst der Genauigkeitstest (Schritt 9) und die ersten echten Unterkapitel.
