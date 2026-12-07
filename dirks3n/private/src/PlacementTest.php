<?php
declare(strict_types=1);

/**
 * Einstufungstest 90 min (Update 7).
 *  - 48 Aufgaben in 5 Gruppen mit eigener Zeit (wie im echten Test, nicht pausierbar).
 *  - Jede Antwort wird sofort gespeichert (Antwort, Sicherheit, Markierung, Zeit je Aufgabe).
 *  - Die Uhr läuft auf dem Server: nach Absturz oder Neuladen geht es mit der richtigen Restzeit weiter.
 *  - Auswertung ohne KI: Rohpunkte, Wissens-Punktzahl (Ratekorrektur), ehrliche Bandbreite, Zeiten, Fächer, Fehlertypen.
 * Aufgaben stammen aus private/data/einstufung90.php (selbst erstellt, Label NACHBAU) und werden in d3_pt_tasks gespiegelt.
 * Hinweis: Aufgabentexte dürfen HTML enthalten, weil sie nur aus dieser Datei kommen. Importierte Texte müssen escaped werden.
 */
final class PlacementTest
{
    /** Gruppe => [Name, Kurz, Aufgaben, Minuten, Aufgaben im echten TMSnat] */
    public const GROUPS = [
        'nw' => ['Naturwissenschaftliche Kenntnisse', 'NW', 20, 30, 40],
        'mng' => ['Medizinisch-naturwissenschaftliches Grundverständnis', 'MNG', 6, 15, 20],
        'qfp' => ['Quantitative und formale Probleme', 'QFP', 6, 15, 20],
        'dt' => ['Diagramme und Tabellen', 'DT', 6, 15, 20],
        'aps' => ['Arithmetisches Problemlösen', 'APS', 10, 15, 16],
    ];
    public const SUBJECTS = ['mathe' => 'Mathematik', 'physik' => 'Physik', 'chemie' => 'Chemie', 'bio' => 'Biologie'];
    public const CONFIDENCE = ['sicher' => 'sicher', 'eher' => 'eher sicher', 'geraten' => 'geraten'];
    public const ERROR_TYPES = ['wissen' => 'Wissenslücke', 'rechnen' => 'Rechenfehler', 'verstaendnis' => 'Aufgabe falsch verstanden',
        'zeit' => 'Zeit', 'fluechtigkeit' => 'Flüchtigkeit', 'taktik' => 'Falsche Strategie'];
    public const GUESS_RATE = 0.2;   // 5 Antwortmöglichkeiten
    private const GRACE_SEC = 8;     // Netz-Verzögerung beim Speichern am Gruppenende

    public static function available(): bool
    {
        return Aggregator::hasTable('d3_pt_tasks') && Aggregator::hasTable('d3_pt_runs');
    }

    private static function need(): void
    {
        if (!self::available()) throw new InvalidArgumentException('Der Einstufungstest ist noch nicht eingerichtet (Datenbank-Update läuft beim nächsten Laden der App).');
    }

    // ------------------------------------------------------------------ Aufgabenbank

