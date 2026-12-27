# Testbericht Update 16 (im Paket „Update 15 komplett“, Version 41)

Stand 27.12.2026. Getestet lokal mit PHP 8, MariaDB und Chromium (Playwright), mit Testdaten. Ein echtes Garmin-, Strava- oder Lyfta-Konto war nicht dabei.

## Automatische Tests (private/tests)

| Test | Ergebnis | Inhalt |
|---|---|---|
| heute16.php (neu) | 28/28 | Trainings-Erkennung: Garmin und Strava als ein Training, Lyfta-Kraft, zu kurz, falsche Art, 3-Stunden-Fenster, halbe Dauer, keine Doppelzuordnung, Korrekturen, fremde Workouts abgelehnt, Fußball-Termin, Startseite ohne erfundene Werte |
| training16.php (neu) | 35/35 | Lauftyp-Erkennung, Bestzeiten, Easy-Check, Zonen-Anteile, CTL/ATL/TSB, Steigerung, Wochenring, Wochenberichte, Plan mit Konflikten, Pflicht unverändert |
| fragen16.php (neu) | 19/19 | Trefferquote, Filter (Schwierigkeit, Typ, Trefferquote, Unterkapitel, markiert, gemeldet), Fehler-Runde, Schnellrunde ≤ 10, Zeit-Modus 60 s je Frage, leere Runde ehrlich, Melden, schwache Themen, Kennzeichnung „Übungsfrage (KI, aus Buchseite)“ |
| ziele16.php (neu) | 26/26 | Coach-Ehrlichkeit: VO2max 80 = Weltklasse, Wunsch bleibt, drei Wege erreichen 80 nicht in 12 Monaten, fettfreie Masse, Messwarnung, Fußball ohne Datum = keine Phase, Phasen rückwärts und lückenlos, Saison mit Entlastung, ungültige Eingaben abgelehnt, TMSnat-Countdown, Wochenfokus, KI bekommt ohne Freigabe keine Gesundheitswerte, Pflicht-Einheiten unverändert, keine Emojis |
| sicherheit.php (erweitert) | 58/58 | no-store auf allen neuen Gesundheits-Schnittstellen, CSRF auf allen neuen schreibenden Aktionen, keine Schlüssel im Frontend oder in Logs, Service Worker ohne API |
| kern | 57/57 | |
| laeufe | 52/52 | |
| pipeline | 51/51 | |
| explorer | 73/73 | |
| body | 50/50 | |
| garmin | 32/32 | |
| garmin_personal | 22/22 | |
| stabil | 31/31 | |
| lernimport | 30/30 | |
| bereitschaft | 16/16 | |
| phasen | 16/16 | |
| lernpool | 11/11 | |
| migration | 10/10 | |
| run.php | 38/39 | Der eine Fehler war schon vor Update 16 da. Der Test arbeitet mit einem festen Datum (17.12.2026). Ein Plan-Schritt liegt deshalb heute mehr als 4 Wochen „in der Zukunft“ und wird abgelehnt. Das ist ein Problem des Testdatums, nicht der App. |

## Oberfläche (Prüfmatrix)

- **16 Seiten** (Heute, Training mit allen Untertabs, Körper, Schlaf, Zusammenhänge, Lernen, Fragen, Karten, Mehr, Ziele)
- **4 Größen:** 393×852 (iPhone 15), 320×568 (iPhone SE 1), 744×1133 (iPad mini), 1024×1366 (iPad Pro 13)
- **Hell und dunkel:** 128 Durchläufe.

| Prüfung | Ergebnis |
|---|---|
| Seitlicher Überlauf | 0 auf allen Seiten. Behoben: die Tabellen der Ziele-Seite bei 320 px |
| Tippflächen unter 24 px | keine. Die Stern-Taste der Fragenliste ist auf 44 px vergrößert |
| JavaScript-Fehler in der Konsole | keine |
| axe (WCAG 2 A/AA) auf dem iPhone | 0 Fehler, hell und dunkel |
| theme-color | hell `#F2F1ED`, dunkel `#0E0E10`, getrennt per `prefers-color-scheme` |
| Manifest | Icons 192, 512, 1024 und maskable 512 vorhanden. `apple-touch-icon` mit 180 px |
| Service Worker | Version v41. Alle Skripte aus index.html stehen in der App-Hülle. Barlow ist entfernt, weil diese Schrift nicht mehr genutzt wird |

Bei axe waren vorher diese Punkte offen und sind jetzt behoben:
- Vergangene Tage im Plan und auf Heute waren durchsichtig gemacht, das ergab zu wenig Kontrast. Sie sind jetzt grau hinterlegt.
- Gewählte Zeitraum-Chips: zu wenig Kontrast. Sie sind jetzt schwarz bzw. weiß gefüllt.
- Grüne Status-Chips bei Kraft: zu blass. Sie sind jetzt kräftiger.
- Der Link „Alle geprüften Paarungen“ hatte zu wenig Kontrast. Er nutzt jetzt die dunklere Koralle.
- Zwei Tabellen ließen sich nicht mit der Tastatur scrollen. Sie sind jetzt fokussierbar.

## Von Hand durchgespielt

- **Fragen:** Üben, Antwort wählen, Erklärung mit Quelle, Weiter, Auswertung mit falsch beantworteten Fragen. Danach Fehler-Runde.
- **Ziele:** Ziel ändern mit Komma-Eingabe, Rückrundenstart setzen und wieder leeren.
- **Plan:** Einheit verschieben per Blatt, neue Einheit anlegen, Pflicht-Einheit gesperrt.

Screenshots liegen in der ZIP unter `screenshots/update16/`.
