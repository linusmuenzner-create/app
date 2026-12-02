<?php
declare(strict_types=1);

/**
 * Google Gemini API (generativelanguage.googleapis.com, v1beta) per cURL.
 * - Strukturierte JSON-Antworten über generationConfig.responseJsonSchema
 * - Bilder als inlineData (Base64)
 * - Kostenloser Tarif: Limits werden mitgezählt; bei "Limit erreicht" (HTTP 429)
 *   pausiert dirks3n die KI bis zum angegebenen Zeitpunkt und plant mit Regeln weiter.
 */
final class Gemini
{
    private const API = 'https://generativelanguage.googleapis.com/v1beta/';

    public static function configured(): bool
    {
        return trim((string)cfg('gemini_api_key', '')) !== '';
    }

    private static function base(): string
    {
        return (string)cfg('gemini_endpoint', self::API); // nur zum Testen änderbar
    }

    /** Modell je Zweck: leichte Aufgaben nutzen das kleinere Modell */
    public static function model(string $purpose): string
    {
        $m = (array)cfg('gemini_models', []);
        $light = ['translate', 'food_photo', 'calendar_chat'];
        if (isset($m[$purpose])) {
            return (string)$m[$purpose];
        }
        if (in_array($purpose, $light, true) && isset($m['light'])) {
            return (string)$m['light'];
        }
        return (string)($m['default'] ?? 'gemini-flash-latest');
    }

    /** Anfragen heute (Zähler wird um Mitternacht pazifischer Zeit zurückgesetzt – wie bei Google) */
    public static function requestsToday(): int
    {
        $pt = new DateTimeZone('America/Los_Angeles');
        $startPt = (new DateTimeImmutable('now', $pt))->setTime(0, 0);
        $startLocal = $startPt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        return (int)Db::value("SELECT COUNT(*) FROM d3_ai_usage WHERE model LIKE 'gemini%' AND created_at >= ?", [$startLocal]);
    }

    public static function dailyLimit(): int
    {
        return max(1, (int)cfg('gemini_daily_limit', 40));
    }

    /** Pausiert, weil Google "Limit erreicht" gemeldet hat? */
    public static function blockedUntil(): ?string
    {
        $until = (string)Settings::get('gemini_blocked_until', '');
        return ($until !== '' && strtotime($until) > time()) ? $until : null;
    }

    public static function available(): bool
    {
        return self::configured() && self::blockedUntil() === null && self::requestsToday() < self::dailyLimit();
    }

    public static function unavailableReason(): string
    {
        if (!self::configured()) return 'Kein Gemini-API-Schlüssel hinterlegt';
        if ($u = self::blockedUntil()) return 'Gemini-Limit erreicht – wieder ab ' . date('H:i', strtotime($u)) . ' Uhr';
        if (self::requestsToday() >= self::dailyLimit()) return 'Tageslimit von ' . self::dailyLimit() . ' KI-Anfragen erreicht';
        return '';
    }

