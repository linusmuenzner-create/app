# Änderungen

## Update 17 Lernphase (Version 44) – neuer Gesamtplan bis zum TMSnat am 8.5.2027
Anleitung: `LIESMICH-UPDATE-17-LERNPHASE.txt`. Plan, Wochenübersicht, Machbarkeit, Abnahme, offene Fragen: `docs/UPDATE17-LERNPHASE.md`. Bestandsaufnahme und Wechsel: `docs/PLAN-ERSETZEN.md`. Tests: `docs/TESTBERICHT-UPDATE17-LERNPHASE.md`. Datenbank: Migration 19 (Tabelle `d3_nw_switch`, Spalte `d3_nw_plan.slot`), Rückweg `private/sql/rollback19.sql`.
- Lernfreie Woche 31.12.–3.1.: keine Blöcke, keine Tests, keine Sonntagsnachricht, Serie bleibt. Karten und Fragen freiwillig.
- Planwechsel als neue Version desselben Plans (gleiche IDs): Vorschau „gelöscht / ersetzt / bleibt“, Übernehmen nur mit Bestätigung und Backup, „Alten Plan wiederherstellen“ bis zur Bestätigung, automatisch aktiv am Stichtag 4.1. (Einstellung).
- Phasen: P1 Chemie 4.–16.1., P2 Biologie/Physik/Mathematik verzahnt 18.1.–13.3. mit 25 Min. Untertest, P3 Üben 15.3.–7.5., letzte Woche leicht.
- Wöchentlicher Puffer (60 Min., Samstag), Verpasstes zuerst in den Puffer, sonst Neuverteilung mit Protokoll („Neue Verteilung: +12 Min. pro Tag“).
- Sonntagspensum ab 10.1., erste Woche als Vorschau am 2./3.1., Montag-Warnung, „Importiere heute“.
- Machbarkeit je Phase mit Optionen ab 10 % Abweichung, die App entscheidet nicht allein. 9 Regeln geprüft (Planprüfung 11 neu).
- Probetests: 7.3. NW halbe Länge, Teilsimulationen wöchentlich in Phase 3, volle Länge 25.4. und 2.5., mit Uhr, Kennzeichnung KI/NACHBAU/ORIGINAL und Auswertung „Schätzung, keine Garantie“.
- Selbsteinschätzung 1–5 je Untertest beeinflusst die Reihenfolge.
- Lern-Tab: Zeitstrahl mit Phase 0–3, freien Tagen, Test-Markern und heute; Wochenübersicht; Plan-Versionen.
- Behoben: Planzeilen für heute blieben stehen, wenn der Teil schon anders erledigt war (jetzt „erledigt“). Vergangene Tage in „Tag für Tag“ mit ausreichendem Kontrast.
- Neuer Test `private/tests/lernphase.php` (50 Prüfungen, mit Zufallsfällen).

## Update 17b (Version 43) – Garmin HTTP 406, Statusleiste
- Garmin: Token-Tausch mit `Accept: */*` wie in der Garmin-Anleitung (vorher nur JSON/Binär erlaubt, Garmin antwortete mit 406). Normale Abrufe erlauben jedes Format. Eigene Meldung für 406. Tests: garmin_fehler.php 38/38.
- Statusleiste: Meldet iOS in der Vollbild-App die Höhe 0, obwohl der Inhalt darunter liegt, setzt die App einen Ersatzwert nach Gerätegröße. So deckt die Fläche oben den Text ab, und nichts erscheint verwischt.

## Update 17 (Version 42) – Überschneidungen, Pop-ups, Garmin-Fehler 400
Anleitung: `LIESMICH-UPDATE-17.txt`. Garmin: `docs/GARMIN-FEHLER-400.md`. Design: `docs/DESIGN-AUDIT.md`. Prüfberichte: `docs/layout-audit/`. Tests: `docs/TESTBERICHT-UPDATE17.md`. Keine Datenbank-Änderung (Schema bleibt 18), keine Funktion entfernt.
- Garmin 400: Token-Tausch genau nach Garmin-Anleitung (eine Anfrage, `Authorization: ApiKey`, kein Inhalt). Der Schlüssel wird von unsichtbaren Zeichen gereinigt, Länge und Form werden vor dem Senden geprüft, nach dem Speichern wird zurückgelesen und verglichen. Der Fehler steht in klarem Deutsch mit Details und Garmins Antwort (nie Schlüssel, nie Messwerte). Bei „nicht freigegeben“ werden Datei-Import und Apple-Health-Kurzbefehl angeboten.
- Meldungen: drei feste Formen (Meldung im Inhalt, Toast oben, Sheet für lange Texte). Keine schwebenden Blasen mehr.
- Pop-ups: alle mit Abdunklung, schließen per X, Tippen daneben, Wischen und Escape. Das Sheet weicht der Tastatur aus.
- Feste Ebenen (z-index 0/10/20/30/40/50), kein Blur auf Text, deckende Tab-Leiste und Statusleisten-Fläche.
- Text- und Knopf-Regeln: Silbentrennung statt Buchstaben-Umbruch, Knöpfe schrumpfen nicht, unter 360 px untereinander, 44-px-Tippflächen, Hinweis bei breiten Tabellen.
- Coach-Eingabe auf dem iPad sitzt wieder unten (Ursache: Rest-`transform` der Seiten-Animation).
- Diagramm-Tooltip zeigt Werte mit Einheit, auch wenn der Normalbereich eingeblendet ist.
- Neues Prüfskript `tools/layout-audit` (Playwright, läuft nur auf dem eigenen Rechner, nicht auf dem Server). Ergebnis: vorher 265 Fehler, nachher 0.
- Neue Tests: `private/tests/garmin_fehler.php` (34 Prüfungen).

