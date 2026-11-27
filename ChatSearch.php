<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;

/**
 * Whole-word search over chat_tokens: every searched word is hashed the same
 * way Messages seals it (Sealer::tokens()), so this never reads, stores or
 * compares the plaintext dictionary — only hashes meet hashes.
 *
 * Why not estuaries\Search: that class builds `LIKE` clauses over plaintext
 * columns (and SearchRuleTest enforces that any table holding HTML search
 * its _text sibling, not the markup) — there is no plaintext column here to
 * point it at. A message body is sealed at rest, and chat_tokens holds
 * nothing but 16-byte HMAC digests, so the only clause that can run is an
 * `IN` list of hashes the query's own words are hashed into, never a LIKE.
 */
final class ChatSearch
{
    /** Results per page, oldest-query-first paging by before_id. */
    public const PAGE = 25;

    private Core $core;
    private Access $access;
    private Sealer $sealer;
    private Presenter $presenter;

    public function __construct(Core $core, Access $access, Sealer $sealer)
    {
        $this->core      = $core;
        $this->access    = $access;
        $this->sealer    = $sealer;
        $this->presenter = new Presenter($core, $sealer, $access);
    }

    /**
     * Messages whose body contains every whole word in $q (AND across
     * words), in conversations I can read, newest first. $conversation_id
     * narrows to one conversation (ignored if I cannot read it, which
     * answers no results rather than falling back to every conversation);
     * 0 searches every conversation I can read. $before_id pages backward
     * (the same message_id the previous page's last result carried).
     *
     * @return list<array> presented messages, each also carrying
     *                      conversation_name and conversation_kind
     */
    public function search(string $q, int $conversation_id = 0, int $before_id = 0): array
    {
        $tokens = $this->sealer->tokens($q);
        if ($tokens === []) {
            return [];
        }

        if ($conversation_id > 0) {
            $conv = $this->access->conversation($conversation_id);
            $ids  = ($conv !== null && $this->access->can_read($conv)) ? [$conversation_id] : [];
        } else {
            $ids = $this->access->readable_ids();
        }
        if ($ids === []) {
            return [];
        }

        // DB::query() binds every value as PDO::PARAM_STR (bindValue() with no
        // explicit type), so SQLite would compare the string '2' against
        // COUNT(DISTINCT …)'s INTEGER result and never find them equal (an
        // aggregate's result carries no column affinity to coerce the bound
        // text). $n is this method's own count(), never request input, so it
        // is inlined as a literal instead of bound.
        $n = count($tokens);

        $params   = [];
        $token_ph = [];
        foreach ($tokens as $i => $token) {
            $key = 't' . $i;
            $token_ph[] = ':' . $key;
            $params[$key] = $token;
        }

        $conv_ph = [];
        foreach ($ids as $i => $id) {
            $key = 'c' . $i;
            $conv_ph[] = ':' . $key;
            $params[$key] = $id;
        }

        $before_sql = '';
        if ($before_id > 0) {
            $before_sql = ' AND m.chat_messages_id < :before';
            $params['before'] = $before_id;
        }

        // Only t.message_id is selected (and it is the GROUP BY column), so
        // this stays ONLY_FULL_GROUP_BY clean — MySQL never sees a selected
        // column that is neither grouped nor aggregated.
        $found = $this->core->db->select(
            'SELECT t.message_id
             FROM chat_tokens t
             JOIN chat_messages m ON m.chat_messages_id = t.message_id
             WHERE t.token IN (' . implode(', ', $token_ph) . ')
               AND t.conversation_id IN (' . implode(', ', $conv_ph) . ')
               AND m.deleted_at IS NULL' . $before_sql . '
             GROUP BY t.message_id
             HAVING COUNT(DISTINCT t.token) = ' . $n . '
             ORDER BY t.message_id DESC
             LIMIT ' . self::PAGE,
            $params
        ) ?: [];

        if ($found === []) {
            return [];
        }

        $ordered_ids = array_map(static fn(array $r): int => (int) $r['message_id'], $found);

        $msg_params = [];
        $msg_ph     = [];
        foreach ($ordered_ids as $i => $id) {
            $key = 'm' . $i;
            $msg_ph[] = ':' . $key;
            $msg_params[$key] = $id;
        }

        $rows = $this->core->db->select(
            'SELECT * FROM chat_messages WHERE chat_messages_id IN (' . implode(', ', $msg_ph) . ')',
            $msg_params
        ) ?: [];

        $by_id = [];
        foreach ($rows as $row) {
            $by_id[(int) $row['chat_messages_id']] = $row;
        }

        $ordered_rows = [];
        foreach ($ordered_ids as $id) {
            if (isset($by_id[$id])) {
                $ordered_rows[] = $by_id[$id];
            }
        }

        $presented = $this->presenter->messages($ordered_rows);

        // the conversation's name and kind, so the list can read
        // "#room — Ben Franklin: …" without a second round trip
        $conv_ids = array_values(array_unique(array_map(
            static fn(array $r): int => (int) $r['conversation_id'],
            $ordered_rows
        )));
        $conv_params = [];
        $conv_in_ph  = [];
        foreach ($conv_ids as $i => $id) {
            $key = 'cc' . $i;
            $conv_in_ph[] = ':' . $key;
            $conv_params[$key] = $id;
        }
        $conv_rows = $conv_ids === [] ? [] : ($this->core->db->select(
            'SELECT * FROM chat_conversations WHERE chat_conversations_id IN (' . implode(', ', $conv_in_ph) . ')',
            $conv_params
        ) ?: []);

        $conv_info = [];
        foreach ($this->presenter->conversations($conv_rows) as $pc) {
            $conv_info[(int) $pc['id']] = $pc;
        }

        foreach ($presented as &$message) {
            $info = $conv_info[$message['conversation_id']] ?? null;
            $message['conversation_name'] = $info['name'] ?? '';
            $message['conversation_kind'] = $info['kind'] ?? '';
        }
        unset($message);

        return $presented;
    }
}
