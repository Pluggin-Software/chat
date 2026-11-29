<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\Presence;
use estuaries\Settings;

/**
 * Who's online (1.1.0), as Chat shows it: core's estuaries\Presence narrowed
 * to the people I could see presence for.
 *
 * **Chat stamps nobody.** Core's bell poll stamps every signed-in page every
 * 30 seconds, well inside Presence::WINDOW, so the 3-second chat poll only
 * reads.
 *
 * The candidates are my DM and group partners, then the people the DM rule
 * lets me message (everyone signed in for `anyone`, people who can read a
 * room I can read for `shared` — Access::may_dm()'s rule, asked for
 * everyone at once), minus anyone blocked either way, capped at
 * CANDIDATE_LIMIT with partners first. A group partner the DM rule would
 * not let me start a conversation with is still listed: I can already see
 * them in that group.
 *
 * Its cost is fixed however many candidates there are (the poll asks every
 * few seconds): Access::readable_rooms() (two queries), the partners, the
 * rule's people, the blocks, then Presence::online_ids() over the lot and
 * the names of whoever is online — one query each. Memoized per request.
 */
final class Online
{
    /** The most people one poll asks Presence about. */
    public const CANDIDATE_LIMIT = 50;

    private Core $core;
    private Access $access;

    /** @var ?list<int> */
    private ?array $candidates = null;

    /** @var ?list<array{id:int,name:string}> */
    private ?array $people = null;

    public function __construct(Core $core, Access $access)
    {
        $this->core   = $core;
        $this->access = $access;
    }

    /** Is the site recording presence at all (core Settings `presence`)? */
    public function enabled(): bool
    {
        return Presence::enabled($this->core);
    }

    /** Have I chosen "Appear offline"? */
    public function me_hidden(): bool
    {
        return $this->enabled() && Presence::is_hidden($this->core, $this->access->me());
    }

