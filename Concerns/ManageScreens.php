<?php
declare(strict_types=0);

namespace estuaries_modules\Chat\Concerns;

use DateTimeImmutable;
use DateTimeZone;
use estuaries\ListView;
use estuaries\Search;
use estuaries\Templater;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Exports;
use estuaries_modules\Chat\Manage;
use estuaries_modules\Chat\Moderation;
use estuaries_modules\Chat\Presenter;

/**
 * Chat: the manage screens (m~/manage/rooms, settings, reports, mutes,
 * and the records screens: records, log, officers), their list fragments
 * and their saves.
 *
 * Part of the Chat class, split out of Chat.php by topic; it runs as Chat,
 * with all of its properties, constants and collaborators. The request
 * surface stays on Chat (rout_manage_*, ajax_*: thin wrappers listed in
 * REQUEST_METHODS); what the screens read and validate is Manage.
 */
trait ManageScreens
{

    /**
     * /chat/m~/manage/rooms: the rooms I may manage (every room for a chat
     * admin, the ones I run for a Room Creator), and the room form —
     * m~/manage/rooms/new opens it blank (the chat page's New room link),
     * m~/manage/rooms/{id} filled with that room. Saved by ajax_room_save.
     */
    private function manage_rooms_screen(array $get): string
    {
        if (!$this->may_manage('rooms')) {
            return $this->manage_denied();
        }

        $raw  = (string) ($get['id'] ?? '');
        $form = null;
        if ($raw === 'new') {
            $form = ['conversation_id' => 0, 'name' => '', 'topic' => '', 'read_roles' => [], 'post_roles' => [], 'archived' => false];
        } elseif ($raw !== '') {
            $room = $this->manage()->editable_room((int) $raw);
            if ($room === null) {
                return $this->manage_denied();
            }
            $form = [
                'conversation_id' => (int) $room['chat_conversations_id'],
                'name'            => (string) $room['name'],
                'topic'           => (string) $room['topic'],
                'read_roles'      => self::role_ids((string) $room['read_roles']),
                'post_roles'      => self::role_ids((string) $room['post_roles']),
                'archived'        => ($room['archived_at'] ?? null) !== null,
            ];
        }

        if ($form !== null) {
            $form['read_picker'] = $this->forms()->role_checkbox_groups('', 'read_roles', $form['read_roles'], null, false, [1, 2, 3]);
            $form['post_picker'] = $this->forms()->role_checkbox_groups('', 'post_roles', $form['post_roles'], null, false, [1, 2, 3]);
        }

        $list = $this->rooms_list();

        return $this->manage_render('manage-rooms', 'rooms', [
            'form'        => $form,
            'saved'       => self::flag($get, 'saved'),
            'unreadable'  => self::flag($get, 'unreadable'),
            'new_link'    => $this->manage_link('rooms') . '/new',
            'rooms_link'  => $this->manage_link('rooms'),
            'search_box'  => $list->search_box(ListView::query($get), 'Search rooms'),
            'list_target' => $list->target(),
            'list_html'   => $this->rooms_table($get),
        ]);
    }

