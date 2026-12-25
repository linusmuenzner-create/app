# dirks3n – Fortschritt (Update 12+13: neues Design, Garmin, Körper, Lern-Tab)

Stand: Fr, 25.12.2026, Version 38 (Update 14 komplett), Schema 17. Anleitung: `docs/UPDATE13.md`. Entscheidungen: `ENTSCHEIDUNGEN.md`. Designsystem: `docs/design-system.md`.

## Update 14 Teil 0: Design-Korrektur
| Etappe | Inhalt | Status |
| --- | --- | --- |
| D1 | Tokens (8-Punkt, Radien, Typografie), ruhiger Hintergrund, kein Blur, Tab-Leiste, Safe-Area | fertig |
| D2 | Bausteine (Ring, Kennzahl, Chip, Zeile, Zustände), Heute-Kopf, Fußball-Karte, Plan-Karte, Bereitschaft-Logik | fertig |
| D3 | Alle Seiten in 4 Größen × Beispiel/leer/Fehler + hell geprüft, `docs/DESIGN-AUDIT.md` | fertig |
| D4 | Vorher/Nachher, Tests (11 Suiten grün), Doku, ZIP | fertig |
| X1 | Datenbasis: Verzeichnis, erweiterte Garmin-Zuordnung, Datenkatalog | fertig |
| X2 | Verknüpfungen: Zeitachse, Erholung, Muster, Belastung, Befunde | fertig |
| X3 | Drilldown, Körper + Statistik vereint, Aktivitätsseite mit GPS-Linie | fertig |
| X4 | Startseite in 7 festen Blöcken, Heute bearbeiten | fertig |
| X5 | Tests (explorer 73/73, Gesamtlauf 215/215), Doku, ZIP | fertig |
| offen | Bericht „Das liefert Garmin wirklich“ | wartet auf deinen Screenshot |

## Update 13: Etappen
| Etappe | Inhalt | Status |
| --- | --- | --- |
| E0 | Bestandsaufnahme, Sicherung, ENTSCHEIDUNGEN.md, Migrationsplan | fertig |
| E1 | Garmin A0: Einstellungen, verschlüsselter Schlüssel, API-Beschreibung, Entdeckungslauf, Mock-Tests | fertig |
| E2 | Lern-Datenmodell, Phasenplan, freie Tage BW, Obergrenze 150 min, Invarianten | fertig |
| E3 | Import aus dem Claude-Chat (Prüfung, Vorschau, Ersetzen/Ergänzen, mehrteilig, Rückgängig, Fehlerbericht) | fertig |
| E4/E5 | Fragenpool, Wiederholung, 20-min-Test, Sonntagstest, Karten-Modi, Wissen/Zielnähe, Lern-Oberfläche | fertig |
| E6 | Garmin-Abruf, FIT/CSV-Import, Kurzbefehl-Token, Tageskennzahlen, Bereitschaft, Fitness-Alter, KI-Freigabe | fertig |
| E7 | Navigation (4 Tabs + Mehr), Körper, Heute max. 6 Karten, Einstellungs-Seiten, Tippflächen | fertig |
| E8 | Tests (Migration, Sicherheit, 342 Bildschirme, axe), Bericht, Anleitungen, ZIP | fertig |

Tests: Selbsttest 215/215 (festes Datum), Migration 10/10, Sicherheit 30/30, Garmin 32/32, Körper 50/50, Import 30/30, Fragenpool 11/11, Phasen 16/16, Plan-Stabilität 31/31, Parser 101/101, Bildschirme 342/342.
Offen: siehe `docs/GRENZEN-UPDATE13.md` (Garmin mit echtem Schlüssel prüfen, Inhaltsverzeichnisse der anderen Untertests, Normwerte prüfen).

## Update 12 (Design): Schritte
| Schritt | Inhalt | Status |
| --- | --- | --- |
| a | Farben/Schriften/Abstände (tokens.css), Lucide-Symbole, Bausteine, Seite /styleguide | fertig |
| b | App-Rahmen: Tab-Leiste (iPhone), einklappbare Seitenleiste (ab 700 px), Seitenwechsel-Animation | fertig |
| c | Heute als Bento-Raster: 18 Karten, an/aus und Reihenfolge („Karten anpassen“), Wasser, Stimmung/Energie, Tageszeile, Serie, Wochenziel, nächster Termin | fertig (Migration 15: Tabelle d3_day_log) |
| d | Kalender neu (Kopf, Schnelleingabe in Sätzen, Raster 6–22 Uhr, Ziehen mit Rückgängig, Erledigt, Wochentags-Serien, Gedanken ausleeren, Gewohnheiten/Woche in Zahlen/Lernpensum) + „Raus kommt man überall“ | fertig (Zwischen-ZIP) |
| e | Lernen | fertig (in Update 13) |
| f–j | Training, Statistik/Coach, Einstellungen, iPad, Tests und Bericht | fertig (in Update 13) |

Tests Schritt d: Parser 101/101 Sätze, Kalender-Bedienung 17/17 (iPad) + 5/5 (iPhone, Touch) + Gedrückthalten/Ziehen, Ausgänge 24/24. Selbsttest: 213/213 bei festem Datum 17.12.2026 (ohne festes Datum 207/213; die 6 Tests hängen vom heutigen Datum ab und bekommen in TEIL B ein festes Datum).

---

# dirks3n – Fortschritt (Update 11: Lernplan stabil und lückenlos, Lern-Tab neu)

Stand: Do, 17.12.2026. Bugbericht: `docs/bugbericht-update11.md`, Testbericht: `docs/testbericht-update11-plan.md`.

