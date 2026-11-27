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
     */
    function chat_1_0_0_1_create_page(\estuaries\Modules $module): string
    {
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
