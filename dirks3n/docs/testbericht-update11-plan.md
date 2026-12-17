# Testbericht Update 11: stabiler, lückenloser Lernplan (Hotfix)

Stand: 17.12.2026. Getestet auf einer Testdatenbank (MariaDB) mit deiner echten Lernplan-Datei (810 Seiten, 119 Unterkapitel).
Alle Tests laufen in einer Transaktion und werden danach zurückgerollt.

## Ergebnisse

| Test | Ergebnis |
|---|---|
| Selbsttest der App (alle Bereiche, inkl. neuer Plan-Tests mit 5 Zufallsplänen) | **213/213** in 45 s |
| `php private/tests/stabil.php 200` | **29/29**, davon **200/200 Zufallspläne** in Ordnung, Laufzeit 6,3 min |
| Oberfläche (Chromium, iPhone-Größe 390 × 844, hell und dunkel): Lernen, Details der Prüfung, „Jetzt prüfen“, Ganzer Plan, Vollständig, Änderungen, „Plan prüfen“, Einstellungen | ohne Fehler, kein seitliches Verrutschen |

## Was genau geprüft wird

**Regression (Fehlerbild „Teil 2 fehlt“).**
- Ausgangslage: 60 min pro Werktag, „Teilen ab“ 30 min. Damit wird ein Unterkapitel aus „Die menschliche Zelle“ zweigeteilt.
- Teil 1 erledigt, danach neu geplant: Teil 2 steht genau einmal im Plan, die Prüfung ist in Ordnung.
- 3× Laden, tägliche Prüfung und erneute Neuplanung: Die Anzeige bleibt identisch.
- Halb gelesen: Der Rest bleibt Teil 2 (gleiche ID) ab der nächsten Seite. Das Gelesene ist als erledigt gespeichert.
- Selbst verschoben: Der Block steht am neuen Tag im Plan, genau einmal.

**Stabilität.**
- 10× Laden liefert eine identische Anzeige.
- Neuplanung ist idempotent: gleiche Zuordnung, Änderungsprotokoll leer.
- Öffnen ohne Ereignis und ein neuer Tag allein ändern den Plan nicht.
- Die Teilungsregel liefert 100× das gleiche Ergebnis.

**8 Prüfregeln mit der echten Datei.** Alle 8 sind erfüllt. 810 von 810 Seiten sind eingeplant, die Vollständigkeit je Fach und Kapitel geht auf (Biologie 319, Chemie 207, Physik 135, Mathematik 149).

**Datenerhalt.** Neuplanung, Prüfung, Reparatur und Neuschneiden löschen keine Karten, Antworten, Tests, Fotos, erledigten Einheiten oder erledigten Teile. Jede Neuplanung legt eine neue Version an, alte bleiben.

**Fehlerfälle.**
- Eine gelöschte Planzeile wird erkannt und wieder eingeplant (Status „repariert“, mit Protokoll).
- Ein kaputter Eintrag (Teil existiert nicht) wird als „verwaist“ stillgelegt, nicht gelöscht.
- Fehlende Teile werden nach der festen Regel neu angelegt.
- Stoff an einem Sonntag wird neu verteilt.
- Fällt Erledigtes zurück, erscheint ein deutlicher Hinweis. Die App repariert das nicht still.

**Gleichzeitigkeit.** Hält eine zweite Datenbankverbindung die Plan-Sperre, bricht die Neuplanung sauber ab, und der Plan bleibt unverändert. Danach läuft sie normal.

**Zufallstest (200 Pläne).** Zufällig gewählt wurden:
- Tageszeiten 40–200 min, Samstag 40–240 min;
- „Teilen ab“ 35–130 min;
- ein zusätzlicher freier Tag;
- 0–40 erledigte Unterkapitel, eines halb gelesen;
- Kalibrierung;
- Planungstag zwischen 17.12. und 20.1.;
- ein selbst verschobener Block.

Ergebnis: Alle 8 Regeln sind erfüllt, jede Neuplanung ist idempotent. Bei 125 der 200 Pläne reichte die Zeit nicht bis 13.2. Der Überhang wurde jedes Mal ausdrücklich gemeldet, nichts fiel still weg.

## Gefundene und behobene Fehler beim Testen

1. Der Zufallstest fand Fälle, in denen ein selbst verschobener Block auf einem Sonntag als Fehler galt. Neu: Dein eigenes Verschieben ist erlaubt und wird nur erwähnt. Automatisch landet nie Stoff an einem Sonntag.
2. Ein behaltener Plan konnte Reserve-Samstage weiter belegen, obwohl sie nicht mehr nötig waren. Neu: Dann wird neu verteilt.
3. Die Neuplanung las die Einstellungen etwa 5.700-mal aus der Datenbank. Mit Zwischenspeicher sind es etwa 1.100 Abfragen, die Neuplanung dauert 0,55 s statt 1,1 s.

## Ehrliche Grenzen

- Getestet in einer Testumgebung, nicht auf deinem ALL-INKL-Server und nicht auf deinem iPhone. Bitte die Abnahmeliste durchgehen, sobald sie mit dem Tab-Umbau kommt.
- Der Selbsttest dauert jetzt etwa 45 s. Auf dem Server kann er länger dauern (Grenze 120 s).
- Bei jeder Neuplanung bekommen Lernblöcke neue interne Nummern. Tag und Inhalt bleiben gleich, aber ein Link aus einer älteren Push-Mitteilung kann ins Leere führen.
- Die Teilung richtet sich nach Seitengrenzen. Unterüberschriften kennt die App nicht, weil sie nicht in deiner Datei stehen.
- Der Frontend-Test zu offline/online und zum Service-Worker-Update kommt mit dem Tab-Umbau.
