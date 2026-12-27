# Update 15 – Datenpipeline und Analyse (Version 40)

Datenbank: Schema 18. Die App legt die neuen Tabellen beim ersten Öffnen selbst an. Vorher erstellt sie automatisch eine Sicherung mit dem Namen `vor-update15` in `private/backups/`.
Rückweg: `private/sql/rollback18.sql`. Das Skript löscht nur die neuen Tabellen. Alle alten Daten bleiben.

Zu Etappe 1 (Pipeline) gibt es ein eigenes Dokument: `PIPELINE-DIAGNOSE.md` im Hauptordner.

---

## 1. Was neu ist, ganz einfach erklärt

| Wo in der App | Was du dort siehst |
|---|---|
| **Heute** | Bereitschaft mit Teilwerten (Ausdauer, Kraft, Beweglichkeit), den Trainingsvorschlag mit Begründung (annehmen oder ablehnen), den Plan mit Jetzt-Markierung, den Band-Status und bis zu 3 Erkenntnisse aus deinen Daten. Der Kurz-Check fragt jetzt auch nach Muskelkater. |
| **Training > Bereitschaft** | Woraus die Zahl entsteht: jede Eingabe mit deinem Normalwert, Punkten und Gewicht, dazu Verlauf, Tabelle und CSV. Außerdem die Gewichte, die die App ab 8 Wochen Daten vorsichtig an dich anpasst. |
| **Training > Läufe** | Garmin und Strava zusammengeführt: Puls bei festem Tempo, Tempo bei festem Puls, Effizienz, Wochenkilometer mit Steigerung, Intensitätsverteilung, VO2max, Renn-Prognosen und alle Läufe. |
| **Training > Lauf (Detail)** | Puls und steigungsbereinigtes Tempo (GAP), Höhenprofil, aerobe Entkopplung, Zeit in Zonen, Kilometer-Tabelle, Vergleich mit ähnlichen Läufen und Quellen. |
| **Training > Lauf-Zonen** | Deine Puls- und Tempozonen, aus deinen Läufen geschätzt. Änderungen kommen nur schrittweise (höchstens 3 % pro Woche, erst nach Bestätigung) und stehen im Protokoll. Werte kannst du auch selbst festlegen. |
| **Training > Kraft** | Aus Lyfta: harte Sätze je Muskel, geschätztes 1RM, Rekorde, Plateaus, Balance Druck/Zug und ein Wochenbericht. Übungen, die die App nicht kennt, ordnest du einmal selbst zu. |
| **Körper > Zusammenhänge** | Muster in deinen Daten, zum Beispiel „kurzer Schlaf und Testergebnis“. Gezeigt werden nur starke Muster, die in beiden Hälften des Zeitraums gelten. Jedes Muster hat Punktwolke, Gruppenvergleich und CSV. Dazu: Wie wirkt welches Training auf HRV, Ruhepuls und Body Battery? |
| **Einstellungen > Strava** | Strava verbinden (nur lesend). |

Jede Zahl mit einem kleinen (i) daneben lässt sich antippen. Dann siehst du, wie sie berechnet wird, woher sie kommt und wie sicher sie ist.
Was Garmin nicht liefert, steht als „nicht geliefert“ da. Es wird nichts geschätzt, ohne dass es dabei steht.

---

## 1b. Garmin ohne Datei-Upload (Version 40)

Die Abfragen der **Garmin Connect Personal API** sind jetzt fest eingebaut. Ich habe sie von der Garmin-Entwicklerseite abgeschrieben, die du als PDF geschickt hast. Du musst keine Datei mehr hochladen.

