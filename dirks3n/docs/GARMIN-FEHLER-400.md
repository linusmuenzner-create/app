# Garmin-Fehler „HTTP 400“ und „HTTP 406“: Ursache und Lösung (Version 42 und 43)

## Kurz und einfach

Die App tauscht deinen persönlichen API-Schlüssel zuerst bei Garmin gegen einen Zugangs-Token. Dabei sind bisher drei Dinge schiefgelaufen:

1. **Die App hat geraten, statt der Garmin-Anleitung genau zu folgen.**
   - Sie hat den Schlüssel nacheinander in **sechs verschiedenen Formen** an Garmin geschickt.
   - Angezeigt wurde am Ende nur die Antwort auf den **letzten** Versuch. Die passte gar nicht zur Anleitung von Garmin.
   - Darum stand bei dir „HTTP 400“, und den echten Grund hat man nicht gesehen.
2. **Unsichtbare Zeichen beim Kopieren.**
   - Wenn man am iPhone kopiert, kommen manchmal unsichtbare Zeichen mit: ein geschütztes Leerzeichen, ein „Nullbreite“-Zeichen, ein Zeilenumbruch oder Anführungszeichen.
   - Die alte Prüfung hat nur normale Leerzeichen erkannt. Ein Schlüssel mit unsichtbarem Zeichen wurde so gespeichert und von Garmin abgelehnt.
3. **Ein leerer Inhalt mit falschem Format.**
   - Die Anfrage hatte einen leeren Inhalt, und das Programm (curl) hat dazu still ein Formular-Format gesetzt.
   - Die Garmin-Anleitung schickt gar keinen Inhalt.

## Nachtrag Version 43: HTTP 406

Nach Version 42 kam bei dir „HTTP 406“ statt 400. Das ist ein Fortschritt: Die Anfrage ist jetzt richtig aufgebaut, nur ein letztes Detail hat nicht gepasst.

- **Was 406 heißt:** „Nicht annehmbar“. Die App hatte Garmin vorgeschrieben, nur in den Formaten JSON oder Binärdatei zu antworten (Kopfzeile `Accept`). Garmin will in einem anderen Format antworten und hat deshalb abgelehnt. **Am Schlüssel liegt das nicht.**
- **Fix:** Der Token-Tausch schickt jetzt `Accept: */*`, genau wie curl in der Garmin-Anleitung. Damit darf Garmin in jedem Format antworten. Kommt trotzdem 406, probiert die App höchstens noch JSON und reinen Text, sonst nichts.
- Auch die normalen Datenabrufe erlauben jetzt jedes Format (JSON bevorzugt). So gibt es dort ebenfalls kein 406, zum Beispiel bei ZIP- oder FIT-Dateien.
- Die Meldung bei 406 sagt jetzt klar „Am Schlüssel liegt das nicht“. Unbekannte Fehler beschuldigen nicht mehr automatisch den Schlüssel.
- Getestet mit dem nachgebauten Garmin-Server: `private/tests/garmin_fehler.php`, jetzt 38 Prüfungen.

Du musst keinen neuen Schlüssel erstellen. Nach dem Einspielen einfach noch einmal „Verbindung testen“ tippen.

## Was jetzt anders ist

- **Genau nach Garmin-Anleitung.** Die App schickt genau **eine** Anfrage, wie in Garmins FAQ (PDF „Personal API Key“) beschrieben:
  - `POST https://personal.connectapi.garmin.com/personalapitoken-service/personal-api/personal-api-key/token`
  - Header `Authorization: ApiKey <dein Schlüssel>`
  - kein Inhalt, kein Content-Type
  - Nur wenn Garmin ausdrücklich „Format fehlt“ meldet (HTTP 411 oder 415), folgt ein zweiter Versuch mit `Content-Type: application/json`.
  - Es wird nichts mehr geraten.
- **Der Schlüssel wird gereinigt**, beim Einfügen (Anzeige) und beim Speichern (Server). Entfernt werden:
  - Leerzeichen, Tabs und Zeilenumbrüche;
  - geschützte Leerzeichen und Nullbreite-Zeichen;
  - Anführungszeichen am Anfang und Ende;
  - ein versehentlich mitkopiertes `ApiKey` oder `Authorization:` davor.

  Nach dem Speichern zeigt die App, was entfernt wurde.