    /**
     * Creates a room (conversation_id 0) or saves one I run: name, topic,
     * who can read (read_roles[], none = everyone signed in), who can post
     * (post_roles[], none = everyone who can read), archived. Conversations
     * makes the real checks (may_create_rooms() to create, can_moderate()
     * to change); answered with where the screen goes next.
     */
    private function manage_room_save(array $post): string
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$a->may_create_rooms()) {
            return $this->json_error("You can't create or change rooms", 403);
        }

        $id    = max(0, (int) ($post['conversation_id'] ?? 0));
        $name  = (string) ($post['name'] ?? '');
        $topic = (string) ($post['topic'] ?? '');
        $read  = (array) ($post['read_roles'] ?? []);
        $write = (array) ($post['post_roles'] ?? []);

        if ($id > 0 && $this->manage()->editable_room($id) === null) {
            return $this->json_error("You can't change this room", 403);
        }

        $result = $id > 0
            ? $this->conversations()->update_room($id, $name, $topic, $read, $write, (string) ($post['archived'] ?? '') === '1')
            : $this->conversations()->create_room($name, $topic, $read, $write);

        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        // a new room opens, ready for its first message — when I can read
        // it: a Room Creator who left their own roles out of who can read
        // would land on "That conversation isn't there any more", so they go
        // to the Rooms list, which says why. An edit goes back to the list.
        $new_id = (int) $result['id'];
        if ($id > 0) {
            $redirect = $this->manage_link('rooms') . '?saved=1';
        } else {
            $room     = $this->access()->conversation($new_id);
            $redirect = ($room !== null && $this->access()->can_read($room))
                ? $this->conversation_link($new_id)
                : $this->manage_link('rooms') . '?saved=1&unreadable=1';
        }

        return $this->json([
            'ok'              => true,
            'conversation_id' => $new_id,
            'redirect'        => $redirect,
        ]);
    }

    /**
     * /chat/m~/manage/settings: the six chat_ settings (Manage::SETTING_DEFAULTS),
     * for a chat admin. Saved by ajax_settings_save.
     */
    private function manage_settings_screen(array $get): string
    {
        if (!$this->may_manage('settings')) {
            return $this->manage_denied();
        }

        $a        = $this->access();
        $values   = $this->manage()->settings();
        $set_mb   = (int) $values['chat_max_upload_mb'];
        $real_mb  = $this->attachments()->max_mb();

        return $this->manage_render('manage-settings', 'settings', [
            'values'           => $values,
            'saved'            => self::flag($get, 'saved'),
            'poll_min'         => self::POLL_MIN,
            'poll_max'         => self::POLL_MAX,
            'retention_max'    => Manage::RETENTION_MAX,
            'upload_min'       => Manage::UPLOAD_MIN_MB,
            'upload_max'       => Manage::UPLOAD_MAX_MB,
            'upload_effective' => $real_mb,
            'upload_capped'    => $real_mb < $set_mb,
            'gif_warning'      => $values['chat_gifs'] === '1' && !$this->gifs()->key_saved(),
            'integrations_link' => '/' . trim((string) ($this->core->config['reserved_url_words']['admin_directory'] ?? 'admin'), '/') . '/integrations',
            'officers_link'    => $a->is_super_user() ? $this->manage_link('officers') : '',
        ]);
    }

    /** The Settings form's save: every value checked first (Manage::validate_settings()), then all saved, or none. */
    private function manage_settings_save(array $post): string
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('settings')) {
            return $this->json_error('Settings are for chat admins', 403);
        }

        $checked = Manage::validate_settings((array) $post);
        if (!$checked['ok']) {
            return $this->json_error($checked['message'], 400);
        }
        if (!$this->manage()->write_settings($checked['values'])) {
            return $this->json_error("The settings couldn't be saved — try again", 500);
        }

        return $this->json(['ok' => true, 'redirect' => $this->manage_link('settings') . '?saved=1']);
    }

    /**
     * /chat/m~/manage/reports: open reports, for a chat admin every one; for
     * someone who only runs rooms or groups, those conversations' own. Each
     * shows the message as it was when reported (the sealed snapshot),
     * handled through ajax_report_handle.
     */
    private function manage_reports_screen(array $get): string
    {
        if (!$this->may_manage('reports')) {
            return $this->manage_denied();
        }

        $list = $this->reports_list();

        return $this->manage_render('manage-reports', 'reports', [
            'search_box'  => $list->search_box(ListView::query($get), 'Search reports'),
            'list_target' => $list->target(),
            'list_html'   => $this->reports_table($get),
        ]);
    }

    /**
     * /chat/m~/manage/mutes: who is muted now (lifted with ajax_unmute), and
     * a form to mute someone (ajax_mute) for a while or until lifted.
     */
    private function manage_mutes_screen(array $get): string
    {
        if (!$this->may_manage('mutes')) {
            return $this->manage_denied();
        }

        $list = $this->mutes_list();

        return $this->manage_render('manage-mutes', 'mutes', [
            'picker'      => $this->forms()->type_ahead_select(
                'Person', 'user_id', $this->manage()->people_options(), [], 'chat-mute-user', true, 'Pick a person'
            ),
            'durations'   => self::MUTE_DURATIONS,
            'reason_max'  => Moderation::MUTE_REASON_MAX,
            'search_box'  => $list->search_box(ListView::query($get), 'Search mutes'),
            'list_target' => $list->target(),
            'list_html'   => $this->mutes_table($get),
        ]);
    }

    /**
     * /chat/m~/manage/records: the Records export, for a Records Officer
     * only — a Super User who is not one is refused like anyone else. Pick
     * any conversation (ajax_records_conversations searches room names and
     * members' names), the dates, CSV or PDF, a reason, and "Tell
     * participants" (ticked). The form is a plain POST to
     * submit_records_export, which answers with the file.
     */
    private function manage_records_screen(array $get): string
    {
        if (!$this->may_manage('records')) {
            return $this->manage_denied();
        }

        // a refused submit draws the form again with what was posted
        $retry  = $this->retry('records');
        $values = ($retry['values'] ?? []) + [
            'conversation_id' => 0, 'from' => '', 'to' => '', 'format' => 'csv', 'reason' => '', 'notify' => true,
        ];
        $picked = '';
        $conv   = (int) $values['conversation_id'] > 0 ? $this->access()->conversation((int) $values['conversation_id']) : null;
        if ($conv !== null) {
            $picked = $this->exports()->labels([$conv])[(int) $conv['chat_conversations_id']] ?? '';
        } else {
            $values['conversation_id'] = 0;
        }

        return $this->manage_render('manage-records', 'records', [
            'values'       => $values,
            'picked'       => $picked,
            'records_link' => $this->manage_link('records'),
            'reason_max'   => Exports::REASON_MAX,
            'pdf_max'      => Exports::PDF_MAX,
            'log_link'     => $this->access()->is_super_user() ? $this->manage_link('log') : '',
        ]);
    }

    /**
     * Records Officers only: up to Exports::FIND_LIMIT conversations
     * matching q, any kind, DMs included, each {id, kind, label}.
     */
    private function manage_records_conversations(array $post): string
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('records')) {
            return $this->json_error(Exports::NOT_OFFICER, 403);
        }

        return $this->json([
            'ok'            => true,
            'conversations' => $this->exports()->find_conversations((string) ($post['q'] ?? '')),
        ]);
    }

    /** /chat/m~/manage/log: every export ever made, for a Super User. Insert only: nothing here changes it. */
    private function manage_log_screen(array $get): string
    {
        if (!$this->may_manage('log')) {
            return $this->manage_denied();
        }

        $list = $this->log_list();

        return $this->manage_render('manage-log', 'log', [
            'officers_link' => $this->manage_link('officers'),
            'search_box'    => $list->search_box(ListView::query($get), 'Search the log'),
            'list_target'   => $list->target(),
            'list_html'     => $this->log_table($get),
        ]);
    }

    /** /chat/m~/manage/officers: the Records Officers, for a Super User to grant and revoke. */
    private function manage_officers_screen(array $get): string
    {
        if (!$this->may_manage('officers')) {
            return $this->manage_denied();
        }

        $list = $this->officers_list();
        $past = $this->past_officers_list();

        return $this->manage_render('manage-officers', 'officers', [
            'past_search_box'  => $past->search_box(ListView::query([]), 'Search past officers'),
            'past_list_target' => $past->target(),
            'past_list_html'   => $this->past_officers_table([]),
            'picker'      => $this->forms()->type_ahead_select(
                'Person', 'user_id', $this->exports()->officer_candidates(), [], 'chat-officer-user', true, 'Pick a person'
            ),
            'log_link'    => $this->manage_link('log'),
            'search_box'  => $list->search_box(ListView::query($get), 'Search officers'),
            'list_target' => $list->target(),
            'list_html'   => $this->officers_table($get),
        ]);
    }

    /** A Super User grants (decision=grant) or revokes (decision=revoke) user_id's Records Officer row. */
    private function manage_records_officer(array $post): string
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('officers')) {
            return $this->json_error(Exports::NOT_SUPER, 403);
        }

        $user_id = max(0, (int) ($post['user_id'] ?? 0));
        $result  = match ((string) ($post['decision'] ?? '')) {
            'grant'  => $this->exports()->grant_officer($user_id),
            'revoke' => $this->exports()->revoke_officer($user_id),
            default  => ['ok' => false, 'message' => 'Pick grant or revoke.'],
        };
        if (!$result['ok']) {
            return $this->json_error((string) $result['message'], 400);
        }

        return $this->json(['ok' => true, 'redirect' => $this->manage_link('officers')]);
    }

    /**
     * A refused plain-POST submit (submit_export, submit_records_export):
     * the reason queued as the page's message, and what was posted kept
     * for the screen the same request draws next (retry()), so nobody
     * types it again. In the session, because PostRouter's instance is not
     * the one that draws the page; spent by the first read.
     */
    private function refused_submit(string $form, string $message, array $values): void
    {
        $this->core->set_message_error(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $this->core->session['chat_retry'] = ['form' => $form, 'message' => $message, 'values' => $values];
    }

    /** What refused_submit() kept for $form, once; null when nothing was (or it was another form's: dropped). */
    private function retry(string $form): ?array
    {
        $kept = $this->core->session['chat_retry'] ?? null;
        unset($this->core->session['chat_retry']);

        return (is_array($kept) && ($kept['form'] ?? '') === $form) ? $kept : null;
    }

    /**
     * One list fragment ($screen: rooms, reports, mutes, log, officers,
     * past_officers), for
     * search, sort and paging. Gates itself: PostRouter reaches the ajax_
     * wrapper by name.
     */
    private function manage_fragment(string $screen, array $post): string
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage($screen)) {
            return $this->fragment_denied();
        }

        return match ($screen) {
            'rooms'   => $this->rooms_table($post),
            'reports' => $this->reports_table($post),
            'mutes'    => $this->mutes_table($post),
            'log'      => $this->log_table($post),
            'officers' => $this->officers_table($post),
            'past_officers' => $this->past_officers_table($post),
        };
    }


    /**
     * Who may open each manage screen (and post its list and save):
     * rooms → anyone who may create rooms (a Room Creator then sees only
     * the rooms they run); settings, mutes → a chat admin; reports → a chat
     * admin, or someone who runs a room or group (who then sees only those
     * conversations' reports, never the site's); records → a Records
     * Officer and nobody else (no role implies it, Super User included);
     * log, officers → a Super User.
     */
    private function may_manage(string $screen): bool
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return false;
        }

        return match ($screen) {
            'rooms'             => $a->may_create_rooms(),
            'settings', 'mutes' => $a->is_chat_admin(),
            'reports'           => $a->is_chat_admin() || $this->manage()->administered_ids() !== [],
            'records'           => $this->exports()->is_officer($a->me()),
            'log', 'officers', 'past_officers' => $a->is_super_user(),
            default             => false,
        };
    }

    /** Signed out: the sign-in prompt. Signed in without the role: one plain line. */
    private function manage_denied(): string
    {
        if ($this->access()->me() < 1) {
            return $this->login_prompt('Sign in to manage chat.');
        }

        return '<div class="chat-manage"><p class="chat-manage-denied">' . self::NO_ACCESS . '</p></div>';
    }

    /** A list fragment's refusal: the same line, with a 403. */
    private function fragment_denied(): string
    {
        $this->response_status = 403;
        if (!headers_sent()) {
            http_response_code(403);
        }

        return '<p class="chat-manage-denied">' . self::NO_ACCESS . '</p>';
    }

    /** {chat page}/m~/manage/{screen}. */
    private function manage_link(string $screen): string
    {
        return (string) ($this->links['manage_' . $screen]
            ?? rtrim((string) ($this->links['index'] ?? '/chat'), '/') . '/m~/manage/' . $screen);
    }

    /**
     * Renders one manage screen: its template with the tab row (only the
     * screens I may open, plus Back to chat) and its own script registered
     * for this page alone (manage.js; chat.js stays out of the way, since
     * it finds no chat page here).
     */
    private function manage_render(string $template, string $screen, array $vars): string
    {
        $this->core->set_alljs(['chat_manage' => $this->js_folder . '/manage.js']);

        return Templater::fill_template($this->module_path . '/assets/templates/' . $template . '.twig', null, $vars + [
            'tabs'       => $this->manage_tabs($screen),
            'index_link' => (string) ($this->links['index'] ?? '/chat'),
        ]);
    }

    /**
     * The tab row, built here once for every template ({% include %} does
     * not work). Officers has no tab of its own: the Log and Settings
     * screens link a Super User to it.
     */
    private function manage_tabs(string $current): \Twig\Markup
    {
        $tabs = [
            'rooms'    => ['Rooms', 'fa-comments'],
            'settings' => ['Settings', 'fa-gear'],
            'reports'  => ['Reports', 'fa-flag'],
            'mutes'    => ['Mutes', 'fa-bell-slash'],
            'records'  => ['Records', 'fa-file-export'],
            'log'      => ['Log', 'fa-list'],
        ];
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        $html = '<nav class="chat-manage-tabs" aria-label="Chat management">'
            . '<a class="chat-manage-back" href="' . $e((string) ($this->links['index'] ?? '/chat')) . '">'
            . '<i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to chat</a><ul>';
        foreach ($tabs as $key => [$label, $icon]) {
            if (!$this->may_manage($key)) {
                continue;
            }
            $on    = $key === $current;
            $html .= '<li><a href="' . $e($this->manage_link($key)) . '"' . ($on ? ' aria-current="page" class="is-current"' : '') . '>'
                . '<i class="fa-solid ' . $icon . '" aria-hidden="true"></i> ' . $label . '</a></li>';
        }

        return new \Twig\Markup($html . '</ul></nav>', 'UTF-8');
    }

    private function rooms_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_rooms_table', 'chat-manage-rooms-list',
            Manage::ROOM_COLUMNS,
            'name', 'asc', 50, 'rooms'
        );
    }

    private function rooms_table(array $src): string
    {
        $list   = $this->rooms_list();
        $result = $this->manage()->rooms($list, $src);
        $names  = $this->manage()->role_names();
        $zone   = $this->site_zone();
        $edit   = $this->manage_link('rooms');

        $rows = [];
        foreach ($result['rows'] as $r) {
            $id     = (int) $r['chat_conversations_id'];
            $rows[] = [
                'name'     => (string) $r['name'],
                'topic'    => (string) $r['topic'],
                'read'     => Manage::roles_label((string) $r['read_roles'], $names, 'Everyone signed in'),
                'post'     => Manage::roles_label((string) $r['post_roles'], $names, 'Everyone who can read'),
                'archived' => ($r['archived_at'] ?? null) !== null,
                'created'  => $this->display_time((string) $r['created_at'], $zone, 'M j, Y'),
                'edit'     => $edit . '/' . $id,
                'open'     => $this->conversation_link($id),
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/manage-rooms-table.twig', null, [
            'rows'     => $rows,
            'controls' => $list->controls($result['state']),
            'sortbar'  => $this->sortbar($list, $result['state'], Manage::ROOM_COLUMNS),
            'filtered' => Search::has_terms($result['state']['q']),
        ]);
    }

    private function reports_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_reports_table', 'chat-manage-reports-list',
            Manage::REPORT_COLUMNS,
            'when', 'desc', 50, 'reports'
        );
    }

    /**
     * Open reports as the screen shows them. In memory (ListView::window()):
     * the text searched is the opened snapshot, which SQL cannot read.
     */
    private function reports_table(array $src): string
    {
        $a      = $this->access();
        $filter = $a->is_chat_admin() ? [] : ['conversation_ids' => $this->manage()->administered_ids()];
        $open   = $this->moderation()->open_reports($filter);

        $people = [];
        foreach ($open as $r) {
            $people[] = (int) $r['author_id'];
            $people[] = (int) $r['reported_by'];
        }
        $names = Presenter::lookup_names($this->core, array_values(array_unique($people)));
        $zone  = $this->site_zone();

        $convs = [];
        $rows  = [];
        foreach ($open as $r) {
            $cid  = (int) $r['conversation_id'];
            $conv = $convs[$cid] ??= ($a->conversation($cid) ?? []);
            $kind = (string) ($conv['kind'] ?? '');

            $rows[] = [
                'chat_reports_id' => (int) $r['chat_reports_id'],
                'created_at'      => (string) $r['created_at'],
                'when'            => $this->display_time((string) $r['created_at'], $zone, 'M j, g:i a'),
                'conversation'    => match ($kind) {
                    'dm'    => 'Direct message',
                    'group' => 'Group',
                    default => (string) ($conv['name'] ?? '') !== '' ? (string) $conv['name'] : 'A room',
                },
                'from'            => $names[(int) $r['author_id']] ?? Presenter::NOBODY,
                'reporter'        => $names[(int) $r['reported_by']] ?? Presenter::NOBODY,
                'snapshot'        => (string) $r['snapshot'],
                'reason'          => (string) $r['reason'],
                'deleted'         => ($r['message_deleted_at'] ?? null) !== null,
                'link'            => ($conv !== [] && $a->can_read($conv))
                    ? $this->conversation_link($cid) . '?m=' . (int) $r['message_id'] : '',
            ];
        }

        $list   = $this->reports_list();
        $window = $list->window(
            $rows, $src,
            static fn(array $r): array => [$r['snapshot'], $r['reason'], $r['conversation'], $r['from'], $r['reporter']],
            [
                'when'         => static fn(array $r): string => $r['created_at'],
                'conversation' => static fn(array $r): string => mb_strtolower($r['conversation']),
                'from'         => static fn(array $r): string => mb_strtolower($r['from']),
                'reporter'     => static fn(array $r): string => mb_strtolower($r['reporter']),
            ],
            'chat_reports_id'
        );

        return Templater::fill_template($this->module_path . '/assets/templates/manage-reports-table.twig', null, [
            'rows'     => $window['rows'],
            'controls' => $list->controls($window['state']),
            'sortbar'  => $this->sortbar($list, $window['state'], Manage::REPORT_COLUMNS),
            'filtered' => Search::has_terms($window['state']['q']),
        ]);
    }

    private function log_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_log_table', 'chat-manage-log-list',
            Exports::LOG_COLUMNS,
            'when', 'desc', 50, 'log'
        );
    }

    private function log_table(array $src): string
    {
        $list   = $this->log_list();
        $result = $this->exports()->log($list, $src);
        $zone   = $this->site_zone();

        $rows = [];
        foreach ($result['rows'] as $r) {
            $rows[] = [
                'when'         => $this->display_time((string) $r['created_at'], $zone, 'M j, Y g:i a'),
                'actor'        => (string) $r['actor_name'],
                'kind'         => (string) $r['kind_label'],
                'conversation' => (string) $r['conversation'],
                'dates'        => (string) $r['dates'],
                'format'       => strtoupper((string) $r['format']),
                'reason'       => (string) $r['reason'],
                'notified'     => (int) $r['notified'] === 1,
                'records'      => (string) $r['kind'] === 'records',
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/manage-log-table.twig', null, [
            'rows'     => $rows,
            'controls' => $list->controls($result['state']),
            'sortbar'  => $this->sortbar($list, $result['state'], Exports::LOG_COLUMNS),
            'filtered' => Search::has_terms($result['state']['q']),
        ]);
    }

    /** The officers list's columns: key => header label. */
    private const OFFICER_COLUMNS = ['name' => 'Officer', 'granted' => 'Granted'];

    private function officers_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_officers_table', 'chat-manage-officers-list',
            self::OFFICER_COLUMNS,
            'name', 'asc', 50, 'officers'
        );
    }

    /** The past officers list's columns: key => header label. */
    private const PAST_OFFICER_COLUMNS = ['name' => 'Officer', 'revoked' => 'Revoked'];

    private function past_officers_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_past_officers_table', 'chat-manage-past-officers-list',
            self::PAST_OFFICER_COLUMNS,
            'revoked', 'desc', 50, 'past'
        );
    }

    /** Every closed officer stint: a revoke keeps its row (Exports::revoke_officer()), so a person granted twice shows twice. */
    private function past_officers_table(array $src): string
    {
        $zone = $this->site_zone();
        $rows = [];
        foreach ($this->exports()->officers(true) as $o) {
            $rows[] = $o + [
                'granted' => $this->display_time($o['granted_at'], $zone, 'M j, Y'),
                'revoked' => $this->display_time($o['revoked_at'], $zone, 'M j, Y'),
            ];
        }

        $list   = $this->past_officers_list();
        $window = $list->window(
            $rows, $src,
            static fn(array $r): array => [$r['name'], $r['granted_by'], $r['revoked_by']],
            [
                'name'    => static fn(array $r): string => mb_strtolower($r['name']),
                'revoked' => static fn(array $r): string => $r['revoked_at'],
            ],
            'id'
        );

        return Templater::fill_template($this->module_path . '/assets/templates/manage-past-officers-table.twig', null, [
            'rows'     => $window['rows'],
            'controls' => $list->controls($window['state']),
            'sortbar'  => $this->sortbar($list, $window['state'], self::PAST_OFFICER_COLUMNS),
            'filtered' => Search::has_terms($window['state']['q']),
        ]);
    }

    /** In memory (ListView::window()): a site has a handful of officers. */
    private function officers_table(array $src): string
    {
        $zone = $this->site_zone();
        $rows = [];
        foreach ($this->exports()->officers() as $o) {
            $rows[] = $o + ['granted' => $this->display_time($o['granted_at'], $zone, 'M j, Y')];
        }

        $list   = $this->officers_list();
        $window = $list->window(
            $rows, $src,
            static fn(array $r): array => [$r['name'], $r['granted_by']],
            [
                'name'    => static fn(array $r): string => mb_strtolower($r['name']),
                'granted' => static fn(array $r): string => $r['granted_at'],
            ],
            'user_id'
        );

        return Templater::fill_template($this->module_path . '/assets/templates/manage-officers-table.twig', null, [
            'rows'     => $window['rows'],
            'controls' => $list->controls($window['state']),
            'sortbar'  => $this->sortbar($list, $window['state'], self::OFFICER_COLUMNS),
            'filtered' => Search::has_terms($window['state']['q']),
        ]);
    }

    private function mutes_list(): ListView
    {
        return new ListView(
            __CLASS__, 'ajax_mutes_table', 'chat-manage-mutes-list',
            Manage::MUTE_COLUMNS,
            'created', 'desc', 50, 'mutes'
        );
    }

    private function mutes_table(array $src): string
    {
        $list   = $this->mutes_list();
        $result = $this->manage()->mutes($list, $src);
        $zone   = $this->site_zone();

        $rows = [];
        foreach ($result['rows'] as $r) {
            $name = trim($r['user_first'] . ' ' . $r['user_last']);
            $by   = trim($r['by_first'] . ' ' . $r['by_last']);

            $rows[] = [
                'user_id' => (int) $r['user_id'],
                'name'    => $name !== '' ? $name : Presenter::NOBODY,
                'until'   => $r['until'] === null ? 'Until lifted' : $this->display_time((string) $r['until'], $zone, 'M j, g:i a'),
                'reason'  => (string) $r['reason'],
                'by'      => $by !== '' ? $by : Presenter::NOBODY,
                'created' => $this->display_time((string) $r['created_at'], $zone, 'M j, Y'),
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/manage-mutes-table.twig', null, [
            'rows'     => $rows,
            'controls' => $list->controls($result['state']),
            'sortbar'  => $this->sortbar($list, $result['state'], Manage::MUTE_COLUMNS),
            'filtered' => Search::has_terms($result['state']['q']),
        ]);
    }

    /**
     * "Sort by" for a phone, where the table head (and its sort buttons) is
     * hidden: the same ListView sort buttons in a row above the cards — the
     * same keys, the same whitelist, the same request as the headers, the
     * search carried along.
     */
    private function sortbar(ListView $list, array $state, array $columns): \Twig\Markup
    {
        $html = '<div class="chat-manage-sortbar"><span>Sort by</span>';
        foreach ($columns as $key => $label) {
            $html .= $list->sort_button($label, $key, $state);
        }

        return new \Twig\Markup($html . '</div>', 'UTF-8');
    }

    /** A stored server time in the site's timezone, '' when it doesn't parse. */
    private function display_time(string $stored, DateTimeZone $zone, string $format): string
    {
        $ts = strtotime($stored);

        return $ts === false ? '' : (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format($format);
    }

    /** "10,11" → [10, 11]. */
    private static function role_ids(string $list): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $list)), static fn(int $id): bool => $id > 0));
    }

    /** ?saved=1 after a save, from the route's $get or the query string. */
    private static function flag(array $get, string $key): bool
    {
        return (string) ($get[$key] ?? $_GET[$key] ?? '') === '1';
    }

}
