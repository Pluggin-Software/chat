<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;

/**
 * Emoji reactions on a message: a fixed set of eight, one row per person
 * per emoji per message (chat_reactions), with the counts cached as JSON on
 * chat_messages.reaction_counts so the page's pills and the change poll
 * never recompute them from a join.
 *
 * Refusals read the same as Messages's: a conversation I cannot read (or a
 * message that is not there) answers Access::NOT_THERE; a muted person or
 * someone who otherwise cannot post gets the same words Messages::why_not()
 * would show in the composer, mirrored here because this class is built
 * over Access alone, not a Messages instance.
 */
final class Reactions
{
    /** The only emoji a reaction may use — keeps the column honest and the picker simple. */
    public const ALLOWED = ['👍', '❤️', '😂', '🎉', '😮', '😢', '🙏', '👀'];

    private Core $core;
    private Access $access;

    public function __construct(Core $core, Access $access)
    {
        $this->core   = $core;
        $this->access = $access;
    }

    /**
     * Adds my reaction if I had not reacted with this emoji on this
     * message, removes it if I had. Either way the message's
     * reaction_counts is recomputed from chat_reactions in the same
     * transaction and its changed_at bumped, so a poll picks it up.
     *
     * @return array{ok:bool, message?:string, counts?:array<string,int>, mine?:list<string>}
     */
    public function toggle(int $message_id, string $emoji): array
    {
        $me = $this->access->me();
        if ($me === 0) {
            return self::refuse('Sign in to react');
        }

        $emoji = trim($emoji);
        if (!in_array($emoji, self::ALLOWED, true)) {
            return self::refuse("That reaction isn't available");
        }

        $row = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id = :id LIMIT 1',
            ['id' => $message_id],
            true
        );
        if (!is_array($row) || $row === []) {
            return self::refuse(Access::NOT_THERE);
        }
        if (($row['deleted_at'] ?? null) !== null) {
            return self::refuse('That message was deleted.');
        }

        $conv = $this->access->conversation((int) $row['conversation_id']);
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }

        if (!$this->access->can_post($conv)) {
            return self::refuse($this->why_not($conv));
        }

        $now = date('Y-m-d H:i:s');
        $db  = $this->core->db;

        $db->begin_transaction();

        $existing = $db->select(
            'SELECT 1 AS x FROM chat_reactions WHERE message_id = :m AND user_id = :u AND emoji = :e',
            ['m' => $message_id, 'u' => $me, 'e' => $emoji],
            true
        );

        if (is_array($existing) && $existing !== []) {
            $ok = $db->delete(
                'DELETE FROM chat_reactions WHERE message_id = :m AND user_id = :u AND emoji = :e',
                ['m' => $message_id, 'u' => $me, 'e' => $emoji]
            );
        } else {
            $ok = $db->insert(
                'INSERT INTO chat_reactions (message_id, user_id, emoji, created_at) VALUES (:m, :u, :e, :now)',
                ['m' => $message_id, 'u' => $me, 'e' => $emoji, 'now' => $now]
            );
        }

        $counts = [];
        if ($ok) {
            $grouped = $db->select(
                'SELECT emoji, COUNT(*) AS n FROM chat_reactions WHERE message_id = :m GROUP BY emoji',
                ['m' => $message_id]
            ) ?: [];
            foreach ($grouped as $r) {
                $counts[(string) $r['emoji']] = (int) $r['n'];
            }

            $ok = $db->update(
                'UPDATE chat_messages SET reaction_counts = :c, changed_at = :now WHERE chat_messages_id = :id',
                ['c' => $counts === [] ? null : json_encode($counts, JSON_UNESCAPED_UNICODE), 'now' => $now, 'id' => $message_id]
            );
        }

        if (!$ok) {
            $db->roll_back();

            return self::refuse("Your reaction couldn't be saved — try again");
        }

        $db->commit();

        $mine = $this->mine([$message_id])[$message_id] ?? [];

        return ['ok' => true, 'counts' => $counts, 'mine' => $mine];
    }

    /**
     * Which of $message_ids I have reacted to, and with which emoji — one
     * query for the whole page of messages, the way Attachments::for_messages()
     * answers attachments for a page in one query.
     *
     * @return array<int,list<string>> message_id => emoji I used, in no particular order
     */
    public function mine(array $message_ids): array
    {
        $me  = $this->access->me();
        $ids = array_values(array_unique(array_filter(array_map('intval', $message_ids), static fn(int $id): bool => $id > 0)));
        if ($me === 0 || $ids === []) {
            return [];
        }

        $params       = ['u' => $me];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':m' . $i;
            $params['m' . $i] = $id;
        }

        $rows = $this->core->db->select(
            'SELECT message_id, emoji FROM chat_reactions
             WHERE user_id = :u AND message_id IN (' . implode(', ', $placeholders) . ')',
            $params
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['message_id']][] = (string) $row['emoji'];
        }

        return $out;
    }

    /**
     * Why can_post() said no — the same words Messages::why_not() shows in
     * the composer. Kept in step with it by hand: this class only has
     * Access, never a Messages instance, to ask instead.
     */
    private function why_not(array $conv): string
    {
        if ($this->access->is_muted($this->access->me())) {
            return "You've been muted";
        }
        if (($conv['kind'] ?? '') === 'dm' && ($conv['archived_at'] ?? null) === null) {
            return $this->access->dm_partner_left($conv)
                ? 'This person left the conversation.'
                : "You can't message this person";
        }

        return "You can't post in this room";
    }

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
