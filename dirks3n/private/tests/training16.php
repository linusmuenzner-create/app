<?php
/**
 * Update 16: Training-Tab – php private/tests/training16.php
 * Reine Rechnung (keine Datenbank-Änderungen):
 *  - Lauftyp-Erkennung (Titel, Zonen-Anteile, Länge, mittlerer Puls, ohne Puls = nicht erkennbar)
 *  - Bestzeiten 1/5/10 km aus einer Zeitreihe, nichts bei zu kurzer Strecke
 *  - Belastungsmodell CTL/ATL/TSB (Grenzwerte, konstante Last, Form aus dem Vortag)
 *  - Easy-Check, Verbesserungs-Bilanz, Wochen-Empfehlungen (Regeln)
 */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
$ok = 0; $all = 0;
$t = function (string $name, bool $pass, string $detail = '') use (&$ok, &$all) { $all++; if ($pass) $ok++; echo ($pass ? '[OK]   ' : '[FEHL] ') . $name . (!$pass && $detail !== '' ? '  – ' . $detail : '') . PHP_EOL; };

$zones = ['hr' => [['z' => 1, 'from' => 100], ['z' => 2, 'from' => 125], ['z' => 3, 'from' => 145], ['z' => 4, 'from' => 160], ['z' => 5, 'from' => 175]]];
$run = fn(array $o) => $o + ['id' => 1, 'title' => 'Laufen', 'km' => 8, 'min' => 45, 'avg_hr' => null, 'zones' => null, 'decoupling' => null];
$c = fn(array $o) => RunStats::classify($run($o), $zones)['type'];
$t('Titel „Parkrun“ = Wettkampf', $c(['title' => 'Parkrun Hamburg']) === 'wettkampf');
$t('Titel „6x800“ = Intervall', $c(['title' => 'Bahn 6x800']) === 'intervall');
$t('85 % Zone 1–2, 40 min = locker', $c(['zones' => ['hr' => [300, 1740, 300, 60, 0]], 'min' => 40]) === 'locker');
$t('85 % Zone 1–2, 60 min = Dauerlauf', $c(['zones' => ['hr' => [300, 2760, 500, 40, 0]], 'min' => 60]) === 'dauerlauf');
$t('60 % Zone 3–5 = Tempo', $c(['zones' => ['hr' => [100, 900, 1200, 400, 0]]]) === 'tempo');
$t('Wechselndes Tempo + 20 % Zone 4–5 = Intervall', $c(['zones' => ['hr' => [300, 1200, 500, 400, 100]], 'decoupling' => ['steady' => false]]) === 'intervall');
$t('18 km locker = langer Lauf', $c(['km' => 18, 'min' => 100, 'zones' => ['hr' => [600, 5000, 300, 0, 0]]]) === 'lang');
$t('Ohne Verlauf: Ø Puls 130 = locker', $c(['avg_hr' => 130]) === 'locker');
$t('Ohne Verlauf: Ø Puls 165 = Tempo', $c(['avg_hr' => 165]) === 'tempo');
$t('Ohne Puls: nicht erkennbar (nichts geraten)', $c([]) === null);
$ty = RunStats::typeOf($run(['id' => 7, 'avg_hr' => 130]), $zones, ['7' => 'tempo']);
$t('Deine Korrektur gilt vor der Automatik', $ty['type'] === 'tempo' && $ty['auto'] === false && $ty['auto_type'] === 'locker');

// Bestzeiten: 12 km, erste 6 km 5:00/km, dann 4:00/km
$rows = []; $dist = 0; $tt = 0;
while ($dist < 12000) { $v = $dist < 6000 ? 1000 / 300 : 1000 / 240; $tt += 5; $dist += $v * 5; $rows[] = ['t' => $tt, 'hr' => 150, 'speed' => $v, 'dist' => $dist, 'elev' => null, 'cad' => null]; }
$b = Laeufe::bestEfforts(Laeufe::prepare($rows));
$t('Bestzeit 1 km = 4:00 (±3 s)', abs(($b['1k'] ?? 0) - 240) <= 3, json_encode($b));
$t('Bestzeit 5 km = 20:00 (±10 s)', abs(($b['5k'] ?? 0) - 1200) <= 10, json_encode($b));
$t('Bestzeit 10 km zwischen 40 und 50 min', ($b['10k'] ?? 0) > 2400 && $b['10k'] < 3000);
$short = Laeufe::bestEfforts(Laeufe::prepare(array_slice($rows, 0, 200)));
$t('Kurzer Lauf: keine 5- und 10-km-Bestzeit', !isset($short['5k']) && !isset($short['10k']) && isset($short['1k']));
$t('Ohne Zeitreihe: keine Bestzeit', Laeufe::bestEfforts([]) === []);

