<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreNotifications;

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
 * moderator of the message's conversation handles it. Handling it closes
 * every other open report on the same message too — one message, one
 * outcome, however many people flagged it.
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

    private Core $core;
    private Access $access;
    private string $chat_url;
    private ?CoreNotifications $bells;
    private ?Messages $messages;

    public function __construct(
        Core $core,
        Access $access,
        string $chat_url = '/chat',
        ?CoreNotifications $bells = null,
        ?Messages $messages = null
    ) {
        $this->core     = $core;
        $this->access   = $access;
        $this->chat_url = $chat_url;
        $this->bells    = $bells;
        $this->messages = $messages;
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
     * Anyone who can read the message's conversation may report it — not
     * only someone who may post there. Refuses a second OPEN report from
     * the same person on the same message (one already handled may be
     * reported again, since it is no longer open). Bells the conversation's
     * own admins and every active [Chat] Admin who can still read the
     * conversation, never the reporter.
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

        $existing = $this->core->db->select(
            "SELECT 1 AS x FROM chat_reports WHERE message_id = :m AND reported_by = :u AND status = 'open' LIMIT 1",
            ['m' => $message_id, 'u' => $me],
            true
        );
        if (is_array($existing) && $existing !== []) {
            return self::refuse("You've already reported this message");
        }

        $reason = mb_substr(trim($reason), 0, self::REASON_MAX);

        $id = (int) $this->core->db->insert(
            "INSERT INTO chat_reports (message_id, reported_by, reason, status, created_at)
             VALUES (:m, :u, :r, 'open', :now)",
            ['m' => $message_id, 'u' => $me, 'r' => $reason, 'now' => self::now()],
            true
        );
        if ($id === 0) {
            return self::refuse("That report couldn't be sent — try again");
        }

        $this->notify_report($id, $conv, $message_id, $me, $reason);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * remove → the message is deleted (Messages::delete(), as the
     * moderator handling the report) and the report's status becomes
     * 'removed'; dismiss → 'dismissed'. Either way closes every OTHER open
     * report on the same message too, with the same handled_by/handled_at,
     * so one message has one outcome however many people flagged it.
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
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        // a room admin who does not run THIS room (or a group admin who
        // does not run THIS group) is refused here, the same as anyone else
        if (!$this->access->can_moderate($conv)) {
            return self::refuse("You can't handle reports in this conversation");
        }

        if ((string) $report['status'] !== 'open') {
            return self::refuse('This report has already been handled');
        }

        if ($action === 'remove' && ($message['deleted_at'] ?? null) === null) {
            $result = $this->messages()->delete($message_id);
            if (!$result['ok']) {
                return $result;
            }
        }

        $now    = self::now();
        $status = $action === 'remove' ? 'removed' : 'dismissed';

        $this->core->db->update(
            "UPDATE chat_reports SET status = :status, handled_by = :by, handled_at = :now
             WHERE message_id = :m AND status = 'open'",
            ['status' => $status, 'by' => $me, 'now' => $now, 'm' => $message_id]
        );

        return ['ok' => true];
    }

    /** Every open report, newest first, with the message's conversation_id — for the admin list (Task 15 filters it to what the viewer may handle). */
    public function open_reports(): array
    {
        return $this->core->db->select(
            "SELECT r.*, m.conversation_id AS conversation_id
             FROM chat_reports r
             JOIN chat_messages m ON m.chat_messages_id = r.message_id
             WHERE r.status = 'open'
             ORDER BY r.chat_reports_id DESC"
        ) ?: [];
    }

    /* ------------------------------------------------------ membership */

    /**
     * A moderator removes someone from a room or group — never a dm, which
     * has no roster to remove anyone from (Access::can_moderate() answers
     * true for a dm only to a chat admin, who still can't do this). The row
     * is created when there is none (a room reader who never joined), so a
     * mere role-reader is refused the same as a member: the removal always
     * lands, and rejoin()/browse_rooms() already exclude a removed row.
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
     * The conversation's own admins (member role 'admin', live) plus every
     * active [Chat] Admin — minus the reporter, minus anyone who can no
     * longer read the conversation (a chat admin unrelated to a dm or group
     * they are not a member of, in particular).
     *
     * @return list<int>
     */
    private function report_recipient_ids(array $conv, int $reporter): array
    {
        $ids  = [];
        $kind = (string) ($conv['kind'] ?? '');

        if ($kind === 'room' || $kind === 'group') {
            $rows = $this->core->db->select(
                "SELECT user_id FROM chat_members WHERE conversation_id = :c AND role = 'admin' AND removed_at IS NULL",
                ['c' => (int) ($conv['chat_conversations_id'] ?? 0)]
            ) ?: [];
            foreach ($rows as $row) {
                $ids[(int) $row['user_id']] = true;
            }
        }

        foreach ($this->chat_admin_user_ids() as $id) {
            $ids[$id] = true;
        }

        unset($ids[$reporter]);

        return array_values(array_filter(
            array_keys($ids),
            fn(int $id): bool => $this->access->user_can_read($conv, $id)
        ));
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

    private function notify_report(int $report_id, array $conv, int $message_id, int $reporter, string $reason): void
    {
        $recipients = $this->report_recipient_ids($conv, $reporter);
        if ($recipients === []) {
            return;
        }

        $conversation_id = (int) ($conv['chat_conversations_id'] ?? 0);
        $name            = $this->conversation_display_name($conv);
        $title           = 'A message was reported in ' . $name;
        $content         = $reason !== '' ? $reason : 'A message was flagged for review.';
        $link            = rtrim($this->chat_url, '/') . '/m~/c/' . $conversation_id . '?m=' . $message_id;

        foreach ($recipients as $id) {
            $this->bells()->add_notification(
                $reporter,
                $title,
                $content,
                [$id],
                $link,
                'Review',
                'chat_report_' . $report_id . '_u' . $id
            );
        }
    }

    /** A room's own name; an unnamed group or dm is everyone currently in it. */
    private function conversation_display_name(array $conv): string
    {
        $name = (string) ($conv['name'] ?? '');
        if ($name !== '') {
            return $name;
        }

        $ids = $this->core->db->select(
            'SELECT user_id FROM chat_members WHERE conversation_id = :c AND removed_at IS NULL ORDER BY chat_members_id',
            ['c' => (int) ($conv['chat_conversations_id'] ?? 0)]
        ) ?: [];
        $member_ids = array_map(static fn(array $r): int => (int) $r['user_id'], $ids);

        $names = Presenter::lookup_names($this->core, $member_ids);

        return implode(', ', array_map(
            static fn(int $id): string => $names[$id] ?? Presenter::NOBODY,
            $member_ids
        ));
    }

    private function messages(): Messages
    {
        return $this->messages ??= new Messages($this->core, $this->access, new Sealer($this->core->config_root));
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
