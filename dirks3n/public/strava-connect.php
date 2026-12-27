<?php
/**
 * dirks3n – Startet die Verbindung mit Strava (offizielles OAuth, nur Lesen).
 * Nur für angemeldete Nutzer. Leitet zu Strava weiter.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/private/src/bootstrap.php';

Http::requireHttps();
Http::securityHeaders();

if (Auth::userId() === null) {
    header('Location: ./');
    exit;
}
Migrate::run();
if (!Strava::configured()) {
    header('Location: ./#/einstellungen/strava');
    exit;
}
header('Location: ' . Strava::authorizationUrl());
