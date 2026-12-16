# Update 10, Version 2: Lernphase bis Mitte Februar, Wochenpensum, andere Untertests ab 11.1.

Ersetzt die erste Fassung (16.12. bis 31.1.).

## Zeitplan

- **Neuer Stoff:** Do 17.12.2026 bis Sa 13.2.2027. Montag bis Samstag gibt es neuen Stoff, sonntags nicht.
- **Freie Tage:** 24.12., 25.12., 26.12., 31.12., 1.1. und 6.1. An diesen Tagen gibt es keinen Lernauftrag. Fällige Karten verschieben sich ohne Strafe.
- **Ergebnis:** 45 Lerntage (15 bis 9.1., 30 ab 11.1.), 8 Sonntage mit Sonntagstest, großer Abschlusstest am So 14.2.
- **Reserve-Samstage:** 9.1., 23.1. und 13.2.
  - An diesen Tagen ist kein neuer Stoff geplant, solange deine Zeit reicht.
  - Fällt ein Lerntag aus, rückt der Stoff dorthin.
  - Bleibt ein Reserve-Tag frei, wird er zum Reparatur-Tag für rote und gelbe Lernziele.
- **Andere Untertests ab Mo 11.1.:** An jedem Lerntag 25 Minuten (einstellbar von 15 bis 45). Der schwächste Untertest aus deinem Einstufungstest kommt zuerst, jeder Untertest mindestens einmal pro Woche. Der Plan dafür ist zum ersten Mal am Sonntag, 10.1., zu sehen.
- **Ab 15.2.:** Phase 3. Vorbereitet ist bisher nur das Phase-Feld je Fach, geplant wird dafür noch nichts.

## Einspielen auf ALL-INKL (Schritt für Schritt)

1. **Sicherung anlegen**
   - In der App unter Profil → Sicherung & Selbsttest eine Sicherung anlegen.
   - Zusätzlich im KAS unter Datenbanken → phpMyAdmin → Exportieren die Datenbank herunterladen.
2. **Dateien hochladen**
   - Die ZIP-Datei am Computer entpacken.
   - Mit FileZilla die Ordner `private` und `public` in deinen dirks3n-Ordner hochladen und die vorhandenen Dateien überschreiben.
   - `config.php` ist nicht in der ZIP-Datei, deine Einstellungen bleiben also erhalten.
3. **Datenbank:** Hier musst du nichts von Hand ausführen. Beim nächsten Öffnen der App läuft **Migration 13** automatisch:
   - Vorher legt die App selbst eine Sicherung „vor-wochenpensum“ an.
   - Neu angelegt werden nur Spalten (Unterkapitel-Nr., „lernen“, „Seitenende fehlt“) und eine Tabelle für das Wochenpensum. Gelöscht wird nichts.
   - Start und Ende der Lernphase stellen sich auf 17.12. und 14.2. um, falls du sie nicht selbst geändert hattest. 24.12. und 31.12. werden frei.
   - Rückweg, falls nötig: `private/sql/rollback13.sql` in phpMyAdmin ausführen. Das entfernt nur die neue Tabelle. Die neuen Spalten stören die alte Version nicht.
4. **App neu laden:** Auf dem iPhone die App schließen und wieder öffnen, eventuell zweimal.
   - Unter Profil → Sicherung & Selbsttest sollte jetzt „Schema 13“ stehen.
   - Dort den Selbsttest starten. Erwartet: **184 von 184**.
5. **Deine Lernplan-Datei importieren**
   - Gehe zu Lernen → Lernplan-Import → Datei wählen.
   - Wähle `lernplan-naturwissenschaften.json`. Eine Kopie liegt in der ZIP-Datei unter `private/data/`.
   - Tippe auf „Prüfen und Vorschau“. Erwartet:
     - 810 Seiten und 119 Unterkapitel (Bio 34, Chemie 29, Physik 29, Mathe 27);
     - längstes Unterkapitel: 25 Seiten, also Foto-Limit 28;
     - 4 Einleitungen „nicht zu lernen“.
   - Falls schon Unterkapitel vorhanden sind, schau dir an, wie viele „schon vorhanden“ und wie viele „nicht mehr enthalten“ sind:
     - Zugeordnet wird über Fach, Kapitel-Nr. und Unterkapitel-Nr.
     - Fortschritt, Fotos und Karten der vorhandenen Unterkapitel bleiben.
     - „Nicht mehr enthalten“ wird nur ausgeblendet, nicht gelöscht.
   - Danach auf „Übernehmen und planen“ tippen.
6. **Einstellungen prüfen** unter Lernen → Einstellungen & freie Tage:
   - freie Tage (jeder lässt sich an- und ausschalten, eigene kannst du hinzufügen);
   - letzter Tag mit neuem Stoff (13.2.) und Anzahl Reserve-Samstage (3);
   - Untertest-Anteil (25 min) und Länge des Sonntagstests (60 min);
   - Reparaturzeit je Lernziel (6 min) und Obergrenze pro Woche (120 min), Puffer im Wochenpensum (8 %);
   - Fachfaktoren und Reihenfolge der Fächer, Phase je Fach (nur „NW“ wird jetzt geplant).
