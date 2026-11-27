<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\Flood;

/**
 * Sending, history, threads and the change poll.
 *
 * A body is sealed before it is written (Sealer) and indexed as whole-word
 * tokens; nothing in chat_messages or chat_tokens holds the plaintext. Every
 * read goes through Presenter, which opens the body for the person asking.
 */
final class Messages
{
    public const MAX_BODY     = 4000;
    public const PAGE         = 50;
    public const FLOOD_EVENT  = 'chat_send';
    public const FLOOD_LIMIT  = 20;
    public const FLOOD_WINDOW = 60;

    /** The most rows one poll answers with; the client asks again for the rest. */
    public const MAX_CHANGES = 200;

    private Core $core;
    private Access $access;
    private Sealer $sealer;
    private Flood $flood;
    private ?Notifier $notifier;
    private Presenter $presenter;
    private Attachments $attachments;

    public function __construct(Core $core, Access $access, Sealer $sealer, ?Flood $flood = null, ?Notifier $notifier = null, ?Attachments $attachments = null)
    {
        $this->core        = $core;
        $this->access      = $access;
        $this->sealer      = $sealer;
        $this->flood       = $flood ?? new Flood($core->db);
        $this->notifier    = $notifier;
        $this->attachments = $attachments ?? new Attachments($core, $access, $sealer, null, $this->flood);
        $this->presenter   = new Presenter($core, $sealer, $access, $this->attachments);
    }

