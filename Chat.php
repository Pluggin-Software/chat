<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use DateTimeImmutable;
use DateTimeZone;
use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\Export;
use estuaries\Flood;
use estuaries\Integrations;
use estuaries\Modules;
use estuaries\ModulesInterface;
use estuaries\Presence;
use estuaries\Search;
use estuaries\Settings;
use estuaries\Templater;

/**
 * Chat: rooms, direct messages and small groups for any Estuaries site —
 * search, attachments, reactions and threads, with message text sealed with
 * the server's secrets.key.
 *
 * This class is the request surface. The page (rout_index, rout_c) is drawn
 * once and then kept current by assets/js/chat.js, which posts the ajax_
 * handlers below every few seconds. Every rule about who may do what lives
 * in Access; the handlers only ask it, then hand the work to Conversations,
 * Messages and Presenter.
 *
 * Every handler:
 *   - is listed in REQUEST_METHODS (PostRouter answers nothing else);
 *   - opens with its own signed-in check (a Guest has no user_id and is
 *     refused the same way), answering 401 JSON;
 *   - refuses a conversation the caller cannot read with Access::NOT_THERE
 *     and 403, the same words and code as for one that does not exist.
 * Requests post conversation_id / message_id, never a field named `id`:
 * PostRouter would call the handler with that value alone.
 */
class Chat extends Modules implements ModulesInterface
{
    use Concerns\ManageScreens;
    use Concerns\Guide;

    public const REQUEST_METHODS = [
        'ajax_bootstrap', 'ajax_open', 'ajax_history', 'ajax_poll', 'ajax_send',
        'ajax_people', 'ajax_start', 'ajax_leave', 'ajax_mute_conversation',
        'ajax_mark_read', 'ajax_browse_rooms', 'ajax_rejoin', 'widget',
        'ajax_edit', 'ajax_delete', 'ajax_block', 'ajax_unblock', 'ajax_blocked',
        'ajax_search', 'ajax_members', 'ajax_upload', 'rout_file', 'ajax_react',
        'ajax_thread', 'ajax_gif_search', 'ajax_gif_pick', 'rout_gif_preview',
        'ajax_report', 'ajax_member_remove', 'ajax_mute', 'ajax_unmute',
        'ajax_report_handle', 'ajax_members_list',
        'ajax_rooms_table', 'ajax_room_save', 'ajax_settings_save', 'ajax_reports_table', 'ajax_mutes_table',
        'submit_export', 'submit_records_export', 'ajax_records_conversations', 'ajax_records_officer',
        'ajax_log_table', 'ajax_officers_table', 'ajax_past_officers_table',
        'ajax_presence_hidden',
    ];

    /** Poll interval (core_settings chat_poll_seconds), seconds. */
    public const POLL_DEFAULT = 3;
    public const POLL_MIN     = 2;
    public const POLL_MAX     = 30;

    /** Attachment limit (chat_max_upload_mb) when nothing is set. */
    public const UPLOAD_DEFAULT_MB = 10;

    /** People the + dialog suggests at once. */
    public const PEOPLE_LIMIT = 10;

    /** Rows read to find PEOPLE_LIMIT the DM rule allows. */
    private const PEOPLE_SCAN = 60;

    /** @-completion offers at most this many readers of the open conversation. */
    public const MENTION_LIMIT = 8;

    /** Rows read to find MENTION_LIMIT readers of the conversation. */
    private const MENTION_SCAN = 60;

    /** The dashboard widget: unread rows shown at most, previewed characters, and recent rows when nothing is unread. */
    public const WIDGET_ROWS    = 5;
    public const WIDGET_RECENT  = 2;
    public const PREVIEW_CHARS  = 60;

    private const SIGNED_OUT = 'Sign in to use chat.';

    /** ajax_presence_hidden's answer while the site has who's online turned off. */
    public const PRESENCE_OFF = "Showing who's online is turned off on this site.";

    /** What a manage screen says to someone signed in without the role for it. */
    public const NO_ACCESS = "You don't have access to this page.";

    /** The Mute someone form's lengths, in minutes ('' = until lifted). */
    public const MUTE_DURATIONS = [
        ['value' => '60', 'label' => '1 hour'],
        ['value' => '1440', 'label' => '1 day'],
        ['value' => '10080', 'label' => '1 week'],
        ['value' => '43200', 'label' => '30 days'],
        ['value' => '', 'label' => 'Until lifted'],
    ];

    /** The HTTP status the last handler answered with (200 unless json_error() set one). */
    public int $response_status = 200;

    /** Collaborators, built once per instance; a test swaps one in by name. */
    private array $parts = [];

    function __construct(Core $core, $get = [], $post = [], $session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = null)
    {
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        $this->module_links(__CLASS__);
        $this->base_url  = $this->url_up_to_module;
        $this->url_array = $this->core->module_url_array;

        $this->loader();
    }

    /**
     * Core draws the page through here (Core::run_module_class_process), so it
     * hands over to view(), which maps the segments after m~ onto rout_ methods.
     */
    public function process($get = [], $post = [])
    {
        return $this->view(null, $get, $post);
    }

    public function add($get = [], $post = [])
    {
        return '';
    }

    public function edit($id, $get = [], $post = [])
    {
        return '';
    }

    public function delete($id, $get = [], $post = [])
    {
        return '';
    }

    public function form_prep(array $vars_array)
    {
        return '';
    }

    /* ------------------------------------------------------------ pages */

    /** /chat: the page, nothing open. */
    public function rout_index($get = [], $post = [])
    {
        return $this->page(0);
    }

    /**
     * /chat/m~/c/{id}: the page with that conversation open, optionally at
     * one message in it (?m={message_id} — a report bell's link, built the
     * same way a search result scrolls to one with ajax_open's around_id).
     */
    public function rout_c($get = [], $post = [])
    {
        return $this->page(
            max(0, (int) ($get['id'] ?? 0)),
            max(0, (int) ($get['m'] ?? $_GET['m'] ?? 0))
        );
    }

    /**
     * /chat/m~/guide: the user guide on screen — reached from the list
     * header's ⋯ menu — rendering the same sections the welcome email
     * carries (Concerns\Guide::role_guide_html()), so the two never
     * disagree. A signed-in reader gets the everyday section; a chat
     * admin, a Room Creator, or a Super User (Access::may_create_rooms())
     * gets the admin one as well.
     */
    public function rout_guide($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->login_prompt(self::SIGNED_OUT);
        }

