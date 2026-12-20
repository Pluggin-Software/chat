<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use Tests\Support\SqliteDB;

/**
 * Chat's 13 tables as SQLite DDL, mirroring assets/install/chat_*.sql column
 * for column (PackageTest::testTheSqliteSchemaHasTheInstallScriptsColumns
 * pins the two never drifting apart), plus the slice of core's own tables a
 * display-name lookup, a role check, a bell notification and an operational
 * setting actually read.
 *
 * Display names: confirmed with `codegraph explore "User::get_user"`
 * (web/core/classes/User.php:657) against CLAUDE.md's "user_registry has no
 * names" — `user_registry` holds login/account fields only (username,
 * user_email, active, deleted); the first and last name a profile shows live
 * in the separate `users` table (user_first, user_last), joined on user_id.
 * Chat reads BOTH: `users` for the name, `user_registry` for whether the
 * account is still active.
 */
final class ChatSchema
{
    public static function create(SqliteDB $db): void
    {
        foreach (self::chatTables() as $sql) {
            $db->exec($sql);
        }

        foreach (self::coreTables() as $sql) {
            $db->exec($sql);
        }
    }

    /** @return list<string> */
    private static function chatTables(): array
    {
        return [
            'CREATE TABLE chat_conversations (
                chat_conversations_id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL,
                name TEXT NOT NULL DEFAULT \'\',
                slug TEXT NULL,
                topic TEXT NOT NULL DEFAULT \'\',
                read_roles TEXT NOT NULL DEFAULT \'\',
                post_roles TEXT NOT NULL DEFAULT \'\',
                created_by INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                last_message_id INTEGER NOT NULL DEFAULT 0,
                archived_at TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            'CREATE TABLE chat_members (
                chat_members_id INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role TEXT NOT NULL DEFAULT \'member\',
                last_read_id INTEGER NOT NULL DEFAULT 0,
                muted INTEGER NOT NULL DEFAULT 0,
                hidden INTEGER NOT NULL DEFAULT 0,
                removed_at TEXT NULL,
                joined_at TEXT NOT NULL
            )',

            'CREATE TABLE chat_messages (
                chat_messages_id INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id INTEGER NOT NULL,
                parent_id INTEGER NOT NULL DEFAULT 0,
                user_id INTEGER NOT NULL,
                body TEXT NOT NULL,
                edited_at TEXT NULL,
                deleted_at TEXT NULL,
                reply_count INTEGER NOT NULL DEFAULT 0,
                last_reply_at TEXT NULL,
                reaction_counts TEXT NULL,
                created_at TEXT NOT NULL,
                changed_at TEXT NOT NULL
            )',

