<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Csrf;
use estuaries\Secrets;
use estuaries\Settings;
use estuaries\Templater;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Manage;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The manage screens: Rooms, Settings, Reports and Mutes (m~/manage/...),
 * their list fragments and their saves. Who sees which screen, that a Room
 * Creator sees only the rooms they run, the settings' validation, the
 * sort whitelist, and that every template is autoescaped.
 */
final class ManageTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const ADMIN   = 900;
    private const CREATOR = 901;
    private const HOSTILE = '<b>x</b>';

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cy', 'Young');
        $this->db->insert("INSERT INTO user_roles (user_roles_id, role_name, app_owner) VALUES (3, 'Authenticated User', NULL)", []);
        $this->db->insert("INSERT INTO user_roles (user_roles_id, role_name, app_owner) VALUES (10, 'Staff', NULL)", []);
        $this->db->insert("INSERT INTO user_roles (user_roles_id, role_name, app_owner) VALUES (11, 'Board', NULL)", []);

        // Settings::set() speaks MySQL's ON DUPLICATE KEY UPDATE, which
        // SQLite does not: the same write, as SQLite can do it
        $parts = (new \ReflectionProperty(Chat::class, 'parts'))->getValue($this->chat);
        $parts['settings_set'] = function ($core, string $key, ?string $value, ?int $user_id): bool {
            $this->db->delete('DELETE FROM core_settings WHERE setting_key = :k', ['k' => $key]);
            $this->db->insert(
                'INSERT INTO core_settings (setting_key, setting_value, updated_by, date_updated) VALUES (:k, :v, :u, :now)',
                ['k' => $key, 'v' => $value, 'u' => $user_id, 'now' => date('Y-m-d H:i:s')]
            );
            Settings::forget();

            return true;
        };
        (new \ReflectionProperty(Chat::class, 'parts'))->setValue($this->chat, $parts);
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    /* --------------------------------------------------------------- gates */

    /** @return array<string, array{string}> */
    public static function screens(): array
    {
        return [
            'rooms'    => ['rout_manage_rooms'],
            'settings' => ['rout_manage_settings'],
            'reports'  => ['rout_manage_reports'],
            'mutes'    => ['rout_manage_mutes'],
        ];
    }

    #[DataProvider('screens')]
    public function testAPlainUserIsRefusedEveryScreen(string $route): void
    {
        $html = $this->chat->$route([], []);

        $this->assertStringContainsString(Chat::NO_ACCESS, $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    #[DataProvider('screens')]
    public function testSignedOutGetsTheSignInPrompt(string $route): void
    {
        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        $this->chat->post = ['action' => 'ajax'];

        $html = $this->chat->$route([], []);

        $this->assertStringContainsString('Sign in', $html);
        $this->assertStringNotContainsString('chat-manage-tabs', $html);
    }

    #[DataProvider('screens')]
    public function testAChatAdminSeesEveryScreenWithTabsAndItsToken(string $route): void
    {
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->$route([], []);

        $this->assertStringContainsString('chat-manage-tabs', $html);
        $this->assertStringContainsString('Back to chat', $html);
        $this->assertStringNotContainsString(Chat::NO_ACCESS, $html);
    }

    public function testARoomCreatorSeesOnlyTheRoomsTabAndIsRefusedTheRest(): void
    {
        $this->actAs(42, [3, self::CREATOR]);

        $rooms = $this->chat->rout_manage_rooms([], []);
        $this->assertStringContainsString('chat-manage-tabs', $rooms);
        $this->assertStringNotContainsString('/chat/m~/manage/settings', $rooms);
        $this->assertStringNotContainsString('/chat/m~/manage/mutes', $rooms);

        foreach (['rout_manage_settings', 'rout_manage_mutes', 'rout_manage_reports'] as $route) {
            $this->assertStringContainsString(Chat::NO_ACCESS, $this->chat->$route([], []), $route);
        }
    }

    public function testEveryFragmentRefusesAPlainUser(): void
    {
        foreach (['ajax_rooms_table', 'ajax_reports_table', 'ajax_mutes_table'] as $method) {
            $out = $this->chat->$method([], []);
            $this->assertSame(403, $this->chat->response_status, $method);
            $this->assertStringContainsString(Chat::NO_ACCESS, $out, $method);
        }
    }

    public function testTheAdminLinkNamesARealScreen(): void
    {
        $config = [];
        include Paths::module('Chat') . '/config.php';

        $this->assertTrue(method_exists(Chat::class, 'rout_' . $config['admin_link']));
    }

    /* --------------------------------------------------------------- rooms */

    public function testARoomCreatorSeesOnlyTheRoomsTheyRun(): void
    {
        $mine   = $this->room('Mine');
        $theirs = $this->room('Theirs');
        $this->adminOf($mine, 42);
        $this->adminOf($theirs, 43);
        $this->actAs(42, [3, self::CREATOR]);

        $html = $this->chat->ajax_rooms_table([], []);

        $this->assertStringContainsString('Mine', $html);
        $this->assertStringNotContainsString('Theirs', $html);
    }

    public function testAChatAdminSeesEveryRoom(): void
    {
        $this->room('Mine');
        $this->room('Theirs');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->ajax_rooms_table([], []);

        $this->assertStringContainsString('Mine', $html);
        $this->assertStringContainsString('Theirs', $html);
    }

    public function testTheRoomsListSearchesAndNamesRoles(): void
    {
        $this->room('Boats', '10,11', '11');
        $this->room('Planes');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->ajax_rooms_table([], ['value' => 'boat']);

        $this->assertStringContainsString('Boats', $html);
        $this->assertStringNotContainsString('Planes', $html);
        $this->assertStringContainsString('Staff, Board', $html);

        $all = $this->chat->ajax_rooms_table([], []);
        $this->assertStringContainsString('Everyone signed in', $all);
        $this->assertStringContainsString('Everyone who can read', $all);
    }

    public function testAnUnknownSortKeyFallsBackToTheDefault(): void
    {
        $this->room('Zed');
        $this->room('Abe');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->ajax_rooms_table([], ['sort' => 'name; DROP TABLE chat_conversations', 'dir' => 'desc']);

        // the default sort (name, ascending) is the one marked, and it ran
        $this->assertMatchesRegularExpression('/aria-sort="ascending"[^>]*>\s*<button[^>]*data-sort="name"/s', $html);
        $this->assertLessThan(strpos($html, 'Zed'), strpos($html, 'Abe'));
        $this->assertSame(2, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_conversations', [], true)['n']);
    }

    public function testOrderByOnlyEverNamesMappedColumns(): void
    {
        $this->assertSame('c.name ASC, c.chat_conversations_id ASC', Manage::order_by(Manage::ROOM_SORT, 'bogus', 'sideways', 'c.chat_conversations_id'));
        $this->assertSame('c.created_at DESC, c.chat_conversations_id DESC', Manage::order_by(Manage::ROOM_SORT, 'created', 'desc', 'c.chat_conversations_id'));
    }

    public function testTheRoomFormOpensBlankForNewAndFilledForEdit(): void
    {
        $room = $this->room(self::HOSTILE, '10', '');
        $this->actAs(42, [3, self::ADMIN]);

        $new = $this->chat->rout_manage_rooms(['id' => 'new'], []);
        $this->assertStringContainsString('chat-manage-room-form', $new);
        $this->assertStringContainsString("name='" . Csrf::FIELD . "'", $new);
        $this->assertStringContainsString("name='read_roles[]'", $new);
        $this->assertStringContainsString("name='post_roles[]'", $new);

        $edit = $this->chat->rout_manage_rooms(['id' => (string) $room], []);
        $this->assertStringContainsString('name="conversation_id" value="' . $room . '"', $edit);
        $this->assertStringNotContainsString(self::HOSTILE, $edit);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $edit);
        $this->assertMatchesRegularExpression("/value='10' checked/", $edit);
    }

    public function testARoomCreatorCannotOpenARoomTheyDoNotRun(): void
    {
        $theirs = $this->room('Theirs');
        $this->adminOf($theirs, 43);
        $this->actAs(42, [3, self::CREATOR]);

        $html = $this->chat->rout_manage_rooms(['id' => (string) $theirs], []);

        $this->assertStringContainsString(Chat::NO_ACCESS, $html);
        $this->assertStringNotContainsString('Theirs', $html);
    }

    public function testARoomCreatorCreatesARoomWithRoles(): void
    {
        $this->actAs(42, [3, 10, self::CREATOR]);

        $out = $this->call('ajax_room_save', [
            'conversation_id' => '0', 'name' => 'Boats', 'topic' => 'All things afloat',
            'read_roles' => ['10', '11'], 'post_roles' => ['11'],
        ]);

        $this->assertTrue($out['ok']);
        $row = $this->db->select('SELECT * FROM chat_conversations WHERE chat_conversations_id = :id', ['id' => $out['conversation_id']], true);
        $this->assertSame('Boats', $row['name']);
        $this->assertSame('10,11', $row['read_roles']);
        $this->assertSame('11', $row['post_roles']);
        // a new room opens, ready for its first message
        $this->assertSame('/chat/m~/c/' . $out['conversation_id'], $out['redirect']);
    }

    public function testARoomCreatorWhoCannotReadTheirNewRoomGoesToTheRoomsList(): void
    {
        $this->actAs(42, [3, self::CREATOR]);

        // read by Board (11) only, which 42 does not hold
        $out = $this->call('ajax_room_save', ['conversation_id' => '0', 'name' => 'Board only', 'read_roles' => ['11']]);

        $this->assertTrue($out['ok']);
        $this->assertSame('/chat/m~/manage/rooms?saved=1&unreadable=1', $out['redirect']);

        $page = $this->chat->rout_manage_rooms(['saved' => '1', 'unreadable' => '1'], []);
        $this->assertStringContainsString("You can't read this room yourself", $page);
        $this->assertStringContainsString('Board only', $page);
    }

    public function testARoomCreatorWhoCanReadTheirNewRoomLandsInIt(): void
    {
        $this->actAs(42, [3, 10, self::CREATOR]);

        $out = $this->call('ajax_room_save', ['conversation_id' => '0', 'name' => 'Staff room', 'read_roles' => ['10']]);

        $this->assertTrue($out['ok']);
        $this->assertSame('/chat/m~/c/' . $out['conversation_id'], $out['redirect']);
    }

    public function testSavingARoomUpdatesAndArchivesIt(): void
    {
        $room = $this->room('Boats', '10', '');
        $this->actAs(42, [3, self::ADMIN]);

        $out = $this->call('ajax_room_save', [
            'conversation_id' => (string) $room, 'name' => 'Ships', 'topic' => '', 'archived' => '1',
        ]);

        $this->assertTrue($out['ok']);
        $row = $this->db->select('SELECT * FROM chat_conversations WHERE chat_conversations_id = :id', ['id' => $room], true);
        $this->assertSame('Ships', $row['name']);
        $this->assertSame('/chat/m~/manage/rooms?saved=1', $out['redirect']);
        $this->assertSame('', $row['read_roles']);
        $this->assertNotNull($row['archived_at']);
    }

    public function testAPlainUserCannotSaveARoom(): void
    {
        $out = $this->call('ajax_room_save', ['conversation_id' => '0', 'name' => 'Sneaky']);

        $this->assertFalse($out['ok']);
        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_conversations', [], true)['n']);
    }

    public function testARoomCreatorCannotSaveARoomTheyDoNotRun(): void
    {
        $theirs = $this->room('Theirs');
        $this->adminOf($theirs, 43);
        $this->actAs(42, [3, self::CREATOR]);

        $out = $this->call('ajax_room_save', ['conversation_id' => (string) $theirs, 'name' => 'Mine now']);

        $this->assertFalse($out['ok']);
        $this->assertSame('Theirs', $this->db->select('SELECT name FROM chat_conversations WHERE chat_conversations_id = :id', ['id' => $theirs], true)['name']);
    }

    public function testTheChatPageNewRoomLinkOpensTheForm(): void
    {
        $this->actAs(42, [3, self::CREATOR]);

        $this->assertStringContainsString('href="/chat/m~/manage/rooms/new"', $this->chat->rout_index([], []));
    }

    /* ------------------------------------------------------------ settings */

    public function testSettingsValidation(): void
    {
        $ok = static fn(array $post): array => Manage::validate_settings($post + self::validSettings());

        $this->assertSame('2', $ok(['chat_poll_seconds' => '1'])['values']['chat_poll_seconds']);
        $this->assertSame('30', $ok(['chat_poll_seconds' => '99'])['values']['chat_poll_seconds']);
        $this->assertSame('5', $ok(['chat_poll_seconds' => '5'])['values']['chat_poll_seconds']);

        $this->assertNull($ok(['chat_retention_days' => ''])['values']['chat_retention_days']);
        $this->assertSame('1', $ok(['chat_retention_days' => '1'])['values']['chat_retention_days']);
        $this->assertSame('3650', $ok(['chat_retention_days' => '3650'])['values']['chat_retention_days']);
        foreach (['0', '3651', '-5', 'ten', '1.5'] as $bad) {
            $this->assertFalse($ok(['chat_retention_days' => $bad])['ok'], "retention {$bad}");
        }

        $this->assertSame('1', $ok(['chat_max_upload_mb' => '1'])['values']['chat_max_upload_mb']);
        $this->assertSame('50', $ok(['chat_max_upload_mb' => '50'])['values']['chat_max_upload_mb']);
        foreach (['0', '51', '', 'big'] as $bad) {
            $this->assertFalse($ok(['chat_max_upload_mb' => $bad])['ok'], "upload {$bad}");
        }

        $this->assertSame('anyone', $ok(['chat_dm_rule' => 'anyone'])['values']['chat_dm_rule']);
        $this->assertFalse($ok(['chat_dm_rule' => 'everyone'])['ok']);

        $this->assertSame('1', $ok(['chat_gifs' => '1'])['values']['chat_gifs']);
        $this->assertSame('0', $ok(['chat_gifs' => 'yes'])['values']['chat_gifs']);
        $this->assertSame('0', Manage::validate_settings(array_diff_key(self::validSettings(), ['chat_gifs' => 1]))['values']['chat_gifs']);

        $this->assertSame('pg', $ok(['chat_gif_rating' => 'pg'])['values']['chat_gif_rating']);
        $this->assertFalse($ok(['chat_gif_rating' => 'r'])['ok']);
    }

    public function testAChatAdminSavesSettings(): void
    {
        $this->actAs(42, [3, self::ADMIN]);

        $out = $this->call('ajax_settings_save', ['chat_poll_seconds' => '7', 'chat_dm_rule' => 'anyone', 'chat_retention_days' => '90'] + self::validSettings());

        $this->assertTrue($out['ok']);
        Settings::forget();
        $this->assertSame('7', Settings::get($this->core, 'chat_poll_seconds'));
        $this->assertSame('anyone', Settings::get($this->core, 'chat_dm_rule'));
        $this->assertSame('90', Settings::get($this->core, 'chat_retention_days'));
    }

    public function testABadSettingSavesNothing(): void
    {
        $this->actAs(42, [3, self::ADMIN]);

        $out = $this->call('ajax_settings_save', ['chat_poll_seconds' => '7', 'chat_max_upload_mb' => '500'] + self::validSettings());

        $this->assertFalse($out['ok']);
        $this->assertSame(400, $this->chat->response_status);
        Settings::forget();
        $this->assertNull(Settings::get($this->core, 'chat_poll_seconds'));
    }

    public function testARoomCreatorCannotSaveSettings(): void
    {
        $this->actAs(42, [3, self::CREATOR]);

        $out = $this->call('ajax_settings_save', self::validSettings());

        $this->assertFalse($out['ok']);
        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_settings', [], true)['n']);
    }

    public function testTheSettingsScreenWarnsWhenGifsAreOnWithNoKey(): void
    {
        $this->setting('chat_gifs', '1');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->rout_manage_settings([], []);

        $this->assertStringContainsString('chat-manage-gif-warning', $html);
        $this->assertStringContainsString('href="/admin/integrations"', $html);
        $this->assertStringContainsString('Powered by GIPHY', $html);
        $this->assertStringContainsString("name='" . Csrf::FIELD . "'", $html);
    }

    public function testNoGifWarningOnceAKeyIsSaved(): void
    {
        $this->setting('chat_gifs', '1');
        $this->db->insert(
            "INSERT INTO core_integration_secrets (integration_key, secret_name, secret_value) VALUES ('giphy', 'api_key', :v)",
            ['v' => Secrets::encrypt_with('test-giphy-key', (string) Secrets::key($this->scratch))]
        );
        $this->actAs(42, [3, self::ADMIN]);

        $this->assertStringNotContainsString('chat-manage-gif-warning', $this->chat->rout_manage_settings([], []));
    }

    public function testTheUploadHelpSaysWhenPhpCapsIt(): void
    {
        $this->setting('chat_max_upload_mb', '50');
        $parts        = (new \ReflectionProperty(Chat::class, 'parts'))->getValue($this->chat);
        $parts['ini'] = static fn(string $key): string => '20M';
        (new \ReflectionProperty(Chat::class, 'parts'))->setValue($this->chat, $parts);
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->rout_manage_settings([], []);

        $this->assertStringContainsString('Files up to 19 MB can be sent now', $html);
        $this->assertStringContainsString('PHP on this server caps', $html);
    }

    public function testOnlyASuperUserSeesTheRecordsOfficersLink(): void
    {
        $this->actAs(42, [3, self::ADMIN]);
        $this->assertStringNotContainsString('/chat/m~/manage/officers', $this->chat->rout_manage_settings([], []));

        $this->actAs(42, [1]);
        $this->assertStringContainsString('/chat/m~/manage/officers', $this->chat->rout_manage_settings([], []));
    }

    /* ------------------------------------------------------------- reports */

    public function testAChatAdminSeesEveryOpenReportAsText(): void
    {
        $room = $this->room('Docks');
        $this->actAs(43, [3]);
        $mid = $this->messages()->send($room, self::HOSTILE)['id'];
        $this->actAs(44, [3]);
        $this->moderation()->report($mid, 'rude <i>');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->ajax_reports_table([], []);

        $this->assertStringContainsString('Docks', $html);
        $this->assertStringContainsString('Ben Franklin', $html);
        $this->assertStringContainsString('Cy Young', $html);
        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringContainsString('rude &lt;i&gt;', $html);
        $this->assertStringContainsString('data-decision="remove"', $html);
        $this->assertStringContainsString('data-decision="dismiss"', $html);
    }

    public function testADirectMessageReportNamesNoConversation(): void
    {
        $this->anyoneMayDm();
        $this->actAs(43, [3]);
        $dm  = $this->conversations()->start_direct([44])['id'];
        $mid = $this->messages()->send($dm, 'hi')['id'];
        $this->actAs(44, [3]);
        $this->moderation()->report($mid, '');
        $this->actAs(42, [3, self::ADMIN]);

        $this->assertStringContainsString('Direct message', $this->chat->ajax_reports_table([], []));
    }

    public function testAGroupAdminSeesOnlyTheirOwnConversationsReports(): void
    {
        $mine   = $this->room('Mine');
        $theirs = $this->room('Theirs');
        $this->adminOf($mine, 42);
        $this->actAs(43, [3]);
        $a = $this->messages()->send($mine, 'in mine')['id'];
        $b = $this->messages()->send($theirs, 'in theirs')['id'];
        $this->actAs(44, [3]);
        $this->moderation()->report($a, '');
        $this->moderation()->report($b, '');
        $this->actAs(42, [3]);

        $page = $this->chat->rout_manage_reports([], []);
        $html = $this->chat->ajax_reports_table([], []);

        $this->assertStringContainsString('chat-manage-tabs', $page);
        $this->assertStringContainsString('in mine', $html);
        $this->assertStringNotContainsString('in theirs', $html);
    }

    public function testTheReportsListSearches(): void
    {
        $room = $this->room('Docks');
        $this->actAs(43, [3]);
        $a = $this->messages()->send($room, 'apples')['id'];
        $b = $this->messages()->send($room, 'oranges')['id'];
        $this->actAs(44, [3]);
        $this->moderation()->report($a, '');
        $this->moderation()->report($b, '');
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->ajax_reports_table([], ['value' => 'orange']);

        $this->assertStringContainsString('oranges', $html);
        $this->assertStringNotContainsString('apples', $html);
    }

    /* --------------------------------------------------------------- mutes */

    public function testTheMutesListShowsActiveMutesAndThePicker(): void
    {
        $this->actAs(42, [3, self::ADMIN]);
        $this->moderation()->mute(43, null, 'cool <i>it</i>');
        $this->moderation()->mute(44, 60, '');
        $this->moderation()->unmute(44);

        $html = $this->chat->ajax_mutes_table([], []);
        $this->assertStringContainsString('Ben Franklin', $html);
        $this->assertStringNotContainsString('Cy Young', $html);
        $this->assertStringContainsString('Until lifted', $html);
        $this->assertStringContainsString('cool &lt;i&gt;it&lt;/i&gt;', $html);
        $this->assertStringContainsString('Ada Lovelace', $html);
        $this->assertStringContainsString('data-user-id="43"', $html);

        $page = $this->chat->rout_manage_mutes([], []);
        $this->assertStringContainsString('chat-manage-mute-form', $page);
        $this->assertStringContainsString('Franklin, Ben', $page);
        $this->assertStringContainsString("name='" . Csrf::FIELD . "'", $page);
    }

    public function testASettingThatFailsToWriteRollsBackTheOthers(): void
    {
        $this->actAs(42, [3, self::ADMIN]);
        $parts = (new \ReflectionProperty(Chat::class, 'parts'))->getValue($this->chat);
        $real  = $parts['settings_set'];
        $parts['settings_set'] = static fn($core, string $key, ?string $value, ?int $user_id): bool
            => $key === 'chat_max_upload_mb' ? false : $real($core, $key, $value, $user_id);
        (new \ReflectionProperty(Chat::class, 'parts'))->setValue($this->chat, $parts);

        $out = $this->call('ajax_settings_save', ['chat_dm_rule' => 'anyone', 'chat_poll_seconds' => '9'] + self::validSettings());

        $this->assertFalse($out['ok']);
        Settings::forget();
        // chat_dm_rule and chat_poll_seconds were written before the failure, and rolled back
        $this->assertSame(0, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_settings', [], true)['n']);
    }

    public function testWhoRunsWhatIsAskedOncePerPerson(): void
    {
        $room = $this->room('Mine');
        $this->adminOf($room, 42);
        $this->actAs(42, [3]);
        $manage = new Manage($this->core, $this->access());

        $this->assertSame([$room], $manage->administered_ids());
        $this->db->delete('DELETE FROM chat_members', []);
        $this->assertSame([$room], $manage->administered_ids());

        $this->actAs(43, [3]);
        $this->assertSame([], $manage->administered_ids());
    }

    public function testEveryListOffersSortByOnAPhone(): void
    {
        $this->actAs(42, [3, self::ADMIN]);
        $this->room('Boats');
        // the reporter (44) can still report while muted; the author (43) must post
        $this->moderation()->mute(44, null, '');
        $this->actAs(43, [3]);
        $mid = $this->messages()->send($this->room('Docks'), 'hi')['id'];
        $this->actAs(44, [3]);
        $this->moderation()->report($mid, '');
        $this->actAs(42, [3, self::ADMIN]);

        foreach ([
            'ajax_rooms_table'   => Manage::ROOM_COLUMNS,
            'ajax_reports_table' => Manage::REPORT_COLUMNS,
            'ajax_mutes_table'   => Manage::MUTE_COLUMNS,
        ] as $method => $columns) {
            $html = $this->chat->$method([], ['value' => '']);
            $this->assertStringContainsString('chat-manage-sortbar', $html, $method);
            $bar = substr($html, (int) strpos($html, 'chat-manage-sortbar'));
            $bar = substr($bar, 0, (int) strpos($bar, '</div>'));
            foreach (array_keys($columns) as $key) {
                $this->assertStringContainsString('data-sort="' . $key . '"', $bar, "{$method} {$key}");
            }
        }
    }

    public function testTheMutesScreenHasItsOwnPageErrorBoxOutsideTheForm(): void
    {
        $this->actAs(42, [3, self::ADMIN]);

        $html = $this->chat->rout_manage_mutes([], []);

        $form_end = (int) strpos($html, '</form>');
        $this->assertGreaterThan($form_end, (int) strpos($html, 'chat-manage-page-error'));
    }

    /* ----------------------------------------------------------- templates */

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        $out = [];
        foreach (['manage-rooms', 'manage-rooms-table', 'manage-settings', 'manage-reports', 'manage-reports-table', 'manage-mutes', 'manage-mutes-table'] as $name) {
            $out[$name] = [$name];
        }

        return $out;
    }

    #[DataProvider('templates')]
    public function testEveryManageTemplateIsAutoescaped(string $name): void
    {
        $this->assertSame('html', Templater::autoescape_for(Paths::module('Chat') . '/assets/templates/' . $name . '.twig'));
    }

    /* ------------------------------------------------------------- helpers */

    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out);
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    private function adminOf(int $conversation_id, int $user_id): void
    {
        $this->db->insert(
            "INSERT INTO chat_members (conversation_id, user_id, role, joined_at) VALUES (:c, :u, 'admin', :now)",
            ['c' => $conversation_id, 'u' => $user_id, 'now' => date('Y-m-d H:i:s')]
        );
    }

    private function setting(string $key, string $value): void
    {
        $this->db->insert(
            'INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES (:k, :v, :now)',
            ['k' => $key, 'v' => $value, 'now' => date('Y-m-d H:i:s')]
        );
        Settings::forget();
    }

    private static function validSettings(): array
    {
        return [
            'chat_dm_rule' => 'shared', 'chat_retention_days' => '', 'chat_poll_seconds' => '3',
            'chat_max_upload_mb' => '10', 'chat_gifs' => '0', 'chat_gif_rating' => 'g',
        ];
    }
}
