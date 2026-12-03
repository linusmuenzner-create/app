# Lernen – TMSnat-Vorbereitung (Tab „Lernen“)

Der Lern-Tab plant deine TMSnat-Vorbereitung, sagt dir bei jedem Block genau, was zu tun ist,
wertet ehrlich aus und passt den Plan an. Er arbeitet mit **deinen** Materialien – die App selbst
enthält **keine Aufgaben** und erfindet auch keine.

---

## 1. Das Testformat (Stand der Recherche)

Quelle: offizielles Planungs-PDF auf tms-info.org (Stand 26.06.2026). **Vor dem Test bitte noch
einmal auf tmsnat.org prüfen** – das Format kann sich bis Mai 2027 noch ändern.

| Untertest | Kürzel | Aufgaben | Minuten |
|---|---|---|---|
| Naturwissenschaften (Bio, Chemie, Physik, Mathe) | NW | 40 | 60 |
| Medizinisch-naturwissenschaftliches Grundverständnis | MNG | 20 | 50 |
| Quantitative und formale Probleme | QFP | 20 | 50 |
| Fakten lernen (Einprägen + Abfrage) | FL | 20 | 6 + 7 |
| Textverständnis | TV | 20 | 50 |
| Diagramme und Tabellen | DT | 20 | 50 |
| Arithmetisches Problemlösen | APS | 16 | 25 |
| **Gesamt** | | **156** | **298 netto** (+ 60 min Pause) |

- Erster Termin laut Planung: **8./9. Mai 2027**.
- **Entfallen** gegenüber dem alten TMS: Muster zuordnen, Schlauchfiguren, Konzentriertes und
  sorgfältiges Arbeiten, Figuren lernen. Bücher dazu markiert die App als **„entfällt“**.
- Beim alten TMS gab es **keinen Abzug für falsche Antworten**. Deshalb: nie eine Aufgabe leer lassen.
- **Normtabellen** (Umrechnung in einen Testwert) gibt es erst nach dem ersten Termin. Die Prognose
  rechnet deshalb in **„richtige Aufgaben von 156“**.

## 2. Quellen und Labels

Jede Quelle trägt ein Label, das überall in der App angezeigt wird:

- **Original (offiziell)** – echte Aufgaben der Testmacher:
  - Lernplattform 1 (NW-Altfragen, APS-Beispiele)
  - Lernplattform 2 / ITB (MNG, QFP, TV, DT, FL)
  - tms-info.org-Beispiele
  - Hogrefe „Originalversion“ I–III
- **Nachbau (testnah)** – Übungsmaterial anderer Anbieter, z. B. MedGurus Bücher, E-Learning,
  Kompendium-Plus, Probetests, Simulation, Vorlesungen und Tutorien.

Die Liste ist eine **Datenbank-Tabelle** (`d3_study_sources`). Du pflegst sie unter
**Lernen → Quellen & Material**: hinzufügen, umbenennen, Link ändern, deaktivieren.

Offizielle Links zur Vorbereitung:
- <https://www.tmsnat.org> und <https://testaufsichten.tmsnat.org/info/vorbereitung/training>
  (die Links zu den Lernplattformen waren bei der Recherche noch Platzhalter – bitte dort prüfen)
- <https://www.tms-info.org>

**Warnung „zu viel Nachbau“:** Stammen in den letzten 4 Wochen weniger als 30 % deiner Aufgaben aus
Originalen, zeigt die App einen Hinweis. Fehlen für einen Untertest freie Originale, steht das ebenfalls dort. Nachbau-Ergebnisse werden in Tests **getrennt** ausgewertet und zählen in
der Prognose schwächer (0,6 statt 1,0).

## 3. Urheberrecht – was die App speichert und was nicht

- **Nur Struktur**: Kapitel- und Modulnamen, Aufgabenset-Namen, Anzahl Aufgaben, Minuten, Status.
  **Keine Aufgabentexte, keine Lösungen, keine Bilder** aus MedGurus- oder TMS-Material.
- **Kein Scraping, kein automatisches Einloggen** bei MedGurus oder anderen Plattformen.
- Lösungsschlüssel tippst du beim Test ein. Die App gleicht ab und **speichert den Schlüssel nicht**,
  nur „richtig/falsch“ pro Aufgabennummer.
- **An Gemini gehen nur Zahlen, Untertest-Kürzel, Themen-/Kapitelnamen und kurze Zusammenfassungen**,
  z. B. „NW 62 %, Ursache Zeit“. Keine Namen, keine Inhalte.
- **Inhaltsverzeichnis-Fotos** gehen nur an die KI, wenn du das unter **Profil → KI → Fotos** freigibst.
  Die KI liest dann nur die Kapitelnamen. Du prüfst die Liste vor dem Speichern.
- MedGurus-AGB 6.2 verbietet die Weitergabe von Inhalten an Dritte. Deshalb verlassen nie Inhalte deinen Server.

## 4. Material eintragen (einmalig, ca. 15 Minuten)

Gehe zu **Lernen → Quellen & Material**. Bei der Quelle tippst du **„Liste einfügen“** und gibst eine Zeile
pro Eintrag ein:

```
Titel | Untertest | Aufgaben | Minuten
Altfragen Naturwissenschaften 2025 | NW | 80
Beispiele Textverständnis | TV | 18
Kapitel 3 Genetik | NW
Muster zuordnen | ALT
```

