<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use DateTimeImmutable;
use DateTimeZone;
use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\Flood;
use estuaries\Integrations;
use estuaries\Modules;
use estuaries\ModulesInterface;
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

    public function process($get = [], $post = [])
    {
        return '';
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

    /* ------------------------------------------------------------- reads */

    /** The side list. */
    public function ajax_bootstrap($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }

        return $this->json(['ok' => true, 'list' => $this->side_list(), 'server_time' => self::now()]);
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
     * conversation instead; and the side list every time.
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

            if ($thread > 0) {
                $thread_after   = max(0, (int) ($post['thread_after_id'] ?? 0));
                $thread_since   = (string) ($post['thread_since'] ?? '');
                $thread_changes = $this->messages()->changes($id, $thread_after, $thread_since, $thread);

                $thread_out = ['messages' => [], 'changed' => [], 'more' => (bool) $thread_changes['more']];
                foreach ($thread_changes['messages'] as $message) {
                    $thread_out[$message['id'] > $thread_after ? 'messages' : 'changed'][] = $message;
                }
                $out['thread']              = $thread_out;
                $out['thread_server_time']  = $thread_changes['server_time'];
            }
        }

        $out['list'] = $this->side_list();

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

    /**
     * /chat/m~/manage/rooms: the rooms I may manage (every room for a chat
     * admin, the ones I run for a Room Creator), and the room form —
     * m~/manage/rooms/new opens it blank (the chat page's New room link),
     * m~/manage/rooms/{id} filled with that room. Saved by ajax_room_save.
     */
    public function rout_manage_rooms($get = [], $post = [])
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
            'new_link'    => $this->manage_link('rooms') . '/new',
            'rooms_link'  => $this->manage_link('rooms'),
            'search_box'  => $list->search_box(\estuaries\ListView::query($get), 'Search rooms'),
            'list_target' => $list->target(),
            'list_html'   => $this->rooms_table($get),
        ]);
    }

    /** The rooms list alone, for search, sort and paging. Gates itself: PostRouter reaches it by name. */
    public function ajax_rooms_table($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('rooms')) {
            return $this->fragment_denied();
        }

        return $this->rooms_table((array) $post);
    }

    /**
     * Creates a room (conversation_id 0) or saves one I run: name, topic,
     * who can read (read_roles[], none = everyone signed in), who can post
     * (post_roles[], none = everyone who can read), archived. Conversations
     * makes the real checks (may_create_rooms() to create, can_moderate()
     * to change); answered with where the screen goes next.
     */
    public function ajax_room_save($get = [], $post = [])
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

        return $this->json([
            'ok'              => true,
            'conversation_id' => (int) $result['id'],
            'redirect'        => $this->manage_link('rooms') . '?saved=1',
        ]);
    }

    /**
     * /chat/m~/manage/settings: the six chat_ settings (Manage::SETTING_DEFAULTS),
     * for a chat admin. Saved by ajax_settings_save.
     */
    public function rout_manage_settings($get = [], $post = [])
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
    public function ajax_settings_save($get = [], $post = [])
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
    public function rout_manage_reports($get = [], $post = [])
    {
        if (!$this->may_manage('reports')) {
            return $this->manage_denied();
        }

        $list = $this->reports_list();

        return $this->manage_render('manage-reports', 'reports', [
            'search_box'  => $list->search_box(\estuaries\ListView::query($get), 'Search reports'),
            'list_target' => $list->target(),
            'list_html'   => $this->reports_table($get),
        ]);
    }

    /** The reports list alone. Gates itself. */
    public function ajax_reports_table($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('reports')) {
            return $this->fragment_denied();
        }

        return $this->reports_table((array) $post);
    }

    /**
     * /chat/m~/manage/mutes: who is muted now (lifted with ajax_unmute), and
     * a form to mute someone (ajax_mute) for a while or until lifted.
     */
    public function rout_manage_mutes($get = [], $post = [])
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
            'search_box'  => $list->search_box(\estuaries\ListView::query($get), 'Search mutes'),
            'list_target' => $list->target(),
            'list_html'   => $this->mutes_table($get),
        ]);
    }

    /** The mutes list alone. Gates itself. */
    public function ajax_mutes_table($get = [], $post = [])
    {
        if ($this->access()->me() < 1) {
            return $this->json_error(self::SIGNED_OUT, 401);
        }
        if (!$this->may_manage('mutes')) {
            return $this->fragment_denied();
        }

        return $this->mutes_table((array) $post);
    }

    /* ------------------------------------------------------------- cron */

    /**
     * config.php's declared daily cron job (Cron::declared() resolves the
     * class and method named there against the real tree — CronRegistryTest
     * asserts no declared job is broken). Retention lands in a later task.
     */
    public function cron_retention(): string
    {
        return '';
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

        $index = (string) ($this->links['index'] ?? '/chat');
        $boot  = [
            'me'               => $a->me(),
            'poll_ms'          => $this->poll_seconds() * 1000,
            'open_id'          => $open_id,
            'open_message_id'  => $open_id > 0 ? $open_message_id : 0,
            'can_create_rooms' => $a->may_create_rooms(),
            'is_admin'         => $a->is_chat_admin(),
            'gifs_on'          => $this->gifs()->enabled(),
            'max_upload_mb'    => $this->max_upload_mb(),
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
            // the Rooms screen with the room form open (rout_manage_rooms)
            'new_room_link'    => $this->manage_link('rooms') . '/new',
        ]);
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

    /** Same day as now, in the site's timezone -> "3:45 pm"; otherwise "Nov 12". */
    private function relative_time(string $iso_created, DateTimeZone $zone): string
    {
        $ts = strtotime($iso_created);
        if ($ts === false) {
            return '';
        }

        $dt  = (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($zone);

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

    /* --------------------------------------------------- manage helpers */

    /**
     * Who may open each manage screen (and post its list and save):
     * rooms → anyone who may create rooms (a Room Creator then sees only
     * the rooms they run); settings, mutes → a chat admin; reports → a chat
     * admin, or someone who runs a room or group (who then sees only those
     * conversations' reports, never the site's).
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

    /** The tab row, built here once for all four templates ({% include %} does not work). */
    private function manage_tabs(string $current): \Twig\Markup
    {
        $tabs = [
            'rooms'    => ['Rooms', 'fa-comments'],
            'settings' => ['Settings', 'fa-gear'],
            'reports'  => ['Reports', 'fa-flag'],
            'mutes'    => ['Mutes', 'fa-bell-slash'],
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

    private function rooms_list(): \estuaries\ListView
    {
        return new \estuaries\ListView(
            __CLASS__, 'ajax_rooms_table', 'chat-manage-rooms-list',
            ['name' => 'Room', 'status' => 'Status', 'created' => 'Created'],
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
            'filtered' => Search::has_terms($result['state']['q']),
        ]);
    }

    private function reports_list(): \estuaries\ListView
    {
        return new \estuaries\ListView(
            __CLASS__, 'ajax_reports_table', 'chat-manage-reports-list',
            ['when' => 'When', 'conversation' => 'Conversation', 'from' => 'From', 'reporter' => 'Reported by'],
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
            'filtered' => Search::has_terms($window['state']['q']),
        ]);
    }

    private function mutes_list(): \estuaries\ListView
    {
        return new \estuaries\ListView(
            __CLASS__, 'ajax_mutes_table', 'chat-manage-mutes-list',
            ['name' => 'Person', 'until' => 'Until', 'created' => 'Muted on'],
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
            'filtered' => Search::has_terms($result['state']['q']),
        ]);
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

    /* ---------------------------------------------------- collaborators */

    private function part(string $name, callable $make): object
    {
        return $this->parts[$name] ??= $make();
    }

    private function access(): Access
    {
        return $this->part('access', fn() => new Access($this->core, (array) ($this->module_config['roles'] ?? [])));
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

    private function manage(): Manage
    {
        return $this->part('manage', fn() => new Manage($this->core, $this->access(), $this->parts['settings_set'] ?? null));
    }

    /**
     * core's form builders (estuaries\Forms) for the role pickers and the
     * person picker — Modules does not use the trait, so a small holder
     * does, with the Core it reads.
     */
    private function forms(): object
    {
        return $this->part('forms', fn() => new class ($this->core) {
            use \estuaries\Forms;

            public $core;
            public $db;
            public $get = [];
            public $post = [];
            public $session = [];

            public function __construct($core)
            {
                $this->core    = $core;
                $this->db      = $core->db;
                $this->session = (array) ($core->session ?? []);
            }
        });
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
