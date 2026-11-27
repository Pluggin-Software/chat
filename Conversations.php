<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreNotifications;

/**
 * Rooms, DMs and groups: creating them, the side list, membership and the
 * read position.
 *
 * A room needs no join step: its chat_members row (read position, mute,
 * who administers it) is made the first time the person reads, mutes or
 * leaves it, and until then everything already in it counts as read.
 * Leaving a room hides it (hidden = 1, the row and its role and mute kept);
 * rejoin() brings it back. A DM or group has a row for each member from the
 * start; leaving one sets removed_at.
 *
 * Every refusal about a conversation the caller cannot read says
 * Access::NOT_THERE, the same as for one that does not exist.
 */
final class Conversations
{
    public const MAX_NAME  = 120;
    public const MAX_TOPIC = 255;
    public const MAX_SLUG  = 100;

    /** Others in a group besides me. */
    public const MAX_GROUP = 8;

    private Core $core;
    private Access $access;
    private ?CoreNotifications $bells;

    public function __construct(Core $core, Access $access, ?CoreNotifications $bells = null)
    {
        $this->core   = $core;
        $this->access = $access;
        $this->bells  = $bells;
    }

    /** @return array{ok:bool, id?:int, message?:string} */
    public function create_room(string $name, string $topic, array $read_roles, array $post_roles): array
    {
        $me = $this->access->me();
        if ($me === 0 || !$this->access->may_create_rooms()) {
            return ['ok' => false, 'message' => "You can't create rooms"];
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            return ['ok' => false, 'message' => 'Give the room a name of up to ' . self::MAX_NAME . ' characters'];
        }

        $now = self::now();
        $this->core->db->begin_transaction();
        $id  = (int) $this->core->db->insert(
            "INSERT INTO chat_conversations (kind, name, slug, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('room', :name, :slug, :topic, :read_roles, :post_roles, :me, :now)",
            [
                'name'       => $name,
                'slug'       => $this->unique_slug($name),
                'topic'      => mb_substr(trim($topic), 0, self::MAX_TOPIC),
                'read_roles' => self::role_list($read_roles),
                'post_roles' => self::role_list($post_roles),
                'me'         => $me,
                'now'        => $now,
            ],
            true
        );

        if ($id === 0 || !$this->add_member($id, $me, 'admin')) {
            $this->core->db->roll_back();

            return ['ok' => false, 'message' => "The room couldn't be created"];
        }
        $this->core->db->commit();

        return ['ok' => true, 'id' => $id];
    }

    /** @return array{ok:bool, id?:int, message?:string} */
    public function update_room(int $id, string $name, string $topic, array $read_roles, array $post_roles, bool $archived): array
    {
        $conv = $this->readable($id);
        if ($conv === null) {
            return ['ok' => false, 'message' => Access::NOT_THERE];
        }
        if ($conv['kind'] !== 'room' || !$this->access->can_moderate($conv)) {
            return ['ok' => false, 'message' => "You can't change this room"];
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            return ['ok' => false, 'message' => 'Give the room a name of up to ' . self::MAX_NAME . ' characters'];
        }

        // archiving keeps the first archive time; un-archiving clears it
        $archived_at = $archived ? ($conv['archived_at'] ?? self::now()) : null;

        $saved = $this->core->db->update(
            'UPDATE chat_conversations
             SET name = :name, topic = :topic, read_roles = :read_roles, post_roles = :post_roles, archived_at = :archived_at
             WHERE chat_conversations_id = :id',
            [
                'name'        => $name,
                'topic'       => mb_substr(trim($topic), 0, self::MAX_TOPIC),
                'read_roles'  => self::role_list($read_roles),
                'post_roles'  => self::role_list($post_roles),
                'archived_at' => $archived_at,
                'id'          => $id,
            ]
        );

        return $saved ? ['ok' => true, 'id' => $id] : ['ok' => false, 'message' => "The room couldn't be saved"];
    }

