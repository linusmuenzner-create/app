<?php
declare(strict_types=1);

/**
 * Planänderungen – zuverlässig:
 *  1. Jeder Wunsch wird zu einem festen Befehl (op) mit geprüften Feldern (normalize). Ungültiges → klare Fehlermeldung.
 *  2. Erst wird alles im Speicher durchgerechnet (simulate) → Alt/Neu für die Anzeige.
 *  3. Ausführen in EINER Datenbank-Transaktion: entweder alles oder nichts.
 *  4. Protokoll (d3_plan_changes): alt, neu, Grund, Zeit, Status. Rückgängig pro Änderung (Batch).
 *  5. Danach zweite Prüfung: steht es wirklich im Plan, im Kalender und auf der Startseite? Ergebnis wird gespeichert und angezeigt.
 *
 * Befehle:
 *  set_plan       – Einheit komplett neu (kind, focus, intensity, minutes, time, items, yoga_minutes) oder fertiger Plan (plan)
 *  swap_exercise  – eine Übung ersetzen (exercise = alte, new = neue "Name | Detail"), optional remember
 *  move_session   – Einheit auf anderen Tag/Uhrzeit (to_day, time)
 *  delete_session – Einheit streichen
 *  set_intensity  – Intensität (und optional Dauer) ändern
 *  add_session    – zusätzliche Einheit am Tag
 *  set_time       – nur Uhrzeit ändern
 * Einheiten werden pro Tag mit "session" nummeriert: 1 = Haupteinheit, 2/3 = weitere.
 */
final class PlanOps
{
    public const OPS = ['set_plan', 'swap_exercise', 'move_session', 'delete_session', 'set_intensity', 'add_session', 'set_time'];
    public const OP_LABELS = ['set_plan' => 'Plan geändert', 'swap_exercise' => 'Übung getauscht', 'move_session' => 'Einheit verschoben', 'delete_session' => 'Einheit gestrichen',
        'set_intensity' => 'Intensität geändert', 'add_session' => 'Einheit hinzugefügt', 'set_time' => 'Uhrzeit geändert', 'replan' => 'Neu geplant', 'undo' => 'Rückgängig'];
    private const NEEDS_ITEMS = ['Kraft', 'Plyometrik', 'Calisthenics', 'Lauf', 'Intervalle', 'Boxen'];
    /** Für Tests: keine Push-Mitteilungen */
    public static bool $quiet = false;

    // ------------------------------------------------------------------ 1. Prüfen

    public static function normalize(array $a): array
    {
        $op = (string)($a['op'] ?? $a['type'] ?? '');
        if ($op === 'change_plan') $op = 'set_plan';
        if (!in_array($op, self::OPS, true)) throw new InvalidArgumentException("Unbekannter Befehl „{$op}“.");
        $day = self::day($a['day'] ?? '', 'Tag');
        $o = ['op' => $op, 'day' => $day, 'session' => max(1, (int)($a['session'] ?? 1)), 'reason' => mb_substr(trim((string)($a['reason'] ?? '')), 0, 300)];
        switch ($op) {
            case 'set_plan':
            case 'add_session':
                if (isset($a['plan']) && is_array($a['plan'])) {
                    $o['plan'] = Plan::normalize($a['plan']);
                } else {
                    $kind = (string)($a['kind'] ?? $a['plan_kind'] ?? '');
                    if (!in_array($kind, Decision::KINDS, true)) throw new InvalidArgumentException('Trainingsart fehlt oder ist unbekannt' . ($kind !== '' ? " („{$kind}“)" : '') . '.');
                    $items = array_values(array_filter(array_map('trim', array_map('strval', (array)($a['items'] ?? $a['plan_items'] ?? [])))));
                    if (in_array($kind, self::NEEDS_ITEMS, true) && !$items) throw new InvalidArgumentException("Für „{$kind}“ fehlen die Übungen/Blöcke.");
                    $o['plan'] = Coach::planFromFlat(['plan_kind' => $kind, 'plan_focus' => $a['focus'] ?? $a['plan_focus'] ?? '', 'plan_intensity' => $a['intensity'] ?? $a['plan_intensity'] ?? 'mittel',
                        'plan_minutes' => $a['minutes'] ?? $a['plan_minutes'] ?? 0, 'plan_time' => $a['time'] ?? $a['plan_time'] ?? '', 'plan_items' => $items,
                        'yoga_minutes' => $a['yoga_minutes'] ?? 0, 'reason' => $o['reason']]);
                }
                self::checkPlan($o['plan']);
                break;
            case 'swap_exercise':
                $o['exercise'] = trim((string)($a['exercise'] ?? ''));
                $o['new'] = trim((string)($a['new'] ?? $a['new_exercise'] ?? ''));
                if ($o['exercise'] === '' || $o['new'] === '') throw new InvalidArgumentException('Für den Tausch fehlen alte oder neue Übung.');
                $o['remember'] = !array_key_exists('remember', $a) || !empty($a['remember']);
                break;
            case 'move_session':
                $o['to_day'] = self::day($a['to_day'] ?? $a['day_to'] ?? '', 'Zieltag');
                $o['time'] = self::time($a['time'] ?? $a['to_time'] ?? '');
                break;
            case 'set_intensity':
                $o['intensity'] = (string)($a['intensity'] ?? $a['plan_intensity'] ?? '');
                if (!in_array($o['intensity'], Decision::INTENSITIES, true)) throw new InvalidArgumentException('Intensität muss leicht, mittel oder hart sein.');
                $o['minutes'] = max(0, min(180, (int)($a['minutes'] ?? $a['plan_minutes'] ?? 0)));
                break;
            case 'set_time':
                $o['time'] = self::time($a['time'] ?? $a['plan_time'] ?? '');
                if ($o['time'] === '') throw new InvalidArgumentException('Uhrzeit fehlt (Format HH:MM).');
                break;
        }
        return $o;
    }

