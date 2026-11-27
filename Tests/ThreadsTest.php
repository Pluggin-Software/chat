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
 * Threads (Task 12): ajax_thread (the parent plus a page of its replies),
 * the poll's thread_id/thread_after_id portion, and that replies stay out
 * of the main timeline while reply_count and last_reply_at on the parent
 * (Messages::send()/delete(), already built) are what the page reads.
 */
final class ThreadsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out, "{$method}() answered a non-string");
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    public function testAjaxThreadReturnsTheParentAndItsReplies(): void
    {
        $room   = $this->room();
        $top    = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $reply1 = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'first answer', 'parent_id' => $top])['message']['id'];
        $reply2 = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'second answer', 'parent_id' => $top])['message']['id'];

        $out = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => $top]);

        $this->assertTrue($out['ok']);
        $this->assertSame($top, $out['parent']['id']);
        $this->assertSame('question', $out['parent']['body']);
        $this->assertSame([$reply1, $reply2], array_column($out['replies'], 'id'));
        $this->assertFalse($out['has_earlier']);
        $this->assertNotEmpty($out['server_time']);
    }

    public function testAjaxThreadRefusesAParentThatIsItselfAReply(): void
    {
        $room  = $this->room();
        $top   = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $reply = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'an answer', 'parent_id' => $top])['message']['id'];

        $out = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => $reply]);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertFalse($out['ok']);
        $this->assertSame(Access::NOT_THERE, $out['message']);
    }

    public function testAjaxThreadRefusesAMissingMessage(): void
    {
        $room = $this->room();

        $out = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => 999999]);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertFalse($out['ok']);
        $this->assertSame(Access::NOT_THERE, $out['message']);
    }

    public function testAjaxThreadRefusesAConversationICannotRead(): void
    {
        $this->actAs(42, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $top    = $this->call('ajax_send', ['conversation_id' => $locked, 'body' => 'board only'])['message']['id'];

        $this->actAs(43, [3]); // no role 777: cannot read the room
        $out = $this->call('ajax_thread', ['conversation_id' => $locked, 'message_id' => $top]);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertFalse($out['ok']);
        $this->assertSame(Access::NOT_THERE, $out['message']);

        // and a message that is not there answers exactly the same
        $missing = $this->call('ajax_thread', ['conversation_id' => 999999, 'message_id' => 1]);
        $this->assertSame($out, $missing);
    }

    /** A message_id that names a real, top-level message of a DIFFERENT conversation is refused the same way. */
    public function testAjaxThreadRefusesAParentFromAnotherConversation(): void
    {
        $a   = $this->room('A');
        $b   = $this->room('B');
        $top = $this->call('ajax_send', ['conversation_id' => $a, 'body' => 'in A'])['message']['id'];

        $out = $this->call('ajax_thread', ['conversation_id' => $b, 'message_id' => $top]);

        $this->assertFalse($out['ok']);
        $this->assertSame(Access::NOT_THERE, $out['message']);
    }

    public function testAjaxThreadPagesBackwardWithBeforeId(): void
    {
        $room = $this->room();
        $top  = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $ids  = [];
        for ($i = 1; $i <= Messages::PAGE + 3; $i++) {
            $this->flood->time += 10;
            $ids[] = $this->call('ajax_send', ['conversation_id' => $room, 'body' => "reply $i", 'parent_id' => $top])['message']['id'];
        }

        $first = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => $top]);
        $this->assertCount(Messages::PAGE, $first['replies']);
        $this->assertTrue($first['has_earlier']);
        $this->assertSame(array_slice($ids, 3), array_column($first['replies'], 'id'));

        $earlier = $this->call('ajax_thread', [
            'conversation_id' => $room, 'message_id' => $top, 'before_id' => $first['replies'][0]['id'],
        ]);
        $this->assertSame(array_slice($ids, 0, 3), array_column($earlier['replies'], 'id'));
        $this->assertFalse($earlier['has_earlier']);
    }

    public function testRepliesNeverAppearInTheMainTimelineOrItsHistoryPage(): void
    {
        $room = $this->room();
        $top   = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $reply = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'an answer', 'parent_id' => $top])['message']['id'];

        $opened = $this->call('ajax_open', ['conversation_id' => $room]);
        $this->assertSame([$top], array_column($opened['messages'], 'id'));

        $history = $this->call('ajax_history', ['conversation_id' => $room, 'before_id' => $top + 1]);
        $this->assertNotContains($reply, array_column($history['messages'], 'id'));
    }

    public function testReplyCountAndLastReplyAtAreMaintainedOnSendAndDecrementedOnDelete(): void
    {
        $room = $this->room();
        $top  = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];

        $sent  = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'an answer', 'parent_id' => $top]);
        $reply = $sent['message']['id'];

        $parent = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => $top])['parent'];
        $this->assertSame(1, $parent['reply_count']);
        $this->assertNotNull($parent['last_reply_at']);

        $this->call('ajax_delete', ['message_id' => $reply]);

        $after = $this->call('ajax_thread', ['conversation_id' => $room, 'message_id' => $top])['parent'];
        $this->assertSame(0, $after['reply_count']);
    }

    public function testThePollsThreadPortionReturnsNewReplies(): void
    {
        $room = $this->room();
        $top  = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'an answer', 'parent_id' => $top]);

        $poll = $this->call('ajax_poll', [
            'conversation_id' => $room, 'after_id' => $top, 'since' => '',
            'thread_id' => $top, 'thread_after_id' => 0,
        ]);

        $this->assertArrayHasKey('thread', $poll);
        $this->assertSame(['an answer'], array_column($poll['thread']['messages'], 'body'));
        $this->assertSame([], $poll['thread']['changed']);
        $this->assertFalse($poll['thread']['more']);
        // the main portion still carries every row id-wise (the client keeps replies out of the DOM itself)
        $this->assertNotEmpty($poll['messages']);
    }

    public function testThePollsThreadPortionReportsChangedRepliesSinceGivenSince(): void
    {
        $room  = $this->room();
        $top   = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'question'])['message']['id'];
        $reply = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'an answer', 'parent_id' => $top])['message']['id'];
        $since = date('Y-m-d H:i:s', time() - 5);

        $this->call('ajax_react', ['message_id' => $reply, 'emoji' => '👍']);

        $poll = $this->call('ajax_poll', [
            'conversation_id' => $room, 'after_id' => $top, 'since' => $since,
            'thread_id' => $top, 'thread_after_id' => $reply,
        ]);

        $this->assertSame([$reply], array_column($poll['thread']['changed'], 'id'));
        $this->assertSame([], $poll['thread']['messages']);
    }

    public function testThePollOmitsTheThreadKeyWhenNoThreadIsOpen(): void
    {
        $room = $this->room();
        $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'hi']);

        $poll = $this->call('ajax_poll', ['conversation_id' => $room, 'after_id' => 0, 'since' => '']);

        $this->assertArrayNotHasKey('thread', $poll);
    }

    public function testReplyingInAThreadOfAConversationICannotReadIsRefused(): void
    {
        $this->actAs(42, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $top    = $this->call('ajax_send', ['conversation_id' => $locked, 'body' => 'board only'])['message']['id'];

        $this->actAs(43, [3]); // no role 777: cannot read the room
        $out = $this->call('ajax_send', ['conversation_id' => $locked, 'body' => 'sneaking in', 'parent_id' => $top]);

        $this->assertFalse($out['ok']);
        $this->assertSame(Access::NOT_THERE, $out['message']);
        $this->assertSame(
            0,
            (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_messages WHERE parent_id = :p', ['p' => $top], true)['n']
        );
    }
}
