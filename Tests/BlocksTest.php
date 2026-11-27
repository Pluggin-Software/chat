<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Moderation::block()/unblock()/blocked_by_me(), and what a block changes
 * everywhere else in Chat: hidden from ajax_people, start_direct refused,
 * an existing DM refused both ways, and the blocked person's bells to me
 * stopping (all through Access and Notifier, which already enforce these
 * rules off chat_blocks — this is what writes and reads that table).
 */
final class BlocksTest extends TestCase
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

    // --- Moderation itself ------------------------------------------------

    public function testBlockingSomeoneIsIdempotent(): void
    {
        $m = $this->moderation();

        $m->block(43);
        $m->block(43);

        $this->assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_blocks', [], true)['n']);
        $this->assertSame([43], $m->blocked_by_me());
    }

    public function testBlockingSelfOrNobodyDoesNothing(): void
    {
        $m = $this->moderation();

        $m->block(42);
        $m->block(0);

        $this->assertSame([], $m->blocked_by_me());
    }

    public function testBlockingWithNobodySignedInDoesNothing(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;

        $this->moderation()->block(43);

        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_blocks', [], true)['n']);
    }

    public function testUnblockRemovesTheBlock(): void
    {
        $m = $this->moderation();
        $m->block(43);

        $m->unblock(43);

        $this->assertSame([], $m->blocked_by_me());
    }

    public function testUnblockingSomeoneNeverBlockedIsHarmless(): void
    {
        $this->moderation()->unblock(43);

        $this->assertSame([], $this->moderation()->blocked_by_me());
    }

    // --- what a block changes everywhere else -----------------------------

    public function testBlockHidesThePersonFromPeopleSearch(): void
    {
        $this->assertSame([43], array_column($this->call('ajax_people', ['q' => 'ben'])['people'], 'id'));

        $this->call('ajax_block', ['user_id' => 43]);

        $this->assertSame([], $this->call('ajax_people', ['q' => 'ben'])['people']);
    }

    public function testBlockRefusesStartingANewDirectMessage(): void
    {
        $this->call('ajax_block', ['user_id' => 43]);

        $out = $this->call('ajax_start', ['user_ids' => [43]]);

        $this->assertFalse($out['ok']);
        $this->assertSame("Someone you picked can't be messaged", $out['message']);
    }

    public function testBlockRefusesPostingInAnExistingDmBothWays(): void
    {
        $dm = $this->call('ajax_start', ['user_ids' => [43]])['conversation_id'];

        $this->call('ajax_block', ['user_id' => 43]);

        $mine = $this->call('ajax_send', ['conversation_id' => $dm, 'body' => 'hi']);
        $this->assertFalse($mine['ok']);
        $this->assertSame("You can't message this person", $mine['message']);

        $this->actAs(43, [3]);
        $theirs = $this->call('ajax_send', ['conversation_id' => $dm, 'body' => 'hi']);
        $this->assertFalse($theirs['ok']);
        $this->assertSame("You can't message this person", $theirs['message']);
    }

    public function testBlockStopsTheirMentionBellsToMe(): void
    {
        $room = $this->room();
        $this->call('ajax_block', ['user_id' => 43]);

        $this->actAs(43, [3]);
        $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'look @[Ada Lovelace](user:42)']);

        $this->assertSame([], $this->bells->added, 'I blocked the sender, so my mention bell never rings');
    }

    public function testBlockingMyselfIsRefused(): void
    {
        $out = $this->call('ajax_block', ['user_id' => 42]);

        $this->assertFalse($out['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_blocks', [], true)['n']);
    }

    public function testUnblockLetsAMessageGoThroughAgain(): void
    {
        $dm = $this->call('ajax_start', ['user_ids' => [43]])['conversation_id'];
        $this->call('ajax_block', ['user_id' => 43]);

        $this->call('ajax_unblock', ['user_id' => 43]);

        $out = $this->call('ajax_send', ['conversation_id' => $dm, 'body' => 'hi again']);
        $this->assertTrue($out['ok']);
    }

    // --- ajax_blocked: the "Blocked people" list --------------------------

    public function testAjaxBlockedListsWhoIveBlockedByName(): void
    {
        $this->user(44, 'Cleo', 'Patra');
        $this->call('ajax_block', ['user_id' => 43]);
        $this->call('ajax_block', ['user_id' => 44]);

        $out = $this->call('ajax_blocked');

        $this->assertTrue($out['ok']);
        $this->assertEqualsCanonicalizing(
            [43, 44],
            array_map('intval', array_column($out['blocked'], 'user_id'))
        );
        $this->assertEqualsCanonicalizing(
            ['Ben Franklin', 'Cleo Patra'],
            array_column($out['blocked'], 'name')
        );
    }

    public function testAjaxBlockedIsEmptyWhenNobodyIsBlocked(): void
    {
        $this->assertSame([], $this->call('ajax_blocked')['blocked']);
    }

    public function testAjaxBlockedOnlyEverListsMyOwnBlocks(): void
    {
        $this->call('ajax_block', ['user_id' => 43]);

        $this->actAs(43, [3]);
        $out = $this->call('ajax_blocked');

        $this->assertSame([], $out['blocked'], "someone else's blocks never show up in mine");
    }

    public function testAjaxBlockedRefusesASignedOutCaller(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;

        $out = $this->call('ajax_blocked');

        $this->assertSame(401, $this->chat->response_status);
        $this->assertFalse($out['ok']);
    }
}
