<?php
declare(strict_types=0);

$config = [
    'module_machine_name' => 'es_chat',
    'version_number'      => '1.0.0',
    // templates render with Twig autoescape on (Templater::declares_autoescape())
    'autoescape'          => true,
    'module_name'         => 'Chat',
    'author'              => 'Kevin Bruce',
    // Bare filenames: Modules::set_allcss()/set_alljs() join these to
    // css_folder/js_folder ({modules_folder}/Chat/assets/css|js), the same
    // convention as Checkout's "styles.css" and DeskReservations' entries.
    // A leading "/assets/css/..." here would double the path.
    'css'                 => ['chat.css'],
    'js'                  => ['chat.js'],
    // Modules::install_tables() reads THIS list and creates any table in it
    // that is missing, from assets/install/{table}.sql. Keep this and the
    // folder's .sql files in step (CLAUDE.md).
    'db_tables'           => ['chat_conversations', 'chat_members', 'chat_messages', 'chat_tokens',
                              'chat_mentions', 'chat_reactions', 'chat_attachments', 'chat_blocks',
                              'chat_mutes', 'chat_reports', 'chat_export_log', 'chat_records_officers'],
    'roles'               => ['[Chat] Admin', '[Chat] Room Creator'],
    // Message bodies and attachment original names will be sealed with this
    // server's secrets.key (Secrets) once Sealer.php writes them that way.
    // NOT declared here yet on purpose (task 2 finding): SealedColumnsTest's
    // owner-folder resolution (tests/Unit/Core/SealedColumnsTest.php) only
    // checks web/core/modules/{owner} and web/modules/{owner}, never
    // web/modules-added/{owner} — unlike SealedColumns::declared() itself,
    // which already reads all three roots. Declaring 'sealed' here before
    // that test is fixed makes it include() a config.php that is not where it
    // looked and fail. Add this back, and fix that test, in the task that
    // builds Sealer.php.
    // 'sealed' => ['chat_messages' => ['body'], 'chat_attachments' => ['original_name']],
    'admin_link'          => 'manage_settings',
    'widget'              => ['title' => 'Chat', 'method' => 'widget'],
    'cron'                => ['chat_retention' => ['label' => 'Chat: delete messages past the retention setting',
                              'class' => 'Chat', 'method' => 'cron_retention', 'every' => 'daily 03:15']],
    'integrations'        => [],   // 'giphy' added in Task 13
    'requires'            => [],
];