- **Server:** `https://personal.connectapi.garmin.com`
- **Anmeldung (laut Garmin-Doku):** Die App schickt deinen Schlüssel einmal per `POST` an die Token-Adresse, mit der Kopfzeile `Authorization: ApiKey …`. Zurück kommt ein Zugriffstoken, mit dem sie die Daten abfragt. Schlüssel und Token liegen nur verschlüsselt auf dem Server.
- **Abfragen:** Aktivitäten (Liste, Details, Originaldatei), Schlaf, HRV, Schritte, Stress, Body Battery, Puls am Tag, Gewicht, VO2max, Fitness-Alter, Pulszonen, Trinkmenge, Ernährung, SpO2 und Profil. Abgeschaltet sind nur Aktivitätsarten, Workout und Gewichtsziel, weil die App sie nicht braucht.
- **Was die Garmin-Seite nicht verrät:** Bei 7 Abfragen steht das Datum nicht in der Adresse, und der Name des Datums-Parameters fehlt in der Doku. Die App probiert die üblichen Namen der Reihe nach, zum Beispiel `date` und `calendarDate`. Den ersten, den Garmin annimmt, merkt sie sich.
- **Feldnamen:** Die Antworten von Garmin Connect benennen ihre Felder anders als die alte Schnittstelle. Die App übersetzt die üblichen Namen, zum Beispiel `dailySleepDTO`, `sleepLevels`, `hrvSummary` und `latestWeight`. Werte, die sie noch nicht kennt, landen unter Einstellungen > Garmin > Vollständigkeit bei „Neue Felder“. Erfunden wird nichts.

**So richtest du es ein:**
1. In Garmin Connect (Einstellungen > Persönlicher API-Schlüssel) den alten Schlüssel **löschen** und einen **neuen erstellen**. Der Schlüssel wird nur einmal angezeigt, also gleich kopieren.
2. In dirks3n unter Einstellungen > Garmin den neuen Schlüssel einfügen, das Ablaufdatum eintragen und **Speichern** tippen.
3. **Verbindung testen** tippen. Danach zeigt die Liste, welche Daten Garmin für dein Gerät liefert.
4. Ab dann holt der Cronjob alles automatisch.

---

## 2. Auf den Server bringen (FTP)

1. **Sicherung**: Lade im KAS (ALL-INKL) unter Datenbanken > phpMyAdmin > Exportieren die Datenbank einmal als Datei herunter. Die App macht beim Update selbst auch eine Sicherung, doppelt ist sicherer.
2. **ZIP entpacken** auf deinem Computer.
3. **Mit FTP hochladen** (z. B. FileZilla), in denselben Ordner wie bisher:
   - Ordner `public/` → Inhalt in das Webverzeichnis (dort, wo `index.html` liegt). Vorhandene Dateien überschreiben.
   - Ordner `private/` → in den privaten Ordner außerhalb des Webverzeichnisses. Überschreiben.
   - **Nicht** überschreiben oder löschen: `private/config.php`, `private/backups/`, `private/uploads/`, `private/keys/` (falls vorhanden). Die ZIP enthält diese Dateien absichtlich nicht.
4. **App öffnen** und einloggen. Beim ersten Aufruf läuft die Migration auf Schema 18, vorher wird die Sicherung `vor-update15` angelegt.
5. **Prüfen**: In den Einstellungen zeigt die Karte „Sicherung & Selbsttest“ den Wert „Schema 18“. Auf dem iPhone die App einmal ganz schließen und neu öffnen, damit die neue Version geladen wird.

### cron-job.org (ein Eintrag reicht)

Der bestehende Cronjob bleibt. Prüfe nur diese Werte:

| Feld | Wert |
|---|---|
| Titel | `dirks3n` |
| URL | `https://dirks3n.munzner.net/cron.php?key=DEIN-CRON-SCHLUESSEL` (der Wert `cron_key` aus `private/config.php`) |
| Ausführung | Alle 5 Minuten |
| Timeout (Erweitert) | 30 Sekunden |
| Benachrichtigung | Nur bei Fehlschlag |
| Methode | GET |

Der Cronjob erledigt alles selbst: Garmin-Abruf in Stufen, Strava alle 30 Minuten, die Lauf-Zonen alle 3 Stunden, die Bereitschaft für gestern und heute sowie den Trainingsvorschlag ab 5 Uhr.
Fehlende Bereitschafts-Tage der letzten 180 Tage rechnet er nach und nach selbst nach.

---

## 3. Strava verbinden (einmalig, etwa 5 Minuten)

