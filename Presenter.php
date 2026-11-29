<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;

/**
 * Turns chat rows into JSON-ready arrays for the page client: names looked
 * up in one query, bodies opened, mention tokens rendered as plain "@Name".
 * Bodies are TEXT, never HTML: the client escapes them and styles mentions
 * itself.
 */
final class Presenter
{
    /** What a body that will not open on this server shows instead. */
    public const UNREADABLE = "This message can't be read on this server";

    /** What a person with no `users` row is called. */
    public const NOBODY = 'Someone';

    /** The token the composer writes for an @mention: @[Name](user:42). */
    public const MENTION_PATTERN = '/@\[([^\]]{1,80})\]\(user:(\d+)\)/';

    private Core $core;
    private Sealer $sealer;
    private Access $access;
    private ?Attachments $attachments;
    private ?Reactions $reactions;

    /** @var array<int,string> names already looked up by this instance */
    private array $name_cache = [];

    /**
     * $access only answers me() here; one is built (no Chat roles needed)
     * when none is passed. $attachments lists each message's files and
     * $reactions each message's reaction counts and my own; either is
     * built over the same Access when none is passed.
     */
    public function __construct(Core $core, Sealer $sealer, ?Access $access = null, ?Attachments $attachments = null, ?Reactions $reactions = null)
    {
        $this->core        = $core;
        $this->sealer      = $sealer;
        $this->access      = $access ?? new Access($core, []);
        $this->attachments = $attachments;
        $this->reactions   = $reactions;
    }

    /** @return array<int,string> id => "First Last", one query */
    public function names(array $user_ids): array
    {
        $wanted = [];
        foreach ($user_ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !isset($this->name_cache[$id])) {
                $wanted[] = $id;
            }
        }

        if ($wanted !== []) {
            foreach (self::lookup_names($this->core, $wanted) as $id => $name) {
                $this->name_cache[$id] = $name;
            }
        }

        $out = [];
        foreach ($user_ids as $id) {
            $id = (int) $id;
            if (isset($this->name_cache[$id])) {
                $out[$id] = $this->name_cache[$id];
            }
        }

