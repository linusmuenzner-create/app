<?php
/**
 * dirks3n – Rückkehr von Strava nach der Freigabe (Redirect-URL).
 * Prüft den Einmal-Code (state, 10 Minuten gültig), speichert die Tokens verschlüsselt und lädt die ersten Aktivitäten.
 * Wie bei Google wird hier keine Login-Sitzung verlangt (iOS öffnet den Login oft in einem eigenen Fenster);
 * geschützt ist der Vorgang durch den zufälligen, einmal gültigen state, den nur ein angemeldeter Nutzer erzeugen kann.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/private/src/bootstrap.php';

Http::requireHttps();
Http::securityHeaders();
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'");
header('Cache-Control: private, no-store');

$ok = false;
$msg = '';
$state = (string)($_GET['state'] ?? '');
$code = (string)($_GET['code'] ?? '');
$error = (string)($_GET['error'] ?? '');

if ($error !== '') {
    $msg = $error === 'access_denied' ? 'Du hast den Zugriff abgelehnt. Du kannst es jederzeit in dirks3n erneut versuchen.' : 'Strava meldet einen Fehler.';
} elseif (!preg_match('/^[0-9a-f]{64}$/', $state) || $code === '' || strlen($code) > 200) {
    $msg = 'Ungültige Rückkehr von Strava.';
} else {
    try {
        Migrate::run();
        Strava::handleCallback($state, $code, (string)($_GET['scope'] ?? ''));
        $ok = true;
        try {
            $r = Strava::sync(6);
            $msg = 'Verbunden! ' . ($r['ok'] ? $r['message'] : 'Die Aktivitäten werden beim nächsten Cronjob geladen.') . ' Ältere Läufe lädt der Cronjob in den nächsten Stunden nach.';
        } catch (Throwable $e) {
            $msg = 'Verbunden! Die Aktivitäten werden beim nächsten Cronjob geladen.';
        }
    } catch (Throwable $e) {
        app_log('Strava-Verbindung: ' . $e->getMessage());
        $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Die Verbindung hat nicht geklappt. Bitte erneut versuchen.';
    }
}
?><!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>dirks3n · Strava</title>
<style>body{font:17px/1.5 -apple-system,system-ui,sans-serif;margin:0;padding:32px 20px;background:#f5f5f7;color:#1d1d1f}main{max-width:520px;margin:auto;background:#fff;border-radius:20px;padding:24px}
a{display:inline-block;margin-top:16px;padding:12px 20px;border-radius:12px;background:#1d1d1f;color:#fff;text-decoration:none;min-height:44px;box-sizing:border-box}
@media (prefers-color-scheme:dark){body{background:#000;color:#f5f5f7}main{background:#1c1c1e}a{background:#f5f5f7;color:#000}}</style></head>
<body><main><h1 style="font-size:22px;margin:0 0 8px"><?= $ok ? 'Strava verbunden' : 'Strava nicht verbunden' ?></h1>
<p><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></p>
<a href="./#/einstellungen/strava">Zurück zu dirks3n</a></main></body></html>
