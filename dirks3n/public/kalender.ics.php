<?php
/**
 * dirks3n – Kalender-Abo für Apple Kalender (nur lesen, optional).
 * Liefert Training, Lernblöcke und eigene Termine aus dirks3n als ICS-Feed.
 * Aus: bis du es im Profil einschaltest. Schutz: langer Zufallsschlüssel in der Adresse (?k=…).
 * Datensparsam: Titel ohne Details, keine Gesundheitswerte, keine importierten Fremdtermine.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/private/src/bootstrap.php';

Http::securityHeaders();
$key = (string)Settings::get('ical_feed_key', '');
$given = (string)($_GET['k'] ?? '');
if ($key === '' || strlen($given) < 32 || !hash_equals($key, $given)) {
    http_response_code(404);
    exit;
}

$from = now()->modify('-14 days')->format('Y-m-d');
$to = now()->modify('+60 days')->format('Y-m-d');
$esc = fn(string $s) => str_replace(["\\", ";", ",", "\r", "\n"], ["\\\\", "\;", "\\,", '', '\\n'], $s);
$dt = fn(string $s) => (new DateTimeImmutable($s))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//dirks3n//Kalender//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
    'X-WR-CALNAME:dirks3n', 'X-PUBLISHED-TTL:PT30M', 'REFRESH-INTERVAL;VALUE=DURATION:PT30M'];
foreach (Calendar::range($from, $to)['events'] as $e) {
    if ($e['origin'] === 'ics') continue; // Fremdtermine nicht zurückspiegeln
    $lines[] = 'BEGIN:VEVENT';
    $lines[] = 'UID:' . md5($e['key']) . '@dirks3n';
    $lines[] = 'DTSTAMP:' . $dt(now()->format('Y-m-d H:i:s'));
    if ($e['all_day']) {
        $lines[] = 'DTSTART;VALUE=DATE:' . substr(str_replace('-', '', $e['start_at']), 0, 8);
        $lines[] = 'DTEND;VALUE=DATE:' . (new DateTimeImmutable(substr($e['start_at'], 0, 10)))->modify('+1 day')->format('Ymd');
    } else {
        $lines[] = 'DTSTART:' . $dt($e['start_at']);
        $lines[] = 'DTEND:' . $dt($e['end_at']);
    }
    $lines[] = 'SUMMARY:' . $esc(mb_substr($e['title'], 0, 120));
    $lines[] = 'CATEGORIES:' . $esc(Calendar::LAYERS[$e['layer']] ?? 'Termin');
    $lines[] = 'END:VEVENT';
}
$lines[] = 'END:VCALENDAR';
// Zeilen nach RFC 5545 auf 75 Bytes falten
$out = '';
foreach ($lines as $l) {
    while (strlen($l) > 74) {
        $cut = 74;
        while ($cut > 0 && (ord($l[$cut]) & 0xC0) === 0x80) $cut--; // nicht mitten in einem UTF-8-Zeichen trennen
        $out .= substr($l, 0, $cut) . "\r\n";
        $l = ' ' . substr($l, $cut);
    }
    $out .= $l . "\r\n";
}
header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: private, max-age=900');
echo $out;
