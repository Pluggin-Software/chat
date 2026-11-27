<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Attachments;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Retention;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use estuaries_modules\Chat\Tests\Support\LyingDB;
use PHPUnit\Framework\TestCase;

/**
 * The nightly retention sweep: off by default, deletes everything that
 * hangs off a message past the setting, takes a whole thread with its
 * parent however new a reply is, and cleans up unsent uploads every night
 * regardless of the setting. Runs as nobody (no actAs() call here at all —
 * Retention asks no Access question), so a test never signs in.
 */
final class RetentionTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** A 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        $this->setUpChat(42, [3]);
        Settings::forget();
        $this->setUpParts();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    private function attachments(): Attachments
    {
        return new Attachments($this->core, $this->access(), $this->sealer(), static fn(string $path): bool => is_file($path),
            $this->flood, self::fixedIni());
    }

    private function retention(?Attachments $attachments = null): Retention
    {
        $attachments ??= $this->attachments();

        return new Retention($this->core, $attachments, $this->messagesWith($attachments), $this->bells);
    }

    private function messagesWith(Attachments $attachments): Messages
    {
        $access = $this->access();

        return new Messages($this->core, $access, $this->sealer(), $this->flood,
            new Notifier($this->core, $access, '/chat', $this->bells), $attachments);
    }

    private function setRetentionDays(?int $days): void
    {
        $this->db->insert(
            "INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES ('chat_retention_days', :v, :now)",
            ['v' => $days === null ? null : (string) $days, 'now' => date('Y-m-d H:i:s')]
        );
        Settings::forget();
    }

    private function backdate(int $message_id, int $days_ago): void
    {
        $when = date('Y-m-d H:i:s', time() - $days_ago * 86400);
        $this->db->update(
            'UPDATE chat_messages SET created_at = :t, changed_at = :t WHERE chat_messages_id = :id',
            ['t' => $when, 'id' => $message_id]
        );
    }

    private function messageCount(int $id): int
    {
        return (int) $this->db->select(
            'SELECT COUNT(*) AS n FROM chat_messages WHERE chat_messages_id = :id',
            ['id' => $id],
            true
        )['n'];
    }

    private function png(): string
    {
        return (string) base64_decode(self::PNG);
    }

    private function file(string $name, string $bytes): array
    {
        $tmp = $this->scratch . '/php' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $bytes);

        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }

    /** @return list<string> the files in the chat folder, .htaccess aside */
    private function storedFiles(): array
    {
        $dir = $this->scratch . '/assets/uploads/chat';
        if (!is_dir($dir)) {
            return [];
        }

        return array_values(array_filter(scandir($dir) ?: [], static fn(string $f): bool => $f[0] !== '.'));
    }

    /* --------------------------------------------------------------- off */

    public function testOffByDefaultKeepsMessagesAndSaysSo(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'ancient history')['id'];
        $this->backdate($id, 400);

        $result = $this->retention()->run();

        $this->assertSame('Retention is off: messages are kept. Removed 0 unsent files.', $result);
        $this->assertSame(1, $this->messageCount($id));
    }

    public function testOrphanUploadsOverADayGoEvenWhenRetentionIsOff(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $old         = $attachments->upload($room, $this->file('old.png', $this->png()));
        $fresh       = $attachments->upload($room, $this->file('fresh.png', $this->png()));
        $this->db->update(
            'UPDATE chat_attachments SET created_at = :t WHERE chat_attachments_id = :id',
            ['t' => date('Y-m-d H:i:s', time() - 90000), 'id' => $old['id']]
        );

        $result = $this->retention($attachments)->run();

        $this->assertSame('Retention is off: messages are kept. Removed 1 unsent files.', $result);
        $this->assertNull($attachments->fetch($old['id']));
        $this->assertNotNull($attachments->fetch($fresh['id']));
    }

    /* ----------------------------------------------------------- the age */

    public function testThirtyDaysDeletesAnOldMessageWithTokensMentionsReactionsAndFilesButKeepsAFreshOne(): void
    {
        $this->setRetentionDays(30);
        $room        = $this->room();
        $attachments = $this->attachments();
        $messages    = $this->messagesWith($attachments);

        $up    = $attachments->upload($room, $this->file('buoy.png', $this->png()));
        $old   = $messages->send($room, 'the old buoy report @[Ben Franklin](user:43)', 0, [$up['id']])['id'];
        $fresh = $messages->send($room, 'fresh report')['id'];

        $this->db->insert(
            "INSERT INTO chat_reactions (message_id, user_id, emoji, created_at) VALUES (:m, 43, 'thumbsup', :now)",
            ['m' => $old, 'now' => date('Y-m-d H:i:s')]
        );
        $this->backdate($old, 31);
        $this->backdate($fresh, 29);

        $this->assertGreaterThan(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_tokens WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_mentions WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertCount(1, $this->storedFiles());

        $result = $this->retention($attachments)->run();

        $this->assertSame('Deleted 1 messages and 1 files; removed 0 unsent files.', $result);

        $this->assertSame(0, $this->messageCount($old));
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_tokens WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_mentions WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reactions WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_attachments WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertSame([], $this->storedFiles());

        $this->assertSame(1, $this->messageCount($fresh));
    }

    public function testAThreadParentPastTheCutoffTakesAFreshReplyWithIt(): void
    {
        $this->setRetentionDays(30);
        $room     = $this->room();
        $messages = $this->messages();

        $parent = $messages->send($room, 'an old question')['id'];
        $this->backdate($parent, 40);
        $reply = $messages->send($room, 'a brand new answer', $parent)['id'];

        $result = $this->retention()->run();

        $this->assertSame('Deleted 2 messages and 0 files; removed 0 unsent files.', $result);
        $this->assertSame(0, $this->messageCount($parent));
        $this->assertSame(0, $this->messageCount($reply));
    }

    /**
     * The defensive path: a reply old enough to purge on its own, its
     * parent not. In real use a parent is always at least as old as its
     * oldest reply (you cannot reply to a message that does not exist yet),
     * so this is built directly in the table rather than through send() —
     * the same way the rest of the suite builds a scenario send() itself
     * could never produce.
     */
    public function testAReplyPastTheCutoffOnItsOwnDecrementsItsParentAndRecomputesLastReplyAt(): void
    {
        $this->setRetentionDays(30);
        $room = $this->room();
        $now  = date('Y-m-d H:i:s');

        $parentId = $this->insertMessage($room, 0, $now, 2, $now);
        $oldReply = $this->insertMessage($room, $parentId, date('Y-m-d H:i:s', time() - 31 * 86400));
        $newReply = $this->insertMessage($room, $parentId, $now);

        $result = $this->retention()->run();

        $this->assertSame('Deleted 1 messages and 0 files; removed 0 unsent files.', $result);
        $this->assertSame(0, $this->messageCount($oldReply));
        $this->assertSame(1, $this->messageCount($newReply));
        $this->assertSame(1, $this->messageCount($parentId));

        $row = $this->db->select('SELECT reply_count, last_reply_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $parentId], true);
        $this->assertSame(1, (int) $row['reply_count']);
        $this->assertSame($now, $row['last_reply_at']);
    }

    public function testAConversationsLastMessageIdIsRecomputedWhenThatMessageIsPurged(): void
    {
        $this->setRetentionDays(30);
        $room     = $this->room();
        $messages = $this->messages();

        $first  = $messages->send($room, 'first')['id'];
        $second = $messages->send($room, 'second')['id'];
        $this->backdate($second, 40);

        $this->assertSame($second, $this->conversationLastMessageId($room));

        $this->retention()->run();

        $this->assertSame($first, $this->conversationLastMessageId($room));

        $this->backdate($first, 40);
        $this->retention()->run();

        $this->assertSame(0, $this->conversationLastMessageId($room));
    }

    /* --------------------------------------------------------- reports */

    public function testAnOldMessagesOpenReportsAndTheirBellsGoWithIt(): void
    {
        $this->setRetentionDays(30);
        $room   = $this->room();
        $old    = $this->messages()->send($room, 'reported long ago')['id'];
        $this->backdate($old, 31);

        $this->db->insert(
            "INSERT INTO chat_reports (message_id, reported_by, reason, status, snapshot, created_at)
             VALUES (:m, 43, 'spam', 'open', 'x', :now)",
            ['m' => $old, 'now' => date('Y-m-d H:i:s')]
        );
        $reportId = (int) $this->db->pdo->lastInsertId();
        $token    = 'chat_report_' . $reportId . '_u900';

        $this->db->insert(
            "INSERT INTO CoreNotifications (token, user_id, title, content, date_created)
             VALUES (:t, 900, 'A message was reported', 'spam', :now)",
            ['t' => $token, 'now' => date('Y-m-d H:i:s')]
        );

        $this->retention()->run();

        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reports WHERE message_id = :m', ['m' => $old], true)['n']);
        $this->assertContains($token, $this->bells->deleted_tokens);
    }

    /* -------------------------------------------------------- no progress */

    /**
     * The guard fix round 1 asked for: DB::delete() answering true only
     * ever means the statement executed, never that it changed anything
     * (CLAUDE.md) — so a persistent failure that nonetheless "succeeds"
     * must not re-select the same ids forever. LyingDB claims the DELETE
     * FROM chat_messages succeeded while leaving the row in place; the
     * very next thing Retention does is re-read the table, see it is
     * still there, and throw rather than loop.
     */
    public function testABatchThatMakesNoProgressThrowsInsteadOfLoopingForever(): void
    {
        $this->setRetentionDays(30);
        $room = $this->room();
        $old  = $this->messages()->send($room, 'stuck')['id'];
        $this->backdate($old, 31);

        $this->core->db = new LyingDB($this->db);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retention stopped: 1 messages could not be deleted.');

        $this->retention()->run();
    }

    /* ----------------------------------------------------------- append-only */

    public function testTheExportLogIsUntouched(): void
    {
        $this->setRetentionDays(30);
        $room = $this->room();
        $old  = $this->messages()->send($room, 'gone')['id'];
        $this->backdate($old, 31);

        $this->db->insert(
            "INSERT INTO chat_export_log (actor, kind, conversation_id, format, created_at)
             VALUES (42, 'room', :c, 'csv', :now)",
            ['c' => $room, 'now' => date('Y-m-d H:i:s')]
        );
        $before = (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_export_log', [], true)['n'];

        $this->retention()->run();

        $after = (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_export_log', [], true)['n'];
        $this->assertSame($before, $after);
        $this->assertSame(1, $after);
    }

    /* ---------------------------------------------------------- helpers */

    private function conversationLastMessageId(int $conversation_id): int
    {
        return (int) $this->db->select(
            'SELECT last_message_id FROM chat_conversations WHERE chat_conversations_id = :c',
            ['c' => $conversation_id],
            true
        )['last_message_id'];
    }

    /** A message row straight in the table, for a scenario send() could never produce. */
    private function insertMessage(int $conversation_id, int $parent_id, string $created_at, int $reply_count = 0, ?string $last_reply_at = null): int
    {
        $this->db->insert(
            'INSERT INTO chat_messages (conversation_id, parent_id, user_id, body, reply_count, last_reply_at, created_at, changed_at)
             VALUES (:c, :p, 42, :body, :rc, :lra, :created, :created2)',
            [
                'c' => $conversation_id, 'p' => $parent_id, 'body' => 'x', 'rc' => $reply_count,
                'lra' => $last_reply_at, 'created' => $created_at, 'created2' => $created_at,
            ]
        );

        return (int) $this->db->pdo->lastInsertId();
    }
}