- Untertest-Kürzel: NW, MNG, QFP, FL, TV, DT, APS. **ALT** steht für „entfällt im TMSnat“.
- Mit Aufgabenzahl → „Aufgabenset“. Die App vergibt daraus feste Nummern, z. B. „Aufgaben 33–44“,
  und **nie doppelt**.
- Ohne Zahl → „Kapitel“ (Stoff zum Erarbeiten und Wiederholen).
- **Für die 3 Probedurchläufe** reserviert die App Originale zuerst: Quellen mit dem Häkchen
  „Für Probedurchläufe reservieren“ (z. B. Originalversion I–III) ganz, von den anderen höchstens 60 %.

## 5. Einrichtung, Einstufung, Tests

1. **Einrichtung** (Chat, 6 Fragen):
   - Testtermin, Ziel (richtige von 156) und Uni
   - Startdatum
   - Stunden pro Woche und Zeitfenster
   - Materialien
   - Selbsteinschätzung je Untertest

   Danach siehst du, wie gut deine Materialien zum TMSnat passen. Lücken werden mit offiziellen
   Quellen benannt.
2. **Einstufungstest** (~2,5 h, auch an 2 Tagen möglich): nur Originale. Die App nennt die genauen
   Aufgaben (Quelle + Nummern), gibt einen Timer pro Untertest und einen Antwortbogen A–E. Danach gibst
   du den Lösungsschlüssel ein oder markierst richtig/falsch. Bei falschen Antworten wählst du die
   Ursache: Wissen, Zeit, Flüchtigkeit oder Taktik.
3. **Kurztest alle 2 Wochen** (90 min, samstags im Plan), nur Originale. Fehlen welche, steht dort
   „nur Nachbau verfügbar“ und das Ergebnis wird getrennt gewertet.
4. **3 Probedurchläufe** (298 min, volles Format) in den letzten 3 Wochen.

## 6. Lernplan

- **Rückwärts geplant** vom Testtermin. Phasen:
  - Einstieg
  - Aufbau
  - Prüfungsnah
  - Endspurt (die letzten 3 Wochen)
  - alle 6 Wochen eine leichtere Puffer-Woche
- Eine Gemini-Anfrage pro Woche plant die Blöcke. Ist die KI nicht erreichbar, plant die App mit festen Regeln.
- **Lernprinzipien:**
  - aktives Abrufen statt Lesen
  - Mischen der Untertests
  - Zeitdruck mit Zielzeit pro Aufgabe
  - verteilte Wiederholung (1, 3, 7, 14, 30 Tage)
  - Fehleranalyse
  - Extra-Block, wenn derselbe Fehler 2× auftritt
  - tägliches Minimum
- **Gesundheit:** Bei schlechtem Schlaf, niedriger Bereitschaft oder Infekt wird der Tag leichter
  (Wiederholung statt neuer Stoff) oder verschoben. Die App nennt immer den Grund.
- Lernblöcke stehen im **Kalender** (lila, „Lernplan“) und als Gewohnheit „Lernen“ auf der Startseite.
- Viel Lernen an einem Tag (≥ 150 min oder ein Test) → das Training wird höchstens „mittel“.

## 7. Nach jedem Block

„Ergebnis“ antippen und Folgendes eintragen:
- Richtige von Gesamt
- Minuten
- Sicherheit 1–5
- Hauptursache der Fehler
- was unklar war

Daraus werden die Wiederholungen, das Fehler-Log, die Lernkraft und die Prognose berechnet.

## 8. Prognose – ehrlich

- Die Spanne (z. B. **115–138 von 156**) ist ein 80-%-Bereich. Je mehr Original-Tests du machst, desto enger wird sie.
- Ampel:
  - **Auf Kurs** – auch das untere Ende erreicht dein Ziel
  - **Gefährdet** – das Ziel liegt in der Spanne
  - **Außer Kurs** – das Ziel liegt über der Spanne

  Bei „gefährdet“ oder „außer Kurs“ nennt die App einen konkreten Plan B.
- „Pkt/h“ zeigt, wo eine weitere Lernstunde voraussichtlich die meisten Punkte bringt.
- Vor dem ersten Test beruht die Prognose nur auf deiner Selbsteinschätzung. Das steht dann dabei.

## 9. Sonntags-Planung (für die ganze App)

Sonntags ab 17 Uhr kommt eine Erinnerung, außerdem steht ein Banner auf der Startseite. Unter **Woche planen**:

1. Termine frei eintippen, z. B. „Di 19 Uhr Training, Mi 16 Uhr Zahnarzt“. Die KI erkennt sie (1 Anfrage).
   Bei Unklarem fragt sie nach.
2. Lernstunden festlegen.
3. Vorschau pro Tag ansehen: Termine, Lernblöcke, Trainingsrichtung, Yoga, Gewohnheiten.
4. **Bestätigen** → alles steht im Kalender.

Das konkrete Training entscheidet die KI weiterhin jeden Morgen nach Schlaf und HRV. Spätere Änderungen
gehen über den Coach-Chat, z. B. „Verschieb den Lernblock von Dienstag auf Mittwoch“. Der Coach zeigt
dann Alt und Neu und wartet auf deine Bestätigung.
