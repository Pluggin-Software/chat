<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use estuaries\Core;
use estuaries\Integrations;
use estuaries\Presence;
use estuaries\Secrets;
use estuaries_modules\Chat\Chat;
use ReflectionClass;
use Tests\Support\Paths;
use Tests\Support\SqliteDB;

/**
 * A constructorless Chat over a real in-memory SQLite database
 * (Tests\Support\SqliteDB — a test here has to see a UNIQUE key and a real
 * join, not just a recorded statement), modeled on Today's
 * Tests/Support/TodayHarness.php.
 *
 * Every later task's test calls setUpChat(), reads $this->db / $this->core /
 * $this->chat / $this->scratch, and calls tearDownChat() — never builds a
 * real estuaries\Core (CLAUDE.md, NoRealCoreInTestsTest).
 */
trait ChatHarness
{
    protected SqliteDB $db;
    protected Core $core;
    protected Chat $chat;

    /** The scratch config_root (holds config/secrets.key), removed in tearDownChat(). */
    protected string $scratch;

    private ?array $saved_session = null;

    protected function setUpChat(int $me = 42, array $roles = [3]): void
    {
        Secrets::reset();
        // Presence memoizes whether core_presence exists (and who it has
        // stamped) for the request; every test is a new database
        Presence::forget();
        // Integrations::secret() caches the declarations it read from this
        // test's scratch app_root (none); never let that outlive the test
        Integrations::reset();

        // Guest::is_active() starts a PHP session the first time anything in
        // the process asks it (every handler does, through Access::me()), and
        // session_start() replaces $_SESSION — mid-test, that dropped the
        // session below (db_hits with it) for whichever test asked first.
        // Asked here, before the test's session is set, it never happens later.
        \estuaries\Guest::is_active();

        $this->saved_session ??= $_SESSION ?? [];
        $_SESSION = ['user_roles' => $roles, 'user' => ['user_id' => $me], 'db_hits' => 0];

        $this->db = new SqliteDB();
        ChatSchema::create($this->db);

        // DB::insert(..., true) asks MySQL's LAST_INSERT_ID(); SQLite calls
        // the same thing last_insert_rowid(), so the production code that
        // needs a new id runs unchanged here.
        $pdo = $this->db->pdo;
        $pdo->createFunction('LAST_INSERT_ID', static fn(): int => (int) $pdo->lastInsertId(), 0);

        $this->scratch = sys_get_temp_dir() . '/chat_test_' . bin2hex(random_bytes(6));
        mkdir($this->scratch . '/config', 0700, true);

        // Written exactly as Secrets::key() expects: base64 of the raw
        // sodium_crypto_secretbox_keygen() bytes, no trailing newline.
        file_put_contents(
            $this->scratch . '/config/' . Secrets::KEY_FILE,
            base64_encode(sodium_crypto_secretbox_keygen())
        );

        $this->core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $this->core->db         = $this->db;
        $this->core->site       = ['core_sites_id' => 1, 'site_name' => 'Test'];
        $this->core->config     = ['timezone' => 'America/New_York', 'site_upload_directory' => '/assets/uploads'];
        $this->core->app_root   = $this->scratch;
        $this->core->config_root = $this->scratch;
        $this->core->session    = &$_SESSION;
        $this->core->debug      = false;
        // Read by Concerns\Guide's absolute links (a welcome email cannot
        // use a site-relative href), the same property Conference's own
        // harness sets.
        $this->core->full_base_web_url = 'https://chat.example';

        $this->chat = (new ReflectionClass(Chat::class))->newInstanceWithoutConstructor();
        $this->chat->core          = $this->core;
        $this->chat->db            = $this->db;
        $this->chat->session       = $_SESSION;
        $this->chat->module_path   = Paths::module('Chat');
        $this->chat->module_name   = 'Chat';
        $this->chat->module_config = [
            'roles' => ['[Chat] Admin' => 900, '[Chat] Room Creator' => 901],
        ];
        $this->chat->links = ['index' => '/chat', 'c' => '/chat/m~/c'];
        $this->chat->get   = [];
        $this->chat->post  = [];
    }

    protected function tearDownChat(): void
    {
        $_SESSION = $this->saved_session ?? [];
        $this->saved_session = null;

        Secrets::reset();
        Integrations::reset();
        Presence::forget();

        if (isset($this->scratch) && is_dir($this->scratch)) {
            self::removeScratch($this->scratch);
        }
    }

    /** Switches who is acting, mid-test, without rebuilding everything. */
    protected function actAs(int $user_id, array $roles): void
    {
        $_SESSION['user_roles'] = $roles;
        $_SESSION['user']       = ['user_id' => $user_id];
        $this->core->session    = &$_SESSION;
        $this->chat->session    = $_SESSION;
    }

    /**
     * A person who can be looked up by id: a row in `users` (the name) and
     * `user_registry` (the account, active by default).
     */
    protected function user(int $id, string $first, string $last): void
    {
        $this->db->insert(
            'INSERT INTO users (user_id, user_first, user_last) VALUES (:id, :first, :last)',
            ['id' => $id, 'first' => $first, 'last' => $last]
        );
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :username, :email, 1, 0)',
            ['id' => $id, 'username' => strtolower($first . '.' . $last), 'email' => strtolower($first . '.' . $last) . '@example.com']
        );
    }

    private static function removeScratch(string $dir): void
    {
        $items = scandir($dir);
        foreach (($items === false ? [] : $items) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeScratch($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
