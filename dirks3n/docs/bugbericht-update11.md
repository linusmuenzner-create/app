# Bugbericht Update 11: Lernplan zeigte Teile mal so, mal so

Stand: 17.12.2026 · betrifft: Lern-Tab, Lernphase Naturwissenschaft (Plan bis 13.2.)

## 1. Fehlerbild

- Der Plan im Lern-Tab sah nach jedem Öffnen etwas anders aus.
- Beispiel: Bei „Die menschliche Zelle“ (Biologie Kap. 2, S. 9–54) fehlte bei einem geteilten Unterkapitel „Teil 2“. Es stand weder im Plan noch im Kalender, und es gab keinen Hinweis.
- Selbst verschobene Lernblöcke standen zwar im Kalender, aber nicht mehr in der Planansicht.

## 2. Nachgestellt

Ich habe den Fehler mit deiner echten Datei (810 Seiten, 119 Unterkapitel) in einer Testdatenbank nachgestellt (Skript, zurückgerollt):

1. Mo–Fr je 60 min, Sa 90 min. „Enzyme und Zellstoffwechsel“ (S. 41–54) wird in Teil 1 (S. 41–47) und Teil 2 (S. 48–54) geteilt.
2. Teil 1 wird erledigt („Erledigt“-Knopf). Danach wird neu geplant, wie es die App beim nächsten Öffnen macht.
3. Ergebnis vorher: **Teil 2 ist weg.** Es fehlt im Plan und im Kalender, ohne Warnung.

## 3. Ursache: jede vermutete Ursache geprüft

| Vermutete Ursache | Trifft zu? | Befund |
|---|---|---|
| Aufteilung nicht reproduzierbar | **ja (Hauptursache)** | Teile wurden bei jeder Neuplanung neu geschnitten. Wie, hing ab von den Tageszeiten (Median der Tageskapazität), vom heutigen Datum, von der Uhrzeit (nach Fensterende plant er ab morgen) und von der Kalibrierung. |
| Teile ohne feste ID | **ja (Hauptursache)** | Erledigte und verschobene Teile wurden nur über „Unterkapitel + Teilnummer“ erkannt. Nach Teil 1 wurde der Rest neu nummeriert und bekam wieder die **Nummer 1**. Er galt damit als „schon erledigt“ und wurde still weggefiltert. |
| Anzeige rechnet neu | **ja** | Jedes Öffnen des Lern-Tabs rief `ensureFresh()` auf. Das hat an jedem neuen Tag und nach jeder Änderung den ganzen Plan neu verteilt. Deshalb sah der Plan jedes Mal anders aus. |
| Selbst verschobene Blöcke | **ja** | Bei der Neuplanung wurden alle geplanten Planzeilen gelöscht, auch die der verschobenen Blöcke. Der Kalender zeigte sie, die Planansicht nicht. |
| Sortierung / LIMIT / Filter / Zeitzone | teilweise | Sortiert wurde nach „Tag, interne Nummer“, also nach Einfügereihenfolge. Nachträglich ergänzte Zeilen rutschten ans Tagesende. Kein LIMIT, Zeitzone in Ordnung (PHP und Datenbank gleich). |
| Doppelt geplant am Abend | **ja (Nebenbefund)** | Wurde abends geplant (Start = morgen), blieben die heutigen offenen Blöcke stehen, und derselbe Stoff wurde ab morgen noch einmal eingeplant. |
| Import fasst nach Titel zusammen („Grundbegriffe“) | nein | Der Schlüssel ist Fach + Kapitel-Nr. + Unterkapitel-Nr. Gleiche Titel in verschiedenen Kapiteln bleiben getrennt. |
| Re-Import überschreibt | nein | Fortschritt (gelesen bis Seite, Status) bleibt erhalten. Nicht mehr enthaltene Unterkapitel werden nur stillgelegt, nicht gelöscht. |
| Seitenüberlappungen / Lücken | nein | In deiner Datei schließen alle Unterkapitel lückenlos an. Neu prüft die App das bei jeder Planprüfung (Regel 2). |
| Cron gegen Anzeige (gleichzeitig) | möglich | Neuplanung lief in einer Transaktion, aber ohne Sperre. Cron und Öffnen konnten gleichzeitig planen. |
| Service-Worker-Cache | nein | `api.php` wird nie zwischengespeichert. Nur die App-Hülle wird versioniert gespeichert. |

