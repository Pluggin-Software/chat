<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Presence;
use estuaries\Settings;
use estuaries_modules\Chat\Typing;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * "Ada is typing…" (1.2.0), carried by ajax_poll: `typing` main/thread marks
 * me (Typing::mark()), `stop` clears it, and every answer for an open
 * conversation names the others typing. Nobody appearing offline ever
 * shows; nobody who cannot post is marked; a mark lapses by itself.
 */
final class TypingTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    protected function setUp(): void
    {
        $this->setUpChat(42, [3]);
        Settings::forget();
        Presence::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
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

    private function poll(int $conversation_id, string $typing = '', int $thread_id = 0): array
    {
        return $this->call('ajax_poll', [
            'conversation_id' => $conversation_id, 'after_id' => 0, 'since' => '',
            'thread_id' => $thread_id, 'typing' => $typing,
        ]);
    }

    private function rows(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_typing', [], true)['n'];
    }

    private function as(int $user_id): void
    {
        $this->actAs($user_id, [3]);
    }

    public function testSomeoneTypingIsNamedToTheOthersButNotToThemselves(): void
    {
        $room = $this->room();

        $this->as(43);
        $mine = $this->poll($room, 'main');
        $this->assertSame([], $mine['typing']);

        $this->as(42);
        $this->assertSame(['Ben Franklin'], $this->poll($room)['typing']);
    }

    public function testStopAndSendingBothClearTheMarkAtOnce(): void
    {
        $room = $this->room();

        $this->as(43);
        $this->poll($room, 'main');
        $this->poll($room, 'stop');
        $this->as(42);
        $this->assertSame([], $this->poll($room)['typing']);

        $this->as(43);
        $this->poll($room, 'main');
        $this->assertTrue($this->call('ajax_send', ['conversation_id' => $room, 'body' => 'hello'])['ok']);
        $this->as(42);
        $this->assertSame([], $this->poll($room)['typing']);
    }

    public function testAMarkLapsesAfterTwoPollsAndALittleMore(): void
    {
        $room = $this->room();
        // default poll 3s: fresh for 8s
        $this->db->insert(
            'INSERT INTO chat_typing (conversation_id, user_id, thread_id, typed_at) VALUES (:c, 43, 0, :at)',
            ['c' => $room, 'at' => date('Y-m-d H:i:s', time() - 30)]
        );

        $this->assertSame([], $this->poll($room)['typing']);
    }

    public function testThreadTypingShowsInTheThreadNotTheConversation(): void
    {
        $room   = $this->room();
        $parent = (int) $this->call('ajax_send', ['conversation_id' => $room, 'body' => 'start a thread'])['message']['id'];

        $this->as(43);
        $this->poll($room, 'thread', $parent);

        $this->as(42);
        $this->assertSame([], $this->poll($room)['typing']);
        $answer = $this->poll($room, '', $parent);
        $this->assertSame([], $answer['typing']);
        $this->assertSame(['Ben Franklin'], $answer['thread']['typing']);
    }

    public function testThreadTypingWithNoThreadMarksNothing(): void
    {
        $room = $this->room();

        $this->as(43);
        $this->poll($room, 'thread', 0);

        $this->assertSame(0, $this->rows());
    }

    public function testSomeoneAppearingOfflineIsNeverMarked(): void
    {
        $room = $this->room();

        $this->as(43);
        $this->call('ajax_presence_hidden', ['hidden' => '1']);
        $this->poll($room, 'main');

        $this->assertSame(0, $this->rows());
    }

    public function testAppearingOfflineClearsAMarkAlreadyMade(): void
    {
        $room = $this->room();

        $this->as(43);
        $this->poll($room, 'main');
        $this->assertSame(1, $this->rows());
        $this->call('ajax_presence_hidden', ['hidden' => '1']);

        $this->assertSame(0, $this->rows());
    }

    public function testAMarkLeftBySomeoneNowHiddenIsNotShown(): void
    {
        $room = $this->room();
        $this->as(43);
        $this->poll($room, 'main');
        // hidden some other way than ajax_presence_hidden (another site's tab, a direct write)
        $this->db->insert(
            'INSERT INTO core_presence (user_id, last_seen, hidden) VALUES (43, :t, 1)',
            ['t' => date('Y-m-d H:i:s')]
        );

        $this->as(42);
        $this->assertSame([], $this->poll($room)['typing']);
    }

    public function testSomeoneWhoCannotPostIsNotMarked(): void
    {
        $room = $this->room();
        $this->mute(43);

        $this->as(43);
        $this->poll($room, 'main');

        $this->assertSame(0, $this->rows());
    }

    public function testAConversationICannotReadIsRefusedAndMarksNothing(): void
    {
        $locked = $this->room('Locked', '77');

        $this->as(43);
        $this->chat->ajax_poll([], ['conversation_id' => $locked, 'typing' => 'main']);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(0, $this->rows());
    }

    public function testAClosedAccountIsNotShown(): void
    {
        $room = $this->room();
        $this->as(43);
        $this->poll($room, 'main');
        $this->db->update('UPDATE user_registry SET active = 0 WHERE user_id = 43', []);

        $this->as(42);
        $this->assertSame([], $this->poll($room)['typing']);
    }

    public function testAtMostNamedPeopleAreNamed(): void
    {
        $room = $this->room();
        foreach ([44, 45, 46, 47] as $id) {
            $this->user($id, 'Person', (string) $id);
            $this->as($id);
            $this->poll($room, 'main');
        }

        $this->as(42);
        $this->assertCount(Typing::NAMED, $this->poll($room)['typing']);
    }
}
