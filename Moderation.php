<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;

/**
 * Blocking another person (Stage 2's first piece of moderation; reports and
 * mutes arrive in later tasks and add to this class rather than Access,
 * Messages or Conversations).
 *
 * A block is one row in chat_blocks, read everywhere through Access:
 * is_blocked_between() refuses a DM send both ways (Access::can_post()),
 * may_dm() refuses starting a new one, and Notifier::blocker_ids() stops the
 * blocked person's messages ringing the blocker — nothing here duplicates
 * that; this class only writes and lists the rows.
 */
final class Moderation
{
    private Core $core;
    private Access $access;

    public function __construct(Core $core, Access $access)
    {
        $this->core   = $core;
        $this->access = $access;
    }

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
            ['u' => $me, 'b' => $other, 'now' => date('Y-m-d H:i:s')]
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
}
