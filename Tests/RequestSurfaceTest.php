<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Settings;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\Paths;

/**
 * What a request can reach on Chat. PostRouter answers only the names in
 * REQUEST_METHODS (core's RequestDispatchPolicyTest does not sweep
 * web/modules-added, so this stands in for it here), and every one of them
 * refuses a caller with no account before it reads or writes anything.
 */
final class RequestSurfaceTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** Every table a handler could write. */
    private const TABLES = [
        'chat_conversations', 'chat_members', 'chat_messages', 'chat_tokens', 'chat_mentions',
        'chat_reactions', 'chat_attachments', 'chat_blocks', 'chat_mutes', 'chat_reports',
        'chat_export_log', 'chat_records_officers', 'core_flood', 'core_settings',
    ];

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testTheListIsExactlyThePublicHandlers(): void
    {
        $handlers = [];
        foreach ((new ReflectionClass(Chat::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            // 'widget' names no convention prefix (it's the Dashboard's batch
            // call, named by config.php's own widget.method, same as Today).
            if (preg_match('/^(ajax_|submit_|save_)/', $name) === 1 || in_array($name, ['rout_file', 'rout_gif_preview', 'widget'], true)) {
                $handlers[] = $name;
            }
        }
        sort($handlers);
        $declared = Chat::REQUEST_METHODS;
        sort($declared);

        $this->assertSame($declared, $handlers);
    }

    public function testNoPageOrHelperIsReachable(): void
    {
        foreach (['process', 'rout_index', 'rout_c', 'cron_retention', 'add', 'edit', 'delete', 'form_prep', 'view'] as $method) {
            $this->assertNotContains($method, Chat::REQUEST_METHODS, $method);
        }
    }

    public function testNothingIsAPublicRead(): void
    {
        $this->assertTrue(
            !defined(Chat::class . '::PUBLIC_READS') || constant(Chat::class . '::PUBLIC_READS') === [],
            'Chat must not declare PUBLIC_READS: every handler needs a session'
        );
    }

    /** The page script names exactly the declared handlers, and never posts a field called `id`. */
    public function testThePageScriptPostsExactlyTheDeclaredHandlers(): void
    {
        $js = (string) file_get_contents(Paths::module('Chat') . '/assets/js/chat.js');

        preg_match_all("/\\bcall\\('(\\w+)'/", $js, $m);
        $named = array_values(array_unique($m[1]));
        sort($named);
        // 'widget' is the Dashboard's own batch call; chat.js never posts it.
        // 'rout_file' and 'rout_gif_preview' are page addresses (an <img src>, a download link), never posted.
        // 'ajax_mute' / 'ajax_unmute' / 'ajax_report_handle' are Task 14's
        // moderation handlers for the admin screens Task 15 builds — chat.js
        // itself never mutes anyone or handles a report, only reports one
        // (ajax_report) and removes a member (ajax_member_remove, ajax_members_list).
        $declared = array_values(array_diff(
            Chat::REQUEST_METHODS,
            ['widget', 'rout_file', 'rout_gif_preview', 'ajax_mute', 'ajax_unmute', 'ajax_report_handle']
        ));
        sort($declared);

        $this->assertSame($declared, $named);
        $this->assertDoesNotMatchRegularExpression('/[{,]\s*id\s*:/', $js, 'chat.js posts a field named id');
        // its own signed-out line, not core's global ajaxError redirect to /
        $this->assertMatchesRegularExpression('/\bglobal:\s*false\b/', $js, 'chat.js lets core redirect a 401');
    }

    /**
     * Every JSON handler. 'widget' is left out: it answers a signed-out or
     * Guest caller with '' and no status change (Today's own convention),
     * never the ajax_* refusal shape this sweep asserts — WidgetTest covers
     * its own refusal. 'rout_file' too: it streams a file (or a plain 404)
     * and exits, and AttachmentsTest covers its refusal of a signed-out
     * caller and a Guest (Attachments::response()), and 'rout_gif_preview'
     * likewise (GifsTest, Gifs::preview()).
     *
     * @return array<string, array{string}>
     */
    public static function handlers(): array
    {
        $methods = array_values(array_diff(Chat::REQUEST_METHODS, ['widget', 'rout_file', 'rout_gif_preview']));

        return array_combine($methods, array_map(static fn(string $m): array => [$m], $methods));
    }

    #[DataProvider('handlers')]
    public function testSignedOutGetsA401AndNothingIsWritten(string $method): void
    {
        $room = $this->room();
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;

        $this->assertRefusedWithoutWrites($method, $room);
    }

    #[DataProvider('handlers')]
    public function testAGuestGetsA401AndNothingIsWritten(string $method): void
    {
        $room = $this->room();
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        Guest::start('chat_test', 5, ['label' => 'Visitor']);

        $this->assertRefusedWithoutWrites($method, $room);
    }

    private function assertRefusedWithoutWrites(string $method, int $room): void
    {
        $before = $this->counts();

        $out = $this->chat->$method([], [
            'conversation_id' => $room, 'body' => 'hello', 'user_ids' => [43], 'q' => 'ben',
            'after_id' => 0, 'before_id' => 0, 'up_to_id' => 99, 'muted' => '1',
        ]);

        $this->assertSame(401, $this->chat->response_status, $method);
        $this->assertSame(['ok' => false, 'message' => 'Sign in to use chat.'], json_decode((string) $out, true), $method);
        $this->assertSame($before, $this->counts(), "{$method}() wrote something for a caller with no account");
        $this->assertSame([], $this->bells->added);
        $this->assertSame([], $this->bells->read_tokens);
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
}
