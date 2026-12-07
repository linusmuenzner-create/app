<?php
declare(strict_types=1);

/**
 * KI-Schicht: Alle KI-Funktionen (Tagesentscheidung, Ziel-Chat, Coach, Fotos …) rufen nur diese Klasse auf.
 * Welcher Anbieter dahinter steckt, steht in config.php ('ai_provider' => 'gemini' oder 'claude').
 * Ein Wechsel ist damit eine einzige Zeile.
 *
 * Datenschutz: Hier wird zentral geprüft, ob Fotos an die KI dürfen (Schalter im Profil).
 */
final class Ai
{
    public const PROVIDERS = ['gemini' => 'Google Gemini', 'claude' => 'Anthropic Claude'];

    /** Zwecke, bei denen Fotos verschickt werden dürfen – jeweils mit eigenem Schalter */
    public const PHOTO_PURPOSES = ['body_photo' => 'Körperfotos', 'food_photo' => 'Essensfotos', 'toc_photo' => 'Inhaltsverzeichnis-Fotos (nur Kapitelnamen)', 'club_plan' => 'Vereins-Trainingspläne (PDF/Fotos)'];

    public static function provider(): string
    {
        $p = (string)cfg('ai_provider', '');
        if (isset(self::PROVIDERS[$p])) {
            return $p;
        }
        // Ohne Angabe: Gemini, wenn ein Gemini-Schlüssel da ist – sonst wie bisher Claude
        return Gemini::configured() ? 'gemini' : 'claude';
    }

    public static function configured(): bool
    {
        return self::provider() === 'gemini' ? Gemini::configured() : Claude::configured();
    }

    public static function available(): bool
    {
        return self::provider() === 'gemini' ? Gemini::available() : Claude::available();
    }

    /** Warum gerade keine KI? (leer = alles gut) */
    public static function unavailableReason(): string
    {
        if (self::provider() === 'gemini') {
            return Gemini::unavailableReason();
        }
        if (!Claude::configured()) return 'Kein Claude-API-Schlüssel hinterlegt';
        if (!Claude::available()) return 'KI-Monatsbudget erreicht';
        return '';
    }

    /** Darf für diesen Zweck ein Foto an die KI? */
    public static function photosAllowed(string $purpose): bool
    {
        $s = (array)Settings::get('ai_photo_consent', []);
        return !empty($s[$purpose]);
    }

    public static function setPhotoConsent(string $purpose, bool $on): void
    {
        if (!isset(self::PHOTO_PURPOSES[$purpose])) {
            throw new InvalidArgumentException('Unbekannte Foto-Art');
        }
        $s = (array)Settings::get('ai_photo_consent', []);
        $s[$purpose] = $on;
        Settings::set('ai_photo_consent', $s);
    }

    /**
     * Strukturierte Antwort (JSON nach Schema) vom eingestellten Anbieter.
     * @param array $parts ['type'=>'text','text'=>…] oder ['type'=>'image','mime'=>…,'data'=>base64]
     * @return array{ok:bool, data?:array, error?:string, model?:string}
     */
    public static function structured(string $purpose, string $system, array $parts, array $schema, int $maxTokens = 4000): array
    {
        foreach ($parts as $p) {
            if (($p['type'] ?? '') === 'image' && !self::photosAllowed($purpose)) {
                return ['ok' => false, 'error' => 'Fotos für diesen Zweck sind im Profil nicht freigegeben'];
            }
        }
        $system .= "\nSchreibe sachlich und ohne Emojis oder Sonderzeichen-Symbole.";
        if (self::provider() === 'gemini') {
            return self::clean(Gemini::structured($purpose, $system, $parts, $schema, $maxTokens));
        }
        $claudeParts = array_map(fn($p) => ($p['type'] ?? '') === 'image'
            ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $p['mime'], 'data' => $p['data']]]
            : ['type' => 'text', 'text' => (string)$p['text']], $parts);
        return self::clean(Claude::structured($purpose, $system, $claudeParts, $schema, $maxTokens, 'low'));
    }

    /** Emojis und Bildsymbole aus allen Texten entfernen (die App nutzt nur eigene Linien-Icons) */
    public static function stripEmoji(string $s): string
    {
        $s = (string)preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $s);
        return (string)preg_replace('/ {2,}/', ' ', $s);
    }

    private static function clean(array $res): array
    {
        if (!empty($res['ok']) && isset($res['data']) && is_array($res['data'])) {
            array_walk_recursive($res['data'], function (&$v) { if (is_string($v)) $v = self::stripEmoji($v); });
        }
        return $res;
    }

    /** Profil ohne persönliche Angaben, die die KI nicht braucht (Name) */
    public static function profileForPrompt(): array
    {
        $p = Settings::profile();
        unset($p['name']);
        return array_filter($p, fn($v) => $v !== null && $v !== '');
    }

    /** Für die App: Anbieter, Verbrauch, Status, Foto-Schalter */
    public static function info(): array
    {
        $provider = self::provider();
        $out = [
            'provider' => $provider,
            'provider_label' => self::PROVIDERS[$provider],
            'configured' => self::configured(),
            'available' => self::available(),
            'reason' => self::unavailableReason(),
            'photo_consent' => array_map(fn($k) => self::photosAllowed($k), array_combine(array_keys(self::PHOTO_PURPOSES), array_keys(self::PHOTO_PURPOSES))),
            'photo_labels' => self::PHOTO_PURPOSES,
        ];
        if ($provider === 'gemini') {
            $out += ['model' => Gemini::model('decision'), 'model_light' => Gemini::model('translate'),
                'requests_today' => Gemini::requestsToday(), 'daily_limit' => Gemini::dailyLimit(), 'blocked_until' => Gemini::blockedUntil()];
        } else {
            $out += ['model' => Claude::model('decision'), 'spent_usd' => round(Claude::monthSpendUsd(), 3), 'budget_usd' => Claude::budgetUsd()];
        }
        return $out;
    }

    /** Verbindung testen (für den Knopf im Profil) */
    public static function test(): array
    {
        if (self::provider() === 'gemini') {
            if (!Gemini::configured()) return ['ok' => false, 'message' => 'Kein Gemini-API-Schlüssel in config.php'];
            $r = Gemini::listModels();
            if (!$r['ok']) return ['ok' => false, 'message' => $r['error']];
            $want = [Gemini::model('decision'), Gemini::model('translate')];
            $missing = array_values(array_diff(array_unique($want), $r['models']));
            $flash = array_values(array_filter($r['models'], fn($m) => str_contains($m, 'flash')));
            if ($missing) {
                return ['ok' => false, 'message' => 'Schlüssel funktioniert, aber diese Modelle gibt es nicht: ' . implode(', ', $missing) . '. Verfügbar z. B.: ' . implode(', ', array_slice($flash, 0, 8))];
            }
            $d = Gemini::diagnose();
            return ['ok' => $d['ok'], 'message' => ($d['ok'] ? 'Gemini funktioniert. ' : 'Gemini hat Probleme: ') . implode(' · ', $d['lines'])];
        }
        return Claude::configured() ? ['ok' => true, 'message' => 'Claude ist eingerichtet.'] : ['ok' => false, 'message' => 'Kein Claude-API-Schlüssel'];
    }
}
