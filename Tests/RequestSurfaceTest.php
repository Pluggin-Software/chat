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
use Tests\Support\SourceOf;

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
        'chat_export_log', 'chat_records_officers', 'chat_typing', 'core_flood', 'core_settings', 'core_presence',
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

    /**
     * The page scripts (chat.js, and manage.js on the manage screens) and the
     * manage lists name exactly the declared handlers between them, and
     * never post a field called `id`.
     */
    public function testThePageScriptsPostExactlyTheDeclaredHandlers(): void
    {
        $named = [];
        foreach (['chat.js', 'manage.js'] as $file) {
            $js = (string) file_get_contents(Paths::module('Chat') . '/assets/js/' . $file);
            preg_match_all("/\\bcall\\('(\\w+)'/", $js, $m);
            $this->assertNotSame([], $m[1], "{$file} posts nothing");
            $named = array_merge($named, $m[1]);

            $this->assertDoesNotMatchRegularExpression('/[{,\\[]\\s*[\'"]?id[\'"]?\\s*[:,]/', $js, "{$file} posts a field named id");
        }

        // a list fragment is posted by core's ListView controls (its
        // data-usemethod), named where Chat builds the list (its own file
        // or a Concerns trait: SourceOf reads both)
        $source = SourceOf::class_text(Chat::class);
        preg_match_all("/new (?:\\\\estuaries\\\\)?ListView\\(\\s*__CLASS__,\\s*'(\\w+)'/", $source, $lists);
        $this->assertCount(6, $lists[1], 'the six manage lists');
        $named = array_merge($named, $lists[1]);

        $named = array_values(array_unique($named));
        sort($named);
        // 'widget' is the Dashboard's own batch call; no script posts it.
        // 'rout_file' and 'rout_gif_preview' are page addresses (an <img src>, a download link), never posted.
        // 'submit_export' and 'submit_records_export' are posted by their own
        // forms (the chat page's Export… dialog, the Records export): the answer is the file.
        $declared = array_values(array_diff(Chat::REQUEST_METHODS, ['widget', 'rout_file', 'rout_gif_preview', 'submit_export', 'submit_records_export']));
        sort($declared);

        $this->assertSame($declared, $named);

        $chat_js = (string) file_get_contents(Paths::module('Chat') . '/assets/js/chat.js');
        // its own signed-out line, not core's global ajaxError redirect to /
        $this->assertMatchesRegularExpression('/\\bglobal:\\s*false\\b/', $chat_js, 'chat.js lets core redirect a 401');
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
            'after_id' => 0, 'before_id' => 0, 'up_to_id' => 99, 'muted' => '1', 'typing' => 'main',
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
