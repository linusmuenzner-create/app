# Update 14 – Garmin-Daten-Explorer und neue Startseite (Version 38)

Datenbank: Schema 17 (neue Tabelle `d3_insights`). Wird beim ersten Öffnen automatisch angelegt,
vorher legt die App selbst eine Sicherung `vor-update14` an. Rückweg: `private/sql/rollback17.sql`.

## Was umgesetzt ist

### Etappe 1 – Datenbasis
- Ein Verzeichnis aller 81 Datenarten (`Metrics.php`). Für jede Datenart ist hinterlegt: Name, Einheit, Gruppe, Erklärung, „besser wenn höher/niedriger“, Diagrammart, Einfluss auf andere Werte.
- Erweiterte Garmin-Zuordnung: Tagesverläufe für Puls, Stress, Body Battery, SpO2, Atmung, HRV und Schritte sowie bei Läufen die Abschnitte, Runden und die GPS-Linie.
- Datenkatalog: Einstellungen > Garmin > Datenkatalog. Er zeigt je Datenart, ob sie ankommt, seit wann, an wie vielen Tagen und aus welcher Quelle.

### Etappe 2 – Verknüpfungen
- Tageszeitachse mit 11 Spuren: Puls, Stress, Body Battery, Schritte, Schlaf, Training, Kraft, Yoga, Lernen, Mahlzeiten, Notiz.
- Erholung nach jedem Training: Body Battery vorher und nachher, Ruhepuls und HRV in der Nacht danach.
- Muster wie „Schlaf und Stress“ oder „Schlaf und Lernen“. Sie erscheinen erst ab 14 gemeinsamen Tagen und mit dem Satz „kein Beweis für Ursache und Wirkung“.
- Belastungssteuerung: Verhältnis akut/chronisch, Wochenrampe, Pulszonen der letzten 7 und 28 Tage, harte Tage in Folge.
- Befunde, zum Beispiel: Ruhepuls erhöht, HRV niedrig, Schlafschuld, Stress, Gewicht, SpO2, Hauttemperatur.
  - Befunde gibt es erst ab 14 Tagen Normalwert.
  - Hält ein Befund 7 Tage oder länger an, erscheint der Satz „Wenn das anhält, sprich mit einer Ärztin oder einem Arzt“.

### Etappe 3 – Drilldown („Körper und Statistik“ sind jetzt ein Bereich)
- Der Tab **Körper** hat jetzt diese Unterseiten: Überblick, Alle Werte, Verlauf, Training, Lernen, Ernährung, Muster.
  - Der alte Tab „Statistik“ ist in Körper aufgegangen. Alte Links leiten weiter.
- **Alle Werte**:
  - Suche;
  - Filter „Heute auffällig“, „Angeheftet“ und „Mit Daten“;
  - Werte mit dem Stern anheften (bis zu 12);
  - gespeicherte Vergleichsansichten.
- **Detailseite eines Werts**:
  - Zeiträume Tag, Woche, Monat, 3 Monate, Jahr und Alles;
  - Normalbereich als grünes Band;
  - Schnitt, Tiefster und Höchster Wert;
  - Vergleich mit dem Zeitraum davor;
  - „Was bedeutet das?“ sowie „Beeinflusst von“ und „Beeinflusst“;
  - Liste der Tage;
  - CSV-Download;
  - Vergleich mit einem zweiten Wert auf zweiter Achse, den du als Ansicht speichern kannst.
- **Diagramme**:
  - Tippen zeigt den Wert;
  - Zoom mit + / − oder zwei Fingern;
  - Doppeltippen setzt zurück;
  - die Tabellenansicht zeigt die Zahlen.
- **Tagesansicht**:
  - Zeitachse mit Fenster (ganzer Tag oder 6-Stunden-Abschnitte);
  - alle Werte des Tages mit Quelle;
  - Rohdaten von Garmin als JSON zum Nachprüfen.
- **Aktivitätsseite** (Training > Lauf):
  - GPS-Linie ohne Karte (Grün = Start, Rot = Ziel);
  - Puls- und Tempoverlauf;
  - Pulszonen;
  - Garmin-Werte;
  - Erholung danach;
  - ähnliche Läufe der letzten 180 Tage.
- Zurück überall per Zurück-Pfeil, Escape oder Wischen. Jede Seite hat eine eigene Adresse und lässt sich direkt öffnen.

### Etappe 4 – Startseite „Heute“ in fester, logischer Reihenfolge
1. **Kopf**:
   - Datum und Gruß;
   - Datenpunkt grün, gelb oder rot mit „Daten vor X Min.“;
   - Tageswechsel.
   - Hinweise stehen nur hier, wenn du etwas tun musst.
2. **Zustand**:
   - Bereitschaft mit Erklärung;
   - darunter 3 wählbare Kennzahlen, anfangs Schlaf, Body Battery und HRV.
   - Morgens steht „So startest du in den Tag“, abends „So war dein Tag bisher“.