Du brauchst dafür kein Passwort in der App. Strava fragt selbst, ob du dirks3n Lesezugriff gibst.

1. Am Computer **strava.com/settings/api** öffnen und mit deinem Strava-Konto anmelden.
2. Eine App anlegen:
   - Name z. B. „dirks3n privat“;
   - Kategorie „Training“;
   - Website: `https://dirks3n.munzner.net`.
3. Bei **Authorization Callback Domain** genau `dirks3n.munzner.net` eintragen (ohne https, ohne Schrägstrich).
4. Ein Logo hochladen. Strava verlangt eins, ein beliebiges Bild genügt.
5. Danach zeigt Strava die **Client ID** (nur Ziffern) und das **Client Secret** (auf „Show“ tippen).
6. In dirks3n: Einstellungen > Strava → beide Werte eintragen → **Speichern**.
   - Das Secret wird verschlüsselt auf dem Server gespeichert und nie wieder angezeigt.
7. **Mit Strava verbinden** tippen und bei Strava auf **Autorisieren** tippen.
8. Fertig. Der erste Abruf läuft sofort, der Verlauf (bis 2 Jahre) kommt über die nächsten Cron-Durchläufe nach. Strava erlaubt nur eine begrenzte Zahl Abfragen, die App bleibt darunter.

Trennen: Einstellungen > Strava > **Trennen**. Die Zugangsdaten werden dabei gelöscht. Die schon geholten Läufe bleiben.

---

## 4. So benutzt du es im Alltag

- **Morgens**: Heute öffnen. Den Kurz-Check ausfüllen (Energie, Muskelkater, Stimmung, dauert 5 Sekunden). Danach den Vorschlag ansehen und mit „In Kalender“ übernehmen oder ablehnen. Pflicht-Termine aus dem Vereinsplan ändert die App nie.
- **Nach einem Lauf**: Training > Läufe > den Lauf antippen. Wichtig sind die Entkopplung (unter 5 % ist gut) und die Zeit in Zone 2.
- **Einmal pro Woche**: Training > Lauf-Zonen. Wenn oben „Neue Zonen vorgeschlagen“ steht, lies die Begründung und tippe auf **Übernehmen** oder lass es.
- **Nach dem Krafttraining**: Training > Kraft. Unbekannte Übungen einmal zuordnen. Der Wochenbericht sagt, welche Muskeln zu wenig harte Sätze hatten.
- **Ab und zu**: Körper > Zusammenhänge. Hier steht nur etwas, wenn deine Daten es wirklich zeigen.

---

## 5. Abnahmeliste (zum Abhaken auf deinem iPhone)

| Nr. | Prüfen | Erwartet |
|---|---|---|
| 1 | Einstellungen > Sicherung & Selbsttest | Schema 18, Sicherung `vor-update15` vorhanden |
| 2 | Einstellungen > Garmin > Diagnose | Für jede Datenart ein Status. Rote Zeilen haben einen Grund |
| 3 | Heute | Bereitschaftskarte mit Teilwerten. Fehlt ein Wert, steht „Unvollständig“ mit dem fehlenden Wert |
| 4 | Heute > Kurz-Check | Muskelkater antippen → bleibt nach dem Neuladen gespeichert |
| 5 | Heute | Unter dem Vorschlag „Was deine Daten zeigen“ (nur, wenn es starke Muster gibt) |
| 6 | Training > Bereitschaft | Liste aller Eingaben, Verlauf mit Linie, CSV lädt eine Datei |
| 7 | Training > Läufe | Diagramme sichtbar, „Alle Läufe zeigen“ klappt die Liste auf |
| 8 | Einen Lauf antippen | Puls und Tempo, Kilometer-Tabelle, Zonen |
| 9 | Training > Lauf-Zonen | Puls- und Tempozonen, Protokoll mit erster Schätzung |
| 10 | Lauf-Zonen > HFmax selbst eintragen > Speichern | Zonen ändern sich sofort, Eintrag im Protokoll |
| 11 | Lauf-Zonen > Zurücksetzen | Wieder automatisch, Eintrag im Protokoll |
| 12 | Training > Kraft | Mit Lyfta-Daten: Muskel-Kacheln und Übungen. Ohne Daten: „Noch keine Kraftdaten“ |
| 13 | Einstellungen > Strava | Verbinden klappt, danach Status „verbunden“, keine Zugangsdaten sichtbar |
| 14 | Läufe nach dem Strava-Abruf | Kein Lauf doppelt (Garmin und Strava werden zusammengeführt) |
| 15 | Ein (i) antippen | Erklärung mit Rechnung, Quelle und Sicherheit |
| 16 | iPad quer und hoch | Nichts abgeschnitten, nichts seitlich verschiebbar |
| 17 | Dunkel- und Hellmodus | Alles lesbar |

