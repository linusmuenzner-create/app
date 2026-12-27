# Pipeline-Diagnose (Update 15, Etappe 1)

Dieses Dokument erklärt, warum Garmin-Daten bisher fehlen konnten, was geändert wurde und wie du selbst prüfst, ob jetzt alles ankommt.

Wichtig vorweg: Ich kann von hier aus nicht mit Garmin sprechen. Alles wurde gegen einen nachgebauten Garmin-Server getestet (`private/tests/pipeline.php`, 49 Prüfungen). Ob dein Konto alle Datenarten freigegeben hat, zeigt erst der Diagnose-Bericht auf deinem Server (siehe unten).

## 1. So läuft ein Wert von der Uhr in die App

1. **Band → Garmin Connect (iPhone):** Das Band schickt per Bluetooth, sobald die Garmin-Connect-App läuft. Ohne diesen Schritt hat auch Garmin keine Daten.
2. **Garmin-Server:** Garmin bereitet Tageszusammenfassung, Schlaf, HRV, Aktivitäten und weitere Daten auf.
3. **Abruf durch dirks3n:** cron-job.org ruft alle 5 Minuten `cron.php` auf. Die App fragt dann bei Garmin nach.
4. **Rohdaten:** Jede Antwort wird zuerst unverändert gespeichert, je Datensatz mit Prüfsumme.
5. **Übersetzung:** Aus den Rohdaten werden Messwerte, Trainings, Tagesverläufe und FIT-Zeitreihen.
6. **Tageswerte:** Die App berechnet Baselines, Bereitschaft und Muster neu.

## 2. Gefundene Ursachen für fehlende Daten

| Nr. | Ursache (vorher) | Folge | Jetzt |
|---|---|---|---|
| 1 | Ein Fehler bei einer Abfrage (z. B. 403 bei Pulse Ox) machte den ganzen Lauf rot und brach ihn ab | Später folgende Abfragen kamen nie dran | Jede Abfrage für sich. Eine gesperrte wird bis zum nächsten Tag übersprungen, die anderen laufen weiter |
| 2 | Feste Reihenfolge mit gemeinsamem Zeitbudget | Abfragen am Ende der Liste bekamen fast nie Zeit | Reihum: Die am längsten nicht abgefragte kommt zuerst dran |
| 3 | Nur 2 Tage rückwärts, keine weiteren Durchgänge | Nachträgliche Korrekturen von Garmin (z. B. Schlaf am Nachmittag ergänzt) gingen verloren | Gestaffelt: alle 5 Min. die letzten 2 Tage, stündlich 3 Tage, nachts 14 Tage, wöchentlich 90 Tage |
| 4 | Einzelabfragen mit ID (Aktivitätsdetails, FIT-Datei) wurden beim Einlesen der Garmin-Beschreibung verworfen | Keine Puls- und Tempo-Kurven, keine GPS-Linie | Werden als Folge-Abfrage je Aktivität behalten und abgerufen |
| 5 | Dateien (FIT) wurden nie geholt | Keine Sekundenwerte für Läufe | FIT wird geholt, außerhalb des Webverzeichnisses gespeichert und mit dem eigenen Parser in `d3_activity_samples` gelesen |
| 6 | Mehrseitige Antworten wurden ignoriert | Nur die erste Seite (z. B. die ersten Aktivitäten) | Alle Seiten werden geholt (bis 25 je Abruf) |
| 7 | Bei einer Antwort mit mehreren Listen wurde nur die erste gelesen | Bei Aktivitätsdetails wurden die Messpunkte als „Aktivitäten“ gelesen | Ein Datensatz bleibt ein Datensatz. Hüllen mit mehreren Listen werden ganz gelesen. Leere Hüllen gelten nicht mehr als Daten |
| 8 | Rohdaten wurden je Tag überschrieben | Ein späterer Teil-Abruf löschte frühere Datensätze desselben Tags | Rohdaten je Datensatz-ID |
| 9 | Nur die ersten 30 Tage beim Start | Kein Verlauf für Baselines und Muster | Verlauf wird rückwärts nachgeladen (bis 2 Jahre oder bis 45 leere Tage), mit Fortschritt |
| 10 | Unbekannte Felder wurden nicht erfasst | Neue Garmin-Werte unbemerkt | Felderkatalog `d3_garmin_fields` mit „Neue Felder entdeckt“, Freigabe als Kennzahl |
| 11 | Mindestabstand 15 Min. | Daten wirkten veraltet | Tagsüber 5 Min., nachts 30 Min. (bestehende eigene Einstellungen bleiben) |
| 12 | Abrufe pro Tag nicht sichtbar | Grenzen bei Garmin nicht erkennbar | Protokoll `d3_garmin_fetch_log` und Balken „Abrufe pro Tag“ mit 429- und 5xx-Fehlern |
| 13 | „Aktualisiert“ zeigte den Zeitpunkt des Abrufs | Sah frisch aus, obwohl das Band seit Stunden nichts geschickt hatte | „Band zuletzt synchronisiert“ aus dem neuesten Messzeitpunkt. Nach mehr als 3 Stunden erscheint ein Hinweis auf „Heute“ |