        return $this->guide_screen($a->may_create_rooms() ? self::GUIDE_FULL : ['chat']);
    }

    /**
     * /chat/m~/file/{id}: one attachment, opened, for a reader of its
     * conversation (Attachments::response() decides, and answers the same
     * plain 404 for a file I may not have as for one that is not there).
     * Streams and exits: nothing of the page is drawn around it. Listed in
     * REQUEST_METHODS like every handler; a POST reaches the same check.
     */
    public function rout_file($get = [], $post = [])
    {
        $response = $this->attachments()->response(max(0, (int) ($get['id'] ?? 0)));

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        // with headers already gone, the file would go out under someone
        // else's Content-Type and none of its locks: send nothing
        if (headers_sent()) {
            exit;
        }
        http_response_code($response['status']);
        foreach ($response['headers'] as $header) {
            header($header);
        }
        echo $response['body'];
        exit;
    }

    /**
     * /chat/m~/gif/preview?u={token}: one search result's preview, fetched
     * from GIPHY by the server so the browser never contacts GIPHY. Gifs
     * decides (a signed-in reader, the switch on, a preview token that is
     * ours, unexpired and GIPHY media, bytes that are a GIF or WebP) and
     * answers a plain 404 for anything else. Streams and exits like
     * rout_file. No conversation check: a preview carries no conversation.
     */
    public function rout_gif_preview($get = [], $post = [])
    {
        $token    = (string) ($get['u'] ?? $_GET['u'] ?? '');
        $response = $this->gifs()->preview($token);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (headers_sent()) {
            exit;
        }
        http_response_code($response['status']);
        foreach ($response['headers'] as $header) {
            header($header);
        }
        echo $response['body'];
        exit;
    }

    /**
     * The chat page's Export… dialog (a room export for its moderators, a
     * personal one for anyone who can read the conversation): a plain POST
     * with its CSRF token, not AJAX, so the answer can be the file, and
     * never a GET, since it writes the audit row. Posted to the
     * conversation's own page, so a refusal queues the reason as the page's
     * message and returns false, and the page draws again with that
     * conversation open and the dialog refilled (retry()); a download
     * sends the file and exits. Exports decides: readability first, then
     * the role, then the log row, then the file.
     */
    public function submit_export($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = max(0, (int) ($post['conversation_id'] ?? 0));
        $kind   = (string) ($post['kind'] ?? '');
        $from   = trim((string) ($post['from'] ?? ''));
        $to     = trim((string) ($post['to'] ?? ''));
        $format = (string) ($post['format'] ?? 'csv');

        $result = match ($kind) {
            'room'     => $this->exports()->room($id, $from !== '' ? $from : null, $to !== '' ? $to : null, $format),
            'personal' => $this->exports()->personal($id, $from !== '' ? $from : null, $to !== '' ? $to : null, $format),
            default    => ['ok' => false, 'message' => Access::NOT_THERE],
        };
        if (!$result['ok']) {
            $this->refused_submit('export', (string) $result['message'], [
                'conversation_id' => $id,
                'from'            => mb_substr($from, 0, 10),
                'to'              => mb_substr($to, 0, 10),
                'format'          => in_array($format, Exports::FORMATS, true) ? $format : 'csv',
            ]);

            return false;
        }

        Export::send($result['bytes'], $result['filename'], $result['mime']);
    }

    /**
     * The Records export form's submit (m~/manage/records): a plain POST
     * with its CSRF token, not AJAX, so the answer can be the file. A
     * Records Officer only — never implied by roles 1 or 2 (Exports::records()
     * decides, and requires a reason). A refusal queues the reason as the
     * page's message and returns false, and the Records screen draws again
     * under it with what was posted (retry()); a download sends the file
     * and exits.
     */
    public function submit_records_export($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $from   = trim((string) ($post['from'] ?? ''));
        $to     = trim((string) ($post['to'] ?? ''));
        $result = $this->exports()->records(
            max(0, (int) ($post['conversation_id'] ?? 0)),
            $from !== '' ? $from : null,
            $to !== '' ? $to : null,
            (string) ($post['format'] ?? 'csv'),
            (string) ($post['reason'] ?? ''),
            (string) ($post['notify'] ?? '') === '1'
        );
        if (!$result['ok']) {
            $format = (string) ($post['format'] ?? 'csv');
            $this->refused_submit('records', (string) $result['message'], [
                'conversation_id' => max(0, (int) ($post['conversation_id'] ?? 0)),
                'from'            => mb_substr($from, 0, 10),
                'to'              => mb_substr($to, 0, 10),
                'format'          => in_array($format, Exports::FORMATS, true) ? $format : 'csv',
                'reason'          => mb_substr((string) ($post['reason'] ?? ''), 0, Exports::REASON_MAX),
                'notify'          => (string) ($post['notify'] ?? '') === '1',
            ]);

            return false;
        }

        Export::send($result['bytes'], $result['filename'], $result['mime']);
    }

    /* ------------------------------------------------------------- reads */

    /** The side list, and who among the people I could message is online. */
    public function ajax_bootstrap($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        return $this->json([
            'ok'          => true,
            'list'        => $this->side_list(),
            'online'      => $this->online()->people(),
            'server_time' => self::now(),
        ]);
    }

    /**
     * One conversation: its header, a page of messages, and my read position
     * moved to the end of it. A room I left comes back onto my list (a link
     * to it always works). `around_id` (a search result's message id) opens
     * the page that contains that message instead of the latest page;
     * `has_earlier` then means "more before the earliest message shown",
     * not "more before the newest", since the window is not anchored at 0.
     */
    public function ajax_open($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id   = (int) ($post['conversation_id'] ?? 0);
        $conv = $this->readable($id);
        if ($conv === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        if ($conv['kind'] === 'room') {
            $mine = $a->member($id, $a->me());
            if ($mine !== null && (int) ($mine['hidden'] ?? 0) === 1) {
                $this->conversations()->rejoin($id);
            }
        }

        $around_id = max(0, (int) ($post['around_id'] ?? 0));

        // taken before the read, so the first poll misses nothing written during it
        $server_time = self::now();
        $messages    = $around_id > 0
            ? $this->messages()->around($id, $around_id)
            : $this->messages()->history($id);

        $has_earlier = $around_id > 0
            ? count(array_filter($messages, static fn(array $m): bool => (int) $m['id'] <= $around_id)) >= Messages::PAGE
            : count($messages) >= Messages::PAGE;

        $this->conversations()->mark_read($id, self::newest_id($messages));

        return $this->json([
            'ok'           => true,
            'conversation' => $this->header($conv),
            'messages'     => $messages,
            'has_earlier'  => $has_earlier,
            'around_id'    => $around_id,
            'server_time'  => $server_time,
            'list'         => $this->side_list(),
        ]);
    }

    /** The page of messages before before_id (scrolling up). */
    public function ajax_history($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id = (int) ($post['conversation_id'] ?? 0);
        if ($this->readable($id) === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $messages = $this->messages()->history($id, max(0, (int) ($post['before_id'] ?? 0)));

        return $this->json([
            'ok'          => true,
            'messages'    => $messages,
            'has_earlier' => count($messages) >= Messages::PAGE,
        ]);
    }

    /**
     * What changed since the last poll: in the open conversation (if any),
     * `messages` newer than after_id and `changed` ones the page already
     * holds; `more` when too much changed and the page should reopen the
     * conversation instead; and the side list every time, with `online`
     * (Online::people(): the people I could message who are online now, by
     * name, [] while presence is off — Chat stamps nobody here, the bell
     * does).
     *
     * When thread_id names an open thread, two more queries answer `thread`
     * the same shape (`messages` / `changed` / `more`) for that thread's own
     * replies only (Messages::changes()'s $parent_id filter), from its own
     * thread_since (validated the same way `since` is — Messages::changes()
     * applies the same date-format check to either), answered back as
     * thread_server_time, the value the next poll's thread_since should
     * send — the thread keeps its own clock, not the main portion's, since
     * a reply can change independently of the rest of the conversation.
     * This does make a second access check, not none: each call to
     * Messages::changes() re-verifies the conversation is readable on its
     * own, so asking for the thread portion repeats that check rather than
     * trusting the one already made for the main portion above — cheap
     * (one row lookup), and necessary, since nothing else here confirms
     * thread_id is a thread of THIS conversation before the thread query
     * runs.
     *
     * Typing (1.2.0): `typing` is `main` or `thread` while my composer there
     * holds fresh text (Typing::mark(), nothing for someone who cannot post
     * or appears offline), `stop` once it no longer does, anything else
     * nothing. Every answer for an open conversation carries `typing`, the
     * other people typing in its main composer (Typing::who()), and an
     * asked thread its own `thread.typing`.
     */
    public function ajax_poll($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['conversation_id'] ?? 0);
        $after  = max(0, (int) ($post['after_id'] ?? 0));
        $since  = (string) ($post['since'] ?? '');
        $thread = max(0, (int) ($post['thread_id'] ?? 0));

        $out = ['ok' => true, 'messages' => [], 'changed' => [], 'more' => false, 'server_time' => self::now()];

        if ($id > 0) {
            // changes() makes the read check itself (one, not two, per poll)
            $changes = $this->messages()->changes($id, $after, $since);
            if (!$changes['readable']) {
                return $this->json_error(Access::NOT_THERE, 403);
            }

            foreach ($changes['messages'] as $message) {
                $out[$message['id'] > $after ? 'messages' : 'changed'][] = $message;
            }
            $out['more']        = (bool) $changes['more'];
            $out['server_time'] = $changes['server_time'];

            $typing = (string) ($post['typing'] ?? '');
            if ($typing === 'main' || ($typing === 'thread' && $thread > 0)) {
                $conv = $this->access()->conversation($id);
                if ($conv !== null) {
                    $this->typing()->mark($conv, $typing === 'thread' ? $thread : 0);
                }
            } elseif ($typing === 'stop') {
                $this->typing()->stop($id);
            }
            $out['typing'] = $this->typing()->who($id);

            if ($thread > 0) {
                $thread_after   = max(0, (int) ($post['thread_after_id'] ?? 0));
                $thread_since   = (string) ($post['thread_since'] ?? '');
                $thread_changes = $this->messages()->changes($id, $thread_after, $thread_since, $thread);

                $thread_out = ['messages' => [], 'changed' => [], 'more' => (bool) $thread_changes['more']];
                foreach ($thread_changes['messages'] as $message) {
                    $thread_out[$message['id'] > $thread_after ? 'messages' : 'changed'][] = $message;
                }
                $thread_out['typing']       = $this->typing()->who($id, $thread);
                $out['thread']              = $thread_out;
                $out['thread_server_time']  = $thread_changes['server_time'];
            }
        }

        $out['list'] = $this->side_list();
        // reads only: the bell already stamps every page (Online)
        $out['online'] = $this->online()->people();

        return $this->json($out);
    }

    /**
     * A message's thread: the parent (presented like any message, even a
     * deleted one — only its existence and readability are gated, the same
     * as any other message), then up to a page of its replies, oldest
     * first (before_id pages backward exactly like ajax_history). Refused
     * with NOT_THERE — the same words and status as a conversation that
     * cannot be read — for a parent that is missing, in a conversation I
     * cannot read, or itself a reply: readability (and "is this even a
     * thread parent") decides first, before anything about the message is
     * revealed (Task 11's rule).
     */
    public function ajax_thread($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id  = (int) ($post['conversation_id'] ?? 0);
        $mid = (int) ($post['message_id'] ?? 0);
        if ($this->readable($id) === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $parent = $this->messages()->message($mid);
        if ($parent === null || $parent['conversation_id'] !== $id || $parent['parent_id'] !== 0) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $before  = max(0, (int) ($post['before_id'] ?? 0));
        $replies = $this->messages()->history($id, $before, $mid);

        return $this->json([
            'ok'          => true,
            'parent'      => $parent,
            'replies'     => $replies,
            'has_earlier' => count($replies) >= Messages::PAGE,
            'server_time' => self::now(),
        ]);
    }

    /** Up to PEOPLE_LIMIT people matching q whom I may message (the DM rule, blocks either way). */
    public function ajax_people($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $q = trim((string) ($post['q'] ?? ''));
        if (!Search::has_terms($q)) {
            return $this->json(['ok' => true, 'people' => []]);
        }

        // names live in `users`; whether the account is open, in user_registry
        [$clause, $params] = Search::where($q, ['u.user_first', 'u.user_last']);
        if ($clause === '') {
            return $this->json(['ok' => true, 'people' => []]);
        }

        $rows = $this->core->db->select(
            'SELECT u.user_id, u.user_first, u.user_last
             FROM users u
             JOIN user_registry r ON r.user_id = u.user_id
             WHERE r.active = 1 AND r.deleted = 0 AND u.user_id != :me AND ' . $clause . '
             ORDER BY u.user_first, u.user_last, u.user_id
             LIMIT ' . self::PEOPLE_SCAN,
            $params + ['me' => $a->me()]
        ) ?: [];

        $people = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            if (!$a->may_dm($uid)) {
                continue;
            }
            $name     = trim($row['user_first'] . ' ' . $row['user_last']);
            $people[] = ['id' => $uid, 'name' => $name !== '' ? $name : Presenter::NOBODY];
            if (count($people) >= self::PEOPLE_LIMIT) {
                break;
            }
        }

        return $this->json(['ok' => true, 'people' => $people]);
    }

    /**
     * Whole-word search over messages I can read (ChatSearch, over the
     * chat_tokens hash index — never the plaintext). q narrows to one
     * conversation if given and I can read it, otherwise every conversation
     * I can read; before_id pages backward.
     */
    public function ajax_search($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $q = (string) ($post['q'] ?? '');
        $results = $this->search()->search(
            $q,
            max(0, (int) ($post['conversation_id'] ?? 0)),
            max(0, (int) ($post['before_id'] ?? 0))
        );

        return $this->json(['ok' => true, 'results' => $results]);
    }

    /**
     * Up to MENTION_LIMIT readers of this conversation matching q, for the
     * composer's @-completion — never someone who blocked me or whom I
     * blocked, the same pair check as ajax_people.
     */
    public function ajax_members($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id   = (int) ($post['conversation_id'] ?? 0);
        $conv = $this->readable($id);
        if ($conv === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $q = trim((string) ($post['q'] ?? ''));
        if (!Search::has_terms($q)) {
            return $this->json(['ok' => true, 'people' => []]);
        }

        // names live in `users`; whether the account is open, in user_registry
        [$clause, $params] = Search::where($q, ['u.user_first', 'u.user_last']);
        if ($clause === '') {
            return $this->json(['ok' => true, 'people' => []]);
        }

        $rows = $this->core->db->select(
            'SELECT u.user_id, u.user_first, u.user_last
             FROM users u
             JOIN user_registry r ON r.user_id = u.user_id
             WHERE r.active = 1 AND r.deleted = 0 AND u.user_id != :me AND ' . $clause . '
             ORDER BY u.user_first, u.user_last, u.user_id
             LIMIT ' . self::MENTION_SCAN,
            $params + ['me' => $a->me()]
        ) ?: [];

        $people = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            if (!$a->user_can_read($conv, $uid) || $a->is_blocked_between($a->me(), $uid)) {
                continue;
            }
            $name     = trim($row['user_first'] . ' ' . $row['user_last']);
            $people[] = ['id' => $uid, 'name' => $name !== '' ? $name : Presenter::NOBODY];
            if (count($people) >= self::MENTION_LIMIT) {
                break;
            }
        }

        return $this->json(['ok' => true, 'people' => $people]);
    }

    /** Rooms I left and can still read ("More rooms"). */
    public function ajax_browse_rooms($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        return $this->json([
            'ok'    => true,
            'rooms' => $this->presenter()->conversations($this->conversations()->browse_rooms()),
        ]);
    }

    /* ------------------------------------------------------------ writes */

    public function ajax_send($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['conversation_id'] ?? 0);
        $result = $this->messages()->send(
            $id,
            (string) ($post['body'] ?? ''),
            max(0, (int) ($post['parent_id'] ?? 0)),
            array_map('intval', (array) ($post['attachment_ids'] ?? []))
        );

        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        // the message is here: nobody should still see me typing it
        $this->typing()->stop($id);

        return $this->json(['ok' => true, 'message' => $this->messages()->message((int) $result['id'])]);
    }

    /**
     * One file for the composer, posted as multipart form data (`file`,
     * `conversation_id`). It is stored sealed and unsent (message_id 0)
     * until ajax_send names it in attachment_ids.
     */
    public function ajax_upload($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id = (int) ($post['conversation_id'] ?? 0);
        if ($this->readable($id) === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            return $this->json_error(Attachments::NO_FILE);
        }

        $result = $this->attachments()->upload($id, $file);
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'attachment' => [
            'id'       => (int) $result['id'],
            'name'     => (string) $result['name'],
            'mime'     => (string) $result['mime'],
            'size'     => (int) $result['size'],
            'is_image' => in_array($result['mime'], Attachments::IMAGE_MIMES, true),
        ]]);
    }

    /**
     * GIF search (Gifs::search()): results whose previews point at
     * rout_gif_preview and whose picks are signed tokens, never a GIPHY
     * address. Refused when GIFs are off; Gifs::SEARCH_FLOOD_LIMIT a user
     * per window, since each search spends the site's GIPHY quota.
     */
    public function ajax_gif_search($get = [], $post = [])
    {
        $me = $this->access()->me();
        if ($me < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->gifs()->enabled()) {
            return $this->json_error(Gifs::OFF, 403);
        }

        $q = trim((string) ($post['q'] ?? ''));
        if ($q === '') {
            return $this->json(['ok' => true, 'results' => []]);
        }

        $flood = $this->flood();
        if (!$flood->is_allowed(Gifs::SEARCH_FLOOD_EVENT, (string) $me, Gifs::SEARCH_FLOOD_LIMIT, Gifs::SEARCH_FLOOD_WINDOW)) {
            return $this->json_error(Gifs::TOO_FAST, 429);
        }
        $flood->register(Gifs::SEARCH_FLOOD_EVENT, (string) $me, Gifs::SEARCH_FLOOD_WINDOW);

        return $this->json(['ok' => true, 'results' => $this->gifs()->search($q)]);
    }

    /**
     * A picked GIF (`conversation_id`, `token` from a search result,
     * `title`): fetched on the server and stored sealed and unsent, answered
     * with the same attachment fields as ajax_upload, for the composer to
     * send as a message with that attachment. Readability decides first,
     * then posting, then the token (Gifs::pick()).
     */
    public function ajax_gif_pick($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->gifs()->enabled()) {
            return $this->json_error(Gifs::OFF, 403);
        }

        $result = $this->gifs()->pick(
            (int) ($post['conversation_id'] ?? 0),
            (string) ($post['token'] ?? ''),
            mb_substr((string) ($post['title'] ?? ''), 0, 200)
        );
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'attachment' => [
            'id'       => (int) $result['id'],
            'name'     => (string) $result['name'],
            'mime'     => (string) $result['mime'],
            'size'     => (int) $result['size'],
            'is_image' => in_array($result['mime'], Attachments::IMAGE_MIMES, true),
        ]]);
    }

    /**
     * The Integrations screen's connection test for 'giphy' (config.php):
     * no key saved, GIPHY answered, or GIPHY refused it. The transport is
     * the test seam; Integrations::probe() calls this with two arguments.
     *
     * @return array{0:bool|null, 1:string}
     */
    public static function probe_giphy(Core $core, array $entry, ?\Closure $transport = null): array
    {
        $key = Integrations::secret($core, 'giphy', 'api_key');
        if ($key === null || trim($key) === '') {
            return [null, 'No key saved yet.'];
        }

        return (new GiphyProvider(trim($key), $transport))->probe();
    }

    /** A DM with one person, or a new group with two to eight. */
    public function ajax_start($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $result = $this->conversations()->start_direct((array) ($post['user_ids'] ?? []));
        if (!$result['ok']) {
            return $this->json_error($result['message']);
        }

        return $this->json(['ok' => true, 'conversation_id' => (int) $result['id'], 'list' => $this->side_list()]);
    }

    public function ajax_leave($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $result = $this->conversations()->leave((int) ($post['conversation_id'] ?? 0));
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'list' => $this->side_list()]);
    }

    public function ajax_rejoin($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['conversation_id'] ?? 0);
        $result = $this->conversations()->rejoin($id);
        if (!$result['ok']) {
            return $this->json_error($result['message'], 403);
        }

        return $this->json(['ok' => true, 'conversation_id' => $id, 'list' => $this->side_list()]);
    }

    /** muted=1 stops this conversation's bells for me (an @mention still rings); muted=0 starts them. */
    public function ajax_mute_conversation($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id = (int) ($post['conversation_id'] ?? 0);
        if ($this->readable($id) === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $muted = (string) ($post['muted'] ?? '1') === '1';
        $this->conversations()->set_muted($id, $muted);

        return $this->json(['ok' => true, 'muted' => $muted, 'list' => $this->side_list()]);
    }

    /** Read up to up_to_id (never backward), clearing my bells for the conversation. */
    public function ajax_mark_read($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id = (int) ($post['conversation_id'] ?? 0);
        if ($this->readable($id) === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }

        $this->conversations()->mark_read($id, max(0, (int) ($post['up_to_id'] ?? 0)));

        return $this->json(['ok' => true]);
    }

    /** The author rewrites their own message. */
    public function ajax_edit($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['message_id'] ?? 0);
        $result = $this->messages()->edit($id, (string) ($post['body'] ?? ''));
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'message' => $this->messages()->message($id)]);
    }

    /** The author, or someone who moderates the conversation, removes a message. */
    public function ajax_delete($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['message_id'] ?? 0);
        $result = $this->messages()->delete($id);
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'message' => $this->messages()->message($id)]);
    }

    /**
     * One of the eight reactions on a message, toggled: on if I had not
     * reacted with it, off if I had. Refused the same way a send would be
     * for a muted person or a non-poster, and for a deleted message.
     */
    public function ajax_react($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['message_id'] ?? 0);
        $result = $this->reactions()->toggle($id, (string) ($post['emoji'] ?? ''));
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true, 'counts' => $result['counts'], 'mine' => $result['mine']]);
    }

    /** Refuses their DMs both ways from now on, hides them from ajax_people, and stops their bells to me. */
    public function ajax_block($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $other = (int) ($post['user_id'] ?? 0);
        if ($other < 1 || $other === $a->me()) {
            return $this->json_error("That person can't be blocked", 400);
        }

        $this->moderation()->block($other);

        return $this->json(['ok' => true]);
    }

    public function ajax_unblock($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $this->moderation()->unblock((int) ($post['user_id'] ?? 0));

        return $this->json(['ok' => true]);
    }

    /**
     * "Appear offline" (hidden 1) / "Appear online" (hidden 0), for me only —
     * never anyone else, whatever else is posted. Answers what is now
     * stored, so the list's menu can say the other one; ok false with
     * PRESENCE_OFF (409) while the site has presence off.
     */
    public function ajax_presence_hidden($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        if (!Presence::enabled($this->core)) {
            return $this->json_error(self::PRESENCE_OFF, 409);
        }

        $hidden = (string) ($post['hidden'] ?? '') === '1';
        if (!Presence::set_hidden($this->core, $a->me(), $hidden)) {
            return $this->json_error("Your status couldn't be changed — try again", 503);
        }
        if ($hidden) {
            // appearing offline: no "is typing…" left behind anywhere
            $this->typing()->stop();
        }

        return $this->json(['ok' => true, 'hidden' => Presence::is_hidden($this->core, $a->me())]);
    }

    /** Who I've blocked — for me only — so the page can offer to undo it. */
    public function ajax_blocked($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $ids   = $this->moderation()->blocked_by_me();
        $names = Presenter::lookup_names($this->core, $ids);

        $blocked = [];
        foreach ($ids as $id) {
            $blocked[] = ['user_id' => $id, 'name' => $names[$id] ?? Presenter::NOBODY];
        }

        return $this->json(['ok' => true, 'blocked' => $blocked]);
    }

    /** Any reader flags a message for moderation; a reason is optional. */
    public function ajax_report($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id     = (int) ($post['message_id'] ?? 0);
        $result = $this->moderation()->report($id, (string) ($post['reason'] ?? ''));
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true]);
    }

    /** A moderator takes someone out of a room or group (never a dm — Use Block instead). */
    public function ajax_member_remove($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $result = $this->moderation()->remove_member(
            (int) ($post['conversation_id'] ?? 0),
            (int) ($post['user_id'] ?? 0)
        );
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * Live members of a room or group, named, for a moderator's Members
     * panel — each marked `removable`: false for a chat admin, an Admin or
     * a Super User, so the panel never offers Remove on someone it could
     * only pretend to remove (Moderation::protected_from_removal()).
     */
    public function ajax_members_list($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $id   = (int) ($post['conversation_id'] ?? 0);
        $conv = $this->readable($id);
        if ($conv === null) {
            return $this->json_error(Access::NOT_THERE, 403);
        }
        if (!$a->can_moderate($conv)) {
            return $this->json_error("You can't manage this conversation's members", 403);
        }

        $ids   = $this->conversations()->members($id);
        $names = Presenter::lookup_names($this->core, $ids);

        $members = [];
        foreach ($ids as $uid) {
            $members[] = [
                'user_id'   => $uid,
                'name'      => $names[$uid] ?? Presenter::NOBODY,
                'removable' => !$this->moderation()->protected_from_removal($uid),
            ];
        }

        return $this->json(['ok' => true, 'members' => $members]);
    }

    /** A chat admin mutes someone site-wide; null minutes means until lifted. */
    public function ajax_mute($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $minutes_raw = $post['minutes'] ?? null;
        $minutes     = ($minutes_raw === null || $minutes_raw === '') ? null : (int) $minutes_raw;

        $result = $this->moderation()->mute(
            (int) ($post['user_id'] ?? 0),
            $minutes,
            (string) ($post['reason'] ?? '')
        );
        if (!$result['ok']) {
            return $this->json_error($result['message'], 400);
        }

        return $this->json(['ok' => true]);
    }

    public function ajax_unmute($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $result = $this->moderation()->unmute((int) ($post['user_id'] ?? 0));
        if (!$result['ok']) {
            return $this->json_error($result['message'], 400);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * A moderator of the message's conversation removes it or dismisses the
     * report: `decision` is 'remove' or 'dismiss'. Never a field named
     * `action` — PostRouter dispatches on action=ajax, the same post.
     */
    public function ajax_report_handle($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        $result = $this->moderation()->handle_report(
            (int) ($post['report_id'] ?? 0),
            (string) ($post['decision'] ?? '')
        );
        if (!$result['ok']) {
            return $this->json_error($result['message'], $result['message'] === Access::NOT_THERE ? 403 : 400);
        }

        return $this->json(['ok' => true]);
    }

    /* ---------------------------------------------------- manage screens */

    /*
     * The manage screens' request surface. Each is a thin wrapper over
     * Concerns/ManageScreens, which draws the screens and makes every gate
     * (Chat::may_manage()).
     */

    /** /chat/m~/manage/rooms (…/new opens the room form blank, …/{id} filled). */
    public function rout_manage_rooms($get = [], $post = [])
    {
        return $this->manage_rooms_screen((array) $get);
    }

    /** /chat/m~/manage/settings. */
    public function rout_manage_settings($get = [], $post = [])
    {
        return $this->manage_settings_screen((array) $get);
    }

    /** /chat/m~/manage/reports. */
    public function rout_manage_reports($get = [], $post = [])
    {
        return $this->manage_reports_screen((array) $get);
    }

    /** /chat/m~/manage/mutes. */
    public function rout_manage_mutes($get = [], $post = [])
    {
        return $this->manage_mutes_screen((array) $get);
    }

    /** /chat/m~/manage/records: the Records export form, for a Records Officer. */
    public function rout_manage_records($get = [], $post = [])
    {
        return $this->manage_records_screen((array) $get);
    }

    /** /chat/m~/manage/log: every export, for a Super User. */
    public function rout_manage_log($get = [], $post = [])
    {
        return $this->manage_log_screen((array) $get);
    }

    /** /chat/m~/manage/officers: who is a Records Officer, granted and revoked by a Super User. */
    public function rout_manage_officers($get = [], $post = [])
    {
        return $this->manage_officers_screen((array) $get);
    }

    public function ajax_log_table($get = [], $post = [])
    {
        return $this->manage_fragment('log', (array) $post);
    }

    public function ajax_officers_table($get = [], $post = [])
    {
        return $this->manage_fragment('officers', (array) $post);
    }

    public function ajax_past_officers_table($get = [], $post = [])
    {
        return $this->manage_fragment('past_officers', (array) $post);
    }

    public function ajax_records_conversations($get = [], $post = [])
    {
        return $this->manage_records_conversations((array) $post);
    }

    public function ajax_records_officer($get = [], $post = [])
    {
        return $this->manage_records_officer((array) $post);
    }

    public function ajax_rooms_table($get = [], $post = [])
    {
        return $this->manage_fragment('rooms', (array) $post);
    }

    public function ajax_reports_table($get = [], $post = [])
    {
        return $this->manage_fragment('reports', (array) $post);
    }

    public function ajax_mutes_table($get = [], $post = [])
    {
        return $this->manage_fragment('mutes', (array) $post);
    }

    public function ajax_room_save($get = [], $post = [])
    {
        return $this->manage_room_save((array) $post);
    }

    public function ajax_settings_save($get = [], $post = [])
    {
        return $this->manage_settings_save((array) $post);
    }

    /* ------------------------------------------------------------- cron */

    /**
     * config.php's declared daily cron job (Cron::declared() resolves the
     * class and method named there against the real tree — CronRegistryTest
     * asserts no declared job is broken). Cron::invoke() builds this
     * instance the same way Core::run_module_class_process() does and
     * clears the session first (Cron::dispatch()), so Retention runs as
     * nobody and asks no Access question.
     */
    public function cron_retention(): string
    {
        return $this->retention()->run();
    }

    /* ----------------------------------------------------------- widget */

    /**
     * The Dashboard tile (`config.php`'s `widget`): up to WIDGET_ROWS
     * conversations with unread messages, newest first, each with its
     * latest message opened and previewed, a DM/mention marker, and a link
     * into the conversation. Nothing unread shows the empty state plus the
     * WIDGET_RECENT most recently active conversations, linked. '' for
     * anyone signed out or a Guest (Access::me() answers 0 for both).
     */
    public function widget($get = [], $post = [])
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return '';
        }

        $rows = $this->conversations()->list_for_me();
        usort($rows, static fn(array $x, array $y): int => (int) $y['last_message_id'] <=> (int) $x['last_message_id']);

        $unread = array_values(array_filter($rows, static fn(array $r): bool => (int) $r['unread'] > 0));
        $top    = array_slice($unread, 0, self::WIDGET_ROWS);

        $zone      = $this->site_zone();
        $presented = $top !== [] ? $this->presenter()->conversations($top) : [];
        $previews  = $top !== [] ? $this->last_message_previews($top) : [];
        $marked    = $top !== [] ? $this->mentioned_conversation_ids($top, $a->me()) : [];

        $rows_view = [];
        foreach ($top as $i => $r) {
            $id      = (int) $r['chat_conversations_id'];
            $p       = $presented[$i];
            $message = $previews[$id] ?? null;

            $rows_view[] = [
                'id'      => $id,
                'name'    => $p['name'],
                'unread'  => $p['unread'],
                'preview' => $message !== null ? self::preview_text($message['name'], $message['body'], (bool) $message['deleted']) : '',
                'time'    => $message !== null ? $this->relative_time($message['created'], $zone) : '',
                'marked'  => $p['kind'] === 'dm' || isset($marked[$id]),
                'link'    => $this->conversation_link($id),
            ];
        }

        $recent = [];
        if ($rows_view === []) {
            $recent_rows = array_slice(
                array_values(array_filter($rows, static fn(array $r): bool => (int) $r['last_message_id'] > 0)),
                0,
                self::WIDGET_RECENT
            );
            $recent_presented = $recent_rows !== [] ? $this->presenter()->conversations($recent_rows) : [];
            foreach ($recent_rows as $i => $r) {
                $recent[] = [
                    'id'   => (int) $r['chat_conversations_id'],
                    'name' => $recent_presented[$i]['name'],
                    'link' => $this->conversation_link((int) $r['chat_conversations_id']),
                ];
            }
        }

        $css = $this->module_path . '/assets/css/widget.css';

        return Templater::fill_template($this->module_path . '/assets/templates/widget.twig', null, [
            'css'        => $this->modules_folder . '/' . $this->module_name . '/assets/css/widget.css' . (is_file($css) ? '?v=' . filemtime($css) : ''),
            'index_link' => (string) ($this->links['index'] ?? '/chat'),
            'count'      => count($unread),
            'rows'       => $rows_view,
            'recent'     => $recent,
        ]);
    }

    /* ---------------------------------------------------------- helpers */

    private function page(int $open_id, int $open_message_id = 0): string
    {
        $a = $this->access();
        if ($a->me() < 1) {
            return $this->login_prompt('Sign in to use chat.');
        }

        // the open conversation's name is drawn at once; chat.js fills in the rest
        $open = $open_id > 0 ? $this->readable($open_id) : null;

        $index  = (string) ($this->links['index'] ?? '/chat');
        $online = $this->online();
        $boot   = [
            'me'               => $a->me(),
            'poll_ms'          => $this->poll_seconds() * 1000,
            'open_id'          => $open_id,
            'open_message_id'  => $open_id > 0 ? $open_message_id : 0,
            'can_create_rooms' => $a->may_create_rooms(),
            'is_admin'         => $a->is_chat_admin(),
            'gifs_on'          => $this->gifs()->enabled(),
            // Who's online: nothing of it shows while the site has it off
            'presence_on'      => $online->enabled(),
            'me_hidden'        => $online->me_hidden(),
            'max_upload_mb'    => $this->max_upload_mb(),
            // a refused Export… post, so the dialog opens again filled in
            'export_retry'     => $this->export_retry($open_id),
            'links'            => [
                'index'        => $index,
                'conversation' => (string) ($this->links['c'] ?? rtrim($index, '/') . '/m~/c'),
                'file'         => (string) ($this->links['file'] ?? rtrim($index, '/') . '/m~/file'),
                'post'         => '/',
            ],
        ];

        return Templater::fill_template($this->module_path . '/assets/templates/page.twig', null, [
            'boot'             => json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'open_name'        => $open !== null ? $this->presenter()->conversation($open)['name'] : '',
            'can_create_rooms' => $boot['can_create_rooms'],
            'presence_on'      => $boot['presence_on'],
            'me_hidden'        => $boot['me_hidden'],
            // the Rooms screen with the room form open (rout_manage_rooms)
            'new_room_link'    => $this->manage_link('rooms') . '/new',
            'export_action'    => $open_id > 0 ? $this->conversation_link($open_id) : $index,
            'guide_link'       => (string) ($this->links['guide'] ?? rtrim($index, '/') . '/m~/guide'),
        ]);
    }

    /**
     * A refused Export… post's values for the conversation now drawn, with
     * why, or null; spent once read. Any other conversation's are dropped.
     */
    private function export_retry(int $open_id): ?array
    {
        $retry = $this->retry('export');
        if ($retry === null || $open_id < 1 || (int) ($retry['values']['conversation_id'] ?? 0) !== $open_id) {
            return null;
        }

        return $retry['values'] + ['message' => $retry['message']];
    }

    /** The side list as the page shows it. */
    private function side_list(): array
    {
        return $this->presenter()->conversations($this->conversations()->list_for_me());
    }

    /** The open conversation's header: the side-list fields plus what I may do in it. */
    private function header(array $conv): array
    {
        $a    = $this->access();
        $id   = (int) $conv['chat_conversations_id'];
        $mine = $a->member($id, $a->me());

        $conv['muted'] = (int) ($mine['muted'] ?? 0);
        $can_post      = $a->can_post($conv);

        return $this->presenter()->conversation($conv) + [
            'can_post'     => $can_post,
            'post_note'    => $can_post ? '' : $this->messages()->why_not($conv),
            'can_moderate' => $a->can_moderate($conv),
            'link'         => $this->conversation_link($id),
        ];
    }

    /** `/chat/m~/c/{id}`, built from the links the page was handed (links.c, else links.index + /m~/c). */
    private function conversation_link(int $id): string
    {
        $base = (string) ($this->links['c'] ?? rtrim((string) ($this->links['index'] ?? '/chat'), '/') . '/m~/c');

        return rtrim($base, '/') . '/' . $id;
    }

    /** The conversation when I can read it; null when I cannot or it is not there (the same answer). */
    private function readable(int $id): ?array
    {
        $a = $this->access();
        if ($id < 1 || $a->me() < 1) {
            return null;
        }
        $conv = $a->conversation($id);

        return ($conv !== null && $a->can_read($conv)) ? $conv : null;
    }

    private function poll_seconds(): int
    {
        $set = Settings::get($this->core, 'chat_poll_seconds');
        $s   = ($set === null || trim($set) === '') ? self::POLL_DEFAULT : (int) $set;

        return max(self::POLL_MIN, min(self::POLL_MAX, $s));
    }

    private function max_upload_mb(): int
    {
        return $this->attachments()->max_mb();
    }

    /**
     * The widget's rows' own latest messages, opened and named, one query
     * for however many rows there are.
     *
     * @return array<int,array> conversation_id => presented message
     */
    private function last_message_previews(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $id = (int) ($r['last_message_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $params = [];
        $in     = [];
        foreach (array_values($ids) as $i => $id) {
            $in[] = ':m' . $i;
            $params['m' . $i] = $id;
        }

        $msgs = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id IN (' . implode(', ', $in) . ')',
            $params
        ) ?: [];

        $by_conversation = [];
        foreach ($this->presenter()->messages($msgs) as $message) {
            $by_conversation[(int) $message['conversation_id']] = $message;
        }

        return $by_conversation;
    }

    /**
     * Which of $rows carry an unread @mention for me: one query, a CASE
     * naming each conversation's own last_read_id, never one query per row.
     *
     * @return array<int,true> conversation_id => true
     */
    private function mentioned_conversation_ids(array $rows, int $me): array
    {
        $thresholds = [];
        foreach ($rows as $r) {
            $id = (int) ($r['chat_conversations_id'] ?? 0);
            if ($id > 0) {
                $thresholds[$id] = (int) ($r['last_read_id'] ?? 0);
            }
        }
        if ($thresholds === []) {
            return [];
        }

        $params = ['me' => $me];
        $in     = [];
        $cases  = [];
        $i      = 0;
        foreach ($thresholds as $id => $read) {
            $key     = 'c' . $i;
            $in[]    = ':' . $key;
            $cases[] = 'WHEN :' . $key . ' THEN :r' . $i;
            $params[$key]     = $id;
            $params['r' . $i] = $read;
            $i++;
        }

        $mentioned = $this->core->db->select(
            'SELECT DISTINCT msg.conversation_id
             FROM chat_mentions men
             JOIN chat_messages msg ON msg.chat_messages_id = men.message_id
             WHERE men.user_id = :me
               AND msg.conversation_id IN (' . implode(', ', $in) . ')
               AND msg.chat_messages_id > (CASE msg.conversation_id ' . implode(' ', $cases) . ' ELSE 0 END)',
            $params
        ) ?: [];

        $marked = [];
        foreach ($mentioned as $row) {
            $marked[(int) $row['conversation_id']] = true;
        }

        return $marked;
    }

    /**
     * "Dana: are we still on for the buoy run tomorrow afternoon…", or, for
     * the latest message having been deleted, the same words chat.js shows
     * in the conversation itself (assets/js/chat.js, "This message was
     * deleted.") — never an empty, bare "Name: ".
     */
    private static function preview_text(string $name, string $body, bool $deleted): string
    {
        if ($deleted) {
            return $name . ': This message was deleted.';
        }

        $truncated = mb_substr($body, 0, self::PREVIEW_CHARS);
        if (mb_strlen($body) > self::PREVIEW_CHARS) {
            $truncated .= '…';
        }

        return $name . ': ' . $truncated;
    }

    /**
     * The widget's clock: null is the real time. A test sets it (by
     * reflection — it is no part of the request surface) so "same day or
     * not" never depends on when the suite runs.
     *
     * @var null|\Closure(): DateTimeImmutable
     */
    private ?\Closure $clock = null;

    private function widget_now(): DateTimeImmutable
    {
        return $this->clock !== null
            ? ($this->clock)()
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Same day as now, in the site's timezone -> "3:45 pm"; otherwise "Nov 12". */
    private function relative_time(string $iso_created, DateTimeZone $zone): string
    {
        $ts = strtotime($iso_created);
        if ($ts === false) {
            return '';
        }

        $dt  = (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
        $now = $this->widget_now()->setTimezone($zone);

        return $dt->format('Ymd') === $now->format('Ymd') ? $dt->format('g:i a') : $dt->format('M j');
    }

    private function site_zone(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) ($this->core->config['timezone'] ?? 'America/New_York'));
        } catch (\Throwable) {
            return new DateTimeZone('America/New_York');
        }
    }

    /** The newest top-level id in a page of presented messages, 0 for none. */
    private static function newest_id(array $messages): int
    {
        $newest = 0;
        foreach ($messages as $m) {
            if ((int) $m['parent_id'] === 0) {
                $newest = max($newest, (int) $m['id']);
            }
        }

        return $newest;
    }

    private function json(array $data): string
    {
        $this->response_status = 200;
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function json_error(string $msg, int $status = 400): string
    {
        $this->response_status = $status;
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }

        return (string) json_encode(['ok' => false, 'message' => $msg], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /* ---------------------------------------------------- collaborators */

    private function part(string $name, callable $make): object
    {
        return $this->parts[$name] ??= $make();
    }

    private function access(): Access
    {
        return $this->part('access', fn() => new Access($this->core, (array) ($this->module_config['roles'] ?? [])));
    }

    /**
     * A new Online for each handler call — one request in production — so
     * its own memo (the candidates, who is online) lasts exactly one
     * request and never outlives it, even on an instance a test reuses.
     */
    private function online(): Online
    {
        return new Online($this->core, $this->access());
    }

    private function sealer(): Sealer
    {
        return $this->part('sealer', fn() => new Sealer($this->core->config_root));
    }

    private function conversations(): Conversations
    {
        return $this->part('conversations', fn() => new Conversations($this->core, $this->access(), $this->bells()));
    }

    private function messages(): Messages
    {
        return $this->part('messages', fn() => new Messages($this->core, $this->access(), $this->sealer(), $this->flood(), $this->notifier(), $this->attachments()));
    }

    private function presenter(): Presenter
    {
        return $this->part('presenter', fn() => new Presenter($this->core, $this->sealer(), $this->access(), $this->attachments(), $this->reactions()));
    }

    private function attachments(): Attachments
    {
        return $this->part('attachments', fn() => new Attachments($this->core, $this->access(), $this->sealer(), null, $this->flood(), $this->ini()));
    }

    private function reactions(): Reactions
    {
        return $this->part('reactions', fn() => new Reactions($this->core, $this->access()));
    }

    /** null: Attachments reads PHP's upload limits with ini_get(); a test hands in a fixed reader. */
    private function ini(): ?callable
    {
        return $this->parts['ini'] ?? null;
    }

    /** GIF search; a test hands in a fake provider ('gif_provider') and clock ('gif_clock'). */
    private function gifs(): Gifs
    {
        return $this->part('gifs', fn() => new Gifs(
            $this->core,
            $this->access(),
            $this->attachments(),
            $this->parts['gif_provider'] ?? null,
            (string) ($this->links['gif_preview'] ?? rtrim((string) ($this->links['index'] ?? '/chat'), '/') . '/m~/gif/preview'),
            $this->parts['gif_clock'] ?? null,
            $this->flood()
        ));
    }

    /** Who is typing, fresh for two polls and a little more (Typing). */
    private function typing(): Typing
    {
        return $this->part('typing', fn() => new Typing($this->core, $this->access(), $this->poll_seconds() * 2 + 2));
    }

    private function notifier(): Notifier
    {
        return $this->part('notifier', fn() => new Notifier($this->core, $this->access(), (string) ($this->links['index'] ?? '/chat'), $this->bells()));
    }

    private function moderation(): Moderation
    {
        return $this->part('moderation', fn() => new Moderation(
            $this->core,
            $this->access(),
            (string) ($this->links['index'] ?? '/chat'),
            $this->bells(),
            $this->messages(),
            $this->flood(),
            $this->sealer()
        ));
    }

    private function exports(): Exports
    {
        return $this->part('exports', fn() => new Exports(
            $this->core,
            $this->access(),
            $this->sealer(),
            $this->bells(),
            (string) ($this->links['index'] ?? '/chat')
        ));
    }

    private function retention(): Retention
    {
        return $this->part('retention', fn() => new Retention($this->core, $this->attachments(), $this->messages(), $this->bells()));
    }

    private function manage(): Manage
    {
        return $this->part('manage', fn() => new Manage($this->core, $this->access(), $this->parts['settings_set'] ?? null));
    }

    /** core's form builders (the role and person pickers): Modules does not use the Forms trait. */
    private function forms(): FormBuilder
    {
        return $this->part('forms', fn() => new FormBuilder($this->core));
    }

    private function search(): ChatSearch
    {
        return $this->part('search', fn() => new ChatSearch($this->core, $this->access(), $this->sealer()));
    }

    private function flood(): Flood
    {
        return $this->part('flood', fn() => new Flood($this->core->db));
    }

    /** null: Conversations and Notifier build a real CoreNotifications when they first need one. */
    private function bells(): ?CoreNotifications
    {
        return $this->parts['bells'] ?? null;
    }
}
