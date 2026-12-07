<?php
/**
 * dirks3n – Konfiguration
 *
 * 1. Diese Datei kopieren und als "config.php" im selben Ordner speichern.
 * 2. Alle Werte mit "ÄNDERN" ausfüllen.
 * 3. config.php liegt im Ordner "private" und ist von außen NICHT erreichbar.
 *    Lade sie niemals in den Ordner "public" hoch und committe sie nie in Git.
 */
return [
    // Datenbank (aus dem KAS: Datenbanken → Datenbank anlegen)
    'db' => [
        'host'     => 'localhost',
        'name'     => 'd0xxxxxx',          // ÄNDERN: Datenbankname
        'user'     => 'd0xxxxxx',          // ÄNDERN: Datenbank-Benutzer (bei ALL-INKL = Datenbankname)
        'password' => 'ÄNDERN',            // ÄNDERN: Datenbank-Passwort
    ],

    // Zeitzone für alle Datumsangaben
    'timezone' => 'Europe/Berlin',

    // Öffentliche Adresse der App (ohne Schrägstrich am Ende)
    'base_url' => 'https://dirks3n.munzner.net',

    // Einmal-Schlüssel für die Ersteinrichtung (setup.php). Lange Zufallszeichenkette.
    // Nach der Einrichtung ist setup.php automatisch gesperrt.
    'setup_key' => 'ÄNDERN-zufaellige-zeichen-1',

    // Geheimer Token für den iPhone-Kurzbefehl (Datenübertragung). Mind. 32 Zeichen.
    'ingest_token' => 'ÄNDERN-zufaellige-zeichen-2',

    // Geheimer Schlüssel für die Cronjobs (cron.php?key=...). Mind. 32 Zeichen.
    'cron_key' => 'ÄNDERN-zufaellige-zeichen-3',

    // ---------------------------------------------------------------------------
    // KI-Anbieter: 'gemini' (Google, kostenloser Tarif möglich) oder 'claude' (Anthropic)
    // Anleitung: docs/GEMINI.md
    // ---------------------------------------------------------------------------
    'ai_provider' => 'gemini',

    // Google AI Studio → "Get API key" (aistudio.google.com/apikey)
    'gemini_api_key' => '',

    // Modelle: 'default' für Entscheidung/Coach, 'light' für kleine Aufgaben.
    // Die "-latest"-Namen zeigen immer auf das aktuelle Modell. Prüfen: Profil → KI → "Verbindung testen".
    'gemini_models' => [
        'default' => 'gemini-flash-latest',
        'light'   => 'gemini-flash-lite-latest',
        // Ersatz, wenn das Hauptmodell überlastet ist (Fehler 503). Mehrere möglich.
        'fallback' => ['gemini-flash-lite-latest'],
    ],

    // Eigene Obergrenze pro Tag, damit du sicher im kostenlosen Kontingent bleibst
    'gemini_daily_limit' => 40,

    // Claude API (console.anthropic.com → API Keys). Nur nötig, wenn ai_provider = 'claude'.
    'anthropic_api_key' => '',

    // Welches Modell wofür (Variante B: Mix)
    'models' => [
        'decision'      => 'claude-sonnet-5-5', // tägliche Trainingsentscheidung
        'coach'         => 'claude-sonnet-5-5', // KI-Coach (späteres Modul)
        'body_photo'    => 'claude-sonnet-5-5', // Körperfoto (späteres Modul)
        'food_photo'    => 'claude-haiku-5-5',  // Essensfoto (späteres Modul)
        'calendar_chat' => 'claude-haiku-5-5',  // Wochen-Chat (späteres Modul)
        'translate'     => 'claude-haiku-5-5',  // kleine Aufgaben
        'habit_report'  => 'claude-haiku-5-5',  // Monatsbericht Gewohnheiten (1× pro Monat)
    ],

    // Harte Kostengrenze pro Kalendermonat in US-Dollar (4,30 $ ≈ 4 €). Danach nur noch Regeln.
    'ai_monthly_budget_usd' => 4.30,

    // Bis wann spätestens entschieden wird, falls morgens keine Daten kamen (Uhrzeit, 24h)
    'decision_deadline_hour' => 10,

    // Wie oft du die Tagesentscheidung pro Tag manuell neu anfordern darfst
    'max_regenerations_per_day' => 3,

    // Login: Sitzung bleibt so viele Tage gültig (für die Home-Bildschirm-App praktisch)
    'session_days' => 30,

    // ---------------------------------------------------------------------------
    // Fitbit Charge 6 über die Google Health API (Anleitung: docs/GOOGLE-HEALTH.md)
    // ---------------------------------------------------------------------------

    // Schlüssel zum Verschlüsseln der Google-Tokens in der Datenbank: 64 Hex-Zeichen.
    // Erzeugen (Mac-Terminal): openssl rand -hex 32
    // NICHT mehr ändern, sobald du verbunden bist (sonst musst du dich neu verbinden).
    'encryption_key' => '',

    // Aus der Google Cloud Console → Google Auth Platform → Clients
    'google' => [
        'client_id'     => '',   // endet auf .apps.googleusercontent.com
        'client_secret' => '',   // beginnt mit GOCSPX-
        'redirect_uri'  => 'https://dirks3n.munzner.net/google-callback.php',
    ],

    // Wie viele Tage beim ersten Verbinden nachgeladen werden
    'google_backfill_days' => 90,

    // ---------------------------------------------------------------------------
    // Lyfta (Krafttraining) – Anleitung: docs/LYFTA.md
    // Schlüssel: my.lyfta.app → Community → API (wird nur EINMAL angezeigt!)
    // ---------------------------------------------------------------------------
    'lyfta_api_key' => '',
    // Lyfta liefert Uhrzeiten ohne Zeitzone (meist UTC). Steht ein Training im Trainings-Tab
    // 1–2 Stunden daneben, hier auf false stellen.
    'lyfta_time_utc' => true,

    // ---------------------------------------------------------------------------
    // Optional: Google-Health-Webhook ("neue Daten da") – docs/GOOGLE-HEALTH.md
    // Lange Zufallszeichenkette (z. B. openssl rand -hex 24). Leer = Webhook aus.
    // ---------------------------------------------------------------------------
    'google_webhook_secret' => '',

    // Optional: Kontakt für Push-Dienste (Apple/Google). Leer = base_url wird verwendet.
    // Beispiel: 'mailto:deine-adresse@example.com'
    'push_contact' => '',
];
