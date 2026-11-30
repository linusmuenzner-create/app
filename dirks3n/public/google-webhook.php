<?php
/**
 * dirks3n – Webhook für die Google Health API ("Neue Daten sind da").
 * Google meldet hier neue Daten (z. B. Schlaf, Schritte). dirks3n antwortet sofort
 * und holt die Daten danach selbst ab. Die Meldung enthält keine Gesundheitsdaten.
 *
 * Schutz: Google sendet den in der Subscriber-Einrichtung hinterlegten Wert im Header "Authorization".
 * Er muss mit 'google_webhook_secret' in private/config.php übereinstimmen (sonst 401).
 * Einrichtung: docs/GOOGLE-HEALTH.md → "Webhook (optional)".
 */
declare(strict_types=1);

require dirname(__DIR__) . '/private/src/bootstrap.php';

Http::securityHeaders();
header('Content-Type: application/json');

if (Http::method() !== 'POST') {
    Http::error('POST erwartet', 405);
}
$secret = (string)cfg('google_webhook_secret', '');
$given = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$given = preg_replace('/^Bearer\s+/i', '', trim((string)$given));
if ($secret === '' || !hash_equals($secret, (string)$given)) {
    http_response_code(401);
    echo '{"error":"unauthorized"}';
    exit;
}

$raw = (string)file_get_contents('php://input', false, null, 0, 65536);
$body = json_decode($raw, true);
if (is_array($body) && ($body['type'] ?? '') === 'verification') {
    // Prüfanfrage beim Einrichten des Subscribers
    http_response_code(201);
    echo '{}';
    exit;
}

// Merken, dass neue Daten da sind; Antwort sofort senden, dann kurz abrufen
Settings::set('google_dirty', true);
Settings::set('google_webhook_last', now()->format('Y-m-d H:i:s'));
http_response_code(204);
Http::finishEarly();

try {
    $last = Settings::get('google_fast_sync');
    if (GoogleAuth::configured() && GoogleAuth::isConnected() && (!$last || strtotime((string)$last) < time() - 60)) {
        GoogleHealth::syncFast(20);
        if ((int)now()->format('G') < 12 && !Decision::get(today()) && (Aggregator::dayValues(today())['sleep_min'] ?? 0) > 0) {
            Decision::make(today());
        }
    }
} catch (Throwable $e) {
    app_log('Webhook-Abruf: ' . $e->getMessage());
}