## Update 11: Schritte
| Abschnitt | Inhalt | Status |
| --- | --- | --- |
| 1 | Ursachensuche, Bugbericht, ähnliche Fehler | fertig |
| 2 | Feste Teile, Planversionen, nur bei Ereignissen neu planen, Planprüfung (8 Regeln), Vollständigkeit | fertig (Hotfix-ZIP) |
| 4 | Regression, Stabilität, Prüfregeln mit echter Datei, 200 Zufallspläne, Datenerhalt, Sperre, Fehlerfälle | fertig |
| 3 | Lern-Tab neu: Heute / Plan / Karten / Tests / Wissen, Motivation, Wochenring, Meilensteine | als Nächstes |
| 4 | Frontend-Test (Tabs, Filter, Details, offline/online, Service-Worker-Update) | mit Abschnitt 3 |
| 5 | Abnahmeliste iPhone (`docs/abnahme-update11.md`) | mit Abschnitt 3 |

**Realistische Zeit:**
- Der Tab-Umbau (Abschnitt 3) samt Frontend-Test, Abnahmeliste und Komplett-ZIP dauert etwa einen weiteren Arbeitsblock in dieser Sitzung.
- Bis dahin kannst du mit dem Hotfix normal weiterlernen.

---

# Vorher: Update 10, Version 2 (Lernphase bis 13.2.2027)

Stand: Mi, 16.12.2026. Anleitung: `docs/UPDATE10-V2.md`, Testbericht: `docs/TESTBERICHT-UPDATE10-V2.md`, Gemini-Limits: `docs/limits.md`, Änderungen: `CHANGELOG.md`.

## Entscheidungen
- Deine Lernplan-Datei (810 Seiten, 119 Unterkapitel) ist die Grundlage; Einleitungen (S. 7–8) werden übernommen, aber nicht geplant.
- Immer ganze Unterkapitel. Geteilt wird nur über 75 min Grundaufwand (Seiten × Fachfaktor × 4 min), in feste, gespeicherte Teile (seit Update 11; Unterüberschriften kennt die App nicht).
- Reserve: 3 Samstage (9.1., 23.1., 13.2.). Ein Tag darf höchstens 10 min über deiner Zeit liegen, bevor geteilt oder gewarnt wird.
- Gemini: nur kostenloser Tarif, Flash-Lite liest, Flash prüft.

## Schritte (Reihenfolge a–m aus dem Auftrag)
| Teil | Inhalt | Status |
| --- | --- | --- |
| a | Zeitraum 17.12.–13.2., Abschluss 14.2., freie Tage schaltbar, 45/8/6 | fertig |
| b | Reserve-Samstage, Phase-Feld je Fach | fertig |
| c | Import der Datei (phase, lernen:false, seite_bis null, Re-Import ohne Dubletten) | fertig |
| d | Planer: Aufwand, Fach-Reihenfolge, Kalibrierung je Fach, ehrliche Warnung mit neuem Enddatum | fertig |
| e | Wochenpensum in Minuten, Aufschlüsselung, Ampel, Defizit, Übernehmen | fertig |
| f–h | Upload (Limit 28), Analyse, Karten, Wiederholung (aus Update 11) | fertig, angepasst |
| i | Sicherheitsangabe („geraten“ verlängert nicht), Ratekorrektur | fertig |
| j | Sonntagstest über alle Unterkapitel, Rotation, Abdeckung x von y | fertig |
| k | Wissenslandkarte je Fach/Kapitel/Unterkapitel/Lernziel mit Trend | fertig |
| l | Andere Untertests ab 11.1. (25 min, schwächster zuerst, jeder 1x pro Woche) | fertig (einfache Fassung) |
| m | Tests, Bericht, Doku, ZIP | fertig |

Selbsttest: 184/184. Genauigkeitstest mit deinen Fotos S. 10/11: 7/7 (gegen nachgebaute Gemini-Antwort).

## Ehrliche Grenzen
- **Zeitbedarf:** Mit Standardzeiten brauchst du für den Stoff etwa 87 min pro Lerntag, dazu 20 min Test, ab 11.1. noch 25 min Untertest:
  etwa 1 Std 50 bis 11.1., danach etwa 2 Std 15 pro Lerntag. Mit 2 Std an Werktagen ist der Plan knapp und braucht die Reserve.
  Das Wochenpensum zeigt dir das jede Woche genau.
- **Formeln (KaTeX):** noch nicht eingebaut. Formeln in Karten erscheinen als Text (z. B. `c = n/V`).
- **Morgen-Check:** Die App plant morgens wie bisher neu und zeigt Hinweise; ein eigener Morgen-Check mit Tipps zum Tag fehlt noch.
- **Untertest-Block:** nennt Untertest, Strategie und die nächste offene Simulation aus deinem Übungsbuch. Ergebnisse trägst du wie bisher bei der Simulation ein; eine eigene Auswertung pro 25-min-Block gibt es noch nicht.
- **Phase 3 (ab 15.2.):** nur das Phase-Feld je Fach; Gruppen und Planung kommen mit einem späteren Update.
- Die Foto-Analyse ist weiterhin nur gegen eine nachgebaute Gemini-Antwort getestet. Bitte die ersten echten Unterkapitel kontrollieren.

## Realistische Zeit für den Rest
- Formeln (KaTeX, lokal ohne Fremdserver) und Morgen-Check: etwa ein halber Arbeitstag.
- Auswertung der Untertest-Blöcke und Phase-3-Gruppen: mit dem Update für Phase 3 (bis Mitte Februar sinnvoll).