---

## 6. Ehrliche Grenzen

- **Garmin selbst**: Ich konnte nicht mit deinem echten Garmin-Konto testen. Alles lief gegen einen nachgebauten Garmin-Server. Die Adressen und die Anmeldung stammen von der Garmin-Seite. Die Namen der Datums-Parameter und die Feldnamen der Antworten standen dort aber nicht. Die App probiert sie aus und zeigt im Diagnose-Bericht, was ankommt. Wenn nach „Verbindung testen“ etwas rot bleibt, schick mir einen Screenshot vom Diagnose-Bericht (ohne Schlüssel).
- **Strava**: Ebenfalls nur gegen eine Nachbildung getestet. Strava begrenzt die Abfragen (etwa 100 pro 15 Minuten, 1000 pro Tag). Der Verlauf von 2 Jahren kann deshalb einige Tage brauchen.
- **Garmin-Zonen**: Garmin liefert die in der Uhr eingestellten Zonen nicht über die Schnittstelle. Zum Vergleich musst du sie abtippen.
- **Lauf-Zonen**: Die Schätzung braucht harte Läufe. Mit nur lockeren Läufen ist die HFmax zu niedrig geschätzt. Die App begrenzt das und schreibt „Konfidenz niedrig“ dazu. Ein eigener Wert aus einem Test ist immer besser.
- **Steigungsbereinigung (GAP)**: Sie ist so gut wie die Höhendaten. Barometer-Höhen schwanken, deshalb werden sehr steile Sprünge (über 25 %) ausgefiltert.
- **Kraft**: Links/rechts liefert Lyfta nicht getrennt. Das 1RM ist eine Schätzung (Epley/Brzycki), bei mehr als 20 Wiederholungen gibt es keine Schätzung.
- **Zusammenhänge**: Ein Muster ist kein Beweis. Es braucht mindestens 21 gemeinsame Tage. Mit wenig Daten steht dort einfach nichts.
- **Bereitschaft**: Das ist eine Schätzung aus deinen eigenen Werten, keine medizinische Aussage. Die Gewichte lernt die App erst ab 8 Wochen Daten, und jede Änderung ist auf 2 Prozentpunkte begrenzt.
- **KI**: Gemini bekommt Gesundheitswerte nur, wenn du den Schalter „KI darf meine Gesundheitskennzahlen sehen“ einschaltest, und auch dann nur zusammengefasste Werte. Alle Rechnungen in diesem Update laufen ohne KI.
- **Screenshots**: Sie sind mit Testdaten entstanden. Die Kraft-Seite zeigt erfundene Testsätze, nur damit man die Seite sieht. Auf deinem Server stehen deine echten Daten.

---

## 7. Datenschutz in diesem Update

- Alle neuen Gesundheitsseiten (Bereitschaft, Muster, Läufe, Zonen, Kraft, Strava, Diagnose) antworten mit `Cache-Control: private, no-store`. Der Test `sicherheit.php` prüft das.
- Der Service Worker speichert `api.php` nie zwischen.
- Strava-Secret und Strava-Tokens liegen verschlüsselt in der Datenbank. Der Schlüssel liegt außerhalb des Webverzeichnisses. Sie stehen nie in Logs oder im Browser.
- Schreibende Aktionen brauchen den CSRF-Schutz. Auch das prüft der Test.
