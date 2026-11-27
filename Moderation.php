<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\Flood;

/**
 * Blocking (Task 8), reports, removal from a room or group, and site-wide
 * mutes (Task 14).
 *
 * A block is one row in chat_blocks, read everywhere through Access:
 * is_blocked_between() refuses a DM send both ways (Access::can_post()),
 * may_dm() refuses starting a new one, and Notifier::blocker_ids() stops the
 * blocked person's messages ringing the blocker — nothing here duplicates
 * that; this class only writes and lists the rows.
 *
 * A report is one row in chat_reports per (message, reporter), open until a
 * moderator of the message's conversation — or any chat admin, in any
 * conversation, even one they cannot otherwise read — handles it. Handling
 * it closes every other open report on the same message too, and clears
 * every closed report's own bells. Reporting is a disclosure the reporter
 * consents to: the reported message's body at report time is sealed into
 * the report's own `snapshot` column, and a chat admin hears about every
 * report regardless of whether they can read the conversation it is in —
 * a dm and a group whose only admin wrote the reported message would
 * otherwise reach nobody who could act on it.
 *
 * A mute is one row in chat_mutes, read by Access::is_muted() (and so
 * Access::can_post()/why_not_post()) everywhere a send, edit or react would
 * otherwise go through. A new mute replaces whatever was active (the old
 * row is lifted, never deleted); unmuting just lifts it.
 */
final class Moderation
{
    public const REASON_MAX      = 500;
    public const MUTE_REASON_MAX = 255;

    public const REPORT_FLOOD_EVENT  = 'chat_report';
    public const REPORT_FLOOD_LIMIT  = 10;
    public const REPORT_FLOOD_WINDOW = 600;

    private Core $core;
    private Access $access;
    private string $chat_url;
    private ?CoreNotifications $bells;
    private ?Messages $messages;
    private ?Flood $flood;
    private ?Sealer $sealer;

    public function __construct(
        Core $core,
        Access $access,
        string $chat_url = '/chat',
        ?CoreNotifications $bells = null,
        ?Messages $messages = null,
        ?Flood $flood = null,
        ?Sealer $sealer = null
    ) {
        $this->core     = $core;
        $this->access   = $access;
        $this->chat_url = $chat_url;
        $this->bells    = $bells;
        $this->messages = $messages;
        $this->flood    = $flood;
        $this->sealer   = $sealer;
    }

    /* -------------------------------------------------------- blocking */

    /**
     * No-op for nobody signed in, a blank id, or blocking myself — the
     * caller (Chat::ajax_block()) checks those and answers the refusal;
     * this is the write itself, idempotent either way.
     */
    public function block(int $other_user_id): void
    {
        $me    = $this->access->me();
        $other = max(0, $other_user_id);

        if ($me === 0 || $other === 0 || $other === $me) {
            return;
        }

        // $other is never checked against user_registry: a row for an id
        // that turns out not to be a real, live account only ever matters
        // where a block is actually read (may_dm(), can_post(),
        // Notifier::blocker_ids()), and those already require the OTHER
        // side of the pair to be a real, active account before a block can
        // change anything — an orphaned row here is simply never consulted.

        // blocking someone already blocked just stays blocked (INSERT
        // IGNORE over the (user_id, blocked_user_id) primary key — the
        // SQLite test double only speaks this, not ON DUPLICATE KEY)
        $this->core->db->insert(
            'INSERT IGNORE INTO chat_blocks (user_id, blocked_user_id, created_at) VALUES (:u, :b, :now)',
            ['u' => $me, 'b' => $other, 'now' => self::now()]
        );
    }

    public function unblock(int $other_user_id): void
    {
        $me = $this->access->me();
        if ($me === 0) {
            return;
        }

        $this->core->db->delete(
            'DELETE FROM chat_blocks WHERE user_id = :u AND blocked_user_id = :b',
            ['u' => $me, 'b' => max(0, $other_user_id)]
        );
    }

