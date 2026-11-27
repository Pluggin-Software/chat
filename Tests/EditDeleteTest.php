<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Messages::edit() and delete(): author-only rules, re-sealing and
 * re-tokening an edit, newly-added mentions notifying (and existing ones
 * staying quiet), and a delete clearing a message's body, tokens, mentions,
 * reactions and attachments, decrementing its parent's reply_count when it
 * was a thread reply.
 */
final class EditDeleteTest extends TestCase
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

    // --- edit -----------------------------------------------------------

    public function testTheAuthorCanEditTheirOwnMessage(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'the buoy reading')['id'];

        $result = $messages->edit($id, 'the corrected buoy reading');

        $this->assertTrue($result['ok']);
        $this->assertSame('the corrected buoy reading', $messages->message($id)['body']);
        $this->assertTrue($messages->message($id)['edited']);
    }

    public function testSomeoneElseCannotEditIt(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'original')['id'];

        $this->actAs(43, [3]);
        $result = $this->messages()->edit($id, 'hijacked');

        $this->assertFalse($result['ok']);
        $this->assertSame('You can only edit your own messages', $result['message']);
        $this->assertSame('original', $this->messages()->message($id)['body']);
    }

    public function testEditSetsEditedAtAndBumpsChangedAt(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'one')['id'];
        $this->db->update('UPDATE chat_messages SET changed_at = :t WHERE chat_messages_id = :id',
            ['t' => date('Y-m-d H:i:s', time() - 3600), 'id' => $id]);

        $messages->edit($id, 'two');

        $row = $this->db->select('SELECT edited_at, changed_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $id], true);
        $this->assertNotNull($row['edited_at']);
        $this->assertGreaterThan(time() - 5, strtotime($row['changed_at']));
    }

    public function testEditReplacesTokens(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'the alpha reading')['id'];

        $messages->edit($id, 'the beta reading');

        $tokens = array_column($this->db->select('SELECT token FROM chat_tokens WHERE message_id = :m', ['m' => $id]) ?: [], 'token');
        $this->assertNotContains($this->sealer()->tokens('alpha')[0], $tokens);
        $this->assertContains($this->sealer()->tokens('beta')[0], $tokens);
    }

    public function testEditToAnEmptyBodyIsRefusedSoAPersonDeletesInstead(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'keep me')['id'];

        $result = $messages->edit($id, "   \n ");

        $this->assertFalse($result['ok']);
        $this->assertSame('Delete this message instead of emptying it', $result['message']);
        $this->assertSame('keep me', $messages->message($id)['body']);
    }

    public function testEditBodyLengthLimitMatchesSend(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'short')['id'];

        $this->assertFalse($messages->edit($id, str_repeat('é', Messages::MAX_BODY + 1))['ok']);
        $this->assertTrue($messages->edit($id, str_repeat('é', Messages::MAX_BODY))['ok']);
    }

    public function testEditingAnAlreadyDeletedMessageIsRefused(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'gone soon')['id'];
        $messages->delete($id);

        $result = $messages->edit($id, 'bring it back');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testEditingAMessageInAConversationICannotReadIsRefused(): void
    {
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $id = $this->messages()->send($room, 'staff only')['id'];

        $this->actAs(42, [3]); // the 7 role goes away
        $result = $this->messages()->edit($id, 'changed');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    /** An edit is a post: whatever refuses a new message refuses an edit, in the same words. */
    public function testAMutedAuthorCannotEdit(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'before the mute')['id'];
        $this->mute(42);

        $result = $this->messages()->edit($id, 'after the mute');

        $this->assertFalse($result['ok']);
        $this->assertSame("You've been muted", $result['message']);
        $this->assertSame('before the mute', $this->messages()->message($id)['body']);
    }

    public function testAnEditInAnArchivedRoomIsRefused(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'before the archive')['id'];
        $this->db->update('UPDATE chat_conversations SET archived_at = :t WHERE chat_conversations_id = :c',
            ['t' => date('Y-m-d H:i:s'), 'c' => $room]);

        $result = $this->messages()->edit($id, 'after the archive');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't post in this room", $result['message']);
        $this->assertSame('before the archive', $this->messages()->message($id)['body']);
    }

    public function testAnEditInABlockedDmIsRefused(): void
    {
        $this->anyoneMayDm();
        $dm = $this->conversations()->start_direct([43])['id'];
        $id = $this->messages()->send($dm, 'before the block')['id'];
        $this->block(43, 42);

        $result = $this->messages()->edit($id, 'after the block');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't message this person", $result['message']);
        $this->assertSame('before the block', $this->messages()->message($id)['body']);
    }

    public function testTheAuthorCheckComesBeforeThePostCheck(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'mine')['id'];
        $this->mute(43);

        $this->actAs(43, [3]);
        $result = $this->messages()->edit($id, 'theirs');

        $this->assertSame('You can only edit your own messages', $result['message']);
    }

    public function testEditNotifiesOnlyTheNewlyAddedMention(): void
    {
        $this->anyoneMayDm();
        $group = $this->conversations()->start_direct([43, 44])['id'];
        $messages = $this->messages();
        $id = $messages->send($group, 'hello all')['id'];
        $this->assertEqualsCanonicalizing([43, 44], $this->bells->recipients(), 'the send itself rings every other member');
        $this->bells->added = [];

        $messages->edit($id, 'hello all, especially @[Ben Franklin](user:43)');

        $this->assertSame([43], $this->bells->recipients(), 'editing is not sending again: only the new mention rings');
    }

    public function testEditDoesNotReNotifyAMentionThatWasAlreadyThere(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'hi @[Ben Franklin](user:43)')['id'];
        $this->bells->added = [];

        $messages->edit($id, 'hi there @[Ben Franklin](user:43), still here');

        $this->assertSame([], $this->bells->added);
    }

    /**
     * The server contract chat.js's client-side mention tokenizer relies
     * on: an edit that posts the SAME mention back as a full
     * "@[Name](user:id)" token (not just the bare rendered "@Name" the
     * composer shows) keeps the mention row and rings no new bell, exactly
     * as a first-time edit of a plain, unmentioned message would.
     */
    public function testEditPostingTheTokenFormKeepsTheMentionAndRingsNoNewBell(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'hi @[Ben Franklin](user:43)')['id'];
        $this->assertSame([43], array_map('intval', array_column(
            $this->db->select('SELECT user_id FROM chat_mentions WHERE message_id = :m', ['m' => $id]) ?: [],
            'user_id'
        )));
        $this->bells->added = [];

        $result = $messages->edit($id, 'hi there @[Ben Franklin](user:43), still here');

        $this->assertTrue($result['ok']);
        $this->assertSame([43], array_map('intval', array_column(
            $this->db->select('SELECT user_id FROM chat_mentions WHERE message_id = :m', ['m' => $id]) ?: [],
            'user_id'
        )), 'the mention row survives the edit');
        $this->assertSame('hi there @Ben Franklin, still here', $messages->message($id)['body']);
        $this->assertSame([], $this->bells->added, 'the mention was already there, so no new bell');
    }

    // --- delete -----------------------------------------------------------

    public function testTheAuthorCanDeleteTheirOwnMessage(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'oops')['id'];

        $result = $messages->delete($id);

        $this->assertTrue($result['ok']);
        $m = $messages->message($id);
        $this->assertTrue($m['deleted']);
        $this->assertSame('', $m['body']);
    }

    public function testAnOrdinaryMemberCannotDeleteSomeoneElsesMessage(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'stays')['id'];

        $this->actAs(43, [3]);
        $result = $this->messages()->delete($id);

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't delete this message", $result['message']);
        $this->assertFalse($this->messages()->message($id)['deleted']);
    }

    public function testARoomAdminCanDeleteAnothersMessage(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'off topic')['id'];
        $this->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, joined_at) VALUES (:c, 43, :role, :now)',
            ['c' => $room, 'role' => 'admin', 'now' => date('Y-m-d H:i:s')]
        );

        $this->actAs(43, [3]);
        $result = $this->messages()->delete($id);

        $this->assertTrue($result['ok']);
        $this->assertTrue($this->messages()->message($id)['deleted']);
    }

    public function testAChatAdminCanDeleteAnyonesMessage(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'off topic')['id'];

        $this->actAs(900, [900]); // '[Chat] Admin' role id, from setUpChat()'s module_config
        $result = $this->messages()->delete($id);

        $this->assertTrue($result['ok']);
    }

    public function testDeleteClearsBodyTokensMentionsReactionsAndAttachmentRows(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'the alpha buoy @[Ben Franklin](user:43)')['id'];
        $this->db->insert(
            'INSERT INTO chat_reactions (message_id, user_id, emoji, created_at) VALUES (:m, 43, \'👍\', :now)',
            ['m' => $id, 'now' => date('Y-m-d H:i:s')]
        );
        $this->db->insert(
            "INSERT INTO chat_attachments (message_id, conversation_id, user_id, stored_name, original_name, mime, size, created_at)
             VALUES (:m, :c, 42, :s, 'x', 'image/png', 10, :now)",
            ['m' => $id, 'c' => $room, 's' => bin2hex(random_bytes(16)), 'now' => date('Y-m-d H:i:s')]
        );

        $result = $messages->delete($id);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_tokens WHERE message_id = :m', ['m' => $id], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_mentions WHERE message_id = :m', ['m' => $id], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reactions WHERE message_id = :m', ['m' => $id], true)['n']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_attachments WHERE message_id = :m', ['m' => $id], true)['n']);
        $row = $this->db->select('SELECT body, reaction_counts FROM chat_messages WHERE chat_messages_id = :id', ['id' => $id], true);
        $this->assertSame('', $row['body']);
        $this->assertNull($row['reaction_counts']);
    }

    public function testDeletingAThreadReplyDecrementsTheParentsReplyCountAndBumpsItsChangedAt(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $top = $messages->send($room, 'question')['id'];
        $reply = $messages->send($room, 'an answer', $top)['id'];
        $this->assertSame(1, $messages->message($top)['reply_count']);
        $this->db->update('UPDATE chat_messages SET changed_at = :t WHERE chat_messages_id = :id',
            ['t' => date('Y-m-d H:i:s', time() - 3600), 'id' => $top]);

        $messages->delete($reply);

        $this->assertSame(0, $messages->message($top)['reply_count']);
        $row = $this->db->select('SELECT changed_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $top], true);
        $this->assertGreaterThan(time() - 5, strtotime($row['changed_at']));
    }

    public function testDeletingAnAlreadyDeletedMessageIsRefused(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'once')['id'];
        $messages->delete($id);

        $result = $messages->delete($id);

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testDeletingAMessageInAConversationICannotReadIsRefused(): void
    {
        $this->actAs(44, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $id = $this->messages()->send($room, 'staff only')['id'];

        $this->actAs(42, [3]);
        $result = $this->messages()->delete($id);

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    // --- the poll picks up an edit -----------------------------------------

    public function testAPollAfterAnEditReturnsTheMessageInChanged(): void
    {
        $room = $this->room();
        $messages = $this->messages();
        $id = $messages->send($room, 'original')['id'];
        $since = date('Y-m-d H:i:s', time() - 60);
        $this->db->update('UPDATE chat_messages SET changed_at = :t WHERE chat_messages_id = :id',
            ['t' => date('Y-m-d H:i:s', time() - 3600), 'id' => $id]);

        $messages->edit($id, 'corrected');

        $changes = $messages->changes($room, $id, $since);
        $this->assertSame([$id], array_column($changes['messages'], 'id'));
        $this->assertSame('corrected', $changes['messages'][0]['body']);
        $this->assertTrue($changes['messages'][0]['edited']);
    }
}