    /** Aufgaben aus der Datei in die Datenbank übernehmen (nur wenn sich die Datei geändert hat) */
    public static function sync(bool $force = false): int
    {
        self::need();
        $file = D3_PRIVATE . '/data/einstufung90.php';
        $hash = md5_file($file) ?: '';
        if (!$force && Settings::get('pt_bank_hash', '') === $hash && (int)Db::value('SELECT COUNT(*) FROM d3_pt_tasks') > 0) return 0;
        $tasks = require $file;
        $n = 0;
        foreach ($tasks as $t) {
            $t = self::shuffle($t);
            Db::run('INSERT INTO d3_pt_tasks (code, grp, subject, topic, difficulty, label, source, stem, options_json, correct, solution, wrong_json, reserve, active)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1)
                     ON DUPLICATE KEY UPDATE grp = VALUES(grp), subject = VALUES(subject), topic = VALUES(topic), difficulty = VALUES(difficulty), label = VALUES(label),
                       source = VALUES(source), stem = VALUES(stem), options_json = VALUES(options_json), correct = VALUES(correct), solution = VALUES(solution),
                       wrong_json = VALUES(wrong_json), reserve = VALUES(reserve), active = 1', [
                $t['code'], $t['grp'], $t['subject'] ?? '', $t['topic'], (int)$t['difficulty'], $t['label'] ?? 'nachbau',
                $t['source'] ?? 'Eigene Aufgabe im TMSnat-Stil (dirks3n)', $t['stem'], json_encode(array_values($t['options']), JSON_UNESCAPED_UNICODE),
                $t['correct'], $t['solution'], json_encode($t['wrong'] ?? [], JSON_UNESCAPED_UNICODE), (int)($t['reserve'] ?? 0)]);
            $n++;
        }
        Settings::set('pt_bank_hash', $hash);
        return $n;
    }

    /**
     * Antwortreihenfolge fest, aber gut gemischt (gleich bei jedem Abruf), damit die richtige Antwort nicht gehäuft an einer Stelle steht.
     * Aussagen-Kombinationen („nur I und II“) und Zahlenreihen bleiben in ihrer natürlichen Reihenfolge.
     */
    private static function shuffle(array $t): array
    {
        $opts = array_values($t['options']);
        if (preg_match('/^(nur |I, )/', $opts[0]) || self::numericOrdered($opts)) return $t;
        $L = ['A', 'B', 'C', 'D', 'E'];
        $idx = [0, 1, 2, 3, 4];
        usort($idx, fn($a, $b) => strcmp(md5($t['code'] . '#' . $a), md5($t['code'] . '#' . $b)));
        $new = [];
        $wrong = [];
        foreach ($idx as $newPos => $oldPos) {
            $new[] = $opts[$oldPos];
            if ($L[$oldPos] === $t['correct']) $t['correct'] = $L[$newPos] . '*';
            if (isset($t['wrong'][$L[$oldPos]])) $wrong[$L[$newPos]] = $t['wrong'][$L[$oldPos]];
        }
        $t['correct'] = rtrim($t['correct'], '*');
        $t['options'] = $new;
        $t['wrong'] = $wrong;
        return $t;
    }

    private static function numericOrdered(array $opts): bool
    {
        $nums = [];
        foreach ($opts as $o) {
            if (!preg_match('/^(etwa |ca\. )?([0-9][0-9 ]*(,[0-9]+)?)/u', strip_tags($o), $m)) return false;
            $nums[] = (float)str_replace([' ', ','], ['', '.'], $m[2]);
        }
        $sorted = $nums; sort($sorted);
        $rsorted = $nums; rsort($rsorted);
        return $nums === $sorted || $nums === $rsorted;
    }

    private static function task(int $id): array
    {
        $t = Db::one('SELECT * FROM d3_pt_tasks WHERE id = ?', [$id]);
        if (!$t) throw new InvalidArgumentException('Aufgabe nicht gefunden');
        return $t;
    }

    /** Aufgabe für den Test (ohne Lösung!) */
    private static function present(array $t, bool $withSolution = false): array
    {
        $o = ['id' => (int)$t['id'], 'code' => $t['code'], 'grp' => $t['grp'], 'stem' => $t['stem'], 'options' => json_decode((string)$t['options_json'], true) ?: [],
            'label' => $t['label']];
        if ($withSolution) {
            $o += ['correct' => $t['correct'], 'solution' => $t['solution'], 'wrong' => json_decode((string)$t['wrong_json'], true) ?: [],
                'topic' => $t['topic'], 'subject' => $t['subject'], 'subject_name' => self::SUBJECTS[$t['subject']] ?? '', 'difficulty' => (int)$t['difficulty']];
        }
        return $o;
    }

    // ------------------------------------------------------------------ Testlauf

    public static function current(): ?array
    {
        if (!self::available()) return null;
        $r = Db::one("SELECT * FROM d3_pt_runs WHERE status IN ('bereit','laeuft') ORDER BY id DESC LIMIT 1");
        return $r ?: null;
    }

    public static function lastDone(): ?array
    {
        if (!self::available()) return null;
        return Db::one("SELECT id, finished_at, result_json FROM d3_pt_runs WHERE status = 'fertig' ORDER BY finished_at DESC LIMIT 1") ?: null;
    }

    /** Neuen Test anlegen (oder den offenen zurückgeben) */
    public static function create(): array
    {
        self::need();
        self::sync();
        if ($c = self::current()) return self::state((int)$c['id']);
        $groups = [];
        foreach (self::GROUPS as $g => [$name, $short, $n, $min]) {
            $ids = array_map('intval', array_column(Db::all('SELECT id FROM d3_pt_tasks WHERE grp = ? AND reserve = 0 AND active = 1 ORDER BY code', [$g]), 'id'));
            if (count($ids) < $n) throw new InvalidArgumentException("Zu wenige Aufgaben für $short (" . count($ids) . " von $n).");
            $ids = self::orderGroup($g, array_slice($ids, 0, $n));
            $groups[] = ['grp' => $g, 'name' => $name, 'short' => $short, 'minutes' => $min, 'task_ids' => $ids, 'started_at' => null, 'ended_at' => null, 'replaced' => []];
        }
        Db::run("INSERT INTO d3_pt_runs (kind, status, groups_json) VALUES ('einstufung90', 'bereit', ?)", [json_encode($groups)]);
        return self::state((int)Db::pdo()->lastInsertId());
    }

    /** NW: Fächer gemischt (nicht alle Mathe-Aufgaben am Stück), sonst Reihenfolge der Bank */
    private static function orderGroup(string $g, array $ids): array
    {
        if ($g !== 'nw') return $ids;
        $by = [];
        foreach ($ids as $id) $by[(string)Db::value('SELECT subject FROM d3_pt_tasks WHERE id = ?', [$id])][] = $id;
        $out = [];
        while (array_filter($by)) foreach (['bio', 'chemie', 'physik', 'mathe'] as $s) if (!empty($by[$s])) $out[] = array_shift($by[$s]);
        foreach ($by as $rest) foreach ($rest as $id) $out[] = $id;
        return $out;
    }

    private static function run(int $id): array
    {
        $r = Db::one('SELECT * FROM d3_pt_runs WHERE id = ?', [$id]);
        if (!$r) throw new InvalidArgumentException('Test nicht gefunden');
        $r['groups'] = json_decode((string)$r['groups_json'], true) ?: [];
        return $r;
    }

    private static function saveGroups(int $id, array $groups, array $extra = []): void
    {
        $sets = ['groups_json = ?'];
        $vals = [json_encode($groups)];
        foreach ($extra as $k => $v) { $sets[] = "$k = ?"; $vals[] = $v; }
        $vals[] = $id;
        Db::run('UPDATE d3_pt_runs SET ' . implode(', ', $sets) . ' WHERE id = ?', $vals);
    }

    private static function ts(?string $dt): ?int
    {
        return $dt ? (new DateTimeImmutable($dt))->getTimestamp() : null;
    }

    /**
     * Gruppen schließen, deren Zeit abgelaufen ist, und die nächste Gruppe sofort starten (wie im echten Test).
     * Läuft bei jedem Abruf – auch nach Absturz oder geschlossener App läuft die Zeit also korrekt weiter.
     */
    private static function closeExpired(array &$r): bool
    {
        $changed = false;
        $now = now()->getTimestamp();
        $n = count($r['groups']);
        for ($i = 0; $i < $n; $i++) {
            $g = &$r['groups'][$i];
            if ($g['started_at'] && !$g['ended_at']) {
                $deadline = self::ts($g['started_at']) + $g['minutes'] * 60;
                if ($now >= $deadline) { $g['ended_at'] = date('Y-m-d H:i:s', $deadline); $g['end_reason'] = 'zeit'; $changed = true; }
            }
            if ($g['ended_at'] && $i + 1 < $n && !$r['groups'][$i + 1]['started_at']) {
                $r['groups'][$i + 1]['started_at'] = $g['ended_at'];
                $changed = true;
            }
            unset($g);
        }
        if ($changed) self::saveGroups((int)$r['id'], $r['groups']);
        return $changed;
    }

    /** Aktueller Stand für die App: offene Gruppe mit Aufgaben (ohne Lösungen), Restzeit vom Server */
    public static function state(int $id): array
    {
        self::need();
        $r = self::run($id);
        if ($r['status'] === 'laeuft') self::closeExpired($r);
        $now = now()->getTimestamp();
        $cur = null;
        $groups = [];
        foreach ($r['groups'] as $i => $g) {
            $st = $g['ended_at'] ? 'fertig' : ($g['started_at'] ? 'offen' : 'wartet');
            if ($st === 'offen') $cur = $i;
            $groups[] = ['no' => $i, 'grp' => $g['grp'], 'name' => $g['name'], 'short' => $g['short'], 'minutes' => $g['minutes'], 'tasks' => count($g['task_ids']), 'status' => $st,
                'remaining_sec' => $st === 'offen' ? max(0, self::ts($g['started_at']) + $g['minutes'] * 60 - $now) : null];
        }
        $answers = [];
        foreach (Db::all('SELECT task_id, answer, confidence, seconds, flagged FROM d3_pt_answers WHERE run_id = ?', [$id]) as $a) {
            $answers[(int)$a['task_id']] = ['answer' => $a['answer'], 'confidence' => $a['confidence'], 'seconds' => (int)$a['seconds'], 'flagged' => (bool)$a['flagged']];
        }
        $next = null;
        foreach ($r['groups'] as $i => $g) if (!$g['started_at']) { $next = $i; break; }
        $out = ['id' => (int)$r['id'], 'status' => $r['status'], 'started_at' => $r['started_at'], 'groups' => $groups, 'current' => $cur, 'next' => $next,
            'total_tasks' => array_sum(array_map(fn($g) => count($g['task_ids']), $r['groups'])), 'answered' => count(array_filter($answers, fn($a) => $a['answer'] !== null)),
            'reserve_left' => self::reservesLeft($r), 'confidence' => self::CONFIDENCE, 'server_now' => $now];
        if ($cur !== null) {
            $g = $r['groups'][$cur];
            $out['tasks'] = array_map(fn($tid) => self::present(self::task($tid)) + ['answer' => $answers[$tid] ?? null], $g['task_ids']);
            $out['target_sec'] = (int)round($g['minutes'] * 60 / count($g['task_ids']));
        }
        if ($r['status'] === 'bereit') {
            // Vorab-Check „kenne ich schon“: nur Thema und Fach, nicht der Aufgabentext
            $out['precheck'] = [];
            foreach ($r['groups'] as $g) foreach ($g['task_ids'] as $tid) {
                $t = self::task($tid);
                $out['precheck'][] = ['id' => $tid, 'grp' => $g['short'], 'topic' => $t['topic'], 'subject' => self::SUBJECTS[$t['subject']] ?? ''];
            }
        }
        if ($r['status'] === 'laeuft' && $cur === null && $next === null) $out['all_done'] = true;
        return $out;
    }

    private static function reservesLeft(array $r): array
    {
        $used = [];
        foreach ($r['groups'] as $g) foreach ($g['task_ids'] as $tid) $used[$tid] = true;
        $left = [];
        foreach (Db::all('SELECT id, grp FROM d3_pt_tasks WHERE reserve = 1 AND active = 1') as $t) if (!isset($used[(int)$t['id']])) $left[$t['grp']] = ($left[$t['grp']] ?? 0) + 1;
        return $left;
    }

    /** „Kenne ich schon“: Aufgabe gegen eine Reserveaufgabe derselben Gruppe tauschen (vor dem Start oder in der offenen Gruppe) */
    public static function known(int $id, int $taskId): array
    {
        $r = self::run($id);
        if (!in_array($r['status'], ['bereit', 'laeuft'], true)) throw new InvalidArgumentException('Der Test ist schon beendet.');
        if ($r['status'] === 'laeuft') self::closeExpired($r);
        foreach ($r['groups'] as $gi => $g) {
            $pos = array_search($taskId, $g['task_ids'], true);
            if ($pos === false) continue;
            if ($r['status'] === 'laeuft' && (!$g['started_at'] || $g['ended_at'])) throw new InvalidArgumentException('Nur in der laufenden Gruppe möglich.');
            $used = [];
            foreach ($r['groups'] as $x) foreach (array_merge($x['task_ids'], $x['replaced']) as $t) $used[$t] = true;
            $subject = (string)Db::value('SELECT subject FROM d3_pt_tasks WHERE id = ?', [$taskId]);
            $cands = Db::all('SELECT id, subject FROM d3_pt_tasks WHERE grp = ? AND reserve = 1 AND active = 1 ORDER BY (subject = ?) DESC, code', [$g['grp'], $subject]);
            $new = null;
            foreach ($cands as $c) if (!isset($used[(int)$c['id']])) { $new = (int)$c['id']; break; }
            if (!$new) throw new InvalidArgumentException('Keine Ersatzaufgabe mehr für diese Gruppe. Bitte bearbeite sie trotzdem und vermerke „kannte ich“ später in der Auswertung.');
            $r['groups'][$gi]['task_ids'][$pos] = $new;
            $r['groups'][$gi]['replaced'][] = $taskId;
            Db::run('DELETE FROM d3_pt_answers WHERE run_id = ? AND task_id = ?', [$id, $taskId]);
            self::saveGroups($id, $r['groups']);
            return self::state($id);
        }
        throw new InvalidArgumentException('Aufgabe gehört nicht zu diesem Test');
    }

    /** Test starten: Sicherung, dann Gruppe 1 */
    public static function start(int $id, bool $backup = true): array
    {
        $r = self::run($id);
        if ($r['status'] !== 'bereit') return self::state($id);
        if ($backup) try { Backup::create('vor-einstufung'); } catch (Throwable $e) { app_log('Sicherung vor Einstufung: ' . $e->getMessage()); }
        $r['groups'][0]['started_at'] = now()->format('Y-m-d H:i:s');
        self::saveGroups($id, $r['groups'], ['status' => 'laeuft', 'started_at' => now()->format('Y-m-d H:i:s')]);
        return self::state($id);
    }

    /** Nächste Gruppe starten (erst wenn die vorige fertig ist) */
    public static function nextGroup(int $id): array
    {
        $r = self::run($id);
        if ($r['status'] !== 'laeuft') return self::state($id);
        self::closeExpired($r);
        foreach ($r['groups'] as $i => $g) {
            if ($g['started_at'] && !$g['ended_at']) return self::state($id);   // läuft noch
            if (!$g['started_at']) {
                $r['groups'][$i]['started_at'] = now()->format('Y-m-d H:i:s');
                self::saveGroups($id, $r['groups'], ['cur_group' => $i]);
                break;
            }
        }
        return self::state($id);
    }

    /** Gruppe vorzeitig abgeben */
    public static function endGroup(int $id): array
    {
        $r = self::run($id);
        self::closeExpired($r);
        foreach ($r['groups'] as $i => $g) {
            if ($g['started_at'] && !$g['ended_at']) {
                $r['groups'][$i]['ended_at'] = now()->format('Y-m-d H:i:s');
                $r['groups'][$i]['end_reason'] = 'abgegeben';
                self::closeExpired($r);   // startet die nächste Gruppe sofort
                self::saveGroups($id, $r['groups']);
                break;
            }
        }
        return self::state($id);
    }

    /** Antwort, Sicherheit, Markierung und Zeit einer Aufgabe speichern (nach jedem Antippen) */
    public static function answer(int $id, int $taskId, array $in): array
    {
        $r = self::run($id);
        if ($r['status'] !== 'laeuft') throw new InvalidArgumentException('Der Test läuft nicht.');
        $grp = null; $pos = 0; $open = false;
        // Offline gespeicherte Antworten: zählt der Zeitpunkt der Antwort (age = Sekunden seit der Antwort, max. 30 min)
        $now = now()->getTimestamp() - max(0, min(1800, (int)($in['age'] ?? 0)));
        foreach ($r['groups'] as $g) {
            $p = array_search($taskId, $g['task_ids'], true);
            if ($p === false) continue;
            $grp = $g['grp']; $pos = $p + 1;
            $deadline = $g['started_at'] ? self::ts($g['started_at']) + $g['minutes'] * 60 + self::GRACE_SEC : 0;
            $open = $g['started_at'] && (!$g['ended_at'] || ($g['end_reason'] ?? '') === 'zeit') && $now <= $deadline
                && (!$g['ended_at'] || self::ts($g['ended_at']) + self::GRACE_SEC >= $now);
        }
        if ($grp === null) throw new InvalidArgumentException('Aufgabe gehört nicht zu diesem Test');
        if (!$open) return ['saved' => false, 'reason' => 'Die Zeit für diese Gruppe ist abgelaufen.'];
        $ans = isset($in['answer']) && preg_match('/^[A-E]$/', (string)$in['answer']) ? $in['answer'] : null;
        $conf = isset($in['confidence']) && isset(self::CONFIDENCE[$in['confidence']]) ? $in['confidence'] : null;
        $add = max(0, min(900, (int)($in['add_seconds'] ?? 0)));
        Db::run('INSERT INTO d3_pt_answers (run_id, task_id, grp, pos, answer, confidence, seconds, flagged) VALUES (?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE answer = IF(?, VALUES(answer), answer), confidence = IF(?, VALUES(confidence), confidence),
                   seconds = seconds + VALUES(seconds), flagged = IF(?, VALUES(flagged), flagged)',
            [$id, $taskId, $grp, $pos, $ans, $conf, $add, !empty($in['flagged']) ? 1 : 0,
             array_key_exists('answer', $in) ? 1 : 0, array_key_exists('confidence', $in) ? 1 : 0, array_key_exists('flagged', $in) ? 1 : 0]);
        return ['saved' => true];
    }

    /** Abgabe nach der letzten Gruppe: auswerten, Ergebnis speichern, Fehler-Speicher füllen */
    public static function finish(int $id): array
    {
        $r = self::run($id);
        if ($r['status'] === 'fertig') return self::result($id);
        self::closeExpired($r);
        foreach ($r['groups'] as $g) if (!$g['ended_at']) throw new InvalidArgumentException('Erst alle Gruppen bearbeiten.');
        Db::begin();
        try {
            $res = self::evaluate($r);
            Db::run("UPDATE d3_pt_runs SET status = 'fertig', finished_at = NOW(), result_json = ? WHERE id = ?", [json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
            self::toStudy($r, $res);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollBack();
            throw $e;
        }
        try {
            StudyTrack::updateForecast();
            StudyTest::afterPlacementPublic();
        } catch (Throwable $e) { app_log('Nach Einstufung: ' . $e->getMessage()); }
        return self::result($id);
    }

    // ------------------------------------------------------------------ Auswertung

    /** 80-%-Bandbreite (Wilson) für k von n */
    public static function band(float $k, int $n): array
    {
        if ($n <= 0) return [0, 0];
        $z = 1.2816;
        $p = max(0.0, min(1.0, $k / $n));
        $den = 1 + $z * $z / $n;
        $c = ($p + $z * $z / (2 * $n)) / $den;
        $h = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;
        return [(int)floor(max(0, $c - $h) * 100), (int)ceil(min(1, $c + $h) * 100)];
    }

    private static function suggestError(array $t, ?array $a, int $targetSec): string
    {
        if (!$a || $a['answer'] === null) return 'zeit';
        if ((int)$a['seconds'] > $targetSec * 1.8) return 'zeit';
        if ($a['confidence'] === 'geraten') return 'wissen';
        if ($a['confidence'] === 'sicher') return in_array($t['grp'], ['qfp', 'aps'], true) ? 'rechnen' : (in_array($t['grp'], ['mng', 'dt'], true) ? 'verstaendnis' : 'fluechtigkeit');
        return in_array($t['grp'], ['qfp', 'aps'], true) ? 'rechnen' : 'wissen';
    }

    private static function evaluate(array $r): array
    {
        $answers = [];
        foreach (Db::all('SELECT * FROM d3_pt_answers WHERE run_id = ?', [(int)$r['id']]) as $a) $answers[(int)$a['task_id']] = $a;
        $per = [];
        $subjects = [];
        $topics = [];
        $tasks = [];
        $tot = ['n' => 0, 'correct' => 0, 'guessed' => 0, 'guessed_correct' => 0, 'answered' => 0, 'seconds' => 0, 'sure_wrong' => 0];
        foreach ($r['groups'] as $g) {
            $n = count($g['task_ids']);
            $target = (int)round($g['minutes'] * 60 / $n);
            $s = ['name' => $g['name'], 'short' => $g['short'], 'n' => $n, 'correct' => 0, 'answered' => 0, 'guessed' => 0, 'guessed_correct' => 0,
                'seconds' => 0, 'target_sec' => $g['minutes'] * 60, 'used_sec' => $g['started_at'] && $g['ended_at'] ? self::ts($g['ended_at']) - self::ts($g['started_at']) : 0,
                'end_reason' => $g['end_reason'] ?? '', 'slow' => 0, 'by_conf' => ['sicher' => [0, 0], 'eher' => [0, 0], 'geraten' => [0, 0]]];
            foreach ($g['task_ids'] as $i => $tid) {
                $t = self::task($tid);
                $a = $answers[$tid] ?? null;
                $ok = $a && $a['answer'] !== null && $a['answer'] === $t['correct'];
                $guessed = $a && $a['answer'] !== null && $a['confidence'] === 'geraten';
                $s['correct'] += $ok ? 1 : 0;
                $s['answered'] += $a && $a['answer'] !== null ? 1 : 0;
                $s['guessed'] += $guessed ? 1 : 0;
                $s['guessed_correct'] += $guessed && $ok ? 1 : 0;
                $sec = $a ? (int)$a['seconds'] : 0;
                $s['seconds'] += $sec;
                if ($sec > $target * 1.5) $s['slow']++;
                if ($a && $a['confidence'] && isset($s['by_conf'][$a['confidence']])) { $s['by_conf'][$a['confidence']][1]++; if ($ok) $s['by_conf'][$a['confidence']][0]++; }
                if ($t['subject'] !== '') {
                    $subjects[$t['subject']] ??= ['name' => self::SUBJECTS[$t['subject']], 'correct' => 0, 'n' => 0];
                    $subjects[$t['subject']]['n']++;
                    $subjects[$t['subject']]['correct'] += $ok ? 1 : 0;
                }
                $topics[] = ['grp' => $g['short'], 'subject' => self::SUBJECTS[$t['subject']] ?? '', 'topic' => $t['topic'], 'ok' => $ok, 'difficulty' => (int)$t['difficulty']];
                $tasks[] = ['task_id' => $tid, 'code' => $t['code'], 'grp' => $g['grp'], 'no' => $i + 1, 'ok' => $ok, 'answer' => $a['answer'] ?? null,
                    'confidence' => $a['confidence'] ?? null, 'seconds' => $sec, 'target_sec' => $target, 'flagged' => (bool)($a['flagged'] ?? false),
                    'suggest' => $ok ? null : self::suggestError($t, $a, $target)];
            }
            $s['pct'] = (int)round($s['correct'] / $n * 100);
            $s['knowledge'] = round(max(0, $s['correct'] - self::GUESS_RATE * $s['guessed']), 1);
            $s['knowledge_pct'] = (int)round($s['knowledge'] / $n * 100);
            [$s['low'], $s['high']] = self::band($s['correct'], $n);
            [$s['k_low'], $s['k_high']] = self::band($s['knowledge'], $n);
            $s['avg_sec'] = $s['answered'] ? (int)round($s['seconds'] / max(1, $n)) : null;
            $s['task_target_sec'] = $target;
            $s['precision'] = $n <= 6 ? 'sehr grob' : ($n <= 12 ? 'grob' : 'mittel');
            $per[$g['grp']] = $s;
            foreach (['n', 'correct', 'guessed', 'guessed_correct', 'answered', 'seconds'] as $k) $tot[$k] += $s[$k];
        }
        $tot['pct'] = (int)round($tot['correct'] / max(1, $tot['n']) * 100);
        $tot['knowledge'] = round(max(0, $tot['correct'] - self::GUESS_RATE * $tot['guessed']), 1);
        $tot['knowledge_pct'] = (int)round($tot['knowledge'] / max(1, $tot['n']) * 100);
        [$tot['low'], $tot['high']] = self::band($tot['correct'], $tot['n']);
        [$tot['k_low'], $tot['k_high']] = self::band($tot['knowledge'], $tot['n']);

        // Hochrechnung auf den ganzen TMSnat (156 Punkte); TV und FL wurden nicht getestet → mit deinem Schnitt angenommen
        $proj = 0.0; $var = 0.0; $covered = 0;
        foreach ($per as $g => $s) {
            $N = self::GROUPS[$g][4];
            $p = $s['correct'] / $s['n'];
            $proj += $N * $p;
            $var += $N * $N * max(0.04, $p * (1 - $p)) / $s['n'];
            $covered += $N;
        }
        $rest = Study::TOTAL_TASKS - $covered;
        $pAll = $tot['correct'] / max(1, $tot['n']);
        $proj += $rest * $pAll;
        $var += $rest * $rest * (max(0.04, $pAll * (1 - $pAll)) / max(1, $tot['n']) + 0.15 ** 2);
        $sd = sqrt($var);
        $prof = Study::profile();
        $target = $prof['target_correct'];
        $projection = ['points' => (int)round($proj), 'low' => (int)max(0, floor($proj - 1.28 * $sd)), 'high' => (int)min(Study::TOTAL_TASKS, ceil($proj + 1.28 * $sd)),
            'total' => Study::TOTAL_TASKS, 'untested' => $rest, 'target' => $target, 'target_pct' => $prof['target_pct'] ?? ($target ? (int)round($target / 1.56) : null)];
        $projection['gap'] = $target !== null ? $target - $projection['points'] : null;
        $projection['pct'] = (int)round($proj / Study::TOTAL_TASKS * 100);

        $causesCount = [];
        foreach ($tasks as $t) if (!$t['ok']) $causesCount[$t['suggest']] = ($causesCount[$t['suggest']] ?? 0) + 1;
        $res = ['version' => 1, 'kind' => 'einstufung90', 'finished_at' => now()->format('Y-m-d H:i:s'), 'total' => $tot, 'per_group' => $per,
            'subjects' => $subjects, 'topics' => $topics, 'tasks' => $tasks, 'projection' => $projection, 'error_types' => $causesCount,
            'guess_rate' => self::GUESS_RATE];
        $res['summary'] = self::summary($res);
        return $res;
    }

    /** 3–5 klare Sätze: Stärken, Hebel, nächster Schritt (regelbasiert, ohne KI) */
    private static function summary(array $res): array
    {
        $per = $res['per_group'];
        uasort($per, fn($a, $b) => $b['knowledge_pct'] <=> $a['knowledge_pct']);
        $best = array_slice($per, 0, 1, true);
        $worst = array_slice(array_reverse($per, true), 0, 2, true);
        $s = [];
        $t = $res['total'];
        $s[] = "Du hast {$t['correct']} von {$t['n']} Aufgaben richtig ({$t['pct']} %), deine Wissens-Punktzahl nach Ratekorrektur liegt bei etwa {$t['knowledge_pct']} % (wahrscheinlich {$t['k_low']} bis {$t['k_high']} %).";
        $b = reset($best);
        $s[] = "Am stärksten bist du in {$b['short']} ({$b['pct']} %).";
        $w = array_map(fn($x) => "{$x['short']} ({$x['pct']} %)", $worst);
        // Hebel: wo im echten Test viele Punkte zu holen sind
        $lever = [];
        foreach ($res['per_group'] as $g => $x) $lever[$g] = (1 - $x['correct'] / $x['n']) * self::GROUPS[$g][4];
        arsort($lever);
        $lg = array_key_first($lever);
        $s[] = 'Die größten Hebel: ' . implode(' und ', $w) . '. Die meisten Punkte im echten Test kannst du in ' . self::GROUPS[$lg][1] . ' gewinnen (dort gibt es ' . self::GROUPS[$lg][4] . ' Aufgaben).';
        $slow = array_filter($res['per_group'], fn($x) => $x['end_reason'] === 'zeit' && $x['answered'] < $x['n']);
        if ($slow) $s[] = 'In ' . implode(', ', array_map(fn($x) => $x['short'], $slow)) . ' hat die Zeit nicht gereicht – dort zusätzlich Tempo üben.';
        elseif ($t['guessed'] >= $t['n'] * 0.25) $s[] = "Du hast {$t['guessed']} Aufgaben geraten – dort fehlt vor allem Wissen, nicht Zeit.";
        $p = $res['projection'];
        if ($p['target'] !== null) $s[] = $p['gap'] > 0
            ? "Hochgerechnet auf den ganzen Test wären das heute etwa {$p['points']} von 156 Punkten – bis zu deinem Ziel ({$p['target']}) fehlen rund {$p['gap']} Punkte. Als Nächstes: Lernplan auf " . self::GROUPS[$lg][1] . ' und deine schwächsten Themen ausrichten.'
            : "Hochgerechnet wären das heute schon etwa {$p['points']} von 156 Punkten – über deinem Ziel. Jetzt geht es ums Halten und Tempo.";
        return array_slice($s, 0, 5);
    }

    /** Ergebnis in den Lernbereich übernehmen: Prognose, Einstufung erledigt, Fehler-Speicher */
    private static function toStudy(array $r, array $res): void
    {
        Study::ensureTables();
        $per = [];
        foreach ($res['per_group'] as $g => $s) {
            $per[$g] = ['name' => $s['name'], 'short' => $s['short'], 'label' => 'eigen', 'correct' => $s['correct'], 'total' => $s['n'], 'pct' => $s['pct'], 'open' => 0,
                'sec_per_task' => $s['avg_sec'], 'target_sec' => $s['task_target_sec']];
        }
        $parts = array_map(fn($g) => ['no' => 0, 'subtest' => $g['grp'], 'name' => $g['name'], 'short' => $g['short'], 'tasks' => count($g['task_ids']), 'minutes' => $g['minutes'], 'label' => 'eigen', 'segments' => [], 'instruction' => 'Einstufungstest in der App'], $r['groups']);
        $study = ['per_subtest' => $per, 'causes' => $res['error_types'], 'original_pct' => null, 'nachbau_pct' => $res['total']['pct'],
            'correct' => $res['total']['correct'], 'total' => $res['total']['n'], 'compare' => [],
            'strengths' => array_values(array_map(fn($x) => $x['short'], array_filter($per, fn($x) => $x['pct'] >= 70))),
            'weaknesses' => array_values(array_map(fn($x) => $x['short'], array_filter($per, fn($x) => $x['pct'] < 55))), 'pt_run' => (int)$r['id']];
        Db::run("INSERT INTO d3_study_tests (kind, status, planned_day, parts_json, result_json, started_at, finished_at) VALUES ('einstufung90', 'fertig', ?, ?, ?, ?, NOW())",
            [today(), json_encode($parts, JSON_UNESCAPED_UNICODE), json_encode($study, JSON_UNESCAPED_UNICODE), $r['started_at']]);
        foreach ($res['tasks'] as $t) {
            if ($t['ok'] && $t['confidence'] !== 'geraten') continue;
            $task = self::task($t['task_id']);
            $why = $t['ok'] ? 'richtig, aber geraten' : 'falsch';
            StudyTrack::logError($t['grp'], null, 'eigen', 'Einstufung ' . $t['code'] . ' · ' . mb_substr($task['topic'], 0, 50), $t['ok'] ? 'wissen' : (string)$t['suggest'],
                "pt:{$t['code']}:{$r['id']} ($why)");
        }
    }

    /** Ergebnis mit allen Aufgaben (inkl. Lösungsweg) für die Auswertung */
    public static function result(int $id): array
    {
        $r = self::run($id);
        if ($r['status'] !== 'fertig') throw new InvalidArgumentException('Der Test ist noch nicht ausgewertet.');
        $res = json_decode((string)$r['result_json'], true) ?: [];
        $types = [];
        foreach (Db::all('SELECT task_id, error_type FROM d3_pt_answers WHERE run_id = ?', [$id]) as $a) $types[(int)$a['task_id']] = $a['error_type'];
        foreach ($res['tasks'] as &$t) {
            $t['task'] = self::present(self::task((int)$t['task_id']), true);
            $t['error_type'] = $types[(int)$t['task_id']] ?? null;
        }
        unset($t);
        $f = null;
        try { $f = StudyTrack::forecast(); } catch (Throwable $e) { /* egal */ }
        $res['forecast'] = $f ? ['low' => $f['low'], 'mid' => $f['mid'], 'high' => $f['high'], 'status' => $f['status'], 'target' => $f['target'], 'weeks_left' => $f['weeks_left']] : null;
        $res['id'] = $id;
        $res['error_type_names'] = self::ERROR_TYPES;
        $res['groups_meta'] = array_map(fn($g) => ['name' => $g[0], 'short' => $g[1], 'full_tasks' => $g[4]], self::GROUPS);
        return $res;
    }

    /** Fehlertyp selbst zuordnen (überschreibt den Vorschlag) – auch im Fehler-Speicher */
    public static function setErrorType(int $id, int $taskId, string $type): array
    {
        if (!isset(self::ERROR_TYPES[$type])) throw new InvalidArgumentException('Unbekannter Fehlertyp');
        Db::run('UPDATE d3_pt_answers SET error_type = ? WHERE run_id = ? AND task_id = ?', [$type, $id, $taskId]);
        if (!(int)Db::value('SELECT COUNT(*) FROM d3_pt_answers WHERE run_id = ? AND task_id = ?', [$id, $taskId])) {
            $grp = (string)Db::value('SELECT grp FROM d3_pt_tasks WHERE id = ?', [$taskId]);
            Db::run('INSERT INTO d3_pt_answers (run_id, task_id, grp, pos, error_type) VALUES (?,?,?,0,?)', [$id, $taskId, $grp, $type]);
        }
        $code = (string)Db::value('SELECT code FROM d3_pt_tasks WHERE id = ?', [$taskId]);
        Db::run('UPDATE d3_study_errors SET cause = ? WHERE note LIKE ?', [$type, "pt:$code:$id %"]);
        return ['ok' => true];
    }

    /** Export für den Chat mit Claude: alle Zahlen, keine Aufgabentexte, keine persönlichen Daten */
    public static function export(int $id): array
    {
        $res = self::result($id);
        $prof = Study::profile();
        $groups = [];
        foreach ($res['per_group'] as $g => $s) {
            $groups[$s['short']] = ['name' => $s['name'], 'richtig' => $s['correct'], 'aufgaben' => $s['n'], 'prozent' => $s['pct'],
                'wissens_punktzahl' => $s['knowledge'], 'wissens_prozent' => $s['knowledge_pct'], 'bandbreite_prozent' => [$s['low'], $s['high']],
                'geraten' => $s['guessed'], 'geraten_richtig' => $s['guessed_correct'], 'zeit_soll_s' => $s['target_sec'], 'zeit_ist_s' => $s['used_sec'],
                'zeit_pro_aufgabe_s' => $s['avg_sec'], 'soll_pro_aufgabe_s' => $s['task_target_sec'], 'zu_langsam' => $s['slow'], 'genauigkeit' => $s['precision'],
                'ende' => $s['end_reason'] === 'zeit' ? 'Zeit abgelaufen' : 'selbst abgegeben'];
        }
        $errors = [];
        foreach ($res['tasks'] as $t) {
            if ($t['ok'] && $t['confidence'] !== 'geraten') continue;
            $errors[] = ['aufgabe' => $t['code'], 'gruppe' => self::GROUPS[$t['grp']][1], 'fach' => $t['task']['subject_name'] ?: null, 'thema' => $t['task']['topic'],
                'schwierigkeit' => [1 => 'leicht', 2 => 'mittel', 3 => 'schwer'][$t['task']['difficulty']] ?? '', 'ergebnis' => $t['ok'] ? 'richtig (geraten)' : 'falsch',
                'sicherheit' => self::CONFIDENCE[$t['confidence'] ?? ''] ?? 'keine Angabe', 'zeit_s' => $t['seconds'], 'soll_s' => $t['target_sec'],
                'fehlertyp' => self::ERROR_TYPES[$t['error_type'] ?? ($t['suggest'] ?? '')] ?? null, 'fehlertyp_selbst_bestaetigt' => (bool)$t['error_type']];
        }
        return [
            'test' => 'dirks3n Einstufungstest TMSnat (90 min, 48 Aufgaben, eigene Aufgaben im TMSnat-Stil, nicht offiziell)',
            'datum' => substr((string)$res['finished_at'], 0, 10),
            'testtermin_tmsnat' => $prof['test_date'], 'ziel_prozent' => $res['projection']['target_pct'], 'ziel_punkte_von_156' => $res['projection']['target'],
            'gesamt' => ['richtig' => $res['total']['correct'], 'aufgaben' => $res['total']['n'], 'prozent' => $res['total']['pct'],
                'wissens_punktzahl' => $res['total']['knowledge'], 'wissens_prozent' => $res['total']['knowledge_pct'],
                'bandbreite_prozent_80' => [$res['total']['low'], $res['total']['high']], 'wissens_bandbreite_prozent_80' => [$res['total']['k_low'], $res['total']['k_high']],
                'geraten' => $res['total']['guessed']],
            'hochrechnung_156' => ['punkte' => $res['projection']['points'], 'bandbreite' => [$res['projection']['low'], $res['projection']['high']],
                'abstand_zum_ziel' => $res['projection']['gap'], 'hinweis' => 'Textverständnis und Fakten lernen nicht getestet, mit dem Gesamtschnitt angenommen'],
            'gruppen' => $groups,
            'naturwissenschaft_faecher' => array_values(array_map(fn($x) => ['fach' => $x['name'], 'richtig' => $x['correct'], 'aufgaben' => $x['n']], $res['subjects'])),
            'themen' => array_map(fn($x) => ['gruppe' => $x['grp'], 'fach' => $x['subject'] ?: null, 'thema' => $x['topic'], 'richtig' => $x['ok']], $res['topics']),
            'fehlertypen' => array_combine(array_map(fn($k) => self::ERROR_TYPES[$k] ?? $k, array_keys($res['error_types'])), array_values($res['error_types'])) ?: [],
            'fehler_und_geratene' => $errors,
            'zusammenfassung' => $res['summary'],
            'genauigkeit' => 'Bei 6 Aufgaben pro Gruppe ist die Messung sehr grob (eine Aufgabe = 17 Prozentpunkte). Die Bandbreiten sind 80-%-Intervalle.',
        ];
    }

    /** Eine Aufgabe mit Lösung anzeigen (für den Fehler-Speicher) */
    public static function taskByCode(string $code): array
    {
        self::need();
        $t = Db::one('SELECT * FROM d3_pt_tasks WHERE code = ?', [$code]);
        if (!$t) throw new InvalidArgumentException('Aufgabe nicht gefunden');
        return self::present($t, true);
    }

    public static function overview(): array
    {
        if (!self::available()) return ['available' => false];
        $cur = self::current();
        $done = self::lastDone();
        $r = $done ? json_decode((string)$done['result_json'], true) : null;
        return ['available' => true, 'open_id' => $cur ? (int)$cur['id'] : null, 'open_status' => $cur['status'] ?? null,
            'done_id' => $done ? (int)$done['id'] : null, 'done_at' => $done['finished_at'] ?? null,
            'done_pct' => $r['total']['pct'] ?? null, 'done_knowledge_pct' => $r['total']['knowledge_pct'] ?? null,
            'groups' => array_map(fn($g) => ['name' => $g[0], 'short' => $g[1], 'tasks' => $g[2], 'minutes' => $g[3]], array_values(self::GROUPS))];
    }
}
