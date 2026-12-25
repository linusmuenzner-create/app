# Abnahmeliste Update 12+13

Zum Abhaken. Bei jedem Punkt steht, wie du es am iPhone oder iPad prüfst.
Klappt etwas nicht: Bildschirmfoto machen und mir schicken.

## A. Einspielen
- [ ] **Schema 16:** Einstellungen → Sicherung & Selbsttest. Dort steht „Schema 16“.
- [ ] **Sicherung da:** In derselben Liste gibt es eine Sicherung „vor-update13“.
- [ ] **Selbsttest 215/215:** „Selbsttest starten“ tippen, etwa 30 Sekunden warten.
- [ ] **Neue Version geladen:** Unten steht „Körper“ in der Leiste. Wenn nicht: App ganz schließen und neu öffnen (die App lädt Version 35 dann von selbst).
- [ ] **Cron läuft:** Nach 10 Minuten unter Einstellungen → Sicherung & Selbsttest „Cronjob zuletzt“ ansehen. Die Zeit ist höchstens 5 Minuten alt.

## B. Navigation und Design
- [ ] **iPhone-Leiste:** Unten stehen Heute, Lernen, Training, Körper, Mehr.
- [ ] **Mehr:** „Mehr“ öffnet ein Fenster mit Kalender, Coach, Statistik und Einstellungen. Nach unten wischen schließt es.
- [ ] **iPad:** Links eine Seitenleiste mit allen Bereichen. Hochformat und Querformat ansehen. Nichts ragt über den Rand.
- [ ] **iPad geteilt:** Eine zweite App daneben öffnen (Split View). dirks3n zeigt dann die iPhone-Leiste und bleibt bedienbar.
- [ ] **Hell und dunkel:** Einstellungen → Darstellung → Hell, dann Dunkel. Texte sind in beiden gut lesbar.
- [ ] **Raus kommt man überall:** Auf jeder Unterseite oben links „Zurück“. Vom linken Rand nach rechts wischen geht auch zurück.

## C. Heute
- [ ] **Höchstens 6 Karten:** Heute zeigt nicht mehr als 6 Karten. Sind mehr eingeschaltet, steht unten „… weitere Karten ausgeblendet“.
- [ ] **Reihenfolge:** „Karten anpassen“ → eine Karte nach oben ziehen. Sie erscheint danach weiter oben.

## D. Lernen
- [ ] **Heute im Lernen:** Lernen zeigt „Heute dran“, „Bis zum Ziel“, „Fällig“ und die Phasen (Chemie bis 16.1., Rest bis 13.3., Üben bis 7.5.).
- [ ] **Plan:** Lernen → Plan zeigt die Phasen und die Planprüfung (grün = ok).
- [ ] **Wochenpensum:** Lernen → Plan → „Wochenpensum“. Oben steht „geplant x von y Min“. Kein Tag hat mehr als 150 Minuten.
- [ ] **Import (Beispiel):** Die Datei `docs/lern-import/beispiel-lerneinheit.json` in Lernen → Import auswählen.
  Die App zeigt die Vorschau und den Hinweis, dass es nur ein Beispiel ist. Es kommt nicht in deinen Fragenpool.
- [ ] **Import (echt):** Eine echte Einheit aus dem Claude-Chat importieren (Anleitung Abschnitt 3). Danach steht sie in der Liste als „importiert“.
- [ ] **Rückgängig:** Nach dem Import „Rückgängig“ tippen. Die Einheit ist wieder „offen“.
- [ ] **Karten-Modi:** Lernen → Karten → einen Modus starten. Mitten drin die App schließen, neu öffnen, wieder Lernen → Karten.
  Die App bietet „Runde fortsetzen“ an.
- [ ] **Wischen (iPhone):** Im Modus „Umdrehen“ nach rechts wischen = gewusst, nach links = nicht gewusst.
- [ ] **Tastatur (iPad):** Mit Tastatur: Leertaste dreht um, 1/2/3 bewertet.
- [ ] **Schreiben:** Im Modus „Schreiben“ eine Antwort mit kleinem Tippfehler eingeben. Sie zählt als richtig oder „fast richtig“.
- [ ] **Label:** Jede KI-Frage trägt „Übungsfrage (KI, aus Buchseite)“.
- [ ] **20-Minuten-Test:** Lernen → Tests → 20-Minuten-Test. Keine Frage kommt doppelt.
- [ ] **Wissen:** Lernen → Wissen. Vor 100 beantworteten Fragen steht „noch zu wenig Daten“ statt einer erfundenen Zahl.

## E. Körper und Garmin
- [ ] **Schlüssel speichern:** Einstellungen → Garmin → neuen Schlüssel einfügen → Speichern. Danach ist er nur noch verdeckt zu sehen.
- [ ] **Verbindung testen:** „Verbindung testen“ zeigt eine Liste der Datenarten mit Anzahl der Datensätze.
- [ ] **Jetzt abrufen:** „Jetzt abrufen“ meldet „… Werte aus Garmin gespeichert“.
- [ ] **Körper:** Die Bereitschaft zeigt eine Zahl mit Gründen, oder „zu wenig Daten“ mit dem Grund. Nie eine erfundene Zahl.
- [ ] **Ampel:** Körper → Datenquellen zeigt Garmin grün (nach einem erfolgreichen Abruf).
- [ ] **Fitness-Alter:** Zeigt eine Spanne mit „So gerechnet“. Ohne Geburtsjahr im Profil erscheint keine Zahl.
- [ ] **Datei-Import:** Einstellungen → Dateien importieren → eine FIT-Datei aus Garmin Connect. Ein zweites Mal dieselbe Datei: keine doppelten Einträge.
- [ ] **Kurzbefehl-Token:** Einstellungen → Apple-Health-Kurzbefehl → „Token erzeugen“ (später: „Neues Token“). Der Token erscheint genau einmal.
  Seite neu laden: Er ist nicht mehr zu sehen, nur noch die letzten Zeichen.
- [ ] **Kurzbefehl:** Den Token im Kurzbefehl ersetzen und ihn einmal laufen lassen. Ergebnis: „ok“.

## F. Datenschutz
- [ ] **KI aus:** Einstellungen → KI und Gesundheitswerte steht auf „aus“. Darunter steht, was gesendet würde.
- [ ] **Text stimmt:** Dort steht „Standard: aus. Dann bekommen Tagesentscheidung und Coach keine Schlaf-, HRV- oder Pulswerte.“ Darunter der genaue Block, der nur beim Einschalten gesendet würde.
- [ ] **Abgemeldet:** In Safari privat `https://dirks3n.munzner.net/api.php?a=body` öffnen. Ergebnis: „Nicht angemeldet“.
- [ ] **Offline:** Flugmodus an, App öffnen. Die App startet, zeigt aber keine Gesundheitswerte (die werden nie im iPhone gespeichert).
