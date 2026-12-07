<?php
declare(strict_types=1);

/**
 * Ernährung – bewusst einfach: Kalorien und Eiweiß pro Tag.
 * Schnelleingabe (Zahlen oder ein früheres Essen antippen) oder Foto → KI schätzt → du bestätigst/korrigierst.
 * An die KI geht nur das Foto und dein optionaler Hinweis (keine Namen, keine anderen Daten).
 */
final class Nutrition
{
    public static function available(): bool
    {
        return Aggregator::hasTable('d3_nutrition');
    }

    public static function targets(): array
    {
        $t = (array)Settings::get('nutrition_targets', []);
        $w = Db::value("SELECT value FROM d3_daily_metrics WHERE metric = 'weight' AND value > 0 ORDER BY day DESC LIMIT 1");
        $w = $w !== null ? (float)$w : null;
        return [
            'kcal' => (int)($t['kcal'] ?? ($w ? round($w * 33 / 50) * 50 : 2500)),
            'protein' => (int)($t['protein'] ?? ($w ? round($w * 1.8 / 5) * 5 : 140)),
            'auto' => !isset($t['kcal']) && !isset($t['protein']),
            'weight' => $w,
            'basis' => $w ? 'aus deinem Gewicht (' . round($w, 1) . ' kg): ca. 33 kcal und 1,8 g Eiweiß pro kg' : 'Standardwerte – trag dein Gewicht ein oder stell die Ziele selbst ein',
        ];
    }

    public static function setTargets(array $in): array
    {
        if (!empty($in['auto'])) {
            Settings::set('nutrition_targets', []);
        } else {
            Settings::set('nutrition_targets', ['kcal' => max(1000, min(6000, (int)($in['kcal'] ?? 2500))), 'protein' => max(30, min(400, (int)($in['protein'] ?? 140)))]);
        }
        return self::targets();
    }

    public static function day(string $day): array
    {
        if (!self::available()) return ['available' => false];
        $rows = Db::all('SELECT * FROM d3_nutrition WHERE day = ? ORDER BY eaten_at', [$day]);
        $t = self::targets();
        $kcal = array_sum(array_map(fn($r) => (int)$r['kcal'], $rows));
        $prot = array_sum(array_map(fn($r) => (float)$r['protein_g'], $rows));
        return [
            'available' => true, 'day' => $day,
            'entries' => array_map([self::class, 'present'], $rows),
            'kcal' => $kcal, 'protein' => round($prot),
            'targets' => $t,
            'kcal_pct' => (int)min(150, round($kcal / max(1, $t['kcal']) * 100)),
            'protein_pct' => (int)min(150, round($prot / max(1, $t['protein']) * 100)),
            'recent' => self::recent(),
            'photo_ok' => Ai::photosAllowed('food_photo') && Ai::configured(),
            'photo_consent' => Ai::photosAllowed('food_photo'),
        ];
    }

    private static function present(array $r): array
    {
        return ['id' => (int)$r['id'], 'time' => substr($r['eaten_at'], 11, 5), 'label' => $r['label'], 'kcal' => (int)$r['kcal'], 'protein' => round((float)$r['protein_g']),
            'carbs' => $r['carbs_g'] !== null ? round((float)$r['carbs_g']) : null, 'fat' => $r['fat_g'] !== null ? round((float)$r['fat_g']) : null, 'source' => $r['source'], 'note' => $r['note']];
    }

    /** Zuletzt gegessen (zum schnellen Wiederholen) */
    public static function recent(): array
    {
        return array_map(fn($r) => ['label' => $r['label'], 'kcal' => (int)$r['kcal'], 'protein' => round((float)$r['protein_g'])],
            Db::all("SELECT label, kcal, protein_g FROM d3_nutrition WHERE label <> '' AND id IN (SELECT MAX(id) FROM d3_nutrition GROUP BY label) ORDER BY id DESC LIMIT 8"));
    }

