# Änderungen

## Update 12 (a–d) – neues Design, Startseite, Kalender, Zwischenstand
- Designsystem: Farben, Schriften, Abstände als Tokens; Lucide-Symbole; Bausteine; Seite `#/styleguide` (`docs/design-system.md`).
- App-Rahmen: Tab-Leiste am iPhone, einklappbare Seitenleiste ab 700 px, Ebenen (Sheets, Popover, Dialoge) mit Zurück-Geste, Escape, Tippen daneben und Wischen nach unten.
- Heute als Bento-Raster mit 18 Karten (an/aus, Reihenfolge), Wasser, Stimmung/Energie, Tageszeile. Migration 15 (Sicherung „vor-update12-design“, Rollback `rollback15.sql`): Tabelle `d3_day_log`, Spalte `done_days` im Kalender.
- Kalender neu:
  - Kopf mit Zeitraum, Pfeilen, „Diese Woche“, Tag/Woche/Monat.
  - Schnelleingabe in normalen Sätzen („Zahnarzt Dienstag 16 Uhr“) mit Vorschau „Verstanden als: …“. Der Parser läuft im Browser; die KI bekommt nur den Satz und nur, wenn der Parser unsicher ist.
  - Raster 6–22 Uhr mit frühen/späten Stunden auf Knopfdruck und Jetzt-Linie. Ganztags-Zeile mit Gewohnheiten zum Abhaken.
  - Antippen einer freien Stelle legt einen Termin an (1 h, 15-min-Raster). Popover am iPad, Sheet am iPhone.
  - Ziehen verschiebt oder ändert die Länge, mit automatischem Scrollen und Rückgängig. Am iPhone gedrückt halten.
  - Termine als erledigt abhaken (durchgestrichen). Löschen mit Rückgängig statt Nachfrage.
  - Neues Formular: Dauer-Knöpfe, Wiederholen an Wochentagen (7 Kreise), Kategorie-Farben, Entwurf bleibt erhalten.
  - „Gedanken ausleeren“: aufschreiben und sortieren in Termin, diese Woche oder später.
  - Seitenleiste mit Gewohnheiten der Woche, Woche in Zahlen, Gedanken und Ebenen.
  - Live-Prüfung des Lernpensums. Von dir verschobene Lernblöcke tragen eine Nadel.
  - iPhone: Tag oder 3 Tage, Wischen blättert. Quer und am iPad: Woche.
- „Raus kommt man überall“:
  - Zurück-Knopf (44 px) auf allen Unterseiten. Ohne Verlauf führt er zur Startseite des Tabs, nie aus der App heraus.
  - Wischen vom linken Rand ist Zurück.
  - Einstufungstest: sichtbares „Verlassen“. Die Antworten bleiben gespeichert, die Zeit läuft weiter.
  - Alle Knöpfe oben jetzt 44 px.
- Behoben: Nach dem Antippen am iPhone schloss sich ein gerade geöffnetes Sheet sofort wieder (Geister-Klick). Mehrere Aufräum-Funktionen je Seite überschrieben sich gegenseitig.
- Tests: `node private/tests/nlparse.test.js` (101 Sätze), Selbsttest 213/213 (festes Datum 17.12.2026).

## Update 11, Hotfix – Lernplan stabil und lückenlos
- Fehler behoben: Bei geteilten Unterkapiteln konnte „Teil 2“ still aus dem Plan fallen, und der Plan sah bei jedem Öffnen anders aus. Ursache und Fix: `docs/bugbericht-update11.md`.
- Migration 14 (automatische Sicherung „vor-stabiler-plan“, Rollback `rollback14.sql`): Tabelle `d3_nw_parts` (feste Teile je Unterkapitel), `d3_nw_plan_versions` (Planversionen mit Änderungsprotokoll), Spalte `part_id` in `d3_nw_plan`.
- Feste Teilungsregel: Seiten × Fachfaktor × 4 min, geteilt erst über „Teilen ab“ (Standard 75 min, einstellbar). Teile werden gespeichert, nie neu nummeriert.
- Neu geplant wird nur bei Ereignissen. Die bisherige Zuordnung bleibt, solange sie passt. „Neu verteilen“ verteilt bewusst komplett neu.
- Planprüfung mit 8 Regeln (täglich, nach jeder Neuplanung, Knopf „Plan prüfen“). Eindeutige Fehler werden automatisch repariert und protokolliert, sonst erscheint ein deutlicher Hinweis.
- Selbst verschobene und heute schon geplante Blöcke behalten ihre Planzeile. Am Abend wird nichts mehr doppelt geplant.
- Sperre gegen gleichzeitige Neuplanung (Cron und App). Einstellungen werden je Aufruf zwischengespeichert, die Neuplanung ist etwa doppelt so schnell.
- Lern-Tab: Statuszeile, Ansichten „Vollständig“ und „Änderungen“, verpasste Blöcke sichtbar markiert, feste Sortierung.
- Tests: `private/tests/NwStabil.php` (im Selbsttest) und `php private/tests/stabil.php 200` (200 Zufallspläne). Bericht: `docs/testbericht-update11-plan.md`.

