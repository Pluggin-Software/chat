<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\Guest;
use estuaries\Settings;

/**
 * Every rule about who may read, post, moderate and message whom. Every
 * Chat endpoint built in a later task calls this instead of re-deriving a
 * rule, so the method names and signatures here are the contract the rest
 * of the module is built against.
 *
 * Holds no state across requests — a fresh instance is built with the
 * request's own Core (and its bound-by-reference session) and the resolved
 * `[Chat] Admin` / `[Chat] Room Creator` role ids.
 *
 * Conversation kinds:
 *   - 'room'  readable by anyone whose roles satisfy read_roles (empty means
 *     any signed-in user), unless an explicit chat_members row removed them
 *     — a Chat Admin always reads a room. Postable the same way through
 *     post_roles, or by whoever moderates the room.
 *   - 'dm' / 'group'  readable and postable only through a live (not
 *     removed) chat_members row; a Chat Admin gets no special access to the
 *     content of either.
 */
final class Access
{
    /**
     * What every refusal says about a conversation the asker cannot read,
     * the same as for one that does not exist, so a refusal never confirms
     * that a private conversation is there.
     */
    public const NOT_THERE = "That conversation isn't there any more";

    private Core $core;

    /** '[Chat] Admin' => id, '[Chat] Room Creator' => id. */
    private array $chat_roles;

    public function __construct(Core $core, array $chat_roles)
    {
        $this->core       = $core;
        $this->chat_roles = $chat_roles;
    }

    /** The session's user_id, or 0 when nobody is signed in (a Guest with no account included). */
    public function me(): int
    {
        $uid = (int) ($this->core->session['user']['user_id'] ?? 0);

        if ($uid === 0 && Guest::is_active()) {
            // A guest session carries no user_id of its own — explicit, even
            // though the fallback above already lands on 0.
            return 0;
        }

        return $uid;
    }

    /** @return list<int> */
    public function my_roles(): array
    {
        $roles = (array) ($this->core->session['user_roles'] ?? []);

        return array_values(array_map('intval', $roles));
    }

    public function is_chat_admin(): bool
    {
        $admin_role_id = (int) ($this->chat_roles['[Chat] Admin'] ?? 0);

        return Authentication::is_allowed($this->my_roles(), [1, 2, $admin_role_id]);
    }

    public function may_create_rooms(): bool
    {
        if ($this->is_chat_admin()) {
            return true;
        }

        $creator_role_id = (int) ($this->chat_roles['[Chat] Room Creator'] ?? 0);

        return Authentication::is_allowed($this->my_roles(), [$creator_role_id]);
    }

    public function is_super_user(): bool
    {
        return in_array(1, $this->my_roles(), true);
    }

