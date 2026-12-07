# KI über Google Gemini (kostenloser Tarif)

dirks3n nutzt für die KI-Funktionen (Tagesplan, Coach-Chat, Ziel-Chat, Monatsbericht der Gewohnheiten, später Fotos)
eine eigene **KI-Schicht**. Welcher Anbieter dahinter steckt, steht in `private/config.php`:

```php
'ai_provider' => 'gemini',   // oder 'claude'
```

Ein Wechsel ist also eine Zeile. Ist die KI gerade nicht verfügbar (Limit, kein Schlüssel, Fehler),
plant dirks3n automatisch mit festen Regeln weiter.

---

## Schritt 1 – API-Schlüssel erzeugen (ca. 3 Minuten)

1. <https://aistudio.google.com> öffnen und mit deinem Google-Konto anmelden. Nutzungsbedingungen bestätigen.
2. Links (oder oben) auf **„Get API key“** → **„API-Schlüssel erstellen“**.
3. **„In neuem Projekt erstellen“** wählen.
   Achtung: Nimm **nicht** das Projekt deiner Google Health API und **kein** Projekt mit Abrechnungskonto – sonst
   läuft es nicht mehr im kostenlosen Tarif.
4. Den Schlüssel (beginnt meist mit `AIza…`) kopieren.
5. In `private/config.php` eintragen (Vorlage: `config.sample.php`):

```php
    'ai_provider' => 'gemini',
    'gemini_api_key' => 'HIER-DEIN-SCHLÜSSEL',
    'gemini_models' => [
        'default' => 'gemini-flash-latest',
        'light'   => 'gemini-flash-lite-latest',
    ],
    'gemini_daily_limit' => 40,
```

6. `config.php` hochladen, ein paar Sekunden warten, dann in der App **Profil → KI-Coach → „Verbindung testen“**.
   - „Verbindung zu Gemini funktioniert“ → fertig.
   - „Diese Modelle gibt es nicht …“ → die Meldung listet verfügbare Modelle. Einen davon (z. B. mit `flash`
     im Namen) bei `default` eintragen.

> Die Namen mit `-latest` zeigen automatisch auf das jeweils aktuelle Modell. Google kündigt Wechsel
> 2 Wochen vorher an. Wenn du lieber ein festes Modell willst, trag den genauen Namen aus „Verbindung testen“ ein.

---

## Schritt 2 – Limits verstehen

- Google nennt für den kostenlosen Tarif **keine festen Zahlen** mehr. Dein aktuelles Limit siehst du in
  AI Studio unter **„Usage“ / „Rate limits“**. Berichte aus 2026 reichen von ca. 20 bis 1.500 Anfragen pro Tag
  (Flash-Modelle) und 5–15 pro Minute.
- Zurückgesetzt wird um **Mitternacht pazifischer Zeit** (bei uns 9 Uhr morgens im Winter, 10 Uhr im Sommer).
- dirks3n zählt selbst mit und hört bei `gemini_daily_limit` (Standard: 40) auf. Siehst du in AI Studio ein
  höheres Limit, kannst du den Wert erhöhen.
- Meldet Google „Limit erreicht“ (Fehler 429), pausiert dirks3n die KI automatisch – beim Minutenlimit ca. 1 Minute,
  beim Tageslimit bis zum Zurücksetzen – und plant solange mit Regeln. Im Profil steht, ab wann es weitergeht.

**So spart dirks3n Anfragen:** Die Tagesentscheidung läuft einmal am Morgen (plus wenn du „Neu planen“ tippst,
max. 3×). Die KI bekommt nur kurze, vorberechnete Kennzahlen statt Rohdaten. Coach- und Ziel-Chat brauchen pro
Nachricht genau eine Anfrage, der Gewohnheits-Monatsbericht eine pro Monat. Yoga-Einheiten, Gewichte und alle
Auswertungen rechnet dirks3n ohne KI. Übersicht: docs/MODULE.md.

---

## Wenn der Coach nicht antwortet

**Erst prüfen:** Profil → KI-Coach → **„Verbindung testen“**. dirks3n schickt dann an jedes Modell eine
kleine Testanfrage und zeigt pro Modell „OK antwortet (x s)“ oder Googles genaue Fehlermeldung.

