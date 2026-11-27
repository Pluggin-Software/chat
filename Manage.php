<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\ListView;
use estuaries\Search;
use estuaries\Settings;

/**
 * What the manage screens (Rooms, Settings, Reports, Mutes) read and
 * validate. Chat draws the screens and answers the requests; who may see
 * each screen is Chat's question too (Chat::may_manage()), always asked of
 * Access before anything here runs.
 *
 * Lists that live in SQL (rooms, mutes) count first and page with
 * ListView::state(), sorting through a const map: the request names a key,
 * never a column, and a key not in the map falls back to the list's
 * default before it reaches the SQL. Every ORDER BY ends on the primary key
 * in the same direction, so a page boundary between equal values never
 * drops or repeats a row.
 */
final class Manage
{
    /** Each list's sortable columns: key => header label (ListView's, and the phone Sort by row's). */
    public const ROOM_COLUMNS   = ['name' => 'Room', 'status' => 'Status', 'created' => 'Created'];
    public const REPORT_COLUMNS = ['when' => 'When', 'conversation' => 'Conversation', 'from' => 'From', 'reporter' => 'Reported by'];
    public const MUTE_COLUMNS   = ['name' => 'Person', 'until' => 'Until', 'created' => 'Muted on'];

    /** Rooms list: sort key => the SQL it orders by. */
    public const ROOM_SORT = [
        'name'    => ['c.name'],
        'status'  => ['(CASE WHEN c.archived_at IS NULL THEN 0 ELSE 1 END)', 'c.name'],
        'created' => ['c.created_at'],
    ];

    /** Mutes list: sort key => the SQL it orders by. */
    public const MUTE_SORT = [
        'name'    => ['u.user_last', 'u.user_first'],
        // "until lifted" (NULL) sorts after every end time
        'until'   => ['(CASE WHEN m.until IS NULL THEN 1 ELSE 0 END)', 'm.until'],
        'created' => ['m.created_at'],
    ];

    /** The six settings the Settings screen saves, and what each is when nothing is saved. */
    public const SETTING_DEFAULTS = [
        'chat_dm_rule'        => 'shared',
        'chat_retention_days' => '',
        'chat_poll_seconds'   => '3',
        'chat_max_upload_mb'  => '10',
        'chat_gifs'           => '0',
        'chat_gif_rating'     => 'g',
    ];

    public const DM_RULES      = ['shared', 'anyone'];
    public const GIF_RATINGS   = ['g', 'pg'];
    public const RETENTION_MAX = 3650;
    public const UPLOAD_MIN_MB = 1;
    public const UPLOAD_MAX_MB = 50;

    private Core $core;
    private Access $access;

    /** administered_ids(), per signed-in user id. */
    private array $administered = [];

    /** Settings::set(), or a test's stand-in (SQLite has no ON DUPLICATE KEY UPDATE). */
    private \Closure $set;

    public function __construct(Core $core, Access $access, ?\Closure $set = null)
    {
        $this->core   = $core;
        $this->access = $access;
        $this->set    = $set ?? static fn(Core $core, string $key, ?string $value, ?int $user_id): bool
            => Settings::set($core, $key, $value, $user_id);
    }

    /* ---------------------------------------------------------- settings */

    /** Every setting's saved value, or its default. */
    public function settings(): array
    {
        $out = [];
        foreach (self::SETTING_DEFAULTS as $key => $default) {
            $value     = Settings::get($this->core, $key);
            $out[$key] = ($value === null || trim($value) === '') ? $default : trim($value);
        }

        return $out;
    }