## 4. Fix an der Wurzel

1. **Feste Teile mit fester ID** (neue Tabelle `d3_nw_parts`, entspricht `lern_einheit_teile`):
   - Jedes Unterkapitel wird einmal nach einer festen Regel geschnitten und gespeichert.
   - Regel: Grundaufwand = Seiten × Fachfaktor × 4 min. Bis „Teilen ab“ (Standard 75 min, in den Einstellungen änderbar) bleibt es ganz. Darüber entstehen gleich große Teile nach Seitengrenzen.
   - Die Regel hängt nicht von Tageszeit, Datum, Uhrzeit oder Kalibrierung ab.
   - Bei deiner Datei wird genau 1 von 119 Unterkapiteln geteilt.
   - Neu geschnitten wird nur, wenn sich der Seitenbereich ändert (Import, Seitenende). Die alten Teile bleiben dann mit dem Status „alt“ erhalten.
2. **Der Planer verteilt nur noch gespeicherte Teile**, erkannt über die Teil-ID (`part_id`). Ein halb gelesener Teil bleibt derselbe Teil, der Rest beginnt bei der nächsten Seite.
3. **Stabiler Plan:**
   - Bei einer Neuplanung bleibt die bisherige Zuordnung, solange sie noch passt: jeder offene Teil hat einen gültigen Lerntag, die Reihenfolge stimmt, kein Tag ist über deiner Zeit, kein Reserve-Samstag ist belegt.
   - Komplett neu verteilt wird nur, wenn es nötig ist, oder wenn du auf „Neu verteilen“ tippst.
4. **Neu geplant wird nur bei Ereignissen:**
   - Ereignisse sind Import, Änderung (Einstellungen, freier Tag, Wochenpensum, Kalender), verpasster Tag und „Neu verteilen“.
   - Ein neuer Tag allein ändert nichts mehr. Dann läuft nur die Planprüfung.
5. **Planversionen** (`d3_nw_plan_versions`, entspricht `lernplan_versionen`):
   - Jede Neuplanung speichert Zeitpunkt, Grund, die Zuordnung Teil → Tag und ein Änderungsprotokoll, zum Beispiel „Biologie 2.5 Enzyme (Teil 2/2): 23.12. → 28.12., Grund: verpasster Tag“.
   - Alte Versionen bleiben erhalten.
6. **Verschobene, heute schon geplante und zurückgestellte Blöcke** behalten ihre Planzeile, am Tag, an dem sie wirklich stehen. Am Abend wird nichts mehr doppelt geplant.
7. **Planprüfung mit 8 Regeln** (`NwPlan::check()`). Sie läuft nach jeder Neuplanung, täglich per Cron, beim ersten Öffnen am Tag und über den Knopf „Plan prüfen“:
   1. Jedes Unterkapitel ist genau einmal im Plan (bzw. mit allen offenen Teilen).
   2. Die Teile decken den Seitenbereich lückenlos und ohne Überschneidung ab.
   3. Seitensumme: erledigt + geplant (+ Rückstand + gemeldet) = Import (810).
   4. Nichts an Sonntagen oder freien Tagen, keine Überschneidung mit festen Terminen.
   5. Die Reihenfolge folgt Fach, Kapitel, Unterkapitel und Teil (selbst verschobene Blöcke ausgenommen).
   6. Erledigtes bleibt erledigt.
   7. Die Anzeige stimmt mit der Datenbank (getrennt gerechnet).
   8. Es gibt keine doppelten oder verwaisten Einträge.

   Eindeutige Fehler werden automatisch repariert und protokolliert: fehlender Teil, verwaiste Zeile, Stoff am Sonntag, fehlende Teile. Nicht eindeutige Fehler zeigt die App als deutlichen Hinweis, zum Beispiel wenn Erledigtes zurückfällt.
