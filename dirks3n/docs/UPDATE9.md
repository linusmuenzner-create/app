# Update 9 – Neuer Lernbereich TMSnat (komplett)

Dieses Update enthält alle Phasen auf einmal: Aufräumen (0), Stoff (3), Einstufung auswerten (4),
Zwischentest (4b), Lernplan (5), Fragen/Karten aus deinem Claude-Chat (6), Karteikarten-Modi (7),
Statistik (7b), Motivation (8), App-Prüfung und hellere Farben (1) und Prioritäten (2).

Kosten: Der Lernbereich nutzt **keine** bezahlte KI. Fragen und Karten entstehen in deinem eigenen
Claude-Chat; die App plant alles mit festen Regeln.

## Hochladen (Schritt für Schritt)
1. Vorher: Im Profil → „Sicherung & Selbsttest“ → **„Jetzt sichern“**. (Die App sichert vor dem Umbau
   zusätzlich automatisch.)
2. Alle Dateien aus dem ZIP per FTP hochladen, bestehende überschreiben. `private/config.php` ist
   **nicht** im ZIP und bleibt, wie sie ist.
3. Auf dem Server **löschen** (nur Aufräumen, sie werden nicht mehr geladen – Liste auch in `LIESMICH-UPDATE-9.txt`):
   `private/src/Study.php`, `private/src/StudyPlan.php`, `private/src/StudyTest.php`, `private/src/StudyTrack.php`,
   `private/sql/study.sql`, `docs/LERNEN.md`.
4. App öffnen und anmelden. Beim ersten Öffnen laufen die Datenbank-Updates 7 und 8 automatisch:
   - alte Lern-Tabellen werden **umbenannt** (`d3_study_…` → `d3_alt_study_…`), nichts wird gelöscht,
   - neue Tabellen `d3_tms_…` werden angelegt und der Stoff (Bücher, Kapitel, Seiten, Simulationen) eingetragen,
   - der Kalender bekommt das Feld „fix“.
   Falls das automatisch nicht klappt: `private/sql/update9.sql` in phpMyAdmin ausführen.
5. Profil → „Selbsttest starten“: alles grün (83 Prüfungen).
6. iPhone: App einmal ganz schließen und neu öffnen (neue Version 25 wird geladen).

## Das musst du noch eintragen oder prüfen
1. **Geschätzte Seitenenden prüfen** (Lernen → Stoff, gelbe Hinweisbox). Bei diesen Abschnitten stand in
   deiner Liste „Ende?“ – die App hat die Seite in Klammern genommen:
   - Biologie 8.5 Phylogenetik: S. 322–**330**
   - Chemie 10.5 Vitamine: S. 212–**220**
   - Physik 7.5 Welle-Teilchen-Dualismus: S. 141–**145**
   - Mathe 6.5 Differentialrechnung: S. 153–**160**
   Im Buch nachsehen, richtige letzte Seite eintragen, Häkchen „Ende nur geschätzt“ entfernen.
2. **Unklare Zuordnungen** aus dem Einstufungstest bestätigen (Lernen → Stärken, ganz oben):
   - NW-M4 Exponentieller Zerfall: Mathe 6.3 oder Chemie 2.2?
   - NW-B1 Ort des Citratzyklus: Bio 2.5 oder 2.4?
   - NW-B3 Meiose: Bio 6.2 oder 3.1?
   Jeweils den passenden Abschnitt wählen oder „Passt“ tippen.
3. **Lernzeit pro Tag** (Lernen → Einstellungen): Standard Mo–Fr 120 min (14:00–21:30), Sa 180, So 150
   (09:00–20:00). Bitte an deinen Alltag anpassen – der Plan wird danach neu verteilt.
4. **Prioritäten** (Profil → Prioritäten): Standard Termine › Lernen › Training › Arbeit. Ziehen oder Pfeile.
5. **Arbeit/Schichten** im Kalender eintragen: Kategorie „Arbeit / Schicht“, „Wiederholen“ = wöchentlich.
   Arbeit ist automatisch „fix“ (wird nie verschoben).
6. Optional: Ziel in % und Testtag (Lernen → Einstellungen; Standard 85 %, ein früher eingetragenes Ziel wurde übernommen).
7. Optional: Analyse-Prompt-Vorlage anpassen (Lernen → Einstellungen).

