<?php
declare(strict_types=1);

/** Mitteilungen in der App (Glocke oben rechts), optional zusätzlich als iPhone-Push */
final class Notify
{
    public static function add(string $kind, string $title, string $body = '', string $url = '', bool $push = false): void
    {
        if (!Aggregator::hasTable('d3_notifications')) return;
        $title = trim(Ai::stripEmoji($title)); $body = trim(Ai::stripEmoji($body));
        Db::run('INSERT INTO d3_notifications (kind, title, body, url) VALUES (?,?,?,?)',
            [mb_substr($kind, 0, 20), mb_substr($title, 0, 160), mb_substr($body, 0, 500), mb_substr($url, 0, 200)]);
        if ($push || $kind === 'plan_change') {
            try {
                WebPush::sendAll($title, $body, $url ?: '#/heute', $kind);
            } catch (Throwable $e) {
                app_log('Push fehlgeschlagen: ' . $e->getMessage());
            }
        }
    }

    public static function list(int $limit = 30): array
    {
        return array_map(fn($r) => ['id' => (int)$r['id'], 'kind' => $r['kind'], 'title' => $r['title'], 'body' => $r['body'], 'url' => $r['url'],
            'created_at' => $r['created_at'], 'read' => $r['read_at'] !== null],
            Db::all('SELECT * FROM d3_notifications ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))));
    }

    public static function unread(): int
    {
        return Aggregator::hasTable('d3_notifications') ? (int)Db::value('SELECT COUNT(*) FROM d3_notifications WHERE read_at IS NULL') : 0;
    }

    public static function markRead(?int $id = null): void
    {
        if ($id) Db::run('UPDATE d3_notifications SET read_at = NOW() WHERE id = ? AND read_at IS NULL', [$id]);
        else Db::run('UPDATE d3_notifications SET read_at = NOW() WHERE read_at IS NULL');
    }
}
