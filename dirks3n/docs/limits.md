# Gemini-Limits für die Lernphase Naturwissenschaft (Update 11)

Stand: 16.12.2026. Ehrlicher Hinweis gleich vorweg: Die offizielle Google-Seite
(ai.google.dev/gemini-api/docs/rate-limits) konnte beim Bau dieses Updates nicht abgerufen werden.
Die Zahlen unten stammen aus Berichten anderer Entwickler und **können für dein Konto anders sein**.
Google zeigt die echten Limits deines Projekts in **Google AI Studio → Usage / Rate limits**.
Bitte dort einmal nachsehen.

## Was berichtet wird (kostenloser Tarif, ohne Gewähr)

| Modell | Anfragen pro Minute | Anfragen pro Tag | Rolle in dirks3n |
|---|---|---|---|
| Flash-Lite (aktuelle Version) | etwa 10–15 | etwa 500 | liest (Seitenzahlen, Lernziele, Inhalte, Lückenprüfung, Karten) |
| Flash (aktuelle Version) | etwa 5 | etwa 20 | prüft (unabhängige Zweitprüfung, MC-Fragen-Prüfung) |

- Mehrere Quellen berichten, dass Google die Gratis-Kontingente für Flash Ende 2026 deutlich gesenkt hat
  (früher etwa 1.500 Anfragen pro Tag, jetzt etwa 20). Ältere Anleitungen im Netz sind deshalb oft veraltet.
- Das Tageskontingent wird um **Mitternacht pazifischer Zeit** zurückgesetzt, also um **9 Uhr deutscher Zeit**.
- Die Limits gelten **pro Projekt und pro Modell**, nicht pro API-Schlüssel.

Quellen (keine offiziellen Google-Seiten):
- https://www.aifreeapi.com/en/posts/gemini-api-rate-limits-per-tier
- https://aipromptshub.co/blog/gemini-api-free-tier-rate-limits
- https://agentdeals.dev/gemini-api-pricing-2026

## Wie dirks3n mit den Limits umgeht

1. **Zählen:** dirks3n zählt alle Gemini-Anfragen selbst und hört bei `gemini_daily_limit` in `config.php` auf.
   Der Standard ist 40. Für die Lernphase sind etwa **150** sinnvoll, wenn Flash-Lite bei dir rund 500 pro Tag erlaubt.
2. **Meldet Google „Limit erreicht“ (HTTP 429):** Nur das betroffene Modell wird pausiert, bei einem Tageslimit bis 9 Uhr am nächsten Morgen.
   Wartende Fotos bleiben in der Warteschlange. Der Cron-Job macht automatisch weiter. **Das zählt nicht als Fehlversuch.**
3. **Andere Fehler** (Überlastung, Zeitüberschreitung): Wiederholung mit wachsender Wartezeit
   (5, 10, 20, 40, 80 Minuten …, höchstens 6 Stunden). Nach 6 Fehlversuchen wird das Foto als
   „neu fotografieren oder Seitenzahl eintragen“ markiert.
4. **Sparen:** Seitenzahlen werden in Paketen zu 4 Fotos gelesen (1 Anfrage für 4 Fotos), mit einer verkleinerten Kopie (1200 px).
   Zu dunkle oder unscharfe Fotos gehen gar nicht erst an Gemini.
5. **Keine bezahlte Ersatz-KI.** Wenn das Kontingent aufgebraucht ist, wird gewartet, nicht bezahlt.

## Rechnung für deinen Stoff (754 Seiten, 119 Unterkapitel)

| Schritt | Modell | Anfragen gesamt | pro Lerntag (36) |
|---|---|---|---|
| Seitenzahlen lesen (4 Fotos pro Anfrage) | Flash-Lite | etwa 190 | etwa 5–6 |
| Analyse Durchgang 1 (6 Seiten pro Anfrage) | Flash-Lite | etwa 130 | etwa 4 |
| Lückenprüfung (1–2 je Unterkapitel) + Karten/Übungsfragen (1 je Unterkapitel) | Flash-Lite | etwa 240–360 | etwa 7–10 |
| Unabhängige Prüfung (1 je Unterkapitel, mit Fotos) | Flash | etwa 120 | etwa 3–4 |
| „Prüfen lassen“ bei gemeldeten Karten (nur Text) | Flash | je Meldung 1 | nach Bedarf |
| Genauigkeitstest (einmalig) | beide | etwa 5 | – |

Fazit: Pro Lerntag etwa 15–20 Flash-Lite-Anfragen und 3–5 Flash-Anfragen. Mit `gemini_daily_limit` 150 ist genug Luft.
**Engpass ist Flash mit etwa 20 pro Tag.** Deshalb macht Flash nur die eine unabhängige Prüfung je Unterkapitel.
Ist Flash gesperrt (Limit), wartet genau dieser Schritt bis zum nächsten Morgen. Die Karten sind dann schon da,
die Übungsfragen bleiben bis zur Prüfung pausiert. Das zeigt die App beim Unterkapitel an, nichts wird still übersprungen.

## Datenschutz im kostenlosen Tarif

Laut Googles Bedingungen für kostenlose Dienste können Eingaben (also auch deine Buchseiten-Fotos)
zur Verbesserung von Google-Produkten verwendet und von Menschen geprüft werden. Deshalb fragt dirks3n
einmal nach deiner Zustimmung (Lernphase → Einstellungen → Datenschutz) und schickt **nur Buchseiten** an Gemini,
nie Gesundheitsdaten. Ohne Zustimmung werden Fotos gespeichert, aber nicht gelesen. Die Seitenzahl kannst du dann von Hand eintragen.

Fotos liegen in `private/uploads/nw/` (außerhalb des Webverzeichnisses, per `.htaccess` gesperrt).
Nicht abgeschlossene Uploads werden nach 7 Tagen gelöscht. Was nach der Analyse mit den Fotos passiert,
stellst du unter „Fotos behalten“ ein.

## Nachtrag Update 10, Version 2 (16.12.2026)

- Foto-Limit pro Upload: längstes Unterkapitel (Bio 7.4, S. 243–267 = 25 Seiten) + 3 = **28 Fotos**.
- 119 Unterkapitel in 45 Lerntagen: im Schnitt knapp 3 Unterkapitel pro Tag. Pro Unterkapitel braucht die Analyse etwa 5–6 Anfragen
  (davon 1–2 an Flash zum Prüfen). Das sind etwa 15–18 Anfragen pro Tag, davon 3–6 an Flash.
  Mit Flash bei etwa 20 Anfragen pro Tag ist das knapp: an Tagen mit vielen kleinen Unterkapiteln wartet die Prüfung teils bis zum nächsten Morgen (9 Uhr).
  Die Karten erscheinen dann einen Tag später; der Plan läuft trotzdem weiter.
