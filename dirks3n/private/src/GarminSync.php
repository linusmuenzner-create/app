<?php
declare(strict_types=1);

/**
 * Update 13 (A3): regelmäßiger Garmin-Abruf über die offizielle API (nur mit deinem API-Schlüssel, nie mit Passwort).
 *
 * - Zeitplan: tagsüber (6–23 Uhr) alle 15 min, nachts stündlich (Einstellbar in Garmin › Abfragen).
 * - Inkrementell: je Abfrage merkt sich die App den letzten vollständig geholten Tag und holt ab 2 Tage davor neu
 *   (Garmin ergänzt Schlaf und HRV oft erst später). Wiederholte Abrufe ändern nichts doppelt (idempotent).
 * - 429 und 5xx: Garmin::get wiederholt höchstens 3-mal (1, 2, 4 s). Danach Pause mit wachsendem Abstand (15 min … 6 h).
 * - Sperrdatei gegen gleichzeitige Läufe. Rohantworten in d3_garmin_raw (Zeitstempel UTC), Messwerte in d3_health_samples
 *   (Ortszeit Europe/Berlin wie alle anderen Quellen). Schlaf zählt zum Aufwach-Tag (Aggregator).
 */
final class GarminSync
{
    public const FIRST_DAYS = 30;
    public const OVERLAP_DAYS = 2;
    public const SOURCE = 'garmin';
    private static $lockFile = null;

    /** Ist ein Abruf fällig? (tagsüber 15 min, nachts 60 min) */
    public static function due(?DateTimeImmutable $now = null): bool
    {
        $now ??= now();
        $st = self::state();
        if (!empty($st['backoff_until']) && strtotime((string)$st['backoff_until']) > $now->getTimestamp()) return false;
        $c = Garmin::config();
        $h = (int)$now->format('G');
        $iv = ($h >= 6 && $h < 23) ? (int)$c['interval_day_min'] : (int)$c['interval_night_min'];
        $last = $st['last_try'] ?? null;
        return !$last || strtotime((string)$last) <= $now->getTimestamp() - max(5, $iv) * 60 + 30;
    }

    public static function configured(): bool
    {
        $k = Garmin::keyStatus();
        $c = Garmin::config();
        return !empty($k['has_key']) && $c['base_url'] !== '' && (bool)array_filter($c['endpoints'], fn($e) => !empty($e['enabled']) && empty($e['binary']));
    }

    public static function state(): array
    {
        return (array)Settings::get('garmin_sync_state', []) + ['endpoints' => [], 'fails' => 0];
    }

    /** Ampel: grün = letzter Erfolg vor < 2 h, gelb = < 24 h oder Pause, rot = älter, Fehler oder nie */
    public static function light(?array $st = null): array
    {
        $st ??= self::state();
        if (!self::configured()) return ['color' => 'grau', 'text' => 'Garmin ist noch nicht eingerichtet.'];
        $ok = !empty($st['last_ok']) ? strtotime((string)$st['last_ok']) : 0;
        $age = $ok ? time() - $ok : PHP_INT_MAX;
        if (!empty($st['backoff_until']) && strtotime((string)$st['backoff_until']) > time()) return ['color' => 'gelb', 'text' => 'Garmin ist gerade überlastet. Nächster Versuch ab ' . date('H:i', strtotime((string)$st['backoff_until'])) . '.'];
        if ($age < 7200) return ['color' => 'gruen', 'text' => 'Zuletzt geholt ' . date('H:i', $ok) . '.'];
        if ($age < 86400) return ['color' => 'gelb', 'text' => 'Letzter erfolgreicher Abruf ' . date('j.n. H:i', $ok) . '.' . (!empty($st['last_error']) ? ' ' . $st['last_error'] : '')];
        return ['color' => 'rot', 'text' => $ok ? 'Seit ' . date('j.n. H:i', $ok) . ' keine neuen Daten. ' . ($st['last_error'] ?? '') : 'Noch kein erfolgreicher Abruf. ' . ($st['last_error'] ?? '')];
    }

    private static function lock(): bool
    {
        $f = D3_PRIVATE . '/cache/garmin-sync.lock';
        $h = @fopen($f, 'c');
        if (!$h) return true; // ohne Sperrdatei trotzdem laufen (die DB-Sperre des Crons gilt weiter)
        if (!flock($h, LOCK_EX | LOCK_NB)) { fclose($h); return false; }
        self::$lockFile = $h;
        return true;
    }

    private static function unlock(): void
    {
        if (self::$lockFile) { flock(self::$lockFile, LOCK_UN); fclose(self::$lockFile); self::$lockFile = null; }
    }

    // ------------------------------------------------------------------ Update 15: gestaffelter Abruf
    /**
     * Durchgänge (Fenster in Tagen). Jeder Lauf macht zuerst „live“ und dann den fälligsten größeren Durchgang, solange Zeit ist.
     * Größere Durchgänge setzen beim nächsten Lauf dort fort, wo sie aufgehört haben (Zeiger je Abfrage).
     */
    public const PASSES = ['live' => 2, 'stunde' => 3, 'nacht' => 14, 'woche' => 90];
    public const PASS_NAMES = ['live' => 'Neues (alle 5 Min.)', 'stunde' => 'Korrekturen 3 Tage (stündlich)', 'nacht' => 'Prüfung 14 Tage (nachts)',
        'woche' => 'Abgleich 90 Tage (wöchentlich)', 'luecken' => 'Lücken nachladen', 'historie' => 'Historie', 'folge' => 'Aktivitätsdetails und FIT'];
    public const HISTORY_EMPTY_STOP = 45;   // so viele Tage am Stück ohne Daten = Anfang der Historie erreicht
    public const MAX_PAGES = 25;

    /** Ein Abruf-Lauf. $budget = Sekunden, die höchstens gebraucht werden dürfen. $only = nur dieser Durchgang (für Knöpfe und Tests). */
    public static function run(int $budget = 40, ?string $today = null, ?string $only = null): array
    {
        $today ??= today();
        if (!self::configured()) return ['ok' => false, 'message' => 'Garmin nicht eingerichtet', 'requests' => 0];
        if (!self::lock()) return ['ok' => false, 'message' => 'Garmin-Abruf läuft bereits', 'requests' => 0];
        $ctx = ['started' => microtime(true), 'budget' => $budget, 'today' => $today, 'req' => 0, 'saved' => 0, 'days' => [], 'stop' => null,
            'ep_ok' => 0, 'ep_err' => 0, 'errors' => [], 'passes' => []];
        $st = self::state();
        $st['last_try'] = now()->format('Y-m-d H:i:s');
        try {
            $plan = $only ? [$only] : self::plan($st, $today);
            foreach ($plan as $pass) {
                if ($ctx['stop'] || self::timeUp($ctx, 3)) break;
                $ctx['passes'][] = $pass;
                if ($pass === 'folge') self::runChildren($st, $ctx);
                elseif ($pass === 'historie') self::runHistory($st, $ctx);
                elseif ($pass === 'luecken') self::runRepair($st, $ctx);
                else self::runWindow($pass, $st, $ctx);
            }
            if (!$ctx['stop'] && !self::timeUp($ctx, 3) && !in_array('folge', $ctx['passes'], true) && !empty($st['child_queue'])) self::runChildren($st, $ctx);
        } catch (Throwable $e) {
            $ctx['stop'] = $ctx['stop'] ?? 'fehler';
            $ctx['errors'][] = mb_substr($e->getMessage(), 0, 200);
        } finally {
            self::unlock();
        }
        $overloaded = $ctx['stop'] === 'ueberlastet';
        $allFailed = $ctx['ep_ok'] === 0 && ($ctx['ep_err'] > 0 || $ctx['stop']);
        if ($overloaded) {
            $st['fails'] = (int)$st['fails'] + 1;
            $st['backoff_until'] = now()->modify('+' . min(360, 15 * 2 ** ($st['fails'] - 1)) . ' minutes')->format('Y-m-d H:i:s');
        } elseif ($allFailed) {
            $st['fails'] = (int)$st['fails'] + 1;
        } else {
            $st['fails'] = 0; $st['backoff_until'] = null; $st['last_ok'] = now()->format('Y-m-d H:i:s'); $st['notified_fail'] = false;
        }
        $st['last_error'] = $ctx['errors'] ? implode(' · ', array_slice(array_unique($ctx['errors']), 0, 3)) : null;
        $st['last_saved'] = $ctx['saved'];
        $st['last_passes'] = $ctx['passes'];
        self::notifyProblems($st);
        Settings::set('garmin_sync_state', $st);
        $days = array_values(array_unique($ctx['days']));
        sort($days);
        if ($days) {
            Aggregator::recomputeDays($days);
            if (class_exists('Body')) foreach (array_slice($days, -40) as $d) Body::refreshDay($d);
        }
        $ok = !$overloaded && !$allFailed;
        $msg = $ok ? $ctx['saved'] . ' Werte aus Garmin gespeichert' . ($ctx['ep_err'] ? ' (' . $ctx['ep_err'] . ' Abfragen mit Fehler)' : '') : ($st['last_error'] ?? 'Garmin-Abruf fehlgeschlagen');
        return ['ok' => $ok, 'message' => $msg, 'requests' => $ctx['req'], 'saved' => $ctx['saved'], 'days' => $days, 'passes' => $ctx['passes']];
    }

