<?php
declare(strict_types=1);

/**
 * Trainingsbewertung (1–100) und Analyse – ohne KI, aus den Daten der Uhr, Lyfta und dem Plan.
 *
 * Teilnoten (je 0–100, gewichtet; fehlende Teile werden herausgerechnet):
 *   Plan umgesetzt 30 % · Intensität passend 25 % · Ausführung 25 % · Bereitschaft beachtet 10 % · Erholungspuls 10 %
 * Dazu deine gefühlte Anstrengung (RPE 1–10). Ergebnis + Hinweise fließen in die nächsten Pläne ein.
 */
final class Rating
{
    private const WEIGHTS = ['plan' => 0.30, 'intensity' => 0.25, 'execution' => 0.25, 'readiness' => 0.10, 'recovery' => 0.10];
    public const LABELS = ['plan' => 'Plan umgesetzt', 'intensity' => 'Intensität passend', 'execution' => 'Ausführung', 'readiness' => 'Bereitschaft beachtet', 'recovery' => 'Erholungspuls'];
    private const RPE_TARGET = ['leicht' => [2, 4], 'mittel' => [4, 6], 'hart' => [7, 9]];

    private static bool $ready = false;

    /** Tabelle bei Bedarf anlegen (kein manuelles SQL-Update nötig) */
    public static function ensureTable(): void
    {
        if (self::$ready) return;
        if (!Aggregator::hasTable('d3_workout_ratings')) {
            Db::pdo()->exec("CREATE TABLE IF NOT EXISTS d3_workout_ratings (
              workout_id    BIGINT UNSIGNED NOT NULL,
              day           DATE         NOT NULL,
              score         TINYINT      NULL,
              rpe           TINYINT      NULL,
              note          VARCHAR(300) NOT NULL DEFAULT '',
              analysis_json MEDIUMTEXT   NULL,
              data_hash     CHAR(32)     NOT NULL DEFAULT '',
              computed_at   DATETIME     NULL,
              PRIMARY KEY (workout_id),
              KEY idx_day (day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        self::$ready = true;
    }

    /** Bewertung eines Trainings (berechnet neu, wenn sich Daten geändert haben) */
    public static function forWorkout(int $id, string $reason = ''): ?array
    {
        self::ensureTable();
        Study::ensureTables();
        $w = Analysis::workoutDetail($id, false);
        if (!$w) return null;
        $row = Db::one('SELECT * FROM d3_workout_ratings WHERE workout_id = ?', [$id]);
        $ov = Db::one('SELECT * FROM d3_workout_overrides WHERE workout_id = ?', [$id]);
        $w = self::applyOverrides($w, $ov);
        $hash = md5(json_encode([$w['duration_min'], $w['avg_hr'], count($w['hr']['series'] ?? []), $w['plan'] ?? null, $row['rpe'] ?? null, $w['lyfta']['volume'] ?? null, $w['run']['splits'] ?? null, $ov, 4]));
        if ($row && $row['data_hash'] === $hash && $row['analysis_json'] && $reason === '') {
            return self::present($row);
        }
        if (!empty($ov['excluded'])) {
            $a = ['score' => null, 'label' => 'Nicht bewertet', 'parts' => [], 'good' => [], 'improve' => [], 'next' => [], 'excluded' => true,
                'note_override' => 'Von dir als „falsche Daten“ markiert – zählt nicht in die Bewertung.'];
        } else {
            $a = self::compute($w, $row['rpe'] ?? ($ov['rpe'] ?? null));
            if (!empty($ov['aborted'])) $a['improve'][] = 'Training abgebrochen' . ($ov['note'] ? ' (' . $ov['note'] . ')' : '') . ' – Plan-Teil entsprechend niedriger.';
            $a['check'] = self::verify($w, $a, $row['rpe'] ?? null);
        }
        Db::run('INSERT INTO d3_workout_ratings (workout_id, day, score, rpe, note, analysis_json, data_hash, computed_at) VALUES (?,?,?,?,?,?,?,NOW())
                 ON DUPLICATE KEY UPDATE day = VALUES(day), score = VALUES(score), analysis_json = VALUES(analysis_json), data_hash = VALUES(data_hash), computed_at = NOW()',
            [$id, $w['day'], $a['score'], $row['rpe'] ?? null, $row['note'] ?? '', json_encode($a, JSON_UNESCAPED_UNICODE), $hash]);
        self::saveVersion($id, $a, $reason);
        return self::present(Db::one('SELECT * FROM d3_workout_ratings WHERE workout_id = ?', [$id]));
    }

    private static function present(array $r): array
    {
        $a = $r['analysis_json'] ? (array)json_decode((string)$r['analysis_json'], true) : [];
        $versions = Aggregator::hasTable('d3_rating_versions') ? array_map(fn($v) => ['version' => (int)$v['version'], 'score' => $v['score'] !== null ? (int)$v['score'] : null,
            'check_score' => $v['check_score'] !== null ? (int)$v['check_score'] : null, 'status' => $v['status'], 'reason' => $v['reason'], 'at' => $v['created_at']],
            Db::all('SELECT * FROM d3_rating_versions WHERE workout_id = ? ORDER BY version DESC LIMIT 10', [$r['workout_id']])) : [];
        $ov = Aggregator::hasTable('d3_workout_overrides') ? Db::one('SELECT * FROM d3_workout_overrides WHERE workout_id = ?', [$r['workout_id']]) : null;
        return $a + ['score' => $r['score'] !== null ? (int)$r['score'] : null, 'rpe' => $r['rpe'] !== null ? (int)$r['rpe'] : null, 'note' => $r['note'],
            'versions' => $versions, 'overrides' => $ov ? array_filter(['duration_min' => $ov['duration_min'] !== null ? (float)$ov['duration_min'] : null, 'plan_day' => $ov['plan_day'],
                'aborted' => (bool)$ov['aborted'], 'excluded' => (bool)$ov['excluded'], 'note' => $ov['note']], fn($v) => $v !== null && $v !== '' && $v !== false) : []];
    }

    /** Deine Korrekturen anwenden: Dauer, falsche Plan-Zuordnung, abgebrochen */
    private static function applyOverrides(array $w, ?array $ov): array
    {
        if (!$ov) return $w;
        if ($ov['duration_min'] !== null) $w['duration_min'] = (float)$ov['duration_min'];
        if ($ov['plan_day']) {
            $dec = Decision::get($ov['plan_day']);
            $w['plan'] = $dec ? Decision::summary($dec) : null;
            $w['plan_intensity'] = $dec['intensity'] ?? null;
            $w['plan_vs_actual'] = $dec ? ['planned_kind' => $dec['kind'], 'rows' => []] : null;
        }
        if ($ov['aborted'] && !empty($w['plan_vs_actual']['rows'])) {
            $w['plan_vs_actual']['rows'][] = ['label' => 'Abgebrochen', 'plan' => 'komplett', 'actual' => 'abgebrochen', 'ok' => false];
        }
        return $w;
    }

    /**
     * Zweite, unabhängige Prüfung: Plausibilität der Rohdaten + einfache Gegenrechnung (anderer Weg als die Hauptbewertung).
     * Weichen beide stark ab oder widerspricht sich etwas, wird nachgefragt statt geraten.
     */
    public static function verify(array $w, array $a, $rpe): array
    {
        $checks = [];
        $flag = function (bool $ok, string $text) use (&$checks): void { $checks[] = ['ok' => $ok, 'text' => $text]; };
        $dur = (float)$w['duration_min'];
        $series = (array)($w['hr']['series'] ?? []);
        $inside = count(array_filter($series, fn($p) => $p[0] >= $w['hr']['start'] && $p[0] <= $w['hr']['end']));
        if ($dur < 3 || $dur > 360) $flag(false, 'Dauer ' . round($dur) . ' min ist unplausibel.');
        if ($series && $dur >= 10 && $inside < $dur * 0.5) $flag(false, 'Pulsdaten decken nur ' . $inside . ' von ' . round($dur) . ' Minuten ab (Uhr nicht getragen oder Lücke).');
        if (($w['hr']['avg'] ?? null) !== null && ($w['hr']['avg'] < 50 || $w['hr']['avg'] > 205)) $flag(false, 'Ø-Puls ' . $w['hr']['avg'] . ' ist unplausibel.');
        if ($w['type'] === 'run' && $w['pace']) {
            [$m, $sec] = array_map('intval', explode(':', $w['pace']));
            $ps = $m * 60 + $sec;
            if ($ps < 150 || $ps > 720) $flag(false, 'Pace ' . $w['pace'] . ' /km passt nicht zu einem Lauf (Distanz/Dauer prüfen).');
        }
        if ($w['type'] === 'strength' && !empty($w['lyfta']) && (float)$w['lyfta']['volume'] <= 0) $flag(false, 'Krafttraining ohne Volumen in Lyfta.');
        $mix = $a['intensity_mix'] ?? null;
        if ($rpe !== null && $mix) {
            if ($rpe >= 8 && $mix['easy'] >= 80) $flag(false, "Gefühlt $rpe/10, aber {$mix['easy']} % der Zeit in Zone 1–2 – stimmt der Puls (Uhr locker?) oder war es muskulär hart?");
            if ($rpe <= 3 && $mix['hard'] >= 30) $flag(false, "Gefühlt nur $rpe/10, aber {$mix['hard']} % in Zone 4–5 – Pulsmessung prüfen.");
        }
        if (!$checks) $flag(true, 'Rohdaten plausibel.');
        // Gegenrechnung: Abstand geplante/gefühlte vs. gemessene Intensität + Vollständigkeit
        $want = ['leicht' => 0, 'mittel' => 1, 'hart' => 2][$w['plan_intensity'] ?? ''] ?? null;
        $got = $mix ? ($mix['hard'] >= 15 ? 2 : ($mix['easy'] >= 75 ? 0 : 1)) : null;
        $complete = !empty($w['plan']['duration_min']) ? min(1.0, $dur / max(1, (float)$w['plan']['duration_min'])) : null;
        $parts = [];
        if ($want !== null && $got !== null) $parts[] = 100 - abs($want - $got) * 35;
        if ($complete !== null) $parts[] = 40 + 60 * $complete;
        if ($rpe !== null && $want !== null) $parts[] = 100 - max(0, abs($rpe - [3, 5, 8][$want]) - 1) * 12;
        $failed = count(array_filter($checks, fn($c) => !$c['ok']));
        $check = $parts ? (int)max(1, min(100, round(array_sum($parts) / count($parts) - $failed * 10))) : null;
        $diff = $check !== null && $a['score'] !== null ? abs($check - $a['score']) : 0;
        $status = ($failed > 0 || $diff > 20) ? 'abweichung' : 'ok';
        $out = ['score' => $check, 'diff' => $diff, 'status' => $status, 'checks' => $checks,
            'question' => $status === 'abweichung' ? ($failed ? $checks[array_key_first(array_filter($checks, fn($c) => !$c['ok']))]['text'] . ' Bitte prüfen oder korrigieren.'
                : "Die beiden Prüfungen weichen ab (Regelwert {$a['score']}, Gegenrechnung $check). Stimmen Dauer, Zuordnung zum Plan und deine Anstrengung?") : ''];
        // Nur bei Widerspruch: zweite Meinung der KI (nur Zahlen, 1 Aufruf)
        if ($status === 'abweichung' && Ai::available()) {
            $payload = ['art' => $w['type'], 'dauer_min' => round($dur), 'geplant' => $w['plan']['kind'] ?? null, 'intensitaet_geplant' => $w['plan_intensity'] ?? null,
                'puls_avg' => $w['hr']['avg'] ?? null, 'zonen_min' => array_column((array)($w['hr']['zones'] ?? []), 'minutes'), 'rpe' => $rpe, 'pace' => $w['pace'] ?? null,
                'regelwert' => $a['score'], 'gegenrechnung' => $check, 'auffaellig' => array_column(array_filter($checks, fn($c) => !$c['ok']), 'text')];
            $res = Ai::structured('rating_check', 'Du prüfst die Bewertung (1–100) eines Trainings. Gib eine eigene Einschätzung (score) und in einem Satz auf Deutsch, welcher Wert plausibler ist und was der Nutzer klären sollte.',
                [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                ['type' => 'object', 'properties' => ['score' => ['type' => 'integer'], 'comment' => ['type' => 'string']], 'required' => ['score', 'comment']], 800);
            if ($res['ok'] && trim((string)($res['data']['comment'] ?? '')) !== '') $out['ai'] = ['score' => max(1, min(100, (int)$res['data']['score'])), 'comment' => mb_substr((string)$res['data']['comment'], 0, 300)];
        }
        return $out;
    }

    private static function saveVersion(int $id, array $a, string $reason): void
    {
        $last = Db::one('SELECT * FROM d3_rating_versions WHERE workout_id = ? ORDER BY version DESC LIMIT 1', [$id]);
        $check = $a['check']['score'] ?? null;
        if ($last && $reason === '' && (int)$last['score'] === (int)$a['score'] && (int)$last['check_score'] === (int)$check) return;
        Db::run('INSERT INTO d3_rating_versions (workout_id, version, score, check_score, status, reason, analysis_json) VALUES (?,?,?,?,?,?,?)',
            [$id, $last ? (int)$last['version'] + 1 : 1, $a['score'], $check, $a['check']['status'] ?? 'ok', mb_substr($reason ?: ($last ? 'Neue Daten' : 'Erste Bewertung'), 0, 300),
             json_encode(['good' => $a['good'] ?? [], 'improve' => $a['improve'] ?? []], JSON_UNESCAPED_UNICODE)]);
    }

    /** Bewertung neu starten (Chat oder Knopf), optional mit Korrekturen */
    public static function rerate(int $id, array $corr = [], string $reason = 'Neu bewertet'): array
    {
        Study::ensureTables();
        if (!Db::value('SELECT id FROM d3_workouts WHERE id = ?', [$id])) throw new InvalidArgumentException('Training nicht gefunden');
        if ($corr) {
            $cur = Db::one('SELECT * FROM d3_workout_overrides WHERE workout_id = ?', [$id]) ?? [];
            $dur = array_key_exists('duration_min', $corr) ? ($corr['duration_min'] === null || $corr['duration_min'] === '' ? null : max(1, min(360, (float)$corr['duration_min']))) : ($cur['duration_min'] ?? null);
            $planDay = array_key_exists('plan_day', $corr) ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$corr['plan_day']) ? $corr['plan_day'] : null) : ($cur['plan_day'] ?? null);
            Db::run('INSERT INTO d3_workout_overrides (workout_id, duration_min, plan_day, aborted, excluded, note) VALUES (?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE duration_min = VALUES(duration_min), plan_day = VALUES(plan_day), aborted = VALUES(aborted), excluded = VALUES(excluded), note = VALUES(note)',
                [$id, $dur, $planDay, (int)(array_key_exists('aborted', $corr) ? !empty($corr['aborted']) : !empty($cur['aborted'])),
                 (int)(array_key_exists('excluded', $corr) ? !empty($corr['excluded']) : !empty($cur['excluded'])), mb_substr((string)($corr['note'] ?? ($cur['note'] ?? '')), 0, 300)]);
            if (array_key_exists('rpe', $corr)) {
                Db::run('INSERT INTO d3_workout_ratings (workout_id, day, rpe, data_hash) VALUES (?, ?, ?, \'\') ON DUPLICATE KEY UPDATE rpe = VALUES(rpe)',
                    [$id, substr((string)Db::value('SELECT start_at FROM d3_workouts WHERE id = ?', [$id]), 0, 10), $corr['rpe'] === null ? null : max(1, min(10, (int)$corr['rpe']))]);
            }
        }
        Db::run("UPDATE d3_workout_ratings SET data_hash = '' WHERE workout_id = ?", [$id]);
        return self::forWorkout($id, $reason);
    }

    /** Gefühlte Anstrengung (1–10) und Notiz speichern → Bewertung neu */
    public static function setRpe(int $id, ?int $rpe, string $note = ''): array
    {
        self::ensureTable();
        $w = Db::one('SELECT start_at FROM d3_workouts WHERE id = ?', [$id]);
        if (!$w) throw new InvalidArgumentException('Training nicht gefunden');
        $rpe = $rpe !== null ? max(1, min(10, $rpe)) : null;
        Db::run('INSERT INTO d3_workout_ratings (workout_id, day, rpe, note, data_hash) VALUES (?,?,?,?,\'\')
                 ON DUPLICATE KEY UPDATE rpe = VALUES(rpe), note = VALUES(note), data_hash = \'\'',
            [$id, substr($w['start_at'], 0, 10), $rpe, mb_substr(trim($note), 0, 300)]);
        return self::forWorkout($id, 'Anstrengung/Notiz geändert');
    }

    /** Für Listen: Noten mehrerer Trainings auf einmal (ohne Neuberechnung) */
    public static function scores(array $ids): array
    {
        if (!$ids) return [];
        self::ensureTable();
        $place = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (Db::all("SELECT workout_id, score, rpe FROM d3_workout_ratings WHERE workout_id IN ($place)", array_map('intval', $ids)) as $r) {
            $out[(int)$r['workout_id']] = ['score' => $r['score'] !== null ? (int)$r['score'] : null, 'rpe' => $r['rpe'] !== null ? (int)$r['rpe'] : null];
        }
        return $out;
    }

    /** Noch nicht bewertete Trainings nachholen (höchstens $max auf einmal) */
    public static function rateMissing(array $ids, int $max = 12): void
    {
        $have = self::scores($ids);
        foreach (array_slice(array_values(array_filter($ids, fn($id) => !isset($have[$id]) || $have[$id]['score'] === null)), 0, $max) as $id) {
            self::forWorkout((int)$id);
        }
    }

    /** Cron: Trainings der letzten Tage bewerten */
    public static function rateRecent(int $days = 3): int
    {
        self::ensureTable();
        $n = 0;
        foreach (Analysis::trainings(now()->modify("-$days days")->format('Y-m-d'), now()->modify('+1 day')->format('Y-m-d')) as $t) {
            if (self::forWorkout($t['id'])) $n++;
        }
        return $n;
    }

    // ------------------------------------------------------------------ Berechnung

    public static function compute(array $w, $rpe = null): array
    {
        $parts = [];
        $good = [];
        $improve = [];
        $next = [];
        $type = $w['type'];
        $zonesZ = $w['hr']['zones'] ?? [];
        $zm = array_map(fn($z) => (int)$z['minutes'], $zonesZ);
        $zTotal = array_sum($zm);
        $easyPct = $zTotal ? ($zm[0] + $zm[1]) / $zTotal : null;
        $hardPct = $zTotal ? ($zm[3] + $zm[4]) / $zTotal : null;
        $plan = $w['plan'] ?? null;
        $intensity = $w['plan_intensity'] ?? null;
        $zones = in_array($type, ['run', 'cardio', 'hiit'], true) ? Analysis::runZones() : null;
        $zonePace = $zones ? array_column($zones['pace'], 'pace', 'key') : [];
        $zoneHr = $zones ? array_column($zones['pace'], 'hr', 'key') : [];

        // ---- 1) Plan umgesetzt
        $planCat = $plan ? (Decision::KIND_CATEGORY[$plan['kind']] ?? 'other') : null;
        $sameKind = $plan && $plan['train'] && self::matches($plan['kind'], $type, $w['category']);
        if ($type === 'yoga' || ($w['category'] === 'mobility' && !$sameKind)) {
            // Yoga ist ein eigener Baustein des Tagesplans
            $sameKind = true;
            $intensity = 'leicht';
            $plannedYoga = (int)($plan['yoga']['minutes'] ?? 0);
            if ($plannedYoga > 0) {
                $parts['plan'] = (int)round(min(1.0, $w['duration_min'] / $plannedYoga) * 100);
                if ($parts['plan'] >= 90) $good[] = "Geplante Yoga-Einheit ({$plannedYoga} min) gemacht.";
            }
        } elseif ($plan && $plan['train'] && $sameKind) {
            $rows = (array)($w['plan_vs_actual']['rows'] ?? []);
            if ($rows) {
                $ok = count(array_filter($rows, fn($r) => $r['ok']));
                $parts['plan'] = (int)round($ok / count($rows) * 100);
                if ($ok === count($rows)) $good[] = 'Plan komplett umgesetzt (' . count($rows) . '/' . count($rows) . ').';
                else {
                    foreach ($rows as $r) {
                        if (!$r['ok']) $improve[] = $r['label'] . ': geplant ' . $r['plan'] . ', gemacht ' . $r['actual'] . ($r['note'] ?? '' ? ' (' . $r['note'] . ')' : '') . '.';
                    }
                }
            }
        } elseif ($plan && $plan['train'] && !$sameKind && in_array($type, ['run', 'strength', 'yoga', 'hiit', 'cardio'], true)) {
            $parts['plan'] = 60;
            $improve[] = 'Geplant war ' . $plan['kind'] . ', gemacht hast du ' . (Analysis::TYPE_NAMES[$type] ?? $type) . ' – sag dem Coach Bescheid, dann passt er den Plan an.';
        } elseif ($plan && !$plan['train'] && $w['load'] > 40) {
            $parts['plan'] = 55;
            $improve[] = 'Eigentlich war Ruhetag geplant – die Erholung kommt heute zu kurz.';
        }

        // ---- 2) Intensität passend (Pulszonen)
        if ($zTotal >= 5 && $type !== 'strength') {
            $target = $intensity && $sameKind ? $intensity : ($type === 'yoga' || $w['category'] === 'mobility' || $w['category'] === 'walk' ? 'leicht' : null);
            if (!$target && $type === 'run' && !empty($zonePace['easy']) && $w['pace']) {
                $target = self::paceSec($w['pace']) >= self::paceSec(explode('–', $zonePace['easy'])[0]) - 5 ? 'leicht' : 'mittel';
            }
            $target ??= 'mittel';
            $ep = (int)round($easyPct * 100);
            $hp = (int)round($hardPct * 100);
            if ($target === 'leicht') {
                $parts['intensity'] = (int)max(20, min(100, 100 - max(0, 75 - $ep) * 2));
                if ($ep >= 75) $good[] = "Schön locker: $ep % der Zeit in Zone 1–2.";
                else {
                    $improve[] = "Für eine lockere Einheit zu intensiv: nur $ep % in Zone 1–2, $hp % in Zone 4–5.";
                    $next[] = 'Nächste lockere Einheit langsamer' . (!empty($zonePace['easy']) ? ': ' . $zonePace['easy'] . ' /km' : '') . (!empty($zoneHr['easy']) ? ', Puls ' . $zoneHr['easy'] : '') . '.';
                }
            } elseif ($target === 'hart') {
                $parts['intensity'] = (int)max(30, min(100, 100 - max(0, 15 - $hp) * 4));
                if ($hp >= 15) $good[] = "Harte Reize gesetzt: $hp % in Zone 4–5.";
                else $improve[] = "Für eine harte Einheit wenig Zeit im roten Bereich ($hp % in Zone 4–5).";
            } else {
                $ok = $hp <= 35 && $ep <= 85;
                $parts['intensity'] = $ok ? 100 : 70;
                if (!$ok) $improve[] = $hp > 35 ? "Mittel geplant, aber $hp % hart – das kostet mehr Erholung." : 'Mittel geplant, aber sehr locker gelaufen.';
            }
        }

        // ---- 3) Ausführung je Art
        if ($type === 'run' && !empty($w['run']['has_watch_data'])) {
            $r = $w['run'];
            $sm = (array)($r['summary'] ?? []);
            $ex = 80;
            if (($sm['evenness'] ?? '') === 'sehr gleichmäßig') { $ex = 95; $good[] = 'Sehr gleichmäßiges Tempo.'; }
            elseif (($sm['evenness'] ?? '') === 'schwankend') { $ex = 65; $improve[] = 'Tempo schwankt stark – gleichmäßiger einteilen.'; }
            if (!empty($sm['negative_split'])) { $ex += 5; $good[] = 'Zweite Hälfte schneller (negativer Split) – stark eingeteilt.'; }
            elseif (($sm['half_diff_s'] ?? 0) > 12) { $ex -= 8; $improve[] = 'Zweite Hälfte ' . $sm['half_diff_s'] . ' s/km langsamer – etwas ruhiger starten.'; }
            if (!empty($r['cadence'])) {
                if ($r['cadence'] >= 168) $good[] = 'Kadenz ' . $r['cadence'] . ' Schritte/min – effizient.';
                elseif ($r['cadence'] < 160) { $ex -= 8; $improve[] = 'Kadenz ' . $r['cadence'] . ' – kürzere, schnellere Schritte (Ziel ca. 165–180) schonen die Gelenke.'; }
            }
            $intervals = array_values(array_filter((array)($w['plan_vs_actual']['rows'] ?? []), fn($x) => str_starts_with($x['label'], 'Intervall ')));
            if (count($intervals) >= 3) {
                $hit = count(array_filter($intervals, fn($x) => $x['ok']));
                if ($hit === count($intervals)) $good[] = "Alle {$hit} Intervalle im Zieltempo.";
                elseif ($hit < count($intervals) / 2) $next[] = 'Intervalle waren zu schwer – nächstes Mal ' . (!empty($zonePace['interval']) ? 'im Bereich ' . $zonePace['interval'] . ' /km' : 'etwas langsamer') . ' oder eine Wiederholung weniger.';
            }
            $parts['execution'] = (int)max(20, min(100, $ex));
        } elseif ($type === 'strength' && !empty($w['lyfta']['exercises'])) {
            $ex = $w['lyfta']['exercises'];
            $cmp = array_filter($ex, fn($e) => $e['prev_e1rm'] && $e['best_e1rm']);
            if ($cmp) {
                $up = array_filter($cmp, fn($e) => $e['best_e1rm'] >= $e['prev_e1rm'] * 0.99);
                $parts['execution'] = (int)round(55 + 45 * count($up) / count($cmp));
                $better = array_filter($cmp, fn($e) => $e['best_e1rm'] > $e['prev_e1rm'] * 1.01);
                usort($better, fn($a, $b) => ($b['best_e1rm'] - $b['prev_e1rm']) <=> ($a['best_e1rm'] - $a['prev_e1rm']));
                foreach (array_slice($better, 0, 2) as $e) {
                    $good[] = $e['name'] . ': geschätztes Maximum +' . self::de($e['best_e1rm'] - $e['prev_e1rm']) . ' kg.';
                }
                $worse = array_filter($cmp, fn($e) => $e['best_e1rm'] < $e['prev_e1rm'] * 0.95);
                foreach (array_slice($worse, 0, 2) as $e) $improve[] = $e['name'] . ' schwächer als letztes Mal (' . self::de($e['best_e1rm']) . ' statt ' . self::de($e['prev_e1rm']) . ' kg) – Erholung prüfen.';
            } else {
                $parts['execution'] = 75;
            }
            $sets = array_sum(array_map(fn($e) => count($e['sets']), $ex));
            $good[] = count($ex) . " Übungen, $sets Sätze, " . number_format((float)$w['lyfta']['volume'], 0, ',', '.') . ' kg Volumen.';
            $next[] = 'Gewichte steigen automatisch, wenn du alle Wiederholungen schaffst.';
        } elseif ($type === 'yoga' && !empty($w['yoga'])) {
            $y = $w['yoga'];
            $ratio = $y['planned_min'] ? min(1.0, $y['actual_min'] / $y['planned_min']) : 1.0;
            $parts['execution'] = (int)round(40 + 60 * $ratio);
            if ($ratio >= 0.95) $good[] = 'Yoga-Einheit komplett durchgezogen.';
            else $improve[] = 'Yoga nach ' . round($y['actual_min']) . ' von ' . $y['planned_min'] . ' min beendet.';
        }

        // ---- 4) Bereitschaft beachtet
        $ready = $w['readiness'] ?? null;
        if ($ready !== null && $zTotal >= 5) {
            $hard = ($hardPct ?? 0) > 0.2 || $w['load'] > 70;
            if ($ready < 45 && $hard) { $parts['readiness'] = 45; $improve[] = "Hart trainiert bei niedriger Bereitschaft ($ready/100) – das erhöht das Risiko für Überlastung."; }
            elseif ($ready >= 70 && $hard) { $parts['readiness'] = 100; $good[] = "Harte Einheit an einem guten Tag (Bereitschaft $ready)."; }
            else $parts['readiness'] = $ready < 45 ? 90 : 95;
        }

        // ---- 5) Erholungspuls (2 Minuten nach Ende)
        $rec = $w['hr']['recovery_2min'] ?? null;
        if ($rec !== null && $type !== 'yoga' && ($w['hr']['max'] ?? 0) > 120) {
            if ($rec >= 25) { $parts['recovery'] = 100; $good[] = "Puls 2 min nach Ende um $rec Schläge gefallen – sehr gute Erholung."; }
            elseif ($rec >= 15) $parts['recovery'] = 80;
            elseif ($rec > 0) { $parts['recovery'] = 55; $improve[] = "Puls fiel nach dem Training nur um $rec Schläge – evtl. müde oder zu hart."; }
        }

        // ---- Gefühlte Anstrengung (RPE)
        $rpeFlag = null;
        if ($rpe !== null && $intensity && $sameKind) {
            [$lo, $hi] = self::RPE_TARGET[$intensity] ?? [4, 6];
            if ($rpe > $hi + 1) {
                $rpeFlag = 'zu hart empfunden';
                $improve[] = "Gefühlt $rpe/10 bei geplant „{$intensity}“ – der Coach plant die nächsten Tage etwas vorsichtiger.";
                if (isset($parts['intensity'])) $parts['intensity'] = max(20, $parts['intensity'] - 10);
            } elseif ($rpe < $lo - 1 && $intensity === 'hart') {
                $rpeFlag = 'zu leicht empfunden';
                $next[] = "Gefühlt nur $rpe/10 – nächstes Mal darf es härter sein.";
            } else {
                $good[] = "Gefühlte Anstrengung $rpe/10 passt zum Plan.";
            }
        }

        // ---- Gesamt
        $sum = 0.0;
        $wsum = 0.0;
        foreach ($parts as $k => $v) {
            $sum += $v * self::WEIGHTS[$k];
            $wsum += self::WEIGHTS[$k];
        }
        $score = $wsum > 0 ? (int)round($sum / $wsum) : 70;
        if ($wsum < 0.25) $improve[] = 'Wenig Daten (z. B. ohne Uhr oder ohne Plan) – die Bewertung ist grob.';
        $score = max(1, min(100, $score));
        return [
            'score' => $score,
            'label' => $score >= 85 ? 'Top' : ($score >= 70 ? 'Gut' : ($score >= 55 ? 'Okay' : 'Ausbaufähig')),
            'parts' => array_map(fn($k, $v) => ['key' => $k, 'label' => self::LABELS[$k], 'value' => $v], array_keys($parts), array_values($parts)),
            'good' => array_slice($good, 0, 5),
            'improve' => array_slice($improve, 0, 5),
            'next' => array_slice(array_values(array_unique($next)), 0, 3),
            'rpe_flag' => $rpeFlag,
            'intensity_mix' => $zTotal ? ['easy' => (int)round($easyPct * 100), 'hard' => (int)round($hardPct * 100)] : null,
            'load' => (int)round((float)$w['load']),
            'recovery' => self::recoveryTip($w, $hardPct),
        ];
    }

    /** Erholungsempfehlung nach dem Training */
    private static function recoveryTip(array $w, ?float $hardPct): string
    {
        $load = (float)$w['load'];
        $hard = ($hardPct ?? 0) >= 0.2 || $load >= 70 || ($w['type'] === 'strength' && $w['duration_min'] >= 50);
        if ($w['type'] === 'yoga' || $load < 25) return 'Leichte Belastung – heute nichts Besonderes nötig. Genug trinken.';
        if ($hard) return 'Harte Einheit: in den nächsten 2 h Eiweiß + Kohlenhydrate, viel trinken, 10–15 min Mobility am Abend, früh schlafen. Nächste harte Einheit frühestens in 48 h für dieselben Muskeln.';
        return 'Moderate Einheit: etwas essen und trinken, kurz dehnen. Morgen ist wieder normales Training möglich (je nach Schlaf).';
    }

    private static function matches(string $kind, string $type, string $category): bool
    {
        $map = ['Kraft' => ['strength'], 'Calisthenics' => ['strength'], 'Plyometrik' => ['strength', 'hiit'], 'Lauf' => ['run', 'cardio'], 'Intervalle' => ['run', 'cardio', 'hiit'],
            'Boxen' => ['hiit', 'cardio', 'other'], 'Fußball' => ['cardio', 'other', 'hiit'], 'Yoga/Mobilität' => ['yoga', 'mobility'], 'Aktive Erholung' => ['walk', 'cardio', 'yoga', 'mobility', 'run'], 'Ruhetag' => []];
        $ok = $map[$kind] ?? [];
        return in_array($type, $ok, true) || in_array($category, $ok, true);
    }

    private static function paceSec(string $p): int
    {
        [$m, $s] = array_map('intval', explode(':', trim($p)) + [1 => 0]);
        return $m * 60 + $s;
    }

    private static function de(float $n): string
    {
        return str_replace('.', ',', (string)round($n, 1));
    }

    // ------------------------------------------------------------------ Für Statistik & KI

    /** Verlauf der Noten (für den Trainings-Tab) */
    public static function trend(int $days): array
    {
        self::ensureTable();
        $rows = Db::all('SELECT r.day, r.score, r.rpe, w.activity FROM d3_workout_ratings r JOIN d3_workouts w ON w.id = r.workout_id
                         WHERE r.day >= ? AND r.score IS NOT NULL ORDER BY r.day', [now()->modify("-$days days")->format('Y-m-d')]);
        $scores = array_column($rows, 'score');
        return ['list' => array_map(fn($r) => ['day' => $r['day'], 'score' => (int)$r['score'], 'rpe' => $r['rpe'] !== null ? (int)$r['rpe'] : null, 'activity' => $r['activity']], $rows),
            'avg' => $scores ? (int)round(array_sum($scores) / count($scores)) : null];
    }

    /** Letzte Bewertungen kompakt für die Tagesentscheidung */
    public static function recentForPrompt(string $day): array
    {
        self::ensureTable();
        $out = [];
        $rows = Db::all('SELECT r.*, w.activity FROM d3_workout_ratings r JOIN d3_workouts w ON w.id = r.workout_id WHERE r.day < ? AND r.day >= ? ORDER BY r.day DESC LIMIT 6',
            [$day, (new DateTimeImmutable($day))->modify('-10 days')->format('Y-m-d')]);
        foreach ($rows as $r) {
            $a = $r['analysis_json'] ? (array)json_decode((string)$r['analysis_json'], true) : [];
            $out[] = array_filter([
                'date' => $r['day'], 'activity' => $r['activity'], 'score' => $r['score'] !== null ? (int)$r['score'] : null,
                'rpe' => $r['rpe'] !== null ? (int)$r['rpe'] : null, 'flag' => $a['rpe_flag'] ?? null,
                'issues' => array_slice((array)($a['improve'] ?? []), 0, 2) ?: null,
                'next' => array_slice((array)($a['next'] ?? []), 0, 1) ?: null,
            ], fn($v) => $v !== null);
        }
        return $out;
    }
}
