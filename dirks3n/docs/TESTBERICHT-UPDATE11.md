# Testbericht und Genauigkeitsbericht Update 11 (Teil a–k)

Stand: Mi, 16.12.2026.

## 1. Selbsttest (in der App: Profil → Sicherung & Selbsttest)

**172 von 172 bestanden.** Er läuft in einer Datenbank-Transaktion, die danach zurückgerollt wird. Deine Daten bleiben unverändert.
Davon sind 47 Prüfungen für die Lernphase Naturwissenschaft (21 aus Teil a–e, 26 neue aus Teil f–k):

| Bereich | Was geprüft wird |
| --- | --- |
| Wiederholung | Abstände je Relevanz exakt (1,2,4,7,12,21 · 1,3,6,11,19,32 · 2,4,9,16,28,45); falsch → morgen; unsicher → halber Abstand |
| Freie Tage | Fällig am 25./26.12. wird auf 27.12. geschoben; Überfälligkeit zählt freie Tage nicht |
| Priorität | überfällig × Relevanz 3:2:1 × Schwäche + Lernziel-Bonus; Relevanz 1 behält mindestens 15 % |
| Übungsfragen | genau 5 Antworten, keine doppelt oder leer, genau eine richtig; ungültige werden verworfen |
| Analyse übernehmen | Lernziele wörtlich mit Operator; Relevanz aus „Hohe Relevanz“/3 Punkten; Lückenprüfung ohne Doppelte; Zuordnung einmal bestätigen |
| Karten | mindestens 3 je Lernziel (auch wenn die KI zu wenige liefert); Doppelte und fast gleiche Karten aussortiert; Buchaufgabe = NACHBAU |
| Zweite Prüfung | falscher Inhalt oder falsche Karte → gemeldet; Übungsfrage nur aktiv, wenn dieselbe Lösung gefunden wird |
| Melden | gemeldete Karten kommen nicht in die Wiederholung; Frage nicht ohne zweite Prüfung freigebbar; bearbeitete Karte wieder aktiv |
| Lernziel-Checkliste | „gelernt“ erst, wenn alle Seiten gelesen **und** jedes Lernziel richtig abgefragt ist |
| Ampel | 85 % grün, 60 % gelb, darunter rot; unsicher zählt halb |
| 20-min-Test | 40/40/20, Lücken aufgefüllt, nichts doppelt |
| Sonntagstest | Länge = Minuten / 1,5; Start aus dem Kalender, Fortsetzen; rote Unterkapitel immer dabei; Rotation 14 Tage |
| Test | Antworten, Abschluss, Ergebnis je Unterkapitel, Reparaturliste, danach gesperrt |
| 30-Tage-Simulation | nie an freien Tagen; Relevanz hoch öfter als niedrig; nach „falsch“ mehr Wiederholungen |

## 2. Genauigkeitstest mit deinen echten Fotos (Bio-Buch S. 10 und 11)

Die beiden Fotos aus dem Chat liegen als Testsammlung in `private/tests/nw_korpus/`, mit den richtigen Antworten in `expected.json`.

**Wichtig, ehrlich:** In der Bauumgebung gab es keinen Zugang zum echten Gemini. Die Fotos liefen deshalb durch die
komplette App-Kette (Upload, Drehen, Verkleinern, Seitenprüfung, 4 Analyse-Schritte, Speichern, Karten, Prüfung),
aber die **Antworten der KI kamen von einer nachgebauten Test-Schnittstelle**. Ergebnis dort: **7 von 7**.
Das beweist, dass die App die Antworten richtig verarbeitet. Es beweist **nicht**, dass das echte Gemini deine Seiten genauso gut liest.

Den echten Test machst du in der App: Lernen → Einstellungen → „Genauigkeitstest der Foto-Analyse“. Er prüft:

1. Seite 10 wird erkannt. Seite 11 darf „unlesbar“ sein, weil die Seitenzahl auf dem Foto nicht zu sehen ist. Die App fragt dann nach.
2. Relevanz „hoch“ (Kapitelauftakt: „Hohe Relevanz“, 3 Punkte).
3. Genau 3 Lernziele, wörtlich:
   „Die Endosymbiontentheorie zu erläutern.“, „Die wichtigsten Unterschiede zwischen eukaryotischen und prokaryotischen Zellen zu benennen.“,
   „Zu verstehen, was die Kennzeichen von Lebewesen sind und weshalb Viren diese nicht erfüllen.“
4. Operatoren: erläutern, benennen, verstehen.
5. Mindestens 3 Karten je Lernziel.
6. Abdeckung mindestens 95 % (das ist eine Schätzung der KI selbst, keine Messung).
7. Analyse vollständig durchgelaufen.

## 3. Gefundene und behobene Fehler beim Bau von Teil f–k

| Fehler | Folge | Behoben |
| --- | --- | --- |
| Handyfotos werden „quer“ gespeichert und tragen nur einen Drehhinweis (EXIF). Beim Verkleinern ging der Hinweis verloren. | Gemini hätte jede Seite um 90° gedreht bekommen, Seitenzahlen wären schlechter lesbar gewesen. Betraf auch die Foto-Analyse aus Update 10. | Fotos werden vor dem Speichern richtig gedreht |
| Test aus dem Kalender gestartet → „Test nicht gefunden“ | Abschluss- und Sonntagstest ließen sich nicht starten | behoben, eigener Selbsttest |
| Upload-Seite nach fertiger Analyse erneut geöffnet → neuer leerer Upload | Unterkapitel zeigte „Fotos nicht bestätigt“ | der fertige Upload wird wieder angezeigt |
| Lernziel mit nur einem Inhalt bekam nur 2 Karten | Regel „mindestens 3 je Lernziel“ verletzt | zusätzliche Lückentext- und Satz-Karten aus dem Buchtext |
| Zwei rote Unterkapitel → nur eins im Sonntagstest | Regel „rote Themen immer dabei“ verletzt | rote Themen werden reihum verteilt, jedes kommt vor |
| Lange Meldungstexte schoben die Seite seitlich | waagerechtes Wischen auf dem iPhone | Umbruch |

## 4. Oberfläche

Geprüft auf 390 px Breite (iPhone), dunkel und hell, ohne seitliches Scrollen und ohne Fehler in der Konsole:
Lernen-Start mit Tages-Checkliste, Unterkapitel (Lernziele, Karten, Übungsfragen), Wiederholen, 20-Minuten-Test
(Karte umdrehen, Übungsfrage mit „unsicher“), Ergebnis, Wissenskarte, Einstellungen mit Genauigkeitstest, Upload, Plan.
Ein Durchlauf von Anfang bis Ende (Fotos hochladen → Analyse → Karten wiederholen → Test → Ergebnis → Wissenskarte) lief automatisch im Browser.

## 5. Nicht getestet

- Das echte Gemini (siehe Abschnitt 2).
- Ein echtes iPhone (nur nachgebildet im Browser).
- Der Cron-Job auf ALL-INKL (lokal nachgestellt).
- Die genauen Gemini-Limits deines Kontos (siehe `docs/limits.md`).