    public static function add(array $in): array
    {
        if (!self::available()) throw new InvalidArgumentException('Ernährung ist noch nicht eingerichtet (Datenbank-Update läuft beim nächsten Laden)');
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['day'] ?? '')) ? $in['day'] : today();
        $time = preg_match('/^\d{2}:\d{2}$/', (string)($in['time'] ?? '')) ? $in['time'] : now()->format('H:i');
        $kcal = (int)round((float)($in['kcal'] ?? 0));
        $prot = (float)($in['protein'] ?? 0);
        if ($kcal < 0 || $kcal > 5000) throw new InvalidArgumentException('Kalorien bitte zwischen 0 und 5000');
        if ($prot < 0 || $prot > 400) throw new InvalidArgumentException('Eiweiß bitte zwischen 0 und 400 g');
        if ($kcal === 0 && $prot <= 0) throw new InvalidArgumentException('Bitte Kalorien oder Eiweiß eintragen');
        $num = fn($k) => isset($in[$k]) && $in[$k] !== '' && $in[$k] !== null ? max(0, min(1000, (float)$in[$k])) : null;
        Db::run('INSERT INTO d3_nutrition (day, eaten_at, label, kcal, protein_g, carbs_g, fat_g, source, note) VALUES (?,?,?,?,?,?,?,?,?)', [
            $day, "$day $time:00", Ai::stripEmoji(mb_substr(trim((string)($in['label'] ?? '')), 0, 160)), $kcal, round($prot, 1), $num('carbs'), $num('fat'),
            ($in['source'] ?? '') === 'photo' ? 'photo' : 'quick', mb_substr(trim((string)($in['note'] ?? '')), 0, 300)]);
        return self::day($day);
    }

    public static function delete(int $id): array
    {
        $day = Db::value('SELECT day FROM d3_nutrition WHERE id = ?', [$id]);
        if ($day === null) throw new InvalidArgumentException('Eintrag nicht gefunden');
        Db::run('DELETE FROM d3_nutrition WHERE id = ?', [$id]);
        return self::day((string)$day);
    }

    /** Letzte 14 Tage (für Statistik und Coach) */
    public static function history(int $days = 14): array
    {
        if (!self::available()) return [];
        $from = now()->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $sum = [];
        foreach (Db::all('SELECT day, SUM(kcal) k, SUM(protein_g) p FROM d3_nutrition WHERE day >= ? GROUP BY day', [$from]) as $r) $sum[$r['day']] = $r;
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = now()->modify("-$i days")->format('Y-m-d');
            $out[] = ['day' => $d, 'kcal' => isset($sum[$d]) ? (int)$sum[$d]['k'] : null, 'protein' => isset($sum[$d]) ? (int)round((float)$sum[$d]['p']) : null];
        }
        return $out;
    }

    /** Kompakt für den Coach: Schnitt der erfassten Tage (nur Zahlen) */
    public static function forPrompt(): ?array
    {
        $h = array_values(array_filter(self::history(7), fn($d) => $d['kcal'] !== null));
        if (!$h) return null;
        $t = self::targets();
        return ['tage_erfasst' => count($h), 'kcal_schnitt' => (int)round(array_sum(array_column($h, 'kcal')) / count($h)),
            'eiweiss_schnitt_g' => (int)round(array_sum(array_column($h, 'protein')) / count($h)), 'ziel_kcal' => $t['kcal'], 'ziel_eiweiss_g' => $t['protein']];
    }

    /** Foto → Schätzung (wird NICHT gespeichert, du bestätigst erst) */
    public static function estimatePhoto(string $mime, string $base64, string $hint = ''): array
    {
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw new InvalidArgumentException('Bitte ein Foto (JPG/PNG) hochladen');
        if (strlen($base64) > 6_000_000) throw new InvalidArgumentException('Foto zu groß');
        if (!Ai::photosAllowed('food_photo')) throw new InvalidArgumentException('Essensfotos sind noch nicht freigegeben (Profil → KI → Fotos).');
        if (!Ai::available()) throw new InvalidArgumentException(Ai::unavailableReason() ?: 'KI gerade nicht verfügbar – bitte Zahlen direkt eintragen.');
        $schema = ['type' => 'object', 'properties' => [
            'label' => ['type' => 'string'], 'kcal' => ['type' => 'integer'], 'protein_g' => ['type' => 'number'], 'carbs_g' => ['type' => 'number'], 'fat_g' => ['type' => 'number'],
            'confidence' => ['type' => 'string', 'enum' => ['niedrig', 'mittel', 'hoch']],
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'amount' => ['type' => 'string'], 'kcal' => ['type' => 'integer'], 'protein_g' => ['type' => 'number']], 'required' => ['name', 'kcal']]],
            'note' => ['type' => 'string'],
        ], 'required' => ['label', 'kcal', 'protein_g', 'confidence', 'items']];
        $sys = 'Du schätzt Nährwerte einer Mahlzeit auf einem Foto. Antworte auf Deutsch. label: kurzer Name der Mahlzeit (max. 5 Wörter). '
            . 'Schätze Portionsgrößen realistisch (Teller ca. 26 cm). items: erkennbare Bestandteile mit Menge. confidence: wie sicher die Schätzung ist. '
            . 'note: ein kurzer Satz, was die Schätzung unsicher macht (z. B. Öl, Soße), sonst leer. Keine Ratschläge, keine Bewertung.';
        $parts = [['type' => 'image', 'mime' => $mime, 'data' => $base64], ['type' => 'text', 'text' => $hint !== '' ? 'Hinweis von mir: ' . mb_substr($hint, 0, 200) : 'Bitte schätzen.']];
        $r = Ai::structured('food_photo', $sys, $parts, $schema, 1200);
        if (!($r['ok'] ?? false)) throw new InvalidArgumentException('Schätzung fehlgeschlagen: ' . ($r['error'] ?? 'unbekannt') . ' – trag die Zahlen bitte direkt ein.');
        $d = $r['data'];
        $kcal = max(0, min(5000, (int)($d['kcal'] ?? 0)));
        return ['label' => mb_substr((string)($d['label'] ?? 'Mahlzeit'), 0, 160), 'kcal' => $kcal, 'protein' => round(max(0, min(400, (float)($d['protein_g'] ?? 0)))),
            'carbs' => isset($d['carbs_g']) ? round((float)$d['carbs_g']) : null, 'fat' => isset($d['fat_g']) ? round((float)$d['fat_g']) : null,
            'confidence' => (string)($d['confidence'] ?? 'mittel'), 'items' => array_slice((array)($d['items'] ?? []), 0, 10), 'note' => (string)($d['note'] ?? '')];
    }
}
