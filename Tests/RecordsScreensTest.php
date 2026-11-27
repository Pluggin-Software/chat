<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries\Templater;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Exports;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The records screens under m~/manage/ (Task 16): Records (the export
 * form, Records Officers only — a Super User who is not one is refused),
 * Log and Officers (Super Users), their handlers, and the chat page's
 * Export… dialog. The downloads themselves stream and exit; what decides
 * them is Exports (ExportsTest), and here only their refusals are reached.
 */
final class RecordsScreensTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const ADMIN   = 900;
    private const OFFICER = 50;
    private const SUPER   = 60;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(self::OFFICER, 'Rhea', 'Cord');
        $this->user(self::SUPER, 'Sam', 'Super');
        $this->anyoneMayDm();
        $this->core->message = [];
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    private function makeOfficer(int $user_id): void
    {
        $this->db->insert(
            'INSERT INTO chat_records_officers (user_id, granted_by, granted_at) VALUES (:u, 1, :now)',
            ['u' => $user_id, 'now' => date('Y-m-d H:i:s')]
        );
    }

    private function dm(): int
    {
        $this->actAs(42, [3]);
        $id = (int) $this->conversations()->start_direct([43])['id'];
        $this->messages()->send($id, 'hello Ben');
        // the send's own bell, so a test sees only what an export rang
        $this->bells->added = [];

        return $id;
    }

    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out);
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    private function logCount(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_export_log', [], true)['n'];
    }

    /* --------------------------------------------------------------- gates */

    public function testTheRecordsFormIsForAnOfficerAndNotASuperUser(): void
    {
        $this->actAs(self::SUPER, [1]);
        $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->rout_manage_records([], []));

        $this->actAs(42, [2, self::ADMIN]);
        $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->rout_manage_records([], []));

        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        $html = $this->chat->rout_manage_records([], []);
        $this->assertStringNotContainsString(Chat::NO_ACCESS, $html);
        $this->assertStringContainsString('name="usemethod" value="submit_records_export"', $html);
        $this->assertStringContainsString('action="/chat/m~/manage/records"', $html);
        $this->assertStringContainsString("name='" . \estuaries\Csrf::FIELD . "'", $html);
        $this->assertMatchesRegularExpression('/name="notify" value="1" checked/', $html);
        // an officer who is not a Super User sees Records, not Log
        $this->assertStringContainsString('/chat/m~/manage/records', $html);
        $this->assertStringNotContainsString('/chat/m~/manage/log', $html);
    }

    public function testTheLogAndOfficersScreensAreForSuperUsers(): void
    {
        foreach (['rout_manage_log', 'rout_manage_officers'] as $route) {
            $this->actAs(42, [2, self::ADMIN]);
            $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->$route([], []), $route);

            $this->actAs(self::SUPER, [1]);
            $html = $this->chat->$route([], []);
            $this->assertStringNotContainsString(Chat::NO_ACCESS, $html, $route);
            // a Super User who is not an officer: a Log tab, no Records tab
            $this->assertStringContainsString('href="/chat/m~/manage/log"', $html, $route);
            $this->assertStringNotContainsString('href="/chat/m~/manage/records"', $html, $route);
        }
    }

    public function testTheSettingsScreensOfficersLinkOpensAScreen(): void
    {
        $this->actAs(self::SUPER, [1]);
        $settings = $this->chat->rout_manage_settings([], []);
        $this->assertStringContainsString('href="/chat/m~/manage/officers"', $settings);

        $html = $this->chat->rout_manage_officers([], []);
        $this->assertStringContainsString('Records officers', $html);
        $this->assertStringContainsString('chat-manage-officer-form', $html);
        $this->assertStringContainsString('Nobody is a records officer yet.', $html);
    }

    public function testTheOfficersListNamesThemAndOffersRevoke(): void
    {
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::SUPER, [1]);

        $html = $this->chat->rout_manage_officers([], []);

        $this->assertStringContainsString('Rhea Cord', $html);
        $this->assertStringContainsString('data-user-id="' . self::OFFICER . '"', $html);

        $fragment = $this->chat->ajax_officers_table([], ['q' => 'nobody']);
        $this->assertStringContainsString('No officer matches', $fragment);
    }

    public function testEveryNewFragmentRefusesAnAdmin(): void
    {
        $this->actAs(42, [2, self::ADMIN]);
        foreach (['ajax_log_table', 'ajax_officers_table'] as $method) {
            $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->$method([], []), $method);
            $this->assertSame(403, $this->chat->response_status, $method);
        }
    }

    /* ------------------------------------------------------------ handlers */

    public function testOnlyASuperUserGrantsAndRevokesThroughTheHandler(): void
    {
        $this->actAs(42, [2, self::ADMIN]);
        $out = $this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'grant']);
        $this->assertFalse($out['ok']);
        $this->assertSame(403, $this->chat->response_status);

        $this->actAs(self::SUPER, [1]);
        $out = $this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'grant']);
        $this->assertTrue($out['ok']);
        $this->assertSame('/chat/m~/manage/officers', $out['redirect']);
        $this->assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_records_officers', [], true)['n']);

        $this->assertFalse($this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'other'])['ok']);

        $this->assertTrue($this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'revoke'])['ok']);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_records_officers', [], true)['n']);
    }

    public function testTheConversationPickerIsForOfficersOnly(): void
    {
        $dm = $this->dm();

        $this->actAs(self::SUPER, [1]);
        $out = $this->call('ajax_records_conversations', ['q' => 'Ben']);
        $this->assertFalse($out['ok']);
        $this->assertSame(403, $this->chat->response_status);

        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        $out = $this->call('ajax_records_conversations', ['q' => 'Ben']);
        $this->assertTrue($out['ok']);
        $this->assertSame([['id' => $dm, 'kind' => 'dm', 'label' => 'Direct message: Ada Lovelace and Ben Franklin']], $out['conversations']);
    }

    public function testARefusedRecordsSubmitSaysWhyAndLogsNothing(): void
    {
        $dm = $this->dm();

        $this->actAs(self::SUPER, [1]);
        $this->assertFalse($this->chat->submit_records_export([], ['conversation_id' => $dm, 'reason' => 'audit', 'format' => 'csv', 'notify' => '1']));
        $this->assertStringContainsString(Exports::NOT_OFFICER, (string) ($this->core->message['error'] ?? ''));

        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        $this->core->message = [];
        $this->assertFalse($this->chat->submit_records_export([], ['conversation_id' => $dm, 'reason' => '', 'format' => 'csv']));
        $this->assertStringContainsString(Exports::NO_REASON, (string) ($this->core->message['error'] ?? ''));

        $this->assertSame(0, $this->logCount());
        $this->assertSame([], $this->bells->added);
    }

    public function testARefusedPageExportSaysWhyAndLogsNothing(): void
    {
        $dm = $this->dm();
        $this->actAs(43, [3]);
        $room = $this->room();

        // a reader who does not moderate the room asks for the room export
        $html = $this->chat->rout_export(['c' => $room, 'kind' => 'room', 'format' => 'csv'], []);
        $this->assertStringContainsString(htmlspecialchars(Exports::NOT_MODERATOR, ENT_QUOTES), $html);
        $this->assertStringContainsString('href="/chat"', $html);
        $this->assertSame(400, $this->chat->response_status);

        // someone outside a DM asks for it
        $this->user(44, 'Cy', 'Young');
        $this->actAs(44, [3]);
        $html = $this->chat->rout_export(['c' => $dm, 'kind' => 'personal', 'format' => 'csv'], []);
        $this->assertStringContainsString(htmlspecialchars(Access::NOT_THERE, ENT_QUOTES), $html);
        $this->assertSame(403, $this->chat->response_status);

        // an unknown kind is refused the same way
        $this->actAs(42, [3]);
        $this->chat->rout_export(['c' => $dm, 'kind' => 'records', 'format' => 'csv'], []);
        $this->assertSame(403, $this->chat->response_status);

        $this->assertSame(0, $this->logCount());
    }

    public function testSignedOutPageExportGetsTheSignInPrompt(): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        // login_prompt()'s link form (see PageRenderTest's signed-out test)
        $this->chat->post = ['action' => 'ajax'];

        $html = (string) $this->chat->rout_export(['c' => 1, 'kind' => 'personal'], []);

        $this->assertStringContainsString('Sign in', $html);
        $this->assertStringNotContainsString('chat-manage-denied', $html);
        $this->assertSame(0, $this->logCount());
    }

    /* ------------------------------------------------------- the chat page */

    public function testTheChatPageOffersExportWithNoTokenInItsGetForm(): void
    {
        $html = $this->chat->rout_index([], []);

        $this->assertStringContainsString('data-menu="export"', $html);
        $this->assertSame(1, preg_match('/<form class="chat-dialog-box chat-export-form" method="get"[^>]*>(.*?)<\/form>/s', $html, $m));
        $this->assertStringNotContainsString('csrf', $m[1]);
    }

    /* ----------------------------------------------------------- templates */

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        $out = [];
        foreach (['manage-records', 'manage-log', 'manage-log-table', 'manage-officers', 'manage-officers-table'] as $name) {
            $out[$name] = [$name];
        }

        return $out;
    }

    #[DataProvider('templates')]
    public function testEveryRecordsTemplateIsAutoescaped(string $name): void
    {
        $this->assertSame('html', Templater::autoescape_for(Paths::module('Chat') . '/assets/templates/' . $name . '.twig'));
    }

    public function testTheLogShowsAReasonAsText(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        $this->assertTrue((new Exports($this->core, $this->access(), $this->sealer(), $this->bells))
            ->records($dm, null, null, 'csv', '<b>request</b> 7', true)['ok']);

        $this->actAs(self::SUPER, [1]);
        $html = $this->chat->rout_manage_log([], []);

        $this->assertStringContainsString('&lt;b&gt;request&lt;/b&gt; 7', $html);
        $this->assertStringContainsString('Rhea Cord', $html);
        $this->assertStringContainsString('Direct message: Ada Lovelace and Ben Franklin', $html);
        $this->assertStringContainsString('Records', $html);
        $this->assertStringContainsString('>Yes<', $html);
        $this->assertStringContainsString('href="/chat/m~/manage/officers"', $html);
    }
}
