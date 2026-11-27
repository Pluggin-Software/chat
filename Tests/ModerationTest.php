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

    // --- report -------------------------------------------------------------

    public function testReportCreatesOneOpenRowAndBellsTheRoomsAdminAndChatAdmins(): void
    {
        $this->user(900, 'Chat', 'Admin');
        $this->grantChatAdmin(900);
        $room = $this->room();
        $this->makeAdmin($room, 43);
        $mid = $this->messages()->send($room, 'off topic')['id'];

        $out = $this->call('ajax_report', ['message_id' => $mid, 'reason' => 'spam']);

        $this->assertTrue($out['ok']);
        $this->assertSame(1, $this->reportCount());
        $row = $this->db->select('SELECT * FROM chat_reports LIMIT 1', [], true);
        $this->assertSame('open', $row['status']);
        $this->assertSame(42, (int) $row['reported_by']);
        $this->assertSame('spam', $row['reason']);
        $this->assertEqualsCanonicalizing(
            [43, 900],
            $this->bells->recipients(),
            'the room admin and the Chat Admin both hear about it, never the reporter'
        );
        $this->assertStringContainsString('?m=' . $mid, (string) $this->bells->added[0]['link']);
        $this->assertStringContainsString('A message was reported in', (string) $this->bells->added[0]['title']);
    }

    public function testASecondOpenReportByTheSamePersonOnTheSameMessageIsRefused(): void
    {
        $room = $this->room();
        $mid  = $this->messages()->send($room, 'off topic')['id'];
        $this->moderation()->report($mid, 'first');

        $result = $this->moderation()->report($mid, 'again');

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

        $result = $this->moderation()->report($mid, '');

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
        $mid   = $this->messages()->send($room, 'off topic')['id'];
        $first = $this->moderation()->report($mid, 'first')['id'];
        $this->moderation()->handle_report($first, 'dismiss');

        $result = $this->moderation()->report($mid, 'again');

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $this->reportCount());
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
        $report_id = $this->moderation()->report($mid, '')['id'];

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
        $this->actAs(43, [3]);
        $r1 = $this->moderation()->report($mid, 'a')['id'];
        $this->actAs(44, [3]);
        $r2 = $this->moderation()->report($mid, 'b')['id'];

        $this->actAs(42, [3]);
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
        $report_id = $this->moderation()->report($mid, '')['id'];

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
        $report_id = $this->moderation()->report($mid, '')['id'];

        $this->actAs(43, [3]); // admin of roomB only
        $result = $this->moderation()->handle_report($report_id, 'remove');

        $this->assertFalse($result['ok']);
        $this->assertSame("You can't handle reports in this conversation", $result['message']);
        $this->assertFalse($this->messages()->message($mid)['deleted']);
    }

    public function testHandlingAnAlreadyHandledReportIsRefused(): void
    {
        $room = $this->room();
        $this->makeAdmin($room, 42);
        $mid = $this->messages()->send($room, 'off topic')['id'];
        $report_id = $this->moderation()->report($mid, '')['id'];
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
        $report_id = $this->moderation()->report($mid, '')['id'];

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
        $r1 = $this->moderation()->report($mid1, '')['id'];
        $r2 = $this->moderation()->report($mid2, '')['id'];
        $this->moderation()->handle_report($r1, 'dismiss');

        $open = $this->moderation()->open_reports();

        $this->assertSame([$r2], array_map('intval', array_column($open, 'chat_reports_id')));
        $this->assertSame($room, (int) $open[0]['conversation_id']);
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
        $report_id = $this->moderation()->report($mid, '')['id'];

        $out = $this->call('ajax_report_handle', ['report_id' => $report_id, 'action' => 'remove']);

        $this->assertTrue($out['ok']);
        $this->assertTrue($this->messages()->message($mid)['deleted']);
    }
}
