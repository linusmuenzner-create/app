# dirks3n – Fortschritt (Update 7, Phase 1)

Stand: Mo, 07.12.2026, abends. Ziel: Einstufungstest am **Mi, 09.12.2026**.

## Entscheidungen
- Test am Mittwoch auf dem **iPhone**, Aufgaben direkt in der App.
- Aufgaben: **von Claude selbst erstellt, TMSnat-nah** (Wunsch von Linus). Label **NACHBAU** (nicht ORIGINAL).
  Jede Aufgabe mit geprüfter Lösung, Erklärung, Thema und Schwierigkeit. Keine KI-Erzeugung zur Laufzeit.
- 90 min, 48 Aufgaben: NW 20 (30 min: 4 Mathe, 5 Physik, 5 Chemie, 6 Bio), MNG 6 (15), QFP 6 (15), DT 6 (15), APS 10 (15).
  Plus 6 Reserveaufgaben für „kenne ich schon“.
- Textverständnis und Fakten lernen: **nicht** am Mittwoch (Zusatztest später).
- Design mit kräftigeren Bereichsfarben: **jetzt**, Claude entscheidet selbst.
- Gruppen starten **automatisch** nacheinander (wie im echten Test). **Eine Aufgabe pro Bildschirm.**
- KI-Erklärknopf und Screenshot-Import: **erst nach Mittwoch** (Phase 2).
- Format-Quelle: Vorbereitungsseiten + Brandenburger Verordnung (tmsnat.org ist aus der Entwicklungsumgebung nicht erreichbar).
  156 gewertete Aufgaben, je Aufgabe 1 Punkt, kein Abzug. Ergebnis: Standardwert + Prozentrang (noch keine offizielle Umrechnungstabelle).

## Schritte
| Nr | Schritt | Status |
| --- | --- | --- |
| 0 | PROGRESS.md, Bereichsfarben | fertig |
| 1 | Zielabfrage mit Prozentziel | fertig |
| 2 | Aufgabenbank + 54 Aufgaben | fertig |
| 3 | Test-Engine (Server-Uhr, Speichern je Antwort, Absturz, offline) | fertig |
| 4 | Auswertung, Export, Fehler-Speicher | fertig |
| 5 | Selbsttest 51/51, Browser-Test iPhone hell/dunkel, Doku, komplette ZIP | fertig |

## Getestet (Entwicklungsumgebung, iPhone-Format 390 × 844)
- Ganzer Durchlauf: Vorbereitung → Reserve-Tausch → Start → Antworten → Neu laden → Zeitablauf (2 Gruppen übersprungen) → Abgabe → Ergebnis.
- Netz weg mitten im Test: Antworten in der Warteschlange, nach Rückkehr gespeichert.
- Alle 54 Aufgaben einzeln: keine Fehler, kein seitliches Überlaufen.
- Export in die Zwischenablage und als JSON.
- Nicht getestet: echtes iPhone/Safari (nur Chromium im iPhone-Format). Deshalb Checkliste in `docs/UPDATE7.md` am Dienstag abarbeiten.

## Bekannte Probleme / Grenzen
- Antwortbuchstaben: C kommt etwas häufiger richtig vor (geordnete Zahlenreihen). Für die Einstufung unkritisch.
- iOS hält den Bildschirm nicht immer wach → Automatische Sperre vor dem Test auf „Nie“.
- Hochrechnung auf 156 ist grob (6–20 Aufgaben pro Gruppe, TV/FL angenommen) – wird mit jedem weiteren Test genauer.

## Als Nächstes (Phase 2, nach Mittwoch)
- Ergebnis besprechen, Lernplan darauf abstimmen.
- Screenshot-Import, KI-Erklärknopf, Lernplan-Import, automatische Tagesplanung, offene Punkte aus Update 6.
- Zusatztest Textverständnis + Fakten lernen.