    private static function day($v, string $what): string
    {
        $v = (string)$v;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) throw new InvalidArgumentException("$what fehlt oder ist ungültig.");
        if ($v < today()) throw new InvalidArgumentException("$what " . self::dayName($v) . ' liegt in der Vergangenheit.');
        if ($v > now()->modify('+28 days')->format('Y-m-d')) throw new InvalidArgumentException("$what liegt mehr als 4 Wochen in der Zukunft.");
        return $v;
    }

    private static function time($v): string
    {
        $v = trim((string)$v);
        if ($v === '') return '';
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) throw new InvalidArgumentException("Uhrzeit „{$v}“ ist ungültig.");
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }

    /** Plausibilität einer Einheit */
    private static function checkPlan(array $p): void
    {
        if ($p['train'] && $p['duration_min'] > 0 && ($p['duration_min'] < 5 || $p['duration_min'] > 180)) throw new InvalidArgumentException("Dauer {$p['duration_min']} min ist unplausibel.");
        foreach ($p['session'] as $s) {
            if (($s['sets'] ?? 0) > 12) throw new InvalidArgumentException("{$s['name']}: {$s['sets']} Sätze sind unplausibel.");
        }
    }

    // ------------------------------------------------------------------ 2. Durchrechnen (ohne zu speichern)

    /** @return array Liste von Einträgen [op, day, slot (int|'new1'), old, new, reason, text] */
    public static function simulate(array $ops): array
    {
        $state = [];   // day => [slotKey => plan|null] in Reihenfolge
        $newN = 0;
        $load = function (string $day) use (&$state) {
            if (!isset($state[$day])) {
                $state[$day] = [];
                foreach (Plan::sessions($day) as $s) $state[$day][(string)$s['slot']] = $s['plan'];
            }
        };
        $slotOf = function (string $day, int $nr, bool $allowNewMain = false) use (&$state, $load): string {
            $load($day);
            $keys = array_keys(array_filter($state[$day], fn($p) => $p !== null));
            if (isset($keys[$nr - 1])) return (string)$keys[$nr - 1];
            if ($nr === 1 && $allowNewMain) return '0';
            throw new InvalidArgumentException('Am ' . self::dayName($day) . " gibt es keine Einheit Nr. $nr" . ($keys ? ' (geplant: ' . count($keys) . ')' : ' (noch kein Plan)') . '.');
        };
        $entries = [];
        $emit = function (string $op, string $day, string $slot, ?array $old, ?array $new, string $reason, string $text) use (&$entries, &$state) {
            $state[$day][$slot] = $new;
            $entries[] = compact('op', 'day', 'slot', 'old', 'new', 'reason', 'text');
        };
        // Pflicht-Einheiten aus dem Vereinsplan: nicht streichen, ersetzen oder hier verschieben (dafür gibt es Training → Verein mit Wochen-Regeln)
        $guard = function (string $day, string $slot, string $op) use (&$state) {
            $p = $state[$day][$slot] ?? null;
            $pu = $p['plan_unit'] ?? null;
            if (!$pu) return;
            if ((int)$slot < 0 && $op !== 'swap_exercise') throw new InvalidArgumentException('„' . $pu['title'] . '“ kommt aus dem Vereinsplan. Ändern geht unter Training → Verein (Verschieben, leichtere Variante, erledigt).');
            if (empty($pu['duty'])) return;
            $msg = ['delete_session' => 'streichen', 'set_plan' => 'ersetzen', 'move_session' => 'verschieben', 'set_intensity' => 'abschwächen', 'set_time' => 'umlegen'][$op] ?? null;
            if ($msg) throw new InvalidArgumentException("„{$pu['title']}“ ist eine Pflicht-Einheit des Vereins – die kann ich hier nicht $msg. Unter Training → Verein kannst du sie innerhalb der Woche verschieben, die leichtere Variante wählen oder (nach Absprache mit dem Trainer) bewusst auslassen.");
        };
        foreach ($ops as $o) {
            $day = $o['day'];
            $load($day);
            if (in_array($o['op'], ['set_plan', 'swap_exercise', 'move_session', 'delete_session', 'set_intensity', 'set_time'], true) && isset($o['session'])) {
                try { $guard($day, $slotOf($day, $o['session'], $o['op'] === 'set_plan'), $o['op']); }
                catch (InvalidArgumentException $e) { if (str_contains($e->getMessage(), 'Vereinsplan') || str_contains($e->getMessage(), 'Pflicht')) throw $e; }
            }
            switch ($o['op']) {
                case 'set_plan':
                    $slot = $slotOf($day, $o['session'], true);
                    $old = $state[$day][$slot] ?? null;
                    $new = $o['plan'];
                    if ($new['reasoning'] === '') $new['reasoning'] = $o['reason'];
                    $new['session'] = Exercises::applySwaps($new['session']);
                    $emit('set_plan', $day, $slot, $old, $new, $o['reason'], self::line($old) . ' → ' . self::line($new));
                    break;
                case 'add_session':
                    $count = count(array_filter($state[$day], fn($p) => $p !== null && $p['train']));
                    if ($count >= Plan::MAX_PER_DAY) throw new InvalidArgumentException('Am ' . self::dayName($day) . ' sind schon ' . $count . ' Einheiten geplant – mehr ist nicht sinnvoll.');
                    $new = $o['plan'];
                    if ($new['reasoning'] === '') $new['reasoning'] = $o['reason'];
                    $mainEmpty = !isset($state[$day]['0']) || $state[$day]['0'] === null;
                    $slot = $mainEmpty ? '0' : 'new' . (++$newN);
                    $emit('add_session', $day, $slot, $mainEmpty ? ($state[$day]['0'] ?? null) : null, $new, $o['reason'], '+ ' . self::line($new));
                    break;
                case 'swap_exercise':
                    $slot = $slotOf($day, $o['session']);
                    $old = $state[$day][$slot];
                    $new = $old;
                    $idx = self::findExercise($new['session'], $o['exercise']);
                    if ($idx === null) {
                        $names = array_column(array_filter($old['session'], fn($s) => ($s['block'] ?? '') !== 'info'), 'name');
                        throw new InvalidArgumentException("„{$o['exercise']}“ steht nicht im Plan vom " . self::dayName($day) . ($names ? ' (dort: ' . implode(', ', $names) . ')' : '') . '.');
                    }
                    $oldName = $new['session'][$idx]['name'];
                    $new['session'][$idx] = self::swapItem($new['session'][$idx], $o['new'], $new['kind']);
                    $emit('swap_exercise', $day, $slot, $old, $new, $o['reason'] ?: 'Übung getauscht', $oldName . ' → ' . $new['session'][$idx]['name']);
                    if ($o['remember']) $entries[count($entries) - 1]['remember'] = [$oldName, $new['session'][$idx]['name']];
                    break;
                case 'move_session':
                    $slot = $slotOf($day, $o['session']);
                    $old = $state[$day][$slot];
                    if (!$old['train']) throw new InvalidArgumentException('Am ' . self::dayName($day) . ' ist kein Training geplant, das verschoben werden könnte.');
                    $moved = $old;
                    if ($o['time'] !== '') $moved['time_hint'] = $o['time'];
                    elseif ($o['to_day'] !== $day) $moved['time_hint'] = '';
                    if ($o['to_day'] === $day) {
                        $emit('move_session', $day, $slot, $old, $moved, $o['reason'], self::line($old) . ': ' . ($o['time'] ?: 'neue Zeit'));
                        break;
                    }
                    $rest = self::restPlan('Einheit auf ' . self::dayName($o['to_day']) . ' verschoben' . ($o['reason'] !== '' ? ': ' . $o['reason'] : ''));
                    $emit('move_session', $day, $slot, $old, $slot === '0' ? $rest : null, $o['reason'], self::line($old) . ' → ' . self::dayName($o['to_day']));
                    $load($o['to_day']);
                    $tMain = $state[$o['to_day']]['0'] ?? null;
                    $count = count(array_filter($state[$o['to_day']], fn($p) => $p !== null && $p['train']));
                    if ($count >= Plan::MAX_PER_DAY) throw new InvalidArgumentException('Am ' . self::dayName($o['to_day']) . ' sind schon ' . $count . ' Einheiten geplant.');
                    $tSlot = ($tMain === null || !$tMain['train']) ? '0' : 'new' . (++$newN);
                    $emit('move_session', $o['to_day'], $tSlot, $tSlot === '0' ? $tMain : null, $moved, $o['reason'], self::dayName($day) . ' → ' . self::line($moved));
                    break;
                case 'delete_session':
                    $slot = $slotOf($day, $o['session']);
                    $old = $state[$day][$slot];
                    $new = $slot === '0' ? self::restPlan('Einheit gestrichen' . ($o['reason'] !== '' ? ': ' . $o['reason'] : '')) : null;
                    $emit('delete_session', $day, $slot, $old, $new, $o['reason'], self::line($old) . ' gestrichen');
                    break;
                case 'set_intensity':
                    $slot = $slotOf($day, $o['session']);
                    $old = $state[$day][$slot];
                    if (!$old['train']) throw new InvalidArgumentException('Am ' . self::dayName($day) . ' ist kein Training geplant.');
                    $new = self::withIntensity($old, $o['intensity'], $o['minutes']);
                    $emit('set_intensity', $day, $slot, $old, $new, $o['reason'], $old['intensity'] . ' → ' . $new['intensity'] . ($o['minutes'] ? ", {$new['duration_min']} min" : ''));
                    break;
                case 'set_time':
                    $slot = $slotOf($day, $o['session']);
                    $old = $state[$day][$slot];
                    $new = $old;
                    $new['time_hint'] = $o['time'];
                    $emit('set_time', $day, $slot, $old, $new, $o['reason'], self::line($old) . ' um ' . $o['time']);
                    break;
            }
        }
        return $entries;
    }

    private static function findExercise(array $session, string $name): ?int
    {
        $n = mb_strtolower(trim($name));
        foreach ($session as $i => $s) if (mb_strtolower($s['name'] ?? '') === $n) return $i;
        foreach ($session as $i => $s) {
            $sn = mb_strtolower($s['name'] ?? '');
            if (($s['block'] ?? '') !== 'info' && $sn !== '' && (str_contains($sn, $n) || str_contains($n, $sn))) return $i;
        }
        $best = null;
        foreach ($session as $i => $s) {
            if (($s['block'] ?? '') === 'info') continue;
            similar_text($n, mb_strtolower($s['name'] ?? ''), $pct);
            if ($pct >= 70 && ($best === null || $pct > $best[1])) $best = [$i, $pct];
        }
        return $best[0] ?? null;
    }

    /** Neue Übung übernimmt Sätze/Wiederholungen der alten, falls keine Details angegeben sind */
    private static function swapItem(array $old, string $new, string $kind): array
    {
        $flat = Coach::planFromFlat(['plan_kind' => $kind, 'plan_items' => [$new]]);
        $it = $flat['session'][0] ?? ['name' => trim(explode('|', $new)[0])];
        $hasDetail = str_contains($new, '|');
        $item = $old;
        $item['name'] = $it['name'];
        unset($item['lyfta_id'], $item['lyfta_name'], $item['weight'], $item['swapped_from']);
        if ($hasDetail) {
            foreach (['detail', 'sets', 'reps_min', 'reps_max', 'minutes', 'pace'] as $k) if (isset($it[$k])) $item[$k] = $it[$k];
        }
        $id = Exercises::lyftaId($item['name']);
        if ($id) $item['lyfta_id'] = $id; elseif (($item['block'] ?? '') === 'uebung') $item['lyfta_name'] = $item['name'];
        $item['swapped_from'] = $old['name'];
        return $item;
    }

    private static function withIntensity(array $p, string $to, int $minutes): array
    {
        $rank = ['leicht' => 0, 'mittel' => 1, 'hart' => 2];
        $diff = $rank[$to] - ($rank[$p['intensity']] ?? 1);
        $oldDur = max(1, (int)$p['duration_min']);
        $p['intensity'] = $to;
        if ($minutes > 0) $p['duration_min'] = $minutes;
        $ratio = $minutes > 0 ? $minutes / $oldDur : 1;
        foreach ($p['session'] as &$s) {
            if (($s['block'] ?? '') === 'uebung' && !empty($s['sets'])) {
                $s['sets'] = max(2, min(6, (int)$s['sets'] + $diff));
                $s['detail'] = preg_replace('/^\d+\s*×/u', $s['sets'] . ' ×', (string)($s['detail'] ?? ''));
            }
            if (in_array($s['block'] ?? '', ['lauf', 'aufwaermen', 'cooldown'], true) && !empty($s['minutes']) && $ratio !== 1) {
                $s['minutes'] = round($s['minutes'] * $ratio);
                $s['detail'] = preg_replace('/\d+(?:[.,]\d+)?\s*min/u', $s['minutes'] . ' min', (string)($s['detail'] ?? ''), 1);
            }
        }
        unset($s);
        return $p;
    }

    private static function restPlan(string $why): array
    {
        return Plan::normalize(['train' => false, 'kind' => 'Ruhetag', 'focus' => 'Kein Training geplant', 'intensity' => 'leicht', 'reasoning' => $why]);
    }

    // ------------------------------------------------------------------ 3. Ausführen / Vorschlagen

    /**
     * $initiator 'user' → sofort übernehmen; 'coach' → als Vorschlag speichern (du bestätigst).
     * Gibt die Änderung (Batch) mit Alt/Neu und – nach dem Übernehmen – dem Prüfergebnis zurück.
     */
    public static function run(array $rawOps, string $initiator = 'user', string $reason = ''): array
    {
        if (!$rawOps) throw new InvalidArgumentException('Keine Änderung angegeben.');
        $ops = array_map([self::class, 'normalize'], array_slice($rawOps, 0, 8));
        $entries = self::simulate($ops);
        if (!$entries) throw new InvalidArgumentException('Es gibt nichts zu ändern.');
        if ($initiator !== 'regelwerk') self::checkRules($entries);
        $batch = substr(bin2hex(random_bytes(8)), 0, 12);
        Db::begin();
        try {
            if ($initiator === 'coach') {
                // ältere offene Vorschläge für dieselben Tage verfallen
                $days = array_values(array_unique(array_column($entries, 'day')));
                Db::run("UPDATE d3_plan_changes SET status = 'rejected', decided_at = NOW() WHERE status = 'proposed' AND day IN (" . implode(',', array_fill(0, count($days), '?')) . ')', $days);
            }
            foreach ($entries as $e) {
                self::insertLog($batch, $e, $initiator, $initiator === 'coach' ? 'proposed' : 'applied', $reason);
            }
            if ($initiator !== 'coach') self::applyEntries($batch);
            Db::commit();
        } catch (Throwable $ex) {
            Db::rollBack();
            app_log('Planänderung abgebrochen, nichts gespeichert: ' . $ex->getMessage());
            throw $ex instanceof InvalidArgumentException ? $ex : new InvalidArgumentException('Änderung fehlgeschlagen, nichts gespeichert: ' . $ex->getMessage());
        }
        if ($initiator === 'coach') {
            if (!self::$quiet) Notify::add('plan_change', 'Coach schlägt eine Planänderung vor', mb_substr($entries[0]['text'] . ($reason !== '' ? ' – ' . $reason : ''), 0, 200), '#/coach');
            return self::batch($batch);
        }
        self::afterApply($batch);
        return self::batch($batch);
    }

    /**
     * Update 10: Regelwerk prüft jede Änderung mit fester Uhrzeit, bevor sie gespeichert wird (auch Vorschläge des Coachs).
     * Überschneidet die neue Zeit einen Termin, eine Schicht, die Schlafenszeit oder einen wichtigeren Block → abgelehnt mit Grund.
     * Niedrigere, automatisch geplante Blöcke (z. B. Lernen, wenn Kraft Vorrang hat) dürfen verdrängt werden – sie weichen danach aus.
     */
    private static function checkRules(array $entries): void
    {
        if (!class_exists('Scheduler') || !Scheduler::available()) return;
        foreach ($entries as $e) {
            $p = $e['new'] ?? null;
            if (!$p || empty($p['train']) || in_array($p['kind'], ['Ruhetag', 'Fußball'], true) || !empty($p['plan_unit']['id'])) continue;
            if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)($p['time_hint'] ?? '')), $m)) continue;  // ohne feste Uhrzeit sucht der Planer selbst eine Lücke
            $hm = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
            $group = $p['kind'] === 'Yoga/Mobilität' ? 'yoga' : (in_array($p['kind'], ['Kraft', 'Calisthenics'], true) ? 'kraft' : 'zusatz');
            $exclude = is_numeric($e['slot']) ? [Plan::uid($e['day'], (int)$e['slot'])] : [];
            $bad = Scheduler::wouldBlock($e['day'], $hm, max(15, (int)($p['duration_min'] ?? 45)), $group, $exclude);
            if ($bad) throw new InvalidArgumentException('Regelwerk: ' . self::line($p) . ' am ' . self::dayName($e['day']) . ' um ' . $hm . ' geht nicht – überschneidet ' . implode(', ', array_slice($bad, 0, 3)) . '. Bitte eine andere Uhrzeit wählen oder die Uhrzeit offen lassen (dann sucht der Planer eine freie Lücke).');
        }
    }

    private static function insertLog(string $batch, array $e, string $initiator, string $status, string $reason): void
    {
        Db::run('INSERT INTO d3_plan_changes (batch, op, day, slot, initiator, status, reason, old_json, new_json, decided_at) VALUES (?,?,?,?,?,?,?,?,?,?)', [
            $batch, $e['op'], $e['day'], is_numeric($e['slot']) ? (int)$e['slot'] : -1, $initiator, $status,
            mb_substr(trim(($e['text'] ?? '') . ($e['reason'] !== '' ? ' | ' . $e['reason'] : ($reason !== '' ? ' | ' . $reason : ''))), 0, 500),
            $e['old'] !== null ? json_encode($e['old'], JSON_UNESCAPED_UNICODE) : null,
            json_encode(['plan' => $e['new'], 'remember' => $e['remember'] ?? null], JSON_UNESCAPED_UNICODE),
            $status === 'applied' ? now()->format('Y-m-d H:i:s') : null,
        ]);
    }

    /** Alle Einträge eines Batches wirklich in den Plan schreiben (innerhalb der Transaktion) */
    private static function applyEntries(string $batch): void
    {
        foreach (Db::all('SELECT * FROM d3_plan_changes WHERE batch = ? ORDER BY id', [$batch]) as $row) {
            $payload = (array)json_decode((string)$row['new_json'], true);
            $new = $payload['plan'] ?? null;
            $old = $row['old_json'] ? (array)json_decode((string)$row['old_json'], true) : null;
            $slot = (int)$row['slot'];
            if ($slot !== -1 && $row['status'] === 'proposed') {
                // Vorschlag: hat sich der Plan seitdem geändert?
                if (Plan::fingerprint(Plan::get($row['day'], $slot)) !== Plan::fingerprint($old)) {
                    throw new InvalidArgumentException('Der Plan vom ' . self::dayName($row['day']) . ' hat sich seit dem Vorschlag geändert – bitte den Coach neu fragen.');
                }
            }
            $real = Plan::put($row['day'], $slot, $new, 'coach');
            if (!empty($payload['remember'])) Exercises::rememberSwap($payload['remember'][0], $payload['remember'][1]);
            Db::run("UPDATE d3_plan_changes SET slot = ?, status = 'applied', decided_at = NOW() WHERE id = ?", [$real, $row['id']]);
        }
    }

    /** Nach dem Speichern: Kalender aktualisieren, zweite Prüfung, Lyfta-Hinweis */
    private static function afterApply(string $batch): void
    {
        $days = array_column(Db::all('SELECT DISTINCT day FROM d3_plan_changes WHERE batch = ?', [$batch]), 'day');
        foreach ($days as $d) Plan::syncCalendar($d);
        CoachContext::invalidate();
        $v = self::verify($batch);
        Db::run('UPDATE d3_plan_changes SET verify_json = ? WHERE batch = ?', [json_encode($v, JSON_UNESCAPED_UNICODE), $batch]);
        if (!$v['ok']) app_log("Planänderung $batch: Prüfung meldet Probleme: " . implode(' | ', array_column(array_filter($v['checks'], fn($c) => !$c['ok']), 'text')));
    }

    public static function decide(int $changeId, bool $accept): array
    {
        $row = Db::one('SELECT * FROM d3_plan_changes WHERE id = ?', [$changeId]);
        if (!$row || $row['status'] !== 'proposed') throw new InvalidArgumentException('Dieser Vorschlag ist nicht mehr offen.');
        $batch = (string)($row['batch'] ?? '');
        if ($batch === '') { // alter Vorschlag (vor Update 5)
            $batch = 'm' . substr(bin2hex(random_bytes(6)), 0, 11);
            Db::run('UPDATE d3_plan_changes SET batch = ?, op = ? WHERE id = ?', [$batch, 'set_plan', $changeId]);
            $row['new_json'] = json_encode(['plan' => json_decode((string)$row['new_json'], true)], JSON_UNESCAPED_UNICODE);
            Db::run('UPDATE d3_plan_changes SET new_json = ? WHERE id = ?', [$row['new_json'], $changeId]);
        }
        if (!$accept) {
            Db::run("UPDATE d3_plan_changes SET status = 'rejected', decided_at = NOW() WHERE batch = ? AND status = 'proposed'", [$batch]);
            return self::batch($batch);
        }
        $rows = Db::all("SELECT * FROM d3_plan_changes WHERE batch = ? AND status = 'proposed' ORDER BY id", [$batch]);
        self::checkRules(array_map(fn($r) => ['day' => $r['day'], 'slot' => (int)$r['slot'] === -1 ? 'new' : (int)$r['slot'],
            'new' => ((array)json_decode((string)$r['new_json'], true))['plan'] ?? null], $rows));
        Db::begin();
        try {
            self::applyEntries($batch);
            Db::commit();
        } catch (Throwable $ex) {
            Db::rollBack();
            throw $ex instanceof InvalidArgumentException ? $ex : new InvalidArgumentException('Übernehmen fehlgeschlagen, nichts gespeichert: ' . $ex->getMessage());
        }
        self::afterApply($batch);
        return self::batch($batch);
    }

    // ------------------------------------------------------------------ 4. Rückgängig

    public static function undo(string $batch): array
    {
        $rows = Db::all("SELECT * FROM d3_plan_changes WHERE batch = ? AND status = 'applied' ORDER BY id DESC", [$batch]);
        if (!$rows) throw new InvalidArgumentException('Diese Änderung ist nicht (mehr) aktiv.');
        Db::begin();
        try {
            foreach ($rows as $row) {
                $new = ((array)json_decode((string)$row['new_json'], true))['plan'] ?? null;
                $old = $row['old_json'] ? (array)json_decode((string)$row['old_json'], true) : null;
                $slot = (int)$row['slot'];
                if (Plan::fingerprint(Plan::get($row['day'], $slot)) !== Plan::fingerprint($new)) {
                    throw new InvalidArgumentException('Der Plan vom ' . self::dayName($row['day']) . ' wurde danach nochmal geändert – bitte zuerst die neuere Änderung rückgängig machen.');
                }
                if ($slot > 0 && $old === null) {
                    Plan::put($row['day'], $slot, null);
                } else {
                    Plan::put($row['day'], $slot, $old, 'coach');
                }
                Db::run("UPDATE d3_plan_changes SET status = 'undone', undone_at = NOW() WHERE id = ?", [$row['id']]);
            }
            Db::commit();
        } catch (Throwable $ex) {
            Db::rollBack();
            throw $ex instanceof InvalidArgumentException ? $ex : new InvalidArgumentException('Rückgängig fehlgeschlagen, nichts geändert: ' . $ex->getMessage());
        }
        foreach (array_unique(array_column($rows, 'day')) as $d) Plan::syncCalendar($d);
        CoachContext::invalidate();
        $v = self::verify($batch);
        if (!$v['ok']) app_log("Rückgängig $batch: Prüfung meldet Probleme");
        return self::batch($batch);
    }

    // ------------------------------------------------------------------ 5. Zweite Prüfung

    /** Steht die Änderung wirklich im Plan, im Kalender und (heute) auf der Startseite? */
    public static function verify(string $batch): array
    {
        DayPlanner::clearCache();
        $checks = [];
        $last = [];
        foreach (Db::all("SELECT * FROM d3_plan_changes WHERE batch = ? AND status = 'applied' ORDER BY id", [$batch]) as $row) {
            $last[$row['day'] . '|' . $row['slot']] = $row; // mehrere Änderungen an derselben Einheit → Endzustand prüfen
        }
        foreach ($last as $row) {
            $new = ((array)json_decode((string)$row['new_json'], true))['plan'] ?? null;
            $slot = (int)$row['slot'];
            $day = (string)$row['day'];
            $label = self::dayName($day);
            $cur = Plan::get($day, $slot);
            $okPlan = Plan::fingerprint($cur) === Plan::fingerprint($new);
            $checks[] = ['ok' => $okPlan, 'area' => 'plan', 'text' => $okPlan ? "Plan $label gespeichert" : "Plan $label weicht ab – Änderung ist nicht vollständig angekommen"];
            if ($new !== null && $new['train'] && !in_array($new['kind'], ['Ruhetag', 'Fußball'], true)) {
                $ev = Db::one("SELECT start_at FROM d3_calendar_events WHERE origin = 'plan' AND uid = ?", [Plan::uid($day, $slot)]);
                $want = preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)$new['time_hint']), $m) ? sprintf('%02d:%02d', (int)$m[1], (int)$m[2]) : null;
                $okCal = $ev !== null && ($want === null || substr($ev['start_at'], 11, 5) === $want);
                $checks[] = ['ok' => $okCal, 'area' => 'kalender', 'text' => $okCal ? "Kalender $label " . substr((string)$ev['start_at'], 11, 5) . ' Uhr'
                    : ($ev === null ? "Kein Kalendereintrag $label – kein freies Zeitfenster gefunden, bitte Uhrzeit festlegen" : "Kalender $label zeigt eine andere Uhrzeit")];
            } elseif ($new === null || !$new['train']) {
                $left = Db::value("SELECT id FROM d3_calendar_events WHERE origin = 'plan' AND uid = ?", [Plan::uid($day, $slot)]);
                $checks[] = ['ok' => !$left, 'area' => 'kalender', 'text' => !$left ? "Kalender $label frei" : "Alter Kalendereintrag $label ist noch da"];
            }
            if ($day === today()) {
                $fps = array_map(fn($s) => Plan::fingerprint($s), Plan::forDay($day));
                $okHome = $new === null ? !in_array(Plan::fingerprint(null), $fps, true) : in_array(Plan::fingerprint($new), $fps, true);
                $checks[] = ['ok' => $okHome, 'area' => 'startseite', 'text' => $okHome ? 'Startseite zeigt den neuen Plan' : 'Startseite zeigt noch den alten Plan'];
            }
        }
        $ok = !in_array(false, array_column($checks, 'ok'), true);
        return ['ok' => $ok, 'checks' => $checks];
    }

    // ------------------------------------------------------------------ Anzeige & Kontext

    public static function batch(string $batch): array
    {
        $rows = Db::all('SELECT * FROM d3_plan_changes WHERE batch = ? ORDER BY id', [$batch]);
        if (!$rows) return [];
        $first = $rows[0];
        $verify = null;
        foreach ($rows as $r) if ($r['verify_json']) $verify = json_decode((string)$r['verify_json'], true);
        $status = $first['status'];
        foreach ($rows as $r) if ($r['status'] !== $status) $status = 'gemischt';
        return [
            'batch' => $batch, 'id' => (int)$first['id'], 'initiator' => $first['initiator'], 'status' => $status, 'created_at' => $first['created_at'],
            'day' => $first['day'], 'verify' => $verify, 'can_undo' => $status === 'applied' && self::stillCurrent($rows),
            'items' => array_map(fn($r) => [
                'id' => (int)$r['id'], 'op' => $r['op'], 'op_label' => self::OP_LABELS[$r['op']] ?? $r['op'], 'day' => $r['day'], 'text' => explode(' | ', (string)$r['reason'])[0],
                'reason' => explode(' | ', (string)$r['reason'], 2)[1] ?? '',
                'old' => $r['old_json'] ? json_decode((string)$r['old_json'], true) : null, 'new' => self::newPlan($r),
            ], $rows),
        ];
    }

    /** Rückgängig nur anbieten, solange danach nichts mehr an denselben Einheiten geändert wurde */
    private static function stillCurrent(array $rows): bool
    {
        $last = [];
        foreach ($rows as $r) if ($r['status'] === 'applied') $last[$r['day'] . '|' . $r['slot']] = $r;
        foreach ($last as $r) {
            if ($r['day'] < today()) return false;
            if (Plan::fingerprint(Plan::get($r['day'], (int)$r['slot'])) !== Plan::fingerprint(self::newPlan($r))) return false;
        }
        return true;
    }

    private static function newPlan(array $r): ?array
    {
        $d = (array)json_decode((string)$r['new_json'], true);
        return array_key_exists('plan', $d) ? $d['plan'] : $d; // alte Einträge: direkt der Plan
    }

    public static function pending(): array
    {
        $out = [];
        foreach (Db::all("SELECT DISTINCT batch FROM d3_plan_changes WHERE status = 'proposed' AND day >= ? AND batch IS NOT NULL ORDER BY batch", [today()]) as $r) {
            $out[] = self::batch($r['batch']);
        }
        return $out;
    }

    /** Letzte Änderungen (für den Coach als Kontext und für die Übersicht) */
    public static function recent(int $limit = 10): array
    {
        $out = [];
        foreach (Db::all('SELECT batch, MAX(id) AS mid FROM d3_plan_changes WHERE batch IS NOT NULL GROUP BY batch ORDER BY mid DESC LIMIT ' . max(1, min(50, $limit))) as $r) {
            $out[] = self::batch($r['batch']);
        }
        return $out;
    }

    public static function forPrompt(): array
    {
        return array_map(fn($b) => [
            'when' => substr($b['created_at'], 0, 16), 'by' => $b['initiator'], 'status' => $b['status'],
            'changes' => array_map(fn($i) => $i['op_label'] . ' ' . self::dayName($i['day']) . ': ' . $i['text'], $b['items']),
        ], self::recent(8));
    }

    /** „Neu planen“ / Tagesplan der KI überschreibt – ebenfalls protokollieren (rückgängig machbar) */
    public static function logReplace(string $day, ?array $old, array $new, string $initiator, string $reason): void
    {
        if (!Plan::available() || Plan::fingerprint($old) === Plan::fingerprint($new)) return;
        $batch = substr(bin2hex(random_bytes(8)), 0, 12);
        self::insertLog($batch, ['op' => 'replan', 'day' => $day, 'slot' => 0, 'old' => $old, 'new' => $new, 'reason' => $reason, 'text' => self::line($old) . ' → ' . self::line($new)], $initiator, 'applied', '');
        Db::run("UPDATE d3_plan_changes SET op = 'replan' WHERE batch = ?", [$batch]);
    }

    public static function line(?array $p): string
    {
        if (!$p) return 'kein Plan';
        if (!$p['train']) return $p['kind'] === 'Ruhetag' ? 'Ruhetag' : $p['kind'];
        return trim($p['kind'] . ($p['focus'] !== '' ? ' (' . $p['focus'] . ')' : '') . ' · ' . $p['intensity'] . ($p['duration_min'] ? ' · ' . $p['duration_min'] . ' min' : ''));
    }

    public static function dayName(string $day): string
    {
        $d = new DateTimeImmutable($day);
        $rel = $day === today() ? ' (heute)' : ($day === now()->modify('+1 day')->format('Y-m-d') ? ' (morgen)' : '');
        return Calendar::WEEKDAYS[(int)$d->format('N')] . ' ' . $d->format('j.n.') . $rel;
    }
}
