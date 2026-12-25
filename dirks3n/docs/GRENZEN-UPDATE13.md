# Ehrliche Grenzen und offene Fragen (Update 12+13)

## 1. Was nicht oder nur eingeschränkt geht

### Garmin
- **Nicht mit echtem Garmin getestet.** Die Garmin-Seiten (developer.garmin.com) waren von meiner Testumgebung aus gesperrt.
  Abruf, Zuordnung der Felder, 429-Pausen, Sperrdatei und Wiederholung habe ich mit einem nachgebauten Garmin-Server getestet
  (Antwortformat nach der öffentlichen Garmin-Health-API). Die echten Feldnamen deines Schlüssels können abweichen.
  Darum gibt es den Entdeckungslauf („Verbindung testen“). Er zeigt, was wirklich ankommt. Bitte schick mir das Ergebnis.
- **Welche Werte kommen, entscheidet Garmin.** Typischerweise: Schritte, Ruhepuls, Stress, Body Battery, Schlafphasen, HRV (Nacht),
  VO2max, Fitness-Alter, Gewicht, Aktivitäten. Fehlt ein Wert im Entdeckungslauf, kann die App ihn nicht holen.
  Dann helfen Datei-Import (FIT/CSV) oder Apple Health.
- **Kein Garmin-Passwort, keine inoffiziellen Wege.** Die App nutzt nur deinen persönlichen API-Schlüssel.
- **Zeiten:** Messwerte speichert die App in deutscher Zeit (wie alle bisherigen Daten). Die Garmin-Rohantworten bekommen einen Zeitstempel in UTC.
  Beim Wechsel auf Sommerzeit (28.3.2027) kann eine Nacht eine Stunde kürzer oder länger erscheinen. Das ist im Test berücksichtigt.
- **Schlaf gehört zum Aufwachtag.** Schlaf von Montag auf Dienstag zählt für Dienstag.

### Körper (Bereitschaft, Fitness-Alter)
- **Alles Schätzungen, keine Diagnose.** Die Bereitschaft (0–100) vergleicht deine Werte mit deinem eigenen Normalwert der letzten 28 Tage.
  Gewichte: HRV 35 %, Schlaf 30 %, Ruhepuls 20 %, Belastung 15 %. Die Gewichte habe ich festgelegt. Sie sind nicht wissenschaftlich geeicht.
- **Erst ab 14 Tagen Daten.** Vorher steht „zu wenig Daten“. Fehlende Tage zählen nie als 0, sie werden ausgelassen.
- **Die Bereitschaft ändert deinen Plan nie.** Sie gibt nur einen Hinweis.
- **Fitness-Alter:** Mittelwert aus (a) Garmins eigenem Wert, (b) dem Vergleich deiner VO2max mit einer Normtabelle (HUNT-Studie, Norwegen)
  und (c) einer Formel ohne Messung (Jackson 1990). Angezeigt wird eine Spanne. Die Normtabelle gilt für Erwachsene ab 20.
  Mit 19 Jahren liegst du knapp darunter. Die App rechnet dann mit dem jüngsten Tabellenwert (25 Jahre) und sagt das dazu.
- **Muster Lernen und Schlaf:** frühestens ab 14 gemeinsamen Tagen, nur als Beobachtung („hängt zusammen“), nie als Ursache.

### Lernen
- **Zielnähe ist eine Schätzung, kein Prozentrang.** Die App kennt deinen echten TMS-Prozentrang nicht.
  Die KI-Übungsfragen sind nicht gleich schwer wie der echte Test. Vor 100 Antworten zeigt die App keine Zahl.
- **KI-Fragen können Fehler enthalten.** Darum gibt es „Fehler melden“. Gemeldete Fragen kommen in keinen Test, bis sie korrigiert sind.
- **Andere Untertests:** Für Muster zuordnen, Textverständnis, Diagramme usw. hat die App noch keine Inhaltsverzeichnisse (siehe offene Fragen).
  Bis dahin plant sie dort nur Zeitblöcke mit Strategie, ohne konkrete Seiten.