3. **Heute dran**:
   - Termine, Lernblöcke und erledigte Trainings nach Uhrzeit;
   - eine rote Linie markiert „Jetzt“;
   - der nächste Punkt ist hervorgehoben;
   - Überschneidungen sind gelb markiert;
   - Schnellknöpfe.
4. **Training heute**:
   - Empfehlung „Wie geplant“, „Reduzieren“ oder „Erholung“, darunter der Plan.
   - Pflichteinheiten aus dem Vereinsplan bleiben unverändert, es gibt nur einen Hinweis.
5. **Lernen heute**.
6. **Auffälligkeiten**: höchstens 3. Gibt es keine, fehlt die Karte.
7. **Wochenüberblick**: 7 Balken, die Kennzahl ist wählbar.
- Darunter: aufklappbar **„Eintragen und mehr“** mit Wasser, Stimmung, Gewohnheiten, Ernährung, Yoga, Terminen, Zielen.
- **Heute bearbeiten**: Die Blöcke 5 bis 7 lassen sich ausblenden. Die Mini-Kennzahlen und die Wochen-Kennzahl sind wählbar. Die Blöcke 1 bis 4 bleiben immer.
- Ohne Garmin steht „Garmin nicht verbunden“ mit einem Knopf zum Verbinden. Bei fehlenden Kernwerten steht „Unvollständig: … fehlt heute“.
- Alles kommt mit einem einzigen Serveraufruf. Bis die Daten da sind, zeigt die Seite graue Platzhalter.

## Was nicht umgesetzt ist (mit Grund)
- **Karte unter der GPS-Linie**: Das hast du so gewählt (keine fremden Kartendienste, keine Ortsdaten nach außen).
- **Bericht „Das liefert Garmin wirklich“ mit deinen echten Daten**: Dafür fehlt noch dein Screenshot von Einstellungen > Garmin > „Verbindung testen“. Bis dahin stützt sich der Datenkatalog nur auf die Testdaten.
- **KI-Auswertung der neuen Werte**: Gemini sieht weiterhin nur zusammengefasste Werte und nur, wenn der Schalter „KI darf meine Gesundheitskennzahlen sehen“ an ist.
- **Zyklus-Daten**: Sie sind vorbereitet (Schalter in Alle Werte), aber standardmäßig aus.

## Abnahmeliste (bitte auf iPhone und iPad abhaken)
- [ ] App öffnen und einmal nach unten ziehen. In der Tab-Leiste gibt es kein „Statistik“ mehr, unten auf Heute steht „Heute bearbeiten“.
- [ ] Heute: Reihenfolge Kopf, Zustand, Heute dran, Training, Lernen, (Auffälligkeiten), Woche.
- [ ] Heute: Der Datenpunkt neben „Daten vor …“ ist grün, wenn Garmin in den letzten 2 Stunden geliefert hat.
- [ ] Heute bearbeiten: Wochenüberblick aus und wieder an. Eine Mini-Kennzahl tauschen. Nach dem Speichern ist es sofort sichtbar.
- [ ] Heute: „Eintragen und mehr“ aufklappen und ein Glas Wasser eintragen. Die Seite merkt sich, ob der Bereich offen ist.
- [ ] Körper > Alle Werte: HRV suchen, Stern antippen. Der Wert erscheint im Überblick unter „Angeheftet“.
- [ ] HRV öffnen, „3 Monate“ wählen, mit „Schlafdauer“ vergleichen, „Als Ansicht speichern“.
- [ ] Im Diagramm zoomen und doppelt tippen. Danach „Tabelle“ und CSV herunterladen.
- [ ] Einen Tag aus der Liste öffnen. Die Zeitachse antippen zeigt die Uhrzeit und die Werte. „Rohdaten“ öffnet das JSON.
- [ ] Training > einen Garmin-Lauf öffnen. Dort sollten die GPS-Linie, die Kilometer, die Pulszonen, „Erholung danach“ und „Ähnliche Aktivitäten“ zu sehen sein.
- [ ] Zurück-Wischen vom linken Rand funktioniert auf allen neuen Seiten.
- [ ] Einstellungen > Garmin > Datenkatalog öffnet sich.

## Grenzen (ehrlich)
- Normalbereich, Auffälligkeiten und Befunde gibt es erst ab 14 Tagen mit Daten. Vorher steht dort ein erklärender Text.
- Tagessummen wie Schritte oder Kalorien werden nie als „auffällig“ markiert. Sie sind tagsüber noch nicht fertig.
- Muster zeigen nur, dass zwei Werte zusammen auftreten. Das beweist nicht, dass das eine das andere verursacht.
- Die Empfehlung „Training heute“ ist eine einfache Regel aus der Bereitschaft (ab 70: wie geplant, ab 50: reduzieren, darunter: Erholung). Sie ersetzt kein Körpergefühl und keine ärztliche Beratung.
- Die GPS-Linie ist eine vereinfachte Form der Strecke und keine Karte.
- Was Garmin nicht liefert, bleibt leer. Die App erfindet keine Werte.