    /** A live (not deleted) conversation row, or null. */
    public function conversation(int $id): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_conversations WHERE chat_conversations_id = :id AND deleted = 0',
            ['id' => $id],
            true
        );

        return (is_array($row) && $row !== []) ? $row : null;
    }

    /** A live (not removed) membership row, or null. */
    public function member(int $conversation_id, int $user_id): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_members
             WHERE conversation_id = :c AND user_id = :u AND removed_at IS NULL
             ORDER BY chat_members_id DESC',
            ['c' => $conversation_id, 'u' => $user_id],
            true
        );

        return (is_array($row) && $row !== []) ? $row : null;
    }

    public function can_read(array $conv): bool
    {
        $kind = (string) ($conv['kind'] ?? '');
        $id   = (int) ($conv['chat_conversations_id'] ?? 0);

        if ($kind === 'room') {
            if ($this->is_chat_admin()) {
                return true;
            }

            if ($this->was_removed($id, $this->me())) {
                return false;
            }

            return $this->visible_by_roles((string) ($conv['read_roles'] ?? ''));
        }

        // dm / group: only a live membership row opens it, admin or not.
        return $this->member($id, $this->me()) !== null;
    }

    /**
     * can_read() for someone other than me: whether $user_id (an active
     * account) can read $conv. Used to filter @mentions and bells to people
     * who could open the conversation they are pointed at.
     */
    public function user_can_read(array $conv, int $user_id): bool
    {
        if ($user_id <= 0 || !$this->is_other_user_active($user_id)) {
            return false;
        }

        $id = (int) ($conv['chat_conversations_id'] ?? 0);

        if ((string) ($conv['kind'] ?? '') !== 'room') {
            return $this->member($id, $user_id) !== null;
        }

        $roles         = $this->roles_for($user_id);
        $admin_role_id = (int) ($this->chat_roles['[Chat] Admin'] ?? 0);

        if (Authentication::is_allowed($roles, [1, 2, $admin_role_id])) {
            return true;
        }

        if ($this->was_removed($id, $user_id)) {
            return false;
        }

        $read_roles = (string) ($conv['read_roles'] ?? '');

        return $read_roles === '' || Authentication::visible_to($roles, $this->parse_roles($read_roles));
    }

    public function can_post(array $conv): bool
    {
        if (!$this->can_read($conv)) {
            return false;
        }

        if (($conv['archived_at'] ?? null) !== null) {
            return false;
        }

        if ($this->is_muted($this->me())) {
            return false;
        }

        $kind = (string) ($conv['kind'] ?? '');
        $id   = (int) ($conv['chat_conversations_id'] ?? 0);

        if ($kind === 'room') {
            $role_ok = $this->visible_by_roles((string) ($conv['post_roles'] ?? ''));

            return $role_ok || $this->can_moderate($conv);
        }

        if ($kind === 'dm') {
            // a DM whose other person left (or was removed) takes no more
            // messages until one of them starts it again
            $other = $this->other_member_id($id, $this->me());

            return $other !== null && !$this->is_blocked_between($this->me(), $other);
        }

        // group: membership already proved by can_read(); no per-pair block check.
        return true;
    }

    /**
     * Why can_post() said no to someone who can read $conv, in the words a
     * composer (or any other write path refused by the same rule) shows.
     * The caller is expected to have already checked can_read() and
     * can_post(); this only explains the latter's "no".
     */
    public function why_not_post(array $conv): string
    {
        if ($this->is_muted($this->me())) {
            return "You've been muted";
        }
        if (($conv['kind'] ?? '') === 'dm' && ($conv['archived_at'] ?? null) === null) {
            return $this->dm_partner_left($conv)
                ? 'This person left the conversation.'
                : "You can't message this person";
        }

        return "You can't post in this room";
    }

    /** A DM whose other person is no longer in it (they left, or were removed). */
    public function dm_partner_left(array $conv): bool
    {
        if ((string) ($conv['kind'] ?? '') !== 'dm') {
            return false;
        }

        return $this->other_member_id((int) ($conv['chat_conversations_id'] ?? 0), $this->me()) === null;
    }

    /**
     * Chat admin, or a member whose own role is 'admin' — rooms (its
     * creator, or anyone a room admin promotes) and groups (whoever started
     * it, Conversations::start_direct()'s only 'admin' row for a group).
     * A dm has no member role at all, so only a chat admin moderates one.
     */
    public function can_moderate(array $conv): bool
    {
        if ($this->is_chat_admin()) {
            return true;
        }

        $kind = (string) ($conv['kind'] ?? '');
        if ($kind !== 'room' && $kind !== 'group') {
            return false;
        }

        $member = $this->member((int) ($conv['chat_conversations_id'] ?? 0), $this->me());

        return $member !== null && ($member['role'] ?? '') === 'admin';
    }

    /** The resolved id of the '[Chat] Admin' role, 0 if unresolved. */
    public function chat_admin_role_id(): int
    {
        return (int) ($this->chat_roles['[Chat] Admin'] ?? 0);
    }

    public function is_blocked_between(int $a, int $b): bool
    {
        $row = $this->core->db->select(
            'SELECT 1 AS x FROM chat_blocks
             WHERE (user_id = :a AND blocked_user_id = :b)
                OR (user_id = :b AND blocked_user_id = :a)',
            ['a' => $a, 'b' => $b],
            true
        );

        return is_array($row) && $row !== [];
    }

    public function is_muted(int $user_id): bool
    {
        $row = $this->core->db->select(
            'SELECT 1 AS x FROM chat_mutes
             WHERE user_id = :u AND lifted_at IS NULL AND (until IS NULL OR until > :now)',
            ['u' => $user_id, 'now' => date('Y-m-d H:i:s')],
            true
        );

        return is_array($row) && $row !== [];
    }

    /** DM rule + blocks + the other account being active. */
    public function may_dm(int $other_user_id): bool
    {
        $me = $this->me();

        if ($me === 0 || $other_user_id === $me) {
            return false;
        }

        if (!$this->is_other_user_active($other_user_id)) {
            return false;
        }

        if ($this->is_blocked_between($me, $other_user_id)) {
            return false;
        }

        if (Settings::get($this->core, 'chat_dm_rule') === 'anyone') {
            return true;
        }

        // Default rule: 'shared' — there must be a room both can read.
        return $this->shares_a_readable_room_with($other_user_id);
    }

    /** @return list<int> ids of conversations I can read: rooms by role, plus my live dm/group memberships. */
    public function readable_ids(): array
    {
        $me = $this->me();
        if ($me === 0) {
            return [];
        }

        $ids = array_keys($this->readable_rooms());

        foreach ($this->core->db->select(
            "SELECT c.chat_conversations_id AS id
             FROM chat_members m
             JOIN chat_conversations c ON c.chat_conversations_id = m.conversation_id
             WHERE m.user_id = :u AND m.removed_at IS NULL AND c.kind != 'room' AND c.deleted = 0",
            ['u' => $me]
        ) ?: [] as $row) {
            $ids[] = (int) $row['id'];
        }

        return array_values(array_unique($ids));
    }

    /**
     * can_read() for every room at once, in two queries however many rooms
     * there are (the page polls this): the rooms I was removed from, then
     * every live room kept by its read roles.
     *
     * @return array<int,list<int>> room id => its read roles ([] = anyone signed in)
     */
    public function readable_rooms(): array
    {
        $me = $this->me();
        if ($me === 0) {
            return [];
        }

        $admin   = $this->is_chat_admin();
        $removed = [];
        if (!$admin) {
            foreach ($this->core->db->select(
                'SELECT conversation_id FROM chat_members WHERE user_id = :u AND removed_at IS NOT NULL',
                ['u' => $me]
            ) ?: [] as $row) {
                $removed[(int) $row['conversation_id']] = true;
            }
        }

        $rooms = [];
        foreach ($this->core->db->select(
            "SELECT chat_conversations_id, read_roles FROM chat_conversations WHERE kind = 'room' AND deleted = 0"
        ) ?: [] as $room) {
            $id    = (int) $room['chat_conversations_id'];
            $roles = (string) ($room['read_roles'] ?? '');
            if ($admin || (!isset($removed[$id]) && $this->visible_by_roles($roles))) {
                $rooms[$id] = $this->parse_roles($roles);
            }
        }

        return $rooms;
    }

    /** Empty roles means any signed-in user; otherwise the ordinary visible_to() rule. */
    private function visible_by_roles(string $roles): bool
    {
        if ($roles === '') {
            return $this->me() !== 0;
        }

        return Authentication::visible_to($this->my_roles(), $this->parse_roles($roles));
    }

    /** Comma-separated role ids -> int[], blanks and zeros dropped. */
    private function parse_roles(string $roles): array
    {
        $ids = [];

        foreach (explode(',', $roles) as $part) {
            $id = (int) trim($part);
            if ($id !== 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function was_removed(int $conversation_id, int $user_id): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $row = $this->core->db->select(
            'SELECT 1 AS x FROM chat_members WHERE conversation_id = :c AND user_id = :u AND removed_at IS NOT NULL',
            ['c' => $conversation_id, 'u' => $user_id],
            true
        );

        return is_array($row) && $row !== [];
    }

    /** The other side of a DM, or null if this user has no live partner (degenerate / not set up yet). */
    private function other_member_id(int $conversation_id, int $user_id): ?int
    {
        $row = $this->core->db->select(
            'SELECT user_id FROM chat_members WHERE conversation_id = :c AND user_id != :u AND removed_at IS NULL',
            ['c' => $conversation_id, 'u' => $user_id],
            true
        );

        return (is_array($row) && $row !== []) ? (int) $row['user_id'] : null;
    }

    private function is_other_user_active(int $user_id): bool
    {
        $row = $this->core->db->select(
            'SELECT active, deleted FROM user_registry WHERE user_id = :id',
            ['id' => $user_id],
            true
        );

        if (!is_array($row) || $row === []) {
            return false;
        }

        return (int) $row['active'] === 1 && (int) $row['deleted'] === 0;
    }

    /**
     * Load every room, keep the ones I can read, and for each check the
     * other user's roles (from user_roles_lu) against the same visible_to
     * rule plus their own not-removed membership. Fine for tens of rooms.
     */
    private function shares_a_readable_room_with(int $other_user_id): bool
    {
        $other_roles = $this->roles_for($other_user_id);

        foreach ($this->core->db->select(
            "SELECT * FROM chat_conversations WHERE kind = 'room' AND deleted = 0"
        ) ?: [] as $room) {
            if (!$this->can_read($room)) {
                continue;
            }

            $id         = (int) $room['chat_conversations_id'];
            $read_roles = (string) ($room['read_roles'] ?? '');

            $other_visible = ($read_roles === '')
                ? true
                : Authentication::visible_to($other_roles, $this->parse_roles($read_roles));

            if ($other_visible && !$this->was_removed($id, $other_user_id)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function roles_for(int $user_id): array
    {
        $rows = $this->core->db->select(
            'SELECT user_roles_id FROM user_roles_lu WHERE user_id = :u',
            ['u' => $user_id]
        ) ?: [];

        return array_map(static fn(array $row): int => (int) $row['user_roles_id'], $rows);
    }
}
