<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Csrf;
use estuaries\Settings;
use estuaries\Templater;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The chat page renders through Twig with autoescape on (Chat's row of
 * core's AutoescapedTemplatesRenderTest, which does not sweep
 * web/modules-added): the boot data parses, nothing a person typed prints as
 * markup, and the page carries its CSRF token.
 */
final class PageRenderTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const HOSTILE = '<b>x</b>';

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testTheTemplateIsAutoescaped(): void
    {
        $this->assertSame('html', Templater::autoescape_for(Paths::module('Chat') . '/assets/templates/page.twig'));
    }

    public function testTheBootDataParsesWithTheDefaults(): void
    {
        $boot = self::boot($this->chat->rout_index([], []));

        $this->assertSame(42, $boot['me']);
        $this->assertSame(3000, $boot['poll_ms']);
        $this->assertSame(0, $boot['open_id']);
        $this->assertFalse($boot['can_create_rooms']);
        $this->assertFalse($boot['is_admin']);
        $this->assertFalse($boot['gifs_on']);
        $this->assertSame(10, $boot['max_upload_mb']);
        $this->assertSame(['index' => '/chat', 'conversation' => '/chat/m~/c', 'file' => '/chat/m~/file', 'post' => '/'], $boot['links']);
    }

    public function testThePollIntervalIsClampedAndAChatAdminSeesTheirTools(): void
    {
        foreach (['chat_poll_seconds' => '1', 'chat_gifs' => '1'] as $key => $value) {
            $this->db->insert(
                'INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES (:k, :v, :now)',
                ['k' => $key, 'v' => $value, 'now' => date('Y-m-d H:i:s')]
            );
        }
        Settings::forget();
        $this->actAs(42, [3, 900]);

        $boot = self::boot($this->chat->rout_index([], []));

        $this->assertSame(2000, $boot['poll_ms']);
        // chat_gifs alone is not enough: no GIPHY key is saved (GifsTest turns it on)
        $this->assertFalse($boot['gifs_on']);
        $this->assertTrue($boot['is_admin']);
        $this->assertTrue($boot['can_create_rooms']);
    }

    public function testAConversationLinkOpensItAndItsNameIsText(): void
    {
        $room = $this->room(self::HOSTILE);

        $html = $this->chat->rout_c(['id' => (string) $room], []);

        $this->assertSame($room, self::boot($html)['open_id']);
        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
    }

    public function testAnMQueryParamCarriesTheMessageIdToOpenBootOnly(): void
    {
        $room = $this->room();

        $boot = self::boot($this->chat->rout_c(['id' => (string) $room, 'm' => '77'], []));

        $this->assertSame($room, $boot['open_id']);
        $this->assertSame(77, $boot['open_message_id']);
    }

    public function testAnMQueryParamIsIgnoredWithNoConversationOpen(): void
    {
        $boot = self::boot($this->chat->rout_c(['m' => '77'], []));

        $this->assertSame(0, $boot['open_id']);
        $this->assertSame(0, $boot['open_message_id']);
    }

    public function testTheBootDataDefaultsOpenMessageIdToZero(): void
    {
        $boot = self::boot($this->chat->rout_index([], []));

        $this->assertSame(0, $boot['open_message_id']);
    }

    public function testALinkToAConversationICannotReadNamesNothing(): void
    {
        $room = $this->room('Board secrets', '777', '777');

        $html = $this->chat->rout_c(['id' => (string) $room], []);

        $this->assertStringNotContainsString('Board secrets', $html);
    }

    /**
     * Core draws a module's page through process() (Core::run_module_class_process),
     * never rout_index() directly; a process() that returned '' left /chat blank.
     */
    public function testCoreDrawsThePageThroughProcess(): void
    {
        $this->chat->url_array = [];

        $html = (string) $this->chat->process([], []);

        $this->assertStringContainsString('id="chat-boot"', $html);
        $this->assertStringContainsString('class="chat-compose"', $html);
    }

    public function testThePageCarriesItsCsrfToken(): void
    {
        $html = $this->chat->rout_index([], []);

        $this->assertStringContainsString("name='" . Csrf::FIELD . "'", $html);
        $this->assertStringContainsString(htmlspecialchars(Csrf::token(), ENT_QUOTES), $html);
        $this->assertStringContainsString('class="chat-compose"', $html);
    }

    public function testSignedOutGetsTheSignInPromptAndNoPage(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        // login_prompt()'s link form: its full-page form builds a real
        // Authentication (and through it a User), which a constructorless
        // Core cannot carry. Either way the page itself is never drawn.
        $this->chat->post = ['action' => 'ajax'];

        $html = $this->chat->rout_index([], []);

        $this->assertStringContainsString('Sign in', $html);
        $this->assertStringNotContainsString('chat-boot', $html);
    }

    /** The JSON in <script type="application/json" id="chat-boot">. */
    private static function boot(string $html): array
    {
        $found = preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m);
        self::assertSame(1, $found, 'no boot script on the page');
        $boot = json_decode(trim($m[1]), true);
        self::assertIsArray($boot, 'the boot JSON does not parse');

        return $boot;
    }
}