    private static function timeUp(array $ctx, float $reserve = 0): bool
    {
        return microtime(true) - $ctx['started'] > $ctx['budget'] - $reserve;
    }

    /** Welche Durchgänge sind jetzt dran? Angefangene zuerst, dann nach Wichtigkeit. */
    public static function plan(array $st, string $today, ?DateTimeImmutable $now = null): array
    {
        $now ??= now();
        $h = (int)$now->format('G');
        $ago = fn(string $p) => isset($st['pass'][$p]['finished']) ? $now->getTimestamp() - strtotime((string)$st['pass'][$p]['finished']) : PHP_INT_MAX;
        $plan = ['live'];
        if (!empty($st['repair'])) $plan[] = 'luecken';
        foreach (['stunde', 'nacht', 'woche'] as $p) if (!empty($st['pass'][$p]['cursor'])) $plan[] = $p; // angefangen
        if ($ago('stunde') >= 55 * 60) $plan[] = 'stunde';
        if ($ago('nacht') >= 20 * 3600 && ($h >= 1 && $h < 6 || $ago('nacht') >= 30 * 3600)) $plan[] = 'nacht';
        if ($ago('woche') >= 6.5 * 86400 && ($h >= 1 && $h < 6 || $ago('woche') >= 8 * 86400)) $plan[] = 'woche';
        if (!empty($st['child_queue'])) $plan[] = 'folge';
        if (empty($st['history']['done'])) $plan[] = 'historie';
        return array_values(array_unique($plan));
    }

    /** Abfragen, die bei Zeitfenster-Durchgängen dran sind: keine Folge-Abfragen, keine Dateien, nicht gesperrt (403/404 heute) */
    private static function windowEndpoints(array $st): array
    {
        $eps = array_values(array_filter(Garmin::config()['endpoints'], fn($e) => !empty($e['enabled']) && empty($e['binary']) && empty($e['child'])));
        $now = time();
        $eps = array_values(array_filter($eps, fn($e) => strtotime((string)($st['ep'][self::epId($e)]['skip_until'] ?? '2000-01-01')) <= $now));
        // die am längsten nicht geholte Abfrage zuerst, damit keine dauerhaft hinten runterfällt
        usort($eps, fn($a, $b) => strcmp((string)($st['ep'][self::epId($a)]['at'] ?? ''), (string)($st['ep'][self::epId($b)]['at'] ?? '')));
        return $eps;
    }

    public static function epId(array $ep): string
    {
        return (string)($ep['id'] ?? substr(md5($ep['path']), 0, 10));
    }

    /** Abfrage neu aus den Einstellungen laden (nach Wechsel der Datums-Variante) */
    private static function reloadEp(array $ep): array
    {
        foreach (Garmin::config()['endpoints'] as $e) if (self::epId($e) === self::epId($ep)) return $e;
        return $ep;
    }

    /** Größe eines Abfrage-Stücks in Tagen */
    private static function chunkDays(array $ep): int
    {
        $type = $ep['range']['type'] ?? 'none';
        if ($type === 'path_date' || $type === 'date') return 1;
        return max(1, min(30, (int)($ep['max_days'] ?? 1) ?: 1));
    }

    /** Ein Zeitfenster-Durchgang (live, stunde, nacht, woche). Setzt fort, wo er beim letzten Lauf stehen blieb. */
    private static function runWindow(string $pass, array &$st, array &$ctx): void
    {
        $today = $ctx['today'];
        $win = self::PASSES[$pass];
        $from = (new DateTimeImmutable($today))->modify('-' . ($win - 1) . ' days')->format('Y-m-d');
        $cur = $st['pass'][$pass]['cursor'] ?? [];
        $complete = true;
        foreach (self::windowEndpoints($st) as $ep) {
            $id = self::epId($ep);
            $type = $ep['range']['type'] ?? 'none';
            if ($type === 'none') {
                // Abfrage ohne Datum (z. B. Profil): höchstens stündlich
                if ($pass !== 'live' || (time() - strtotime((string)($st['ep'][$id]['at'] ?? '2000-01-01'))) >= 3600) {
                    if (self::timeUp($ctx)) { $complete = false; break; }
                    $r = self::fetch($ep, $today, $today, $pass, $st, $ctx);
                    if ($r === 'stop') { $complete = false; break; }
                }
                continue;
            }
            $f = $cur[$id] ?? $from;
            if ($f < $from) $f = $from;
            $chunk = self::chunkDays($ep);
            while ($f <= $today) {
                if (self::timeUp($ctx)) { $cur[$id] = $f; $complete = false; break 2; }
                $t = min($today, (new DateTimeImmutable($f))->modify('+' . ($chunk - 1) . ' days')->format('Y-m-d'));
                $r = self::fetch($ep, $f, $t, $pass, $st, $ctx);
                if ($r === 'stop') { $cur[$id] = $f; $complete = false; break 2; }
                if ($r === 'skip') break;
                if ($r === 'retry') { $ep = self::reloadEp($ep); $chunk = self::chunkDays($ep); continue; }
                if ($r === 'smaller') { $chunk = max(1, intdiv($chunk, 2)); continue; }
                $f = (new DateTimeImmutable($t))->modify('+1 day')->format('Y-m-d');
            }
            unset($cur[$id]);
        }
        if ($complete) { $st['pass'][$pass] = ['finished' => now()->format('Y-m-d H:i:s')]; }
        else $st['pass'][$pass] = ['cursor' => $cur ?: ['_' => $from]] + ($st['pass'][$pass] ?? []);
    }

