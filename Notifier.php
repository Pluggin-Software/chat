<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreNotifications;

/**
 * The bell. Who a sent message rings (spec §2, "Sending" step 4):
 *
 *   - a DM or group message: every other live member;
 *   - an @mention: each person named (already filtered to readers);
 *   - a thread reply: the parent's author and everyone who replied before.
 *
 * The union, minus the sender, minus anyone who has blocked the sender,
 * minus anyone who can no longer read the conversation, and minus members
 * who muted the conversation unless they were mentioned. A room message with
 * no mention and no thread rings nobody.
 *
 * One bell per recipient, tokened chat_c{conversation}_u{recipient}, so
 * opening the conversation clears that person's bells. A new bell retires
 * the one before it under the same token: core's
 * mark_notifications_read(null, $token) reads the token's row as a single
 * row, and two rows under one token would leave both unread (and print a
 * warning into an AJAX body on a dev host).
 */
final class Notifier
{
    private const CONTENT_LENGTH = 120;

    private Core $core;
    private Access $access;
    private string $chat_url;
    private ?CoreNotifications $bells;

    public function __construct(Core $core, Access $access, string $chat_url = '/chat', ?CoreNotifications $bells = null)
    {
        $this->core     = $core;
        $this->access   = $access;
        $this->chat_url = $chat_url;
        $this->bells    = $bells;
    }

    public static function token(int $conversation_id, int $user_id): string
    {
        return 'chat_c' . $conversation_id . '_u' . $user_id;
    }

    /**
     * @param array $conv          the chat_conversations row
     * @param array $message       at least chat_messages_id, user_id, parent_id
     * @param string $plain_body   the body as typed (mention tokens included)
     * @param list<int> $mentioned_ids already filtered to people who can read
     */
    public function message_sent(array $conv, array $message, string $plain_body, array $mentioned_ids): void
    {
        $conversation_id = (int) ($conv['chat_conversations_id'] ?? 0);
        $kind            = (string) ($conv['kind'] ?? '');
        $sender          = (int) ($message['user_id'] ?? 0);
        $parent_id       = (int) ($message['parent_id'] ?? 0);
        $message_id      = (int) ($message['chat_messages_id'] ?? ($message['id'] ?? 0));

        if ($conversation_id === 0 || $sender === 0) {
            return;
        }

        // why each person is told; a mention outranks a thread, a thread a plain message
        $reasons = [];

        if ($kind === 'dm' || $kind === 'group') {
            foreach ($this->live_member_ids($conversation_id) as $id) {
                $reasons[$id] = 'direct';
            }
        }

        if ($parent_id > 0) {
            foreach ($this->thread_people($parent_id, $message_id) as $id) {
                $reasons[$id] = 'thread';
            }
        }

        foreach ($mentioned_ids as $id) {
            $reasons[(int) $id] = 'mention';
        }

        unset($reasons[$sender]);
        if ($reasons === []) {
            return;
        }

        $muted    = $this->muted_member_ids($conversation_id);
        $blockers = $this->blocker_ids($sender);

        $recipients = [];
        foreach ($reasons as $id => $reason) {
            if ($id <= 0 || in_array($id, $blockers, true)) {
                continue;
            }
            if ($reason !== 'mention' && in_array($id, $muted, true)) {
                continue;
            }
            if (!$this->access->user_can_read($conv, $id)) {
                continue;
            }
            $recipients[$id] = $reason;
        }

        if ($recipients === []) {
            return;
        }

        $sender_name = Presenter::lookup_names($this->core, [$sender])[$sender] ?? Presenter::NOBODY;
        $content     = htmlspecialchars(
            mb_substr(Presenter::plain_mentions($plain_body), 0, self::CONTENT_LENGTH),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
        $link        = rtrim($this->chat_url, '/') . '/m~/c/' . $conversation_id;
        $place       = $this->place_name($conv, $sender);

        foreach ($recipients as $id => $reason) {
            $token = self::token($conversation_id, $id);
            $this->retire($token);
            $this->bells()->add_notification(
                $sender,
                $this->title($kind, $reason, $sender_name, $place),
                $content,
                [$id],
                $link,
                'Open',
                $token
            );
        }
    }

    private function title(string $kind, string $reason, string $name, string $place): string
    {
        if ($kind === 'dm') {
            return $name . ' sent you a message';
        }
        if ($reason === 'mention') {
            return $name . ' mentioned you in ' . $place;
        }
        if ($reason === 'thread') {
            return $name . ' replied in a thread';
        }

        return $name . ' in ' . $place;
    }

    /** A room's or named group's name; an unnamed group is its members other than the sender. */
    private function place_name(array $conv, int $sender): string
    {
        $name = (string) ($conv['name'] ?? '');
        if ($name !== '' || (string) ($conv['kind'] ?? '') === 'room') {
            return $name;
        }

        $others = array_values(array_diff($this->live_member_ids((int) $conv['chat_conversations_id']), [$sender]));
        $names  = Presenter::lookup_names($this->core, $others);

        return implode(', ', array_map(static fn(int $id): string => $names[$id] ?? Presenter::NOBODY, $others));
    }

    /** Old bells under this token: deleted, and the token taken off them. */
    private function retire(string $token): void
    {
        $this->core->db->update(
            'UPDATE CoreNotifications_lu SET deleted = 1
             WHERE CoreNotifications_id IN (SELECT CoreNotifications_id FROM CoreNotifications WHERE token = :t)',
            ['t' => $token]
        );
        $this->core->db->update(
            'UPDATE CoreNotifications SET deleted = 1, token = NULL WHERE token = :t',
            ['t' => $token]
        );
    }

    /** @return list<int> */
    private function live_member_ids(int $conversation_id): array
    {
        return $this->ids(
            'SELECT user_id FROM chat_members WHERE conversation_id = :c AND removed_at IS NULL ORDER BY chat_members_id',
            ['c' => $conversation_id]
        );
    }

    /** @return list<int> */
    private function muted_member_ids(int $conversation_id): array
    {
        return $this->ids(
            'SELECT user_id FROM chat_members WHERE conversation_id = :c AND muted = 1 AND removed_at IS NULL',
            ['c' => $conversation_id]
        );
    }

    /** @return list<int> people who have blocked the sender */
    private function blocker_ids(int $sender): array
    {
        return $this->ids('SELECT user_id FROM chat_blocks WHERE blocked_user_id = :me', ['me' => $sender]);
    }

    /** @return list<int> the parent's author and everyone who replied before this message */
    private function thread_people(int $parent_id, int $message_id): array
    {
        $people = $this->ids(
            'SELECT user_id FROM chat_messages WHERE chat_messages_id = :p AND deleted_at IS NULL',
            ['p' => $parent_id]
        );

        $repliers = $this->ids(
            'SELECT user_id FROM chat_messages
             WHERE parent_id = :p AND chat_messages_id < :m AND deleted_at IS NULL
             GROUP BY user_id',
            ['p' => $parent_id, 'm' => $message_id > 0 ? $message_id : PHP_INT_MAX]
        );

        return array_values(array_unique(array_merge($people, $repliers)));
    }

    /** @return list<int> */
    private function ids(string $sql, array $params): array
    {
        $rows = $this->core->db->select($sql, $params) ?: [];

        return array_values(array_map(static fn(array $r): int => (int) $r['user_id'], $rows));
    }

    private function bells(): CoreNotifications
    {
        return $this->bells ??= new CoreNotifications($this->core, [], [], $this->core->session);
    }
}
