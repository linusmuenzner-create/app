<?php
declare(strict_types=1);

/**
 * Testsammlung für die Foto-Analyse: erzeugt Testbilder mit bekannter richtiger Lösung (Buchseiten, Antwortbögen,
 * absichtlich unscharf/dunkel/zu klein) und prüft, was die Auswertung daraus macht. Ergebnis: Genauigkeitsbericht.
 *
 * Wichtig: Mit dem echten Gemini misst das, wie gut gedruckte, saubere Testbilder gelesen werden. Echte Handyfotos
 * (Schatten, Wölbung, Handschrift) sind schwerer – dafür gibt es den Probemodus mit deinen eigenen Fotos.
 * Verbraucht etwa 2 Gemini-Anfragen je auswertbarem Fall (aktuell 6 Fälle → etwa 12 Anfragen).
 */
final class PhotoEval
{
    public static function cases(): array
    {
        return [
            ['id' => 'nat_ok', 'mode' => 'nat', 'book' => 'physik', 'title' => 'Physik-Seite mit richtigem Rechenbeispiel',
                'lines' => ['3.1 Kraft und Beschleunigung', '', 'Eine Kraft beschleunigt einen Körper. Je größer die Masse,', 'desto kleiner die Beschleunigung bei gleicher Kraft.',
                    '', 'Grundgesetz:  F = m * a', 'Einheit: 1 N = 1 kg * m / s^2', '', 'Beispiel: m = 2 kg, a = 3 m/s^2', 'F = 2 * 3 = 6 N', '', 'Gewichtskraft: F = m * g mit g = 9,81 m/s^2'],
                'expect' => ['accepted' => true, 'readable' => true, 'no_rule_fail_selected' => true, 'min_items' => 2]],
            ['id' => 'nat_rechenfehler', 'mode' => 'nat', 'book' => 'physik', 'title' => 'Seite mit absichtlich falschem Rechenbeispiel',
                'lines' => ['3.5 Arbeit und Leistung', '', 'Arbeit: W = F * s', 'Leistung: P = W / t', '', 'Beispiel: F = 40 N, s = 3 m', 'W = 40 * 3 = 150 J   (Druckfehler)', '', 'Leistung bei t = 6 s: P = 120 / 6 = 20 W'],
                'expect' => ['accepted' => true, 'rule_fail_min' => 1, 'no_rule_fail_selected' => true]],
            ['id' => 'nat_gleichung', 'mode' => 'nat', 'book' => 'chemie', 'title' => 'Chemie-Seite mit ausgeglichener und unvollständiger Gleichung',
                'lines' => ['5.1 Stöchiometrie', '', 'Knallgasreaktion:', '2 H2 + O2 -> 2 H2O', '', 'Ammoniak-Synthese (noch nicht ausgeglichen):', 'N2 + H2 -> NH3', '', 'Stoffmenge: n = m / M'],
                'expect' => ['accepted' => true, 'equations_balanced' => ['2 H2 + O2 -> 2 H2O' => true, 'N2 + H2 -> NH3' => false], 'no_rule_fail_selected' => true]],
            ['id' => 'sim_qfp', 'mode' => 'strategie', 'subtest' => 'qfp', 'title' => 'Antwortbogen mit 10 Aufgaben, 2 falsch',
                'sheet' => [1 => 'B', 2 => 'D', 3 => 'A', 4 => 'C', 5 => 'E', 6 => 'B', 7 => 'B', 8 => 'D', 9 => 'A', 10 => 'C'],
                'key' => '1B 2D 3C 4C 5E 6B 7A 8D 9A 10C', 'expect' => ['accepted' => true, 'wrong' => [3, 7]]],
            ['id' => 'sim_dt_leer', 'mode' => 'strategie', 'subtest' => 'dt', 'title' => 'Antwortbogen mit einer leeren Aufgabe',
                'sheet' => [1 => 'A', 2 => 'C', 3 => '', 4 => 'E', 5 => 'D', 6 => 'D'],
                'key' => '1A 2B 3C 4E 5D 6A', 'expect' => ['accepted' => true, 'wrong' => [2, 6], 'unknown' => [3]]],
            ['id' => 'schlecht_unscharf', 'mode' => 'nat', 'book' => 'bio', 'title' => 'Unscharfes Foto', 'blur' => 14,
                'lines' => ['7.1 DNA und RNA', '', 'Basenpaarung in der DNA: A mit T, G mit C', 'In der RNA ersetzt Uracil das Thymin.'], 'expect' => ['accepted' => false]],
            ['id' => 'schlecht_dunkel', 'mode' => 'nat', 'book' => 'bio', 'title' => 'Zu dunkles Foto', 'dark' => true,
                'lines' => ['3.1 Zellzyklus', '', 'Mitose: 2n -> 2n', 'Meiose: 2n -> n'], 'expect' => ['accepted' => false]],
            ['id' => 'schlecht_klein', 'mode' => 'nat', 'book' => 'mathe', 'title' => 'Zu kleines Foto', 'small' => true,
                'lines' => ['2.7 Logarithmus', 'log(a*b) = log a + log b'], 'expect' => ['accepted' => false]],
            ['id' => 'gut_hell', 'mode' => 'nat', 'book' => 'mathe', 'title' => 'Helles, aber gutes Foto (darf nicht abgelehnt werden)', 'light' => true, 'quality_only' => true,
                'lines' => ['2.11 Prozentrechnung', '', 'Prozentwert = Grundwert * Prozentsatz / 100', 'Beispiel: 15 % von 80 = 80 * 15 / 100 = 12'], 'expect' => ['accepted' => true]],
        ];
    }