| Meldung | Bedeutung | Was tun |
|---|---|---|
| Fehler 503 „überlastet“ | Googles Server ist ausgelastet (häufig im kostenlosen Tarif) | dirks3n wiederholt automatisch und nimmt das Ersatzmodell; sonst „Nochmal senden“ |
| „Limit erreicht, wieder ab 09:00 Uhr“ | Tageslimit **dieses Modells** verbraucht (jedes Modell hat ein eigenes, oft ca. 20/Tag) | dirks3n nutzt automatisch das andere Modell; sind alle voll, geht es nach dem Zurücksetzen (9 Uhr, Sommer 10 Uhr) weiter |
| „lehnt den API-Schlüssel ab“ | Schlüssel falsch/gelöscht | neuen Schlüssel in AI Studio erzeugen, in config.php eintragen |
| „lehnt die Anfrage ab (400): …“ | Google mag die Anfrage nicht – der Text dahinter sagt warum | mir die Meldung schicken |
| „nicht rechtzeitig geantwortet“ | Antwort dauerte zu lange | nochmal senden; ggf. `max_execution_time` 120 im KAS |

Ersatzmodelle stehen in `config.php` unter `gemini_models → fallback` (Standard: `gemini-flash-lite-latest`).
Du kannst weitere eintragen, z. B. ein festes Modell aus der Liste von „Verbindung testen“.
Der Tagesplan plant bei KI-Problemen automatisch mit Regeln weiter.

---

## Datenschutz – ehrlich erklärt

**Was die Bedingungen sagen** (Gemini API Additional Terms, Stand 2026):

| | Kostenloser Tarif (ohne Abrechnung) | Bezahlter Tarif (mit Abrechnungskonto) |
|---|---|---|
| Nutzung deiner Eingaben zur Produktverbesserung | **ja** | nein (nur kurzzeitige Speicherung zur Missbrauchserkennung) |
| Menschen können Eingaben lesen | **ja** (zur Qualitätsverbesserung) | nein (außer bei Missbrauchsverdacht) |
| Empfehlung von Google | keine sensiblen/persönlichen Daten senden | – |
| Limits | niedrig, nicht garantiert | hoch |
| Kosten | 0 € | pro Anfrage, mit kleinem Modell meist Bruchteile eines Cents |

**Besonderheit EU/Deutschland:** Die Bedingungen enthalten eine Klausel, nach der für Nutzer in der EU, der Schweiz
und Großbritannien die Datenregeln des **bezahlten** Tarifs auch im kostenlosen Kontingent gelten. Gleichzeitig
heißt es dort, dass Entwickler für Nutzer in diesen Ländern nur den bezahlten Tarif anbieten dürfen. Ob das bei
einer App gilt, die nur du selbst nutzt, ist nicht eindeutig geregelt. Lies im Zweifel die aktuelle Fassung unter
<https://ai.google.dev/gemini-api/terms>.

**Was dirks3n deshalb tut:**
- Es werden nur **Kennzahlen** geschickt (Schlaf in Stunden, HRV, Ruhepuls, Belastung, Trainingshistorie als Liste,
  Lauf-Pace), deine **Ziele**, **Übungsnamen** aus Lyfta, **Termin-Uhrzeiten** und Gewohnheits-Namen mit Quoten.
- **Kein Name**, keine E-Mail, keine Zugangsdaten, keine Tokens.
- **Termintitel nur bei Sport** (z. B. „Fußballtraining“). Alles andere wird zu „Termin“ – so landen keine Arzt-,
  Personen- oder Ortsnamen bei Google.
- **Fotos nur mit Freigabe:** Profil → KI-Coach → Schalter „Körperfotos“ und „Essensfotos“ einzeln. Standard: aus.

**Wechsel auf den bezahlten Tarif:** In der Google Cloud Console dem Projekt deines Gemini-Schlüssels ein
Abrechnungskonto zuordnen (Billing → Projekt verknüpfen) und ein **Budget mit Warnung** (z. B. 2 €) anlegen.
In dirks3n ändert sich nichts – du kannst dann `gemini_daily_limit` hochsetzen.

**Zurück zu Claude:** `'ai_provider' => 'claude'` und `anthropic_api_key` eintragen.

## Neu mit Update 4 (Lernen, Wochenplanung, Bewertung)
| Wofür | Wie oft | Was geht raus |
|---|---|---|
| Lernplan der Woche (`study_plan`) | 1× pro Woche (Montag automatisch oder beim Neu-Planen) | Phase, Stunden, freie Zeitfenster, % je Untertest, Fehlerursachen, Kapitel-/Set-Namen |
| Sonntags-Planung (`week_plan`) | 1 pro „Termine erkennen“ | dein freier Termintext für die Woche |
| Zweitmeinung Bewertung (`rating_check`) | nur wenn sich Regeln und Gegenrechnung widersprechen | Zahlen: Dauer, Puls, Zonen, RPE, beide Werte |
| Inhaltsverzeichnis-Foto (`toc_photo`) | nur nach Freigabe im Profil, 1 pro Foto | das Foto (nur Kapitelnamen werden gelesen) |

Niemals an die KI: Aufgabentexte, Lösungen, Inhalte aus MedGurus- oder TMS-Material, Namen, Zugangsdaten.