## Update 10, Version 2 – Lernphase bis 13.2.2027, Wochenpensum, andere Untertests ab 11.1.
- Migration 13 (automatische Sicherung „vor-wochenpensum“, Rollback `rollback13.sql`): Unterkapitel-Nr., „lernen“, „Seitenende fehlt“, Tabelle `d3_nw_weeks`.
- Zeitraum 17.12.–13.2., Abschlusstest 14.2.; freie Tage 24.12., 25.12., 26.12., 31.12., 1.1., 6.1. (alle schaltbar, eigene hinzufügbar); 45 Lerntage, 8 Sonntage.
- 3 Reserve-Samstage (9.1., 23.1., 13.2.), gleichmäßig verteilt, einstellbar; ungenutzt = Reparatur-Tag.
- Import: Feld `phase`, `"lernen": false`, `seite_bis: null` (rot, erst nach deiner Eingabe geplant), Zusatzfelder werden ignoriert, Meldungen mit Fach › Kapitel › Unterkapitel; Zuordnung über Fach + Kapitel-Nr. + Unterkapitel-Nr.
- Deine Lernplan-Datei liegt bei (`private/data/lernplan-naturwissenschaften.json`, 810 Seiten, 119 Unterkapitel), Foto-Limit 28.
- Planer neu: ganze Unterkapitel, Kalibrierung je Fach (gleitender Mittelwert, Ausreißer gekappt), Reserve zuerst, dann Toleranz 10 min, dann Teilen, sonst ehrliche Warnung mit neuem Enddatum; selbst geänderte Kalenderblöcke bleiben.
- Andere Untertests ab 11.1.: 25 min je Lerntag, schwächster zuerst, jeder einmal pro Woche, eigener Kalenderblock.
- Wochenpensum in Minuten mit Aufschlüsselung, Tagesvorschlag, Ampel in Echtzeit, Defizit mit rutschenden Unterkapiteln und Enddatum, Übernehmen.
- „Richtig, aber geraten“ verlängert den Abstand nicht mehr; Ratekorrektur für Übungsfragen; Sonntagstest über alle gelernten Unterkapitel mit Rotation und Abdeckung „x von y“; Wissenslandkarte je Fach/Kapitel/Unterkapitel/Lernziel mit Trend.
- Selbsttest 184/184, Genauigkeitstest 7/7 (Gemini nachgebaut). Anleitung `docs/UPDATE10-V2.md`, Testbericht `docs/TESTBERICHT-UPDATE10-V2.md`.

## Update 11 – Lernphase Naturwissenschaft (16.12.2026 bis 31.1.2027)

### Teil a–e
- Datenmodell Lernphase (Migration 11, Rollback), freie Tage (Feiertage BW, 24.12./31.12. per Schalter), 36 Lerntage / 7 Sonntage / 4 freie Tage.
- Import der Buchstruktur (JSON/CSV) mit Prüfung und Zeilennummern, Vorlage aus vorhandenem Stoff.
- Planer: ganze Unterkapitel, kleinste Höchstlast pro Tag, Puffer 92 %, Abschlusstest, Sonntagstests, großer Abschlusstest 31.1., Warnungen, Neuverteilung.
- Fotos je Unterkapitel: Seitenprüfung (fehlend, doppelt, fremd, unlesbar), Warteschlange mit Wartezeiten bei Gemini-Limits, `docs/limits.md`.

### Teil f–k
- Migration 12 (nur neue Tabellen/Spalten): Inhalte, Karten, Übungsfragen, Antworten, Tests. Automatische Sicherung vorher, Rollback `rollback12.sql`.
- Foto-Analyse in Schritten: Lernziele wörtlich + Operator, Relevanz vom Kapitelauftakt (einmal bestätigen), Inhalte mit Seite und Quellsatz,
  Lückenprüfung bis etwa 95 % Abdeckung, Karten und Übungsfragen, unabhängige Prüfung durch das stärkere Modell. Läuft im Hintergrund (Cron).
- Karten: mindestens 3 je Lernziel, Doppelte aussortiert, NACHBAU für Buchaufgaben, bearbeiten / löschen / melden, gemeldete pausieren, „Prüfen lassen“.
- Übungsfragen: 5 Antworten, genau eine richtig, erst nach bestandener zweiter Prüfung aktiv, gekennzeichnet „Übungsfrage (KI, aus Buchseite)“.
- Lernziel-Checkliste: Unterkapitel erst „gelernt“, wenn jedes Lernziel richtig abgefragt ist.
- Wiederholung nach Relevanz mit festen Abständen, Priorität, Mindestanteil für niedrige Relevanz, freie Tage ohne Strafe, Filter nach Fach und Relevanz.
- 20-Minuten-Abschlusstest (40/40/20), Sonntagstest (Minuten / 1,5, rote Themen immer, Rotation 14 Tage), großer Abschlusstest 31.1.; Tests aus dem Kalender starten, beim Beenden abgehakt.
- Wissenskarte mit Ampel (85/60), „richtig, aber unsicher“ getrennt, Reparaturliste; Tages-Checkliste auf der Startseite.
- Genauigkeitstest mit zwei echten Buchfotos (Einstellungen), Testbericht `docs/TESTBERICHT-UPDATE11.md`.
- Behoben: Handyfotos werden vor dem Speichern richtig gedreht (betraf auch die Foto-Analyse aus Update 10).
- Selbsttest: 172 von 172.