7. **Wochenpensum festlegen**
   - Auf der Lernen-Seite die Karte „Wochenpensum“ öffnen und auf „Minuten für die Woche festlegen“ tippen. Mehr dazu im nächsten Abschnitt.

## Wochenpensum: so funktioniert es

Nach jedem Sonntagstest (und auf der Lernen-Seite jederzeit) zeigt die App, wie viele Minuten du in der kommenden Woche brauchst:

| Teil | Rechnung |
|---|---|
| Stoff | Seiten der Woche × deine Minuten pro Seite (anfangs 4, später aus deinen echten Zeiten je Fach) × Fachfaktor × Relevanzfaktor |
| Abschlusstests | 20 min × Lerntage |
| Untertests | ab 11.1.: 25 min × Lerntage |
| Reparatur | (rote + gelbe Lernziele) × 6 min, höchstens 120 min pro Woche |
| Puffer | 8 % der Summe |

Beispiel: Stoff 520 Min, Abschlusstests 120 Min, Untertests 150 Min, Reparatur 60 Min, Puffer 68 Min = 918 Min, etwa 15 Std 18 Min.
Der Sonntagstest ist nicht enthalten, und freie Tage zählen nicht.

- **Vorschlag Mo–Sa:**
  - Für jeden Tag schlägt die App Minuten vor, damit die Unterkapitel ganz hineinpassen.
  - Du änderst die Zahlen. Die Ampel zeigt sofort, ob es reicht (grün), knapp wird (gelb, ab 90 %) oder nicht reicht (rot).
  - Reicht es nicht, zeigt die App, welche Unterkapitel in die nächste Woche rutschen und was das für das Enddatum bedeutet. Zuerst wird dabei der nächste Reserve-Samstag aufgebraucht.
- **Übernehmen:** Die Minuten gelten nur für diese Woche, und der Plan wird neu verteilt.
- **Im Kalender kannst du Blöcke verschieben, länger ziehen oder kürzen.** Der Planer überschreibt das nicht. Er prüft nur und meldet sich, wenn etwas nicht mehr passt.
- **Jeden Tag mindestens 20 min für den Abschlusstest.** Ein Unterkapitel, das an einem Tag nicht ganz passt, kommt an einen längeren Tag. Nur wenn es länger ist als ein normaler Lerntag, wird es auf zwei Tage geteilt (nach Seiten).

## Wenn die Zeit nicht reicht

Die App sagt es ehrlich und ändert nichts heimlich:

1. Zuerst werden die Reserve-Samstage für Stoff genutzt (Hinweis „Das Enddatum hält noch“).
2. Danach dürfen einzelne Tage bis zu 10 min über deiner Zeit liegen (Hinweis „Der Plan ist knapp“).
3. Reicht auch das nicht, teilt die App lange Unterkapitel.
4. Bleibt dann noch Stoff übrig, nennt die Warnung die betroffenen Unterkapitel und ein **neues Enddatum** bei gleicher Tageszeit. Dazu gibt es drei Möglichkeiten:
   - mehr Minuten im Wochenpensum eintragen;
   - einen freien Tag zum Lerntag machen;
   - nur mit deiner Bestätigung: Unterkapitel mit niedriger Relevanz im Kompaktmodus lernen.

## Tests und Wiederholung (geändert)

- **„Richtig, aber geraten“:** Die Karte kommt im gleichen Abstand wieder, der Abstand wird also **nicht** verlängert. Nur „Sicher gewusst“ verlängert ihn. „Falsch“ setzt die Karte zurück.
- **Ratekorrektur:**
  - Bei Übungsfragen (5 Antworten) zieht eine falsche Antwort 1/4 Punkt ab, damit Raten sich nicht lohnt.
  - „Geraten“ zählt halb und wird getrennt angezeigt.
- **Sonntagstest:**
  - Dauert 60 min, etwa 1,5 min pro Frage.
  - Reicht die Zeit, kommt jedes gelernte Unterkapitel vor. Sonst sind rote Unterkapitel immer dabei und die übrigen reihum, jedes spätestens alle 2 Wochen.
  - Am Ende steht „x von y Unterkapiteln“, danach geht es weiter zum Wochenpensum.
- **Wissenslandkarte:**
  - Werte je Fach, Kapitel, Unterkapitel und Lernziel mit Ratekorrektur, Ampel 85/60 und Trend zur Vorwoche.
  - Die Reparaturliste nennt rote und gelbe Lernziele mit Seitenzahl.
- **Großer Abschlusstest:** So 14.2., über den gesamten Stoff.

## Täglicher Ablauf (wie bisher)

1. Die Unterkapitel des Tages im Buch lernen.
2. Die Seiten fotografieren (höchstens 28 Fotos pro Unterkapitel) und auf „Fertig – Seiten prüfen“ tippen.
3. Neue Karten lernen, die Lernziele werden dabei abgefragt.
4. Den 20-Minuten-Abschlusstest machen.
5. Ab 11.1. zusätzlich den Untertest-Block (Übungen aus deinem Übungsbuch, Original).

Ein Tag gilt als geschafft, wenn die Seiten hochgeladen, die Lernziele abgefragt und der Test beendet sind.
