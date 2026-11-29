<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Presence;
use estuaries\Settings;
use estuaries_modules\Chat\Online;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Who's online (1.1.0), over core's estuaries\Presence: the poll answers
 * `online`, the people among those I could message (DM/group partners plus
 * whoever the DM rule allows, minus blocks either way) seen within
 * Presence::WINDOW and not hidden; "Appear offline" is ajax_presence_hidden.
 * Chat never stamps anybody itself: the bell does, on every page.
 */
final class PresenceTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** The role a role-limited room is read by, held by me (42) in these tests. */
    private const STAFF = 7;

    protected function setUp(): void
    {
        $this->setUpChat(42, [3, self::STAFF]);
        Settings::forget();
        Presence::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->grant(42, self::STAFF);
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
        Presence::forget();
    }

    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out, "{$method}() answered a non-string");
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    private function grant(int $user_id, int $role): void
    {
        $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:u, :r)', ['u' => $user_id, 'r' => $role]);
    }

    /** A core_presence row, as the bell's Presence::touch() would leave it $ago seconds back. */
    private function seen(int $user_id, int $ago = 0, int $hidden = 0): void
    {
        $this->db->insert(
            'INSERT INTO core_presence (user_id, last_seen, hidden) VALUES (:u, :t, :h)',
            ['u' => $user_id, 't' => date('Y-m-d H:i:s', time() - $ago), 'h' => $hidden]
        );
    }

    /** A staff member: a name, the STAFF role, seen just now. */
    private function staff(int $id, string $first, string $last = 'Staff'): void
    {
        $this->user($id, $first, $last);
        $this->grant($id, self::STAFF);
        $this->seen($id);
    }

    private function onlineIds(array $answer): array
    {
        $this->assertArrayHasKey('online', $answer);
        $ids = array_column($answer['online'], 'id');
        sort($ids);

        return $ids;
    }

    private function presenceOff(): void
    {
        $this->db->insert(
            "INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES ('presence', 'off', :now)",
            ['now' => date('Y-m-d H:i:s')]
        );
        Settings::forget();
    }

    /**
     * A group, written straight to the tables: ajax_start would refuse a
     * member the DM rule excludes, and a group can still hold one (they
     * were added before a room changed, say).
     */
    private function group(array $user_ids): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert(
            "INSERT INTO chat_conversations (kind, name, slug, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('group', '', NULL, '', '', '', 42, :now)",
            ['now' => $now]
        );
        $id = (int) $this->db->pdo->lastInsertId();
        foreach ($user_ids as $uid) {
            $this->db->insert(
                "INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, joined_at)
                 VALUES (:c, :u, 'member', 0, 0, 0, :now)",
                ['c' => $id, 'u' => $uid, 'now' => $now]
            );
        }

        return $id;
    }

    private static function boot(string $html): array
    {
        $found = preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m);
        self::assertSame(1, $found, 'no boot script on the page');
        $boot = json_decode(trim($m[1]), true);
        self::assertIsArray($boot, 'the boot JSON does not parse');

        return $boot;
    }

    /* ------------------------------------------------------- who is listed */

    public function testThePollListsExactlyTheCandidatesWhoAreOnline(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');                       // shares the staff room, online
        $this->user(44, 'Cleo', 'Stale');              // shares it, but last seen long ago
        $this->grant(44, self::STAFF);
        $this->seen(44, Presence::WINDOW + 60);
        $this->user(45, 'Dan', 'Never');               // shares it, never seen at all
        $this->grant(45, self::STAFF);
        $this->user(46, 'Eve', 'Group');               // no room in common, but in a group with me
        $this->seen(46);
        $this->group([42, 43, 46]);

        $poll = $this->call('ajax_poll', ['conversation_id' => 0]);

        $this->assertSame([43, 46], $this->onlineIds($poll));
        $names = array_column($poll['online'], 'name', 'id');
        $this->assertSame('Ben Staff', $names[43]);
        $this->assertSame('Eve Group', $names[46]);
    }

    public function testMyselfIsNeverListed(): void
    {
        $this->room();
        $this->seen(42);

        $this->assertSame([], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testSomeoneTheDmRuleExcludesIsNotListed(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->user(43, 'Ben', 'Outside');             // online, no room in common, no conversation
        $this->seen(43);

        $this->assertSame([], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testAnyoneMayDmListsEveryoneOnline(): void
    {
        $this->anyoneMayDm();
        $this->user(43, 'Ben', 'Outside');
        $this->seen(43);

        $this->assertSame([43], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testABlockEitherWayIsNeverListed(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');                       // fine
        $this->staff(44, 'Cleo');                      // I blocked them
        $this->staff(45, 'Dan');                       // they blocked me
        $this->staff(46, 'Eve');                       // a DM partner I blocked later
        $this->call('ajax_start', ['user_ids' => [46]]);
        $this->block(42, 44);
        $this->block(45, 42);
        $this->block(42, 46);

        $this->assertSame([43], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testSomeoneHiddenIsNeverListed(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');
        $this->user(44, 'Cleo', 'Hidden');
        $this->grant(44, self::STAFF);
        $this->seen(44, 0, 1);

        $this->assertSame([43], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testRemovedFromTheOnlySharedRoomIsNotListed(): void
    {
        $room = $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');
        $this->db->insert(
            "INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, joined_at, removed_at)
             VALUES (:c, 43, 'member', 0, 0, 0, :now, :now2)",
            ['c' => $room, 'now' => date('Y-m-d H:i:s'), 'now2' => date('Y-m-d H:i:s')]
        );

        $this->assertSame([], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testTheBootstrapAnswersOnlineToo(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');

        $this->assertSame([43], $this->onlineIds($this->call('ajax_bootstrap')));
    }

    public function testTheCandidatesAreCappedWithPartnersFirst(): void
    {
        $this->anyoneMayDm();
        for ($id = 100; $id < 100 + Online::CANDIDATE_LIMIT + 10; $id++) {
            $this->user($id, 'Person', (string) $id);
            $this->seen($id);
        }
        // the newest account, beyond the cap by id, is a DM partner
        $partner = 100 + Online::CANDIDATE_LIMIT + 9;
        $this->call('ajax_start', ['user_ids' => [$partner]]);

        $ids = $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0]));

        $this->assertCount(Online::CANDIDATE_LIMIT, $ids);
        $this->assertContains($partner, $ids);
    }

    /**
     * On a site with far more accounts than the cap, the people online are
     * found from who is online, not from the first accounts by id: a
     * high-numbered person who shares a room still shows, under either DM rule.
     */
    public function testAnOnlinePersonWithAHighIdShowsOnABigSite(): void
    {
        $this->room('Staff', (string) self::STAFF);
        for ($id = 100; $id < 100 + Online::CANDIDATE_LIMIT * 3; $id++) {
            $this->user($id, 'Person', (string) $id);
            $this->grant($id, self::STAFF);
        }
        $high = 100 + Online::CANDIDATE_LIMIT * 3 - 1;
        $this->seen($high);
        $this->seen(101);

        $this->assertSame([101, $high], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));

        $this->anyoneMayDm();
        $this->assertSame([101, $high], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testTheCapAppliesAfterFiltering(): void
    {
        $this->room('Staff', (string) self::STAFF);
        // 60 online outsiders (no room in common), then 55 online colleagues
        for ($id = 100; $id < 160; $id++) {
            $this->user($id, 'Outsider', (string) $id);
            $this->seen($id);
        }
        for ($id = 200; $id < 255; $id++) {
            $this->staff($id, 'Colleague', (string) $id);
        }

        $ids = $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0]));

        $this->assertCount(Online::CANDIDATE_LIMIT, $ids);
        $this->assertSame([], array_values(array_filter($ids, static fn(int $id): bool => $id < 200)));
    }

    /**
     * Online now lists only entries with can_dm: each one must open through
     * ajax_start, the path a click takes. A group-only partner the DM rule
     * refuses is still online (a dot in the group), but can_dm false.
     */
    public function testEveryOnlineNowEntryCanBeStarted(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');                       // shares the room
        $this->staff(44, 'Cleo');                      // shares it, and a DM partner
        $this->call('ajax_start', ['user_ids' => [44]]);
        $this->user(45, 'Dan', 'Group');               // only in a group with me
        $this->seen(45);
        $this->group([42, 43, 45]);

        $online = array_column($this->call('ajax_poll', ['conversation_id' => 0])['online'], null, 'id');
        $ids = array_keys($online);
        sort($ids);
        $this->assertSame([43, 44, 45], $ids);
        $this->assertTrue($online[43]['can_dm']);
        $this->assertTrue($online[44]['can_dm']);
        $this->assertFalse($online[45]['can_dm']);

        foreach ($online as $id => $person) {
            if (!$person['can_dm']) {
                continue;
            }
            $started = $this->call('ajax_start', ['user_ids' => [$id]]);
            $this->assertTrue($started['ok'], "Online now lists {$person['name']}, whom ajax_start refuses");
        }
        $this->assertFalse($this->call('ajax_start', ['user_ids' => [45]])['ok'], 'the group-only partner really is refused');
    }

    /** The cap keeps the most recently seen, so the same people stay listed from poll to poll. */
    public function testTheCapKeepsTheMostRecentlySeen(): void
    {
        $this->anyoneMayDm();
        for ($id = 100; $id < 100 + Online::CANDIDATE_LIMIT + 10; $id++) {
            $this->user($id, 'Person', (string) $id);
            // a higher id was seen more recently, all within the window, so
            // an id-order cut and a last_seen cut keep different people
            $this->seen($id, 100 + Online::CANDIDATE_LIMIT + 9 - $id);
        }

        $ids = $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0]));

        $this->assertSame(range(110, 100 + Online::CANDIDATE_LIMIT + 9), $ids);
    }

    public function testAViewerRemovedFromTheOnlySharedRoomSeesNobodyFromIt(): void
    {
        $room = $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');
        $this->db->insert(
            "INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, joined_at, removed_at)
             VALUES (:c, 42, 'member', 0, 0, 0, :now, :now2)",
            ['c' => $room, 'now' => date('Y-m-d H:i:s'), 'now2' => date('Y-m-d H:i:s')]
        );

        $this->assertSame([], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testChatStampsNobodyItself(): void
    {
        $this->room();
        $this->call('ajax_poll', ['conversation_id' => 0]);
        $this->call('ajax_bootstrap');

        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_presence', [], true)['n']);
    }

    /* ----------------------------------------------------- the query cost */

    public function testThePollCostsTheSameQueriesHoweverManyCandidates(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->room('Open');
        $this->staff(43, 'Ben');
        $this->call('ajax_start', ['user_ids' => [43]]);
        $count = function (): int {
            $before = $_SESSION['db_hits'];
            $poll = $this->call('ajax_poll', ['conversation_id' => 0]);
            $this->assertNotSame([], $poll['online']);

            return $_SESSION['db_hits'] - $before;
        };
        $count(); // the settings cache and the table guard are read once a request
        $one = $count();

        for ($id = 50; $id < 70; $id++) {
            $this->staff($id, 'Person' . $id);
        }
        // a big site: far more accounts than the cap, most of them not online
        for ($id = 300; $id < 300 + Online::CANDIDATE_LIMIT * 4; $id++) {
            $this->user($id, 'Offline', (string) $id);
            $this->grant($id, self::STAFF);
        }
        $this->seen(300 + Online::CANDIDATE_LIMIT * 4 - 1);
        $this->call('ajax_start', ['user_ids' => [50]]);
        $this->call('ajax_start', ['user_ids' => [51, 52, 53]]);
        $this->block(42, 60);

        $this->assertSame($one, $count());
        $this->assertCount(21, $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    /* ---------------------------------------------------- presence is off */

    public function testPresenceOffAnswersNobodyAndThePageSaysSo(): void
    {
        $this->presenceOff();
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');

        $this->assertSame([], $this->call('ajax_poll', ['conversation_id' => 0])['online']);
        $this->assertSame([], $this->call('ajax_bootstrap')['online']);

        $boot = self::boot($this->chat->rout_index([], []));
        $this->assertFalse($boot['presence_on']);
        $this->assertFalse($boot['me_hidden']);
        $this->assertStringNotContainsString('data-list-menu="presence"', $this->chat->rout_index([], []));
    }

    public function testAppearOfflineWhilePresenceIsOffIsRefused(): void
    {
        $this->presenceOff();

        $answer = $this->call('ajax_presence_hidden', ['hidden' => '1']);

        $this->assertSame(['ok' => false, 'message' => \estuaries_modules\Chat\Chat::PRESENCE_OFF], $answer);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_presence', [], true)['n']);
    }

    public function testPresenceOnIsInTheBoot(): void
    {
        $html = $this->chat->rout_index([], []);
        $boot = self::boot($html);

        $this->assertTrue($boot['presence_on']);
        $this->assertFalse($boot['me_hidden']);
        $this->assertStringContainsString('data-list-menu="presence"', $html);
        $this->assertStringContainsString('Appear offline', $html);
    }

    /* ------------------------------------------------------ appear offline */

    public function testAppearOfflineRoundTrip(): void
    {
        $answer = $this->call('ajax_presence_hidden', ['hidden' => '1']);
        $this->assertSame(['ok' => true, 'hidden' => true], $answer);
        $this->assertTrue(Presence::is_hidden($this->core, 42));

        $html = $this->chat->rout_index([], []);
        $this->assertTrue(self::boot($html)['me_hidden']);
        $this->assertStringContainsString('Appear online', $html);

        $answer = $this->call('ajax_presence_hidden', ['hidden' => '0']);
        $this->assertSame(['ok' => true, 'hidden' => false], $answer);
        $this->assertFalse(Presence::is_hidden($this->core, 42));
        $this->assertFalse(self::boot($this->chat->rout_index([], []))['me_hidden']);
    }

    public function testAppearOfflineHidesMeFromSomeoneElse(): void
    {
        $this->room('Staff', (string) self::STAFF);
        $this->staff(43, 'Ben');
        $this->seen(42);

        $this->actAs(43, [3, self::STAFF]);
        $this->assertSame([42], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));

        $this->actAs(42, [3, self::STAFF]);
        $this->call('ajax_presence_hidden', ['hidden' => '1']);

        $this->actAs(43, [3, self::STAFF]);
        $this->assertSame([], $this->onlineIds($this->call('ajax_poll', ['conversation_id' => 0])));
    }

    public function testAppearOfflineOnlyEverChangesMe(): void
    {
        $this->user(43, 'Ben', 'Other');
        $this->seen(43);

        $this->call('ajax_presence_hidden', ['hidden' => '1', 'user_id' => 43]);

        $this->assertFalse(Presence::is_hidden($this->core, 43));
        $this->assertTrue(Presence::is_hidden($this->core, 42));
    }

    public function testAppearOfflineSignedOutIsRefused(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;

        $answer = $this->call('ajax_presence_hidden', ['hidden' => '1']);

        $this->assertSame(401, $this->chat->response_status);
        $this->assertFalse($answer['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_presence', [], true)['n']);
    }

    public function testAppearOfflineAsAGuestIsRefused(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        Guest::start('chat_test', 5, ['label' => 'Visitor']);

        $answer = $this->call('ajax_presence_hidden', ['hidden' => '1']);

        $this->assertSame(401, $this->chat->response_status);
        $this->assertFalse($answer['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_presence', [], true)['n']);
    }

    /* ------------------------------------------------------ the side list */

    public function testADirectMessageNamesItsPartner(): void
    {
        $this->anyoneMayDm();
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
        $this->call('ajax_start', ['user_ids' => [43]]);
        $this->call('ajax_start', ['user_ids' => [43, 44]]);

        $list = $this->call('ajax_bootstrap')['list'];
        $dm    = array_values(array_filter($list, static fn(array $c): bool => $c['kind'] === 'dm'))[0];
        $group = array_values(array_filter($list, static fn(array $c): bool => $c['kind'] === 'group'))[0];

        $this->assertSame(43, $dm['partner_id']);
        $this->assertSame(0, $group['partner_id']);
    }
}
