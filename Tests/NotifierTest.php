<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Who a message rings: the other members of a DM or group, the people an
 * @mention names, the people already in a thread — never the sender, never
 * someone who has blocked the sender, and a conversation's mute silences
 * everything but a mention.
 */
final class NotifierTest extends TestCase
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
        $this->user(45, 'Dan', 'Brown');
        $this->anyoneMayDm();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testTokenShape(): void
    {
        $this->assertSame('chat_c7_u42', Notifier::token(7, 42));
    }

    public function testADmRingsTheOtherMember(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $this->messages()->send($dm, 'Lunch at <b>noon</b>?');

        $this->assertCount(1, $this->bells->added);
        $bell = $this->bells->added[0];
        $this->assertSame([43], $bell['to']);
        $this->assertSame(42, $bell['author']);
        $this->assertSame('Ada Lovelace sent you a message', $bell['title']);
        $this->assertSame('Lunch at &lt;b&gt;noon&lt;/b&gt;?', $bell['content']);
        $this->assertSame('/chat/m~/c/' . $dm, $bell['link']);
        $this->assertSame(Notifier::token($dm, 43), $bell['token']);
    }

    public function testAGroupRingsEveryOtherMemberWithTheGroupsName(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id'];

        $this->messages()->send($group, 'hi all');

        $this->assertEqualsCanonicalizing([43, 44], $this->bells->recipients());
        $this->assertStringStartsWith('Ada Lovelace in ', $this->bells->added[0]['title']);
    }

    public function testContentIsTheFirst120Characters(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $this->messages()->send($dm, str_repeat('a', 200));

        $this->assertSame(str_repeat('a', 120), $this->bells->added[0]['content']);
    }

    public function testARoomMessageWithoutAMentionRingsNobody(): void
    {
        $room = $this->room();
        $this->actAs(43, [3]);
        $this->conversations()->mark_read($room, 0);
        $this->actAs(42, [3]);

        $this->messages()->send($room, 'morning everyone');

        $this->assertSame([], $this->bells->added);
    }

    public function testAMentionRingsThroughAConversationMute(): void
    {
        $room = $this->room('Lab');
        $this->actAs(43, [3]);
        $this->conversations()->set_muted($room, true);
        $this->actAs(42, [3]);

        $this->messages()->send($room, 'look @[Ben Franklin](user:43)');

        $this->assertSame([43], $this->bells->recipients());
        $this->assertSame('Ada Lovelace mentioned you in Lab', $this->bells->added[0]['title']);
        $this->assertSame('look @Ben Franklin', $this->bells->added[0]['content']);
    }

    public function testAMutedGroupStaysQuietWithoutAMention(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id'];
        $this->actAs(43, [3]);
        $this->conversations()->set_muted($group, true);
        $this->actAs(42, [3]);

        $this->messages()->send($group, 'hi all');

        $this->assertSame([44], $this->bells->recipients());
    }

    public function testSomeoneWhoBlockedMeGetsNothing(): void
    {
        $group = $this->conversations()->start_direct([43, 44])['id'];
        $this->block(43, 42);

        $this->messages()->send($group, 'hi all @[Ben Franklin](user:43)');

        $this->assertSame([44], $this->bells->recipients());
    }

    public function testAThreadReplyRingsTheAuthorAndEarlierRepliersButNotMe(): void
    {
        $room = $this->room();
        $this->actAs(43, [3]);
        $top = $this->messages()->send($room, 'question')['id'];
        $this->actAs(44, [3]);
        $this->messages()->send($room, 'first answer', $top);
        $this->actAs(42, [3]);
        $this->messages()->send($room, 'my earlier answer', $top);
        $this->bells->added = [];

        $this->actAs(45, [3]);
        $this->messages()->send($room, 'late answer', $top);
        $this->assertEqualsCanonicalizing([42, 43, 44], $this->bells->recipients());
        $this->assertSame('Dan Brown replied in a thread', $this->bells->added[0]['title']);

        $this->bells->added = [];
        $this->actAs(42, [3]);
        $this->messages()->send($room, 'and again', $top);
        $this->assertEqualsCanonicalizing([43, 44, 45], $this->bells->recipients());
    }

    public function testANewBellReplacesTheOldOneForTheSameConversation(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];
        $token = Notifier::token($dm, 43);

        $this->messages()->send($dm, 'first');
        $this->messages()->send($dm, 'second');

        $this->assertSame(['delete:' . $token, 'add:' . $token, 'delete:' . $token, 'add:' . $token], $this->bells->calls);
    }

    public function testQuotesInContentAreLeftAlone(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $this->messages()->send($dm, 'It\'s "fine" & <ok>');

        $this->assertSame('It\'s "fine" &amp; &lt;ok&gt;', $this->bells->added[0]['content']);
    }

    public function testAMentionInTheBellShowsTheRealName(): void
    {
        $room = $this->room('Lab');

        $this->messages()->send($room, 'hi @[Someone Else](user:43)');

        $this->assertSame('hi @Ben Franklin', $this->bells->added[0]['content']);
    }
}