    /**
     * One other person: their DM with me (made the first time). Two to
     * eight: a new group. Everyone picked must pass may_dm(), and a refusal
     * names nobody.
     *
     * @return array{ok:bool, id?:int, message?:string}
     */
    public function start_direct(array $user_ids): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return ['ok' => false, 'message' => 'Sign in to send messages'];
        }

        $others = [];
        foreach ($user_ids as $id) {
            $id = (int) $id;
            if ($id > 0 && $id !== $me) {
                $others[$id] = $id;
            }
        }
        $others = array_values($others);

        if ($others === []) {
            return ['ok' => false, 'message' => 'Pick someone to message'];
        }
        if (count($others) > self::MAX_GROUP) {
            return ['ok' => false, 'message' => 'A group can have up to ' . self::MAX_GROUP . ' other people'];
        }
        foreach ($others as $id) {
            if (!$this->access->may_dm($id)) {
                return ['ok' => false, 'message' => "Someone you picked can't be messaged"];
            }
        }

        if (count($others) === 1) {
            $existing = $this->existing_dm($me, $others[0]);
            if ($existing !== null) {
                // starting it again brings back whichever of us had left
                $this->core->db->update(
                    'UPDATE chat_members SET removed_at = NULL WHERE conversation_id = :c AND user_id IN (:me, :other)',
                    ['c' => $existing, 'me' => $me, 'other' => $others[0]]
                );

                return ['ok' => true, 'id' => $existing];
            }
        }

        $kind = count($others) === 1 ? 'dm' : 'group';

        $this->core->db->begin_transaction();
        $id = (int) $this->core->db->insert(
            "INSERT INTO chat_conversations (kind, name, slug, topic, read_roles, post_roles, created_by, created_at)
             VALUES (:kind, '', NULL, '', '', '', :me, :now)",
            ['kind' => $kind, 'me' => $me, 'now' => self::now()],
            true
        );

        $ok = $id > 0 && $this->add_member($id, $me, $kind === 'group' ? 'admin' : 'member');
        foreach ($others as $other) {
            $ok = $ok && $this->add_member($id, $other, 'member');
        }

        if (!$ok) {
            $this->core->db->roll_back();

            return ['ok' => false, 'message' => "The conversation couldn't be started"];
        }
        $this->core->db->commit();

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Rooms I can read (by name), then my DMs and groups (newest message
     * first), each the conversation row plus `unread`, `muted` and
     * `last_read_id`. Unread counts top-level messages from other people
     * after my read position, deleted ones left out.
     *
     * @return list<array>
     */
    public function list_for_me(): array
    {
        $me  = $this->access->me();
        $ids = $this->access->readable_ids();
        if ($me === 0 || $ids === []) {
            return [];
        }

        $params       = [];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':c' . $i;
            $params['c' . $i] = (int) $id;
        }
        $in = implode(', ', $placeholders);

        // my live row, if any, rides along (conversation_id + user_id is unique)
        $rows = $this->core->db->select(
            "SELECT c.*, m.chat_members_id AS my_row, m.last_read_id AS my_last_read,
                    m.muted AS my_muted, m.hidden AS my_hidden
             FROM chat_conversations c
             LEFT JOIN chat_members m
               ON m.conversation_id = c.chat_conversations_id AND m.user_id = :me AND m.removed_at IS NULL
             WHERE c.chat_conversations_id IN ($in) AND c.deleted = 0",
            $params + ['me' => $me]
        ) ?: [];

        $unread = $this->unread_counts($in, $params, $me);

        $rooms   = [];
        $directs = [];
        foreach ($rows as $row) {
            $id     = (int) $row['chat_conversations_id'];
            $has    = $row['my_row'] !== null;
            $hidden = $has && (int) $row['my_hidden'] === 1;
            if ($hidden) {
                continue;
            }
            // a room I have never opened counts as read up to now
            $row['last_read_id'] = $has ? (int) $row['my_last_read'] : (int) $row['last_message_id'];
            $row['muted']        = $has ? (int) $row['my_muted'] : 0;
            $row['unread']       = $unread[$id] ?? 0;
            unset($row['my_row'], $row['my_last_read'], $row['my_muted'], $row['my_hidden']);

            if ($row['kind'] === 'room') {
                $rooms[] = $row;
            } else {
                $directs[] = $row;
            }
        }

        usort($rooms, static fn(array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        usort($directs, static fn(array $a, array $b): int => (int) $b['last_message_id'] <=> (int) $a['last_message_id']);

        return array_merge($rooms, $directs);
    }

    /**
     * Moves my read position forward to $up_to_id (never back, never past
     * the conversation's newest message) and clears my bells for it.
     */
    public function mark_read(int $conversation_id, int $up_to_id): void
    {
        $me   = $this->access->me();
        $conv = $this->readable($conversation_id);
        if ($conv === null) {
            return;
        }

        $newest = $this->core->db->select(
            'SELECT MAX(chat_messages_id) AS n FROM chat_messages WHERE conversation_id = :c',
            ['c' => $conversation_id],
            true
        );
        $up_to = max(0, min($up_to_id, (int) ($newest['n'] ?? 0)));

        $row = $this->my_row($conversation_id, $me);
        if ($row === null) {
            // no row yet: a room counted as read up to its newest top-level message
            $this->add_member($conversation_id, $me, 'member', max($up_to, (int) $conv['last_message_id']));
        } elseif ($up_to > (int) $row['last_read_id']) {
            $this->core->db->update(
                'UPDATE chat_members SET last_read_id = :r WHERE chat_members_id = :id',
                ['r' => $up_to, 'id' => (int) $row['chat_members_id']]
            );
        }

        $this->bells()->mark_notifications_read(null, Notifier::token($conversation_id, $me));
    }

    /** @return array{ok:bool, message?:string} */
    public function leave(int $conversation_id): array
    {
        $me   = $this->access->me();
        $conv = $this->readable($conversation_id);
        if ($conv === null) {
            return ['ok' => false, 'message' => Access::NOT_THERE];
        }

        if ($conv['kind'] === 'room') {
            // hide it, keeping my read position, mute and role
            $row = $this->my_row($conversation_id, $me);
            if ($row === null) {
                $this->add_member($conversation_id, $me, 'member', (int) $conv['last_message_id'], false, true);
            } else {
                $this->core->db->update(
                    'UPDATE chat_members SET hidden = 1 WHERE chat_members_id = :id',
                    ['id' => (int) $row['chat_members_id']]
                );
            }

            return ['ok' => true];
        }

        if ($this->access->member($conversation_id, $me) === null) {
            return ['ok' => false, 'message' => "You're not in this conversation"];
        }

        $this->core->db->update(
            'UPDATE chat_members SET removed_at = :now WHERE conversation_id = :c AND user_id = :me',
            ['now' => self::now(), 'c' => $conversation_id, 'me' => $me]
        );

        return ['ok' => true];
    }

    /**
     * Back into a room I left: on my list again, read up to its newest
     * message.
     *
     * @return array{ok:bool, message?:string}
     */
    public function rejoin(int $conversation_id): array
    {
        $me   = $this->access->me();
        $conv = $this->readable($conversation_id);
        if ($conv === null || $conv['kind'] !== 'room') {
            return ['ok' => false, 'message' => Access::NOT_THERE];
        }

        $last = (int) $conv['last_message_id'];
        $row  = $this->my_row($conversation_id, $me);
        if ($row === null) {
            $this->add_member($conversation_id, $me, 'member', $last);
        } else {
            $this->core->db->update(
                'UPDATE chat_members SET hidden = 0, last_read_id = :r WHERE chat_members_id = :id',
                ['r' => max($last, (int) $row['last_read_id']), 'id' => (int) $row['chat_members_id']]
            );
        }

        return ['ok' => true];
    }

    /**
     * Rooms I can read but have left ("More rooms"), by name.
     *
     * @return list<array> conversation rows
     */
    public function browse_rooms(): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return [];
        }

        $rows = $this->core->db->select(
            "SELECT c.* FROM chat_conversations c
             JOIN chat_members m ON m.conversation_id = c.chat_conversations_id
             WHERE m.user_id = :me AND m.hidden = 1 AND m.removed_at IS NULL
               AND c.kind = 'room' AND c.deleted = 0
             ORDER BY c.name",
            ['me' => $me]
        ) ?: [];

        return array_values(array_filter($rows, fn(array $row): bool => $this->access->can_read($row)));
    }

    public function set_muted(int $conversation_id, bool $muted): void
    {
        $me   = $this->access->me();
        $conv = $this->readable($conversation_id);
        if ($conv === null) {
            return;
        }

        $row = $this->my_row($conversation_id, $me);
        if ($row === null) {
            // a room never opened counts as read, so the row made here starts
            // at its newest message — never at 0, which would light up every
            // message the room has ever had as unread
            $this->add_member($conversation_id, $me, 'member', (int) $conv['last_message_id'], $muted);

            return;
        }

        $this->core->db->update(
            'UPDATE chat_members SET muted = :m WHERE chat_members_id = :id',
            ['m' => $muted ? 1 : 0, 'id' => (int) $row['chat_members_id']]
        );
    }

    /** @return list<int> live members' user ids, for someone who can read the conversation */
    public function members(int $conversation_id): array
    {
        if ($this->readable($conversation_id) === null) {
            return [];
        }

        $rows = $this->core->db->select(
            'SELECT user_id FROM chat_members WHERE conversation_id = :c AND removed_at IS NULL ORDER BY chat_members_id',
            ['c' => $conversation_id]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    /**
     * Unread per conversation in one grouped count: top-level messages from
     * other people after my read position (or, with no row of mine, after
     * the conversation's last_message_id), deleted ones left out.
     *
     * @return array<int,int> conversation id => count, only those above 0
     */
    private function unread_counts(string $in, array $params, int $me): array
    {
        $rows = $this->core->db->select(
            "SELECT msg.conversation_id, COUNT(*) AS n
             FROM chat_messages msg
             JOIN chat_conversations c ON c.chat_conversations_id = msg.conversation_id
             LEFT JOIN chat_members m
               ON m.conversation_id = msg.conversation_id AND m.user_id = :me AND m.removed_at IS NULL
             WHERE msg.conversation_id IN ($in)
               AND msg.parent_id = 0 AND msg.user_id != :me2 AND msg.deleted_at IS NULL
               AND msg.chat_messages_id > COALESCE(m.last_read_id, c.last_message_id)
             GROUP BY msg.conversation_id",
            $params + ['me' => $me, 'me2' => $me]
        ) ?: [];

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['conversation_id']] = (int) $row['n'];
        }

        return $counts;
    }

    private function existing_dm(int $me, int $other): ?int
    {
        $row = $this->core->db->select(
            "SELECT c.chat_conversations_id AS id
             FROM chat_conversations c
             JOIN chat_members a ON a.conversation_id = c.chat_conversations_id AND a.user_id = :me
             JOIN chat_members b ON b.conversation_id = c.chat_conversations_id AND b.user_id = :other
             WHERE c.kind = 'dm' AND c.deleted = 0
             ORDER BY c.chat_conversations_id
             LIMIT 1",
            ['me' => $me, 'other' => $other],
            true
        );

        return (is_array($row) && isset($row['id'])) ? (int) $row['id'] : null;
    }

    /** My row whether or not it is live, since (conversation_id, user_id) is unique. */
    private function my_row(int $conversation_id, int $me): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_members WHERE conversation_id = :c AND user_id = :me LIMIT 1',
            ['c' => $conversation_id, 'me' => $me],
            true
        );

        return (is_array($row) && $row !== []) ? $row : null;
    }

    private function add_member(int $conversation_id, int $user_id, string $role, int $last_read_id = 0, bool $muted = false, bool $hidden = false): bool
    {
        return (bool) $this->core->db->insert(
            'INSERT INTO chat_members (conversation_id, user_id, role, last_read_id, muted, hidden, joined_at)
             VALUES (:c, :u, :role, :r, :m, :h, :now)',
            ['c' => $conversation_id, 'u' => $user_id, 'role' => $role, 'r' => $last_read_id,
             'm' => $muted ? 1 : 0, 'h' => $hidden ? 1 : 0, 'now' => self::now()]
        );
    }

    /** The conversation, when I am signed in and can read it; otherwise null (missing or not mine alike). */
    private function readable(int $conversation_id): ?array
    {
        if ($this->access->me() === 0) {
            return null;
        }

        $conv = $this->access->conversation($conversation_id);

        return ($conv !== null && $this->access->can_read($conv)) ? $conv : null;
    }

    /** "Water Quality!" -> "water-quality", then -2, -3 ... until no row holds it. */
    private function unique_slug(string $name): string
    {
        $base = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
        $base = substr($base, 0, self::MAX_SLUG - 4);
        if ($base === '') {
            $base = 'room';
        }

        $slug = $base;
        for ($n = 2; $this->slug_taken($slug); $n++) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    private function slug_taken(string $slug): bool
    {
        $row = $this->core->db->select(
            'SELECT 1 AS x FROM chat_conversations WHERE slug = :s LIMIT 1',
            ['s' => $slug],
            true
        );

        return is_array($row) && $row !== [];
    }

    /** [3, '7', 0, 7] -> "3,7" */
    private static function role_list(array $roles): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $roles), static fn(int $id): bool => $id > 0)));

        return implode(',', $ids);
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function bells(): CoreNotifications
    {
        return $this->bells ??= new CoreNotifications($this->core, [], [], $this->core->session);
    }
}
