<?php
/** Update 16: Ziele / Coach-Ehrlichkeit – php private/tests/ziele16.php (Transaktion, zurückgerollt) */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $d = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $d !== '' ? "  – $d" : '') . PHP_EOL; };
$before = Settings::get('goals16', null);
$aiBefore = Settings::get('ai_health_ok', null);
$dutyBefore = (int)Db::value('SELECT COUNT(*) FROM d3_duty_units');
$dutyHash = md5(json_encode(Db::all('SELECT * FROM d3_duty_units ORDER BY id')));
try {
    Settings::set('goals16', null);
    $tg = Zielbild::targets();
    $t('Standardziele: VO2max 80, 85 kg, 11 %, TMSnat 8.5.2027', $tg['vo2max'] === 80.0 && $tg['weight'] === 85.0 && $tg['body_fat'] === 11.0 && $tg['tms_date'] === '2027-05-08');
    $t('Rückrundenstart ohne Eingabe leer (keine Annahme)', $tg['football_restart'] === null);
    $v = Zielbild::view('2026-12-27');
    $t('VO2max 80 als Weltklasse eingeordnet', $v['vo2']['class'] === 'Weltklasse');
    $t('Ehrlicher Hinweis: nicht erreichbar, Wunsch bleibt', str_contains($v['vo2']['honest'], 'nicht erreichbar') && str_contains($v['vo2']['honest'], 'Wunsch bleibt gespeichert'));
    $t('Wunsch bleibt gespeichert (Ziel unverändert 80)', $v['vo2']['target'] === 80.0);
    if ($v['vo2']['now'] !== null) {
        $p = array_column($v['vo2']['paths'], null, 'name');
        $t('Drei Wege vorsichtig < wahrscheinlich < ehrgeizig', $p['vorsichtig']['in_12m'] < $p['wahrscheinlich']['in_12m'] && $p['wahrscheinlich']['in_12m'] < $p['ehrgeizig']['in_12m']);
        $t('Auch der ehrgeizige Weg erreicht 80 nicht in 12 Monaten', $p['ehrgeizig']['in_12m'] < 80);
    } else $t('VO2max ohne Daten: „nicht geliefert“', str_contains($v['vo2']['text'], 'nicht geliefert'));
    $t('VO2max-Einordnung 50 = gut', Zielbild::vo2Class(50) === 'gut');
    $b = $v['body'];
    $t('Fettfreie Zielmasse 85 × 0,89 = 75,7 kg', abs($b['target_lean'] - 75.7) < 0.05);
    $t('Messwarnung Körperfett vorhanden', str_contains($b['warning'], 'schwanken'));
    if ($b['lean'] !== null) $t('Fettfreie Masse aus gemessenen Werten', abs($b['lean'] - round($b['weight'] * (1 - $b['body_fat'] / 100), 1)) < 0.05);
    $f = $v['football'];
    $t('Fußball offen: Rückrundenstart genannt, keine Phase', in_array('Rückrundenstart', $f['open'], true) && $f['phase'] === null && $f['phases'] === []);
    Zielbild::save(['football_restart' => '2027-02-27']);
    $ph = Zielbild::phases('2027-02-27');
    $t('Drei Phasen rückwärts, enden am Tag vor dem Start', count($ph) === 3 && $ph[2]['to'] === '2027-02-26' && $ph[0]['from'] === '2026-12-05');
    $t('Phasen lückenlos', $ph[1]['from'] === Kern::addDays($ph[0]['to'], 1) && $ph[2]['from'] === Kern::addDays($ph[1]['to'], 1));
    $v2 = Zielbild::view('2027-02-20');
    $t('Eine Woche vorher: Phase wettkampfnah', ($v2['football']['phase']['key'] ?? '') === 'vorbereitung' && $v2['football']['days_left'] === 7);
    $v3 = Zielbild::view('2027-03-05');
    $t('Nach Start: Rückrunde läuft, Entlastung vor Spielen', ($v3['football']['phase']['key'] ?? '') === 'saison' && str_contains($v3['football']['phase']['focus'], 'Tag vor dem Spiel'));
    $threw = false; try { Zielbild::save(['football_restart' => '27.02.2027']); } catch (InvalidArgumentException $e) { $threw = true; }
    $t('Ungültiges Datum abgelehnt', $threw);
    $threw = false; try { Zielbild::save(['vo2max' => '150']); } catch (InvalidArgumentException $e) { $threw = true; }
    $t('Unsinniges VO2max-Ziel abgelehnt', $threw);
    Zielbild::save(['vo2max' => '62,5']);
    $t('Komma-Eingabe 62,5 gespeichert', Zielbild::targets()['vo2max'] === 62.5);
    $t('TMSnat-Countdown 27.12.2026 → 132 Tage', Zielbild::tms(Zielbild::targets(), '2026-12-27')['days_left'] === 132);
    $t('Wochenfokus kurz vor TMSnat: Lernen hat Vorrang', Zielbild::view('2027-04-10')['focus']['rule'] === 'tms');
    $t('Regeln: Pflicht nie verändert, Extras nur als Entwurf', str_contains(implode(' ', $v['rules']), 'nie verändert') && str_contains(implode(' ', $v['rules']), 'Entwurf'));
    Settings::set('ai_health_ok', false);
    $pp = Zielbild::forPrompt();
    $t('Ohne Freigabe: keine Gesundheitswerte an die KI', $pp['vo2max']['jetzt'] === null && $pp['koerper']['jetzt_gewicht'] === null && $pp['koerper']['jetzt_koerperfett'] === null);
    Settings::set('ai_health_ok', true);
    $pp = Zielbild::forPrompt();
    $t('Mit Freigabe: zusammengefasste Werte, keine Rohreihen', !str_contains(json_encode($pp), 'series'));
    $t('Pflicht-Einheiten unverändert', (int)Db::value('SELECT COUNT(*) FROM d3_duty_units') === $dutyBefore && md5(json_encode(Db::all('SELECT * FROM d3_duty_units ORDER BY id'))) === $dutyHash);
    $txt = json_encode(Zielbild::view(), JSON_UNESCAPED_UNICODE);
    $t('Keine Emojis in den Texten', !preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $txt));
} finally {
    Settings::set('goals16', $before);
    if ($aiBefore === null) Db::run("DELETE FROM d3_settings WHERE k = 'ai_health_ok'"); else Settings::set('ai_health_ok', $aiBefore);
    CoachContext::invalidate();
}
echo PHP_EOL . "$ok/$all bestanden" . PHP_EOL;
exit($ok === $all ? 0 : 1);