## Update 16 (Version 41) – im Paket „Update 15 komplett“
Anleitung, Alt/Neu-Tabelle, Abnahmeliste, Grenzen und offene Fragen: `docs/UPDATE15-KOMPLETT.md`. Tests: `docs/TESTBERICHT-UPDATE16.md`. Keine Datenbank-Änderung (Schema bleibt 18).
- Design: Hell und dunkel (automatisch nach iPhone), eine Akzentfarbe, neues Logo und neue App-Icons, 5 Tabs (Heute, Lernen, Training, Körper, Mehr).
- Heute: Wochenleiste, Bereitschaft mit Body Battery, Körperdaten, „Heute ansteht“ mit automatischer Trainings-Erkennung (Garmin, Strava, Lyfta) und Korrektur.
- Training: Heute (Wochenring), Mobility, Plan (Woche/Monat, Verschieben, Konflikte), Läufe (Zeitraum, Vergleich, Lauftyp, Easy-Check, Bestzeiten), Lauf-Zonen (eine Tabelle), Kraft (Unterseiten), Belastung & Erholung (CTL/ATL/TSB), Wochenberichte.
- Körper: Überblick, Training, Erholung, Lernen, Schlaf, Verlauf, Zusammenhänge & Muster, mit Zeitraum, Vergleich, Normalbereich, Tabelle, CSV und Tages-Drilldown.
- Lernen > Fragen: TMSnat-ähnliche Übungsfragen mit Filtern, Kennzahlen und fünf Modi, dazu Melden und Markieren.
- Mehr > Ziele: VO2max ehrlich eingeordnet mit drei Wegen, Körperzusammensetzung, Fußball-Rückrunde mit Phasen, TMSnat-Countdown, Wochenfokus, Regeln des Coaches. Der Coach bekommt die Ziele im Kontext.
- Neue Klassen: Home, TrainToday, TrainStats, RunStats, BodyTheme, NwQuestions, Zielbild. Neue Tests: heute16, training16, fragen16, ziele16.

## Update 15b (Version 40) – Garmin Connect Personal API fest eingebaut
- Die Abfrageliste und die Token-Adresse kommen jetzt aus der eingebauten Beschreibung (`private/data/garmin-personal-api.json`, abgeschrieben von developer.garmin.com). Ein Datei-Upload ist nicht mehr nötig.
- Anmeldung wie in der Garmin-Doku: `POST` mit `Authorization: ApiKey …`.
- Zeitraum im Pfad (`{startDate}/{endDate}`) wird unterstützt.
- Unbekannte Datums-Parameter werden der Reihe nach probiert und gemerkt.
- Garmin-Connect-Feldnamen werden übersetzt. FIT-Dateien werden aus dem ZIP ausgepackt.
- Test: `private/tests/garmin_personal.php` (22 Prüfungen).

## Update 15 (Version 39) – Datenpipeline, Analyse, Läufe, Lauf-Zonen, Kraft, Strava
Anleitung, cron-job.org-Werte, Strava-Einrichtung, Abnahmeliste und Grenzen: `docs/UPDATE15.md`. Pipeline: `PIPELINE-DIAGNOSE.md`. Tests: `docs/TESTBERICHT-UPDATE15.md`.
Datenbank: Schema 18 (9 neue Tabellen), automatisch beim ersten Öffnen nach Sicherung `vor-update15`. Rückweg: `private/sql/rollback18.sql`.
- Garmin-Abruf: jede Abfrage einzeln, gestaffelt, mit Rohdaten, Felderkatalog, FIT-Dateien und Diagnose-Seite.
- Bereitschaft neu: mit Teilbereitschaft (Ausdauer, Kraft, Beweglichkeit), Gewichte lernen ab 8 Wochen, Vorschlag mit Kalender-Entwurf.
- Körper > Zusammenhänge: Korrelationen mit Zeitversatz, nur stabile Muster.
- Training > Läufe, Lauf-Detail, Lauf-Zonen, Kraft. Strava direkt angebunden (nur lesend).
- Heute: Kurz-Check mit Muskelkater, Vorschlag und bis zu 3 Erkenntnisse in der Bereitschaftskarte.

