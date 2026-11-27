<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Task 14: reports, removal from a room or group, and site-wide mutes.
 * Block/unblock (Task 8) stay in BlocksTest.php; this covers
 * Moderation::report()/handle_report()/open_reports()/remove_member()/
 * mute()/unmute() and the Chat handlers that front them.
 */
final class ModerationTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** '[Chat] Admin' role id, from setUpChat()'s module_config. */
    private const CHAT_ADMIN_ROLE = 900;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
        $this->anyoneMayDm();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    /** @return array<string,mixed> */
    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out, "{$method}() answered a non-string");
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    private function makeAdmin(int $conversation_id, int $user_id): void
    {
        $this->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, joined_at) VALUES (:c, :u, :role, :now)',
            ['c' => $conversation_id, 'u' => $user_id, 'role' => 'admin', 'now' => date('Y-m-d H:i:s')]
        );
    }

    private function grantChatAdmin(int $user_id): void
    {
        $this->db->insert(
            'INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:u, :r)',
            ['u' => $user_id, 'r' => self::CHAT_ADMIN_ROLE]
        );
    }

    private function grantSuperUser(int $user_id): void
    {
        $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:u, 1)', ['u' => $user_id]);
    }

    private function reportCount(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reports', [], true)['n'];
    }

    /** Reports $message_id as $reporter_id, restoring the acting user afterward, since a report never names its own author. */
    private function reportAs(int $reporter_id, int $message_id, string $reason = ''): array
    {
        $before = $_SESSION['user'] ?? null;
        $before_roles = $_SESSION['user_roles'] ?? [3];
        $this->actAs($reporter_id, [3]);
        $result = $this->moderation()->report($message_id, $reason);
        if ($before !== null) {
            $_SESSION['user'] = $before;
            $_SESSION['user_roles'] = $before_roles;
            $this->core->session = &$_SESSION;
            $this->chat->session = $_SESSION;
        }

        return $result;
    }

    // --- report -------------------------------------------------------------

    public function testReportCreatesOneOpenRowAndBellsTheRoomsAdminAndChatAdmins(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $room = $this->room();
        $this->makeAdmin($room, 43);
        $mid = $this->messages()->send($room, 'off topic')['id']; // authored by 42 (me)

        $this->actAs(44, [3]);
        $out = $this->call('ajax_report', ['message_id' => $mid, 'reason' => 'spam']);

        $this->assertTrue($out['ok']);
        $this->assertSame(1, $this->reportCount());
        $row = $this->db->select('SELECT * FROM chat_reports LIMIT 1', [], true);
        $this->assertSame('open', $row['status']);
        $this->assertSame(44, (int) $row['reported_by']);
        $this->assertSame('spam', $row['reason']);
        $this->assertNotSame('', (string) $row['snapshot'], 'the reported body is sealed into the report');
        $this->assertEqualsCanonicalizing(
            [43, 900],
            $this->bells->recipients(),
            'the room admin and the Chat Admin both hear about it, never the reporter'
        );
        $this->assertStringContainsString('?m=' . $mid, (string) $this->bells->added[0]['link']);
        $this->assertStringContainsString('A message was reported in', (string) $this->bells->added[0]['title']);
    }

    public function testReportingMyOwnMessageIsRefused(): void
    {
        $room = $this->room();
        $mid  = $this->messages()->send($room, 'off topic')['id']; // authored by 42 (me)

        $result = $this->moderation()->report($mid, '');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't report your own message", $result['message']);
        $this->assertSame(0, $this->reportCount());
    }

    public function testASecondOpenReportByTheSamePersonOnTheSameMessageIsRefused(): void
    {
        $room = $this->room();
        $mid  = $this->messages()->send($room, 'off topic')['id']; // authored by 42
        $this->reportAs(43, $mid, 'first');

        $result = $this->reportAs(43, $mid, 'again');

        $this->assertFalse($result['ok']);
        $this->assertSame(1, $this->reportCount());
    }

    public function testReportingAMessageInAConversationICannotReadIsRefused(): void
    {
        $this->actAs(43, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $mid  = $this->messages()->send($room, 'staff only')['id'];

        $this->actAs(42, [3]); // the 7 role goes away
        $result = $this->moderation()->report($mid, '');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testReportingAnAlreadyDeletedMessageIsRefused(): void
    {
        $room = $this->room();
        $mid  = $this->messages()->send($room, 'gone soon')['id'];
        $this->messages()->delete($mid);

        $result = $this->reportAs(43, $mid, '');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testReportingAMissingMessageIsRefused(): void
    {
        $result = $this->moderation()->report(999999, '');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testReportingAgainAfterTheFirstReportWasHandledIsAllowed(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid   = $this->messages()->send($room, 'off topic')['id']; // authored by 42
        $first = $this->reportAs(43, $mid, 'first')['id'];
        $this->moderation()->handle_report($first, 'dismiss'); // 42 is the room admin

        $result = $this->reportAs(43, $mid, 'again');

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $this->reportCount());
    }

    public function testReportFloodLimitRefusesTooManyReportsTooFast(): void
    {
        $room  = $this->room();
        $limit = \estuaries_modules\Chat\Moderation::REPORT_FLOOD_LIMIT;

        for ($i = 1; $i <= $limit; $i++) {
            $mid    = $this->messages()->send($room, "message {$i}")['id']; // authored by 42
            $result = $this->reportAs(43, $mid, '');
            $this->assertTrue($result['ok'], "report {$i} should still be allowed");
        }

        $last   = $this->messages()->send($room, 'one too many')['id'];
        $result = $this->reportAs(43, $last, '');

        $this->assertFalse($result['ok']);
        $this->assertSame("You're reporting too fast — wait a few minutes.", $result['message']);
    }

    public function testASnapshotSurvivesALaterEditOfTheMessage(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'original wording')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $this->messages()->edit($mid, 'edited wording, nothing like the original');

        $open = $this->moderation()->open_reports();
        $this->assertSame('original wording', $open[0]['snapshot']);
        $this->assertSame($report_id, (int) $open[0]['chat_reports_id']);
    }

    // --- the disclosure fix: a chat admin hears about every report -----------------

    public function testADmReportBellsAChatAdminWhoIsNotAParty(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $dm = $this->conversations()->start_direct([43])['id']; // 42 + 43, 900 is no party to it
        $mid = $this->messages()->send($dm, 'rude thing')['id']; // authored by 42
        $this->bells->added = []; // the send itself rang 43 ("Ada sent you a message") — not what this test is about

        $result = $this->reportAs(43, $mid, 'rude');

        $this->assertTrue($result['ok']);
        $this->assertSame([900], $this->bells->recipients(), 'the chat admin hears about it although they cannot read the dm');
        $this->assertSame(
            'A message was reported in a direct message',
            $this->bells->added[0]['title'],
            'the title names no content — not even that it is a dm with whom'
        );
        $this->assertStringContainsString(
            '/m~/manage/reports',
            (string) $this->bells->added[0]['link'],
            'an admin who cannot read the dm is linked to the Reports screen, not the message'
        );
    }

    public function testAChatAdminWhoIsNotAPartyCanHandleADmReport(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $dm = $this->conversations()->start_direct([43])['id'];
        $mid = $this->messages()->send($dm, 'rude thing')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $removed = $this->moderation()->handle_report($report_id, 'remove');

        $this->assertTrue($removed['ok'], $removed['message'] ?? '');
        // not this->messages()->message($mid): the chat admin acting here is
        // not a party to the dm, so reading the message back through the
        // ordinary readable() gate would answer null for them too
        $row = $this->db->select('SELECT deleted_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $mid], true);
        $this->assertNotNull($row['deleted_at']);
    }

    public function testAChatAdminWhoIsNotAPartyCanDismissADmReport(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $dm = $this->conversations()->start_direct([43])['id'];
        $mid = $this->messages()->send($dm, 'fine actually')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $dismissed = $this->moderation()->handle_report($report_id, 'dismiss');

        $this->assertTrue($dismissed['ok'], $dismissed['message'] ?? '');
        $row = $this->db->select('SELECT deleted_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $mid], true);
        $this->assertNull($row['deleted_at']);
    }

    public function testAGroupReportReachesChatAdminsWhenTheGroupsOnlyAdminWroteTheMessage(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $group = $this->conversations()->start_direct([43, 44])['id']; // 42 (me) is the group's only admin
        $mid = $this->messages()->send($group, 'off topic')['id']; // 42 is also the author
        $this->bells->added = []; // the send itself rang 43 and 44 — not what this test is about

        $result = $this->reportAs(43, $mid, 'spam');

        $this->assertTrue($result['ok']);
        // 42 hears it too (they are still a live, readable group admin), but
        // the bug this fixes is that the chat admin ALSO hears about it now,
        // rather than the group's own admin being the only possible recipient
        $this->assertEqualsCanonicalizing(
            [42, 900],
            $this->bells->recipients(),
            "the group's own admin (who happens to have written the message) and the chat admin both hear about it"
        );
    }

    public function testWithNoChatAdminTheFallbackIsActiveSuperUsers(): void
    {
        $this->user(1, 'Root', 'Account');
        $this->grantSuperUser(1);
        $dm = $this->conversations()->start_direct([43])['id'];
        $mid = $this->messages()->send($dm, 'rude thing')['id'];
        $this->bells->added = []; // the send itself rang 43 — not what this test is about

        $result = $this->reportAs(43, $mid, '');

        $this->assertTrue($result['ok']);
        $this->assertSame([1], $this->bells->recipients(), 'nobody holds [Chat] Admin, so the Super User hears about it instead');
    }

    public function testANonReaderRoomAdminGetsNoReportBell(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 43); // 43 administers the room...
        $mid = $this->messages()->send($room, 'off topic')['id']; // authored by 42
        // ...until they are removed from it (written directly: remove_member()
        // itself needs a moderator to call it, which is a different rule this
        // test is not about — see testARoomAdminRemovesAMemberWhoThenCannotRead…)
        $this->db->update(
            'UPDATE chat_members SET removed_at = :now WHERE conversation_id = :c AND user_id = 43',
            ['now' => date('Y-m-d H:i:s'), 'c' => $room]
        );

        $result = $this->reportAs(44, $mid, '');

        $this->assertTrue($result['ok']);
        $this->assertSame([], $this->bells->recipients(), 'a removed admin hears nothing more about this room');
    }

    public function testHandlingAReportClearsItsBellForEveryRecipient(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $room = $this->room();
        $this->makeAdmin($room, 43);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $report_id = $this->reportAs(44, $mid, '')['id'];
        $this->assertSame([], $this->bells->deleted_tokens);

        $this->actAs(43, [3]); // the room's own admin handles it
        $this->moderation()->handle_report($report_id, 'dismiss');

        $this->assertContains('chat_report_' . $report_id . '_u43', $this->bells->deleted_tokens);
        $this->assertContains('chat_report_' . $report_id . '_u900', $this->bells->deleted_tokens);
    }

    public function testHandlingOneReportClearsEveryOtherOpenReportsBellOnTheSameMessageToo(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $r1 = $this->reportAs(43, $mid, 'a')['id'];
        $r2 = $this->reportAs(44, $mid, 'b')['id'];

        $this->moderation()->handle_report($r1, 'dismiss');

        $this->assertContains('chat_report_' . $r1 . '_u42', $this->bells->deleted_tokens);
        $this->assertContains('chat_report_' . $r2 . '_u42', $this->bells->deleted_tokens);
    }

    // --- remove_member --------------------------------------------------------

    public function testARoomAdminRemovesAMemberWhoThenCannotReadPostOrRejoin(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);

        $result = $this->moderation()->remove_member($room, 43);
        $this->assertTrue($result['ok']);

        $this->actAs(43, [3]);
        $conv = $this->access()->conversation($room);
        $this->assertFalse($this->access()->can_read($conv), 'removed: cannot read any more');
        $this->assertFalse($this->messages()->send($room, 'let me back in')['ok'], 'removed: cannot post either');

        $rejoin = $this->conversations()->rejoin($room);
        $this->assertFalse($rejoin['ok']);
        $this->assertSame(Access::NOT_THERE, $rejoin['message']);

        $this->assertNotContains(
            $room,
            array_column($this->conversations()->browse_rooms(), 'chat_conversations_id'),
            'a removed room never shows up as "More rooms" either'
        );
    }

    public function testRemoveMemberCreatesARowForARoleReaderWhoNeverJoined(): void
    {
        $room = $this->room('Open', '', '');
        $this->makeAdmin($room, 42);
        $before = $this->db->select(
            'SELECT 1 AS x FROM chat_members WHERE conversation_id = :c AND user_id = 43',
            ['c' => $room]
        );
        $this->assertSame([], $before, 'a mere role-reader has no row yet');

        $result = $this->moderation()->remove_member($room, 43);

        $this->assertTrue($result['ok']);
        $row = $this->db->select(
            'SELECT removed_at, hidden FROM chat_members WHERE conversation_id = :c AND user_id = 43',
            ['c' => $room],
            true
        );
        $this->assertNotNull($row['removed_at']);
        $this->assertSame(0, (int) $row['hidden']);
    }

    public function testRemoveMemberStopsTheirMentionBellsToo(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $this->moderation()->remove_member($room, 43);

        $this->messages()->send($room, 'hey @[Ben Franklin](user:43)');

        $this->assertSame([], $this->bells->recipients(), 'removed, so no longer told about this room at all');
    }

    public function testAGroupAdminRemovesAnOrdinaryMember(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id']; // 42 (me) becomes the group's admin

        $result = $this->moderation()->remove_member($group, 43);

        $this->assertTrue($result['ok']);
        $this->assertNotContains(43, $this->conversations()->members($group));
        $this->assertContains(44, $this->conversations()->members($group));
    }

    public function testAGroupAdminCanDeleteSomeoneElsesMessageInTheirGroup(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id']; // 42 (me) is the group's admin
        $this->actAs(43, [3]);
        $mid = $this->messages()->send($group, 'off topic')['id'];

        $this->actAs(42, [3]);
        $result = $this->messages()->delete($mid);

        $this->assertTrue($result['ok']);
        $this->assertTrue($this->messages()->message($mid)['deleted']);
    }

    public function testAnOrdinaryGroupMemberCannotRemoveAnyone(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id'];

        $this->actAs(43, [3]);
        $result = $this->moderation()->remove_member($group, 44);

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't remove people from this conversation", $result['message']);
    }

    public function testRemovingSomeoneFromADmIsRefused(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $result = $this->moderation()->remove_member($dm, 43);

        $this->assertFalse($result['ok']);
        $this->assertSame('Use Block instead', $result['message']);
    }

    public function testADmIsStillRefusedToAChatAdminWhoIsAParty(): void
    {
        $this->actAs(900, [3, self::CHAT_ADMIN_ROLE]);
        $dm = $this->conversations()->start_direct([43])['id'];

        $result = $this->moderation()->remove_member($dm, 43);

        $this->assertFalse($result['ok']);
        $this->assertSame('Use Block instead', $result['message']);
    }

    public function testRemovingMyselfIsRefused(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);

        $result = $this->moderation()->remove_member($room, 42);

        $this->assertFalse($result['ok']);
    }

    public function testRemovingNobodyInParticularIsRefused(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);

        $result = $this->moderation()->remove_member($room, 0);

        $this->assertFalse($result['ok']);
    }

    public function testRemovingAChatAdminIsRefusedEvenThoughTheyAreAnOrdinaryMember(): void
    {
        $this->grantChatAdmin(43);
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $this->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, joined_at) VALUES (:c, 43, :role, :now)',
            ['c' => $room, 'role' => 'member', 'now' => date('Y-m-d H:i:s')]
        );

        $result = $this->moderation()->remove_member($room, 43);

        $this->assertFalse($result['ok']);
        $this->assertSame("Chat admins can't be removed.", $result['message']);
    }

    public function testRemovingASuperUserIsRefused(): void
    {
        $this->grantSuperUser(43);
        $room = $this->room();
        $this->makeAdmin($room, 42);

        $result = $this->moderation()->remove_member($room, 43);

        $this->assertFalse($result['ok']);
        $this->assertSame("Chat admins can't be removed.", $result['message']);
    }

    public function testAjaxMembersListMarksAChatAdminUnremovable(): void
    {
        $this->grantChatAdmin(43);
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $this->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, joined_at) VALUES (:c, 43, :role, :now)',
            ['c' => $room, 'role' => 'member', 'now' => date('Y-m-d H:i:s')]
        );

        $out = $this->call('ajax_members_list', ['conversation_id' => $room]);

        $this->assertTrue($out['ok']);
        $byId = [];
        foreach ($out['members'] as $m) {
            $byId[(int) $m['user_id']] = $m;
        }
        $this->assertFalse($byId[43]['removable']);
        $this->assertTrue($byId[42]['removable']);
    }

    // --- mute ----------------------------------------------------------------

    public function testAChatAdminMutesSomeoneAndItStopsPostingEverywhere(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $room1 = $this->room('One');
        $room2 = $this->room('Two');

        $result = $this->moderation()->mute(43, 10, 'cool it');
        $this->assertTrue($result['ok']);

        $this->actAs(43, [3]);
        $this->assertFalse($this->messages()->send($room1, 'hi')['ok']);
        $this->assertFalse($this->messages()->send($room2, 'hi')['ok']);
        $this->assertSame("You've been muted", $this->access()->why_not_post($this->access()->conversation($room1)));
    }

    public function testAMuteExpiresAndPostingWorksAgain(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $id = $this->moderation()->mute(43, 5, '')['id'];
        $this->db->update(
            'UPDATE chat_mutes SET until = :u WHERE chat_mutes_id = :id',
            ['u' => date('Y-m-d H:i:s', time() - 3600), 'id' => $id]
        );
        $room = $this->room();

        $this->actAs(43, [3]);
        $this->assertTrue($this->messages()->send($room, 'back')['ok']);
    }

    public function testANonAdminCannotMute(): void
    {
        $this->actAs(43, [3]);

        $result = $this->moderation()->mute(44, null, '');

        $this->assertFalse($result['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_mutes', [], true)['n']);
    }

    public function testSelfMuteIsRefused(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);

        $result = $this->moderation()->mute(900, null, '');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't mute yourself", $result['message']);
    }

    public function testANonSuperUserCannotMuteASuperUser(): void
    {
        $this->grantSuperUser(43);
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]); // chat admin, not a super user

        $result = $this->moderation()->mute(43, null, '');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't mute a Super User", $result['message']);
    }

    public function testASuperUserCanMuteASuperUser(): void
    {
        $this->grantSuperUser(43);
        $this->actAs(1, [1]);

        $result = $this->moderation()->mute(43, null, '');

        $this->assertTrue($result['ok']);
    }

    public function testANewMuteReplacesTheOldOneRatherThanStacking(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $this->moderation()->mute(43, 5, 'first');

        $this->moderation()->mute(43, 10, 'second');

        $this->assertSame(
            1,
            (int) $this->db->select(
                'SELECT COUNT(*) AS n FROM chat_mutes WHERE user_id = 43 AND lifted_at IS NULL',
                [],
                true
            )['n']
        );
        $this->assertTrue($this->access()->is_muted(43));
    }

    public function testUnmuteLetsThemPostAgain(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $this->moderation()->mute(43, null, '');
        $room = $this->room();

        $result = $this->moderation()->unmute(43);
        $this->assertTrue($result['ok']);

        $this->actAs(43, [3]);
        $this->assertTrue($this->messages()->send($room, 'back')['ok']);
    }

    public function testUnmutingSomeoneNotMutedIsHarmless(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);

        $result = $this->moderation()->unmute(43);

        $this->assertTrue($result['ok']);
    }

    public function testANonAdminCannotUnmute(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $this->moderation()->mute(43, null, '');

        $this->actAs(44, [3]);
        $this->moderation()->unmute(43);

        $this->assertTrue($this->access()->is_muted(43), 'a non-admin cannot lift a mute');
    }

    // --- handle_report ---------------------------------------------------------

    public function testHandleReportRemoveDeletesTheMessageAndClosesTheReport(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $this->actAs(43, [3]);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $report_id = $this->reportAs(44, $mid, '')['id'];

        $this->actAs(42, [3]);
        $result = $this->moderation()->handle_report($report_id, 'remove');

        $this->assertTrue($result['ok']);
        $this->assertTrue($this->messages()->message($mid)['deleted']);
        $row = $this->db->select('SELECT * FROM chat_reports WHERE chat_reports_id = :id', ['id' => $report_id], true);
        $this->assertSame('removed', $row['status']);
        $this->assertSame(42, (int) $row['handled_by']);
        $this->assertNotNull($row['handled_at']);
    }

    public function testHandleReportClosesEveryOtherOpenReportOnTheSameMessage(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $r1 = $this->reportAs(43, $mid, 'a')['id'];
        $r2 = $this->reportAs(44, $mid, 'b')['id'];

        $this->moderation()->handle_report($r1, 'dismiss');

        $row1 = $this->db->select('SELECT status FROM chat_reports WHERE chat_reports_id = :id', ['id' => $r1], true);
        $row2 = $this->db->select('SELECT status FROM chat_reports WHERE chat_reports_id = :id', ['id' => $r2], true);
        $this->assertSame('dismissed', $row1['status']);
        $this->assertSame('dismissed', $row2['status']);
    }

    public function testHandleReportDismissLeavesTheMessageAlone(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'fine actually')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $result = $this->moderation()->handle_report($report_id, 'dismiss');

        $this->assertTrue($result['ok']);
        $this->assertFalse($this->messages()->message($mid)['deleted']);
        $row = $this->db->select('SELECT status FROM chat_reports WHERE chat_reports_id = :id', ['id' => $report_id], true);
        $this->assertSame('dismissed', $row['status']);
    }

    public function testARoomAdminCannotHandleAReportInARoomTheyDoNotRun(): void
    {
        $roomA = $this->room('A');
        $roomB = $this->room('B');
        $this->makeAdmin($roomB, 43);
        $mid = $this->messages()->send($roomA, 'off topic')['id'];
        $report_id = $this->reportAs(44, $mid, '')['id'];

        $this->actAs(43, [3]); // admin of roomB only
        $result = $this->moderation()->handle_report($report_id, 'remove');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't handle reports in this conversation", $result['message']);
        $this->assertFalse($this->messages()->message($mid)['deleted']);
    }

    /** Readability first: a report in a conversation I cannot read is not there. */
    public function testHandlingAReportInAConversationICannotReadAnswersNotThere(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id']; // 42 runs it
        $mid = $this->messages()->send($group, 'off topic')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $this->user(45, 'Dan', 'Brown');
        $this->actAs(45, [3]); // not in the group, not a chat admin
        $result = $this->moderation()->handle_report($report_id, 'dismiss');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
        $row = $this->db->select('SELECT status FROM chat_reports WHERE chat_reports_id = :id', ['id' => $report_id], true);
        $this->assertSame('open', $row['status']);
    }

    public function testAReportReasonHoldingALinkReachesTheBellInert(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $room = $this->room();
        $mid = $this->messages()->send($room, 'off topic')['id'];

        $this->reportAs(43, $mid, 'see <a href="https://evil.example">this</a> & that');

        $this->assertNotSame([], $this->bells->added);
        foreach ($this->bells->added as $bell) {
            $this->assertSame('see &lt;a href="https://evil.example"&gt;this&lt;/a&gt; &amp; that', $bell['content']);
            $this->assertStringNotContainsString('<a', $bell['content']);
        }
    }

    public function testHandlingAnAlreadyHandledReportIsRefused(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];
        $this->moderation()->handle_report($report_id, 'dismiss');

        $result = $this->moderation()->handle_report($report_id, 'remove');

        $this->assertFalse($result['ok']);
        $this->assertSame('This report has already been handled', $result['message']);
    }

    public function testHandlingAMissingReportIsRefused(): void
    {
        $result = $this->moderation()->handle_report(999999, 'dismiss');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testHandlingWithAnInvalidActionIsRefused(): void
    {
        $room = $this->room();
        $mid = $this->messages()->send($room, 'x')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        $result = $this->moderation()->handle_report($report_id, 'wat');

        $this->assertFalse($result['ok']);
    }

    // --- open_reports ------------------------------------------------------------

    public function testOpenReportsListsOnlyOpenOnesNewestFirst(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid1 = $this->messages()->send($room, 'one')['id'];
        $mid2 = $this->messages()->send($room, 'two')['id'];
        $r1 = $this->reportAs(43, $mid1, '')['id'];
        $r2 = $this->reportAs(43, $mid2, '')['id'];
        $this->moderation()->handle_report($r1, 'dismiss');

        $open = $this->moderation()->open_reports();

        $this->assertSame([$r2], array_map('intval', array_column($open, 'chat_reports_id')));
        $this->assertSame($room, (int) $open[0]['conversation_id']);
    }

    public function testOpenReportsFiltersByConversationId(): void
    {
        $roomA = $this->room('A');
        $roomB = $this->room('B');
        $midA = $this->messages()->send($roomA, 'a')['id'];
        $midB = $this->messages()->send($roomB, 'b')['id'];
        $this->reportAs(43, $midA, '');
        $rB = $this->reportAs(43, $midB, '')['id'];

        $open = $this->moderation()->open_reports(['conversation_id' => $roomB]);

        $this->assertSame([$rB], array_map('intval', array_column($open, 'chat_reports_id')));
    }

    // --- ajax_members_list ---------------------------------------------------------

    public function testAjaxMembersListIsOnlyForAModerator(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);

        $out = $this->call('ajax_members_list', ['conversation_id' => $room]);
        $this->assertTrue($out['ok']);
        $this->assertContains(42, array_map('intval', array_column($out['members'], 'user_id')));

        $this->actAs(43, [3]);
        $refused = $this->call('ajax_members_list', ['conversation_id' => $room]);
        $this->assertFalse($refused['ok']);
    }

    // --- ajax_mute / ajax_unmute / ajax_report_handle front doors -------------------

    public function testAjaxMuteAndUnmuteFrontMuteAndUnmute(): void
    {
        $this->actAs(900, [self::CHAT_ADMIN_ROLE]);
        $room = $this->room();

        $muted = $this->call('ajax_mute', ['user_id' => 43, 'minutes' => 5, 'reason' => 'cool it']);
        $this->assertTrue($muted['ok']);
        $this->assertTrue($this->access()->is_muted(43));

        $unmuted = $this->call('ajax_unmute', ['user_id' => 43]);
        $this->assertTrue($unmuted['ok']);
        $this->assertFalse($this->access()->is_muted(43));
    }

    public function testAjaxReportHandleFrontsHandleReport(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $report_id = $this->reportAs(43, $mid, '')['id'];

        // `decision`, never `action`: PostRouter reads action=ajax off the same post
        $out = $this->call('ajax_report_handle', ['report_id' => $report_id, 'action' => 'ajax', 'decision' => 'remove']);

        $this->assertTrue($out['ok']);
        $this->assertTrue($this->messages()->message($mid)['deleted']);
    }
}
