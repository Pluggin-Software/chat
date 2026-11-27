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
 * A bell never carries the message: its title and content name only who
 * wrote and where (CoreNotifications keeps them in the clear, where the
 * sealed body must not leak). The message is read by opening the
 * conversation.
 *
 * One bell per recipient, tokened chat_c{conversation}_u{recipient}, so
 * opening the conversation clears that person's bells. A new bell replaces
 * the one before it under the same token (core's delete_notification()), so
 * each person keeps one live bell per conversation, the newest.
 */
final class Notifier
{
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
     * @param list<int> $mentioned_ids already filtered to people who can read
     */
    public function message_sent(array $conv, array $message, array $mentioned_ids): void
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

        $this->notify($conv, $sender, $conversation_id, $recipients);
    }

    /**
     * An edit does not ring a conversation again (it is not a new message
     * to every DM/group member, and not a new thread reply) — only the
     * @mentions it newly added, already filtered to people who can read.
     *
     * @param array $conv         the chat_conversations row
     * @param array $message      at least chat_messages_id, user_id
     * @param list<int> $new_mentioned_ids
     */
    public function message_edited(array $conv, array $message, array $new_mentioned_ids): void
    {
        $conversation_id = (int) ($conv['chat_conversations_id'] ?? 0);
        $sender          = (int) ($message['user_id'] ?? 0);

        if ($conversation_id === 0 || $sender === 0 || $new_mentioned_ids === []) {
            return;
        }

        $blockers = $this->blocker_ids($sender);

        $recipients = [];
        foreach (array_unique(array_map('intval', $new_mentioned_ids)) as $id) {
            if ($id <= 0 || $id === $sender || in_array($id, $blockers, true)) {
                continue;
            }
            if (!$this->access->user_can_read($conv, $id)) {
                continue;
            }
            $recipients[$id] = 'mention';
        }

        $this->notify($conv, $sender, $conversation_id, $recipients);
    }

    /**
     * The actual bell, shared by message_sent() and message_edited(): one
     * notification per recipient, naming who wrote and where — never what.
     *
     * @param array<int,string> $recipients id => reason ('direct'|'thread'|'mention')
     */
    private function notify(array $conv, int $sender, int $conversation_id, array $recipients): void
    {
        if ($recipients === []) {
            return;
        }

        $kind        = (string) ($conv['kind'] ?? '');
        $sender_name = Presenter::lookup_names($this->core, [$sender])[$sender] ?? Presenter::NOBODY;
        $link        = rtrim($this->chat_url, '/') . '/m~/c/' . $conversation_id;
        $place       = $this->place_name($conv, $sender);

        foreach ($recipients as $id => $reason) {
            $token = self::token($conversation_id, $id);
            $this->bells()->delete_notification(null, $token);
            $this->bells()->add_notification(
                $sender,
                $this->title($kind, $reason, $sender_name, $place),
                $this->content($kind, $reason, $sender_name, $place),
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

    /**
     * The bell's content line: who and where, no message text. Markup-safe
     * (a name or a group's name may hold "<" or "&"); quotes are left alone,
     * since core's badge escapes them itself.
     */
    private function content(string $kind, string $reason, string $name, string $place): string
    {
        if ($kind === 'dm') {
            $line = 'New message from ' . $name;
        } elseif ($reason === 'mention') {
            $line = $name . ' mentioned you in ' . $place;
        } elseif ($reason === 'thread') {
            $line = $name . ' replied in a thread';
        } else {
            $line = $name . ' wrote in ' . $place;
        }

        return htmlspecialchars($line, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
