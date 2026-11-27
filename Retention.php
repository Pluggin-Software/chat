<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\Settings;

/**
 * The nightly sweep (config.php's `chat_retention` cron job, daily 03:15):
 * deletes messages older than `chat_retention_days` with everything that
 * hangs off them, and clears files uploaded but never sent.
 *
 * Cron runs with no signed-in user (Cron::dispatch() clears the session
 * before calling a handler), so nothing here goes through Access or asks
 * who may read or post anything — a row is old enough, or it is not, and
 * that is the only question. Every write is direct SQL in batches of
 * BATCH rows, each batch its own transaction, so one long sweep never holds
 * a single lock for the whole run.
 *
 * A thread parent (parent_id = 0) past the cutoff takes every one of its
 * replies with it, however new they are — a thread is removed as a whole.
 * A reply can only be old enough to purge on its own when its parent is
 * NOT (ordinarily impossible, since a parent is always at least as old as
 * its oldest reply, but defended anyway): that reply is purged alone, and
 * its parent's reply_count and last_reply_at are recomputed by
 * Messages::recount_thread() — the same method, and the same transaction
 * shape, Messages::perform_delete() uses for a live reply removed one at a
 * time, so the two never drift apart. A conversation whose last_message_id
 * was just purged gets it recomputed to the newest surviving top-level
 * message, or 0 when none is left.
 *
 * Attachments go through Attachments::delete_for_message(), which already
 * asks no question about who is deleting them — files first, then the row,
 * same as everywhere else that method is used. chat_reports rows on a
 * purged message go with it, and every bell any of those reports ever rang
 * (Moderation's token is `chat_report_{report_id}_u{recipient_id}`) is
 * cleared by finding the tokens that actually exist for that report,
 * rather than re-deriving who the recipients were.
 *
 * EVERY BATCH MUST MAKE PROGRESS. DB::delete()/update() answer whether the
 * statement EXECUTED, never whether a row actually matched (CLAUDE.md), so
 * trusting that alone would let a persistent failure (a locked table, a
 * stale connection, anything that makes the write a no-op while still
 * "succeeding") re-select the exact same ids forever. confirm_progress()
 * re-reads the batch's own ids after every purge and throws the moment a
 * whole batch left them all in place; MAX_BATCHES is a hard backstop on
 * top of that for a failure confirm_progress() itself does not catch.
 * Either throw reaches cron_retention() uncaught, and Cron::run_one()
 * records the run as failed rather than the pass looking merely slow.
 */
final class Retention
{
    /** Messages (plus whatever their own batch pulls in) handled per transaction. */
    public const BATCH = 500;

    /** A hard stop on the sweep loop, so a bug elsewhere cannot spin forever. */
    public const MAX_BATCHES = 10000;

    /** Attachments::delete_unsent_older_than()'s own sweep, every night regardless of the setting. */
    public const UPLOAD_ORPHAN_SECONDS = 86400;

    private Core $core;
    private Attachments $attachments;
    private Messages $messages;
    private ?CoreNotifications $bells;

    public function __construct(Core $core, Attachments $attachments, Messages $messages, ?CoreNotifications $bells = null)
    {
        $this->core        = $core;
        $this->attachments = $attachments;
        $this->messages    = $messages;
        $this->bells       = $bells;
    }

    /** What cron_retention() returns, and the cron log records. */
    public function run(): string
    {
        $removed_unsent = $this->attachments->delete_unsent_older_than(self::UPLOAD_ORPHAN_SECONDS);

        $days = self::retention_days($this->core);
        if ($days === null) {
            return 'Retention is off: messages are kept. Removed ' . $removed_unsent . ' unsent files.';
        }

        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

        [$messages, $files] = $this->sweep($cutoff);

        return "Deleted {$messages} messages and {$files} files; removed {$removed_unsent} unsent files.";
    }

    /**
     * `chat_retention_days` as something to compute a cutoff from: null when
     * blank (forever), otherwise a positive number of days. Manage's own
     * save already keeps the stored value to '' or a digit string between 1
     * and RETENTION_MAX, so this is a defensive re-check, not the rule.
     */
    private static function retention_days(Core $core): ?int
    {
        $raw = Settings::get($core, 'chat_retention_days');
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $days = (int) $raw;

        return $days > 0 ? $days : null;
    }

    /* ---------------------------------------------------------- the sweep */