    /**
     * Ein Abruf eines Zeitraums inklusive aller Seiten, mit Protokoll.
     * @return string ok | skip (Abfrage für heute gesperrt) | smaller (Zeitraum zu groß) | stop (Garmin überlastet oder Schlüssel abgelehnt)
     */
    private static function fetch(array $ep, string $from, string $to, string $pass, array &$st, array &$ctx, ?string $url = null): string
    {
        $id = self::epId($ep);
        $query = $url ? [] : Garmin::rangeQuery($ep['range'] ?? [], $from, $to);
        $path = $url ?? Garmin::fillPath($ep['path'], $ep['range'] ?? [], $from, $to);
        $records = 0; $bytes = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $t0 = microtime(true);
            try {
                $r = Garmin::get($path, $query);
            } catch (Throwable $e) {
                // Schlüssel abgelehnt / Token-Tausch gescheitert: ganzer Lauf hört auf, klare Meldung
                self::logFetch($id, $pass, $from, $to, 0, 0, 0, 0, $e->getMessage());
                $ctx['errors'][] = mb_substr($e->getMessage(), 0, 200); $ctx['stop'] = 'schluessel'; $ctx['ep_err']++;
                return 'stop';
            }
            $ctx['req'] += $r['attempts'];
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $st['ep'][$id]['at'] = now()->format('Y-m-d H:i:s');
            $st['ep'][$id]['status'] = $r['status'];
            if ($r['status'] === 429 || $r['status'] >= 500 || $r['status'] === 0) {
                self::logFetch($id, $pass, $from, $to, $r['status'], 0, strlen($r['body']), $ms, 'Garmin überlastet oder nicht erreichbar');
                $ctx['errors'][] = 'Garmin antwortet mit ' . ($r['status'] ?: 'keiner Verbindung') . '.'; $ctx['stop'] = 'ueberlastet'; $ctx['ep_err']++;
                return 'stop';
            }
            if (in_array($r['status'], [400, 404, 422], true) && $page === 0 && !empty($ep['candidates']) && empty($ep['range_ok']) && Garmin::nextCandidate($id)) {
                // Datums-Parameter unbekannt: nächste Schreibweise probieren (wird gemerkt, sobald eine klappt)
                self::logFetch($id, $pass, $from, $to, $r['status'], 0, 0, $ms, 'Datums-Parameter abgelehnt, nächste Variante');
                return 'retry';
            }
            if ($r['status'] === 400 && $from !== $to && $page === 0) {
                // Zeitraum zu groß: kleiner probieren und merken
                self::logFetch($id, $pass, $from, $to, 400, 0, 0, $ms, 'Zeitraum zu groß, wird verkleinert');
                $cfg = Garmin::config();
                foreach ($cfg['endpoints'] as $k => $e) if (self::epId($e) === $id) $cfg['endpoints'][$k]['max_days'] = max(1, intdiv(self::chunkDays($e), 2));
                Settings::set('garmin_cfg', $cfg);
                return 'smaller';
            }
            if ($r['status'] < 200 || $r['status'] >= 300) {
                $note = in_array($r['status'], [401, 403], true) ? 'Kein Zugriff (für dein Konto oder Gerät nicht freigegeben)' : ($r['status'] === 404 ? 'Gibt es nicht (404)' : 'HTTP ' . $r['status']);
                self::logFetch($id, $pass, $from, $to, $r['status'], 0, strlen($r['body']), $ms, $note);
                $st['ep'][$id]['error'] = $note;
                if (in_array($r['status'], [401, 403, 404], true)) $st['ep'][$id]['skip_until'] = now()->modify('+20 hours')->format('Y-m-d H:i:s');
                $ctx['errors'][] = '„' . ($ep['label'] ?? $ep['path']) . '“: ' . $note; $ctx['ep_err']++;
                return 'skip';
            }
            if (!empty($ep['binary'])) {
                $n = self::ingestFile($ep, $r['body'], $from, $url);
                self::logFetch($id, $pass, $from, $to, $r['status'], $n, strlen($r['body']), $ms, '');
                $ctx['ep_ok']++;
                unset($st['ep'][$id]['error']);
                return 'ok';
            }
            if ($page === 0 && !empty($ep['candidates']) && empty($ep['range_ok'])) Garmin::confirmRange($id);
            $res = self::ingest($ep, $r['json'], $r['body'], $from, $st);
            $records += $res['records']; $bytes += strlen($r['body']);
            $ctx['saved'] += $res['saved']; array_push($ctx['days'], ...$res['days']);
            $next = Garmin::nextPage($r['json'], $r['headers'] ?? []);
            if (!$next) break;
            if (isset($next['url'])) { $path = $next['url']; $query = []; }
            else { $query[$ep['range']['page'] ?? 'pageToken'] = $next['token']; }
        }
        self::logFetch($id, $pass, $from, $to, 200, $records, $bytes, 0, $page >= self::MAX_PAGES ? 'Mehr als ' . self::MAX_PAGES . ' Seiten, Rest beim nächsten Lauf' : '');
        $st['ep'][$id]['last_records'] = $records;
        if ($records > 0) $st['ep'][$id]['last_data_day'] = max((string)($st['ep'][$id]['last_data_day'] ?? ''), $to);
        unset($st['ep'][$id]['error']);
        $ctx['ep_ok']++;
        return 'ok';
    }

    private static function logFetch(string $id, string $pass, ?string $from, ?string $to, int $status, int $records, int $bytes, int $ms, string $err): void
    {
        if (!Aggregator::hasTable('d3_garmin_fetch_log')) return;
        Db::run('INSERT INTO d3_garmin_fetch_log (ep_id, pass, day_from, day_to, http_status, records, bytes, ms, error, at_utc) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$id, $pass, $from, $to, $status, $records, $bytes, $ms, mb_substr($err, 0, 240)]);
    }

    /** Abrufe bei Garmin heute (UTC-Tag), aus dem Protokoll */
    public static function requestsToday(): int
    {
        if (!Aggregator::hasTable('d3_garmin_fetch_log')) return 0;
        return (int)Db::value('SELECT COUNT(*) FROM d3_garmin_fetch_log WHERE at_utc >= UTC_DATE()');
    }

    /** Historie: je Abfrage rückwärts in Stücken, bis 45 Tage am Stück leer sind oder das Höchstalter erreicht ist */
    private static function runHistory(array &$st, array &$ctx): void
    {
        $h = $st['history'] ?? [];
        $maxDays = max(30, (int)(Garmin::config()['history_days'] ?? 730));
        $limit = (new DateTimeImmutable($ctx['today']))->modify('-' . ($maxDays - 1) . ' days')->format('Y-m-d');
        $allDone = true;
        foreach (self::windowEndpoints($st) as $ep) {
            if (($ep['range']['type'] ?? 'none') === 'none') continue;
            $id = self::epId($ep);
            $e = $h['ep'][$id] ?? ['next_to' => (new DateTimeImmutable($ctx['today']))->modify('-1 day')->format('Y-m-d'), 'empty' => 0, 'done' => false];
            $chunk = self::chunkDays($ep);
            while (!$e['done']) {
                if (self::timeUp($ctx, 4)) { $h['ep'][$id] = $e; $allDone = false; break 2; }
                $to = $e['next_to'];
                $from = max($limit, (new DateTimeImmutable($to))->modify('-' . ($chunk - 1) . ' days')->format('Y-m-d'));
                $before = $ctx['saved'];
                $r = self::fetch($ep, $from, $to, 'historie', $st, $ctx);
                if ($r === 'stop') { $h['ep'][$id] = $e; $allDone = false; break 2; }
                if ($r === 'retry') { $ep = self::reloadEp($ep); $chunk = self::chunkDays($ep); continue; }
                if ($r === 'smaller') { $chunk = max(1, intdiv($chunk, 2)); continue; }
                if ($r === 'skip') { $e['done'] = true; break; }
                $e['empty'] = $ctx['saved'] > $before ? 0 : $e['empty'] + ((int)(new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days + 1);
                $e['oldest'] = $from;
                $e['next_to'] = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
                if ($from <= $limit || $e['empty'] >= self::HISTORY_EMPTY_STOP) $e['done'] = true;
            }
            $h['ep'][$id] = $e;
            if (!$e['done']) $allDone = false;
        }
        $h['done'] = $allDone;
        if ($allDone) $h['finished'] = now()->format('Y-m-d H:i:s');
        $st['history'] = $h;
    }

    /** Fortschritt der Historie in Prozent (für die Anzeige) */
    public static function historyProgress(?array $st = null): array
    {
        $st ??= self::state();
        $h = $st['history'] ?? [];
        $maxDays = max(30, (int)(Garmin::config()['history_days'] ?? 730));
        if (!empty($h['done'])) return ['done' => true, 'pct' => 100, 'oldest' => self::oldestDay($h)];
        $eps = array_filter(Garmin::config()['endpoints'], fn($e) => !empty($e['enabled']) && empty($e['binary']) && empty($e['child']) && ($e['range']['type'] ?? 'none') !== 'none');
        if (!$eps) return ['done' => false, 'pct' => 0, 'oldest' => null];
        $sum = 0;
        foreach ($eps as $ep) {
            $e = $h['ep'][self::epId($ep)] ?? null;
            if (!$e) continue;
            if (!empty($e['done'])) { $sum += 1; continue; }
            $sum += min(1, (strtotime(today()) - strtotime((string)$e['next_to'])) / 86400 / $maxDays);
        }
        return ['done' => false, 'pct' => (int)floor(100 * $sum / count($eps)), 'oldest' => self::oldestDay($h)];
    }

    private static function oldestDay(array $h): ?string
    {
        $o = array_filter(array_map(fn($e) => $e['oldest'] ?? null, (array)($h['ep'] ?? [])));
        return $o ? min($o) : null;
    }

    /** Lücken nachladen: Tage aus der Warteschlange für alle Abfragen mit Datum */
    private static function runRepair(array &$st, array &$ctx): void
    {
        $days = array_values(array_unique((array)($st['repair'] ?? [])));
        sort($days);
        while ($days) {
            $d = $days[0];
            foreach (self::windowEndpoints($st) as $ep) {
                if (($ep['range']['type'] ?? 'none') === 'none') continue;
                if (self::timeUp($ctx, 3)) { $st['repair'] = $days; return; }
                $r = self::fetch($ep, $d, $d, 'luecken', $st, $ctx);
                if ($r === 'stop') { $st['repair'] = $days; return; }
            }
            array_shift($days);
        }
        $st['repair'] = [];
    }

    /** Folge-Abfragen (Details und FIT je Aktivität) für neu gesehene IDs */
    private static function runChildren(array &$st, array &$ctx): void
    {
        $queue = (array)($st['child_queue'] ?? []);
        $children = array_values(array_filter(Garmin::config()['endpoints'], fn($e) => !empty($e['enabled']) && !empty($e['child'])));
        while ($queue) {
            $item = $queue[0];
            if (!empty($item['url'])) {
                // Datei-Liste mit Download-Adresse (z. B. „callbackURL“)
                if (self::timeUp($ctx, 3)) break;
                $ep = ['id' => 'datei', 'path' => '/datei', 'label' => 'Datei', 'binary' => true, 'range' => ['type' => 'none']];
                $r = self::fetch($ep, $item['day'], $item['day'], 'folge', $st, $ctx, $item['url']);
                if ($r === 'stop') break;
            } else {
                foreach ($children as $ep) {
                    $nat = $ep['path'] . '@id:' . $item['id'];
                    if (Db::value('SELECT 1 FROM d3_garmin_raw WHERE natural_id = ?', [$nat])) continue;
                    if (self::timeUp($ctx, 3)) { $st['child_queue'] = $queue; return; }
                    $path = preg_replace('/\{[^}]+\}/', rawurlencode((string)$item['id']), $ep['path']);
                    $r = self::fetch($ep + ['_rec_id' => $item['id']], $item['day'], $item['day'], 'folge', $st, $ctx, $path);
                    if ($r === 'stop') { $st['child_queue'] = $queue; return; }
                    if ($r !== 'ok') Db::run('INSERT IGNORE INTO d3_garmin_raw (dtype, endpoint, day, natural_id, json, hash, fetched_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())',
                        ['other', $ep['path'], $item['day'], $nat, '{"nicht_geliefert":true}', sha1('x')]); // nicht endlos neu versuchen
                }
            }
            array_shift($queue);
        }
        $st['child_queue'] = $queue;
    }

    /** Datei (FIT) speichern, lesen und an die passende Aktivität hängen. @return int gelesene Messpunkte */
    private static function ingestFile(array $ep, string $bin, string $day, ?string $url): int
    {
        $recId = (string)($ep['_rec_id'] ?? substr(sha1($url ?? $bin), 0, 16));
        $bin = self::unzipFit($bin);
        $dir = D3_PRIVATE . '/uploads/garmin-fit';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $file = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $recId) . '.fit';
        @file_put_contents($file, $bin);
        try { $d = FitParser::detail($bin); } catch (Throwable $e) {
            Garmin::storeRaw($ep, $day, json_encode(['datei' => basename($file), 'bytes' => strlen($bin), 'fehler' => mb_substr($e->getMessage(), 0, 120)], JSON_UNESCAPED_UNICODE), $recId);
            return 0;
        }
        Garmin::storeRaw($ep, $day, json_encode(['datei' => basename($file), 'bytes' => strlen($bin), 'nachrichten' => $d['counts'], 'punkte' => count($d['records'])], JSON_UNESCAPED_UNICODE), $recId);
        $start = $d['sessions'][0]['start'] ?? ($d['records'][0]['ts'] ?? null);
        if (!$start || !$d['records']) return 0;
        // Aktivität finden: gleiche Startzeit (± 2 min), Quelle Garmin zuerst
        $w = Db::one("SELECT id FROM d3_workouts WHERE start_at BETWEEN ? AND ? ORDER BY source = 'garmin' DESC, ABS(TIMESTAMPDIFF(SECOND, start_at, ?)) LIMIT 1",
            [self::local((int)$start - 120), self::local((int)$start + 120), self::local((int)$start)]);
        if (!$w) return 0;
        return FitParser::storeSamples((int)$w['id'], $d['records'], (int)$start);
    }

    /** Garmin Connect liefert die Originaldatei als ZIP mit der .fit darin: auspacken (ohne ZIP-Erweiterung: unverändert) */
    public static function unzipFit(string $bin): string
    {
        if (substr($bin, 0, 2) !== 'PK' || !class_exists('ZipArchive')) return $bin;
        $tmp = tempnam(sys_get_temp_dir(), 'd3fit');
        file_put_contents($tmp, $bin);
        $out = $bin;
        $z = new ZipArchive();
        if ($z->open($tmp) === true) {
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = (string)$z->getNameIndex($i);
                if (preg_match('/\.fit$/i', $n) && $z->statIndex($i)['size'] < 50 * 1024 * 1024) { $out = (string)$z->getFromIndex($i); break; }
            }
            $z->close();
        }
        @unlink($tmp);
        return $out;
    }

    /** Hinweise: 3 Läufe in Folge ohne Erfolg; API-Schlüssel läuft in 14 bzw. 3 Tagen ab */
    private static function notifyProblems(array &$st): void
    {
        if ((int)$st['fails'] >= 3 && empty($st['notified_fail'])) {
            Notify::add('garmin', 'Garmin-Abruf klappt seit 3 Versuchen nicht', (string)($st['last_error'] ?? ''), '#/einstellungen/garmin', true);
            $st['notified_fail'] = true;
        }
        $k = Garmin::keyStatus();
        if ($k['days_left'] !== null) {
            foreach ([14, 3] as $d) {
                $flag = 'notified_key' . $d . '_' . ($k['expires'] ?? '');
                if ($k['days_left'] <= $d && $k['days_left'] >= 0 && empty($st[$flag])) {
                    Notify::add('garmin', 'Garmin-Schlüssel läuft in ' . $k['days_left'] . ' Tagen ab', 'Bitte im Garmin-Entwicklerbereich einen neuen Schlüssel erzeugen und in Einstellungen > Garmin eintragen.', '#/einstellungen/garmin', $d === 3);
                    $st[$flag] = true;
                }
            }
        }
    }

    /** „Band zuletzt synchronisiert“: neuester Messzeitpunkt, den Garmin geliefert hat (nicht der Abrufzeitpunkt) */
    public static function bandSync(?array $st = null): array
    {
        $st ??= self::state();
        $ts = isset($st['newest_data_ts']) ? (int)$st['newest_data_ts'] : null;
        if (!$ts) return ['ts' => null, 'min' => null, 'warn' => false, 'text' => 'Noch keine Messdaten vom Band.'];
        $min = max(0, intdiv(time() - $ts, 60));
        $txt = $min < 60 ? "vor $min Min." : ($min < 1440 ? 'vor ' . intdiv($min, 60) . ' Std.' : 'vor ' . intdiv($min, 1440) . ' Tagen');
        return ['ts' => self::local($ts), 'min' => $min, 'warn' => $min > 180, 'text' => 'Band zuletzt synchronisiert: ' . $txt,
            'hint' => $min > 180 ? 'Öffne die Garmin-Connect-App auf dem iPhone, damit das Band synchronisiert.' : ''];
    }

    /**
     * Antwort speichern und übersetzen.
     * 1. Roh speichern, zuerst und unverändert: je Datensatz (mit ID), sonst je Tag.
     * 2. Unbekannte Felder in den Felderkatalog eintragen.
     * 3. In Messwerte, Trainings und Tagesverläufe übersetzen.
     * 4. IDs von Aktivitäten für Details und FIT vormerken.
     */
    public static function ingest(array $ep, $json, string $body, string $fallbackDay, ?array &$st = null): array
    {
        $cat = Garmin::categoryOf($ep['path'] . ' ' . ($ep['label'] ?? '')) ?? 'other';
        $byDay = []; $norm = []; $recs = Garmin::recordList($json);
        // Update 15b: Garmin-Connect-Schreibweisen in die bekannten Feldnamen übersetzen (nur für die Auswertung, roh bleibt roh)
        foreach ($recs as $i => $rec) { $n = self::normalize($cat, $rec); $d = Garmin::recordDate($n) ?? $fallbackDay; $byDay[$d][] = $i; $norm[$i] = $n; }
        $byDay = array_map(fn($ix) => array_map(fn($i) => [$recs[$i], $norm[$i]], $ix), $byDay);
        $saved = 0; $fields = []; $newest = 0;
        foreach ($byDay as $d => $list) {
            $noId = [];
            foreach ($list as [$rec, $nrec]) {
                $rid = !empty($ep['_rec_id']) ? (string)$ep['_rec_id'] : Garmin::recordId($rec);
                if ($rid !== null) Garmin::storeRaw($ep, $d, json_encode($rec, JSON_UNESCAPED_UNICODE), $rid); else $noId[] = $rec;
            }
            if ($noId) Garmin::storeRaw($ep, $d, json_encode($noId, JSON_UNESCAPED_UNICODE));
            foreach ($list as [$raw, $rec]) {
                Garmin::fieldsOf($raw, '', $fields);
                $newest = max($newest, self::newestTs($rec));
                [$samples, $workouts, $intra] = self::map($cat, $rec, $d);
                $saved += self::storeSamples($samples) + self::storeWorkouts($workouts) + self::storeIntraday($intra);
                if ($cat === 'activities' && !empty($workouts) && !empty($rec['samples'])) {
                    $sum = isset($rec['summary']) && is_array($rec['summary']) ? $rec['summary'] : $rec;
                    self::samplesFromGarmin((array)$rec['samples'], (int)($sum['startTimeInSeconds'] ?? 0));
                }
                if ($st !== null) self::queueChildren($st, $cat, $rec, $d);
            }
        }
        if ($fields) self::catalogFields($cat, $fields);
        if ($st !== null && $newest > 0 && $newest <= time() + 600) $st['newest_data_ts'] = max((int)($st['newest_data_ts'] ?? 0), $newest);
        return ['saved' => $saved, 'days' => array_keys($byDay), 'records' => count($recs)];
    }

    /**
     * Update 15b: Die Personal API liefert Garmin-Connect-Antworten. Deren Feldnamen weichen von der Health API ab.
     * Hier werden nur vorhandene Werte umbenannt (nichts geschätzt). Welche Felder wirklich kommen, zeigt der Felderkatalog.
     */
    public static function normalize(string $cat, array $r): array
    {
        $ts = function ($v): ?int {   // Zeitstempel: Millisekunden, Sekunden oder GMT-Text
            if (is_numeric($v)) return (int)($v > 1e12 ? $v / 1000 : $v);
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $v)) { $t = strtotime(substr(str_replace('T', ' ', $v), 0, 19) . ' UTC'); return $t ?: null; }
            return null;
        };
        foreach (['dailySleepDTO', 'hrvSummary', 'generic', 'summaryDTO'] as $inner) {   // Werte stecken in einem Unterobjekt
            if (isset($r[$inner]) && is_array($r[$inner]) && !array_is_list($r[$inner])) $r += $r[$inner];
        }
        if (isset($r['values']) && is_array($r['values']) && !array_is_list($r['values'])) $r += $r['values'];
        // Schlaf
        if (!isset($r['startTimeInSeconds']) && ($t = $ts($r['sleepStartTimestampGMT'] ?? null))) $r['startTimeInSeconds'] = $t;
        if (!isset($r['durationInSeconds']) && is_numeric($r['sleepTimeSeconds'] ?? null) && isset($r['sleepStartTimestampGMT'])) {
            $end = $ts($r['sleepEndTimestampGMT'] ?? null);
            $r['durationInSeconds'] = $end && isset($r['startTimeInSeconds']) ? $end - $r['startTimeInSeconds'] : (int)$r['sleepTimeSeconds'];
        }
        if ($cat === 'sleep' && !isset($r['sleepLevelsMap']) && is_array($r['sleepLevels'] ?? null)) {
            $lv = [0 => 'deep', 1 => 'light', 2 => 'rem', 3 => 'awake'];
            foreach ($r['sleepLevels'] as $x) {
                if (!is_array($x) || !isset($lv[(int)round((float)($x['activityLevel'] ?? -1))])) continue;
                $a = $ts($x['startGMT'] ?? null); $b = $ts($x['endGMT'] ?? null);
                if ($a && $b > $a) $r['sleepLevelsMap'][$lv[(int)round((float)$x['activityLevel'])]][] = ['startTimeInSeconds' => $a, 'endTimeInSeconds' => $b];
            }
        }
        // Aktivitäten (Liste und Details)
        if ($cat === 'activities') {
            if (!isset($r['startTimeInSeconds']) && ($t = $ts($r['startTimeGMT'] ?? $r['beginTimestamp'] ?? null))) $r['startTimeInSeconds'] = $t;
            if (!isset($r['durationInSeconds']) && is_numeric($r['duration'] ?? null)) $r['durationInSeconds'] = (int)round((float)$r['duration']);
            if (!isset($r['distanceInMeters']) && is_numeric($r['distance'] ?? null)) $r['distanceInMeters'] = (float)$r['distance'];
            $type = $r['activityType'] ?? $r['activityTypeDTO'] ?? null;
            if (is_array($type) && isset($type['typeKey'])) $r['activityType'] = (string)$type['typeKey'];
        }
        // Tageswerte
        if (!isset($r['moderateIntensityDurationInSeconds']) && is_numeric($r['moderateIntensityMinutes'] ?? null)) $r['moderateIntensityDurationInSeconds'] = 60 * (float)$r['moderateIntensityMinutes'];
        if (!isset($r['vigorousIntensityDurationInSeconds']) && is_numeric($r['vigorousIntensityMinutes'] ?? null)) $r['vigorousIntensityDurationInSeconds'] = 60 * (float)$r['vigorousIntensityMinutes'];
        // Gewicht (Gramm wie in der Health API)
        if (isset($r['latestWeight']) && is_array($r['latestWeight'])) {
            $w = $r['latestWeight'];
            if (is_numeric($w['weight'] ?? null)) $r['weightInGrams'] = (float)$w['weight'];
            if (is_numeric($w['bodyFat'] ?? null)) $r['bodyFatInPercent'] = (float)$w['bodyFat'];
            if ($t = $ts($w['date'] ?? $w['timestampGMT'] ?? null)) $r['measurementTimeInSeconds'] = $t;
        }
        // Body Battery: letzter Stand des Tages aus dem Verlauf [[Zeit, Stand], ...]
        $bbv = $r['bodyBatteryValuesArray'] ?? null;
        if (is_array($bbv) && $bbv && !isset($r['bodyBatteryMostRecentValue'])) {
            $start = $ts($bbv[0][0] ?? null); $off = [];
            foreach ($bbv as $p) if (is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null)) { $off[$ts($p[0]) - $start] = (float)$p[1]; $last = (float)$p[1]; }
            if (isset($last)) { $r['bodyBatteryMostRecentValue'] = $last; $r['startTimeInSeconds'] ??= $start; $r['timeOffsetBodyBatteryValues'] ??= $off; }
        }
        // Puls am Tag: [[Zeit, Puls], ...] → Verlauf
        $hrv = $r['heartRateValues'] ?? null;
        if (is_array($hrv) && $hrv && !isset($r['timeOffsetHeartRateSamples'])) {
            $start = $ts($hrv[0][0] ?? null); $off = [];
            foreach ($hrv as $p) if (is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null)) $off[$ts($p[0]) - $start] = (float)$p[1];
            if ($start && $off) { $r['startTimeInSeconds'] ??= $start; $r['timeOffsetHeartRateSamples'] = $off; }
        }
        return $r;
    }

    /** Neuester Messzeitpunkt in einem Datensatz (Start + Dauer, größter Versatz in Verläufen) */
    public static function newestTs(array $rec): int
    {
        $sum = isset($rec['summary']) && is_array($rec['summary']) ? $rec['summary'] : $rec;
        $start = $sum['startTimeInSeconds'] ?? $sum['measurementTimeInSeconds'] ?? null;
        if (!is_numeric($start)) return 0;
        $t = (int)$start + (is_numeric($sum['durationInSeconds'] ?? null) ? (int)$sum['durationInSeconds'] : 0);
        foreach ($rec as $k => $v) {
            if (str_starts_with((string)$k, 'timeOffset') && is_array($v) && $v) {
                $keys = array_filter(array_keys($v), 'is_numeric');
                if ($keys) $t = max($t, (int)$start + (int)max($keys));
            }
        }
        return $t;
    }

    /** Aktivität gesehen → Details/FIT vormerken; Datei-Liste mit Download-Adresse → Datei vormerken */
    private static function queueChildren(array &$st, string $cat, array $rec, string $day): void
    {
        $q = (array)($st['child_queue'] ?? []);
        $url = $rec['callbackURL'] ?? $rec['fileUrl'] ?? $rec['downloadUrl'] ?? null;
        if (is_string($url) && str_starts_with($url, 'https://') && preg_match('/fit/i', (string)($rec['fileType'] ?? 'FIT') . $url)) {
            $key = 'url:' . sha1($url);
            if (!in_array($key, array_column($q, 'key'), true)) $q[] = ['key' => $key, 'url' => $url, 'day' => $day];
        } elseif ($cat === 'activities' && ($id = $rec['activityId'] ?? $rec['summaryId'] ?? ($rec['summary']['activityId'] ?? null)) !== null) {
            $hasChild = (bool)array_filter(Garmin::config()['endpoints'], fn($e) => !empty($e['enabled']) && !empty($e['child']));
            if ($hasChild && !in_array('id:' . $id, array_column($q, 'key'), true)) $q[] = ['key' => 'id:' . $id, 'id' => (string)$id, 'day' => $day];
        }
        $st['child_queue'] = array_slice($q, -300);
    }

    /** Messpunkte aus der Garmin-JSON-Antwort (falls keine FIT-Datei) ebenfalls als Zeitreihe speichern */
    private static function samplesFromGarmin(array $samples, int $start): void
    {
        if (!$start || !$samples) return;
        $w = Db::one("SELECT id FROM d3_workouts WHERE source = 'garmin' AND start_at = ?", [self::local($start)]);
        if (!$w) return;
        if (Db::value('SELECT COUNT(*) FROM d3_activity_samples WHERE workout_id = ?', [$w['id']]) > count($samples)) return; // FIT ist genauer
        $rows = [];
        foreach ($samples as $p) {
            if (!is_array($p) || !is_numeric($p['startTimeInSeconds'] ?? null)) continue;
            $rows[] = ['ts' => (int)$p['startTimeInSeconds'], 'hr' => $p['heartRate'] ?? null, 'speed' => $p['speedMetersPerSecond'] ?? null, 'dist' => $p['totalDistanceInMeters'] ?? null,
                'elev' => $p['elevationInMeters'] ?? null, 'cad' => $p['stepsPerMinute'] ?? null, 'power' => $p['powerInWatts'] ?? null, 'temp' => $p['airTemperatureCelcius'] ?? $p['temperature'] ?? null,
                'lat' => $p['latitudeInDegree'] ?? null, 'lon' => $p['longitudeInDegree'] ?? null];
        }
        FitParser::storeSamples((int)$w['id'], $rows, $start);
    }

    /** Felder, die die App schon auswertet (alles andere ist im Felderkatalog „neu“) */
    public static function knownFields(): array
    {
        static $k = null;
        if ($k !== null) return $k;
        $k = ['calendarDate', 'summaryId', 'activityId', 'startTimeInSeconds', 'startTimeOffsetInSeconds', 'durationInSeconds', 'measurementTimeInSeconds', 'steps', 'totalSteps',
            'activeKilocalories', 'bmrKilocalories', 'restingHeartRateInBeatsPerMinute', 'restingHeartRate', 'averageStressLevel', 'overallStressLevel', 'moderateIntensityDurationInSeconds',
            'vigorousIntensityDurationInSeconds', 'bodyBatteryMostRecentValue', 'averageBodyBattery', 'lastNightAvg', 'hrvValue', 'weeklyAvg', 'averageSpO2', 'avgSpo2', 'spo2Value',
            'avgWakingRespirationValue', 'avgSleepRespirationValue', 'respirationValue', 'vo2Max', 'vo2MaxPreciseValue', 'fitnessAge', 'score', 'trainingReadinessScore', 'weightInGrams',
            'bodyFatInPercent', 'overallSleepScore', 'overallSleepScore.value', 'sleepScore', 'sleepLevelsMap', 'sleepTimeSeconds', 'naps', 'summary', 'samples', 'laps', 'activityType', 'activityName',
            'elapsedDurationInSeconds', 'distanceInMeters', 'averageHeartRateInBeatsPerMinute', 'averageHR', 'calories', 'timeOffsetHeartRateSamples', 'timeOffsetStressLevelValues',
            'timeOffsetBodyBatteryValues', 'timeOffsetSpo2Values', 'timeOffsetEpochToBreaths', 'hrvValues', 'timeOffsetSleepSpo2', 'timeOffsetSleepRespiration', 'meanHeartRateInBeatsPerMinute',
            'maxHeartRateInBeatsPerMinute', 'averageSpeedInMetersPerSecond', 'maxSpeedInMetersPerSecond', 'totalElevationGainInMeters', 'totalElevationLossInMeters',
            'averageRunCadenceInStepsPerMinute', 'averagePowerInWatts', 'maxPowerInWatts', 'aerobicTrainingEffect', 'anaerobicTrainingEffect', 'activityTrainingLoad', 'recoveryTimeInHours',
            'deviceName', 'trainingEffectLabel', 'callbackURL', 'fileType', 'userId', 'userAccessToken'];
        foreach (Metrics::all() as $m) if (!empty($m['garmin'][1])) foreach ((array)$m['garmin'][1] as $f) $k[] = $f;
        foreach (self::customMetrics() as $c) $k[] = $c['path'];
        $k = array_flip($k);
        return $k;
    }

    /** Felderkatalog fortschreiben (nur Name und Typ, keine Werte) */
    public static function catalogFields(string $dtype, array $fields): void
    {
        if (!Aggregator::hasTable('d3_garmin_fields')) return;
        $known = self::knownFields();
        foreach (array_slice($fields, 0, 300, true) as $path => $type) {
            $path = mb_substr((string)$path, 0, 250);
            $leaf = preg_replace('/^.*[.\]]/', '', $path);
            $isKnown = isset($known[$path]) || isset($known[$leaf]) || (bool)array_filter(array_keys($known), fn($k) => str_starts_with($path, $k . '.') || str_starts_with($path, $k . '[]'));
            Db::run('INSERT INTO d3_garmin_fields (dtype, path, ftype, first_seen, last_seen, seen, status) VALUES (?,?,?,NOW(),NOW(),1,?)
                ON DUPLICATE KEY UPDATE last_seen = NOW(), seen = seen + 1, ftype = IF(ftype = \'leer\', VALUES(ftype), ftype)',
                [$dtype, $path, mb_substr((string)$type, 0, 12), $isKnown ? 'genutzt' : 'neu']);
        }
    }

    /** Freigegebene neue Felder als eigene Kennzahlen: [key => [n, u, dtype, path]] */
    public static function customMetrics(): array
    {
        return array_filter((array)Settings::get('garmin_custom_metrics', []), fn($c) => is_array($c) && !empty($c['path']) && !empty($c['dtype']));
    }

    /** Ein neues Feld als Kennzahl freigeben (nur Zahlen-Felder) */
    public static function releaseField(string $dtype, string $path, string $name, string $unit = ''): array
    {
        $f = Db::one('SELECT * FROM d3_garmin_fields WHERE dtype = ? AND path = ?', [$dtype, $path]);
        if (!$f) throw new InvalidArgumentException('Dieses Feld kennt die App nicht.');
        if (!in_array($f['ftype'], ['Zahl', 'Kommazahl'], true)) throw new InvalidArgumentException('Nur Zahlen-Felder lassen sich als Kennzahl anzeigen.');
        $name = trim(mb_substr($name, 0, 60));
        if ($name === '') throw new InvalidArgumentException('Bitte einen Namen eingeben.');
        $key = 'gx_' . substr(sha1($dtype . '|' . $path), 0, 8);
        $all = self::customMetrics();
        $all[$key] = ['n' => $name, 'u' => mb_substr(trim($unit), 0, 12), 'dtype' => $dtype, 'path' => $path];
        Settings::set('garmin_custom_metrics', $all);
        Metrics::reset();
        Db::run("UPDATE d3_garmin_fields SET status = 'freigegeben', metric_key = ? WHERE dtype = ? AND path = ?", [$key, $dtype, $path]);
        return ['key' => $key] + $all[$key];
    }

    public static function ignoreField(string $dtype, string $path): void
    {
        Db::run("UPDATE d3_garmin_fields SET status = 'ignoriert' WHERE dtype = ? AND path = ? AND status = 'neu'", [$dtype, $path]);
    }

    /** Erstes vorhandenes Feld (auch verschachtelt mit Punkt, z. B. overallSleepScore.value) */
    public static function pickField(array $rec, array $names)
    {
        foreach ($names as $n) {
            $v = $rec;
            foreach (explode('.', $n) as $part) { if (!is_array($v) || !array_key_exists($part, $v)) { $v = null; break; } $v = $v[$part]; }
            if ($v !== null && $v !== '' && !is_array($v)) return $v;
        }
        return null;
    }

    private static function local(int $ts): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s');
    }

    /** Ein Garmin-Datensatz → [Messwerte, Trainings]. Feldnamen nach der Garmin-Health-API; unbekannte Felder werden ignoriert. */
    public static function map(string $cat, array $rec, string $day): array
    {
        $s = []; $w = [];
        $start = self::pickField($rec, ['startTimeInSeconds', 'measurementTimeInSeconds']);
        $startTs = is_numeric($start) ? (int)$start : strtotime($day . ' 12:00:00');
        $dayStart = $day . ' 00:00:00'; $dayEnd = $day . ' 23:59:00';
        $num = function (string $metric, array $fields, float $factor = 1.0, bool $point = false) use (&$s, $rec, $dayStart, $dayEnd, $startTs) {
            $v = self::pickField($rec, $fields);
            if (!is_numeric($v)) return;
            $v = round((float)$v * $factor, 2);
            $at = $point ? self::local($startTs) : $dayStart;
            $s[] = ['metric' => $metric, 'start' => $at, 'end' => $point ? $at : $dayEnd, 'value' => $v, 'text' => ''];
        };
        if ($cat === 'daily' || $cat === 'other') {
            $num('steps', ['steps', 'totalSteps']);
            $num('active_kcal', ['activeKilocalories']);
            $num('basal_kcal', ['bmrKilocalories']);
            $num('resting_hr', ['restingHeartRateInBeatsPerMinute', 'restingHeartRate']);
            $num('stress', ['averageStressLevel']);
            $mod = self::pickField($rec, ['moderateIntensityDurationInSeconds']); $vig = self::pickField($rec, ['vigorousIntensityDurationInSeconds']);
            if (is_numeric($mod) || is_numeric($vig)) $s[] = ['metric' => 'exercise_min', 'start' => $dayStart, 'end' => $dayEnd, 'value' => round(((float)$mod + 2 * (float)$vig) / 60, 1), 'text' => ''];
            $bb = self::pickField($rec, ['bodyBatteryMostRecentValue']); // Update 14: „geladen“ ist kein Body-Battery-Stand (eigene Datenart bb_charged)
            if (is_numeric($bb)) $s[] = ['metric' => 'body_battery', 'start' => $dayStart, 'end' => $dayEnd, 'value' => (float)$bb, 'text' => ''];
        }
        if ($cat === 'resting_hr') $num('resting_hr', ['restingHeartRateInBeatsPerMinute', 'restingHeartRate', 'value']);
        if ($cat === 'stress') $num('stress', ['averageStressLevel', 'overallStressLevel']);
        if ($cat === 'body_battery') $num('body_battery', ['bodyBatteryMostRecentValue', 'averageBodyBattery', 'value']);
        if ($cat === 'hrv') $num('hrv', ['lastNightAvg', 'hrvValue', 'weeklyAvg']);
        if ($cat === 'spo2') $num('spo2', ['averageSpO2', 'avgSpo2', 'spo2Value']);
        if ($cat === 'respiration') $num('resp_rate', ['avgWakingRespirationValue', 'avgSleepRespirationValue', 'respirationValue']);
        if ($cat === 'vo2max' || $cat === 'fitness_age') { $num('vo2max', ['vo2Max', 'vo2MaxPreciseValue', 'vo2max']); $num('fitness_age', ['fitnessAge']); }
        if ($cat === 'readiness') $num('garmin_readiness', ['score', 'trainingReadinessScore', 'value']);
        if ($cat === 'weight') { $num('weight', ['weightInGrams'], 0.001, true); $num('body_fat', ['bodyFatInPercent'], 1, true); }
        if ($cat === 'sleep') {
            $num('sleep_score', ['overallSleepScore.value', 'sleepScore', 'sleepScores.overall.value']);
            $map = is_array($rec['sleepLevelsMap'] ?? null) ? $rec['sleepLevelsMap'] : null;
            $stage = ['deep' => 'deep', 'light' => 'core', 'rem' => 'rem', 'awake' => 'awake'];
            $any = false;
            if ($map) foreach ($map as $lvl => $list) {
                if (!isset($stage[$lvl]) || !is_array($list)) continue;
                foreach ($list as $iv) {
                    if (!isset($iv['startTimeInSeconds'], $iv['endTimeInSeconds'])) continue;
                    $s[] = ['metric' => 'sleep', 'start' => self::local((int)$iv['startTimeInSeconds']), 'end' => self::local((int)$iv['endTimeInSeconds']), 'value' => null, 'text' => $stage[$lvl]];
                    $any = true;
                }
            }
            $dur = self::pickField($rec, ['durationInSeconds', 'sleepTimeSeconds']);
            if (!$any && is_numeric($dur) && is_numeric($start)) {
                $s[] = ['metric' => 'sleep', 'start' => self::local((int)$start), 'end' => self::local((int)$start + (int)$dur), 'value' => null, 'text' => 'asleep'];
            }
        }
        if ($cat === 'activities') {
            // Update 14: Aktivitätsdetails haben die Kennzahlen unter „summary“, dazu „samples“ (Verlauf, GPS) und „laps“
            $sum = isset($rec['summary']) && is_array($rec['summary']) ? $rec['summary'] : $rec;
            $start = self::pickField($sum, ['startTimeInSeconds']);
            $dur = self::pickField($sum, ['durationInSeconds', 'elapsedDurationInSeconds']);
            $type = (string)(self::pickField($sum, ['activityType', 'activityName']) ?? 'Training');
            if (is_numeric($dur) && is_numeric($start) && (float)$dur >= 60) {
                $w[] = ['activity' => self::activityName($type), 'start' => self::local((int)$start), 'end' => self::local((int)$start + (int)$dur), 'duration_min' => round((float)$dur / 60, 1),
                    'energy_kcal' => is_numeric($x = self::pickField($sum, ['activeKilocalories', 'calories'])) ? (float)$x : null,
                    'distance_km' => is_numeric($x = self::pickField($sum, ['distanceInMeters'])) ? round((float)$x / 1000, 2) : null,
                    'avg_hr' => is_numeric($x = self::pickField($sum, ['averageHeartRateInBeatsPerMinute', 'averageHR'])) ? (float)$x : null, 'type' => $type,
                    'details' => self::activityDetails($sum, (array)($rec['samples'] ?? []), (array)($rec['laps'] ?? []), (int)$start, (int)$dur)];
            }
        }
        if ($cat === 'sleep') {
            foreach ((array)($rec['naps'] ?? []) as $nap) {
                $ns = self::pickField((array)$nap, ['startTimeInSeconds']); $nd = self::pickField((array)$nap, ['durationInSeconds', 'napDurationInSeconds']);
                if (is_numeric($ns) && is_numeric($nd) && $nd > 0) $s[] = ['metric' => 'nap_min', 'start' => self::local((int)$ns), 'end' => self::local((int)$ns + (int)$nd), 'value' => round((float)$nd / 60, 1), 'text' => ''];
            }
        }

        // Update 14: alle weiteren Datenarten aus der Registry (Metrics). Neue Datenart = ein Eintrag dort, hier nichts ändern.
        $have = array_flip(array_column($s, 'metric'));
        $srcRec = ($cat === 'activities' && isset($rec['summary']) && is_array($rec['summary'])) ? $rec['summary'] : $rec;
        $point = in_array($cat, ['weight', 'activities', 'hydration'], true);
        $recTs = self::pickField($srcRec, ['startTimeInSeconds', 'measurementTimeInSeconds']);
        $recTs = is_numeric($recTs) ? (int)$recTs : $startTs;
        $maps = Metrics::garminMap();
        foreach (array_merge($maps[$cat] ?? [], $cat === 'other' ? ($maps['daily'] ?? []) : []) as [$key, $fields, $factor]) {
            if (isset($have[$key])) continue;
            $v = self::pickField($srcRec, $fields);
            if ($key === 'training_status' && is_string($v)) $v = self::TRAINING_STATUS[strtoupper(preg_replace('/_\d+$/', '', $v))] ?? null;
            if (!is_numeric($v)) continue;
            $at = $point ? self::local($recTs) : $dayStart;
            $s[] = ['metric' => $key, 'start' => $at, 'end' => $point ? $at : $dayEnd, 'value' => round((float)$v * $factor, 2), 'text' => ''];
            $have[$key] = true;
        }

        // Update 14: Tagesverläufe (je Minute) → d3_intraday
        $base = is_numeric($start) ? (int)$start : (is_numeric(self::pickField($rec, ['startTimeInSeconds'])) ? (int)self::pickField($rec, ['startTimeInSeconds']) : null);
        $i = [];
        $off = function (string $metric, $map) use (&$i, $base) {
            if (!is_array($map) || $base === null) return;
            foreach ($map as $o => $v) {
                if (!is_numeric($v) || (float)$v < 0 || !is_numeric($o)) continue; // negative Werte = „keine Messung“ bei Garmin
                $m = intdiv($base + (int)$o, 60) * 60;
                $i[$metric][$m][] = (float)$v;
            }
        };
        if ($cat === 'daily' || $cat === 'other') $off('hr', $rec['timeOffsetHeartRateSamples'] ?? null);
        if ($cat === 'stress' || $cat === 'body_battery') { $off('stress', $rec['timeOffsetStressLevelValues'] ?? null); $off('body_battery', $rec['timeOffsetBodyBatteryValues'] ?? null); }
        if ($cat === 'spo2') $off('spo2', $rec['timeOffsetSpo2Values'] ?? null);
        if ($cat === 'respiration') $off('resp_rate', $rec['timeOffsetEpochToBreaths'] ?? null);
        if ($cat === 'hrv') $off('hrv', $rec['hrvValues'] ?? null);
        if ($cat === 'sleep') { $off('spo2', $rec['timeOffsetSleepSpo2'] ?? null); $off('resp_rate', $rec['timeOffsetSleepRespiration'] ?? null); }
        if ($cat === 'epochs' && $base !== null) {
            $q = intdiv($base, 900) * 900;
            if (is_numeric($x = self::pickField($rec, ['steps']))) $i['steps_15'][$q][] = (float)$x;
            if (is_numeric($x = self::pickField($rec, ['meanHeartRateInBeatsPerMinute']))) $i['hr'][$q][] = (float)$x;
        }
        $intra = [];
        foreach ($i as $metric => $byTs) foreach ($byTs as $ts => $vals) {
            $intra[] = ['metric' => $metric, 'ts' => self::local((int)$ts), 'value' => round($metric === 'steps_15' ? array_sum($vals) : array_sum($vals) / count($vals), 1)];
        }
        return [$s, $w, $intra];
    }

    /** Garmin „trainingStatus“ als Zahl (Bedeutung: Metrics::CODES) */
    public const TRAINING_STATUS = ['NO_STATUS' => 0, 'DETRAINING' => 1, 'RECOVERY' => 2, 'MAINTAINING' => 3, 'PRODUCTIVE' => 4, 'PEAKING' => 5, 'OVERREACHING' => 6, 'UNPRODUCTIVE' => 7, 'STRAINED' => 8];

    /**
     * Update 14: Details einer Aktivität für die Aktivitätsseite (in d3_workouts.details_json, gleiches Format wie bei Google Health,
     * dazu Verlauf „series“, GPS-Linie „track“ und Trainingseffekt). Nur was Garmin liefert, nichts geschätzt außer klar Abgeleitetem
     * (km-Splits und Schrittlänge werden aus Strecke, Zeit und Kadenz gerechnet).
     */
    public static function activityDetails(array $sum, array $samples, array $laps, int $start, int $dur): ?array
    {
        $f = fn(array $names, float $k = 1.0) => is_numeric($v = self::pickField($sum, $names)) ? round((float)$v * $k, 2) : null;
        $out = [
            'max_hr' => $f(['maxHeartRateInBeatsPerMinute', 'maxHR']),
            'avg_speed' => $f(['averageSpeedInMetersPerSecond']), 'max_speed' => $f(['maxSpeedInMetersPerSecond']),
            'elev_m' => $f(['totalElevationGainInMeters', 'elevationGain']), 'elev_loss_m' => $f(['totalElevationLossInMeters', 'elevationLoss']),
            'cadence' => $f(['averageRunCadenceInStepsPerMinute', 'averageBikeCadenceInRoundsPerMinute', 'averageSwimCadenceInStrokesPerMinute']),
            'power_avg' => $f(['averagePowerInWatts', 'avgPower']), 'power_max' => $f(['maxPowerInWatts', 'maxPower']),
            'steps' => $f(['steps']), 'te_aerobic' => $f(['aerobicTrainingEffect', 'totalTrainingEffect']), 'te_anaerobic' => $f(['anaerobicTrainingEffect']),
            'load' => $f(['activityTrainingLoad', 'trainingLoad']), 'recovery_h' => $f(['recoveryTimeInHours']) ?? (($x = $f(['recoveryTimeInMinutes'])) !== null ? round($x / 60, 1) : null),
            'vo2max' => $f(['vo2Max', 'vO2MaxValue']), 'device' => is_string($x = self::pickField($sum, ['deviceName'])) ? mb_substr($x, 0, 60) : null,
            'te_label' => is_string($x = self::pickField($sum, ['trainingEffectLabel'])) ? mb_substr($x, 0, 40) : null,
        ];
        if ($out['avg_speed'] > 0) $out['pace_s'] = round(1000 / $out['avg_speed']);
        if ($out['avg_speed'] > 0 && $out['cadence'] > 60) $out['stride_cm'] = round($out['avg_speed'] * 60 / $out['cadence'] * 100);
        // Verlauf (höchstens 400 Punkte) und GPS-Linie (höchstens 500 Punkte)
        $pts = [];
        foreach ($samples as $p) {
            if (!is_array($p) || !is_numeric($p['startTimeInSeconds'] ?? null)) continue;
            $pts[] = $p;
        }
        usort($pts, fn($a, $b) => $a['startTimeInSeconds'] <=> $b['startTimeInSeconds']);
        if ($pts) {
            $step = max(1, (int)ceil(count($pts) / 400));
            $ser = ['t' => [], 'hr' => [], 'speed' => [], 'elev' => [], 'cad' => [], 'power' => [], 'dist' => []];
            foreach ($pts as $k => $p) {
                if ($k % $step) continue;
                $ser['t'][] = (int)$p['startTimeInSeconds'] - $start;
                $ser['hr'][] = is_numeric($p['heartRate'] ?? null) ? (int)$p['heartRate'] : null;
                $ser['speed'][] = is_numeric($p['speedMetersPerSecond'] ?? null) ? round((float)$p['speedMetersPerSecond'], 2) : null;
                $ser['elev'][] = is_numeric($p['elevationInMeters'] ?? null) ? round((float)$p['elevationInMeters'], 1) : null;
                $ser['cad'][] = is_numeric($x = $p['stepsPerMinute'] ?? $p['bikeCadenceInRPM'] ?? null) ? (int)$x : null;
                $ser['power'][] = is_numeric($p['powerInWatts'] ?? null) ? (int)$p['powerInWatts'] : null;
                $ser['dist'][] = is_numeric($p['totalDistanceInMeters'] ?? null) ? round((float)$p['totalDistanceInMeters']) : null;
            }
            $out['series'] = array_filter($ser, fn($col, $k) => $k === 't' || count(array_filter($col, fn($v) => $v !== null)) > 0, ARRAY_FILTER_USE_BOTH);
            $geo = array_values(array_filter($pts, fn($p) => is_numeric($p['latitudeInDegree'] ?? null) && is_numeric($p['longitudeInDegree'] ?? null)));
            if (count($geo) >= 2) {
                $gs = max(1, (int)ceil(count($geo) / 500));
                $track = [];
                foreach ($geo as $k => $p) if ($k % $gs === 0 || $k === count($geo) - 1) $track[] = [round((float)$p['latitudeInDegree'], 5), round((float)$p['longitudeInDegree'], 5)];
                $out['track'] = $track;
                $out['gps'] = true;
            }
            // km-Splits aus der Gesamtstrecke
            $splits = []; $km = 1; $prevT = $start; $prevI = 0;
            foreach ($pts as $k => $p) {
                $d = $p['totalDistanceInMeters'] ?? null;
                if (!is_numeric($d) || $d < $km * 1000) continue;
                $seg = array_slice($pts, $prevI, $k - $prevI + 1);
                $hrs = array_filter(array_map(fn($x) => $x['heartRate'] ?? null, $seg), 'is_numeric');
                $sec = (int)$p['startTimeInSeconds'] - $prevT;
                $splits[] = array_filter(['start' => self::local($prevT), 'end' => self::local((int)$p['startTimeInSeconds']), 'sec' => $sec, 'km' => 1.0, 'pace_s' => $sec,
                    'hr' => $hrs ? (int)round(array_sum($hrs) / count($hrs)) : null], fn($v) => $v !== null);
                $prevT = (int)$p['startTimeInSeconds']; $prevI = $k; $km++;
            }
            if ($splits) $out['splits'] = $splits;
        }
        // Runden: Garmin liefert nur die Startzeiten, Werte je Runde kommen aus dem Verlauf
        $lapStarts = array_values(array_filter(array_map(fn($l) => is_array($l) && is_numeric($l['startTimeInSeconds'] ?? null) ? (int)$l['startTimeInSeconds'] : null, $laps)));
        if (count($lapStarts) >= 2 && $pts) {
            sort($lapStarts); $lapStarts[] = $start + $dur; $L = [];
            for ($k = 0; $k < count($lapStarts) - 1; $k++) {
                [$a, $b] = [$lapStarts[$k], $lapStarts[$k + 1]];
                $seg = array_values(array_filter($pts, fn($p) => $p['startTimeInSeconds'] >= $a && $p['startTimeInSeconds'] < $b));
                $hrs = array_filter(array_map(fn($x) => $x['heartRate'] ?? null, $seg), 'is_numeric');
                $d0 = $seg[0]['totalDistanceInMeters'] ?? null; $d1 = $seg ? (end($seg)['totalDistanceInMeters'] ?? null) : null;
                $kmL = is_numeric($d0) && is_numeric($d1) ? round(((float)$d1 - (float)$d0) / 1000, 3) : null;
                $L[] = array_filter(['start' => self::local($a), 'end' => self::local($b), 'sec' => $b - $a, 'km' => $kmL, 'pace_s' => $kmL > 0.02 ? (int)round(($b - $a) / $kmL) : null,
                    'hr' => $hrs ? (int)round(array_sum($hrs) / count($hrs)) : null], fn($v) => $v !== null);
            }
            $out['laps'] = $L;
        }
        $out = array_filter($out, fn($v) => $v !== null);
        return $out ?: null;
    }

    /** Update 14: Verlaufswerte speichern (Minute für Minute, idempotent) */
    public static function storeIntraday(array $rows): int
    {
        if (!$rows || !Aggregator::hasTable('d3_intraday')) return 0;
        foreach (array_chunk($rows, 400) as $chunk) {
            $place = implode(',', array_fill(0, count($chunk), '(?,?,?)'));
            $args = [];
            foreach ($chunk as $r) array_push($args, $r['metric'], $r['ts'], $r['value']);
            Db::run("INSERT INTO d3_intraday (metric, ts, value) VALUES $place ON DUPLICATE KEY UPDATE value = VALUES(value)", $args);
        }
        return count($rows);
    }

    public static function activityName(string $t): string
    {
        $k = strtoupper(str_replace([' ', '-'], '_', $t));
        $names = ['RUNNING' => 'Laufen', 'TREADMILL_RUNNING' => 'Laufband', 'TRAIL_RUNNING' => 'Trailrunning', 'CYCLING' => 'Radfahren', 'INDOOR_CYCLING' => 'Indoor-Radfahren',
            'STRENGTH_TRAINING' => 'Krafttraining', 'WALKING' => 'Gehen', 'HIKING' => 'Wandern', 'YOGA' => 'Yoga', 'LAP_SWIMMING' => 'Schwimmen', 'SWIMMING' => 'Schwimmen',
            'HIIT' => 'HIIT', 'CARDIO' => 'Cardio', 'SOCCER' => 'Fußball', 'BASKETBALL' => 'Basketball', 'ELLIPTICAL' => 'Crosstrainer', 'ROWING' => 'Rudern', 'INDOOR_ROWING' => 'Rudergerät'];
        return $names[$k] ?? ucfirst(strtolower(str_replace('_', ' ', $t)));
    }

    /** Messwerte idempotent speichern (gleiche Messung = gleiche Zeile) */
    public static function storeSamples(array $rows, string $source = self::SOURCE): int
    {
        $n = 0;
        foreach ($rows as $r) {
            Db::run('INSERT INTO d3_health_samples (metric, source, start_at, end_at, value, text_value) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$r['metric'], $source, $r['start'], $r['end'], $r['value'], $r['text'] ?? '']);
            $n++;
        }
        return $n;
    }

    public static function storeWorkouts(array $rows, string $source = self::SOURCE): int
    {
        $n = 0;
        foreach ($rows as $w) {
            $cat = HealthIngest::workoutCategory($w['type'] ?? $w['activity']);
            $load = round((float)$w['duration_min'] * (($w['avg_hr'] ?? 0) > 0 ? max(0.5, min(2.0, ((float)$w['avg_hr'] - 60) / 70)) : 1.0), 1);
            $det = !empty($w['details']) ? json_encode($w['details'], JSON_UNESCAPED_UNICODE) : null;
            Db::run('INSERT INTO d3_workouts (source, activity, category, start_at, end_at, duration_min, energy_kcal, distance_km, avg_hr, details_json, load_score) VALUES (?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE end_at = VALUES(end_at), duration_min = VALUES(duration_min), energy_kcal = COALESCE(VALUES(energy_kcal), energy_kcal),
                distance_km = COALESCE(VALUES(distance_km), distance_km), avg_hr = COALESCE(VALUES(avg_hr), avg_hr), details_json = COALESCE(VALUES(details_json), details_json)',
                [$source, mb_substr($w['activity'], 0, 80), $cat, $w['start'], $w['end'], $w['duration_min'], $w['energy_kcal'] ?? null, $w['distance_km'] ?? null, $w['avg_hr'] ?? null, $det, $load]);
            $n++;
        }
        return $n;
    }
}
