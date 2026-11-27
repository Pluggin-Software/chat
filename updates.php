<?php
/**
 * database updates for this version
 *
 * $updates = [
 *     "-- version number (1.2.2) --" => [
 *          "table_name" => "-- SQL Statement --",
 *          "table_name2" => "-- another SQL Statement --"
 *      ],
 * ];
 *
 * __run_update_function__ takes the NAME of a function, not a closure: the
 * runner logs "running update function {$ud_sql}()" before calling it, and
 * calls it as $ud_sql($this) — $this being the module instance.
 *
 * Keys are matched against core_updates by exact string, with no
 * version_compare anywhere, so renaming a key re-runs that migration. Add
 * forward; never renumber one that has shipped.
 */

if (!function_exists('chat_1_0_0_1_create_page')) {
    /**
     * Chat's own page, once (core 2.101.0 Modules::ensure_page()): /chat,
     * open to Authenticated Users (role 3), full page. A site that already
     * has one (or had one and deleted it on purpose) is left alone.
     *
     * When it cannot make the page — a core older than 2.101.0, or no site
     * loaded (a CLI run without --host) — it THROWS rather than returning a
     * log line: run_updates() records a version whose function returned,
     * whatever the line said, and a recorded 1.0.0.1 never runs again, so
     * the site would be left with no chat page for good. A throw is shown
     * in red and leaves the version unrecorded; it runs again on the next
     * pass (Run Updates, or `bin/estuaries migrate --host=H`) once the cause
     * is fixed.
     */
    function chat_1_0_0_1_create_page(\estuaries\Modules $module): string
    {
        if (!method_exists($module, 'ensure_page')) {
            throw new \RuntimeException(
                'Chat needs core 2.101.0 or later to create its page (Modules::ensure_page() is missing). '
                . 'Update core, then run updates again.'
            );
        }

        if ((int) ($module->core->site['core_sites_id'] ?? 0) < 1) {
            throw new \RuntimeException(
                'Chat could not create its page: no site is loaded. '
                . 'Run updates again from the site itself (Run Updates, or bin/estuaries migrate --host=H).'
            );
        }

        return $module->ensure_page([
            'title'     => 'Chat',
            'url'       => '/chat',
            'roles'     => '3',
            'full_page' => true,
        ]);
    }
}

$updates = [
    '1.0.0.1' => [
        '__run_update_function__' => 'chat_1_0_0_1_create_page',
    ],
];
