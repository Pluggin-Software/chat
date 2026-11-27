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
 * Export… dialog (a POST, submit_export). The downloads themselves stream
 * and exit; what decides them is Exports (ExportsTest), and here only
 * their refusals, and the forms they redraw, are reached.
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
        // revoked, not deleted: the row is the history
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_records_officers WHERE revoked_at IS NULL', [], true)['n']);
        $this->assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_records_officers', [], true)['n']);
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

    public function testARefusedPageExportSaysWhyLogsNothingAndRefillsTheDialog(): void
    {
        $dm = $this->dm();
        $this->actAs(43, [3]);
        $room = $this->room();
        $day  = date('Y-m-d', time() - 3 * 86400);

        // a reader who does not moderate the room asks for the room export
        $this->assertFalse($this->chat->submit_export([], [
            'conversation_id' => $room, 'kind' => 'room', 'from' => $day, 'to' => '', 'format' => 'pdf',
        ]));
        $this->assertStringContainsString(htmlspecialchars(Exports::NOT_MODERATOR, ENT_QUOTES), (string) ($this->core->message['error'] ?? ''));

        // the same request then draws that conversation, the dialog's values in boot
        $boot = self::boot($this->chat->rout_c(['id' => $room], []));
        $this->assertSame(
            ['conversation_id' => $room, 'from' => $day, 'to' => '', 'format' => 'pdf', 'message' => Exports::NOT_MODERATOR],
            $boot['export_retry']
        );
        $this->assertNull(self::boot($this->chat->rout_c(['id' => $room], []))['export_retry'], 'spent once read');

        // someone outside a DM asks for it; an unknown kind is refused the same way
        $this->user(44, 'Cy', 'Young');
        $this->actAs(44, [3]);
        $this->core->message = [];
        $this->assertFalse($this->chat->submit_export([], ['conversation_id' => $dm, 'kind' => 'personal', 'format' => 'csv']));
        $this->assertStringContainsString(htmlspecialchars(Access::NOT_THERE, ENT_QUOTES), (string) ($this->core->message['error'] ?? ''));
        $this->actAs(42, [3]);
        $this->assertFalse($this->chat->submit_export([], ['conversation_id' => $dm, 'kind' => 'records', 'format' => 'csv']));

        // a retry is only ever drawn into its own conversation
        $this->assertNull(self::boot($this->chat->rout_c(['id' => $room], []))['export_retry']);

        $this->assertSame(0, $this->logCount());
        $this->assertSame([], $this->bells->added);
    }

    /** No page address writes the audit row: an export is a POST (submit_export) or nothing. */
    public function testNoGetPageWritesTheLog(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(42);
        $this->actAs(42, [1, 2, self::ADMIN]);
        $this->assertFalse(method_exists(Chat::class, 'rout_export'));

        $get = ['id' => $dm, 'c' => $dm, 'kind' => 'personal', 'format' => 'csv', 'conversation_id' => $dm, 'reason' => 'x'];
        $routes = 0;
        foreach ((new \ReflectionClass(Chat::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            // rout_file and rout_gif_preview stream and exit, and touch no log
            if (!str_starts_with($name, 'rout_') || in_array($name, ['rout_file', 'rout_gif_preview'], true)) {
                continue;
            }
            $routes++;
            $this->chat->$name($get, []);
            $this->assertSame(0, $this->logCount(), "{$name} wrote the export log");
        }
        $this->assertGreaterThan(5, $routes);
    }

    public function testTheExportDialogIsAPostFormCarryingItsToken(): void
    {
        $dm   = $this->dm();
        $html = $this->chat->rout_c(['id' => $dm], []);

        $this->assertStringContainsString('data-menu="export"', $html);
        $this->assertSame(1, preg_match('/<form class="chat-dialog-box chat-export-form" method="post" action="([^"]*)">(.*?)<\/form>/s', $html, $m));
        $this->assertSame('/chat/m~/c/' . $dm, $m[1]);
        $this->assertStringContainsString("name='" . \estuaries\Csrf::FIELD . "'", $m[2]);
        $this->assertStringContainsString('name="useclass" value="Chat"', $m[2]);
        $this->assertStringContainsString('name="usemethod" value="submit_export"', $m[2]);

        // reached only through PostRouter's handler path, which checks the token
        $this->assertContains('submit_export', Chat::REQUEST_METHODS);
        $this->assertFalse(defined(Chat::class . '::PUBLIC_READS'));
    }

    public function testARefusedRecordsSubmitRedrawsWhatWasPosted(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        $later = date('Y-m-d', time() - 86400);
        $early = date('Y-m-d', time() - 5 * 86400);

        // the dates are backward
        $this->assertFalse($this->chat->submit_records_export([], [
            'conversation_id' => $dm, 'from' => $later, 'to' => $early, 'format' => 'pdf', 'reason' => 'Request <9>',
        ]));
        $this->assertStringContainsString(Exports::BACKWARD, (string) ($this->core->message['error'] ?? ''));

        $html = $this->chat->rout_manage_records([], []);
        $this->assertStringContainsString('value="' . $dm . '" class="chat-records-id"', $html);
        $this->assertStringContainsString('Exporting: Direct message: Ada Lovelace and Ben Franklin', $html);
        $this->assertStringContainsString('name="from" value="' . $later . '"', $html);
        $this->assertStringContainsString('name="to" value="' . $early . '"', $html);
        $this->assertStringContainsString('value="pdf" checked', $html);
        $this->assertStringNotContainsString('value="csv" checked', $html);
        $this->assertStringContainsString('Request &lt;9&gt;</textarea>', $html);
        $this->assertDoesNotMatchRegularExpression('/name="notify" value="1" checked/', $html, 'unticked, as posted');

        // spent: the next visit is a blank form, Tell participants ticked
        $html = $this->chat->rout_manage_records([], []);
        $this->assertStringContainsString('Nothing picked yet.', $html);
        $this->assertMatchesRegularExpression('/name="notify" value="1" checked/', $html);
        $this->assertSame(0, $this->logCount());
    }

    public function testTheOfficersScreenListsPastOfficers(): void
    {
        $this->actAs(self::SUPER, [1]);
        $this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'grant']);
        $this->call('ajax_records_officer', ['user_id' => self::OFFICER, 'decision' => 'revoke']);

        $html = $this->chat->rout_manage_officers([], []);

        $this->assertStringContainsString('Nobody is a records officer yet.', $html);
        $this->assertStringContainsString('Past officers', $html);
        $this->assertStringContainsString('Rhea Cord', $html);
        $this->assertStringContainsString('Sam Super', $html);
        $this->assertStringContainsString('No past officer matches', $this->chat->ajax_past_officers_table([], ['q' => 'nobody']));

        $this->actAs(42, [2, self::ADMIN]);
        $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->ajax_past_officers_table([], []));
    }

    /** The JSON in the chat page's boot script. */
    private static function boot(string $html): array
    {
        self::assertSame(1, preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m));

        return (array) json_decode(trim($m[1]), true);
    }

    /* ----------------------------------------------------------- templates */

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        $out = [];
        foreach (['manage-records', 'manage-log', 'manage-log-table', 'manage-officers', 'manage-officers-table', 'manage-past-officers-table'] as $name) {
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