    /** @return array{ok:bool, message?:string, id?:int} */
    public function send(int $conversation_id, string $body, int $parent_id = 0, array $attachment_ids = []): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to send messages');
        }

        $conv = $this->access->conversation($conversation_id);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        if (!$this->access->can_post($conv)) {
            return self::refuse($this->why_not($conv));
        }

        if (!$this->flood->is_allowed(self::FLOOD_EVENT, (string) $me, self::FLOOD_LIMIT, self::FLOOD_WINDOW)) {
            return self::refuse("You're sending messages too fast — wait a moment");
        }

        $body        = trim($body);
        $attachments = $this->my_unsent_attachments($conversation_id, $me, $attachment_ids);

        if ($body === '' && $attachments === []) {
            return self::refuse('Write a message first');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            return self::refuse('A message can be up to ' . number_format(self::MAX_BODY) . ' characters');
        }

        $parent_id = max(0, $parent_id);
        if ($parent_id > 0) {
            $parent = $this->core->db->select(
                'SELECT parent_id FROM chat_messages
                 WHERE chat_messages_id = :p AND conversation_id = :c AND deleted_at IS NULL
                 LIMIT 1',
                ['p' => $parent_id, 'c' => $conversation_id],
                true
            );
            if (!is_array($parent) || $parent === []) {
                return self::refuse('That message is gone, so there is nothing to reply to');
            }
            if ((int) $parent['parent_id'] !== 0) {
                return self::refuse('Reply in the thread, not to a reply');
            }
        }

        try {
            $sealed = $this->sealer->seal($body);
            $tokens = $this->sealer->tokens($this->presenter->mention_text($body));
        } catch (\RuntimeException $e) {
            return self::refuse($e->getMessage());
        }

        $mentions = $this->mentions($conv, $body, $me);
        $now      = date('Y-m-d H:i:s');
        $db       = $this->core->db;

        $db->begin_transaction();

        $id = (int) $db->insert(
            'INSERT INTO chat_messages (conversation_id, parent_id, user_id, body, created_at, changed_at)
             VALUES (:c, :p, :me, :body, :now, :now2)',
            ['c' => $conversation_id, 'p' => $parent_id, 'me' => $me, 'body' => $sealed, 'now' => $now, 'now2' => $now],
            true
        );
        $ok = $id > 0;

        foreach ($tokens as $token) {
            $ok = $ok && $db->insert(
                'INSERT INTO chat_tokens (message_id, conversation_id, token) VALUES (:m, :c, :t)',
                ['m' => $id, 'c' => $conversation_id, 't' => $token]
            );
        }

        foreach ($mentions as $user_id) {
            $ok = $ok && $db->insert(
                'INSERT INTO chat_mentions (message_id, user_id) VALUES (:m, :u)',
                ['m' => $id, 'u' => $user_id]
            );
        }

        foreach ($attachments as $attachment_id) {
            $ok = $ok && $db->update(
                'UPDATE chat_attachments SET message_id = :m
                 WHERE chat_attachments_id = :a AND user_id = :me AND message_id = 0 AND conversation_id = :c',
                ['m' => $id, 'a' => $attachment_id, 'me' => $me, 'c' => $conversation_id]
            );
        }

        if ($parent_id > 0) {
            $ok = $ok && $db->update(
                'UPDATE chat_messages SET reply_count = reply_count + 1, last_reply_at = :now, changed_at = :now2
                 WHERE chat_messages_id = :p',
                ['now' => $now, 'now2' => $now, 'p' => $parent_id]
            );
        } else {
            $ok = $ok && $db->update(
                'UPDATE chat_conversations SET last_message_id = :m WHERE chat_conversations_id = :c',
                ['m' => $id, 'c' => $conversation_id]
            );
        }

        if (!$ok) {
            $db->roll_back();

            return self::refuse("Your message couldn't be sent — try again");
        }

        $this->flood->register(self::FLOOD_EVENT, (string) $me, self::FLOOD_WINDOW);
        $db->commit();

        $this->notifier()->message_sent(
            $conv,
            ['chat_messages_id' => $id, 'conversation_id' => $conversation_id, 'user_id' => $me, 'parent_id' => $parent_id],
            $mentions
        );

        return ['ok' => true, 'id' => $id];
    }

    /**
     * The newest PAGE messages before $before_id (0 = the latest), oldest
     * first. $parent_id 0 is the main timeline; otherwise that thread's
     * replies.
     *
     * @return list<array> presented messages
     */
    public function history(int $conversation_id, int $before_id = 0, int $parent_id = 0): array
    {
        if (!$this->readable($conversation_id)) {
            return [];
        }

        $params = ['c' => $conversation_id, 'p' => max(0, $parent_id)];
        $before = '';
        if ($before_id > 0) {
            $before = ' AND chat_messages_id < :b';
            $params['b'] = $before_id;
        }

        $rows = $this->core->db->select(
            'SELECT * FROM chat_messages
             WHERE conversation_id = :c AND parent_id = :p' . $before . '
             ORDER BY chat_messages_id DESC
             LIMIT ' . self::PAGE,
            $params
        ) ?: [];

        return $this->presenter->messages(array_reverse($rows));
    }

    /**
     * The page of history that contains $around_id: up to PAGE messages at
     * or before it, plus up to PAGE after it, oldest first. Used when
     * opening a conversation at a particular message (a search result),
     * so both directions around it are already loaded.
     *
     * @return list<array> presented messages
     */
    public function around(int $conversation_id, int $around_id, int $parent_id = 0): array
    {
        if (!$this->readable($conversation_id) || $around_id < 1) {
            return [];
        }

        $p      = max(0, $parent_id);
        $params = ['c' => $conversation_id, 'p' => $p, 'a' => $around_id];

        $before = $this->core->db->select(
            'SELECT * FROM chat_messages
             WHERE conversation_id = :c AND parent_id = :p AND chat_messages_id <= :a
             ORDER BY chat_messages_id DESC
             LIMIT ' . self::PAGE,
            $params
        ) ?: [];

        $after = $this->core->db->select(
            'SELECT * FROM chat_messages
             WHERE conversation_id = :c AND parent_id = :p AND chat_messages_id > :a
             ORDER BY chat_messages_id ASC
             LIMIT ' . self::PAGE,
            $params
        ) ?: [];

        return $this->presenter->messages(array_merge(array_reverse($before), $after));
    }

    /**
     * What the open page has not seen: messages newer than $after_id, and
     * ones it has that changed (edited, deleted, reacted to, replied to) at
     * or after $since, the server_time the previous poll returned. Top-level
     * and thread replies both; the client sorts them.
     *
     * Each part answers at most MAX_CHANGES rows. When the new messages
     * overflow, server_time is the incoming $since, so the next poll (from
     * the newest id now held) asks again from there and skips nothing. When
     * the changed ones overflow, `more` is true and the page should reload
     * the conversation: re-asking would return the same page. `readable` is
     * false (and nothing else is said) when I cannot read the conversation
     * or it is not there, so a caller needs no access check of its own.
     *
     * $parent_id null (the default) asks the conversation as a whole, top
     * level and thread replies both mixed together — the shape the main
     * poll has always used, and still uses, since the client already keeps
     * replies out of the main log itself (isTop()). Given a message id, it
     * asks only that thread's own replies, so the open thread's poll costs
     * the same two queries without the main poll's rows in them.
     *
     * @return array{messages: list<array>, server_time: string, more: bool, readable: bool}
     */
    public function changes(int $conversation_id, int $after_id, string $since, ?int $parent_id = null): array
    {
        // taken before the read, so nothing written during it is missed next time
        $server_time = date('Y-m-d H:i:s');

        if (!$this->readable($conversation_id)) {
            return ['messages' => [], 'server_time' => $server_time, 'more' => false, 'readable' => false];
        }

        $after = max(0, $after_id);

        $params = ['c' => $conversation_id, 'a' => $after];
        $thread = '';
        if ($parent_id !== null) {
            $thread = ' AND parent_id = :p';
            $params['p'] = max(0, $parent_id);
        }

        $new = $this->core->db->select(
            'SELECT * FROM chat_messages
             WHERE conversation_id = :c' . $thread . ' AND chat_messages_id > :a
             ORDER BY chat_messages_id
             LIMIT ' . (self::MAX_CHANGES + 1),
            $params
        ) ?: [];

        $changed = [];
        if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since) === 1) {
            $changed = $this->core->db->select(
                'SELECT * FROM chat_messages
                 WHERE conversation_id = :c' . $thread . ' AND chat_messages_id <= :a AND changed_at >= :s
                 ORDER BY chat_messages_id
                 LIMIT ' . (self::MAX_CHANGES + 1),
                $params + ['s' => $since]
            ) ?: [];
        }

        if (count($new) > self::MAX_CHANGES) {
            $new         = array_slice($new, 0, self::MAX_CHANGES);
            $server_time = $since;
        }

        $more = count($changed) > self::MAX_CHANGES;
        if ($more) {
            $changed = array_slice($changed, 0, self::MAX_CHANGES);
        }

        return [
            'messages'    => $this->presenter->messages(array_merge($changed, $new)),
            'server_time' => $server_time,
            'more'        => $more,
            'readable'    => true,
        ];
    }

    /**
     * The author re-writes the body: re-sealed, re-tokened, mentions
     * dropped and rebuilt from the edited text, edited_at and changed_at
     * both stamped now. Only mentions the edit newly adds are notified
     * (Notifier::message_edited) — editing is not sending it again.
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    public function edit(int $id, string $body): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to edit messages');
        }

        $row = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id = :id LIMIT 1',
            ['id' => $id],
            true
        );
        if (!is_array($row) || $row === [] || ($row['deleted_at'] ?? null) !== null) {
            return self::refuse(Access::NOT_THERE);
        }

        $conv = $this->access->conversation((int) $row['conversation_id']);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        if ((int) $row['user_id'] !== $me) {
            return self::refuse('You can only edit your own messages');
        }

        // an edit is a post: a muted author, an archived room or a blocked
        // DM refuses it exactly as it would refuse a new message
        if (!$this->access->can_post($conv)) {
            return self::refuse($this->access->why_not_post($conv));
        }

        $body = trim($body);
        if ($body === '') {
            return self::refuse('Delete this message instead of emptying it');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            return self::refuse('A message can be up to ' . number_format(self::MAX_BODY) . ' characters');
        }

        try {
            $sealed = $this->sealer->seal($body);
            $tokens = $this->sealer->tokens($this->presenter->mention_text($body));
        } catch (\RuntimeException $e) {
            return self::refuse($e->getMessage());
        }

        $conversation_id = (int) $row['conversation_id'];
        $existing_mentions = array_map(
            static fn(array $r): int => (int) $r['user_id'],
            $this->core->db->select('SELECT user_id FROM chat_mentions WHERE message_id = :m', ['m' => $id]) ?: []
        );
        $mentions     = $this->mentions($conv, $body, $me);
        $new_mentions = array_values(array_diff($mentions, $existing_mentions));

        $now = date('Y-m-d H:i:s');
        $db  = $this->core->db;

        $db->begin_transaction();

        $ok = $db->update(
            'UPDATE chat_messages SET body = :body, edited_at = :now, changed_at = :now2 WHERE chat_messages_id = :id',
            ['body' => $sealed, 'now' => $now, 'now2' => $now, 'id' => $id]
        );

        $ok = $ok && $db->delete('DELETE FROM chat_tokens WHERE message_id = :m', ['m' => $id]);
        foreach ($tokens as $token) {
            $ok = $ok && $db->insert(
                'INSERT INTO chat_tokens (message_id, conversation_id, token) VALUES (:m, :c, :t)',
                ['m' => $id, 'c' => $conversation_id, 't' => $token]
            );
        }

        $ok = $ok && $db->delete('DELETE FROM chat_mentions WHERE message_id = :m', ['m' => $id]);
        foreach ($mentions as $user_id) {
            $ok = $ok && $db->insert(
                'INSERT INTO chat_mentions (message_id, user_id) VALUES (:m, :u)',
                ['m' => $id, 'u' => $user_id]
            );
        }

        if (!$ok) {
            $db->roll_back();

            return self::refuse("Your edit couldn't be saved — try again");
        }

        $db->commit();

        if ($new_mentions !== []) {
            $this->notifier()->message_edited(
                $conv,
                ['chat_messages_id' => $id, 'conversation_id' => $conversation_id, 'user_id' => $me],
                $new_mentions
            );
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * The author, or someone who moderates the conversation, removes a
     * message: the body is cleared, its tokens, mentions and reactions go,
     * and once that is committed its files go from disk and from the table
     * (Attachments::delete_for_message(); a file cannot be put back by a
     * roll-back, so it goes last, and one left behind by a failure there
     * is never served: Attachments::fetch() refuses a deleted message's). A
     * deleted thread reply gives its parent's reply_count back, recomputes
     * last_reply_at from whatever live replies remain (NULL when none are
     * left — deleting the latest reply must not leave it pointing at a
     * reply that is no longer there), and bumps the parent's changed_at, so
     * the open thread picks up the new count and time on its next poll.
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    public function delete(int $id): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to use chat');
        }

        $row = $this->row_to_delete($id);
        if ($row === null) {
            return self::refuse(Access::NOT_THERE);
        }

        $conv = $this->access->conversation((int) $row['conversation_id']);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        $mine = (int) $row['user_id'] === $me;
        if (!$mine && !$this->access->can_moderate($conv)) {
            return self::refuse("You can't delete this message");
        }

        return $this->perform_delete($id, $row);
    }

    /**
     * The same removal as delete(), for a chat admin already authorized by
     * Moderation::handle_report() — a report is a disclosure the reporter
     * consents to, so a chat admin may act on one even in a conversation
     * they cannot otherwise read, which delete()'s own can_read() gate
     * would refuse. Narrow on purpose: called only from handle_report(),
     * never from a request handler directly, and the authorization (who
     * may act on THIS report) happens one layer up, in Moderation — this
     * only re-confirms the message itself still exists and is not already
     * gone, the same as delete() does for everyone else.
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    public function delete_as_moderator(int $id): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to use chat');
        }

        $row = $this->row_to_delete($id);
        if ($row === null) {
            return self::refuse(Access::NOT_THERE);
        }

        return $this->perform_delete($id, $row);
    }

    /** A live (not already deleted) message row, or null — shared by delete() and delete_as_moderator(). */
    private function row_to_delete(int $id): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id = :id LIMIT 1',
            ['id' => $id],
            true
        );

        return (is_array($row) && $row !== [] && ($row['deleted_at'] ?? null) === null) ? $row : null;
    }

    /**
     * The write itself: body cleared, tokens/mentions/reactions gone, the
     * parent's reply_count/last_reply_at recomputed when this was a thread
     * reply, then the attachment files (Messages::delete()'s own doc block
     * has the detail on why that step runs after the commit). Shared by
     * delete() and delete_as_moderator() — everything about WHO may call
     * this already happened in the caller.
     *
     * @return array{ok:bool, message?:string, id?:int}
     */
    private function perform_delete(int $id, array $row): array
    {
        $now = date('Y-m-d H:i:s');
        $db  = $this->core->db;

        $db->begin_transaction();

        $ok = $db->update(
            "UPDATE chat_messages SET body = '', deleted_at = :now, changed_at = :now2, reaction_counts = NULL
             WHERE chat_messages_id = :id",
            ['now' => $now, 'now2' => $now, 'id' => $id]
        );
        $ok = $ok && $db->delete('DELETE FROM chat_tokens WHERE message_id = :m', ['m' => $id]);
        $ok = $ok && $db->delete('DELETE FROM chat_mentions WHERE message_id = :m', ['m' => $id]);
        $ok = $ok && $db->delete('DELETE FROM chat_reactions WHERE message_id = :m', ['m' => $id]);

        $parent_id = (int) $row['parent_id'];
        if ($parent_id > 0) {
            // the row above already set this reply's own deleted_at, on the
            // same connection, in the same open transaction — so recount_thread()'s
            // own read already excludes it, with no second pass needed
            $ok = $ok && $this->recount_thread($parent_id);
        }

        if (!$ok) {
            $db->roll_back();

            return self::refuse("Your message couldn't be deleted — try again");
        }

        $db->commit();

        $this->attachments->delete_for_message($id);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Give a thread parent back one reply: reply_count down by one (never
     * below zero) and last_reply_at recomputed from whatever live replies
     * remain (NULL when none are left — removing the latest reply must not
     * leave it pointing at a reply that is no longer there). Needs no
     * session and asks no question about who may do this: the caller has
     * already decided a reply is gone (its own deleted_at set, or its row
     * already removed entirely) and is only asking for the parent's count
     * and timestamp to catch up. Shared by perform_delete() (one reply,
     * removed by its author or a moderator) and Retention (a reply purged
     * on its own because it is past the cutoff and its parent is not) —
     * call it inside the same transaction as the reply's own removal, since
     * a reply counted twice, or not at all, because of ordering is exactly
     * what sharing one method here avoids.
     */
    public function recount_thread(int $parent_id): bool
    {
        if ($parent_id < 1) {
            return true;
        }

        $db = $this->core->db;

        $latest = $db->select(
            'SELECT MAX(created_at) AS latest FROM chat_messages WHERE parent_id = :p AND deleted_at IS NULL',
            ['p' => $parent_id],
            true
        );
        $last_reply_at = is_array($latest) ? ($latest['latest'] ?? null) : null;
        $now            = date('Y-m-d H:i:s');

        return (bool) $db->update(
            'UPDATE chat_messages
             SET reply_count = CASE WHEN reply_count > 0 THEN reply_count - 1 ELSE 0 END,
                 last_reply_at = ' . ($last_reply_at === null ? 'NULL' : ':lra') . ', changed_at = :now
             WHERE chat_messages_id = :p',
            $last_reply_at === null
                ? ['now' => $now, 'p' => $parent_id]
                : ['now' => $now, 'p' => $parent_id, 'lra' => $last_reply_at]
        );
    }

    /** One presented message, or null if it is not there or I cannot read its conversation. */
    public function message(int $id): ?array
    {
        $row = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id = :id LIMIT 1',
            ['id' => $id],
            true
        );

        if (!is_array($row) || $row === [] || !$this->readable((int) $row['conversation_id'])) {
            return null;
        }

        return $this->presenter->message($row);
    }

    /** Why can_post() said no to someone who can read $conv, in the words the composer shows. */
    public function why_not(array $conv): string
    {
        return $this->access->why_not_post($conv);
    }

    /**
     * The ids in @[Name](user:42) tokens, de-duplicated, kept only for
     * people (other than me) who can read this conversation.
     *
     * @return list<int>
     */
    private function mentions(array $conv, string $body, int $me): array
    {
        $ids = [];
        foreach (Presenter::mention_ids($body) as $id) {
            if ($id > 0 && $id !== $me && $this->access->user_can_read($conv, $id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The asked-for attachment ids that I uploaded to this conversation and
     * have not sent yet (the same test the linking UPDATE makes).
     *
     * @return list<int>
     */
    private function my_unsent_attachments(int $conversation_id, int $me, array $attachment_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $attachment_ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $params       = ['c' => $conversation_id, 'me' => $me];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':a' . $i;
            $params['a' . $i] = $id;
        }

        $rows = $this->core->db->select(
            'SELECT chat_attachments_id FROM chat_attachments
             WHERE conversation_id = :c AND user_id = :me AND message_id = 0
               AND chat_attachments_id IN (' . implode(', ', $placeholders) . ')',
            $params
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['chat_attachments_id'], $rows);
    }

    private function readable(int $conversation_id): bool
    {
        $conv = $this->access->conversation($conversation_id);

        return $this->access->me() !== 0 && $conv !== null && $this->access->can_read($conv);
    }

    private function notifier(): Notifier
    {
        return $this->notifier ??= new Notifier($this->core, $this->access);
    }

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