## So funktioniert es im Alltag
- **Lernen → Heute**: Countdown, Level/XP, Serie, Wochenring, Ampel „Auf Kurs?“, Einheiten heute und
  morgen, automatisch verschobene Einheiten (mit „Zurück“), Konflikte, Fortschritt je Buch, Top-3-Lernbedarf.
- **Eine Einheit antippen**: Timer (Simulationen mit echtem Zeitlimit, Vibration bei 0), dann „Erledigt“:
  - Lesen: „gelesen bis Seite“ (Rest wird neu eingeplant) → **Analyse-Prompt kopieren** → in deinem
    Claude-Chat mit Fotos der Seiten einfügen → Antwort (JSON) zurück in die App → **Prüfen und Vorschau**
    (Fehler und Doppelte werden angezeigt) → **Importieren**.
  - Simulation: richtig von X, Zeit, falsche Nummern antippen, bei TV der schwierigste Text.
  - Strategie-Einleitung: „Strategie gelernt“ (gibt XP).
  - Zwischentest / Wochen-Boss / Nat-Fragen: Test starten.
  - „Verschieben“ (wird dann fix) oder „Heute nicht“ (Plan verteilt neu).
- **Woche**: alle Einheiten der Woche, „Neu planen“.
- **Karten**: Filter Fach, Kapitel, fällig heute, schwierig. Modi Karteikarten (umdrehen, wischen),
  Lernen (adaptiv), Schreiben (Tippfehler erlaubt), Test, Zuordnen (Bestzeit). Bearbeiten, „schwierig“,
  „falsch generiert“ (ausblenden), Löschen nur mit Bestätigung. Formeln `$a^2$` werden schön dargestellt.
- **Statistik**: Prognose (Schätzung, kein echter Prozentrang), Verlauf, Radar Start/jetzt, Heatmap,
  Simulationen, Karten, Lernzeit nach Uhrzeit/Wochentag, Fehleranalyse mit „jetzt üben“.
- **Stärken**: Prognose, Untertests, Top 10 Lernbedarf, Ampel je Kapitel (antippen = selbst ändern).
- **Stoff**: Prüfansicht aller Bücher/Abschnitte/Simulationen – Seiten korrigieren, „schwierig“, „für Phase C“.
- **Sonntag** (Kalender → Woche planen): oben der Lern-Check-in (Wie lief es? Was war schwer?
  Lernzeit nächste Woche) → „Lernwoche planen“. Darunter wie bisher Termine und Training.
- **Zwischentest** jeden zweiten Sonntag ab 27.12.2026: danach aktualisiert die App Ampel und Plan und
  zeigt, was besser/schwächer wurde und was jetzt Nr. 1 ist.

## Plan-Regeln (kurz)
- Phase A bis 28.2.: alle Nat-Bücher (ca. 75 Seiten/Woche), Mathe Kap. 2 und Physik Kap. 2 früh,
  2–3 Strategie-Einheiten pro Woche, Fakten lernen 1–2× pro Woche, schwache Kapitel früher.
- Phase B 1.3.–11.4.: Rot/Gelb wiederholen, mehr Simulationen.
- Phase C ab 12.4.: nichts Neues, Generalproben in echter Reihenfolge mit den reservierten Simulationen;
  die letzten 2 Tage nur locker.
- Einheiten 25–60 min, Fächer wechseln, fällige Karten zuerst, ca. 12 % Puffer.
- Überschneidung: höhere Priorität gewinnt. Lernen wird zuerst gekürzt (mind. 25 min), dann in die nächste
  Lücke am selben Tag, dann auf den nächsten Tag geschoben, sonst „Konflikte“. Training wird verschoben,
  wenn Lernen höher steht (mit „Zurück“). Deine eigenen Termine und Arbeit verschiebt die App nie.

## Sicherheit (App-Prüfung)
- Bei jeder Anfrage wird geprüft, ob es den angemeldeten Benutzer noch gibt.
- Neu: **Profil → Passwort ändern** (mind. 10 Zeichen). Danach sind andere Geräte abgemeldet.
- Doppelklick-Schutz: dieselbe Aktion wird nicht zweimal gleichzeitig gesendet.
- Alle neuen Datenbank-Zugriffe mit vorbereiteten Anweisungen, CSRF-Schutz für alle Änderungen.
- Lernkarten/Fragen bleiben auf deinem Server, es werden keine Buchseiten gespeichert.
