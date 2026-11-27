<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use PHPUnit\Framework\TestCase;

/**
 * Every rule in Access: who may read, post, moderate and message whom. One
 * test per rule in task-4-brief.md, over the real in-memory SQLite database
 * (ChatHarness) so a JOIN, a role check and a UNIQUE-shaped lookup behave
 * exactly as they do on MySQL.
 */
final class AccessTest extends TestCase
{
    use ChatHarness;

    private const CHAT_ADMIN_ROLE  = 900;
    private const ROOM_CREATOR_ROLE = 901;
    private const OTHER_ROLE        = 7;

    protected function setUp(): void
    {
        $this->setUpChat();
        // Settings::$cache is a static, per-process cache (by design: fresh
        // per real web request). Across tests in one phpunit process it
        // would otherwise serve the FIRST test's core_settings read to
        // every later one.
        Settings::forget();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    private function access(): Access
    {
        return new Access($this->core, $this->chat->module_config['roles']);
    }

    /**
     * SqliteDB's insert() does not support $return_insert_id (it runs
     * MySQL's LAST_INSERT_ID(), which SQLite has no function for) — fetch
     * the autoincrement id straight from the PDO handle instead.
     */
    private function lastId(): int
    {
        return (int) $this->db->pdo->lastInsertId();
    }

    private function insertRoom(array $overrides = []): int
    {
        $row = array_merge([
            'kind'       => 'room',
            'name'       => 'General',
            'topic'      => '',
            'read_roles' => '',
            'post_roles' => '',
            'created_by' => 42,
            'created_at' => date('Y-m-d H:i:s'),
            'archived_at'=> null,
        ], $overrides);

        $this->db->insert(
            'INSERT INTO chat_conversations (kind, name, topic, read_roles, post_roles, created_by, created_at, archived_at)
             VALUES (:kind, :name, :topic, :read_roles, :post_roles, :created_by, :created_at, :archived_at)',
            $row
        );

        return $this->lastId();
    }

    private function insertDm(int $a, int $b): int
    {
        $this->db->insert(
            "INSERT INTO chat_conversations (kind, name, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('dm', '', '', '', '', :created_by, :created_at)",
            ['created_by' => $a, 'created_at' => date('Y-m-d H:i:s')]
        );
        $id = $this->lastId();

        $this->addMember($id, $a);
        $this->addMember($id, $b);

        return $id;
    }

    private function insertGroup(array $members): int
    {
        $this->db->insert(
            "INSERT INTO chat_conversations (kind, name, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('group', 'Team', '', '', '', :created_by, :created_at)",
            ['created_by' => $members[0], 'created_at' => date('Y-m-d H:i:s')]
        );
        $id = $this->lastId();

        foreach ($members as $m) {
            $this->addMember($id, $m);
        }

        return $id;
    }

    private function addMember(int $conversation_id, int $user_id, string $role = 'member', ?string $removed_at = null): void
    {
        $this->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, removed_at, joined_at)
             VALUES (:c, :u, :role, :removed_at, :joined_at)',
            ['c' => $conversation_id, 'u' => $user_id, 'role' => $role, 'removed_at' => $removed_at, 'joined_at' => date('Y-m-d H:i:s')]
        );
    }

    private function grantRole(int $user_id, int $role_id): void
    {
        $this->db->insert(
            'INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:u, :r)',
            ['u' => $user_id, 'r' => $role_id]
        );
    }

    // --- me() ---------------------------------------------------------

    public function testMeReturnsTheSignedInUserId(): void
    {
        self::assertSame(42, $this->access()->me());
    }

    public function testMeIsZeroForAGuestSessionWithNoAccount(): void
    {
        $_SESSION = [];
        $this->core->session = &$_SESSION;
        Guest::start('chat_test', 5, ['label' => 'Visitor']);

        self::assertTrue(Guest::is_active('chat_test'));
        self::assertSame(0, $this->access()->me());
    }

    // --- roles / admin --------------------------------------------------

    public function testIsChatAdminByCoreRole(): void
    {
        $this->actAs(1, [1]);
        self::assertTrue($this->access()->is_chat_admin());

        $this->actAs(2, [2]);
        self::assertTrue($this->access()->is_chat_admin());
    }

    public function testIsChatAdminByModuleRole(): void
    {
        $this->actAs(10, [self::CHAT_ADMIN_ROLE]);
        self::assertTrue($this->access()->is_chat_admin());
    }

    public function testIsNotChatAdminWithoutTheRole(): void
    {
        $this->actAs(10, [3]);
        self::assertFalse($this->access()->is_chat_admin());
    }

    public function testMayCreateRoomsChatAdminOrRoomCreator(): void
    {
        $this->actAs(10, [self::CHAT_ADMIN_ROLE]);
        self::assertTrue($this->access()->may_create_rooms());

        $this->actAs(11, [self::ROOM_CREATOR_ROLE]);
        self::assertTrue($this->access()->may_create_rooms());

        $this->actAs(12, [3]);
        self::assertFalse($this->access()->may_create_rooms());
    }

    public function testIsSuperUser(): void
    {
        $this->actAs(1, [1]);
        self::assertTrue($this->access()->is_super_user());

        $this->actAs(2, [2]);
        self::assertFalse($this->access()->is_super_user());
    }

    // --- can_read: rooms --------------------------------------------------

    public function testEmptyReadRolesIsReadableByAnySignedInUser(): void
    {
        $room = $this->insertRoom(['read_roles' => '']);
        $conv = $this->access()->conversation($room);

        $this->actAs(99, [3]);
        self::assertTrue($this->access()->can_read($conv));
    }

    public function testRoleRestrictedRoomHiddenFromSomeoneWithoutTheRoleButReadableByAChatAdmin(): void
    {
        $room = $this->insertRoom(['read_roles' => (string) self::OTHER_ROLE]);
        $conv = $this->access()->conversation($room);

        $this->actAs(99, [3]);
        self::assertFalse($this->access()->can_read($conv));

        $this->actAs(100, [self::OTHER_ROLE]);
        self::assertTrue($this->access()->can_read($conv));

        $this->actAs(1, [self::CHAT_ADMIN_ROLE]);
        self::assertTrue($this->access()->can_read($conv));
    }

    public function testRemovedMemberRefusedEvenThoughRolesMatch(): void
    {
        $room = $this->insertRoom(['read_roles' => (string) self::OTHER_ROLE]);
        $conv = $this->access()->conversation($room);

        $this->addMember($room, 99, 'member', date('Y-m-d H:i:s'));

        $this->actAs(99, [self::OTHER_ROLE]);
        self::assertFalse($this->access()->can_read($conv));
    }

    public function testArchivedRoomsAreReadableNotPostable(): void
    {
        $room = $this->insertRoom(['archived_at' => date('Y-m-d H:i:s')]);
        $conv = $this->access()->conversation($room);

        $this->actAs(99, [3]);
        self::assertTrue($this->access()->can_read($conv));
        self::assertFalse($this->access()->can_post($conv));
    }

    // --- can_read: dm / group ----------------------------------------------

    public function testDmReadableOnlyByItsMembers(): void
    {
        $id   = $this->insertDm(42, 77);
        $conv = $this->access()->conversation($id);

        $this->actAs(42, [3]);
        self::assertTrue($this->access()->can_read($conv));

        $this->actAs(99, [3]);
        self::assertFalse($this->access()->can_read($conv));
    }

    public function testChatAdminGetsNoSpecialAccessToADm(): void
    {
        $id   = $this->insertDm(42, 77);
        $conv = $this->access()->conversation($id);

        $this->actAs(1, [self::CHAT_ADMIN_ROLE]);
        self::assertFalse($this->access()->can_read($conv));
    }

    // --- can_post: rooms --------------------------------------------------

    public function testPostRolesGateRoomPosting(): void
    {
        $room = $this->insertRoom(['read_roles' => '', 'post_roles' => (string) self::OTHER_ROLE]);
        $conv = $this->access()->conversation($room);

        $this->actAs(99, [3]);
        self::assertTrue($this->access()->can_read($conv));
        self::assertFalse($this->access()->can_post($conv));

        $this->actAs(100, [self::OTHER_ROLE]);
        self::assertTrue($this->access()->can_post($conv));
    }

    public function testRoomModeratorMayPostEvenWithoutThePostRole(): void
    {
        $room = $this->insertRoom(['read_roles' => '', 'post_roles' => (string) self::OTHER_ROLE]);
        $conv = $this->access()->conversation($room);

        $this->addMember($room, 50, 'admin');
        $this->actAs(50, [3]);

        self::assertTrue($this->access()->can_moderate($conv));
        self::assertTrue($this->access()->can_post($conv));
    }

    public function testCanModerateIsChatAdminOrRoomMemberRoleAdmin(): void
    {
        $room = $this->insertRoom();
        $conv = $this->access()->conversation($room);

        $this->actAs(60, [3]);
        self::assertFalse($this->access()->can_moderate($conv));

        $this->addMember($room, 60, 'admin');
        self::assertTrue($this->access()->can_moderate($conv));

        $this->actAs(1, [self::CHAT_ADMIN_ROLE]);
        self::assertTrue($this->access()->can_moderate($conv));
    }

    public function testCanModerateExtendsToAGroupsOwnAdminButNeverToADm(): void
    {
        // (conversation_id, user_id) is unique in production (chat_members.sql)
        // but not enforced by the SQLite mirror, so 42's own row is added
        // here, with its 'admin' role, rather than through insertGroup()
        // (which would always add it as 'member') and then overwritten —
        // that leaves two rows for the same pair and Access::member()'s
        // single-row select silently turns into a list.
        $group = $this->insertGroup([43, 44]);
        $this->addMember($group, 42, 'admin');
        $groupConv = $this->access()->conversation($group);

        $this->actAs(43, [3]);
        self::assertFalse($this->access()->can_moderate($groupConv), 'an ordinary group member does not moderate it');

        $this->actAs(42, [3]);
        self::assertTrue($this->access()->can_moderate($groupConv), 'the group admin moderates their own group');

        $dm = $this->insertDm(42, 43);
        $dmConv = $this->access()->conversation($dm);

        self::assertFalse($this->access()->can_moderate($dmConv), 'a dm has no member role to moderate with');

        $this->actAs(1, [self::CHAT_ADMIN_ROLE]);
        self::assertTrue($this->access()->can_moderate($dmConv), 'a chat admin still moderates everything, dm included');
    }

    // --- mutes --------------------------------------------------------

    public function testAMuteStopsCanPostButNotCanRead(): void
    {
        $room = $this->insertRoom();
        $conv = $this->access()->conversation($room);

        $this->actAs(70, [3]);
        $this->db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, created_at) VALUES (:u, 1, NULL, :now)',
            ['u' => 70, 'now' => date('Y-m-d H:i:s')]
        );

        self::assertTrue($this->access()->is_muted(70));
        self::assertTrue($this->access()->can_read($conv));
        self::assertFalse($this->access()->can_post($conv));
    }

    public function testAnExpiredMuteDoesNotStopPosting(): void
    {
        $room = $this->insertRoom();
        $conv = $this->access()->conversation($room);

        $this->actAs(71, [3]);
        $past = date('Y-m-d H:i:s', time() - 3600);
        $this->db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, created_at) VALUES (:u, 1, :until, :now)',
            ['u' => 71, 'until' => $past, 'now' => date('Y-m-d H:i:s', time() - 7200)]
        );

        self::assertFalse($this->access()->is_muted(71));
        self::assertTrue($this->access()->can_post($conv));
    }

    public function testALiftedMuteDoesNotStopPosting(): void
    {
        $this->db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, created_at, lifted_at) VALUES (72, 1, NULL, :now, :now)',
            ['now' => date('Y-m-d H:i:s')]
        );

        self::assertFalse($this->access()->is_muted(72));
    }

    // --- blocks / DM rule ----------------------------------------------

    public function testDmRuleSharedRefusesAStrangerAndAllowsSomeoneSharingARoom(): void
    {
        $this->user(42, 'Kevin', 'Bruce');
        $this->user(80, 'Pat', 'Lee');
        $this->user(81, 'Sam', 'Day');

        $room = $this->insertRoom(['read_roles' => '']);
        $this->actAs(42, [3]);

        // 80 shares the room (no explicit membership needed; the room is open).
        self::assertTrue($this->access()->may_dm(80));

        // 81 is removed from the one room both could otherwise read.
        $this->addMember($room, 81, 'member', date('Y-m-d H:i:s'));
        $restricted = $this->insertRoom(['read_roles' => (string) self::OTHER_ROLE]);
        self::assertFalse($this->access()->may_dm(81));
    }

    public function testDmRuleAnyoneAllowsTheStranger(): void
    {
        $this->user(42, 'Kevin', 'Bruce');
        $this->user(90, 'Nobody', 'Shared');

        // Settings::set() uses MySQL's ON DUPLICATE KEY UPDATE, which SQLite
        // doesn't speak; write the row directly for this SQLite-backed test.
        $this->db->insert(
            'INSERT INTO core_settings (setting_key, setting_value) VALUES (:k, :v)',
            ['k' => 'chat_dm_rule', 'v' => 'anyone']
        );
        $this->actAs(42, [3]);

        self::assertTrue($this->access()->may_dm(90));
    }

    public function testMayDmRefusesAnInactiveOrMissingOtherUser(): void
    {
        $this->actAs(42, [3]);
        self::assertFalse($this->access()->may_dm(12345));
    }

    public function testMayDmRefusesSelf(): void
    {
        $this->user(42, 'Kevin', 'Bruce');
        $this->actAs(42, [3]);

        self::assertFalse($this->access()->may_dm(42));
    }

    public function testABlockEitherWayRefusesMayDmAndCanPostInAnExistingDm(): void
    {
        $this->user(42, 'Kevin', 'Bruce');
        $this->user(95, 'Blocked', 'Person');

        $id   = $this->insertDm(42, 95);
        $conv = $this->access()->conversation($id);

        $this->db->insert(
            'INSERT INTO chat_blocks (user_id, blocked_user_id, created_at) VALUES (95, 42, :now)',
            ['now' => date('Y-m-d H:i:s')]
        );

        $this->actAs(42, [3]);
        self::assertTrue($this->access()->can_read($conv));
        self::assertFalse($this->access()->can_post($conv));
        self::assertFalse($this->access()->may_dm(95));

        $this->actAs(95, [3]);
        self::assertFalse($this->access()->can_post($conv));
        self::assertFalse($this->access()->may_dm(42));
    }

    // --- readable_ids ----------------------------------------------------

    public function testReadableIdsListsRoomsByRoleAndMyMemberships(): void
    {
        $openRoom     = $this->insertRoom(['read_roles' => '']);
        $hiddenRoom   = $this->insertRoom(['read_roles' => (string) self::OTHER_ROLE]);
        $dm           = $this->insertDm(42, 80);
        $someoneElseDm = $this->insertDm(80, 81);

        $this->actAs(42, [3]);
        $ids = $this->access()->readable_ids();

        self::assertContains($openRoom, $ids);
        self::assertNotContains($hiddenRoom, $ids);
        self::assertContains($dm, $ids);
        self::assertNotContains($someoneElseDm, $ids);
    }

    public function testReadableIdsIsEmptyWhenSignedOut(): void
    {
        $_SESSION = [];
        $this->core->session = &$_SESSION;

        self::assertSame([], $this->access()->readable_ids());
    }
    public function testUserCanReadFollowsTheRoomsRolesForSomeoneElse(): void
    {
        $this->db->insert('INSERT INTO users (user_id, user_first, user_last) VALUES (50, \'Eve\', \'R\')', []);
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (50, \'e\', \'e@x\', 1, 0)', []);
        $this->db->insert('INSERT INTO users (user_id, user_first, user_last) VALUES (51, \'Fay\', \'R\')', []);
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (51, \'f\', \'f@x\', 1, 0)', []);
        $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (50, :r)', ['r' => self::OTHER_ROLE]);

        $open   = $this->access()->conversation($this->insertRoom());
        $staff  = $this->access()->conversation($this->insertRoom(['read_roles' => (string) self::OTHER_ROLE]));

        $this->assertTrue($this->access()->user_can_read($open, 51));
        $this->assertTrue($this->access()->user_can_read($staff, 50));
        $this->assertFalse($this->access()->user_can_read($staff, 51));
        $this->assertFalse($this->access()->user_can_read($open, 999), 'no such account');
    }

    public function testUserCanReadADmOnlyAsALiveMember(): void
    {
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (50, \'e\', \'e@x\', 1, 0)', []);
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (51, \'f\', \'f@x\', 1, 0)', []);
        $dm = $this->access()->conversation($this->insertDm(42, 50));

        $this->assertTrue($this->access()->user_can_read($dm, 50));
        $this->assertFalse($this->access()->user_can_read($dm, 51));
    }

    // --- why_not_post ---------------------------------------------------

    public function testWhyNotPostSaysMutedBeforeAnythingElse(): void
    {
        $room = $this->insertRoom();
        $conv = $this->access()->conversation($room);

        $this->actAs(70, [3]);
        $this->db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, created_at) VALUES (:u, 1, NULL, :now)',
            ['u' => 70, 'now' => date('Y-m-d H:i:s')]
        );

        $this->assertFalse($this->access()->can_post($conv));
        $this->assertSame("You've been muted", $this->access()->why_not_post($conv));
    }

    public function testWhyNotPostSaysThePartnerLeftForALiveDmWithNoOtherMember(): void
    {
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (50, \'e\', \'e@x\', 1, 0)', []);
        $dm = $this->insertDm(42, 50);
        $this->db->update(
            'UPDATE chat_members SET removed_at = :now WHERE conversation_id = :c AND user_id = 50',
            ['now' => date('Y-m-d H:i:s'), 'c' => $dm]
        ); // 50 leaves

        $this->actAs(42, [3]);
        $conv = $this->access()->conversation($dm);

        $this->assertFalse($this->access()->can_post($conv));
        $this->assertSame('This person left the conversation.', $this->access()->why_not_post($conv));
    }

    public function testWhyNotPostSaysCantMessageForABlockedDm(): void
    {
        $this->db->insert('INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (50, \'e\', \'e@x\', 1, 0)', []);
        $dm = $this->insertDm(42, 50);
        $this->db->insert(
            'INSERT INTO chat_blocks (user_id, blocked_user_id, created_at) VALUES (50, 42, :now)',
            ['now' => date('Y-m-d H:i:s')]
        );

        $this->actAs(42, [3]);
        $conv = $this->access()->conversation($dm);

        $this->assertFalse($this->access()->can_post($conv));
        $this->assertSame("You can't message this person", $this->access()->why_not_post($conv));
    }

    public function testWhyNotPostSaysCantPostInThisRoomWhenNotAllowed(): void
    {
        $room = $this->insertRoom(['read_roles' => '', 'post_roles' => (string) self::OTHER_ROLE]);
        $conv = $this->access()->conversation($room);

        $this->actAs(99, [3]);

        $this->assertTrue($this->access()->can_read($conv));
        $this->assertFalse($this->access()->can_post($conv));
        $this->assertSame("You can't post in this room", $this->access()->why_not_post($conv));
    }
}