            'CREATE TABLE chat_tokens (
                message_id INTEGER NOT NULL,
                conversation_id INTEGER NOT NULL,
                token BLOB NOT NULL,
                PRIMARY KEY (token, conversation_id, message_id)
            )',

            'CREATE TABLE chat_mentions (
                message_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                PRIMARY KEY (message_id, user_id)
            )',

            'CREATE TABLE chat_reactions (
                message_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                emoji TEXT NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY (message_id, user_id, emoji)
            )',

            'CREATE TABLE chat_attachments (
                chat_attachments_id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL DEFAULT 0,
                conversation_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                stored_name TEXT NOT NULL,
                original_name TEXT NOT NULL,
                mime TEXT NOT NULL,
                size INTEGER NOT NULL,
                created_at TEXT NOT NULL
            )',

            'CREATE TABLE chat_blocks (
                user_id INTEGER NOT NULL,
                blocked_user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY (user_id, blocked_user_id)
            )',

            'CREATE TABLE chat_mutes (
                chat_mutes_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                muted_by INTEGER NOT NULL,
                until TEXT NULL,
                reason TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                lifted_at TEXT NULL
            )',

            'CREATE TABLE chat_reports (
                chat_reports_id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL,
                reported_by INTEGER NOT NULL,
                reason TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL DEFAULT \'open\',
                snapshot TEXT NULL,
                handled_by INTEGER NULL,
                handled_at TEXT NULL,
                created_at TEXT NOT NULL
            )',

            'CREATE TABLE chat_export_log (
                chat_export_log_id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor INTEGER NOT NULL,
                kind TEXT NOT NULL,
                conversation_id INTEGER NOT NULL DEFAULT 0,
                date_from TEXT NULL,
                date_to TEXT NULL,
                format TEXT NOT NULL,
                reason TEXT NOT NULL DEFAULT \'\',
                notified INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )',

            'CREATE TABLE chat_records_officers (
                chat_records_officers_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                granted_by INTEGER NOT NULL,
                granted_at TEXT NOT NULL,
                revoked_at TEXT NULL,
                revoked_by INTEGER NULL
            )',

            'CREATE TABLE chat_typing (
                conversation_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                thread_id INTEGER NOT NULL DEFAULT 0,
                typed_at TEXT NOT NULL,
                PRIMARY KEY (conversation_id, user_id)
            )',
        ];
    }

    /** @return list<string> */
    private static function coreTables(): array
    {
        return [
            // Mirrors web/core/assets/install/core_pages.sql, the columns a
            // module page lookup (module_links()) and a Router view actually read.
            'CREATE TABLE core_pages (
                core_pages_id INTEGER PRIMARY KEY AUTOINCREMENT,
                core_sites_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL DEFAULT 0,
                page_title TEXT NOT NULL DEFAULT \'\',
                content TEXT NOT NULL DEFAULT \'\',
                roles TEXT NULL,
                page_url TEXT NOT NULL DEFAULT \'\',
                parent_id INTEGER NOT NULL DEFAULT 0,
                page_order INTEGER NULL DEFAULT 0,
                date_created TEXT NOT NULL DEFAULT \'\',
                date_modified TEXT NOT NULL DEFAULT \'\',
                is_published INTEGER NULL,
                module_id TEXT NULL,
                full_page_module INTEGER NULL DEFAULT 0,
                module_vars TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/users.sql: just the display-name
            // columns a Chat presenter reads (User::get_user() reads *, Chat
            // only ever needs the name).
            'CREATE TABLE users (
                user_id INTEGER PRIMARY KEY,
                user_first TEXT NOT NULL DEFAULT \'\',
                user_last TEXT NOT NULL DEFAULT \'\'
            )',

            // Mirrors web/core/assets/install/user_registry.sql: login/account
            // fields only — names are NOT here (confirmed against User::get_user(),
            // which joins `users` for user_first/user_last).
            'CREATE TABLE user_registry (
                user_id INTEGER PRIMARY KEY,
                username TEXT NOT NULL DEFAULT \'\',
                user_email TEXT NOT NULL DEFAULT \'\',
                active INTEGER NOT NULL DEFAULT 1,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/user_roles.sql: what
            // Forms::role_checkbox_groups() reads for the Rooms form's role
            // pickers, and the Rooms list's role names.
            'CREATE TABLE user_roles (
                user_roles_id INTEGER PRIMARY KEY AUTOINCREMENT,
                role_name TEXT NOT NULL DEFAULT \'\',
                app_owner TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/user_roles_lu.sql.
            'CREATE TABLE user_roles_lu (
                urlu_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                user_roles_id INTEGER NOT NULL
            )',

            // Mirrors web/core/assets/install/CoreNotifications.sql.
            'CREATE TABLE CoreNotifications (
                CoreNotifications_id INTEGER PRIMARY KEY AUTOINCREMENT,
                token TEXT NULL,
                user_id INTEGER NOT NULL,
                title TEXT NULL,
                content TEXT NULL,
                link TEXT NULL,
                link_text TEXT NULL,
                date_created TEXT NULL,
                date_published TEXT NULL,
                deleted INTEGER NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/CoreNotifications_lu.sql.
            'CREATE TABLE CoreNotifications_lu (
                CoreNotifications_lu_id INTEGER PRIMARY KEY AUTOINCREMENT,
                CoreNotifications_id INTEGER NULL,
                user_id INTEGER NULL,
                date_read TEXT NULL,
                date_dismissed TEXT NULL,
                deleted INTEGER NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_settings.sql.
            'CREATE TABLE core_settings (
                core_settings_id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NULL,
                updated_by INTEGER NULL,
                date_updated TEXT NOT NULL DEFAULT \'\'
            )',

            // Mirrors core's core_integration_secrets.sql: where
            // Integrations::secret() finds the GIPHY key (GifsTest). scope
            // (core 2.109.0) is in every WHERE Secrets::get/set/forget/status
            // build, so it has to be here even though Chat never sets it.
            'CREATE TABLE core_integration_secrets (
                core_integration_secrets_id INTEGER PRIMARY KEY AUTOINCREMENT,
                integration_key TEXT NOT NULL,
                secret_name TEXT NOT NULL,
                scope TEXT NOT NULL DEFAULT \'\',
                secret_value TEXT NOT NULL,
                updated_by INTEGER NULL,
                date_updated TEXT NULL,
                date_created TEXT NOT NULL DEFAULT \'\'
            )',

            // Mirrors web/core/assets/install/core_presence.sql: who the bell
            // has seen lately (estuaries\Presence, core 2.102.0), which the
            // poll's `online` reads (PresenceTest).
            'CREATE TABLE core_presence (
                user_id INTEGER NOT NULL PRIMARY KEY,
                last_seen TEXT NOT NULL,
                hidden INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX last_seen ON core_presence (last_seen)',

            // Mirrors web/core/assets/install/core_flood.sql, for a test that
            // drives estuaries\Flood over the real DB rather than MemoryFlood.
            'CREATE TABLE core_flood (
                core_flood_id INTEGER PRIMARY KEY AUTOINCREMENT,
                event TEXT NOT NULL,
                identifier TEXT NOT NULL,
                created INTEGER NOT NULL,
                expires INTEGER NOT NULL
            )',
        ];
    }
}
