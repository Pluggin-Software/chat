<?php
declare(strict_types=0);

$config = [
    'module_machine_name' => 'es_chat',
    'version_number'      => '1.2.0',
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
                              'chat_mutes', 'chat_reports', 'chat_export_log', 'chat_records_officers',
                              'chat_typing'],
    'roles'               => ['[Chat] Admin', '[Chat] Room Creator'],
    // Message bodies, attachment original names, and a report's snapshot of
    // the reported message are sealed with this server's secrets.key
    // (Secrets), never copied between servers in the clear. Declared here
    // so SealedColumnsTest and DevSnapshot find them.
    'sealed'              => ['chat_messages' => ['body'], 'chat_attachments' => ['original_name'], 'chat_reports' => ['snapshot']],
    'admin_link'          => 'manage_settings',
    // Sent when someone is granted [Chat] Admin or [Chat] Room Creator; the
    // guide they read (Concerns/Guide.php) is the same one Help shows on
    // screen, so the two never disagree. There is no guide_roles filter for
    // the everyday "chat" section on purpose: anyone signed in can already
    // use chat with no role at all, so a welcome email only makes sense for
    // the two roles that add something to learn.
    'welcome'             => [
        'title'             => 'Chat',
        'blurb'             => 'Rooms, direct messages and small groups, right on this site.',
        // Deliberately empty: welcome-email.twig prints this straight into
        // an href, and a site-relative path in an email resolves against
        // the mail client's own document, not the site. role_guide_html()
        // builds the absolute address itself, from the page it is mounted on.
        'url'               => '',
        'guide_method'      => 'role_guide_html',
        'guide_roles'       => ['[Chat] Admin', '[Chat] Room Creator'],
        'guide_takes_roles' => true,
    ],
    'widget'              => ['title' => 'Chat', 'method' => 'widget'],
    'cron'                => ['chat_retention' => ['label' => 'Chat: delete messages past the retention setting',
                              'class' => 'Chat', 'method' => 'cron_retention', 'every' => 'daily 03:15']],
    // GIF search in the composer (Gifs), on only when chat_gifs is '1' and
    // this key is saved. 'Chat' resolves to estuaries_modules\Chat\Chat
    // (Integrations::provider_class()); probe_giphy is static.
    'integrations'        => [
        'giphy' => [
            'label'        => 'GIPHY (GIF search in Chat)',
            'kind'         => 'none',
            'secrets'      => ['api_key' => ['label' => 'API key', 'required' => true]],
            'provider'     => 'Chat',
            'probe'        => 'probe_giphy',
            'probe_static' => true,
            'roles'        => [1, 2],
        ],
    ],
    'requires'            => [],
];
