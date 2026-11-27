<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Presenter;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Sending (sealed, indexed, flood-limited, mention-filtered), history pages,
 * threads, the change poll, and how a row is presented.
 */
final class MessagesTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testBodyIsSealedAtRest(): void
    {
        $room = $this->room();

        $result = $this->messages()->send($room, 'the secret buoy reading');

        $this->assertTrue($result['ok']);
        $row = $this->db->select('SELECT body FROM chat_messages WHERE chat_messages_id = :id', ['id' => $result['id']], true);
        $this->assertStringStartsWith('esx2:', $row['body']);
        $this->assertStringNotContainsString('buoy', $row['body']);
        $this->assertSame('the secret buoy reading', $this->messages()->message($result['id'])['body']);
    }

    public function testSendUpdatesTheConversationsLastMessage(): void
    {
        $room = $this->room();

        $id = $this->messages()->send($room, 'hi')['id'];

        $this->assertSame($id, (int) $this->access()->conversation($room)['last_message_id']);
    }

    public function testHistoryPagesByIdOldestFirst(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $ids = [];
        for ($i = 1; $i <= Messages::PAGE + 5; $i++) {
            $this->flood->time += 10;
            $ids[] = $messages->send($room, "message $i")['id'];
        }

        $latest = $messages->history($room);
        $this->assertCount(Messages::PAGE, $latest);
        $this->assertSame(array_slice($ids, 5), array_column($latest, 'id'));

        $older = $messages->history($room, $latest[0]['id']);
        $this->assertSame(array_slice($ids, 0, 5), array_column($older, 'id'));
        $this->assertSame('message 1', $older[0]['body']);
    }

    public function testThreadRepliesStayOutOfTheMainTimeline(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $top = $messages->send($room, 'top')['id'];
        $reply = $messages->send($room, 'a reply', $top)['id'];

        $this->assertSame([$top], array_column($messages->history($room), 'id'));
        $this->assertSame([$reply], array_column($messages->history($room, 0, $top), 'id'));
        $this->assertSame(1, $messages->message($top)['reply_count']);
        $this->assertSame($top, (int) $this->access()->conversation($room)['last_message_id']);
    }

    /**
     * recount_thread() is the method perform_delete() and Retention both
     * call to give a parent back one reply — tested directly here, over a
     * parent built by hand (two replies, one about to go), so a change to
     * it is caught independent of either caller's own plumbing.
     */
    public function testRecountThreadDecrementsAndRecomputesLastReplyAt(): void
    {
        $room     = $this->room();
        $messages = $this->messages();
        $top      = $messages->send($room, 'top')['id'];
        $messages->send($room, 'first reply', $top)['id'];
        $kept = $messages->send($room, 'second reply', $top)['id'];

        $this->assertSame(2, $messages->message($top)['reply_count']);

        // the removed reply's own deleted_at is set first, on the real
        // delete path — recount_thread() only asks what is left
        $this->db->update('UPDATE chat_messages SET deleted_at = :now WHERE chat_messages_id != :kept AND parent_id = :p',
            ['now' => date('Y-m-d H:i:s'), 'kept' => $kept, 'p' => $top]);

        $this->assertTrue($messages->recount_thread($top));

        $row = $this->db->select('SELECT reply_count, last_reply_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $top], true);
        $this->assertSame(1, (int) $row['reply_count']);
        $this->assertSame(
            $this->db->select('SELECT created_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $kept], true)['created_at'],
            $row['last_reply_at']
        );
    }

    /** A parent id of 0 (no parent at all) is a harmless no-op. */
    public function testRecountThreadWithNoParentIsANoOp(): void
    {
        $this->assertTrue($this->messages()->recount_thread(0));
    }

    public function testAReplyToAReplyIsRefused(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $top = $messages->send($room, 'top')['id'];
        $reply = $messages->send($room, 'reply', $top)['id'];

        $result = $messages->send($room, 'nested', $reply);

        $this->assertFalse($result['ok']);
        $this->assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_messages WHERE parent_id = :p', ['p' => $top], true)['n']);
    }

    public function testAReplyToAnotherConversationsMessageIsRefused(): void
    {
        $a = $this->room('A');
        $b = $this->room('B');
        $messages = $this->messages();
        $top = $messages->send($a, 'top')['id'];

        $this->assertFalse($messages->send($b, 'sneaky', $top)['ok']);
    }

    public function testTwentySendsPassAndTheTwentyFirstIsTooFast(): void
    {
        $room = $this->room();
        $messages = $this->messages();

        for ($i = 1; $i <= Messages::FLOOD_LIMIT; $i++) {
            $this->assertTrue($messages->send($room, "m$i")['ok'], "send $i");
        }
        $result = $messages->send($room, 'one too many');

        $this->assertFalse($result['ok']);
        $this->assertSame("You're sending messages too fast — wait a moment", $result['message']);

        $this->flood->time += Messages::FLOOD_WINDOW + 1;
        $this->assertTrue($messages->send($room, 'later')['ok']);
    }

    public function testAMutedUserIsRefused(): void
    {
        $room = $this->room();
        $this->mute(42);

        $result = $this->messages()->send($room, 'let me speak');

        $this->assertFalse($result['ok']);
        $this->assertSame("You've been muted", $result['message']);
    }

    public function testARoomIWithoutPostRolesIsRefusedByName(): void
    {
        $room = $this->room('Announcements', '', '77');

        $result = $this->messages()->send($room, 'hi');

        $this->assertSame("You can't post in this room", $result['message']);
    }

    public function testABlockedDmIsRefusedByName(): void
    {
        $this->anyoneMayDm();
        $dm = $this->conversations()->start_direct([43])['id'];
        $this->block(43, 42);

        $this->assertSame("You can't message this person", $this->messages()->send($dm, 'hi')['message']);
    }

    public function testBodyLengthLimits(): void
    {
        $room = $this->room();
        $messages = $this->messages();

        $this->assertFalse($messages->send($room, str_repeat('é', Messages::MAX_BODY + 1))['ok']);
        $this->assertTrue($messages->send($room, str_repeat('é', Messages::MAX_BODY))['ok']);
        $this->assertFalse($messages->send($room, "  \n ")['ok']);
    }

    public function testAnEmptyBodyIsAllowedWithAnAttachment(): void
    {
        $room = $this->room();
        $this->db->insert(
            "INSERT INTO chat_attachments (message_id, conversation_id, user_id, stored_name, original_name, mime, size, created_at)
             VALUES (0, :c, 42, :s, 'x', 'image/png', 10, :now)",
            ['c' => $room, 's' => bin2hex(random_bytes(16)), 'now' => date('Y-m-d H:i:s')]
        );
        $attachment = (int) $this->db->pdo->lastInsertId();

        $result = $this->messages()->send($room, '', 0, [$attachment]);

        $this->assertTrue($result['ok']);
        $row = $this->db->select('SELECT message_id FROM chat_attachments WHERE chat_attachments_id = :a', ['a' => $attachment], true);
        $this->assertSame($result['id'], (int) $row['message_id']);
    }

    public function testSomeoneElsesAttachmentIsNotLinked(): void
    {
        $room = $this->room();
        $this->db->insert(
            "INSERT INTO chat_attachments (message_id, conversation_id, user_id, stored_name, original_name, mime, size, created_at)
             VALUES (0, :c, 43, :s, 'x', 'image/png', 10, :now)",
            ['c' => $room, 's' => bin2hex(random_bytes(16)), 'now' => date('Y-m-d H:i:s')]
        );
        $attachment = (int) $this->db->pdo->lastInsertId();

        $this->assertFalse($this->messages()->send($room, '', 0, [$attachment])['ok']);
        $this->messages()->send($room, 'with text', 0, [$attachment]);

        $row = $this->db->select('SELECT message_id FROM chat_attachments WHERE chat_attachments_id = :a', ['a' => $attachment], true);
        $this->assertSame(0, (int) $row['message_id']);
    }

    public function testTokensAreWrittenOncePerWord(): void
    {
        $room = $this->room();

        $id = $this->messages()->send($room, 'Buoy buoy BUOY data, data! ok')['id'];

        $rows = $this->db->select('SELECT token FROM chat_tokens WHERE message_id = :m', ['m' => $id]) ?: [];
        $this->assertCount(2, $rows);
        $expected = $this->sealer()->tokens('buoy data');
        $this->assertEqualsCanonicalizing($expected, array_column($rows, 'token'));
    }

    public function testMentionsAreFilteredToPeopleWhoCanRead(): void
    {
        // Ben holds role 7 and can read; Cleo does not
        $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (43, 7)', []);
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');

        $id = $this->messages()->send($room, 'hey @[Ben Franklin](user:43) and @[Cleo Patra](user:44) and @[Ben Franklin](user:43)')['id'];

        $rows = $this->db->select('SELECT user_id FROM chat_mentions WHERE message_id = :m', ['m' => $id]) ?: [];
        $this->assertSame([43], array_map('intval', array_column($rows, 'user_id')));
        $this->assertSame('hey @Ben Franklin and @Cleo Patra and @Ben Franklin', $this->messages()->message($id)['body']);
    }

    public function testABodyThatWontOpenPresentsAsUnreadable(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'hello')['id'];
        // sealed with some other server's key
        $foreign = \estuaries\Secrets::encrypt_with('hello', sodium_crypto_secretbox_keygen());
        $this->db->update('UPDATE chat_messages SET body = :b WHERE chat_messages_id = :id', ['b' => $foreign, 'id' => $id]);

        $this->assertSame(Presenter::UNREADABLE, $this->messages()->message($id)['body']);
        $this->assertSame("This message can't be read on this server", Presenter::UNREADABLE);
    }

    public function testPresentedShape(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'hello')['id'];

        $m = $this->messages()->message($id);

        $this->assertSame($id, $m['id']);
        $this->assertSame(42, $m['user_id']);
        $this->assertSame('Ada Lovelace', $m['name']);
        $this->assertFalse($m['deleted']);
        $this->assertFalse($m['edited']);
        $this->assertSame(0, $m['parent_id']);
        $this->assertSame([], $m['reactions']);
        $this->assertSame([], $m['attachments']);
        $this->assertSame([], $m['mention_ids']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $m['created']));
    }

    public function testADeletedMessagePresentsBlank(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'oops')['id'];
        $this->db->update('UPDATE chat_messages SET deleted_at = :now WHERE chat_messages_id = :id', ['now' => date('Y-m-d H:i:s'), 'id' => $id]);

        $m = $this->messages()->message($id);

        $this->assertTrue($m['deleted']);
        $this->assertSame('', $m['body']);
    }

    public function testChangesReturnsNewIdsAndRowsChangedSince(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $old = $messages->send($room, 'old')['id'];
        $quiet = $messages->send($room, 'quiet')['id'];
        $past = date('Y-m-d H:i:s', time() - 3600);
        $this->db->update('UPDATE chat_messages SET changed_at = :t', ['t' => $past]);

        $since = date('Y-m-d H:i:s', time() - 60);
        $new = $messages->send($room, 'new')['id'];
        $messages->send($room, 'reply bumps the parent', $old);

        $changes = $messages->changes($room, $new - 1, $since);

        $ids = array_column($changes['messages'], 'id');
        $this->assertContains($new, $ids);
        $this->assertContains($old, $ids, 'the parent changed (reply_count)');
        $this->assertNotContains($quiet, $ids);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $changes['server_time']);
    }

    public function testSomeoneWhoCannotReadGetsNothing(): void
    {
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $id = $this->messages()->send($room, 'staff only')['id'];

        $this->actAs(44, [3]);
        $messages = $this->messages();

        $this->assertSame([], $messages->history($room));
        $this->assertSame([], $messages->changes($room, 0, '')['messages']);
        $this->assertNull($messages->message($id));
        $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $messages->send($room, 'let me in')['message']);
    }

    public function testAMentionShowsTheRealNameNotWhatWasTyped(): void
    {
        $room = $this->room();

        $id = $this->messages()->send($room, 'ask @[Fake Name](user:44)')['id'];

        $m = $this->messages()->message($id);
        $this->assertSame('ask @Cleo Patra', $m['body']);
        // the client's composer re-seeds its name -> id map from this, so it
        // can put the token back together if the message is later edited
        $this->assertSame(['Cleo Patra' => 44], $m['mention_ids']);
        // indexed as shown, so a search for the typed label finds nothing
        $tokens = array_column($this->db->select('SELECT token FROM chat_tokens WHERE message_id = :m', ['m' => $id]) ?: [], 'token');
        $this->assertContains($this->sealer()->tokens('cleo')[0], $tokens);
        $this->assertNotContains($this->sealer()->tokens('fake')[0], $tokens);
    }

    public function testAFullPollAnswersTheSameSinceSoNothingIsSkipped(): void
    {
        $room = $this->room();
        $now = date('Y-m-d H:i:s');
        for ($i = 0; $i < Messages::MAX_CHANGES + 1; $i++) {
            $this->db->insert(
                "INSERT INTO chat_messages (conversation_id, user_id, body, created_at, changed_at) VALUES (:c, 42, 'x', :t, :t2)",
                ['c' => $room, 't' => $now, 't2' => $now]
            );
        }
        $since = date('Y-m-d H:i:s', time() - 60);

        $full = $this->messages()->changes($room, 0, $since);
        $this->assertCount(Messages::MAX_CHANGES, $full['messages']);
        $this->assertSame($since, $full['server_time']);

        $last = end($full['messages'])['id'];
        $rest = $this->messages()->changes($room, $last, $since);
        $this->assertNotSame($since, $rest['server_time'], 'a short page moves the clock on');
        $this->assertCount(1 + Messages::MAX_CHANGES, $rest['messages'], 'the last new one plus the 200 changed since');
        $this->assertFalse($rest['more']);

        // past the cap, the rows it already holds changed: reload, not re-ask
        $this->db->insert(
            "INSERT INTO chat_messages (conversation_id, user_id, body, created_at, changed_at) VALUES (:c, 42, 'x', :t, :t2)",
            ['c' => $room, 't' => $now, 't2' => $now]
        );
        $this->assertTrue($this->messages()->changes($room, $last + 2, $since)['more']);
    }

    public function testNoKeyIsASendErrorNotACrash(): void
    {
        $room = $this->room();
        // a truncated key file: Secrets::key() refuses it and answers null
        file_put_contents($this->scratch . '/config/' . \estuaries\Secrets::KEY_FILE, base64_encode('short'));
        \estuaries\Secrets::reset();

        $result = $this->messages()->send($room, 'hello');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('secrets key', $result['message']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_messages', [], true)['n']);
    }
}
