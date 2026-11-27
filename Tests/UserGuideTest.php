<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries\Templater;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The user guide (module user-guide pattern): which sections a welcome
 * email carries by role (role_guide_html), that the same sections answer
 * on screen at /chat/m~/guide (rout_guide, reached from the chat page's
 * list-header ⋯ menu — PageRenderTest's HOSTILE-free templates cover its
 * own render), and that every template renders autoescaped.
 */
final class UserGuideTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const EVERYDAY = 'Starting a direct message';
    private const ADMIN    = 'Settings';

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    /** @return string[] the <h3> headings present, in order */
    private function headings(string $html): array
    {
        preg_match_all('#<h3[^>]*>(.*?)</h3>#s', $html, $m);

        return array_map(static fn(string $h): string => trim(html_entity_decode(strip_tags($h))), $m[1]);
    }

    public function testEveryGuideSectionHasATemplate(): void
    {
        foreach (\estuaries_modules\Chat\Chat::GUIDE_FULL as $part) {
            self::assertFileExists(Paths::module('Chat') . "/assets/templates/guide-{$part}.twig");
        }
    }

    public function testNoRoleNamesIsAPreviewOfBothSections(): void
    {
        $headings = $this->headings($this->chat->role_guide_html([]));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testAPlainUserIsMailedTheEverydaySectionOnly(): void
    {
        $headings = $this->headings($this->chat->role_guide_html(['[Something Else] Role']));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertNotContains(self::ADMIN, $headings);
    }

    public function testAChatAdminIsMailedBothSections(): void
    {
        $headings = $this->headings($this->chat->role_guide_html(['[Chat] Admin']));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testARoomCreatorIsMailedBothSections(): void
    {
        $headings = $this->headings($this->chat->role_guide_html(['[Chat] Room Creator']));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testRoutGuideSignedOutIsTheSignInPrompt(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        $this->chat->post = ['action' => 'ajax'];

        $html = $this->chat->rout_guide([], []);

        self::assertStringContainsString('Sign in', $html);
        self::assertStringNotContainsString('chat-manage', $html);
    }

    public function testRoutGuideForAPlainUserShowsTheEverydaySectionOnly(): void
    {
        $this->actAs(42, [3]);

        $headings = $this->headings($this->chat->rout_guide([], []));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertNotContains(self::ADMIN, $headings);
    }

    public function testRoutGuideForAChatAdminShowsBothSections(): void
    {
        $this->actAs(42, [3, 900]);

        $headings = $this->headings($this->chat->rout_guide([], []));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testRoutGuideForARoomCreatorShowsBothSections(): void
    {
        $this->actAs(42, [3, 901]);

        $headings = $this->headings($this->chat->rout_guide([], []));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testRoutGuideForASuperUserShowsBothSections(): void
    {
        $this->actAs(42, [1]);

        $headings = $this->headings($this->chat->rout_guide([], []));

        self::assertContains(self::EVERYDAY, $headings);
        self::assertContains(self::ADMIN, $headings);
    }

    public function testRoutGuideCarriesTheBackLink(): void
    {
        $this->actAs(42, [3]);

        $html = $this->chat->rout_guide([], []);

        self::assertStringContainsString('href="/chat"', $html);
        self::assertStringContainsString('Back to chat', $html);
    }

    public function testEveryGuideTemplateIsAutoescaped(): void
    {
        foreach (['guide.twig', 'guide-chat.twig', 'guide-chat-admin.twig'] as $file) {
            self::assertSame(
                'html',
                Templater::autoescape_for(Paths::module('Chat') . '/assets/templates/' . $file),
                $file
            );
        }
    }

    public function testTheListMenuLinksToTheGuide(): void
    {
        $this->actAs(42, [3]);

        $html = $this->chat->rout_index([], []);

        self::assertStringContainsString('href="/chat/m~/guide"', $html);
        self::assertStringContainsString('>Help<', $html);
    }
}