- **Prüfung von Länge und Form vor dem Senden.** Schon beim Einfügen steht da zum Beispiel „52 Zeichen, sieht vollständig aus“ oder „Der Schlüssel sieht abgeschnitten aus“. Das gilt für Schlüssel unter 20 Zeichen, mit fremden Zeichen oder mit „…“ am Ende.
- **Speichern wird geprüft.**
  - Nach dem Verschlüsseln liest die App den Schlüssel sofort wieder und vergleicht ihn Zeichen für Zeichen.
  - So wird nichts abgeschnitten und nichts doppelt verschlüsselt.
  - Die Datenbank-Spalte fasst bis zu 16 MB, getestet ist ein Schlüssel mit 2048 Zeichen.
- **Der echte Fehler steht in klarem Deutsch da**, direkt in der Karte und nicht als Blase. Er hat drei Teile:
  - einen Titel, zum Beispiel „Garmin kennt den Schlüssel nicht“;
  - eine Erklärung;
  - die nächste Handlung, zum Beispiel „In Garmin Connect einen neuen Schlüssel erstellen, komplett kopieren und hier einfügen.“

  Unter **„Details“** stehen der HTTP-Status, das Format und die **Antwort von Garmin im Wortlaut**. Diese Antwort steht auch im Protokoll (`private/logs`). Nie dabei sind der Schlüssel selbst und Messwerte.
- **Wenn Garmin den Zugang für dein Konto oder das Cirqa nicht freigibt** (HTTP 403 oder „not enabled/eligible“), sagt die App das klar. Sie zeigt dann die zwei Wege, die ohne Garmin-API gehen:
  - **Garmin-Datei importieren** (Mehr > Dateien importieren);
  - **Apple-Health-Kurzbefehl** (Mehr > Apple-Health-Kurzbefehl).

## Was du nach dem Einspielen tun solltest

1. Mehr > Garmin öffnen.
2. Falls oben ein roter Kasten mit dem letzten Fehler steht: In Garmin Connect (im Browser) unter Einstellungen > Persönlicher API-Schlüssel einen **neuen** Schlüssel erstellen.
3. Den Schlüssel **komplett** kopieren, einfügen und auf die Anzeige darunter achten („… Zeichen, sieht vollständig aus“). Dann auf „Speichern“ tippen.
4. Auf **„Verbindung testen“** tippen.
5. Wenn wieder ein Fehler kommt: „Details“ aufklappen und mir davon einen Screenshot schicken. Darin steht Garmins echte Antwort, ohne deinen Schlüssel.

## Was ich nicht prüfen konnte

- Gegen den echten Garmin-Server konnte ich von hier aus nicht testen. Dafür bräuchte ich deinen Schlüssel, und den verwende ich bewusst nicht.
- Die Garmin-Entwicklerseite (developer.garmin.com) ist aus meiner Testumgebung nicht erreichbar. Grundlage ist deshalb das Garmin-FAQ-PDF, das du hochgeladen hast. Die eingebaute Beschreibung (`private/data/garmin-personal-api.json`) passt dazu.
- Getestet ist alles mit einem nachgebauten Garmin-Server (Mock), siehe `private/tests/garmin_fehler.php`, 34 Prüfungen. Diese Fälle sind abgedeckt:
  - gültig;
  - abgelaufen;
  - abgeschnitten;
  - mit Leerzeichen und unsichtbaren Zeichen;
  - falsches Format (415);
  - zu viele Anfragen (429);
  - Garmin-Störung (503);
  - Netzfehler;
  - nicht freigegeben (403);
  - abgelehnt (400).

## Sicherheit

- Der Schlüssel liegt weiterhin nur verschlüsselt auf dem Server. Er erscheint nie im Browser, im Protokoll oder in Fehlermeldungen. Angezeigt werden nur die letzten 4 Zeichen und die Länge.
- Es gibt keinen Login mit deinem Garmin-Passwort und keine inoffiziellen Wege.
