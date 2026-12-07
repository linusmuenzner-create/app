# Lyfta anbinden (Krafttraining)

dirks3n liest deine Lyfta-Trainings (Übungen, Sätze, Gewichte, Wiederholungen) und legt den
Krafttrainings-Plan des Tages als **Vorlage in Lyfta** an. Du trainierst also in Lyfta wie gewohnt –
dirks3n plant und wertet aus. Die eigene Satz-Erfassung in dirks3n gibt es nicht mehr.

## Schritt 1 – API-Schlüssel erzeugen (2 Minuten)

1. Am Computer <https://my.lyfta.app> öffnen und mit deinem Lyfta-Konto anmelden.
2. Links **Community → API** (bzw. „API Keys“) → **Schlüssel erzeugen**.
3. Achtung: Der Schlüssel wird **nur einmal angezeigt** – sofort kopieren (z. B. in den Passwort-Manager).
   Verloren? Einfach einen neuen erzeugen und in config.php austauschen.
4. In `private/config.php` eintragen und hochladen:

```php
    'lyfta_api_key' => 'HIER-DEIN-SCHLÜSSEL',
    'lyfta_time_utc' => true,
```

Der Schlüssel bleibt **nur auf dem Server** (nie in der App, nie im Browser).

## Schritt 2 – Prüfen

- App → **Training** → „Jetzt abrufen“. Beim ersten Mal lädt dirks3n deinen kompletten Verlauf
  (bis 2.000 Trainings). Danach holt der Cronjob alle 15 Minuten die letzten 7 Tage.
- Stimmt die Uhrzeit der Trainings? Wenn sie 1–2 Stunden daneben liegt: `'lyfta_time_utc' => false`.

## Was dirks3n mit den Daten macht

- **Deine Lieblingsübungen:** Was du oft und in letzter Zeit gemacht hast, bevorzugt der Coach.
  Im Training-Tab (Karte „Deine Übungen“) oder auf der Übungsseite kannst du „mag ich“ / „lieber nicht“ setzen.
- **Gewichte:** Rechnet dirks3n selbst aus deinem Verlauf (keine KI): alle Sätze am oberen Ende des
  Wiederholungsbereichs geschafft → +2,5 kg (unter 40 kg: +1 kg); mehr als die Hälfte darunter → ca. 5 % leichter.
- **Auswertung:** Volumen, geschätztes Maximalgewicht (1RM), Bestwerte, Sätze pro Körperteil, Puls je
  Minute während des Trainings (von der Fitbit), Zeit in Pulszonen, Plan vs. gemacht.
- **Doppelt gezählt?** Nein: Läuft die Fitbit beim Krafttraining mit, erkennt dirks3n die Überschneidung
  und zeigt ein Training (mit Sätzen aus Lyfta und Puls/Kalorien von der Fitbit).

## Plan → Lyfta-Vorlage

- Enthält der Tagesplan Kraft-, Plyo- oder Calisthenics-Übungen, legt dirks3n morgens automatisch eine
  Vorlage im Lyfta-Programm **„dirks3n“** an (Titel z. B. „dirks3n 02.12. · Ganzkörper A“).
  Oder auf Heute: **„In Lyfta übernehmen“**.
- In Lyfta: **Programme → dirks3n → Vorlage starten**.
- Wird der Plan geändert („Neu planen“ oder Coach), entsteht eine neue Vorlage mit „v2“ im Titel.
  Alte Vorlagen kann dirks3n nicht löschen (die Lyfta-API erlaubt das nicht) – lösche sie bei Bedarf in Lyfta.
- Übungen müssen im Lyfta-Katalog existieren. dirks3n nimmt deine eigenen Übungen oder sucht im
  Lyfta-Katalog; findet es eine Übung nicht, fehlt sie in der Vorlage (steht aber im Plan in dirks3n).

## Grenzen

- Lyfta erlaubt 60 Anfragen pro Minute und 5.000 pro Tag – dirks3n braucht ca. 100 am Tag.
- Bei „Lyfta lehnt den API-Schlüssel ab“: neuen Schlüssel erzeugen und eintragen.