    /**
     * The Settings form, checked. A field left out keeps its default (an
     * unticked GIF box posts nothing, which is off); a value out of range is
     * refused with one plain sentence, and nothing is saved. The poll
     * interval is clamped instead (2–30): no wrong answer there is worth
     * refusing.
     *
     * @return array{ok:bool, values?:array<string,?string>, message?:string}
     */
    public static function validate_settings(array $post): array
    {
        $values = [];

        $rule = trim((string) ($post['chat_dm_rule'] ?? self::SETTING_DEFAULTS['chat_dm_rule']));
        if (!in_array($rule, self::DM_RULES, true)) {
            return ['ok' => false, 'message' => 'Pick who can start a direct message.'];
        }
        $values['chat_dm_rule'] = $rule;

        $retention = trim((string) ($post['chat_retention_days'] ?? ''));
        if ($retention === '') {
            $values['chat_retention_days'] = null;
        } elseif (ctype_digit($retention) && (int) $retention >= 1 && (int) $retention <= self::RETENTION_MAX) {
            $values['chat_retention_days'] = (string) (int) $retention;
        } else {
            return ['ok' => false, 'message' => 'Keep messages for 1 to 3,650 days, or leave it blank to keep them forever.'];
        }

        $poll = trim((string) ($post['chat_poll_seconds'] ?? ''));
        $poll = is_numeric($poll) ? (int) $poll : Chat::POLL_DEFAULT;
        $values['chat_poll_seconds'] = (string) max(Chat::POLL_MIN, min(Chat::POLL_MAX, $poll));

        $upload = trim((string) ($post['chat_max_upload_mb'] ?? self::SETTING_DEFAULTS['chat_max_upload_mb']));
        if (!ctype_digit($upload) || (int) $upload < self::UPLOAD_MIN_MB || (int) $upload > self::UPLOAD_MAX_MB) {
            return ['ok' => false, 'message' => 'Set the file size limit between 1 and 50 MB.'];
        }
        $values['chat_max_upload_mb'] = (string) (int) $upload;

        $values['chat_gifs'] = (string) ($post['chat_gifs'] ?? '0') === '1' ? '1' : '0';

        $rating = strtolower(trim((string) ($post['chat_gif_rating'] ?? self::SETTING_DEFAULTS['chat_gif_rating'])));
        if (!in_array($rating, self::GIF_RATINGS, true)) {
            return ['ok' => false, 'message' => 'Pick a GIF rating: G or PG.'];
        }
        $values['chat_gif_rating'] = $rating;

        return ['ok' => true, 'values' => $values];
    }

