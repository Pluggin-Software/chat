<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard widget (Chat::widget(), Task 7): the unread rows it shows,
 * the count in its header, the five-row cap, that a conversation I cannot
 * read never appears, that a preview is the opened text (never the sealed
 * `esx2:` body), the empty state, and the DM/mention marker. Built over
 * ChatHarness/ChatParts the same way EndpointsTest and ConversationsTest
 * are — real messages through Messages::send() so a preview is opened from
 * a body actually sealed with this test's own Sealer.
 */
final class WidgetTest extends TestCase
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
        $this->anyoneMayDm();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testWidgetIsOnItsRequestSurface(): void
    {
        $this->assertContains('widget', Chat::REQUEST_METHODS);
    }

    public function testSignedOutGetsNothing(): void
    {
        $this->actAs(0, []);

        $this->assertSame('', $this->chat->widget());
    }

    public function testCountIsConversationsWithUnreadNotMessages(): void
    {
        $a = $this->room('Buoys');
        $b = $this->room('Weather');
        $this->conversations()->mark_read($a, 0);
        $this->conversations()->mark_read($b, 0);

        $this->actAs(43, [3]);
        $this->messages()->send($a, 'one');
        $this->messages()->send($a, 'two');
        $this->messages()->send($a, 'three');
        $this->messages()->send($b, 'four');

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        // two CONVERSATIONS carry unread, even though three messages sit in one of them
        $this->assertStringContainsString('aria-label="2 unread conversations"', $html);
        $this->assertSame(2, substr_count($html, 'class="cw-unread"'));
    }

    public function testAtMostFiveRowsShowEvenWithMoreUnreadConversations(): void
    {
        $rooms = [];
        for ($i = 0; $i < 6; $i++) {
            $rooms[] = $room = $this->room('Room ' . $i);
            $this->conversations()->mark_read($room, 0);
        }

        $this->actAs(43, [3]);
        foreach ($rooms as $room) {
            $this->messages()->send($room, 'hello');
        }

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('aria-label="6 unread conversations"', $html);
        $this->assertSame(5, substr_count($html, 'class="cw-row-link"'));
    }

    public function testAConversationICannotReadNeverAppears(): void
    {
        $this->actAs(42, [3]);

        // a room gated to a role I don't hold, with an unread message in it
        $this->db->insert(
            "INSERT INTO chat_conversations (kind, name, slug, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('room', 'Secret Ops', 'secret-ops', '', '777', '', 43, :now)",
            ['now' => date('Y-m-d H:i:s')]
        );
        $secretId = (int) $this->db->pdo->lastInsertId();
        $this->db->insert(
            'INSERT INTO chat_messages (conversation_id, parent_id, user_id, body, created_at, changed_at)
             VALUES (:c, 0, 43, :body, :now, :now2)',
            ['c' => $secretId, 'body' => 'classified', 'now' => date('Y-m-d H:i:s'), 'now2' => date('Y-m-d H:i:s')]
        );
        $this->db->update(
            'UPDATE chat_conversations SET last_message_id = :m WHERE chat_conversations_id = :c',
            ['m' => (int) $this->db->pdo->lastInsertId(), 'c' => $secretId]
        );

        $html = $this->chat->widget();

        $this->assertStringNotContainsString('Secret Ops', $html);
        $this->assertStringNotContainsString('classified', $html);
        $this->assertStringContainsString("You're all caught up", $html);
    }

    public function testPreviewIsTheOpenedTextNeverTheSealedBody(): void
    {
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);

        $this->actAs(43, [3]);
        $this->messages()->send($room, 'the buoy is back online');

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('Ben Franklin: the buoy is back online', $html);
        $this->assertStringNotContainsString('esx2:', $html);
    }

    public function testPreviewIsTruncatedAtSixtyCharactersWithAnEllipsis(): void
    {
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);

        $body = str_repeat('a', 80);
        $this->actAs(43, [3]);
        $this->messages()->send($room, $body);

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('Ben Franklin: ' . str_repeat('a', 60) . "\xE2\x80\xA6", $html);
        $this->assertStringNotContainsString($body, $html);
    }

    public function testEmptyStateShowsTheTwoMostRecentConversationsLinked(): void
    {
        $a = $this->room('Buoys');
        $b = $this->room('Weather');
        $this->conversations()->mark_read($a, 0);
        $this->conversations()->mark_read($b, 0);

        $this->actAs(43, [3]);
        $lastA = $this->messages()->send($a, 'all quiet')['id'];
        $lastB = $this->messages()->send($b, 'also quiet')['id'];

        $this->actAs(42, [3]);
        $this->conversations()->mark_read($a, $lastA);
        $this->conversations()->mark_read($b, $lastB);

        $html = $this->chat->widget();

        $this->assertStringNotContainsString('dw-count', $html);
        $this->assertStringContainsString("You're all caught up", $html);
        $this->assertStringContainsString('cw-recent', $html);
        $this->assertStringContainsString('Buoys', $html);
        $this->assertStringContainsString('Weather', $html);
        $this->assertSame(2, substr_count($html, '<li><a href='));
    }

    public function testEmptyStateWithNoConversationsAtAllShowsNoRecentList(): void
    {
        $html = $this->chat->widget();

        $this->assertStringContainsString("You're all caught up", $html);
        $this->assertStringNotContainsString('cw-recent', $html);
    }

    public function testADmRowAlwaysCarriesTheMarker(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $this->actAs(43, [3]);
        $this->messages()->send($dm, 'hi there');

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('cw-marker', $html);
    }

    public function testARoomRowIsMarkedOnlyAfterAnUnreadMentionOfMe(): void
    {
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);

        $this->actAs(43, [3]);
        $this->messages()->send($room, 'no mention here');

        $this->actAs(42, [3]);
        $plain = $this->chat->widget();
        $this->assertStringNotContainsString('cw-marker', $plain);

        $this->actAs(43, [3]);
        $this->messages()->send($room, '@[Ada](user:42) look at this');

        $this->actAs(42, [3]);
        $marked = $this->chat->widget();
        $this->assertStringContainsString('cw-marker', $marked);
    }

    public function testRendersTheSharedFrameElements(): void
    {
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);
        $this->actAs(43, [3]);
        $this->messages()->send($room, 'hello');

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('dw-body', $html);
        $this->assertStringContainsString('fa-comments', $html);
    }
}
