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

    /** @var array<int,string> names already looked up by this instance */
    private array $name_cache = [];

    public function __construct(Core $core, Sealer $sealer)
    {
        $this->core   = $core;
        $this->sealer = $sealer;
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

    /** "@[Ada Lovelace](user:42)" -> "@Ada Lovelace". */
    public static function plain_mentions(string $body): string
    {
        return (string) preg_replace(self::MENTION_PATTERN, '@$1', $body);
    }

    /** Several rows, their authors' names looked up in one query. */
    public function messages(array $rows): array
    {
        $this->names(array_column($rows, 'user_id'));

        return array_map(fn(array $row): array => $this->message($row), $rows);
    }

    public function message(array $row): array
    {
        $user_id = (int) ($row['user_id'] ?? 0);
        $deleted = ($row['deleted_at'] ?? null) !== null;

        if ($deleted) {
            $body = '';
        } else {
            $opened = $this->sealer->open((string) ($row['body'] ?? ''));
            $body   = $opened === null ? self::UNREADABLE : self::plain_mentions($opened);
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
            'reactions'       => is_array($reactions) ? $reactions : [],
            'attachments'     => [],
        ];
    }

    /**
     * A conversation row (as Conversations::list_for_me() returns it) for
     * the side list. A DM is named for the other person, an unnamed group
     * for everyone else in it.
     */
    public function conversation(array $row): array
    {
        $id   = (int) ($row['chat_conversations_id'] ?? 0);
        $kind = (string) ($row['kind'] ?? '');
        $name = (string) ($row['name'] ?? '');

        if ($kind !== 'room' && $name === '') {
            $others = $this->other_member_ids($id);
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
        ];
    }

    /** @return list<int> live members other than me, oldest first */
    private function other_member_ids(int $conversation_id): array
    {
        $me = (int) ($this->core->session['user']['user_id'] ?? 0);

        $rows = $this->core->db->select(
            'SELECT user_id FROM chat_members
             WHERE conversation_id = :c AND user_id != :me AND removed_at IS NULL
             ORDER BY chat_members_id',
            ['c' => $conversation_id, 'me' => $me]
        ) ?: [];

        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    private static function iso(string $datetime): string
    {
        $time = $datetime === '' ? false : strtotime($datetime);

        return date('c', $time === false ? time() : $time);
    }
}