    /** @return list<int> everyone I have blocked, most recently blocked first */
    public function blocked_by_me(): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return [];
        }

        $rows = $this->core->db->select(
            'SELECT blocked_user_id FROM chat_blocks WHERE user_id = :u ORDER BY created_at DESC, blocked_user_id DESC',
            ['u' => $me]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['blocked_user_id'], $rows);
    }

    /* ---------------------------------------------------------- reports */

    /**
     * Anyone who can read the message's conversation, other than its
     * author, may report it — not only someone who may post there.
     * Refuses a second OPEN report from the same person on the same
     * message (one already handled may be reported again, since it is no
     * longer open), and flood-limits reporting itself. The reported
     * message's opened body is sealed into the report's own `snapshot`
     * column at this moment — a disclosure the reporter consents to by
     * reporting, independent of whatever the message says later (an edit,
     * even a delete, never changes it).
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    public function report(int $message_id, string $reason): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to report messages');
        }

        $row = $this->message_row($message_id);
        if ($row === null || ($row['deleted_at'] ?? null) !== null) {
            return self::refuse(Access::NOT_THERE);
        }

        $conv = $this->access->conversation((int) $row['conversation_id']);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        if ((int) $row['user_id'] === $me) {
            return self::refuse("You can't report your own message");
        }

        if (!$this->flood()->is_allowed(self::REPORT_FLOOD_EVENT, (string) $me, self::REPORT_FLOOD_LIMIT, self::REPORT_FLOOD_WINDOW)) {
            return self::refuse("You're reporting too fast — wait a few minutes.");
        }

        $existing = $this->core->db->select(
            "SELECT 1 AS x FROM chat_reports WHERE message_id = :m AND reported_by = :u AND status = 'open' LIMIT 1",
            ['m' => $message_id, 'u' => $me],
            true
        );
        if (is_array($existing) && $existing !== []) {
            return self::refuse("You've already reported this message");
        }

        $reason   = mb_substr(trim($reason), 0, self::REASON_MAX);
        $snapshot = $this->sealer()->seal($this->opened_body($row));

        $id = (int) $this->core->db->insert(
            "INSERT INTO chat_reports (message_id, reported_by, reason, status, snapshot, created_at)
             VALUES (:m, :u, :r, 'open', :s, :now)",
            ['m' => $message_id, 'u' => $me, 'r' => $reason, 's' => $snapshot, 'now' => self::now()],
            true
        );
        if ($id === 0) {
            return self::refuse("That report couldn't be sent — try again");
        }

        $this->flood()->register(self::REPORT_FLOOD_EVENT, (string) $me, self::REPORT_FLOOD_WINDOW);
        $this->notify_report($id, $conv, $message_id, $me, $reason);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * remove → the message is deleted (Messages::delete_as_moderator(), as
     * the moderator handling the report — never the ordinary delete(),
     * whose own can_read() gate would refuse a chat admin acting outside a
     * conversation they can read) and the report's status becomes
     * 'removed'; dismiss → 'dismissed'. Either way closes every OTHER open
     * report on the same message too (same handled_by/handled_at — one
     * message, one outcome, however many people flagged it) and clears
     * every closed report's own bells. A chat admin may handle any report
     * at all, even in a conversation they cannot read (the same disclosure
     * report() already made); a moderator who is not a chat admin still
     * needs can_read() and can_moderate() of that one conversation.
     *
     * @return array{ok:bool, message?:string}
     */
    public function handle_report(int $report_id, string $action): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse(Access::NOT_THERE);
        }

        if ($action !== 'remove' && $action !== 'dismiss') {
            return self::refuse('Pick remove or dismiss');
        }

        $report = $this->core->db->select(
            'SELECT * FROM chat_reports WHERE chat_reports_id = :id LIMIT 1',
            ['id' => $report_id],
            true
        );
        if (!is_array($report) || $report === []) {
            return self::refuse(Access::NOT_THERE);
        }

        $message_id = (int) $report['message_id'];
        $message    = $this->message_row($message_id);
        if ($message === null) {
            return self::refuse(Access::NOT_THERE);
        }

        $conv = $this->access->conversation((int) $message['conversation_id']);
        if ($conv === null) {
            return self::refuse(Access::NOT_THERE);
        }

        $is_chat_admin = $this->access->is_chat_admin();
        if (!$is_chat_admin && !$this->access->can_read($conv)) {
            // readability first: a conversation I cannot read is not there,
            // so the refusal never confirms it holds a report
            return self::refuse(Access::NOT_THERE);
        }
        if (!$is_chat_admin && !$this->access->can_moderate($conv)) {
            // a reader who does not run THIS room (or THIS group) — a room
            // admin elsewhere included — is refused, the same as anyone else
            return self::refuse("You can't handle reports in this conversation");
        }

        if ((string) $report['status'] !== 'open') {
            return self::refuse('This report has already been handled');
        }

        if ($action === 'remove' && ($message['deleted_at'] ?? null) === null) {
            $result = $this->messages()->delete_as_moderator($message_id);
            if (!$result['ok']) {
                return $result;
            }
        }

        $now    = self::now();
        $status = $action === 'remove' ? 'removed' : 'dismissed';

        // the delete above (when there was one) already committed its own
        // transaction — Messages::delete_as_moderator()'s write cannot be
        // undone by a later roll_back here, so this status write is its own
        // check instead of a shared transaction: a failure here is reported
        // as a failure (never a false "ok"), and the report stays open for
        // a retry rather than silently claiming to be handled
        $ok = $this->core->db->update(
            "UPDATE chat_reports SET status = :status, handled_by = :by, handled_at = :now
             WHERE message_id = :m AND status = 'open'",
            ['status' => $status, 'by' => $me, 'now' => $now, 'm' => $message_id]
        );
        if (!$ok) {
            return self::refuse("That couldn't be saved — try again");
        }

        $this->clear_report_bells($message_id, $conv);

        return ['ok' => true];
    }

    /**
     * Every open report, newest first, with the message's conversation_id,
     * author (author_id) and deletion time (message_deleted_at) joined in
     * and its snapshot opened — for the Reports screen. $filter narrows it:
     * 'conversation_id' to one conversation's own reports, or
     * 'conversation_ids' to a list of them (a room or group admin who is not
     * a chat admin sees only the conversations they run — an empty list
     * means none, never every report on the site).
     *
     * @return list<array>
     */
    public function open_reports(array $filter = []): array
    {
        $params = [];
        $where  = "r.status = 'open'";
        if (isset($filter['conversation_id'])) {
            $where         .= ' AND m.conversation_id = :c';
            $params['c']    = (int) $filter['conversation_id'];
        }
        if (array_key_exists('conversation_ids', $filter)) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', (array) $filter['conversation_ids']),
                static fn(int $id): bool => $id > 0
            )));
            if ($ids === []) {
                return [];
            }
            $in = [];
            foreach ($ids as $i => $id) {
                $in[]              = ':cid' . $i;
                $params['cid' . $i] = $id;
            }
            $where .= ' AND m.conversation_id IN (' . implode(', ', $in) . ')';
        }

        $rows = $this->core->db->select(
            "SELECT r.*, m.conversation_id AS conversation_id, m.user_id AS author_id,
                    m.deleted_at AS message_deleted_at
             FROM chat_reports r
             JOIN chat_messages m ON m.chat_messages_id = r.message_id
             WHERE {$where}
             ORDER BY r.chat_reports_id DESC",
            $params
        ) ?: [];

        foreach ($rows as $i => $row) {
            $opened             = $this->sealer()->open((string) ($row['snapshot'] ?? ''));
            $rows[$i]['snapshot'] = $opened ?? Presenter::UNREADABLE;
        }

        return $rows;
    }

    /* ------------------------------------------------------ membership */

    /**
     * A moderator removes someone from a room or group — never a dm, which
     * has no roster to remove anyone from (Access::can_moderate() answers
     * true for a dm only to a chat admin, who still can't do this), and
     * never a chat admin, an Admin or a Super User (Access::is_allowed()'s
     * own escalation would make the removal meaningless the moment they
     * acted again — refused outright rather than reporting a hollow
     * success). The row is created when there is none (a room reader who
     * never joined), so a mere role-reader is refused the same as a
     * member: the removal always lands, and rejoin()/browse_rooms()
     * already exclude a removed row.
     *
     * @return array{ok:bool, message?:string}
     */
    public function remove_member(int $conversation_id, int $user_id): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse(Access::NOT_THERE);
        }

        $conv = $this->access->conversation($conversation_id);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        $kind = (string) ($conv['kind'] ?? '');
        if ($kind === 'dm') {
            return self::refuse('Use Block instead');
        }

        if (!$this->access->can_moderate($conv)) {
            return self::refuse("You can't remove people from this conversation");
        }

        $target = max(0, $user_id);
        if ($target === 0) {
            return self::refuse("That person isn't in this conversation");
        }
        if ($target === $me) {
            return self::refuse('Use Leave to take yourself out');
        }
        if ($this->protected_from_removal($target)) {
            return self::refuse("Chat admins can't be removed.");
        }

        $now = self::now();
        $row = $this->core->db->select(
            'SELECT chat_members_id FROM chat_members WHERE conversation_id = :c AND user_id = :u LIMIT 1',
            ['c' => $conversation_id, 'u' => $target],
            true
        );

        if (is_array($row) && $row !== []) {
            $ok = $this->core->db->update(
                'UPDATE chat_members SET removed_at = :now, hidden = 0 WHERE chat_members_id = :id',
                ['now' => $now, 'id' => (int) $row['chat_members_id']]
            );
        } else {
            $ok = (bool) $this->core->db->insert(
                "INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, removed_at, joined_at)
                 VALUES (:c, :u, 'member', 0, 0, 0, :now, :now2)",
                ['c' => $conversation_id, 'u' => $target, 'now' => $now, 'now2' => $now]
            );
        }

        return $ok ? ['ok' => true] : ['ok' => false, 'message' => "That person couldn't be removed"];
    }

    /**
     * Whether $user_id holds a Super User, an Admin, or a [Chat] Admin role
     * — a chat admin removing one of these from a room or group would
     * never actually keep them out (their own role already sees
     * everything a chat admin does), so remove_member() refuses rather
     * than reporting a success that changes nothing. Public: the Members
     * panel (Chat::ajax_members_list()) marks these rows unremovable
     * before anyone clicks Remove, rather than only refusing after.
     */
    public function protected_from_removal(int $user_id): bool
    {
        $roles  = [1, 2];
        $chat_admin_role = $this->access->chat_admin_role_id();
        if ($chat_admin_role > 0) {
            $roles[] = $chat_admin_role;
        }

        $params       = ['u' => $user_id];
        $placeholders = [];
        foreach ($roles as $i => $role) {
            $placeholders[] = ':r' . $i;
            $params['r' . $i] = $role;
        }

        $row = $this->core->db->select(
            'SELECT 1 AS x FROM user_roles_lu WHERE user_id = :u AND user_roles_id IN (' . implode(', ', $placeholders) . ') LIMIT 1',
            $params,
            true
        );

        return is_array($row) && $row !== [];
    }

    /* ----------------------------------------------------------- mutes */

    /**
     * A chat admin mutes someone, site-wide, from posting, editing or
     * reacting — never reading. $minutes null mutes until lifted; a mute
     * already active for this person is lifted first, so there is only ever
     * one live mute per person at a time, the newest. Refuses muting
     * myself, and refuses a non-Super-User muting a Super User.
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    public function mute(int $user_id, ?int $minutes, string $reason): array
    {
        $me = $this->access->me();
        if ($me === 0 || !$this->access->is_chat_admin()) {
            return self::refuse("You can't mute people");
        }

        $target = max(0, $user_id);
        if ($target === 0) {
            return self::refuse('Pick someone to mute');
        }
        if ($target === $me) {
            return self::refuse("You can't mute yourself");
        }
        if ($this->holds_super_user_role($target) && !$this->access->is_super_user()) {
            return self::refuse("You can't mute a Super User");
        }

        $until = null;
        if ($minutes !== null) {
            $until = date('Y-m-d H:i:s', time() + max(1, $minutes) * 60);
        }

        $now = self::now();
        $db  = $this->core->db;
        $db->begin_transaction();

        // a new mute replaces whatever is active now — lifted, never deleted
        $ok = $db->update(
            'UPDATE chat_mutes SET lifted_at = :now1
             WHERE user_id = :u AND lifted_at IS NULL AND (until IS NULL OR until > :now2)',
            ['now1' => $now, 'now2' => $now, 'u' => $target]
        );

        $id = (int) $db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, reason, created_at) VALUES (:u, :by, :until, :reason, :now)',
            [
                'u'      => $target,
                'by'     => $me,
                'until'  => $until,
                'reason' => mb_substr(trim($reason), 0, self::MUTE_REASON_MAX),
                'now'    => $now,
            ],
            true
        );

        if (!$ok || $id === 0) {
            $db->roll_back();

            return self::refuse("That person couldn't be muted — try again");
        }
        $db->commit();

        return ['ok' => true, 'id' => $id];
    }

    /** Lifts whichever mute is active for this person, if any; harmless when none is. */
    public function unmute(int $user_id): array
    {
        $me = $this->access->me();
        if ($me === 0 || !$this->access->is_chat_admin()) {
            return self::refuse("You can't unmute people");
        }

        $now = self::now();
        $this->core->db->update(
            'UPDATE chat_mutes SET lifted_at = :now
             WHERE user_id = :u AND lifted_at IS NULL AND (until IS NULL OR until > :now2)',
            ['now' => $now, 'now2' => $now, 'u' => max(0, $user_id)]
        );

        return ['ok' => true];
    }

    /* ---------------------------------------------------------- helpers */

    private function message_row(int $id): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id = :id LIMIT 1',
            ['id' => $id],
            true
        );

        return (is_array($row) && $row !== []) ? $row : null;
    }

    private function holds_super_user_role(int $user_id): bool
    {
        $row = $this->core->db->select(
            'SELECT 1 AS x FROM user_roles_lu WHERE user_id = :u AND user_roles_id = 1 LIMIT 1',
            ['u' => $user_id],
            true
        );

        return is_array($row) && $row !== [];
    }

    /**
     * The message's body, opened and with its @mentions rendered as plain
     * "@Name" — the same shape Presenter::message() would show the
     * reporter, since they have already proven they can read it. Never
     * returns null: an unreadable sealed value shows Presenter::UNREADABLE,
     * the same text a reader sees in the conversation itself.
     */
    private function opened_body(array $message_row): string
    {
        $opened = $this->sealer()->open((string) ($message_row['body'] ?? ''));
        if ($opened === null) {
            return Presenter::UNREADABLE;
        }

        $ids = Presenter::mention_ids($opened);
        if ($ids === []) {
            return $opened;
        }

        return Presenter::render_mentions($opened, Presenter::lookup_names($this->core, $ids));
    }

    /**
     * The conversation's own admins (member role 'admin', live, and only
     * while they can still read it — a removed admin hears no more about a
     * room they were taken out of) plus every active [Chat] Admin (or,
     * where none exists, every active Super User, so a site with no chat
     * admin still hears about a report) — minus the reporter. Chat
     * admins and that Super User fallback are never filtered by readability: a report is
     * a disclosure the reporter consents to, so they hear about every
     * report regardless of whether they personally could open that
     * conversation.
     *
     * @return array<int,bool> recipient user id => whether THEY can read
     *                          the conversation (decides the bell's link:
     *                          straight to the message, or to the Reports
     *                          screen for someone who cannot open it)
     */
    private function report_recipients(array $conv, int $reporter): array
    {
        $recipients = [];
        $kind       = (string) ($conv['kind'] ?? '');

        if ($kind === 'room' || $kind === 'group') {
            $rows = $this->core->db->select(
                "SELECT user_id FROM chat_members WHERE conversation_id = :c AND role = 'admin' AND removed_at IS NULL",
                ['c' => (int) ($conv['chat_conversations_id'] ?? 0)]
            ) ?: [];
            foreach ($rows as $row) {
                $id = (int) $row['user_id'];
                if ($this->access->user_can_read($conv, $id)) {
                    $recipients[$id] = true;
                }
            }
        }

        $chat_admins = $this->chat_admin_user_ids();
        $escalation  = $chat_admins !== [] ? $chat_admins : $this->super_user_ids();

        foreach ($escalation as $id) {
            if (!isset($recipients[$id])) {
                $recipients[$id] = $this->access->user_can_read($conv, $id);
            }
        }

        unset($recipients[$reporter]);

        return $recipients;
    }

    /**
     * Active, non-deleted users holding [Chat] Admin — the equivalent of
     * User::get_users_by_roles([chat_admin_role_id]) over user_roles_lu,
     * written directly since this is Core-less-friendly SQL the way the
     * rest of Access/Moderation already queries these tables.
     *
     * @return list<int>
     */
    private function chat_admin_user_ids(): array
    {
        $role_id = $this->access->chat_admin_role_id();
        if ($role_id === 0) {
            return [];
        }

        $rows = $this->core->db->select(
            'SELECT lu.user_id FROM user_roles_lu lu
             JOIN user_registry r ON r.user_id = lu.user_id
             WHERE lu.user_roles_id = :role AND r.active = 1 AND r.deleted = 0',
            ['role' => $role_id]
        ) ?: [];

        return array_map(static fn(array $row): int => (int) $row['user_id'], $rows);
    }

    /** @return list<int> active, non-deleted Super Users (role 1) — the fallback when nobody holds [Chat] Admin. */
    private function super_user_ids(): array
    {
        $rows = $this->core->db->select(
            'SELECT lu.user_id FROM user_roles_lu lu
             JOIN user_registry r ON r.user_id = lu.user_id
             WHERE lu.user_roles_id = 1 AND r.active = 1 AND r.deleted = 0'
        ) ?: [];

        return array_map(static fn(array $row): int => (int) $row['user_id'], $rows);
    }

    private function notify_report(int $report_id, array $conv, int $message_id, int $reporter, string $reason): void
    {
        $recipients = $this->report_recipients($conv, $reporter);
        if ($recipients === []) {
            return;
        }

        $conversation_id = (int) ($conv['chat_conversations_id'] ?? 0);
        $title           = $this->report_title($conv);
        // the reporter's own words: markup-safe, so a reason holding a tag
        // reaches the bell inert (quotes left alone, as core's badge escapes them)
        $content         = $reason !== ''
            ? htmlspecialchars($reason, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : 'A message was flagged for review.';
        $message_link    = rtrim($this->chat_url, '/') . '/m~/c/' . $conversation_id . '?m=' . $message_id;
        $reports_link    = rtrim($this->chat_url, '/') . '/m~/manage/reports';

        foreach ($recipients as $id => $can_read) {
            $this->bells()->add_notification(
                $reporter,
                $title,
                $content,
                [$id],
                $can_read ? $message_link : $reports_link,
                'Review',
                'chat_report_' . $report_id . '_u' . $id
            );
        }
    }

    /**
     * What the bell's title says, naming no content from the conversation
     * (a dm's or a group's own existence is already visible to anyone
     * reading that bell — chat admins and Super Users, the only people who
     * ever see a bell for a conversation they cannot open — but what is
     * SAID in it is not): "a direct message" / "a group" for a dm/group,
     * the room's own name (never private) for a room.
     */
    private function report_title(array $conv): string
    {
        $kind = (string) ($conv['kind'] ?? '');
        if ($kind === 'dm') {
            return 'A message was reported in a direct message';
        }
        if ($kind === 'group') {
            return 'A message was reported in a group';
        }

        return 'A message was reported in ' . (string) ($conv['name'] ?? '');
    }

    /**
     * Clears every report ever filed on this message's own bell — not only
     * the ones this call just closed: a token is per (report, recipient),
     * so closing several open reports on one message means clearing
     * several distinct token namespaces, and re-clearing an already-closed
     * report's token (from an earlier handling) is a harmless no-op.
     */
    private function clear_report_bells(int $message_id, array $conv): void
    {
        $reports = $this->core->db->select(
            'SELECT chat_reports_id, reported_by FROM chat_reports WHERE message_id = :m',
            ['m' => $message_id]
        ) ?: [];

        foreach ($reports as $report) {
            $report_id = (int) $report['chat_reports_id'];
            $reporter  = (int) $report['reported_by'];
            foreach (array_keys($this->report_recipients($conv, $reporter)) as $recipient_id) {
                $this->bells()->delete_notification(null, 'chat_report_' . $report_id . '_u' . $recipient_id);
            }
        }
    }

    private function messages(): Messages
    {
        return $this->messages ??= new Messages($this->core, $this->access, $this->sealer());
    }

    private function sealer(): Sealer
    {
        return $this->sealer ??= new Sealer($this->core->config_root);
    }

    private function flood(): Flood
    {
        return $this->flood ??= new Flood($this->core->db);
    }

    private function bells(): CoreNotifications
    {
        return $this->bells ??= new CoreNotifications($this->core, [], [], $this->core->session);
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
