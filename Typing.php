<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\Presence;

/**
 * "Ada is typing…" (1.2.0), carried by the poll rather than a request of
 * its own: while someone's composer holds fresh text, their next poll says
 * `typing` (main or thread), and mark() stamps one chat_typing row for them
 * in that conversation. Every reader's poll asks who() for the others
 * stamped within the freshness window. A mark lapses by itself, so a tab
 * that closes mid-sentence stops showing after the window; stop() — a poll
 * saying the composer was emptied, a sent message, "Appear offline" —
 * clears it at once.
 *
 * **Someone who appears offline never shows as typing**: mark() writes
 * nothing for them, and who() leaves out anyone hidden in core_presence
 * while the site has who's online on (a mark left from before they hid).
 * Only someone who may post in the conversation is marked — a muted
 * person, an archived room, a DM partner who left, a block.
 *
 * One row per person per conversation (the primary key), `thread_id` 0 for
 * the main composer or the thread's parent message id, written with
 * REPLACE INTO — one statement, on MySQL and on the tests' SQLite alike.
 * Times are PHP's clock on both sides of the comparison, never the
 * database's.
 */
final class Typing
{
    /** Names one answer gives at most; the page says "Several people" at this many. */
    public const NAMED = 3;

    private Core $core;
    private Access $access;
    private int $fresh_seconds;

    public function __construct(Core $core, Access $access, int $fresh_seconds)
    {
        $this->core          = $core;
        $this->access        = $access;
        $this->fresh_seconds = max(1, $fresh_seconds);
    }

    /**
     * I am typing in $conv (in the thread under $thread_id, 0 for the main
     * composer). Nothing is written for someone signed out, who cannot post
     * there, or who appears offline — and the last of those also clears a
     * mark left from before they chose it.
     */
    public function mark(array $conv, int $thread_id): void
    {
        $me = $this->access->me();
        $id = (int) ($conv['chat_conversations_id'] ?? 0);
        if ($me < 1 || $id < 1 || !$this->access->can_post($conv)) {
            return;
        }
        if (Presence::enabled($this->core) && Presence::is_hidden($this->core, $me)) {
            $this->stop($id);
            return;
        }

        $this->core->db->insert(
            'REPLACE INTO chat_typing (conversation_id, user_id, thread_id, typed_at) VALUES (:c, :u, :t, :at)',
            ['c' => $id, 'u' => $me, 't' => max(0, $thread_id), 'at' => date('Y-m-d H:i:s')]
        );
    }

    /** I stopped typing in conversation $conversation_id (or everywhere, for 0). */
    public function stop(int $conversation_id = 0): void
    {
        $me = $this->access->me();
        if ($me < 1) {
            return;
        }
        if ($conversation_id > 0) {
            $this->core->db->delete(
                'DELETE FROM chat_typing WHERE conversation_id = :c AND user_id = :u',
                ['c' => $conversation_id, 'u' => $me]
            );
        } else {
            $this->core->db->delete('DELETE FROM chat_typing WHERE user_id = :u', ['u' => $me]);
        }
    }

    /**
     * Who else is typing in $conversation_id's main composer ($thread_id 0)
     * or in one thread, in a stable order (by user id, so names do not swap
     * places poll to poll): names only, at most NAMED.
     * The caller has already checked I can read the conversation. Never me,
     * never a closed account, never anyone appearing offline.
     *
     * @return list<string>
     */
    public function who(int $conversation_id, int $thread_id = 0): array
    {
        $me = $this->access->me();
        if ($me < 1 || $conversation_id < 1) {
            return [];
        }

        $hidden = Presence::enabled($this->core)
            ? ' AND NOT EXISTS (SELECT 1 FROM core_presence p WHERE p.user_id = t.user_id AND p.hidden = 1)'
            : '';

        $rows = $this->core->db->select(
            'SELECT t.user_id, u.user_first, u.user_last
             FROM chat_typing t
             JOIN user_registry r ON r.user_id = t.user_id
             LEFT JOIN users u ON u.user_id = t.user_id
             WHERE t.conversation_id = :c AND t.thread_id = :t AND t.user_id != :me
               AND t.typed_at >= :since AND r.active = 1 AND r.deleted = 0' . $hidden . '
             ORDER BY t.user_id
             LIMIT ' . self::NAMED,
            [
                'c'     => $conversation_id,
                't'     => max(0, $thread_id),
                'me'    => $me,
                'since' => date('Y-m-d H:i:s', time() - $this->fresh_seconds),
            ]
        ) ?: [];

        return array_map(static function (array $row): string {
            $name = trim(((string) ($row['user_first'] ?? '')) . ' ' . ((string) ($row['user_last'] ?? '')));

            return $name !== '' ? $name : Presenter::NOBODY;
        }, $rows);
    }
}
