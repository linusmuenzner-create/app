# dirks3n – persönliche KI-Fitness-App

PWA (HTML/CSS/JS) + PHP 8 + MySQL – läuft auf Shared Hosting (ALL-INKL), ohne Build-Schritt.

**Stand:** Heute (Bereitschaft, Tagesplan, Gewohnheiten), Training (alle Quellen, Detail-Analyse),
Yoga (geführter Timer, eigene Posen-Figuren), Kalender mit Fußball-Logik und Coach-Chat,
Statistik mit Tagesdetails (Minuten-Puls, Schlafphasen), Push-Mitteilungen, hell/dunkel.
**Lernen** (TMSnat: Lernplan bis zum Test, Karteikarten und Fragen aus deinem Claude-Chat, Zwischentests, Statistik, XP – siehe `docs/UPDATE9.md`), Sonntags-Wochenplanung,
Trainingsbewertung 1–100 mit Doppelprüfung.
Datenquellen: Fitbit Charge 6 (Google Health API), Lyfta (Kraft), Apple Health (Kurzbefehl, Läufe aus Strava).
KI: Google Gemini (kostenloser Tarif) über eine austauschbare KI-Schicht; ohne KI planen feste Regeln.

## Ordner

```
dirks3n/
├── public/                  ← Webroot der Subdomain (nur das ist öffentlich)
│   ├── index.html           App-Hülle (PWA)
│   ├── api.php              API für die App (Login nötig)
│   ├── ingest.php           Datenempfang vom iPhone-Kurzbefehl (Token)
│   ├── cron.php             Cronjob, alle 5 Minuten (Schlüssel)
│   ├── google-connect.php   „Mit Google verbinden“ (Start)
│   ├── google-callback.php  Rückkehr von Google
│   ├── google-webhook.php   Google meldet neue Daten (optional, Geheimnis)
│   ├── setup.php            Ersteinrichtung (sperrt sich danach selbst)
│   ├── sw.js                Service Worker (App-Hülle, Push)
│   └── assets/
│       ├── css/app.css      Design (hell/dunkel)
│       ├── js/              core, ui, heute, gewohnheiten, training, yoga, kalender, statistik, coach, profil
│       ├── icons/           Logo (SVG + PNG)
│       └── fonts/, vendor/  Schriften & Chart.js lokal
├── private/                 ← NICHT öffentlich
│   ├── config.sample.php    Vorlage → als config.php kopieren
│   ├── sql/schema.sql       Datenbank (31 Tabellen)
│   ├── cron/run.php         Zeitplan aller Aufgaben
│   └── src/
│       ├── Ai.php, Gemini.php, Claude.php   KI-Schicht (Anbieter wählbar, Datensparsamkeit)
│       ├── Decision.php     Tagesplan (KI + Regeln, Fußball-Logik, Lauf-/Box-/Kraft-Blöcke, Yoga)
│       ├── Readiness.php    Bereitschafts-Score (ohne KI)
│       ├── Analysis.php     Trainings, Puls-/Laufzonen, Tagesdetails, Zusammenhänge, Auffälligkeiten
│       ├── Rating.php       Trainingsbewertung 1–100 mit Analyse (ohne KI)
│       ├── Lyfta.php        Lyfta-Abruf, Vorlieben, Gewichtssteigerung, Plan → Vorlage
│       ├── Calendar.php     Termine, Wiederholungen, Fußball-Rhythmus (MD-Logik)
│       ├── Coach.php        Coach-Chat, Planänderungen (Vorschlag/direkt)
│       ├── Yoga.php, YogaPoses.php   Einheiten, 36 Posen (eigene Strichfiguren), Tests
│       ├── Habits.php       Gewohnheiten, Serien, Monatsbericht, Erinnerungen
│       ├── WebPush.php, Notify.php   Push (VAPID, aes128gcm) & Mitteilungen
│       ├── GoogleAuth.php, GoogleHealth.php, Crypto.php   Fitbit über Google Health
│       ├── HealthIngest.php, Aggregator.php, Ics.php, Goals.php …
└── docs/
    ├── ANLEITUNG.md         Installation auf ALL-INKL
    ├── MODULE.md            Was kann welcher Tab (kurz erklärt)
    ├── GEMINI.md            KI-Schlüssel, Limits, Datenschutz
    ├── GOOGLE-HEALTH.md     Fitbit anbinden (+ optional Webhook)
    ├── LYFTA.md             Lyfta anbinden
    ├── KURZBEFEHL.md        iPhone-Kurzbefehl für Apple Health
    ├── TESTEN.md            Test-Checkliste für alles
    └── logo/                Logo-Varianten A, B, C
```

## Datenfluss

- **Fitbit Charge 6** → Google Health API → `cron.php` (alle 5 Min. schnell, stündlich komplett) → Minuten-Puls,
  Schlafphasen, HRV, SpO₂, Hauttemperatur, Atemfrequenz, Schritte/Kalorien je Stunde (Quelle `google`, hat Vorrang)
- **Lyfta** → alle 15 Min. → Trainings mit Sätzen; Tagesplan → Lyfta-Vorlage
- **Apple Health** (Läufe aus Strava, Gewicht, Ersatz) → Kurzbefehl → `ingest.php`
- Rohdaten → Tageswerte (ohne Doppelzählung) → Bereitschaft → **1 KI-Aufruf/Tag** → Plan

## Installation / Update

**Update 7 (Einstufungstest 90 min):** Anleitung, Changelog und Checkliste in `docs/UPDATE7.md`.

**Update 8 (Pflicht-Vereinsplan, Lyfta-Routinen, Trainings von Hand):** Anleitung, Changelog und Testschritte in `docs/UPDATE8.md`.

**Update 10 (Regelwerk, Wissensbasis, Foto-Analyse, Lern-Tab):** Anleitung, Changelog, Bugbericht, Testanleitung und Überblick über die Wissensbasis in `docs/UPDATE10.md`.


Diese Version ist eine **Neuinstallation der Datenbank** (alle `d3_`-Tabellen löschen, `schema.sql` ausführen).
Schritt für Schritt: **docs/ANLEITUNG.md**, danach **docs/TESTEN.md**.