    /**
     * Repeats until neither query finds anything left to do: every
     * top-level message past the cutoff (with its whole thread) first,
     * then — ordinarily never reached, see the class doc — any reply past
     * the cutoff whose parent is not. Each batch's own ids are confirmed
     * gone before the next query runs, and MAX_BATCHES is a hard backstop
     * on top of that confirmation.
     *
     * @return array{0:int,1:int} messages deleted, files deleted
     */
    private function sweep(string $cutoff): array
    {
        $total_messages = 0;
        $total_files     = 0;

        for ($iteration = 0; $iteration < self::MAX_BATCHES; $iteration++) {
            $parent_ids = $this->fetch_ids(
                'SELECT chat_messages_id FROM chat_messages
                 WHERE parent_id = 0 AND created_at < :cutoff
                 ORDER BY chat_messages_id LIMIT ' . self::BATCH,
                ['cutoff' => $cutoff]
            );

            if ($parent_ids !== []) {
                $all_ids = array_values(array_unique(array_merge($parent_ids, $this->replies_of($parent_ids))));
                [$n, $f] = $this->purge_messages($all_ids, [], $parent_ids);
                $this->confirm_progress($all_ids);

                $total_messages += $n;
                $total_files     += $f;

                continue;
            }

            $reply_rows = $this->core->db->select(
                'SELECT chat_messages_id, parent_id, deleted_at FROM chat_messages
                 WHERE parent_id != 0 AND created_at < :cutoff
                 ORDER BY chat_messages_id LIMIT ' . self::BATCH,
                ['cutoff' => $cutoff]
            ) ?: [];

            if ($reply_rows === []) {
                return [$total_messages, $total_files];
            }

            [$ids, $recompute_parents] = self::split_reply_batch($reply_rows);
            [$n, $f] = $this->purge_messages($ids, $recompute_parents, []);
            $this->confirm_progress($ids);

            $total_messages += $n;
            $total_files     += $f;
        }

        throw new \RuntimeException(
            'Retention stopped after ' . self::MAX_BATCHES . ' batches without finishing a full sweep.'
        );
    }

    /**
     * A batch of replies past the cutoff whose parents are not (see the
     * class doc on how rare this is in practice): the ids to purge, and
     * which of their parents need reply_count/last_reply_at recomputed. A
     * reply already soft-deleted had its parent adjusted when that
     * happened, so only a still-live one asks for the recompute here.
     *
     * @return array{0:list<int>,1:list<int>}
     */
    private static function split_reply_batch(array $rows): array
    {
        $ids               = [];
        $recompute_parents = [];

        foreach ($rows as $row) {
            $ids[] = (int) $row['chat_messages_id'];
            if (($row['deleted_at'] ?? null) === null) {
                $recompute_parents[] = (int) $row['parent_id'];
            }
        }

        return [$ids, $recompute_parents];
    }

    /**
     * Every id this batch just targeted must actually be gone, or the next
     * loop iteration would select the exact same rows and spin forever —
     * see the class doc. Re-reads the table rather than trusting
     * purge_messages()'s own report, since DB::delete()/update() answering
     * true only ever means the statement executed, not that it changed
     * anything.
     */
    private function confirm_progress(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        [$in, $params] = self::in_list($ids, 'g');
        $still = (int) ($this->core->db->select(
            'SELECT COUNT(*) AS n FROM chat_messages WHERE chat_messages_id IN (' . $in . ')',
            $params,
            true
        )['n'] ?? 0);

        if ($still >= count($ids)) {
            throw new \RuntimeException('Retention stopped: ' . count($ids) . ' messages could not be deleted.');
        }
    }

    /** @return list<int> */
    private function replies_of(array $parent_ids): array
    {
        if ($parent_ids === []) {
            return [];
        }

        [$in, $params] = self::in_list($parent_ids, 'p');

        return $this->fetch_ids(
            'SELECT chat_messages_id FROM chat_messages WHERE parent_id IN (' . $in . ')',
            $params
        );
    }

