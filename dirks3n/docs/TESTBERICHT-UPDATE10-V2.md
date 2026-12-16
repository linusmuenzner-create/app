# Testbericht Update 10, Version 2

Stand: 16.12.2026. Testumgebung: PHP 8, MariaDB, Testdatenbank mit deiner Lernplan-Datei; Gemini nachgebaut (keine echten Anfragen).

## Selbsttest: 184 von 184
Der Selbsttest läuft in einer Transaktion und setzt alles zurück. Neu bzw. geändert für Version 2 (Teil 11 des Auftrags):

| Prüfung | Ergebnis |
|---|---|
| 59 Kalendertage, 8 Sonntage (20.12., 27.12., 3.1., 10.1., 17.1., 24.1., 31.1., 7.2.), 6 freie Tage → 45 Lerntage, 15 bis 9.1. + 30 ab 11.1. | ok |
| Freie Tage an/aus, eigener freier Tag (46 / 44 / 45) | ok |
| 3 Reserve-Samstage, einer je Drittel (9.1., 23.1., 13.2.) | ok |
| Import der Datei: 810 Seiten, 119 Unterkapitel, längstes 25, 4 Einleitungen nicht geplant | ok |
| Erneuter Import: Fortschritt bleibt, keine Dubletten | ok |
| JSON-Fachobjekt, lernen:false, seite_bis null, Meldung mit Fach › Kapitel › Unterkapitel | ok |
| Foto-Limit 25 + 3 = 28 | ok |
| Planer: Summe im Plan = 810 Seiten, Reihenfolge, keine zerrissenen Unterkapitel | ok |
| Kein Stoff an Sonntagen, freien Tagen, 14.2.; 8 Sonntagstests à 60 min; Abschluss 14.2. | ok |
| Kein Tag über deiner Zeit, 45 Abschlusstests mit 20 min, Test nach dem Lernen | ok |
| Untertests nur ab 11.1., 30 Blöcke, jeder Untertest einmal pro Woche | ok |
| Reserve-Samstage frei, wenn die Zeit reicht (Reparatur-Blöcke) | ok |
| Selbst verlängerter Kalenderblock bleibt, Unterkapitel nicht doppelt | ok |
| Verpasster Tag → Neuverteilung ab dem nächsten Tag, 810 / 810 Seiten | ok |
| Zu wenig Zeit (75 min/Tag) → Warnung mit neuem Enddatum (17.5.2027) und Optionen, nichts fällt still weg | ok |
| Pensum-Beispiel: 520 + 120 + 150 + 60 + 68 = 918 Min (15 Std 18 Min) | ok |
| Freie Tage zählen nicht (Woche 21.12.: 3 Lerntage), Untertests erst ab 11.1., Reparatur gedeckelt | ok |
| Defizit: 318 min, 4 Unterkapitel rutschen; genug Zeit = grün | ok |
| Kalibrierung: gleitender Mittelwert, Ausreißer gekappt | ok |
| „Geraten“ verlängert nicht, „sicher“ verlängert, „falsch“ setzt zurück | ok |
| Ratekorrektur MC: 2 richtig, 2 falsch → 38 % | ok |
| 30-Tage-Simulation: nie an freien Tagen, R3 öfter als R1, nach „falsch“ mehr | ok |
| Sonntagstest: alle gelernten Unterkapitel, rote immer, Rotation 14 Tage, Abdeckung x von y | ok |
| Wissenslandkarte: Trend zur Vorwoche, Werte je Fach und Kapitel | ok |

## Oberfläche
- Alle Lernen-Seiten (Übersicht, Wochenpensum, Einstellungen, Plan, Import, Wissenslandkarte, Wiederholen, Kurztest, Unterkapitel, Kalender)
  in hell und dunkel auf iPhone-Breite (390 px): keine Fehler in der Konsole, kein seitliches Verschieben.
- Wochenpensum durchgespielt: Minuten ändern → Ampel und Defizit ändern sich sofort, „Vorschlag übernehmen“, „Übernehmen“ verteilt neu.
- Foto-Upload mit den neuen Unterkapitel-Grenzen: Limit 28 wird angezeigt.

## Genauigkeitstest (Fotos Bio S. 10/11): 7 von 7
Seite 10 erkannt, Relevanz hoch, 3 Lernziele wörtlich, Operatoren, mindestens 3 Karten je Lernziel, Abdeckung ≥ 95 %, Analyse vollständig.
Ehrlich: gegen eine nachgebaute Gemini-Antwort. Mit echtem Gemini bitte einmal in den Einstellungen „Test jetzt laufen lassen“.

## Nicht getestet
- Echte Gemini-Antworten und Gemini-Limits im Betrieb.
- Verhalten auf deinem Server (ALL-INKL) – der Selbsttest dort zeigt, ob alles passt.
