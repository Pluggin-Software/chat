<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * The page's AJAX handlers end to end over SQLite: what each answers, and
 * that a conversation the caller cannot read gives nothing away.
 */
final class EndpointsTest extends TestCase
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
        $this->user(44, 'Cleo', 'Patra');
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

    public function testASentMessageComesBackOpenedFromThePoll(): void
    {
        $room = $this->room();

        $sent = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'the buoy is back']);
        $this->assertTrue($sent['ok']);
        $this->assertSame('the buoy is back', $sent['message']['body']);

        $poll = $this->call('ajax_poll', ['conversation_id' => $room, 'after_id' => 0, 'since' => '']);

        $this->assertTrue($poll['ok']);
        $this->assertSame(['the buoy is back'], array_column($poll['messages'], 'body'));
        $this->assertSame([], $poll['changed']);
        $this->assertFalse($poll['more']);
        $this->assertNotEmpty($poll['server_time']);
        $this->assertSame([$room], array_column($poll['list'], 'id'));
    }

    public function testThePollSplitsNewMessagesFromChangedOnes(): void
    {
        $room  = $this->room();
        $first = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'one'])['message']['id'];
        $since = date('Y-m-d H:i:s', time() - 5);
        $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'a reply', 'parent_id' => $first]);

        $poll = $this->call('ajax_poll', ['conversation_id' => $room, 'after_id' => $first, 'since' => $since]);

        $this->assertSame(['a reply'], array_column($poll['messages'], 'body'));
        $this->assertSame([$first], array_column($poll['changed'], 'id'));
        $this->assertSame(1, $poll['changed'][0]['reply_count']);
    }

    public function testAPollForAConversationICannotReadIsRefusedAndShowsNothing(): void
    {
        $locked = $this->room('Board', '777', '777');
        $this->actAs(43, [3, 777]);
        $this->call('ajax_send', ['conversation_id' => $locked, 'body' => 'board only']);
        $this->actAs(42, [3]);

        $poll = $this->call('ajax_poll', ['conversation_id' => $locked, 'after_id' => 0, 'since' => '']);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertFalse($poll['ok']);
        $this->assertSame(Access::NOT_THERE, $poll['message']);
        $this->assertArrayNotHasKey('messages', $poll);

        // and one that does not exist answers exactly the same
        $missing = $this->call('ajax_poll', ['conversation_id' => 99999, 'after_id' => 0]);
        $this->assertSame($poll, $missing);
    }

    public function testThePollWithNothingOpenStillCarriesTheList(): void
    {
        $room = $this->room('General');
        $this->actAs(43, [3]);
        $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'hello']);
        $this->actAs(42, [3]);

        $poll = $this->call('ajax_poll', ['conversation_id' => 0]);

        $this->assertTrue($poll['ok']);
        $this->assertSame([], $poll['messages']);
        $this->assertSame('General', $poll['list'][0]['name']);
    }

    public function testOpeningMarksReadAndClearsMyBells(): void
    {
        $this->anyoneMayDm();
        $dm = $this->call('ajax_start', ['user_ids' => [43]])['conversation_id'];
        $this->actAs(43, [3]);
        $this->call('ajax_send', ['conversation_id' => $dm, 'body' => 'one']);
        $this->call('ajax_send', ['conversation_id' => $dm, 'body' => 'two']);
        $this->actAs(42, [3]);
        $this->assertSame(2, $this->call('ajax_bootstrap')['list'][0]['unread']);
        $this->bells->read_tokens = [];

        $open = $this->call('ajax_open', ['conversation_id' => $dm]);

        $this->assertTrue($open['ok']);
        $this->assertSame('Ben Franklin', $open['conversation']['name']);
        $this->assertTrue($open['conversation']['can_post']);
        $this->assertSame(['one', 'two'], array_column($open['messages'], 'body'));
        $this->assertFalse($open['has_earlier']);
        $this->assertSame(0, $open['list'][0]['unread']);
        $this->assertContains(Notifier::token($dm, 42), $this->bells->read_tokens);
        $this->assertSame('/chat/m~/c/' . $dm, $open['conversation']['link']);
    }

    public function testOpeningARoomILeftPutsItBackOnMyList(): void
    {
        $room = $this->room('Lab');
        $this->call('ajax_leave', ['conversation_id' => $room]);
        $this->assertSame([], $this->call('ajax_bootstrap')['list']);
        $this->assertSame(['Lab'], array_column($this->call('ajax_browse_rooms')['rooms'], 'name'));

        $open = $this->call('ajax_open', ['conversation_id' => $room]);

        $this->assertTrue($open['ok']);
        $this->assertSame(['Lab'], array_column($open['list'], 'name'));
    }

    public function testRejoinBringsARoomBack(): void
    {
        $room = $this->room('Lab');
        $this->call('ajax_leave', ['conversation_id' => $room]);

        $back = $this->call('ajax_rejoin', ['conversation_id' => $room]);

        $this->assertTrue($back['ok']);
        $this->assertSame(['Lab'], array_column($back['list'], 'name'));
        $this->assertSame([], $this->call('ajax_browse_rooms')['rooms']);
    }

    public function testOpeningAConversationICannotReadIsRefused(): void
    {
        $locked = $this->room('Board', '777', '777');

        $open = $this->call('ajax_open', ['conversation_id' => $locked]);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(['ok' => false, 'message' => Access::NOT_THERE], $open);
    }

    public function testHistoryPagesBackwards(): void
    {
        $room = $this->room();
        $ids  = [];
        foreach (['a', 'b', 'c'] as $body) {
            $ids[] = $this->call('ajax_send', ['conversation_id' => $room, 'body' => $body])['message']['id'];
        }

        $page = $this->call('ajax_history', ['conversation_id' => $room, 'before_id' => $ids[2]]);

        $this->assertSame(['a', 'b'], array_column($page['messages'], 'body'));
        $this->assertFalse($page['has_earlier']);
    }

    public function testAMessageSaysWhoItMentionsByTheirRealName(): void
    {
        $room = $this->room();

        $sent = $this->call('ajax_send', ['conversation_id' => $room, 'body' => '@[anything](user:43) look']);

        $this->assertSame('@Ben Franklin look', $sent['message']['body']);
        $this->assertSame(['Ben Franklin'], $sent['message']['mentions']);
    }

    public function testARefusedSendSaysWhy(): void
    {
        $room = $this->room();

        $out = $this->call('ajax_send', ['conversation_id' => $room, 'body' => '   ']);

        $this->assertSame(400, $this->chat->response_status);
        $this->assertSame(['ok' => false, 'message' => 'Write a message first'], $out);
    }

    public function testSendingTooFastIsRefusedInPlainWords(): void
    {
        $room = $this->room();
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->call('ajax_send', ['conversation_id' => $room, 'body' => "m{$i}"])['ok']);
        }

        $out = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'one more']);

        $this->assertFalse($out['ok']);
        $this->assertSame("You're sending messages too fast — wait a moment", $out['message']);
    }

    public function testReactingToggleAndTheMessageCarriesBothInAPoll(): void
    {
        $room = $this->room();
        $id   = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'the buoy reading'])['message']['id'];

        $on = $this->call('ajax_react', ['message_id' => $id, 'emoji' => '👍']);
        $this->assertTrue($on['ok']);
        $this->assertSame(['👍' => 1], $on['counts']);
        $this->assertSame(['👍'], $on['mine']);

        $poll = $this->call('ajax_poll', ['conversation_id' => $room, 'after_id' => $id, 'since' => date('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame(['👍' => 1], $poll['changed'][0]['reactions']);
        $this->assertSame(['👍'], $poll['changed'][0]['my_reactions']);

        $off = $this->call('ajax_react', ['message_id' => $id, 'emoji' => '👍']);
        $this->assertTrue($off['ok']);
        $this->assertSame([], $off['counts']);
        $this->assertSame([], $off['mine']);
    }

    public function testReactingWithAnEmojiOutsideTheAllowedSetIsRefused(): void
    {
        $room = $this->room();
        $id   = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'the buoy reading'])['message']['id'];

        $out = $this->call('ajax_react', ['message_id' => $id, 'emoji' => '🚀']);

        $this->assertSame(400, $this->chat->response_status);
        $this->assertSame(['ok' => false, 'message' => "That reaction isn't available"], $out);
    }

    public function testPeopleFollowsTheSharedRoomRule(): void
    {
        // the default rule: only people I share a room with. The one room is
        // the board's; Ben is on it, Cleo is not, and Bea's account is closed.
        $this->actAs(42, [3, 777]);
        $this->room('Board', '777', '777');
        $this->user(45, 'Bea', 'Closed');
        $this->db->update('UPDATE user_registry SET active = 0 WHERE user_id = 45');
        foreach ([43, 45] as $uid) {
            $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:u, 777)', ['u' => $uid]);
        }

        $people = $this->call('ajax_people', ['q' => 'e'])['people'];

        $this->assertSame([['id' => 43, 'name' => 'Ben Franklin']], $people);
    }

    public function testPeopleLeavesOutAnyoneBlockedEitherWay(): void
    {
        $this->anyoneMayDm();
        $this->user(45, 'Dan', 'Brown');
        $this->block(43, 42);   // Ben blocked me
        $this->block(42, 44);   // I blocked Cleo

        $names = array_column($this->call('ajax_people', ['q' => 'a'])['people'], 'name');

        $this->assertSame(['Dan Brown'], $names);
    }

    public function testPeopleMatchesFirstAndLastNameTogetherAndNeverMe(): void
    {
        $this->anyoneMayDm();

        $this->assertSame([43], array_column($this->call('ajax_people', ['q' => 'ben frank'])['people'], 'id'));
        $this->assertSame([], $this->call('ajax_people', ['q' => 'ada'])['people']);
        $this->assertSame([], $this->call('ajax_people', ['q' => '  '])['people']);
    }

    public function testStartingAGroupAndLeavingIt(): void
    {
        $this->anyoneMayDm();

        $start = $this->call('ajax_start', ['user_ids' => [43, 44]]);
        $this->assertTrue($start['ok']);
        $this->assertSame('Ben Franklin, Cleo Patra', $start['list'][0]['name']);
        $this->assertSame('group', $start['list'][0]['kind']);

        $left = $this->call('ajax_leave', ['conversation_id' => $start['conversation_id']]);
        $this->assertTrue($left['ok']);
        $this->assertSame([], $left['list']);
    }

    public function testStartingWithSomeoneIMayNotMessageIsRefused(): void
    {
        // shared-room rule, and no room at all
        $out = $this->call('ajax_start', ['user_ids' => [43]]);

        $this->assertSame(400, $this->chat->response_status);
        $this->assertSame("Someone you picked can't be messaged", $out['message']);
    }

    public function testMutingAConversation(): void
    {
        $room = $this->room();

        $out = $this->call('ajax_mute_conversation', ['conversation_id' => $room, 'muted' => '1']);

        $this->assertTrue($out['muted']);
        $this->assertTrue($out['list'][0]['muted']);
        $this->assertFalse($this->call('ajax_mute_conversation', ['conversation_id' => $room, 'muted' => '0'])['list'][0]['muted']);
    }

    public function testMarkReadMovesMyPosition(): void
    {
        $room = $this->room();
        $this->call('ajax_mute_conversation', ['conversation_id' => $room, 'muted' => '0']);   // makes my row, read up to the (empty) room's newest
        $this->actAs(43, [3]);
        $id = $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'new'])['message']['id'];
        $this->actAs(42, [3]);
        $this->assertSame(1, $this->call('ajax_bootstrap')['list'][0]['unread']);

        $this->assertTrue($this->call('ajax_mark_read', ['conversation_id' => $room, 'up_to_id' => $id])['ok']);

        $this->assertSame(0, $this->call('ajax_bootstrap')['list'][0]['unread']);
    }

    /**
     * The page polls every few seconds per open tab, so a poll costs the
     * same number of queries with one room as with five (and with a room
     * I was removed from among them).
     */
    public function testAPollCostsTheSameQueriesHoweverManyRooms(): void
    {
        $open = $this->room('Open');
        $this->call('ajax_send', ['conversation_id' => $open, 'body' => 'hi']);
        $count = function () use ($open): int {
            $before = $_SESSION['db_hits'];
            $this->call('ajax_poll', ['conversation_id' => $open, 'after_id' => 0, 'since' => date('Y-m-d H:i:s')]);

            return $_SESSION['db_hits'] - $before;
        };
        // the first read of core Settings (who's online asks whether presence
        // is on) is paid once a request, not once a poll
        $count();
        $one = $count();

        foreach (['B', 'C', 'D', 'E'] as $name) {
            $this->room($name);
        }
        $gone = $this->room('Gone');
        $this->db->insert(
            "INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, joined_at, removed_at)
             VALUES (:c, 42, 'member', 0, 0, 0, :now, :now2)",
            ['c' => $gone, 'now' => date('Y-m-d H:i:s'), 'now2' => date('Y-m-d H:i:s')]
        );

        $poll = $this->call('ajax_poll', ['conversation_id' => $open, 'after_id' => 0]);
        $this->assertSame(['B', 'C', 'D', 'E', 'Open'], array_column($poll['list'], 'name'));
        $this->assertSame($one, $count());
    }

    public function testTheListNamesEveryDirectConversationInAFixedNumberOfQueries(): void
    {
        $this->anyoneMayDm();
        $this->user(45, 'Dan', 'Brown');
        $this->call('ajax_start', ['user_ids' => [43]]);
        $count = function (): int {
            $before = $_SESSION['db_hits'];
            $this->call('ajax_bootstrap');

            return $_SESSION['db_hits'] - $before;
        };
        $one = $count();

        $this->call('ajax_start', ['user_ids' => [44]]);
        $this->call('ajax_start', ['user_ids' => [45]]);
        $this->call('ajax_start', ['user_ids' => [43, 44, 45]]);

        $this->assertSame($one, $count());
    }
}