## 3. Robustheit

- **Abgelaufenes Token:** wird einmal neu getauscht, dann geht der Lauf weiter.
- **429 (zu viele Abrufe) und 5xx (Garmin-Störung):**
  - bis zu drei Versuche mit Wartezeit;
  - danach Pause, eine klare Meldung und Fortsetzung an derselben Stelle.
- **Drei Fehlschläge in Folge:** genau eine Benachrichtigung.
- **Schlüssel läuft ab:** Hinweis 14 Tage und 3 Tage vorher, je einmal.
- **Doppelte Datensätze:** werden zusammengeführt. Geänderte Werte werden überschrieben, nicht doppelt gespeichert.
- **Zeitlimit beim Hosting:** Der Lauf hört rechtzeitig auf und merkt sich die Stelle.
- **Sperrdatei:** Es laufen nie zwei Abrufe gleichzeitig.
- **Sommerzeit:** Datensätze kurz nach Mitternacht zählen zum richtigen Tag.

## 4. Vollständigkeitsmatrix (zum Ausfüllen)

Die Werte trägst du auf deinem Server ab, unter **Einstellungen > Garmin > Vollständigkeit**. Die Seite füllt die Matrix selbst aus. Diese Vorlage dient zum Abgleich mit der Garmin-Connect-App.

| Datenart | In Garmin Connect sichtbar? | App: Tage von 30 | App: Status | Bemerkung |
|---|---|---|---|---|
| Tageszusammenfassung (Schritte, Kalorien) | | | | |
| Schlaf | | | | |
| HRV | | | | |
| Ruhepuls | | | | |
| Stress | | | | |
| Body Battery | | | | |
| Blutsauerstoff | | | | |
| Atemfrequenz | | | | |
| Hauttemperatur | | | | |
| Aktivitäten | | | | |
| Aktivitäten als FIT-Datei | | | | |
| 15-Minuten-Abschnitte | | | | |
| Trainingsbereitschaft | | | | |
| VO2max | | | | |
| Gewicht | | | | |

Die Status bedeuten:
- **Kommt an:** jeden Tag seit Beginn.
- **Teilweise:** Lücken. Die fehlenden Tage stehen darunter, „Jetzt nachladen“ holt sie.
- **Kommt an (nicht täglich):** z. B. Gewicht oder Trainings. Fehlende Tage sind dort normal.
- **Noch nie geliefert:** Garmin hat nichts geschickt. Die App rechnet dafür nichts aus.
- **Von Garmin nicht freigegeben (403):** Diese Datenart ist für deinen Schlüssel gesperrt. Das lässt sich nur im Garmin-Developer-Portal ändern.
- **Keine Abfrage dafür:** In der Garmin-Beschreibung (Swagger-Datei) gibt es keine passende Abfrage.

## 5. So prüfst du es selbst

1. Update einspielen (siehe Anleitung im ZIP) und die App einmal öffnen. Die Migration legt dabei vorher automatisch eine Sicherung an.
2. Unter **Einstellungen > Garmin** auf „Verbindung testen“ tippen.
3. **Einstellungen > Garmin > Vollständigkeit** öffnen.
4. Ganz unten „Bericht erstellen“, dann „Kopieren“ und den Bericht an Claude schicken. Er enthält keinen Schlüssel, kein Token und keine Messwerte.
5. Einen Tag wählen, die Garmin-Connect-App daneben legen und bei Abweichungen „Melden“ tippen.

## 6. Ehrliche Grenzen

- Daten kommen erst an, wenn das Band mit der Garmin-Connect-App synchronisiert hat.
- Abfragen, die nach Hochladezeit statt nach Kalendertag arbeiten, lassen sich für weit zurückliegende Tage nicht immer neu abrufen.
- Welche Datenarten dein Schlüssel abrufen darf, legt Garmin fest. Eine 403 kann die App nicht umgehen.
- Wie viele Abrufe Garmin pro Tag erlaubt, steht nicht in der Beschreibung. Die App zählt mit und bremst bei 429 selbst.