    /**
     * @param array $parts neutrale Teile: ['type'=>'text','text'=>…] oder ['type'=>'image','mime'=>'image/jpeg','data'=>base64]
     * @return array{ok:bool, data?:array, error?:string, model?:string}
     */
    public static function structured(string $purpose, string $system, array $parts, array $schema, int $maxTokens = 4000): array
    {
        if (!self::available()) {
            return ['ok' => false, 'error' => self::unavailableReason()];
        }
        $model = self::model($purpose);
        $gParts = [];
        foreach ($parts as $p) {
            if (($p['type'] ?? '') === 'image') {
                $gParts[] = ['inlineData' => ['mimeType' => (string)$p['mime'], 'data' => (string)$p['data']]];
            } else {
                $gParts[] = ['text' => (string)($p['text'] ?? '')];
            }
        }
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $gParts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => self::schemaForGemini($schema),
                'maxOutputTokens' => max(1024, $maxTokens * 2), // Denk-Tokens zählen mit
            ],
        ];
        // Überlastung (503) ist im kostenlosen Tarif häufig: kurz wiederholen, dann auf Ersatzmodelle ausweichen
        $res = ['ok' => false, 'error' => 'Gemini nicht erreichbar'];
        $started = microtime(true);
        foreach (self::modelChain($model) as $i => $m) {
            $left = 48 - (microtime(true) - $started); // PHP-Laufzeit (60 s) nicht überschreiten
            if ($left < 8) break;
            $res = self::request('models/' . rawurlencode($m) . ':generateContent', $body, 'POST', $left);
            if ($res['ok']) {
                if ($i > 0) Settings::set('gemini_overloaded', ['model' => $model, 'until' => date('Y-m-d H:i:s', time() + 15 * 60)]);
                $model = $m;
                break;
            }
            if (empty($res['retry'])) break; // nur bei Überlastung/Zeitüberschreitung anderes Modell versuchen
            app_log("Gemini: $m überlastet ({$res['status']}), versuche Ersatzmodell");
        }
        if (!$res['ok']) {
            return $res;
        }
        $json = $res['json'];
        $usage = (array)($json['usageMetadata'] ?? []);
        self::logUsage($purpose, $model, $usage);

        if (!empty($json['promptFeedback']['blockReason'])) {
            return ['ok' => false, 'error' => 'Gemini hat die Anfrage blockiert (' . $json['promptFeedback']['blockReason'] . ')'];
        }
        $cand = $json['candidates'][0] ?? null;
        $finish = (string)($cand['finishReason'] ?? '');
        if ($finish === 'MAX_TOKENS') {
            return ['ok' => false, 'error' => 'Antwort zu lang (MAX_TOKENS)'];
        }
        if ($finish !== '' && $finish !== 'STOP') {
            return ['ok' => false, 'error' => "Gemini hat abgebrochen ($finish)"];
        }
        $text = '';
        foreach ((array)($cand['content']['parts'] ?? []) as $part) {
            if (!empty($part['thought'])) continue; // Gedanken-Teile überspringen
            $text .= (string)($part['text'] ?? '');
        }
        $data = json_decode(trim($text), true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => 'Antwort war kein gültiges JSON'];
        }
        return ['ok' => true, 'data' => $data, 'model' => (string)($json['modelVersion'] ?? $model)];
    }

    /**
     * Reihenfolge der Modelle: Hauptmodell, dann Ersatzmodelle.
     * War das Hauptmodell in den letzten 15 Minuten überlastet, wird gleich mit dem Ersatz begonnen.
     */
    public static function modelChain(string $model): array
    {
        $m = (array)cfg('gemini_models', []);
        $fallback = isset($m['fallback']) ? (array)$m['fallback'] : [(string)($m['light'] ?? 'gemini-flash-lite-latest')];
        $chain = array_values(array_unique(array_filter(array_merge([$model], $fallback), 'is_string')));
        $o = Settings::get('gemini_overloaded');
        if (is_array($o) && ($o['model'] ?? '') === $model && strtotime((string)($o['until'] ?? '')) > time() && count($chain) > 1) {
            $chain[] = array_shift($chain); // Hauptmodell ans Ende
        }
        return $chain;
    }

    /** Für "Verbindung testen": verfügbare Modelle (zählt nicht als KI-Anfrage) */
    public static function listModels(): array
    {
        $res = self::request('models?pageSize=200', null, 'GET');
        if (!$res['ok']) {
            return $res;
        }
        $names = [];
        foreach ((array)($res['json']['models'] ?? []) as $m) {
            if (in_array('generateContent', (array)($m['supportedGenerationMethods'] ?? []), true)) {
                $names[] = preg_replace('#^models/#', '', (string)$m['name']);
            }
        }
        sort($names);
        return ['ok' => true, 'models' => $names];
    }

    /** JSON-Schema an Gemini anpassen (additionalProperties weglassen – wird nicht überall unterstützt) */
    private static function schemaForGemini(array $s): array
    {
        unset($s['additionalProperties']);
        foreach (['properties'] as $k) {
            if (isset($s[$k]) && is_array($s[$k])) {
                foreach ($s[$k] as $name => $sub) {
                    $s[$k][$name] = is_array($sub) ? self::schemaForGemini($sub) : $sub;
                }
            }
        }
        if (isset($s['items']) && is_array($s['items'])) {
            $s['items'] = self::schemaForGemini($s['items']);
        }
        return $s;
    }

    /** @return array{ok:bool, json?:array, error?:string, retry?:bool, status?:int} */
    private static function request(string $path, ?array $body, string $method = 'POST', float $budget = 50): array
    {
        $headers = ['x-goog-api-key: ' . cfg('gemini_api_key')];
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        $started = microtime(true);
        $raw = false;
        $status = 0;
        $err = '';
        // Bis zu 3 Versuche mit kurzer Pause (1 s, 3 s) – nur bei Überlastung/Serverfehler/Zeitüberschreitung
        foreach ([0, 1, 3] as $n => $pause) {
            $left = $budget - (microtime(true) - $started) - $pause;
            if ($n > 0 && $left < 8) break;
            if ($pause) sleep($pause);
            $ch = curl_init(self::base() . $path);
            $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => (int)max(8, min(45, $left)),
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
            if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = $raw === false ? curl_error($ch) : '';
            if ($raw !== false && !in_array($status, [500, 502, 503, 504], true)) break;
        }
        if ($raw === false) {
            app_log('Gemini: Verbindungsfehler: ' . $err);
            return ['ok' => false, 'retry' => true, 'status' => 0, 'error' => 'Gemini hat nicht rechtzeitig geantwortet – bitte gleich nochmal versuchen'];
        }
        $json = json_decode((string)$raw, true);
        if ($status === 200 && is_array($json)) {
            return ['ok' => true, 'json' => $json];
        }
        $msg = is_array($json) ? (string)($json['error']['message'] ?? '') : '';
        if ($status === 429) {
            // Wartezeit aus der Antwort lesen (RetryInfo), sonst: Minutenlimit → 1 Min., Tageslimit → bis Mitternacht (PT)
            $wait = 60;
            foreach ((array)($json['error']['details'] ?? []) as $d) {
                if (isset($d['retryDelay']) && preg_match('/^(\d+)/', (string)$d['retryDelay'], $m)) {
                    $wait = max($wait, (int)$m[1]);
                }
            }
            if (stripos($msg, 'per day') !== false || stripos($msg, 'PerDay') !== false) {
                $pt = new DateTimeZone('America/Los_Angeles');
                $wait = (new DateTimeImmutable('tomorrow', $pt))->getTimestamp() - time();
            }
            Settings::set('gemini_blocked_until', date('Y-m-d H:i:s', time() + $wait));
            app_log("Gemini: Limit erreicht (429), Pause {$wait}s. $msg");
            return ['ok' => false, 'error' => 'Gemini-Limit erreicht – kurze Pause, dann geht es weiter'];
        }
        app_log("Gemini: HTTP $status: $msg");
        if ($status === 400 && stripos($msg, 'location') !== false) {
            return ['ok' => false, 'error' => 'Gemini ist für deinen Standort im kostenlosen Tarif nicht freigegeben'];
        }
        if ($status === 404) {
            return ['ok' => false, 'error' => 'Gemini-Modell nicht gefunden – Modellname in config.php prüfen'];
        }
        if ($status === 400 || $status === 403) {
            return ['ok' => false, 'error' => "Gemini lehnt ab ($status) – API-Schlüssel prüfen"];
        }
        if (in_array($status, [500, 502, 503, 504], true)) {
            return ['ok' => false, 'retry' => true, 'status' => $status,
                'error' => 'Gemini ist gerade überlastet (Google-Server, Fehler ' . $status . ') – bitte in einer Minute nochmal versuchen'];
        }
        return ['ok' => false, 'error' => "Gemini-Fehler ($status)"];
    }

    private static function logUsage(string $purpose, string $model, array $u): void
    {
        Db::run(
            'INSERT INTO d3_ai_usage (purpose, model, input_tokens, output_tokens, cache_read, cache_write, cost_usd) VALUES (?,?,?,?,?,?,0)',
            [$purpose, mb_substr($model, 0, 60), (int)($u['promptTokenCount'] ?? 0),
             (int)($u['candidatesTokenCount'] ?? 0) + (int)($u['thoughtsTokenCount'] ?? 0), (int)($u['cachedContentTokenCount'] ?? 0), 0]
        );
    }
}