- **Formeln** erscheinen als Text (zum Beispiel `c = n/V`), nicht als gesetzte Formel.
- **Der Lernplan bleibt fest,** bis du etwas änderst oder ein Ereignis eintritt (verpasster Tag, neuer Termin). Jede Änderung steht mit Grund im Protokoll.

### Technik
- **Offline:** Die App startet offline, zeigt aber keine Gesundheits- und Lerndaten. Das ist Absicht (Datenschutz). Lernen offline geht nicht.
- **Gemini (kostenlos):** Google kann Eingaben der kostenlosen Stufe zur Verbesserung nutzen. Deshalb gehen Gesundheitswerte nur mit deinem Schalter raus,
  und dann nur gerundet ohne Namen und Uhrzeiten. Limits: `docs/limits.md`.
- **Tippflächen:** Auf iPhone und iPad sind alle Knöpfe mindestens 44 Pixel groß. Ausnahme: drei kleine Text-Links mitten im Fließtext
  (Training, Statistik, Einstellungen). Mit Maus (Computer) sind einige Symbolknöpfe bewusst kompakter (36 Pixel).
- **Kontrast:** Drei Stellen liegen knapp unter dem empfohlenen Wert (4,4 statt 4,5 : 1), alle im hellen Stil. Gut lesbar, aber nicht ganz nach Norm.
- **Selbsttest mit festem Datum:** Er rechnet mit dem 17.12.2026. So prüft er immer dieselben Planfälle. Den echten Plan prüft die Planprüfung jeden Tag.

## 2. Was Schätzung ist und was gemessen

| Anzeige | Herkunft |
|---|---|
| Schritte, Puls, Schlafdauer, HRV, VO2max | gemessen (Garmin, Fitbit oder Apple Health) |
| Schlafschuld | gerechnet: 14 Nächte gegen dein Ziel 8 h |
| Normalwerte | gerechnet: Median der 28 Tage davor |
| Belastung (akut/chronisch) | gerechnet aus Trainingsdauer und Puls |
| Bereitschaft | Schätzung (eigene Formel, siehe oben) |
| Fitness-Alter | Schätzung (drei Wege, Spanne) |
| Zielnähe TMS | Schätzung aus deinen Ergebnissen, kein Prozentrang |

## 3. Offene Fragen an dich

1. **Andere Untertests:** Welche Bücher nutzt du für Muster zuordnen, Medizinisch-naturwissenschaftliches Grundverständnis, Schlauchfiguren,
   Quantitative und formale Probleme, Textverständnis, Figuren und Fakten lernen, Diagramme und Tabellen, Konzentriertes Arbeiten?
   Bitte schick mir die Inhaltsverzeichnisse (Fotos reichen). Dann plane ich dort konkrete Kapitel statt nur Zeitblöcke.
2. **Chemie heute:** Wie weit bist du in Chemie (welches Kapitel, welche Seite)? Ich trage das als „gelesen“ ein, damit der Plan stimmt.
3. **Phasen-Daten:** Stimmen Chemie bis **16.1.2027**, die anderen Fächer bis **13.3.2027** und Üben/Wiederholen bis **7.5.2027** (Test am 8.5.)?
4. **Normwerte VO2max bitte prüfen:** Ich habe die Mittelwerte der HUNT-Studie (Loe u. a. 2013) eingetragen, Männer 54,4 (20–29 J.) bis 35,0 (70–79 J.).
   Die genauen Zahlen konnte ich nicht gegen das Original prüfen. Wenn du Zugriff hast oder eine andere Tabelle willst, sag Bescheid.
   Datei: `private/data/vo2max-normen.json`, Quellen: `docs/QUELLEN.md`.
5. **Garmin-Ergebnis:** Nach „Verbindung testen“ bitte ein Bildschirmfoto der Liste schicken. Dann passe ich die Felder genau an.
6. **Heute-Karten:** Welche 6 Karten willst du oben? Die Reihenfolge kannst du selbst ändern („Karten anpassen“). Wenn du mir sagst, welche, stelle ich den Standard so ein.
