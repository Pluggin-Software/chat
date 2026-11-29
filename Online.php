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
 * It starts from who is online now (Presence::online_ids(), small in
 * practice, however many accounts the site has) and keeps only the people
 * I may see: my live DM and group partners, or anyone the DM rule lets me
 * message (everyone for `anyone`; for `shared`, people who can read a room
 * I can read — Access::may_dm()'s rule, asked for the whole online set at
 * once), never anyone blocked either way, never me. Capped at
 * CANDIDATE_LIMIT after that filtering, cut in a stable order (partners,
 * then newest last_seen, then user id). A group partner the DM rule would
 * not let me start a conversation with is still listed, with can_dm false:
 * a green dot where I already see them, never an Online now name, which
 * would open a DM that ajax_start refuses.
 *
 * Its cost is fixed however many accounts or online people there are (the
 * poll asks every few seconds): online_ids, blocks, partners,
 * Access::readable_rooms() (two queries) and the room sharers among the
 * online, then the names with last_seen — one query each, fewer when
 * nobody is online.
 * Memoized per request.
 */
final class Online
{
    /** The most people one answer lists. */
    public const CANDIDATE_LIMIT = 50;

    private Core $core;
    private Access $access;

    /** @var ?array<int,array{partner:bool,can_dm:bool}> */
    private ?array $candidates = null;

    /** @var ?list<array{id:int,name:string,can_dm:bool}> */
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
     * The people online now whom I may see, by name: [] when presence is
     * off, nobody is signed in, or nobody I may see is online. `can_dm`
     * says whether I may start (or reopen) a DM with them — what Online
     * now lists; a group-only partner the DM rule refuses is false, and is
     * shown only as a dot where they already appear.
     *
     * Capped at CANDIDATE_LIMIT, the cut made in a stable order: partners
     * first, then the most recently seen, then by user id — so the same
     * people stay listed from one poll to the next.
     *
     * @return list<array{id:int,name:string,can_dm:bool}>
     */
    public function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }
        if ($this->access->me() < 1 || !$this->enabled()) {
            return $this->people = [];
        }

        $visible = $this->visible();
        if ($visible === []) {
            return $this->people = [];
        }

        // names and last_seen in one query, for the stable cut below
        $params = [];
        $marks  = [];
        foreach (array_keys($visible) as $i => $id) {
            $marks[] = ':v' . $i;
            $params['v' . $i] = (int) $id;
        }
        $rows = [];
        foreach ($this->core->db->select(
            'SELECT p.user_id, p.last_seen, u.user_first, u.user_last
             FROM core_presence p
             LEFT JOIN users u ON u.user_id = p.user_id
             WHERE p.user_id IN (' . implode(', ', $marks) . ')',
            $params
        ) ?: [] as $row) {
            $rows[(int) $row['user_id']] = $row;
        }

        $people = [];
        foreach ($visible as $id => $flags) {
            $row  = $rows[$id] ?? [];
            $name = trim(((string) ($row['user_first'] ?? '')) . ' ' . ((string) ($row['user_last'] ?? '')));
            $people[] = [
                'id'        => $id,
                'name'      => $name !== '' ? $name : Presenter::NOBODY,
                'can_dm'    => $flags['can_dm'],
                'partner'   => $flags['partner'],
                'last_seen' => (string) ($row['last_seen'] ?? ''),
            ];
        }

        usort($people, static fn(array $a, array $b): int =>
            ($b['partner'] <=> $a['partner']) ?: (strcmp($b['last_seen'], $a['last_seen']) ?: $a['id'] <=> $b['id']));
        $people = array_slice($people, 0, self::CANDIDATE_LIMIT);
        usort($people, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        return $this->people = array_map(
            static fn(array $p): array => ['id' => $p['id'], 'name' => $p['name'], 'can_dm' => $p['can_dm']],
            $people
        );
    }

    /**
     * Everyone online now (Presence::online_ids(), hidden people and closed
     * accounts already gone) whom I may see — a live DM or group partner, or
     * someone the DM rule lets me message — neither of us having blocked the
     * other, never me. `can_dm` is Access::may_dm()'s answer for each, asked
     * for the whole set at once: the DM rule (blocks and closed accounts are
     * already out).
     *
     * @return array<int,array{partner:bool,can_dm:bool}>
     */
    private function visible(): array
    {
        if ($this->candidates !== null) {
            return $this->candidates;
        }

        $me = $this->access->me();
        if ($me < 1) {
            return $this->candidates = [];
        }

        $online = array_values(array_filter(
            Presence::online_ids($this->core),
            static fn(int $id): bool => $id !== $me
        ));
        if ($online === []) {
            return $this->candidates = [];
        }

        $blocked = $this->blocked_either_way($me);
        $online  = array_values(array_filter($online, static fn(int $id): bool => !isset($blocked[$id])));
        if ($online === []) {
            return $this->candidates = [];
        }

        $partners = array_flip($this->partners($me));
        $ruled    = Settings::get($this->core, 'chat_dm_rule') === 'anyone'
            ? array_flip($online)
            // the whole online set, partners too: the query is asked the same
            // way every time, so its cost never depends on who is a partner
            : array_flip($this->room_sharers($me, $online));

        $out = [];
        foreach ($online as $id) {
            $partner = isset($partners[$id]);
            $can_dm  = isset($ruled[$id]);
            if ($partner || $can_dm) {
                $out[$id] = ['partner' => $partner, 'can_dm' => $can_dm];
            }
        }

        return $this->candidates = $out;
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

    /**
     * The `shared` rule for a set of people at once ($among, the online
     * ones): an active account that can
     * read some room I can read and was never removed from it — an open
     * room by anyone, a role room by a holder of one of its roles (or a
     * Super User, whom is_allowed() lets through any list). The same answer
     * Access::shares_a_readable_room_with() gives one person at a time.
     *
     * @return list<int>
     */
    private function room_sharers(int $me, array $among): array
    {
        if ($among === []) {
            return [];
        }
        $rooms = $this->access->readable_rooms();
        if ($rooms === []) {
            return [];
        }

        $params = ['me' => $me];
        $people = [];
        foreach (array_values($among) as $i => $id) {
            $people[] = ':u' . $i;
            $params['u' . $i] = (int) $id;
        }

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
               AND r.user_id IN (' . implode(', ', $people) . ')
               AND NOT EXISTS (SELECT 1 FROM chat_members x
                               WHERE x.conversation_id = c.chat_conversations_id
                                 AND x.user_id = r.user_id AND x.removed_at IS NOT NULL)
               AND (' . implode(' OR ', $reads) . ')
             ORDER BY r.user_id',
            $params
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }
}