## Update 14 (Version 38) – Garmin-Daten-Explorer, Körper + Statistik vereint, neue Startseite
Anleitung, Abnahmeliste und Grenzen: `docs/UPDATE14.md`. Datenbank: Schema 17 (`d3_insights`), automatisch beim ersten Öffnen.
- **Datenbasis:**
  - Verzeichnis aller 81 Datenarten;
  - erweiterte Garmin-Zuordnung (Tagesverläufe, Laufabschnitte, GPS-Linie);
  - Datenkatalog in Einstellungen > Garmin.
- **Verknüpfungen:**
  - Tageszeitachse;
  - Erholung nach dem Training;
  - Muster (ab 14 Tagen);
  - Belastungssteuerung;
  - Befunde (stündlich per Cron).
- **Körper und Statistik vereint:**
  - Ein Tab mit den Unterseiten Überblick, Alle Werte, Verlauf, Training, Lernen, Ernährung, Muster.
  - Neue Seiten: Detailseite je Wert, Tagesansicht, Rohdaten, erweiterte Aktivitätsseite.
- **Startseite „Heute“:**
  - 7 feste Blöcke in logischer Reihenfolge;
  - „Heute bearbeiten“;
  - Morgen- und Abendtext;
  - Überschneidungen;
  - Datenpunkt;
  - alles zum Eintragen im aufklappbaren Bereich „Eintragen und mehr“.
- **Fehler behoben:**
  - Einstellungs-Unterseiten (z. B. Prioritäten) öffneten nicht;
  - „Schlafschuld“ erschien ohne 14-Tage-Normalwert.

## Update 14 (Version 36) – Design-Korrektur und Komponentensystem
Anleitung: `docs/UPDATE14-DESIGN.md`. Liste aller Funde: `docs/DESIGN-AUDIT.md`. Keine Datenbank-Änderung.
- **Neue Stildatei `design.css`** (gilt für alle Seiten):
  - 8-Punkt-Abstände (`--space-1` bis `--space-6`);
  - Radien 20/12/14/999;
  - Typografie 28/32, 18/24, 15/22, 13/18, Label 12 Mono;
  - hellere Nebentexte;
  - kein Weichzeichner hinter Text, ruhiger Hintergrundverlauf;
  - Tippflächen 44 px.
- **Bausteine in `ui.js`:** Karte, Ring (S/M/L), Kennzahl, Chip, Zeile, Abschnittskopf, Leer-, Fehler- und Ladezustand, Bereitschaftskarte.
- **Heute:**
  - kleinerer Kopf mit Tageswechsel-Segment und Datum-Pop-up;
  - Fußball-Karte mit „Später“ (7 Tage) und „Nie wieder fragen“, echtes Fußball-Symbol;
  - Plan-Karte mit Kategorie, Titel ohne Dauer und einer Dauerangabe (inkl. „+ Rahmen“).
- **Bereitschaft:**
  - Kennzahlen mit Einheit und Vergleich zu deinem Schnitt, Skala mit Schnitt in der Mitte;
  - Statuszeile aus allen Kennzahlen, ohne Widerspruch;
  - „Unvollständig“ ohne Score, wenn Kernwerte fehlen;
  - Erklärung per Tippen;
  - Körper und Heute nutzen dieselbe Berechnung.
- **Tab-Leiste:** 5 gleich breite Spalten, 8 px Rand. Inhalt endet über der Leiste und der Safe-Area.
- **Kleinstes iPhone (320 px):** Karten einspaltig, lange Titel werden getrennt.
- **Fehler behoben:**
  - PHP-Warnung in `NwPlan.php` (Klammerfehler bei `nw_mpp_cal`);
  - Schlaf 6 h 40 gegen 6 h 42;
  - „Du bist 19. etwa 50 Jahre“;
  - Phasenbalken lief über den Rand;
  - Kontrast im hellen Design.
- **Neuer Test `private/tests/bereitschaft.php`:** Property-Test mit 5000 und 3000 Zufallsfällen, plus feste Fälle.