    /**
     * The write itself, for one batch: tokens, mentions, reactions, reports
     * and the message rows, in one transaction; then, outside it (a file
     * cannot be put back by a roll-back, the same reasoning
     * Messages::perform_delete() documents), the attachment files, and the
     * report bells.
     *
     * $reply_parents_to_recompute: a parent whose live reply is being
     * removed on its own — reply_count/last_reply_at recomputed exactly as
     * Messages::perform_delete() does, once per reply removed.
     * $top_level_ids: the parent ids in THIS batch, used only to find which
     * conversations' last_message_id needs recomputing.
     *
     * @return array{0:int,1:int} messages deleted, files deleted
     */
    private function purge_messages(array $message_ids, array $reply_parents_to_recompute, array $top_level_ids): array
    {
        $message_ids = array_values(array_unique(array_map('intval', $message_ids)));
        if ($message_ids === []) {
            return [0, 0];
        }

        $db = $this->core->db;
        [$in, $params] = self::in_list($message_ids, 'm');

        $conversation_ids = [];
        if ($top_level_ids !== []) {
            [$tin, $tparams] = self::in_list($top_level_ids, 't');
            $conversation_ids = array_map(
                static fn(array $r): int => (int) $r['chat_conversations_id'],
                $db->select(
                    'SELECT chat_conversations_id FROM chat_conversations WHERE last_message_id IN (' . $tin . ')',
                    $tparams
                ) ?: []
            );
        }

        $report_ids = array_map(
            static fn(array $r): int => (int) $r['chat_reports_id'],
            $db->select('SELECT chat_reports_id FROM chat_reports WHERE message_id IN (' . $in . ')', $params) ?: []
        );

        $db->begin_transaction();

        $ok = true;
        $ok = $ok && $db->delete('DELETE FROM chat_tokens WHERE message_id IN (' . $in . ')', $params);
        $ok = $ok && $db->delete('DELETE FROM chat_mentions WHERE message_id IN (' . $in . ')', $params);
        $ok = $ok && $db->delete('DELETE FROM chat_reactions WHERE message_id IN (' . $in . ')', $params);
        $ok = $ok && $db->delete('DELETE FROM chat_reports WHERE message_id IN (' . $in . ')', $params);
        $ok = $ok && $db->delete('DELETE FROM chat_messages WHERE chat_messages_id IN (' . $in . ')', $params);

        foreach ($reply_parents_to_recompute as $parent_id) {
            $ok = $ok && $this->messages->recount_thread($parent_id);
        }

        foreach ($conversation_ids as $conversation_id) {
            $max = $db->select(
                'SELECT MAX(chat_messages_id) AS m FROM chat_messages WHERE conversation_id = :c AND parent_id = 0',
                ['c' => $conversation_id],
                true
            );
            $new_last = is_array($max) ? (int) ($max['m'] ?? 0) : 0;

            $ok = $ok && $db->update(
                'UPDATE chat_conversations SET last_message_id = :m WHERE chat_conversations_id = :c',
                ['m' => $new_last, 'c' => $conversation_id]
            );
        }

        if (!$ok) {
            $db->roll_back();

            return [0, 0];
        }

        $db->commit();

        $files = (int) ($db->select(
            'SELECT COUNT(*) AS n FROM chat_attachments WHERE message_id IN (' . $in . ')',
            $params,
            true
        )['n'] ?? 0);

        foreach ($message_ids as $id) {
            $this->attachments->delete_for_message($id);
        }

        $this->clear_report_bells($report_ids);

        return [count($message_ids), $files];
    }

    /**
     * Every bell any of these reports ever rang, found by the token shape
     * Moderation actually writes (`chat_report_{report_id}_u{recipient_id}`)
     * rather than by re-deriving who the recipients were — this runs with
     * no session and no Access, so it has no business recomputing a
     * conversation's moderators.
     */
    private function clear_report_bells(array $report_ids): void
    {
        if ($report_ids === []) {
            return;
        }

        $bells = $this->bells();

        foreach ($report_ids as $report_id) {
            // '_' is a LIKE wildcard (any one character), and the token shape
            // is full of them ('chat_report_42_u7') — escaped with '!' (never
            // a character the token itself contains) so the match is the
            // literal prefix, not "any 16 characters starting with chatXreport".
            $prefix = str_replace('_', '!_', 'chat_report_' . $report_id . '_u');
            $rows   = $this->core->db->select(
                "SELECT token FROM CoreNotifications WHERE token LIKE :pattern ESCAPE '!'",
                ['pattern' => $prefix . '%']
            ) ?: [];

            foreach ($rows as $row) {
                $bells->delete_notification(null, (string) $row['token']);
            }
        }
    }

    /** @return list<int> */
    private function fetch_ids(string $sql, array $params): array
    {
        $rows = $this->core->db->select($sql, $params) ?: [];

        return array_map(static fn(array $r): int => (int) $r['chat_messages_id'], $rows);
    }

    /** @return array{0:string, 1:array<string,int>} "IN (...)" and its values */
    private static function in_list(array $ids, string $prefix): array
    {
        $in     = [];
        $params = [];
        foreach (array_values($ids) as $i => $id) {
            $in[] = ':' . $prefix . $i;
            $params[$prefix . $i] = (int) $id;
        }

        return [implode(', ', $in), $params];
    }

    private function bells(): CoreNotifications
    {
        return $this->bells ??= new CoreNotifications($this->core, [], [], $this->core->session);
    }
}