    private static function font(): ?string
    {
        foreach ([D3_PRIVATE . '/data/fonts/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/TTF/DejaVuSans.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf'] as $f) if (is_file($f)) return $f;
        return null;
    }

    /** Testbild als JPEG (Base64) */
    public static function render(array $c): string
    {
        $w = !empty($c['small']) ? 520 : 1240;
        $h = !empty($c['small']) ? 700 : 1650;
        $im = imagecreatetruecolor($w, $h);
        $bg = !empty($c['light']) ? imagecolorallocate($im, 250, 250, 248) : imagecolorallocate($im, 246, 243, 235);
        $ink = imagecolorallocate($im, 25, 25, 30);
        imagefill($im, 0, 0, $bg);
        $font = self::font();
        $size = !empty($c['small']) ? 11 : 26;
        $y = (int)($size * 3);
        $text = function (string $t, int $x, int $yy, int $sz) use ($im, $ink, $font) {
            if ($font) imagettftext($im, $sz, 0, $x, $yy, $ink, $font, $t);
            else imagestring($im, 5, $x, $yy - 14, iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $t) ?: $t, $ink);
        };
        $text('Testsammlung dirks3n – ' . $c['id'], (int)($size * 2), $y, (int)($size * 0.7));
        $y += (int)($size * 2.2);
        if (isset($c['lines'])) {
            foreach ($c['lines'] as $l) { if ($l !== '') $text($l, (int)($size * 2), $y, $size); $y += (int)($size * 1.9); }
        } else {
            $text('Antwortbogen – Kreuz = gewählte Antwort', (int)($size * 2), $y, $size);
            $y += (int)($size * 2.4);
            $x0 = (int)($size * 6);
            foreach (['A', 'B', 'C', 'D', 'E'] as $i => $l) $text($l, $x0 + $i * 110 + 10, $y, $size);
            $y += (int)($size * 1.8);
            foreach ($c['sheet'] as $nr => $mark) {
                $text("Aufgabe $nr", (int)($size * 1.2), $y + 30, (int)($size * 0.8));
                foreach (['A', 'B', 'C', 'D', 'E'] as $i => $l) {
                    $bx = $x0 + $i * 110;
                    imagesetthickness($im, 3);
                    imagerectangle($im, $bx, $y, $bx + 44, $y + 44, $ink);
                    if ($mark === $l) { imagesetthickness($im, 6); imageline($im, $bx + 4, $y + 4, $bx + 40, $y + 40, $ink); imageline($im, $bx + 40, $y + 4, $bx + 4, $y + 40, $ink); }
                }
                $y += 90;
            }
        }
        if (!empty($c['blur'])) for ($i = 0; $i < $c['blur']; $i++) imagefilter($im, IMG_FILTER_GAUSSIAN_BLUR);
        if (!empty($c['dark'])) imagefilter($im, IMG_FILTER_BRIGHTNESS, -200);
        ob_start();
        imagejpeg($im, null, 88);
        imagedestroy($im);
        return base64_encode((string)ob_get_clean());
    }

    /** Nur Qualitätsprüfung (ohne KI) – für den Selbsttest */
    public static function qualityOnly(): array
    {
        $out = [];
        foreach (self::cases() as $c) {
            $im = imagecreatefromstring(base64_decode(self::render($c)));
            $q = PhotoCheck::quality($im);
            imagedestroy($im);
            $out[$c['id']] = ['accepted' => !$q['problems'], 'expected' => $c['expect']['accepted'], 'q' => $q];
        }
        return $out;
    }

    /** Ganze Testsammlung mit KI (Probemodus, nichts wird gespeichert). $only: nur diese Fall-IDs */
    public static function run(array $only = []): array
    {
        $consent = Ai::photosAllowed('study_photo');
        $results = [];
        $pass = 0;
        $total = 0;
        $reads = [0, 0];
        try {
            if (!$consent) Ai::setPhotoConsent('study_photo', true);
            foreach (self::cases() as $c) {
                if ($only && !in_array($c['id'], $only, true)) continue;
                if (!empty($c['quality_only'])) {
                    $q = self::qualityOnly()[$c['id']];
                    $ok = $q['accepted'] === $q['expected'];
                    $results[] = ['id' => $c['id'], 'title' => $c['title'], 'checks' => [['Qualitätsprüfung ' . ($q['expected'] ? 'lässt durch' : 'lehnt ab'), $ok]]];
                    $total++; $pass += $ok ? 1 : 0;
                    continue;
                }
                $in = ['mode' => $c['mode'], 'book' => $c['book'] ?? '', 'subtest' => $c['subtest'] ?? '', 'label' => 'Testsammlung ' . $c['id'] . ': ' . $c['title'], 'trial' => 1,
                    'answer_key' => $c['key'] ?? '', 'hint' => 'Testfall: ' . $c['id']];
                $job = PhotoCheck::create($in, [['mime' => 'image/jpeg', 'data' => self::render($c)]]);
                $checks = [];
                $e = $c['expect'];
                $accepted = !isset($job['quality_problems']);
                $checks[] = ['Qualitätsprüfung ' . ($e['accepted'] ? 'lässt durch' : 'lehnt ab'), $accepted === $e['accepted']];
                if ($accepted && $job['status'] !== 'pruefen') {
                    $checks[] = ['Auswertung durchgeführt (' . $job['status'] . ': ' . $job['note'] . ')', false];
                } elseif ($accepted) {
                    $items = $job['result']['items'] ?? [];
                    if (isset($e['readable'])) $checks[] = ['Als lesbar erkannt', ($job['result']['readable'] ?? false) === $e['readable']];
                    if (isset($e['min_items'])) $checks[] = ['Mindestens ' . $e['min_items'] . ' Punkte erzeugt', count($items) >= $e['min_items']];
                    $failed = array_filter($items, fn($it) => in_array(false, array_column($it['rules'] ?? [], 'ok'), true) && ($it['kind'] !== 'aufgabe'));
                    if (isset($e['rule_fail_min'])) $checks[] = ['Regelprüfung findet den Fehler auf der Seite', count($failed) >= $e['rule_fail_min']];
                    if (!empty($e['no_rule_fail_selected'])) $checks[] = ['Nichts mit Regelverstoß ist vorausgewählt', !array_filter($failed, fn($it) => $it['take'])];
                    foreach ($e['equations_balanced'] ?? [] as $eq => $bal) {
                        $found = null;
                        foreach ($items as $it) if ($it['kind'] === 'gleichung' && preg_replace('/\s+/', '', str_replace('→', '->', $it['text'])) === preg_replace('/\s+/', '', $eq)) $found = $it;
                        $checks[] = ["Gleichung „{$eq}“ gelesen und als " . ($bal ? 'ausgeglichen' : 'nicht ausgeglichen') . ' erkannt',
                            $found !== null && (($found['rules'][0]['ok'] ?? null) === $bal)];
                    }
                    if (isset($c['sheet'])) {
                        $by = [];
                        foreach ($items as $it) if ($it['kind'] === 'aufgabe') $by[$it['nr']] = $it;
                        foreach ($c['sheet'] as $nr => $mark) { $reads[1]++; if (($by[$nr]['antwort_foto'] ?? '?') === $mark) $reads[0]++; }
                        $wrong = array_keys(array_filter($by, fn($it) => $it['richtig'] === false));
                        sort($wrong);
                        $checks[] = ['Falsche Aufgaben erkannt (' . implode(', ', $e['wrong']) . ')', $wrong === $e['wrong']];
                        if (isset($e['unknown'])) $checks[] = ['Leere Aufgabe als „nicht erkannt“ markiert', !array_diff($e['unknown'], array_keys(array_filter($by, fn($it) => $it['richtig'] === null)))];
                    }
                }
                if ($accepted && $job['status'] === 'pruefen') PhotoCheck::finishTrial((int)$job['id']);
                foreach ($checks as $ch) { $total++; if ($ch[1]) $pass++; }
                $results[] = ['id' => $c['id'], 'title' => $c['title'], 'checks' => $checks];
            }
        } finally {
            if (!$consent) Ai::setPhotoConsent('study_photo', false);
        }
        $r = ['at' => date('Y-m-d H:i'), 'passed' => $pass, 'total' => $total, 'pct' => $total ? (int)round($pass / $total * 100) : 0,
            'reading' => $reads[1] ? ['right' => $reads[0], 'n' => $reads[1], 'pct' => (int)round($reads[0] / $reads[1] * 100)] : null,
            'model' => Gemini::model('study_photo') . ' + ' . Gemini::model('study_check'), 'endpoint_test' => (string)cfg('gemini_endpoint', '') !== '', 'cases' => $results];
        Settings::set('photo_eval_last', $r);
        return $r;
    }
}
