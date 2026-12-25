# Entscheidungen – Update 12+13

Hier stehen alle Entscheidungen, die ich (Claude) beim Bau getroffen habe, mit Grund.
Neueste Einträge unten. Was du anders willst, sag mir einfach.

## E0 – Bestandsaufnahme (25.12.2026)

**Stand des Codes:** Update 11 Hotfix (Commit 19226db) ist drin und läuft laut dir auf dem Server.
Stabiler Lernplan mit festen Teil-IDs (`d3_nw_parts`), Planversionen (`d3_nw_plan_versions`) und
`NwPlan::check()` mit 8 Prüfungen (das ist `plan_pruefen()` aus dem Auftrag). Datenbank-Version 14.

**Bereiche der App heute:**

| Bereich | Dateien (Frontend) | Aufbau heute |
|---|---|---|
| Heute | heute.js, gewohnheiten.js | Liste aus Karten: Bereitschaft (Ring), Tagesplan, Habits, Ernährung |
| Training | training.js, trainhub.js, verein.js, workouts.js, yoga.js, wochenplan.js | Unterleiste: Heute, Verein, Woche, Plan, Übungen, Verlauf, Mobility |
| Lernen | lernen.js, nw.js, karten.js, lernstat.js, wissen.js, foto.js, einstufung.js | Unterleiste; Naturwissenschaft-Plan (Update 11), Karten, Tests, Wissen, Foto-Upload |
| Kalender | kalender.js | Wochen-/Tagesraster mit Ziehen, Kalender-Planer (Update 9/10) |
| Statistik | statistik.js | Diagramme (Chart.js), Zeiträume |
| Coach | coach.js | Chat mit Gemini |
| Profil/Einstellungen | profil.js, ernaehrung.js | lange Liste mit allen Einstellungen |

Unten 6 Tabs (Heute, Training, Lernen, Kalender, Statistik, Coach), oben Glocke und Profil.
Ein CSS (`app.css`, 1.335 Zeilen), eigene Linien-Icons in `core.js`.

## Entscheidungen

1. **Reihenfolge:** Erst TEIL 1 Schritte a bis d (Design, Rahmen, Heute, Kalender), dann Zwischen-ZIP.
   Danach Garmin-Etappe A0 mit Pause für deine Rückmeldung. *(Deine Antwort vom 25.12.)*
2. **Teil-C-Dateien** (Schema, Beispiel, Projektanweisungen) hast du hochgeladen. Sie liegen unverändert
   in `docs/lern-import/`, das Schema zusätzlich in `private/data/schema/` (für die Prüfung beim Import).
   Das Beispiel wurde mit einem Draft-2020-12-Prüfer getestet: gültig.
3. **Garmin:** Du hast einen Personal-API-Schlüssel. Du trägst ihn später selbst in der App ein,
   nie im Chat. Ich baue die Seite so, dass er nur verschlüsselt gespeichert und danach nur maskiert angezeigt wird.
4. **Schriften (alle OFL, lokal):**
   - Fließtext und Bedienung: **Inter** (war schon da),
   - Kleinbeschriftung in Großbuchstaben: **JetBrains Mono** (Gewicht 500),
   - große Zahlen: **Barlow Condensed** (Gewicht 600, schmal, sehr gut lesbare Ziffern).

   Space Grotesk wird nicht mehr geladen. Nur je ein Schnitt pro Rolle, damit die Seite schnell bleibt.
5. **Symbole:** Lucide (ISC-Lizenz) als eingebettetes SVG-Sprite (ein unsichtbares `<svg>` mit `<symbol>`s,
   Aufruf über `<use>`). Keine zusätzliche Datei-Anfrage, funktioniert offline.
6. **Keine Datenbank-Änderung für das Design:** Farbstil, Hell/Dunkel, Animationen, Dichte und
   Dashboard-Karten speichere ich in der bestehenden Einstellungs-Tabelle (`d3_settings`) und zusätzlich
   im Browser (damit beim Start nichts aufblitzt). Deshalb braucht TEIL 1 keine Migration und kein Rollback.
7. **Alte Farbnamen bleiben als Verweise** (`--bg`, `--surface-1`, `--lime` …) und zeigen auf die neuen Tokens.
   So sieht jeder Bildschirm sofort im neuen Stil aus, auch bevor ich ihn einzeln umbaue. Kein Bildschirm geht dabei kaputt.
8. **Selbsttest in der frischen Testumgebung:** 206/213. Die 7 Fehler sind alle in den alten
   Lernplan-Tests (Update 10/11) und hängen am heutigen Datum: Die Tests rechnen mit Lerntagen ab 17./18.12.,
   die jetzt in der Vergangenheit liegen. Gegenprobe: Mit auf den 17.12.2026 gestellter Uhr laufen alle 213/213. Da TEIL 2 (B) den Lern-Tab
   ohnehin umbaut (Phasen, Wochenpensum), stelle ich diese Tests dort auf ein festes Testdatum um.

## 9. Neue Tabelle für Wasser, Stimmung, Energie und Tageszeile (Migration 15)
Die Vorgabe sagt: Datenbank nur für Einstellungen ändern. Die Karten Wasser, Stimmung/Energie und „Eine Zeile am Tag“ stehen aber im selben Prompt und brauchen einen Speicherort; vorher gab es dafür nichts.
Entscheidung: eine kleine neue Tabelle `d3_day_log` (ein Eintrag je Tag). Bestehende Tabellen werden nicht verändert. Vorher läuft automatisch die Sicherung „vor-update12-design“.
Rückweg: `private/sql/rollback15.sql`. Die Werte gehen nicht an die KI. Leere Felder bleiben leer, es wird nichts geschätzt.
Wasserziel: Standard 2 l, in der Karte änderbar (Einstellung `water_goal_ml`).

## 10. Wiederholung an Wochentagen als `wd:135` (Update 12, Schritt d)
Die Spalte `repeat_rule` ist nur 10 Zeichen lang. Statt sie zu verbreitern (eine weitere Migration), speichern wir Wochentage kompakt: `wd:` plus Ziffern 1–7 (1 = Montag). Das passt immer, auch für alle 7 Tage (`wd:1234567`); 7 Tage werden aber zu `daily`. Alte Regeln (`weekly`, `daily` …) bleiben unverändert.

## 11. Schnelleingabe: erst Regeln, KI nur als Rückfall (Update 12, Schritt d)
Der Satz wird im Browser mit festen Regeln gelesen (sofort, offline, keine Daten nach außen). Nur wenn der Parser unsicher ist (kein Tag, kein Titel oder Sicherheit unter 0,6), geht der eine Satz an Gemini. Die Antwort wird geprüft; einen Tag erfindet sie nie: Fehlt er, öffnet sich das Formular.

## 12. Einstufungstest: „Verlassen“ statt Sackgasse (Update 12, 3b)
Im Test sind Tab-Leiste und Zurück-Geste gesperrt, damit man nicht versehentlich hinausfällt. Damit es trotzdem keine Sackgasse gibt, steht oben ein sichtbares „Verlassen“ mit kurzer Rückfrage. Die Antworten sind gespeichert. Die Zeit läuft weiter wie in der echten Prüfung; anhalten würde den Test verfälschen.
