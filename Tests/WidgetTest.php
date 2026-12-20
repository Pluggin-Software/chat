<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Settings;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard widget (Chat::widget(), Task 7): the unread rows it shows,
 * the count in its header, the five-row cap, that a conversation I cannot
 * read never appears, that a preview is the opened text (never the sealed
 * `esx2:` body) and names a deleted latest message rather than printing a
 * bare "Name: ", the empty state, and the DM/mention marker (with its own
 * text for a screen reader, not just a title on an aria-hidden dot). Built
 * over ChatHarness/ChatParts the same way EndpointsTest and
 * ConversationsTest are — real messages through Messages::send() so a
 * preview is opened from a body actually sealed with this test's own
 * Sealer. 'widget' is left out of RequestSurfaceTest's handlers() sweep
 * (its refusal is '' with no status change, not that sweep's ajax_* 401
 * JSON shape), so the signed-out and Guest refusals, each with the same
 * "nothing was written" guarantee that sweep makes for every other
 * handler, are this file's own testSignedOutGetsNothing /
 * testAGuestGetsNothing.
 */
final class WidgetTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** Every table a handler could write (RequestSurfaceTest::TABLES, kept with this file's own refusal tests). */
    private const TABLES = [
        'chat_conversations', 'chat_members', 'chat_messages', 'chat_tokens', 'chat_mentions',
        'chat_reactions', 'chat_attachments', 'chat_blocks', 'chat_mutes', 'chat_reports',
        'chat_export_log', 'chat_records_officers', 'chat_typing', 'core_flood', 'core_settings',
    ];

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
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        $before = $this->counts();

        $this->assertSame('', $this->chat->widget());
        $this->assertSame($before, $this->counts(), "widget() wrote something for a caller with no account");
    }

    public function testAGuestGetsNothing(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        Guest::start('chat_test', 5, ['label' => 'Visitor']);
        $before = $this->counts();

        $this->assertSame('', $this->chat->widget());
        $this->assertSame($before, $this->counts(), "widget() wrote something for a Guest");
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = (int) $this->db->select("SELECT COUNT(*) AS n FROM {$table}", [], true)['n'];
        }

        return $counts;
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

    /**
     * A message from today shows its time, an older one its date — decided
     * against the widget's clock in the site's zone, pinned here either
     * side of midnight so the test cannot flake on when it runs.
     */
    public function testTheTimeIsTheClockOnTheSameDayAndTheDateAfterMidnight(): void
    {
        $zone = new \DateTimeZone((string) ($this->core->config['timezone'] ?? 'America/New_York'));
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);
        $this->actAs(43, [3]);
        $id = $this->messages()->send($room, 'late one')['id'];
        $this->actAs(42, [3]);

        $sent = new \DateTimeImmutable('2026-03-14 23:59:30', $zone);
        $this->db->update('UPDATE chat_messages SET created_at = :t WHERE chat_messages_id = :id',
            ['t' => date('Y-m-d H:i:s', $sent->getTimestamp()), 'id' => $id]);

        $clock = new \ReflectionProperty($this->chat, 'clock');

        $clock->setValue($this->chat, static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-03-14 23:59:59', $zone));
        $this->assertStringContainsString('11:59 pm', $this->chat->widget());

        $clock->setValue($this->chat, static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-03-15 00:00:01', $zone));
        $html = $this->chat->widget();
        $this->assertStringContainsString('Mar 14', $html);
        $this->assertStringNotContainsString('11:59 pm', $html);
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

    public function testPreviewOfADeletedLatestMessageNamesItRatherThanLeavingItBlank(): void
    {
        $room = $this->room('Buoys');
        $this->conversations()->mark_read($room, 0);

        // the first message keeps the room unread (deleted ones don't count,
        // Conversations::unread_counts()); the SECOND is the latest message
        // the widget previews, and it is the one deleted.
        $this->actAs(43, [3]);
        $this->messages()->send($room, 'first, still unread');
        $id = $this->messages()->send($room, 'oops wrong room')['id'];
        // Messages::delete() isn't built until the stage-2 edit/delete task;
        // the column it will set is already in the schema (Presenter reads
        // deleted_at), so the test sets it directly.
        $this->db->update(
            'UPDATE chat_messages SET deleted_at = :now WHERE chat_messages_id = :id',
            ['now' => date('Y-m-d H:i:s'), 'id' => $id]
        );

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('Ben Franklin: This message was deleted.', $html);
        $this->assertStringNotContainsString('Ben Franklin: oops wrong room', $html);
        $this->assertStringNotContainsString('esx2:', $html);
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

    public function testADmRowAlwaysCarriesTheMarkerAndItsScreenReaderText(): void
    {
        $dm = $this->conversations()->start_direct([43])['id'];

        $this->actAs(43, [3]);
        $this->messages()->send($dm, 'hi there');

        $this->actAs(42, [3]);
        $html = $this->chat->widget();

        $this->assertStringContainsString('cw-marker', $html);
        $this->assertStringContainsString('<span class="cw-sr-only">direct message or mention</span>', $html);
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
        $this->assertStringNotContainsString('cw-sr-only', $plain);

        $this->actAs(43, [3]);
        $this->messages()->send($room, '@[Ada](user:42) look at this');

        $this->actAs(42, [3]);
        $marked = $this->chat->widget();
        $this->assertStringContainsString('cw-marker', $marked);
        $this->assertStringContainsString('<span class="cw-sr-only">direct message or mention</span>', $marked);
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