// Belastungsmodell
$load = []; for ($i = 0; $i < 200; $i++) $load[date('Y-m-d', strtotime('2026-01-01') + $i * 86400)] = 50.0;
$p = TrainStats::pmc($load); $last = end($p);
$t('Konstante Last 50: CTL nähert sich 50', abs($last['ctl'] - 50) < 1.5, json_encode($last));
$t('Konstante Last: ATL ≈ 50, Form ≈ 0', abs($last['atl'] - 50) < 0.5 && abs($last['tsb']) < 2);
$p2 = TrainStats::pmc(['2026-01-01' => null, '2026-01-02' => 70.0, '2026-01-03' => 0.0]);
$t('Tage vor dem ersten Wert werden übersprungen', array_keys($p2) === ['2026-01-02', '2026-01-03']);
$t('Form am ersten Tag = 0 (aus dem Vortag)', $p2['2026-01-02']['tsb'] == 0.0);
$t('Nach harter Einheit ist Form negativ', $p2['2026-01-03']['tsb'] < 0);
$t('Form −40 = Überlastungsgefahr', TrainStats::tsbLabel(-40)['level'] === 'bad');
$t('Form ohne Daten = „keine Daten“', TrainStats::tsbLabel(null)['text'] === 'keine Daten');

// Easy-Check
$ms = [$run(['id' => 1, 'zones' => ['hr' => [300, 1800, 100, 0, 0]]]), $run(['id' => 2, 'zones' => ['hr' => [0, 600, 1500, 300, 0]]]), $run(['id' => 3, 'avg_hr' => 140])];
$types = [1 => ['type' => 'locker'], 2 => ['type' => 'locker'], 3 => ['type' => 'dauerlauf']];
$e = RunStats::easyCheck($ms, $types, $zones);
$t('Easy-Check: 3 geprüft, 1 zu hart', $e['n'] === 3 && count($e['too_hard']) === 1 && $e['too_hard'][0]['id'] === 2, json_encode($e));
$t('Easy-Check: Obergrenze Zone 2 = 144', $e['z2_top'] === 144);
$e2 = RunStats::easyCheck([$run(['id' => 4])], [4 => ['type' => 'locker']], $zones);
$t('Easy-Check ohne Puls: ehrlicher Hinweis', $e2['too_hard'] === [] && str_contains($e2['text'], 'Kein Puls'));

// Wochen-Empfehlungen
$f = ['sessions' => 5, 'minutes' => 300, 'km' => 30, 'load' => 600, 'load_prev_avg' => 400, 'planned' => 5, 'planned_done' => 5, 'easy_pct' => 85, 'run_min' => 200, 'sleep_h' => 7.8, 'hrv' => 60, 'resting_hr' => 50];
$t('Last +50 % = halten', TrainStats::recommend($f)['rule'] === 'last_hoch');
$t('Plan nur zu 40 % erledigt = weniger planen', TrainStats::recommend(['load' => 400, 'planned_done' => 2] + $f)['rule'] === 'plan_voll');
$t('Nur 60 % locker = langsamer', TrainStats::recommend(['load' => 400, 'easy_pct' => 60] + $f)['rule'] === 'zu_hart');
$t('Schlaf 6,2 h = Schlaf zuerst', TrainStats::recommend(['load' => 400, 'sleep_h' => 6.2] + $f)['rule'] === 'schlaf');
$t('Alles im Rahmen = so weitermachen', TrainStats::recommend(['load' => 420] + $f)['rule'] === 'gleich');
$t('Laufende Woche: keine Last-Warnung', TrainStats::recommend($f, true)['rule'] !== 'last_hoch');
$t('Leere Woche: ehrlich leer', TrainStats::recommend(['sessions' => 0, 'planned' => 0] + $f)['rule'] === 'leer');

// Bilanz
$tr = ['fix_pace' => ['trend' => ['verdict' => 'besser']], 'fix_hr' => ['trend' => null], 'ef' => ['trend' => ['verdict' => 'gleich']]];
$k = fn($o) => $o + ['n' => 5, 'km_week' => 20.0, 'decoupling' => null];
$bal = RunStats::balance($tr, $k([]), $k([]), [], [], []);
$v = array_column($bal['items'], 'verdict', 'name');
$t('Bilanz: Puls bei Tempo verbessert, EF stagniert', $v['Puls bei festem Tempo'] === 'verbessert' && $v['Effizienz (EF)'] === 'stagniert');
$t('Bilanz: fehlende Werte = „zu wenige Daten“', $v['Tempo bei festem Puls'] === 'zu wenige Daten' && $v['VO2max (Garmin)'] === 'zu wenige Daten');

echo PHP_EOL . "$ok/$all bestanden" . PHP_EOL;
exit($ok === $all ? 0 : 1);
