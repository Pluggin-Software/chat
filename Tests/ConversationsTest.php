<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Rooms, DMs and groups: who may create them, reusing a DM, the side list's
 * unread counts, the read position and its bells, and leaving.
 */
final class ConversationsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const ROOM_CREATOR = 901;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
        $this->user(45, 'Dan', 'Brown');
        $this->anyoneMayDm();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testRoomCreatorCreatesARoomAndAdministersIt(): void
    {
        $this->actAs(42, [3, self::ROOM_CREATOR]);

        $result = $this->conversations()->create_room('Water Quality', 'Buoys and data', [], []);

        $this->assertTrue($result['ok']);
        $row = $this->db->select('SELECT * FROM chat_conversations WHERE chat_conversations_id = :id', ['id' => $result['id']], true);
        $this->assertSame('room', $row['kind']);
        $this->assertSame('water-quality', $row['slug']);
        $member = $this->db->select('SELECT role FROM chat_members WHERE conversation_id = :c AND user_id = 42', ['c' => $result['id']], true);
        $this->assertSame('admin', $member['role']);
    }

    public function testSlugIsUniqueAcrossRoomsOfTheSameName(): void
    {
        $this->actAs(42, [3, self::ROOM_CREATOR]);

        $a = $this->conversations()->create_room('Lab', '', [], []);
        $b = $this->conversations()->create_room('Lab', '', [], []);

        $slugs = array_column($this->db->select('SELECT slug FROM chat_conversations ORDER BY chat_conversations_id') ?: [], 'slug');
        $this->assertTrue($a['ok'] && $b['ok']);
        $this->assertSame(['lab', 'lab-2'], $slugs);
    }

    public function testPlainUserCannotCreateARoom(): void
    {
        $result = $this->conversations()->create_room('Mine', '', [], []);

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['message']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_conversations', [], true)['n']);
    }

    public function testUpdateRoomArchivesAndRenames(): void
    {
        $this->actAs(42, [3, self::ROOM_CREATOR]);
        $id = $this->conversations()->create_room('Lab', '', [], [])['id'];

        $result = $this->conversations()->update_room($id, 'Lab Two', 'New topic', [7], [7], true);

        $this->assertTrue($result['ok']);
        $row = $this->db->select('SELECT * FROM chat_conversations WHERE chat_conversations_id = :id', ['id' => $id], true);
        $this->assertSame('Lab Two', $row['name']);
        $this->assertSame('7', $row['read_roles']);
        $this->assertNotNull($row['archived_at']);
    }

    public function testUpdateRoomRefusesSomeoneWhoDoesNotModerateIt(): void
    {
        $this->actAs(42, [3, self::ROOM_CREATOR]);
        $id = $this->conversations()->create_room('Lab', '', [], [])['id'];

        $this->actAs(43, [3]);
        $result = $this->conversations()->update_room($id, 'Hijacked', '', [], [], false);

        $this->assertFalse($result['ok']);
    }

    public function testStartDirectTwiceReturnsTheSameDm(): void
    {
        $first  = $this->conversations()->start_direct([43]);
        $second = $this->conversations()->start_direct([43]);

        $this->assertTrue($first['ok']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame('dm', $this->access()->conversation($first['id'])['kind']);

        // and the other person starting it lands in the same one
        $this->actAs(43, [3]);
        $this->assertSame($first['id'], $this->conversations()->start_direct([42])['id']);
    }

    public function testStartDirectWithThreeOthersMakesAGroup(): void
    {
        $result = $this->conversations()->start_direct([43, 44, 45]);

        $this->assertTrue($result['ok']);
        $this->assertSame('group', $this->access()->conversation($result['id'])['kind']);
        $members = $this->conversations()->members($result['id']);
        sort($members);
        $this->assertSame([42, 43, 44, 45], $members);
    }

    public function testGroupRefusedWhenOnePersonCannotBeMessagedNamingNobody(): void
    {
        $this->block(44, 42);

        $result = $this->conversations()->start_direct([43, 44]);

        $this->assertFalse($result['ok']);
        $this->assertSame("Someone you picked can't be messaged", $result['message']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_conversations', [], true)['n']);
    }

    public function testUnreadCountsExcludeMyOwnMessagesAndThreadReplies(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];
        $messages = $this->messages();
        $mine = $messages->send($dm, 'from me')['id'];

        $this->actAs(43, [3]);
        $messages = $this->messages();
        $messages->send($dm, 'one');
        $messages->send($dm, 'two');
        $messages->send($dm, 'a reply', $mine);

        $this->actAs(42, [3]);
        $list = $this->conversations()->list_for_me();

        $this->assertCount(1, $list);
        $this->assertSame(2, $list[0]['unread']);
    }

    /**
     * The page polls every few seconds, so the list costs the same number of
     * queries for one conversation as for five: unread is one grouped count,
     * not one COUNT per conversation.
     */
    public function testTheListCostsTheSameQueriesHoweverManyConversations(): void
    {
        $hits = function (): int {
            $before = $_SESSION['db_hits'];
            $this->conversations()->list_for_me();

            return $_SESSION['db_hits'] - $before;
        };

        $this->conversations()->start_direct([43]);
        $one = $hits();

        $this->conversations()->start_direct([44]);
        $this->conversations()->start_direct([45]);
        $this->conversations()->start_direct([43, 44]);
        $this->conversations()->start_direct([44, 45]);
        $this->assertCount(5, $this->conversations()->list_for_me());

        $this->assertSame($one, $hits());
    }

    public function testUnreadCountsEachConversationOnItsOwn(): void
    {
        $a = $this->conversations()->start_direct([43])['id'];
        $b = $this->conversations()->start_direct([44])['id'];

        $this->actAs(43, [3]);
        $this->messages()->send($a, 'one');
        $this->messages()->send($a, 'two');
        $this->actAs(44, [3]);
        $this->messages()->send($b, 'three');

        $this->actAs(42, [3]);
        $unread = [];
        foreach ($this->conversations()->list_for_me() as $row) {
            $unread[(int) $row['chat_conversations_id']] = $row['unread'];
        }

        $this->assertSame([$a => 2, $b => 1], [$a => $unread[$a], $b => $unread[$b]]);
    }

    public function testListPutsRoomsByNameThenDirectsNewestFirst(): void
    {
        $this->room('Zebra');
        $this->room('Apple');
        $older = $this->conversations()->start_direct([43])['id'];
        $newer = $this->conversations()->start_direct([44])['id'];
        $this->messages()->send($older, 'first');
        $this->messages()->send($newer, 'second');

        $list = $this->conversations()->list_for_me();

        $this->assertSame(['Apple', 'Zebra'], [$list[0]['name'], $list[1]['name']]);
        $this->assertSame([$newer, $older], [(int) $list[2]['chat_conversations_id'], (int) $list[3]['chat_conversations_id']]);
    }

    public function testMarkReadClearsUnreadAndMyBells(): void
    {
        $room = $this->room();
        $this->conversations()->mark_read($room, 0);
        $this->bells->read_tokens = [];
        $this->actAs(43, [3]);
        $last = $this->messages()->send($room, 'hello room')['id'];

        $this->actAs(42, [3]);
        $this->assertSame(1, $this->conversations()->list_for_me()[0]['unread']);

        $this->conversations()->mark_read($room, $last);

        $this->assertSame(0, $this->conversations()->list_for_me()[0]['unread']);
        $this->assertSame([Notifier::token($room, 42)], $this->bells->read_tokens);
    }

    public function testMarkReadNeverMovesBackward(): void
    {
        $room = $this->room();
        $this->actAs(43, [3]);
        $a = $this->messages()->send($room, 'a')['id'];
        $b = $this->messages()->send($room, 'b')['id'];

        $this->actAs(42, [3]);
        $this->conversations()->mark_read($room, $b);
        $this->conversations()->mark_read($room, $a);

        $row = $this->db->select('SELECT last_read_id FROM chat_members WHERE conversation_id = :c AND user_id = 42', ['c' => $room], true);
        $this->assertSame($b, (int) $row['last_read_id']);
    }

    public function testLeavingADmStopsItsMessagesReachingMe(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $left = $this->conversations()->leave($dm);
        $this->assertTrue($left['ok']);

        $this->actAs(43, [3]);
        $result = $this->messages()->send($dm, 'are you there?');
        $this->assertFalse($result['ok'], 'refused, never silently swallowed');
        $this->assertSame('This person left the conversation.', $result['message']);
        $this->assertNotContains(42, $this->bells->recipients());

        $this->actAs(42, [3]);
        $this->assertFalse($this->access()->can_read($this->access()->conversation($dm)));
        $this->assertSame([], $this->conversations()->list_for_me());
    }

    public function testStartingALeftDmAgainBringsBothBack(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];
        $this->conversations()->leave($dm);

        $this->actAs(43, [3]);
        $again = $this->conversations()->start_direct([42]);
        $this->assertSame($dm, $again['id']);

        $this->assertTrue($this->messages()->send($dm, 'welcome back')['ok']);
        $this->assertSame([42], $this->bells->recipients());
    }

    public function testALeftDmIsStillNamedForTheOtherPerson(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];
        $this->actAs(43, [3]);
        $this->conversations()->leave($dm);
        $this->actAs(42, [3]);

        $row = $this->conversations()->list_for_me()[0];

        $this->assertSame('Ben Franklin', (new \estuaries_modules\Chat\Presenter($this->core, $this->sealer(), $this->access()))->conversation($row)['name']);
    }

    public function testARoomINeverOpenedHasNothingUnreadUntilSomethingNewArrives(): void
    {
        $room = $this->room();
        $this->actAs(43, [3]);
        $this->messages()->send($room, 'old news');
        $this->actAs(42, [3]);
        $this->assertSame(0, $this->conversations()->list_for_me()[0]['unread']);

        $this->actAs(43, [3]);
        $this->messages()->send($room, 'old news');
        $this->actAs(42, [3]);
        // still no row of mine: read up to the room's newest, which is this one
        $this->assertSame(0, $this->conversations()->list_for_me()[0]['unread']);

        $this->conversations()->mark_read($room, 0);
        $this->actAs(43, [3]);
        $this->messages()->send($room, 'fresh');
        $this->actAs(42, [3]);
        $this->assertSame(1, $this->conversations()->list_for_me()[0]['unread']);
    }

    /** A room never opened counts as read: muting it first must not make every old message unread. */
    public function testMutingARoomINeverOpenedStartsMyRowAtItsNewestMessage(): void
    {
        $room = $this->room();
        $this->actAs(43, [3]);
        $this->messages()->send($room, 'one');
        $last = $this->messages()->send($room, 'two')['id'];
        $this->actAs(42, [3]);

        $this->conversations()->set_muted($room, true);

        $row = $this->db->select('SELECT last_read_id, muted FROM chat_members WHERE conversation_id = :c AND user_id = 42', ['c' => $room], true);
        $this->assertSame([$last, 1], [(int) $row['last_read_id'], (int) $row['muted']]);
        $this->assertSame(0, $this->conversations()->list_for_me()[0]['unread']);
    }

    public function testLeavingARoomHidesItKeepingMyRoleAndMute(): void
    {
        $this->actAs(42, [3, self::ROOM_CREATOR]);
        $room = $this->conversations()->create_room('Lab', '', [], [])['id'];
        $this->conversations()->set_muted($room, true);

        $this->assertTrue($this->conversations()->leave($room)['ok']);

        $row = $this->db->select('SELECT role, muted, hidden FROM chat_members WHERE conversation_id = :c AND user_id = 42', ['c' => $room], true);
        $this->assertSame(['admin', 1, 1], [$row['role'], (int) $row['muted'], (int) $row['hidden']]);
        $this->assertSame([], $this->conversations()->list_for_me());
        $this->assertSame([$room], array_map('intval', array_column($this->conversations()->browse_rooms(), 'chat_conversations_id')));
        $this->assertTrue($this->access()->can_read($this->access()->conversation($room)), 'I can come back');
    }

    public function testLeavingARoomINeverOpenedHidesItToo(): void
    {
        $room = $this->room();

        $this->assertTrue($this->conversations()->leave($room)['ok']);

        $this->assertSame([], $this->conversations()->list_for_me());
        $this->assertCount(1, $this->conversations()->browse_rooms());
    }

    public function testRejoinShowsTheRoomAgainReadUpToNow(): void
    {
        $room = $this->room();
        $this->conversations()->mark_read($room, 0);
        $this->conversations()->leave($room);
        $this->actAs(43, [3]);
        $last = $this->messages()->send($room, 'while you were away')['id'];
        $this->actAs(42, [3]);

        $this->assertTrue($this->conversations()->rejoin($room)['ok']);

        $list = $this->conversations()->list_for_me();
        $this->assertSame($room, (int) $list[0]['chat_conversations_id']);
        $this->assertSame(0, $list[0]['unread']);
        $this->assertSame($last, (int) $list[0]['last_read_id']);
        $this->assertSame([], $this->conversations()->browse_rooms());
    }

    public function testBrowseRoomsLeavesOutRoomsICanNoLongerRead(): void
    {
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $this->conversations()->leave($room);

        $this->actAs(42, [3]);

        $this->assertSame([], $this->conversations()->browse_rooms());
        $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $this->conversations()->rejoin($room)['message']);
    }

    public function testAConversationICannotReadIsRefusedAsIfMissing(): void
    {
        $this->actAs(43, [3]);
        $dm = $this->conversations()->start_direct([44])['id'];
        $this->actAs(42, [3]);
        $missing = 999;
        $c = $this->conversations();

        foreach ([$dm, $missing] as $id) {
            $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $c->leave($id)['message']);
            $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $c->rejoin($id)['message']);
            $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $c->update_room($id, 'x', '', [], [], false)['message']);
            $this->assertSame(\estuaries_modules\Chat\Access::NOT_THERE, $this->messages()->send($id, 'hi')['message']);
            $this->assertSame([], $c->members($id));
        }
    }

    public function testSetMutedWritesMyRow(): void
    {
        $room = $this->room();

        $this->conversations()->set_muted($room, true);

        $row = $this->db->select('SELECT muted FROM chat_members WHERE conversation_id = :c AND user_id = 42', ['c' => $room], true);
        $this->assertSame(1, (int) $row['muted']);
    }
}
