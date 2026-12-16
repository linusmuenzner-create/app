# Änderungen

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