    /**
     * Saves validated values (validate_settings()'s): every one, or none.
     * Settings::set() writes through the same connection ($core->db), so
     * one transaction holds them all, and a failed write rolls back the
     * ones before it. Not named save_: no request reaches this class, and
     * core's dispatch sweep reads that prefix as a handler.
     */
    public function write_settings(array $values): bool
    {
        $me = $this->access->me();
        $db = $this->core->db;

        $db->begin_transaction();
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, self::SETTING_DEFAULTS)) {
                continue;
            }
            if (!($this->set)($this->core, $key, $value, $me > 0 ? $me : null)) {
                $db->roll_back();
                Settings::forget();

                return false;
            }
        }
        $db->commit();

        return true;
    }

    /* ------------------------------------------------------------- rooms */

    /**
     * One page of the rooms I may manage: every room for a chat admin, only
     * the rooms I administer (chat_members role 'admin', not removed) for a
     * Room Creator.
     *
     * @return array{rows:list<array>, state:array}
     */
    public function rooms(ListView $list, array $src): array
    {
        $where  = ["c.kind = 'room'", 'c.deleted = 0'];
        $params = [];
        $join   = '';

        if (!$this->access->is_chat_admin()) {
            $join          = "JOIN chat_members cm ON cm.conversation_id = c.chat_conversations_id
                                AND cm.user_id = :me AND cm.role = 'admin' AND cm.removed_at IS NULL";
            $params['me']  = $this->access->me();
        }

        $q = ListView::query($src);
        if (Search::has_terms($q)) {
            [$clause, $bind] = Search::where($q, ['c.name', 'c.topic']);
            if ($clause !== '') {
                $where[] = $clause;
                $params += $bind;
            }
        }

        $from  = 'FROM chat_conversations c ' . $join . ' WHERE ' . implode(' AND ', $where);
        $total = (int) ($this->core->db->select('SELECT COUNT(*) AS n ' . $from, $params, true)['n'] ?? 0);
        $state = $list->state($src, $total);

        $rows = $this->core->db->select(
            'SELECT c.chat_conversations_id, c.name, c.topic, c.read_roles, c.post_roles, c.created_at, c.archived_at '
            . $from
            . ' ORDER BY ' . self::order_by(self::ROOM_SORT, $state['sort'], $state['dir'], 'c.chat_conversations_id')
            . ' LIMIT ' . (int) $state['limit'] . ' OFFSET ' . (int) $state['offset'],
            $params
        ) ?: [];

        return ['rows' => $rows, 'state' => $state];
    }

    /** A room I may edit here, or null: live, a room, one I can read and moderate. */
    public function editable_room(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $conv = $this->access->conversation($id);
        if ($conv === null || ($conv['kind'] ?? '') !== 'room') {
            return null;
        }

        return ($this->access->can_read($conv) && $this->access->can_moderate($conv)) ? $conv : null;
    }

    /** @return array<int,string> every live role, id => name */
    public function role_names(): array
    {
        $names = [];
        foreach ($this->core->db->select('SELECT user_roles_id, role_name FROM user_roles WHERE deleted = 0') ?: [] as $row) {
            $names[(int) $row['user_roles_id']] = (string) $row['role_name'];
        }

        return $names;
    }

    /** "Staff, Board" for a stored comma list; $empty when the list is blank. */
    public static function roles_label(string $list, array $names, string $empty): string
    {
        $out = [];
        foreach (explode(',', $list) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $out[] = $names[$id] ?? ('Role ' . $id);
            }
        }

        return $out === [] ? $empty : implode(', ', $out);
    }

    /* ----------------------------------------------------------- reports */

    /**
     * The rooms and groups I run myself (member role 'admin', not removed),
     * for a moderator who is not a chat admin: the only conversations whose
     * reports the Reports screen shows them.
     *
     * @return list<int>
     */
    public function administered_ids(): array
    {
        $me = $this->access->me();
        if ($me < 1) {
            return [];
        }

        // asked by every tab and gate on a screen: once per person per request
        return $this->administered[$me] ??= $this->find_administered_ids($me);
    }

    /** @return list<int> */
    private function find_administered_ids(int $me): array
    {

        $rows = $this->core->db->select(
            "SELECT c.chat_conversations_id AS id
             FROM chat_members m
             JOIN chat_conversations c ON c.chat_conversations_id = m.conversation_id
             WHERE m.user_id = :me AND m.role = 'admin' AND m.removed_at IS NULL
               AND c.deleted = 0 AND c.kind IN ('room', 'group')",
            ['me' => $me]
        ) ?: [];

        $ids = [];
        foreach ($rows as $row) {
            $conv = $this->access->conversation((int) $row['id']);
            if ($conv !== null && $this->access->can_read($conv)) {
                $ids[] = (int) $row['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /* ------------------------------------------------------------- mutes */

    /**
     * One page of the mutes in force now, with the muted person's and the
     * muter's names.
     *
     * @return array{rows:list<array>, state:array}
     */
    public function mutes(ListView $list, array $src): array
    {
        $where  = ['m.lifted_at IS NULL', '(m.until IS NULL OR m.until > :now)'];
        $params = ['now' => date('Y-m-d H:i:s')];

        $q = ListView::query($src);
        if (Search::has_terms($q)) {
            [$clause, $bind] = Search::where($q, ['u.user_first', 'u.user_last', 'm.reason']);
            if ($clause !== '') {
                $where[] = $clause;
                $params += $bind;
            }
        }

        $from  = 'FROM chat_mutes m LEFT JOIN users u ON u.user_id = m.user_id
                  LEFT JOIN users b ON b.user_id = m.muted_by
                  WHERE ' . implode(' AND ', $where);
        $total = (int) ($this->core->db->select('SELECT COUNT(*) AS n ' . $from, $params, true)['n'] ?? 0);
        $state = $list->state($src, $total);

        $rows = $this->core->db->select(
            'SELECT m.chat_mutes_id, m.user_id, m.muted_by, m.until, m.reason, m.created_at,
                    u.user_first, u.user_last, b.user_first AS by_first, b.user_last AS by_last '
            . $from
            . ' ORDER BY ' . self::order_by(self::MUTE_SORT, $state['sort'], $state['dir'], 'm.chat_mutes_id')
            . ' LIMIT ' . (int) $state['limit'] . ' OFFSET ' . (int) $state['offset'],
            $params
        ) ?: [];

        return ['rows' => $rows, 'state' => $state];
    }

    /**
     * Every open account but mine, "Last, First", for the Mute someone
     * picker (core's type-ahead select dresses it).
     *
     * @return array<int,string>
     */
    public function people_options(): array
    {
        $rows = $this->core->db->select(
            'SELECT u.user_id, u.user_first, u.user_last
             FROM users u JOIN user_registry r ON r.user_id = u.user_id
             WHERE r.active = 1 AND r.deleted = 0 AND u.user_id != :me
             ORDER BY u.user_last, u.user_first, u.user_id',
            ['me' => $this->access->me()]
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $name = trim(trim((string) $row['user_last']) . ', ' . trim((string) $row['user_first']), ', ');
            $out[(int) $row['user_id']] = $name !== '' ? $name : Presenter::NOBODY;
        }

        return $out;
    }

    /* ----------------------------------------------------------- helpers */

    /**
     * The ORDER BY for a sort key already validated by ListView::sort(): a
     * key outside $map (which ListView never hands back) still lands on the
     * map's first entry, never in the SQL. $dir is only ever ASC or DESC.
     */
    public static function order_by(array $map, string $key, string $dir, string $id_column): string
    {
        $columns = $map[$key] ?? reset($map);
        $dir     = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';

        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $column . ' ' . $dir;
        }
        $parts[] = $id_column . ' ' . $dir;

        return implode(', ', $parts);
    }
}