## Update 12+13 (Version 35) – Garmin, Körper, neuer Lern-Tab, Navigation mit „Mehr“
Anleitung: `docs/UPDATE13.md`. Abnahme: `docs/ABNAHME-UPDATE13.md`. Tests: `docs/TESTBERICHT-UPDATE13.md`. Grenzen und offene Fragen: `docs/GRENZEN-UPDATE13.md`.
- Migration 16 (automatische Sicherung „vor-update13“, Rollback `rollback16.sql`):
  - neue Tabellen `d3_garmin_raw`, `d3_garmin_discovery`, `d3_lern_imports`, `d3_lern_extras`, `d3_tag_kennzahlen`;
  - neue Spalten in Karten und Fragen (Import-Herkunft, Label, Stufe). Keine Daten werden gelöscht.
- **Garmin (offizielle Personal API):**
  - Schlüssel verschlüsselt gespeichert, nur maskiert sichtbar, Ablaufwarnung;
  - API-Beschreibung einlesen, Entdeckungslauf („Verbindung testen“), „Jetzt abrufen“;
  - Abruf über den Cron: tagsüber alle 15 min, nachts stündlich, 2 Tage Überlappung, erstes Mal 30 Tage;
  - Sperrdatei, Pause bei 429/5xx (15 min bis 6 h), doppelte Daten werden erkannt;
  - Ampel unter Körper → Datenquellen.
- **Rückfall-Import:** FIT- und CSV-Dateien aus Garmin Connect (Einstellungen → Dateien importieren). Höchstens 15 MB je Datei, nur FIT/CSV.
- **Apple-Health-Kurzbefehl:** Token wird in der App erzeugt (nur als Hash gespeichert, einmal sichtbar). Der alte Token aus `config.php` gilt weiter. Höchstens 60 Aufrufe pro Stunde.
- **Körper (neu):**
  - Bereitschaft 0–100 mit Gründen, Schlafschuld (14 Nächte), Belastung akut/chronisch;
  - Normalwerte (Median 28 Tage, ab 14 Tagen), Fitness-Alter als Spanne mit Rechenweg, Muster Lernen/Schlaf;
  - Datenquellen mit Ampel und Qualitätshinweisen. Alles als Schätzung gekennzeichnet.
- **KI und Gesundheitswerte:** neuer Schalter, Standard **aus**. Aus = Tagesentscheidung und Coach bekommen keine Schlaf-, HRV- oder Pulswerte.
  Die Vorschau zeigt genau, was beim Einschalten gesendet würde.
- **Lernen neu:**
  - Heute, Plan, Karten, Tests, Wissen, Import;
  - Phasenplan: Chemie bis 16.1., übrige Fächer bis 13.3., Üben bis 7.5.; Feiertage Baden-Württemberg; Tagesobergrenze 150 min;
  - Import aus dem Claude-Chat (Schema v1): Prüfung jeder Regel, Vorschau, Ersetzen/Ergänzen, mehrteilig, Rückgängig, Fehlerbericht;
  - Karten-Modi: Umdrehen, Lernen, Schreiben (Tippfehler-Toleranz), Zuordnen, Test, Blitz (60 s), Formeln. Runde fortsetzen nach dem Schließen;
  - Fragen-Wiederholung (1, 3, 7, 14, 30 Tage, nie nach dem 7.5.), 20-Minuten-Test, Sonntagstest, Kurz-Check je Einheit;
  - Wissen: Zielnähe als Schätzung mit Spanne (erst ab 100 Antworten), Serie, 14-Tage-Verlauf, Stufen;
  - Wochenpensum: „geplant x von y Min“, „Automatisch verteilen“ als Vorschlag bis zur Tagesgrenze.
- **Navigation:**
  - iPhone: Heute, Lernen, Training, Körper, Mehr (Kalender, Coach, Statistik, Einstellungen);
  - iPad: Seitenleiste mit allen Bereichen;
  - Heute zeigt höchstens 6 Karten;
  - Profil heißt jetzt Einstellungen und hat neue Seiten (Dateien importieren, Kurzbefehl, KI und Gesundheitswerte).
- **Bedienung:** Tippflächen auf Touch-Geräten mindestens 44 px. Kontrast verbessert (axe). Kalender: richtige Rollen für Bildschirmleser.
- **Selbsttest** rechnet mit festem Datum 17.12.2026 und ist dadurch an jedem Tag grün (215/215).
- **Behoben:**
  - Ingest-Endpunkt ohne Token gab 500 statt 401;
  - Garmin-Link nach dem Umbau;
  - fehlende Formatierung der großen Zahlen.
- **Neue Tests:** `migration.php` (10), `sicherheit.php` (30), `body.php` (50), `garmin.php` (32), `lernimport.php` (30), `lernpool.php` (11), `phasen.php` (16).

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