8. **Sperre:** Es plant immer nur eine Neuplanung gleichzeitig (Datenbank-Sperre). Cron und Öffnen der App können sich nicht mehr überschneiden.
9. **Nichts wird hart gelöscht**, was Ergebnis ist. Erledigtes, Karten, Antworten, Tests und Fotos bleiben. Kaputte Planzeilen bekommen den Status „verwaist“.
   - Ersetzt werden nur noch nicht begonnene, automatisch geplante Zeilen. Ihr Stand ist in der Planversion gespeichert.
10. **Anzeige:**
    - feste Sortierung (Tag, Fach, Kapitel, Unterkapitel, Teil);
    - ruhige Statuszeile mit Details;
    - neue Ansichten „Vollständig“ (Seiten je Fach und Kapitel: Import, Plan, erledigt) und „Änderungen“ (Versionen mit Protokoll).
    - Verpasste Zeilen sind sichtbar markiert („verpasst, neu eingeplant“) statt still zu verschwinden.

## 5. Regressionstest

`private/tests/NwStabil.php`. Er läuft im Selbsttest der App und auf der Kommandozeile mit `php private/tests/stabil.php 200`:

- Teil 1 erledigt: Teil 2 bleibt genau einmal im Plan, die Prüfung ist in Ordnung.
- 3× Laden, tägliche Prüfung und erneute Neuplanung: Die Anzeige bleibt identisch.
- Halb gelesen: Der Rest bleibt derselbe Teil (gleiche ID) ab der nächsten Seite.
- Selbst verschoben: Der Block steht am neuen Tag im Plan, genau einmal.

Ergebnisse stehen in `docs/testbericht-update11-plan.md`.

## 6. Ähnliche Fehler an anderen Stellen gesucht

| Bereich | Befund |
|---|---|
| 20-min-Test (heutiger Stoff) | Las Planzeilen mit „alles außer verpasst“. Neu: nur „geplant/erledigt“, damit stillgelegte Zeilen nicht mitzählen. |
| Tagesstatus (Checkliste) | gleiche Korrektur |
| Sonntagstest / Wissenskarte / Karten | arbeiten auf Unterkapitel- und Lernziel-Ebene, nicht auf Teilnummern. Kein ähnlicher Fehler. |
| Wochenpensum | rechnet bewusst einen ungeteilten Soll-Plan ab heute. Ändert sich täglich, das ist gewollt und so beschriftet. |
| Foto-Upload | nutzt Unterkapitel-ID und Seiten der Planzeile. Bei einem Rest stimmen die Seiten jetzt (Rest ab der nächsten Seite). |
| Fortschritt | wird jetzt täglich gegen die Datenbank geprüft (Regel 7). |
| Verschieben rückgängig | nutzte den Schlüssel „Unterkapitel:Teilnummer“, jetzt die feste Teil-ID. |
| Einstellungen | wurden pro Neuplanung tausendfach neu gelesen. Jetzt gibt es einen Zwischenspeicher je Aufruf, die Neuplanung ist doppelt so schnell. |

**Offen (ehrlich):**
- Bei jeder Neuplanung bekommen die Lernblöcke im Kalender neue interne Nummern, auch wenn sich der Tag nicht ändert. Inhalt und Tag bleiben gleich. Ein Link aus einer älteren Push-Mitteilung kann dann ins Leere führen.
- Der alte TMS-Lernplan außerhalb der Lernphase NW plant weiterhin einmal am Tag neu. Er ist bis 13.2. nicht aktiv.