        return $out;
    }

    /**
     * The `users` lookup itself, shared with Notifier (which has no Sealer).
     *
     * @return array<int,string>
     */
    public static function lookup_names(Core $core, array $user_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $user_ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $params       = [];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':u' . $i;
            $params['u' . $i] = $id;
        }

        $rows = $core->db->select(
            'SELECT user_id, user_first, user_last FROM users WHERE user_id IN (' . implode(', ', $placeholders) . ')',
            $params
        ) ?: [];

        $names = [];
        foreach ($rows as $row) {
            $name = trim(((string) ($row['user_first'] ?? '')) . ' ' . ((string) ($row['user_last'] ?? '')));
            $names[(int) $row['user_id']] = $name !== '' ? $name : self::NOBODY;
        }

        return $names;
    }

    /** @return list<int> the user ids a body's @[Name](user:42) tokens point at */
    public static function mention_ids(string $body): array
    {
        if (preg_match_all(self::MENTION_PATTERN, $body, $matches) === 0) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $matches[2])));
    }

    /**
     * "@[Whatever was typed](user:42)" -> "@" + user 42's real name, from
     * $names (id => name). The typed label is never shown: a sender could
     * write anything there.
     */
    public static function render_mentions(string $body, array $names): string
    {
        return (string) preg_replace_callback(
            self::MENTION_PATTERN,
            static fn(array $m): string => '@' . ($names[(int) $m[2]] ?? self::NOBODY),
            $body
        );
    }

    /** render_mentions() with the names looked up (cached by this instance). */
    public function mention_text(string $body): string
    {
        $ids = self::mention_ids($body);

        return $ids === [] ? $body : self::render_mentions($body, $this->names($ids));
    }

    /** Several rows: their authors' names in one query, their files and my reactions one more each. */
    public function messages(array $rows): array
    {
        $this->names(array_column($rows, 'user_id'));
        $ids   = array_column($rows, 'chat_messages_id');
        $files = $this->attachments()->for_messages($ids);
        $mine  = $this->reactions()->mine($ids);

        return array_map(
            fn(array $row): array => $this->message(
                $row,
                $files[(int) ($row['chat_messages_id'] ?? 0)] ?? [],
                $mine[(int) ($row['chat_messages_id'] ?? 0)] ?? []
            ),
            $rows
        );
    }

    /**
     * $files: this message's attachments as Attachments::for_messages() lists
     * them; looked up when null. $my_reactions: the emoji I reacted with on
     * this message, as Reactions::mine() lists them; looked up when null.
     */
    public function message(array $row, ?array $files = null, ?array $my_reactions = null): array
    {
        $user_id = (int) ($row['user_id'] ?? 0);
        $deleted = ($row['deleted_at'] ?? null) !== null;

        // the real names each @mention printed as, so the page can mark them
        $mentions    = [];
        $mention_ids = [];
        if ($deleted) {
            $body = '';
        } else {
            $opened = $this->sealer->open((string) ($row['body'] ?? ''));
            if ($opened === null) {
                $body = self::UNREADABLE;
            } else {
                $ids   = self::mention_ids($opened);
                $names = $ids === [] ? [] : $this->names($ids);
                $body  = $ids === [] ? $opened : self::render_mentions($opened, $names);
                foreach ($ids as $id) {
                    $name              = $names[$id] ?? self::NOBODY;
                    $mentions[]        = $name;
                    // name => id, so the client can put the token back
                    // together when it edits this message (two different
                    // people who happen to render with the same name are
                    // the same known limitation `mentions` already has)
                    $mention_ids[$name] = $id;
                }
            }
        }

        $reactions = json_decode((string) ($row['reaction_counts'] ?? ''), true);

        return [
            'id'              => (int) ($row['chat_messages_id'] ?? 0),
            'conversation_id' => (int) ($row['conversation_id'] ?? 0),
            'user_id'         => $user_id,
            'name'            => $this->names([$user_id])[$user_id] ?? self::NOBODY,
            'body'            => $body,
            'deleted'         => $deleted,
            'edited'          => ($row['edited_at'] ?? null) !== null,
            'created'         => self::iso((string) ($row['created_at'] ?? '')),
            'parent_id'       => (int) ($row['parent_id'] ?? 0),
            'reply_count'     => (int) ($row['reply_count'] ?? 0),
            'last_reply_at'   => ($row['last_reply_at'] ?? null) !== null ? self::iso((string) $row['last_reply_at']) : null,
            'reactions'       => is_array($reactions) ? $reactions : [],
            'my_reactions'    => $deleted ? [] : ($my_reactions ?? $this->my_reactions_of((int) ($row['chat_messages_id'] ?? 0))),
            'attachments'     => $deleted ? [] : ($files ?? $this->files_of((int) ($row['chat_messages_id'] ?? 0))),
            'mentions'        => array_values(array_unique($mentions)),
            // name => user id, for the composer only (chat.js's Edit seeds
            // its mention map from this; Task 9's @-completion fills the
            // same map as people are picked). `mentions` stays name-only
            // above — unrelated existing tests pin that shape.
            'mention_ids'     => $mention_ids,
        ];
    }

    /**
     * A conversation row (as Conversations::list_for_me() returns it) for
     * the side list. A DM is named for the other person, an unnamed group
     * for everyone else in it.
     */
    public function conversation(array $row, ?array $others = null): array
    {
        $id      = (int) ($row['chat_conversations_id'] ?? 0);
        $kind    = (string) ($row['kind'] ?? '');
        $name    = (string) ($row['name'] ?? '');
        $partner = 0;

        if ($kind !== 'room' && $name === '') {
            $others ??= $this->other_member_ids($id, $kind === 'dm');
            // a DM's other person, so the list can show whether they are online
            $partner = $kind === 'dm' ? (int) ($others[0] ?? 0) : 0;
            $names  = $this->names($others);
            $list   = [];
            foreach ($others as $other) {
                $list[] = $names[$other] ?? self::NOBODY;
            }
            $name = implode(', ', $list);
        }

        return [
            'id'              => $id,
            'kind'            => $kind,
            'name'            => $name,
            'topic'           => (string) ($row['topic'] ?? ''),
            'unread'          => (int) ($row['unread'] ?? 0),
            'archived'        => ($row['archived_at'] ?? null) !== null,
            'muted'           => (bool) ($row['muted'] ?? false),
            'last_message_id' => (int) ($row['last_message_id'] ?? 0),
            'partner_id'      => $partner,
        ];
    }

    /**
     * Several conversations for the side list, in two queries however many
     * there are (the page polls it every few seconds): everyone else in the
     * unnamed DMs and groups, then their names.
     *
     * @return list<array>
     */
    public function conversations(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            if (($row['kind'] ?? '') !== 'room' && (string) ($row['name'] ?? '') === '') {
                $wanted[] = (int) ($row['chat_conversations_id'] ?? 0);
            }
        }

        $others = [];
        if ($wanted !== []) {
            $params       = ['me' => $this->access->me()];
            $placeholders = [];
            foreach ($wanted as $i => $id) {
                $placeholders[] = ':c' . $i;
                $params['c' . $i] = $id;
                $others[$id] = [];
            }

            $kinds = [];
            foreach ($rows as $row) {
                $kinds[(int) ($row['chat_conversations_id'] ?? 0)] = (string) ($row['kind'] ?? '');
            }

            foreach ($this->core->db->select(
                'SELECT conversation_id, user_id, removed_at FROM chat_members
                 WHERE user_id != :me AND conversation_id IN (' . implode(', ', $placeholders) . ')
                 ORDER BY chat_members_id',
                $params
            ) ?: [] as $member) {
                $c = (int) $member['conversation_id'];
                // a DM keeps the other person's name after they leave; a group lists who is still in it
                if ($member['removed_at'] === null || ($kinds[$c] ?? '') === 'dm') {
                    $others[$c][] = (int) $member['user_id'];
                }
            }

            $this->names(array_merge([], ...array_values($others)));
        }

        return array_map(
            fn(array $row): array => $this->conversation($row, $others[(int) ($row['chat_conversations_id'] ?? 0)] ?? null),
            $rows
        );
    }

    /**
     * Members other than me, oldest first: live ones only for a group, and
     * for a DM the other person even after they left, so it keeps their name.
     *
     * @return list<int>
     */
    private function other_member_ids(int $conversation_id, bool $include_removed): array
    {
        $live = $include_removed ? '' : ' AND removed_at IS NULL';

        $rows = $this->core->db->select(
            'SELECT user_id FROM chat_members
             WHERE conversation_id = :c AND user_id != :me' . $live . '
             ORDER BY chat_members_id',
            ['c' => $conversation_id, 'me' => $this->access->me()]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    private function files_of(int $message_id): array
    {
        return $message_id > 0 ? ($this->attachments()->for_messages([$message_id])[$message_id] ?? []) : [];
    }

    private function my_reactions_of(int $message_id): array
    {
        return $message_id > 0 ? ($this->reactions()->mine([$message_id])[$message_id] ?? []) : [];
    }

    private function attachments(): Attachments
    {
        return $this->attachments ??= new Attachments($this->core, $this->access, $this->sealer);
    }

    private function reactions(): Reactions
    {
        return $this->reactions ??= new Reactions($this->core, $this->access);
    }

    private static function iso(string $datetime): string
    {
        $time = $datetime === '' ? false : strtotime($datetime);

        return date('c', $time === false ? time() : $time);
    }
}
