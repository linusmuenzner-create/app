<?php
/**
 * Sicherheitsprüfung gegen den laufenden Server (Update 13, TEIL D Punkt 9).
 * Aufruf: php private/tests/sicherheit.php http://127.0.0.1:8080 BENUTZER PASSWORT
 * Ändert keine Daten außer dem Rate-Limit-Zähler des Ingest-Endpunkts (wird am Ende zurückgesetzt).
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
[$_, $base, $user, $pass] = $argv + [null, 'http://127.0.0.1:8080', 'test', 'test12345678'];
$jar = tempnam(sys_get_temp_dir(), 'd3c');
$ok = 0; $all = 0;
function t(string $name, bool $cond, string $detail = ''): void { global $ok, $all; $all++; if ($cond) $ok++; echo ($cond ? '[OK]   ' : '[FEHL] ') . $name . ($cond || $detail === '' ? '' : '  – ' . $detail) . PHP_EOL; }
function req(string $method, string $url, ?string $body = null, array $headers = [], bool $cookies = true): array {
    global $jar; $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
    if ($cookies) { curl_setopt($c, CURLOPT_COOKIEJAR, $jar); curl_setopt($c, CURLOPT_COOKIEFILE, $jar); }
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    $r = (string)curl_exec($c); $hs = curl_getinfo($c, CURLINFO_HEADER_SIZE); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return ['code' => $code, 'head' => strtolower(substr($r, 0, $hs)), 'body' => substr($r, $hs)];
}
$api = $base . '/api.php?a=';
// 1) Ohne Login: Gesundheits- und Lern-Endpunkte geben 401
foreach (['body', 'body_ai', 'garmin_status', 'ingest_token', 'lern_home', 'lern_stats', 'nw', 'day'] as $a) {
    $r = req('GET', $api . $a, null, [], false); t("ohne Login 401: $a", $r['code'] === 401, (string)$r['code']);
}
// 2) Login
$s = json_decode(req('GET', $api . 'session')['body'], true);
$r = req('POST', $api . 'login', json_encode(['username' => $user, 'password' => $pass]), ['Content-Type: application/json', 'X-CSRF-Token: ' . ($s['csrf'] ?? '')]);
$login = json_decode($r['body'], true); $csrf = $login['csrf'] ?? ($s['csrf'] ?? '');
t('Login klappt', $r['code'] === 200, $r['code'] . ' ' . substr($r['body'], 0, 100));
// 3) no-store auf Gesundheitsseiten
foreach (['body', 'body_ai', 'garmin_status', 'ingest_token', 'bereitschaft', 'muster', 'kraft', 'laeufe', 'zonen', 'strava', 'garmin_diagnosis', 'home', 'laeufe16', 'train_load', 'train_weeks', 'train_ring', 'train_plan', 'body_theme&theme=schlaf', 'nw_questions', 'zielbild'] as $a) {
    $r = req('GET', $api . $a); t("Cache-Control no-store: $a", $r['code'] === 200 && str_contains($r['head'], 'no-store'), $r['code'] . ' ' . trim(preg_replace('/.*cache-control:([^\r\n]*).*/s', '$1', $r['head'])));
}
$r = req('GET', $api . 'strava'); t('Strava-Status ohne Secret/Token', !preg_match('/secret_enc|access_token|refresh_token|"secret"/i', $r['body']), substr($r['body'], 0, 80));
// 4) CSRF: schreibende Aktionen ohne Token werden abgelehnt
foreach (['body_ai', 'health_import', 'ingest_token', 'garmin_sync', 'lern_import_apply', 'nw_settings', 'event_save', 'vorschlag', 'zonen_save', 'strava_save', 'kraft_map', 'bereitschaft_weights', 'muster_hide', 'run_type', 'nw_q_session', 'nw_q_mark', 'zielbild_save', 'tt_assign'] as $a) {
    $r = req('POST', $api . $a, '{}', ['Content-Type: application/json']); t("CSRF fehlt → 403: $a", $r['code'] === 403, (string)$r['code']);
}
// 5) Upload: Typ und Größe
$H = ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf];
$r = json_decode(req('POST', $api . 'health_import', json_encode(['files' => [['name' => 'bild.png', 'b64' => base64_encode("\x89PNG\r\n\x1a\n" . str_repeat("\0", 50))]]]), $H)['body'], true);
t('Upload: falscher Typ abgelehnt', !empty($r['errors']) && empty($r['results']), json_encode($r));
$r = json_decode(req('POST', $api . 'health_import', json_encode(['files' => [['name' => 'x.exe.csv', 'b64' => base64_encode("MZ\x00\x01\x02" . str_repeat("\x03", 100))]]]), $H)['body'], true);
t('Upload: Binärdatei mit .csv abgelehnt', !empty($r['errors']), json_encode($r));
$r = json_decode(req('POST', $api . 'health_import', json_encode(['files' => [['name' => 'kaputt.fit', 'b64' => base64_encode(str_repeat('A', 40))]]]), $H)['body'], true);
t('Upload: kaputte FIT-Datei verständlich abgelehnt', !empty($r['errors']) && str_contains($r['errors'][0], 'FIT'), json_encode($r));
// 6) Ingest: falsches Token 401, Rate-Limit 429
$r = req('POST', $base . '/ingest.php', '{}', ['Authorization: Bearer falsch'], false); t('Ingest: falsches Token 401', $r['code'] === 401, (string)$r['code']);
$r = req('POST', $base . '/ingest.php', '{}', [], false); t('Ingest: ohne Token 401', $r['code'] === 401, (string)$r['code']);
$codes = []; for ($i = 0; $i < 65; $i++) $codes[] = req('POST', $base . '/ingest.php', '{}', ['Authorization: Bearer falsch'], false)['code'];
t('Ingest: Rate-Limit greift (429)', in_array(429, $codes, true), implode(',', array_unique($codes)));
Settings::set('ingest_rate', null);
// 7) Service Worker cached keine API
$sw = (string)file_get_contents(dirname(D3_PRIVATE) . '/public/sw.js');
t('Service Worker: alle .php-Aufrufe (API, Ingest) gehen am Cache vorbei', str_contains($sw, "endsWith('.php')) return") && !preg_match('/[\'"][^\'"]*\.php[\'"]/', preg_replace('/endsWith\(\'\.php\'\)/', '', $sw)));
// 8) Schlüssel nie im Frontend oder in Logs
$secretsFound = [];
$needles = array_filter([cfg('gemini_key'), cfg('ingest_token'), cfg('cron_key'), cfg('google_client_secret')], fn($v) => is_string($v) && strlen($v) >= 12);
$files = array_merge(glob(dirname(D3_PRIVATE) . '/public/*.{php,html,js,webmanifest}', GLOB_BRACE), glob(dirname(D3_PRIVATE) . '/public/assets/js/*.js'), glob(D3_PRIVATE . '/logs/*'));
foreach ($files as $f) { $txt = (string)@file_get_contents($f); foreach ($needles as $n) if (str_contains($txt, $n)) $secretsFound[] = basename($f); }
t('Schlüssel aus config.php stehen in keiner öffentlichen Datei und keinem Log', !$secretsFound, implode(', ', array_unique($secretsFound)));
$g = req('GET', $api . 'garmin_status');
t('Garmin-Status zeigt den Schlüssel nie im Klartext', $g['code'] === 200 && !preg_match('/"(api_)?key"\s*:\s*"[^"*]{12,}"/', $g['body']), substr($g['body'], 0, 120));
$r = req('GET', $base . '/../private/config.php', null, [], false); t('private/ ist nicht über das Web erreichbar', $r['code'] === 404 || $r['code'] === 403, (string)$r['code']);
@unlink($jar);
echo PHP_EOL . "$ok/$all bestanden." . PHP_EOL;
exit($ok === $all ? 0 : 1);