    /**
     * The candidates who are online now, by name: [] when presence is off,
     * nobody is signed in, or nobody is online.
     *
     * @return list<array{id:int,name:string}>
     */
    public function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }
        if ($this->access->me() < 1 || !$this->enabled()) {
            return $this->people = [];
        }

        $ids = Presence::online_ids($this->core, $this->candidates());
        if ($ids === []) {
            return $this->people = [];
        }

        $names  = Presenter::lookup_names($this->core, $ids);
        $people = [];
        foreach ($ids as $id) {
            $people[] = ['id' => $id, 'name' => $names[$id] ?? Presenter::NOBODY];
        }
        usort($people, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        return $this->people = $people;
    }

    /**
     * Whom I could see presence for, partners first, capped.
     *
     * @return list<int>
     */
    public function candidates(): array
    {
        if ($this->candidates !== null) {
            return $this->candidates;
        }

        $me = $this->access->me();
        if ($me < 1) {
            return $this->candidates = [];
        }

        $blocked = $this->blocked_either_way($me);
        // the rule's list is read past the cap by however many of it could be dropped
        $partners = $this->partners($me);
        $limit    = self::CANDIDATE_LIMIT + count($blocked) + count($partners);
        $ruled    = Settings::get($this->core, 'chat_dm_rule') === 'anyone'
            ? $this->everyone($me, $limit)
            : $this->room_sharers($me, $limit);

        $out = [];
        foreach (array_merge($partners, $ruled) as $id) {
            if ($id === $me || isset($blocked[$id]) || isset($out[$id])) {
                continue;
            }
            $out[$id] = $id;
            if (count($out) >= self::CANDIDATE_LIMIT) {
                break;
            }
        }

        return $this->candidates = array_values($out);
    }

    /** @return array<int,true> everyone I blocked or who blocked me */
    private function blocked_either_way(int $me): array
    {
        $out = [];
        foreach ($this->core->db->select(
            'SELECT user_id, blocked_user_id FROM chat_blocks WHERE user_id = :me OR blocked_user_id = :me2',
            ['me' => $me, 'me2' => $me]
        ) ?: [] as $row) {
            $other = (int) $row['user_id'] === $me ? (int) $row['blocked_user_id'] : (int) $row['user_id'];
            $out[$other] = true;
        }

        return $out;
    }

    /** @return list<int> everyone still in a live DM or group with me, active accounts only */
    private function partners(int $me): array
    {
        $rows = $this->core->db->select(
            "SELECT DISTINCT o.user_id
             FROM chat_members mine
             JOIN chat_conversations c ON c.chat_conversations_id = mine.conversation_id
             JOIN chat_members o ON o.conversation_id = mine.conversation_id
             JOIN user_registry r ON r.user_id = o.user_id
             WHERE mine.user_id = :me AND mine.removed_at IS NULL
               AND c.kind != 'room' AND c.deleted = 0
               AND o.user_id != :me2 AND o.removed_at IS NULL
               AND r.active = 1 AND r.deleted = 0
             ORDER BY o.user_id",
            ['me' => $me, 'me2' => $me]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    /** @return list<int> the `anyone` rule: every active account but mine */
    private function everyone(int $me, int $limit): array
    {
        $rows = $this->core->db->select(
            'SELECT user_id FROM user_registry
             WHERE active = 1 AND deleted = 0 AND user_id != :me
             ORDER BY user_id LIMIT ' . (int) $limit,
            ['me' => $me]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    /**
     * The `shared` rule for everyone at once: an active account that can
     * read some room I can read and was never removed from it — an open
     * room by anyone, a role room by a holder of one of its roles (or a
     * Super User, whom is_allowed() lets through any list). The same answer
     * Access::shares_a_readable_room_with() gives one person at a time.
     *
     * @return list<int>
     */
    private function room_sharers(int $me, int $limit): array
    {
        $rooms = $this->access->readable_rooms();
        if ($rooms === []) {
            return [];
        }

        $params   = ['me' => $me];
        $in       = [];
        $open     = [];
        $by_roles = [];
        $n        = 0;
        foreach ($rooms as $room => $roles) {
            $in[] = ':c' . $n;
            $params['c' . $n] = (int) $room;

            $roles = array_values(array_filter(array_map('intval', $roles), static fn(int $r): bool => $r > 0));
            if ($roles === []) {
                // its own name: MySQL's native prepares refuse one placeholder used twice
                $open[] = ':o' . $n;
                $params['o' . $n] = (int) $room;
            } else {
                $marks = [':s1_' . $n];
                $params['s1_' . $n] = 1;
                foreach ($roles as $i => $role) {
                    $marks[] = ':r' . $n . '_' . $i;
                    $params['r' . $n . '_' . $i] = $role;
                }
                $by_roles[] = '(c.chat_conversations_id = :k' . $n . ' AND l.user_roles_id IN (' . implode(', ', $marks) . '))';
                $params['k' . $n] = (int) $room;
            }
            $n++;
        }

        $reads = [];
        if ($open !== []) {
            $reads[] = 'c.chat_conversations_id IN (' . implode(', ', $open) . ')';
        }
        if ($by_roles !== []) {
            $reads[] = 'EXISTS (SELECT 1 FROM user_roles_lu l WHERE l.user_id = r.user_id AND (' . implode(' OR ', $by_roles) . '))';
        }

        $rows = $this->core->db->select(
            'SELECT DISTINCT r.user_id
             FROM user_registry r
             JOIN chat_conversations c ON c.chat_conversations_id IN (' . implode(', ', $in) . ')
             WHERE r.active = 1 AND r.deleted = 0 AND r.user_id != :me
               AND NOT EXISTS (SELECT 1 FROM chat_members x
                               WHERE x.conversation_id = c.chat_conversations_id
                                 AND x.user_id = r.user_id AND x.removed_at IS NOT NULL)
               AND (' . implode(' OR ', $reads) . ')
             ORDER BY r.user_id LIMIT ' . (int) $limit,
            $params
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }
}
