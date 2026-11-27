<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use DateTimeImmutable;
use DateTimeZone;
use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\Export;
use estuaries\ListView;
use estuaries\Search;

/**
 * Exports, as CSV or PDF (core Export), of three kinds:
 *
 *   - room      a whole room, for someone who moderates it (Access::can_moderate);
 *   - personal  any conversation I can read — a DM, a group or a room;
 *   - records   any conversation at all, DMs included, for a Records
 *               Officer, with a reason, and (ticked by default on the form)
 *               a bell to each participant.
 *
 * A Records Officer is a row in chat_records_officers, granted and revoked
 * only by a Super User (grant_officer()/revoke_officer()). It is the one
 * exception to "core admins administer every module": no role implies it,
 * so a Super User or Admin who is not an officer is refused a records
 * export like anyone else.
 *
 * Every export writes its chat_export_log row BEFORE the file is built; if
 * that insert fails, no file is made. chat_export_log is insert only:
 * nothing here or anywhere in the module updates or deletes it
 * (ExportsTest::testNothingUpdatesOrDeletesTheExportLog), Retention
 * included.
 *
 * Messages are read PAGE at a time and presented by Presenter, so a body
 * that will not open reads Presenter::UNREADABLE and attachments come back
 * as their names. Thread replies are included, in time order, each naming
 * its parent's time and author in "Thread of". Deleted messages are left
 * out. The date range is inclusive, in the site's timezone; both ends are
 * optional.
 */
final class Exports
{
    public const KINDS   = ['room', 'personal', 'records'];
    public const FORMATS = ['csv', 'pdf'];

    /** Messages read per query. */
    public const PAGE = 500;

    /** A PDF past this many messages is refused (dompdf builds the whole document in memory); CSV has no cap. */
    public const PDF_MAX = 2000;

    public const REASON_MAX = 500;

    public const CSV_HEADER = ['When (ISO 8601)', 'From', 'Message', 'Thread of', 'Attachments'];
    public const CSV_MIME   = 'text/csv; charset=UTF-8';

    public const NOTICE_TITLE = 'A copy of your conversation was exported';

    public const SIGNED_OUT   = 'Sign in to use chat.';
    public const NOT_OFFICER  = 'Only a records officer can make a records export.';
    public const NOT_SUPER    = 'Only a Super User can do that.';
    public const NOT_MODERATOR = "Only the room's moderators can export the whole room.";
    public const NO_REASON    = 'Say why this conversation is being exported.';
    public const LONG_REASON  = 'Keep the reason to 500 characters.';
    public const BAD_DATE     = 'Pick dates from the calendar, or leave them blank.';
    public const BACKWARD     = 'The start date is after the end date.';
    public const BAD_FORMAT   = 'Pick CSV or PDF.';
    public const TOO_BIG_PDF  = "That's too many messages for a PDF. Pick a shorter date range, or CSV.";
    public const NOT_LOGGED   = "The export couldn't be logged, so it wasn't made. Try again.";
    public const NOT_BUILT    = "The file couldn't be made. Try again, or pick CSV.";
    public const NO_ACCOUNT   = 'Pick a person with an open account.';

    /** The Log screen's sortable columns, and the SQL each sorts by. */
    public const LOG_COLUMNS = ['when' => 'When', 'actor' => 'By', 'kind' => 'Kind'];
    public const LOG_SORT    = [
        'when'  => ['l.created_at'],
        'actor' => ['u.user_last', 'u.user_first'],
        'kind'  => ['l.kind'],
    ];

    public const KIND_LABELS = ['room' => 'Room', 'personal' => 'Personal', 'records' => 'Records'];

    /** Conversations find_conversations() answers at most, and candidates it reads to find them. */
    public const FIND_LIMIT = 20;
    private const FIND_SCAN = 400;

    private Core $core;
    private Access $access;
    private Sealer $sealer;
    private ?CoreNotifications $bells;
    private string $chat_url;
    private ?Presenter $presenter = null;

    public function __construct(Core $core, Access $access, Sealer $sealer, ?CoreNotifications $bells = null, string $chat_url = '/chat')
    {
        $this->core     = $core;
        $this->access   = $access;
        $this->sealer   = $sealer;
        $this->bells    = $bells;
        $this->chat_url = $chat_url;
    }

    /* ----------------------------------------------------------- officers */

    /** Whether this account may run a records export: a chat_records_officers row, nothing else. */
    public function is_officer(int $user_id): bool
    {
        if ($user_id < 1) {
            return false;
        }
        $row = $this->core->db->select(
            'SELECT user_id FROM chat_records_officers WHERE user_id = :u AND revoked_at IS NULL',
            ['u' => $user_id],
            true
        );

        return is_array($row) && $row !== [];
    }

    /**
     * Super User only; granting twice is fine. Someone revoked before is
     * reactivated: their one row gets the new grant, and the revoke is
     * cleared (the row keeps the latest grant and the latest revoke).
     *
     * @return array{ok:bool, message?:string}
     */
    public function grant_officer(int $user_id): array
    {
        $me = $this->access->me();
        if ($me < 1 || !$this->access->is_super_user()) {
            return ['ok' => false, 'message' => self::NOT_SUPER];
        }
        if (!$this->account_open($user_id)) {
            return ['ok' => false, 'message' => self::NO_ACCOUNT];
        }
        if ($this->is_officer($user_id)) {
            return ['ok' => true];
        }

        $past = $this->core->db->select('SELECT user_id FROM chat_records_officers WHERE user_id = :u', ['u' => $user_id], true);
        $ok   = (is_array($past) && $past !== [])
            ? $this->core->db->update(
                'UPDATE chat_records_officers SET granted_by = :by, granted_at = :now, revoked_at = NULL, revoked_by = NULL
                 WHERE user_id = :u',
                ['u' => $user_id, 'by' => $me, 'now' => self::now()]
            )
            : $this->core->db->insert(
                'INSERT INTO chat_records_officers (user_id, granted_by, granted_at) VALUES (:u, :by, :now)',
                ['u' => $user_id, 'by' => $me, 'now' => self::now()]
            );

        return $ok ? ['ok' => true] : ['ok' => false, 'message' => "That couldn't be saved. Try again."];
    }

    /**
     * Super User only. The row stays, marked revoked (who and when), so the
     * Officers screen can list past officers; revoking someone who is not
     * an officer now is fine and changes nothing.
     *
     * @return array{ok:bool, message?:string}
     */
    public function revoke_officer(int $user_id): array
    {
        $me = $this->access->me();
        if ($me < 1 || !$this->access->is_super_user()) {
            return ['ok' => false, 'message' => self::NOT_SUPER];
        }

        $ok = $this->core->db->update(
            'UPDATE chat_records_officers SET revoked_at = :now, revoked_by = :by WHERE user_id = :u AND revoked_at IS NULL',
            ['u' => max(0, $user_id), 'by' => $me, 'now' => self::now()]
        );

        return $ok ? ['ok' => true] : ['ok' => false, 'message' => "That couldn't be saved. Try again."];
    }

    /**
     * The officers now (or, $past, the ones revoked), named, with who
     * granted each and when, and for a past one who revoked it and when;
     * [] for anyone but a Super User.
     *
     * @return list<array{user_id:int, name:string, granted_by:string, granted_at:string, revoked_by:string, revoked_at:string}>
     */
    public function officers(bool $past = false): array
    {
        if (!$this->access->is_super_user()) {
            return [];
        }

        $rows = $this->core->db->select(
            'SELECT user_id, granted_by, granted_at, revoked_by, revoked_at FROM chat_records_officers WHERE '
            . ($past ? 'revoked_at IS NOT NULL ORDER BY revoked_at DESC, user_id' : 'revoked_at IS NULL ORDER BY granted_at, user_id')
        ) ?: [];
        $names = Presenter::lookup_names($this->core, array_merge(
            array_column($rows, 'user_id'), array_column($rows, 'granted_by'), array_column($rows, 'revoked_by')
        ));

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user_id'    => (int) $row['user_id'],
                'name'       => $names[(int) $row['user_id']] ?? Presenter::NOBODY,
                'granted_by' => $names[(int) $row['granted_by']] ?? Presenter::NOBODY,
                'granted_at' => (string) $row['granted_at'],
                'revoked_by' => $row['revoked_by'] !== null ? ($names[(int) $row['revoked_by']] ?? Presenter::NOBODY) : '',
                'revoked_at' => (string) ($row['revoked_at'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Every open account not an officer now (a past one can be granted
     * again), "Last, First", for the
     * grant picker (core's type-ahead select).
     *
     * @return array<int,string>
     */
    public function officer_candidates(): array
    {
        $rows = $this->core->db->select(
            'SELECT u.user_id, u.user_first, u.user_last
             FROM users u JOIN user_registry r ON r.user_id = u.user_id
             LEFT JOIN chat_records_officers o ON o.user_id = u.user_id AND o.revoked_at IS NULL
             WHERE r.active = 1 AND r.deleted = 0 AND o.user_id IS NULL
             ORDER BY u.user_last, u.user_first, u.user_id'
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $name = trim(trim((string) $row['user_last']) . ', ' . trim((string) $row['user_first']), ', ');
            $out[(int) $row['user_id']] = $name !== '' ? $name : Presenter::NOBODY;
        }

        return $out;
    }

    /* ------------------------------------------------------------ exports */

    /** @return array{ok:bool, message?:string, bytes?:string, filename?:string, mime?:string} */
    public function room(int $conversation_id, ?string $from, ?string $to, string $format): array
    {
        if ($this->access->me() < 1) {
            return self::refuse(self::SIGNED_OUT);
        }
        $conv = $this->readable($conversation_id);
        if ($conv === null) {
            return self::refuse(Access::NOT_THERE);
        }
        if (($conv['kind'] ?? '') !== 'room' || !$this->access->can_moderate($conv)) {
            return self::refuse(self::NOT_MODERATOR);
        }

        return $this->export('room', $conv, $from, $to, $format);
    }

    /** @return array{ok:bool, message?:string, bytes?:string, filename?:string, mime?:string} */
    public function personal(int $conversation_id, ?string $from, ?string $to, string $format): array
    {
        if ($this->access->me() < 1) {
            return self::refuse(self::SIGNED_OUT);
        }
        $conv = $this->readable($conversation_id);
        if ($conv === null) {
            return self::refuse(Access::NOT_THERE);
        }

        return $this->export('personal', $conv, $from, $to, $format);
    }

    /**
     * Any live conversation, for a Records Officer (never implied by roles
     * 1 or 2). $notify bells everyone who took part (notify_participants()).
     *
     * @return array{ok:bool, message?:string, bytes?:string, filename?:string, mime?:string}
     */
    public function records(int $conversation_id, ?string $from, ?string $to, string $format, string $reason, bool $notify): array
    {
        $me = $this->access->me();
        if ($me < 1) {
            return self::refuse(self::SIGNED_OUT);
        }
        if (!$this->is_officer($me)) {
            return self::refuse(self::NOT_OFFICER);
        }

        $reason = trim($reason);
        if ($reason === '') {
            return self::refuse(self::NO_REASON);
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            return self::refuse(self::LONG_REASON);
        }

        $conv = $conversation_id > 0 ? $this->access->conversation($conversation_id) : null;
        if ($conv === null) {
            return self::refuse(Access::NOT_THERE);
        }

        return $this->export('records', $conv, $from, $to, $format, $reason, $notify);
    }

    /**
     * Checks the dates and format, logs, builds the file, then (if asked)
     * tells the participants — in that order, so nothing is built that the
     * log does not hold, and nobody is told of a file that was never made.
     * `notified` records the "Tell participants" box as it was ticked.
     */
    private function export(string $kind, array $conv, ?string $from, ?string $to, string $format, string $reason = '', bool $notify = false): array
    {
        $format = strtolower(trim($format));
        if (!in_array($format, self::FORMATS, true)) {
            return self::refuse(self::BAD_FORMAT);
        }

        $range = $this->range($from, $to);
        if (!$range['ok']) {
            return self::refuse($range['message']);
        }

        $id = (int) $conv['chat_conversations_id'];
        if ($format === 'pdf' && $this->count($id, $range) > self::PDF_MAX) {
            return self::refuse(self::TOO_BIG_PDF);
        }

        // core's DB answers false on a failed statement; a driver that
        // throws instead is the same answer here: no log row, no file
        try {
            $logged = $this->core->db->insert(
                'INSERT INTO chat_export_log (actor, kind, conversation_id, date_from, date_to, format, reason, notified, created_at)
                 VALUES (:actor, :kind, :c, :from, :to, :format, :reason, :notified, :now)',
                [
                    'actor'    => $this->access->me(),
                    'kind'     => $kind,
                    'c'        => $id,
                    'from'     => $range['from'],
                    'to'       => $range['to'],
                    'format'   => $format,
                    'reason'   => $reason,
                    // what was asked for: written before the file (and so
                    // before the bells, which follow a built file)
                    'notified' => $notify ? 1 : 0,
                    'now'      => self::now(),
                ]
            );
        } catch (\Throwable) {
            $logged = false;
        }
        if (!$logged) {
            return self::refuse(self::NOT_LOGGED);
        }

        $label = $this->labels([$conv])[$id] ?? 'A conversation';

        // the participants hear of it only once there is a file; the log
        // row (written above) records what was asked, built or not
        try {
            $file = $this->build($kind, $conv, $label, $range, $format, $reason);
        } catch (\Throwable) {
            return self::refuse(self::NOT_BUILT);
        }

        if ($notify) {
            $this->notify_participants($conv, $label, $range);
        }

        return ['ok' => true] + $file;
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    private function build(string $kind, array $conv, string $label, array $range, string $format, string $reason): array
    {
        $id   = (int) $conv['chat_conversations_id'];
        $base = 'chat ' . self::file_label($conv) . ' ' . date('Y-m-d');

        if ($format === 'csv') {
            return ['bytes' => $this->csv($id, $range), 'filename' => Export::filename($base, 'csv'), 'mime' => self::CSV_MIME];
        }

        $meta = [
            'Dates'       => self::range_text($range),
            'Exported'    => $this->display(self::now(), 'M j, Y g:i a'),
            'Exported by' => Presenter::lookup_names($this->core, [$this->access->me()])[$this->access->me()] ?? Presenter::NOBODY,
        ];
        if ($kind === 'records') {
            $meta['Reason'] = $reason;
        }

        $rows = [];
        foreach ($this->rows($id, $range) as $row) {
            $rows[] = [
                'when'        => $this->display($row['created_at'], 'M j, Y g:i a'),
                'from'        => $row['from'],
                'message'     => $row['message'],
                'thread_of'   => $row['thread_of_display'],
                'attachments' => $row['attachments'],
            ];
        }

        return [
            'bytes'    => Export::to_pdf($label, self::pdf_rows($rows), $meta, ['css' => self::PDF_CSS]),
            'filename' => Export::filename($base, 'pdf'),
            'mime'     => Export::PDF_MIME,
        ];
    }

    /** Element selectors only: clean_html() strips every class and id, so the columns are picked by position. */
    private const PDF_CSS = 'th { text-align: left; background: #eef2f5; } td:first-child { white-space: nowrap; width: 22%; } td:first-child + td { width: 20%; }';

    /**
     * The PDF's body: one table row a message, every value escaped text
     * (a message is never markup), line breaks kept.
     *
     * @param list<array{when:string, from:string, message:string, thread_of:string, attachments:list<string>}> $rows
     */
    public static function pdf_rows(array $rows): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($rows === []) {
            return '<p>No messages in this range.</p>';
        }

        $html = '<table><thead><tr><th>When</th><th>From</th><th>Message</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $cell = '';
            if ($r['thread_of'] !== '') {
                $cell .= '<p style="font-style: italic">Reply in the thread of ' . $e($r['thread_of']) . '</p>';
            }
            $cell .= '<p>' . nl2br($e($r['message']), false) . '</p>';
            if ($r['attachments'] !== []) {
                $cell .= '<p style="font-style: italic">Attachments: ' . $e(implode(', ', $r['attachments'])) . '</p>';
            }
            $html .= '<tr><td>' . $e($r['when']) . '</td><td>' . $e($r['from']) . '</td><td>' . $cell . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /** The CSV: a BOM for Excel, the header, one row a message, every cell through csv_safe(). */
    private function csv(int $conversation_id, array $range): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        // escape: '' on every call: PHP's default backslash escape writes a
        // cell ending in \ that no spreadsheet reads back (Conference's
        // roster export, fputcsv deprecation)
        fputcsv($out, self::CSV_HEADER, escape: '');
        foreach ($this->rows($conversation_id, $range) as $row) {
            $cells = array_map([self::class, 'csv_safe'], [
                $this->iso($row['created_at']),
                $row['from'],
                $row['message'],
                $row['thread_of'],
                implode('; ', $row['attachments']),
            ]);
            fputcsv($out, $cells, escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * A spreadsheet runs a cell that starts with = + - @ (or a tab or CR
     * before one) as a formula: an apostrophe makes it text. The last thing
     * done to every cell (Conference's Roster::csv_safe()).
     */
    public static function csv_safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }

    /**
     * The conversation's live messages in the range, oldest first, PAGE at a
     * time, presented (opened, mentions as names, attachments as names),
     * each naming its thread's parent.
     *
     * @return \Generator<array{created_at:string, from:string, message:string, thread_of:string, thread_of_display:string, attachments:list<string>}>
     */
    private function rows(int $conversation_id, array $range): \Generator
    {
        [$where, $params] = self::range_where($conversation_id, $range);
        $after = 0;

        while (true) {
            $batch = $this->core->db->select(
                'SELECT * FROM chat_messages WHERE ' . $where . ' AND chat_messages_id > :after
                 ORDER BY chat_messages_id LIMIT ' . self::PAGE,
                $params + ['after' => $after]
            ) ?: [];
            if ($batch === []) {
                return;
            }

            $presented = $this->presenter()->messages($batch);
            $parents   = $this->parents($batch);

            foreach ($batch as $i => $raw) {
                $m      = $presented[$i];
                $parent = $parents[(int) $raw['parent_id']] ?? null;

                yield [
                    'created_at'        => (string) $raw['created_at'],
                    'from'              => (string) $m['name'],
                    'message'           => (string) $m['body'],
                    'thread_of'         => $parent !== null ? $this->iso($parent['created_at']) . ', ' . $parent['name'] : '',
                    'thread_of_display' => $parent !== null ? $parent['name'] . ', ' . $this->display($parent['created_at'], 'M j, Y g:i a') : '',
                    'attachments'       => array_map(static fn(array $f): string => (string) $f['name'], (array) $m['attachments']),
                ];
                $after = (int) $raw['chat_messages_id'];
            }

            if (count($batch) < self::PAGE) {
                return;
            }
        }
    }

    /**
     * The parents of a batch's replies (deleted ones too: a reply still
     * names the thread it was in), each with its author's name.
     *
     * @return array<int,array{created_at:string, name:string}>
     */
    private function parents(array $batch): array
    {
        $ids = [];
        foreach ($batch as $raw) {
            $p = (int) ($raw['parent_id'] ?? 0);
            if ($p > 0) {
                $ids[$p] = $p;
            }
        }
        if ($ids === []) {
            return [];
        }

        $params = [];
        $in     = [];
        foreach (array_values($ids) as $i => $id) {
            $in[]             = ':p' . $i;
            $params['p' . $i] = $id;
        }
        $rows  = $this->core->db->select(
            'SELECT chat_messages_id, user_id, created_at FROM chat_messages WHERE chat_messages_id IN (' . implode(', ', $in) . ')',
            $params
        ) ?: [];
        $names = $this->presenter()->names(array_column($rows, 'user_id'));

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['chat_messages_id']] = [
                'created_at' => (string) $row['created_at'],
                'name'       => $names[(int) $row['user_id']] ?? Presenter::NOBODY,
            ];
        }

        return $out;
    }

    private function count(int $conversation_id, array $range): int
    {
        [$where, $params] = self::range_where($conversation_id, $range);

        return (int) ($this->core->db->select('SELECT COUNT(*) AS n FROM chat_messages WHERE ' . $where, $params, true)['n'] ?? 0);
    }

    /** @return array{0:string, 1:array} live messages of the conversation, inside the range */
    private static function range_where(int $conversation_id, array $range): array
    {
        $where  = ['conversation_id = :c', 'deleted_at IS NULL'];
        $params = ['c' => $conversation_id];
        if ($range['start'] !== null) {
            $where[]         = 'created_at >= :start';
            $params['start'] = $range['start'];
        }
        if ($range['end'] !== null) {
            $where[]       = 'created_at < :end';
            $params['end'] = $range['end'];
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * The form's dates (Y-m-d, either blank), as the inclusive range they
     * mean in the site's timezone: start is the first day's midnight, end
     * the midnight after the last day, both as stored server times.
     *
     * @return array{ok:bool, message?:string, from?:?string, to?:?string, start?:?string, end?:?string}
     */
    private function range(?string $from, ?string $to): array
    {
        $zone   = $this->zone();
        $server = new DateTimeZone(date_default_timezone_get());

        $days = [];
        foreach (['from' => $from, 'to' => $to] as $key => $value) {
            $value = trim((string) $value);
            if ($value === '') {
                $days[$key] = null;
                continue;
            }
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
            if ($day === false || $day->format('Y-m-d') !== $value) {
                return ['ok' => false, 'message' => self::BAD_DATE];
            }
            $days[$key] = $day;
        }

        if ($days['from'] !== null && $days['to'] !== null && $days['from'] > $days['to']) {
            return ['ok' => false, 'message' => self::BACKWARD];
        }

        return [
            'ok'    => true,
            'from'  => $days['from']?->format('Y-m-d'),
            'to'    => $days['to']?->format('Y-m-d'),
            'start' => $days['from']?->setTimezone($server)->format('Y-m-d H:i:s'),
            'end'   => $days['to']?->modify('+1 day')->setTimezone($server)->format('Y-m-d H:i:s'),
        ];
    }

    private static function range_text(array $range): string
    {
        $fmt = static fn(?string $d): string => $d === null ? '' : (string) date('M j, Y', (int) strtotime($d . ' 12:00'));

        return match (true) {
            $range['from'] !== null && $range['to'] !== null => $fmt($range['from']) . ' to ' . $fmt($range['to']),
            $range['from'] !== null                          => 'From ' . $fmt($range['from']),
            $range['to'] !== null                            => 'Up to ' . $fmt($range['to']),
            default                                          => 'Every message',
        };
    }

    /**
     * One bell each for everyone who wrote in the range and, for a DM or
     * group, everyone in it now — open accounts only, never the officer.
     * The token is the conversation's own (chat_c{id}_u{user}), so opening
     * the conversation clears it.
     */
    private function notify_participants(array $conv, string $label, array $range): void
    {
        $id = (int) $conv['chat_conversations_id'];
        [$where, $params] = self::range_where($id, $range);

        $people = [];
        foreach ($this->core->db->select('SELECT DISTINCT user_id FROM chat_messages WHERE ' . $where, $params) ?: [] as $row) {
            $people[(int) $row['user_id']] = true;
        }
        if (($conv['kind'] ?? '') !== 'room') {
            foreach ($this->core->db->select(
                'SELECT user_id FROM chat_members WHERE conversation_id = :c AND removed_at IS NULL',
                ['c' => $id]
            ) ?: [] as $row) {
                $people[(int) $row['user_id']] = true;
            }
        }
        unset($people[$this->access->me()]);

        $content = $label . ' was exported by the records officer'
            . ($range['from'] !== null || $range['to'] !== null ? ' (' . self::range_text($range) . ')' : '') . '.';
        $link = rtrim($this->chat_url, '/') . '/m~/c/' . $id;

        $ids = array_keys($people);
        sort($ids);
        foreach ($ids as $uid) {
            if (!$this->account_open($uid)) {
                continue;
            }
            $this->bells()->add_notification(0, self::NOTICE_TITLE, $content, [$uid], $link, 'Open', 'chat_c' . $id . '_u' . $uid);
        }
    }

    /* ------------------------------------------------ finding and naming */

    /**
     * For a Records Officer picking "any conversation": rooms and named
     * groups whose name matches, and conversations with a member whose name
     * matches, filtered (Search::matches()) on their full labels so every
     * word must appear. [] for anyone else.
     *
     * @return list<array{id:int, kind:string, label:string}>
     */
    public function find_conversations(string $q): array
    {
        if (!$this->is_officer($this->access->me()) || !Search::has_terms($q)) {
            return [];
        }

        $ids = [];

        [$clause, $params] = Search::where($q, ['c.name'], 'n');
        if ($clause !== '') {
            foreach ($this->core->db->select(
                'SELECT c.chat_conversations_id FROM chat_conversations c WHERE c.deleted = 0 AND ' . $clause
                . ' ORDER BY c.chat_conversations_id DESC LIMIT ' . self::FIND_SCAN,
                $params
            ) ?: [] as $row) {
                $ids[(int) $row['chat_conversations_id']] = true;
            }
        }

        // a member matching any one word; the label check below wants them all
        $words = preg_split('/\s+/', trim(str_replace('"', ' ', $q))) ?: [];
        foreach (array_slice(array_values(array_filter($words, static fn(string $w): bool => Search::has_terms($w))), 0, 5) as $i => $word) {
            [$clause, $params] = Search::where($word, ['u.user_first', 'u.user_last'], 'w' . $i);
            if ($clause === '') {
                continue;
            }
            foreach ($this->core->db->select(
                'SELECT DISTINCT m.conversation_id FROM chat_members m
                 JOIN users u ON u.user_id = m.user_id
                 JOIN chat_conversations c ON c.chat_conversations_id = m.conversation_id
                 WHERE c.deleted = 0 AND ' . $clause . '
                 ORDER BY m.conversation_id DESC LIMIT ' . self::FIND_SCAN,
                $params
            ) ?: [] as $row) {
                $ids[(int) $row['conversation_id']] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $keys = array_keys($ids);
        rsort($keys);
        $keys = array_slice($keys, 0, self::FIND_SCAN);

        [$in, $params] = self::in_list($keys, 'c');
        $convs = $this->core->db->select(
            'SELECT * FROM chat_conversations WHERE chat_conversations_id IN (' . $in . ') ORDER BY chat_conversations_id DESC',
            $params
        ) ?: [];
        $labels = $this->labels($convs);

        $out = [];
        foreach ($convs as $conv) {
            $id = (int) $conv['chat_conversations_id'];
            if (!Search::matches($q, [$labels[$id] ?? ''])) {
                continue;
            }
            $out[] = ['id' => $id, 'kind' => (string) $conv['kind'], 'label' => $labels[$id] ?? ''];
            if (count($out) >= self::FIND_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /**
     * What a conversation is called on the records screens and in a bell:
     * a room's name, "Direct message: A and B", "Group: A, B, C" (or the
     * group's own name). Everyone ever in a DM; who is in a group now.
     * Two queries however many there are.
     *
     * @return array<int,string> conversation id => label
     */
    public function labels(array $convs): array
    {
        $members = [];
        $want    = [];
        foreach ($convs as $conv) {
            if (($conv['kind'] ?? '') !== 'room') {
                $want[] = (int) $conv['chat_conversations_id'];
            }
        }
        if ($want !== []) {
            [$in, $params] = self::in_list($want, 'm');
            foreach ($this->core->db->select(
                'SELECT conversation_id, user_id, removed_at FROM chat_members WHERE conversation_id IN (' . $in . ') ORDER BY chat_members_id',
                $params
            ) ?: [] as $row) {
                $members[(int) $row['conversation_id']][] = $row;
            }
        }

        $kinds = [];
        foreach ($convs as $conv) {
            $kinds[(int) $conv['chat_conversations_id']] = (string) $conv['kind'];
        }
        $ids = [];
        foreach ($members as $cid => $list) {
            foreach ($list as $row) {
                if ($kinds[$cid] === 'dm' || $row['removed_at'] === null) {
                    $ids[] = (int) $row['user_id'];
                }
            }
        }
        $names = Presenter::lookup_names($this->core, $ids);

        $out = [];
        foreach ($convs as $conv) {
            $id   = (int) $conv['chat_conversations_id'];
            $kind = (string) $conv['kind'];
            $name = trim((string) ($conv['name'] ?? ''));

            if ($kind === 'room') {
                $out[$id] = $name !== '' ? $name : 'A room';
                continue;
            }

            $who = [];
            foreach ($members[$id] ?? [] as $row) {
                if ($kind === 'dm' || $row['removed_at'] === null) {
                    $who[(int) $row['user_id']] = $names[(int) $row['user_id']] ?? Presenter::NOBODY;
                }
            }
            $who = array_values($who);

            if ($kind === 'dm') {
                $out[$id] = 'Direct message: ' . ($who === [] ? Presenter::NOBODY : implode(' and ', $who));
            } else {
                $out[$id] = 'Group: ' . ($name !== '' ? $name : ($who === [] ? Presenter::NOBODY : implode(', ', $who)));
            }
        }

        return $out;
    }

    /* ---------------------------------------------------------------- log */

    /**
     * The export log, newest first, for a Super User; nothing for anyone
     * else. With a ListView, one searched, sorted page of it.
     *
     * @return array{rows:list<array>, state:?array}
     */
    public function log(?ListView $list = null, array $src = []): array
    {
        if ($this->access->me() < 1 || !$this->access->is_super_user()) {
            return ['rows' => [], 'state' => $list?->state($src, 0)];
        }

        $where  = ['1 = 1'];
        $params = [];
        $q      = ListView::query($src);
        if (Search::has_terms($q)) {
            [$clause, $bind] = Search::where($q, ['u.user_first', 'u.user_last', 'l.reason', 'l.kind']);
            if ($clause !== '') {
                $where[] = $clause;
                $params += $bind;
            }
        }

        // every statement naming the log is a whole INSERT or SELECT in
        // one literal (ExportsTest::testOnlyExportsInsertsOrSelectsTheLog)
        $filter = implode(' AND ', $where);
        $state  = null;
        $limit  = '';
        $order  = 'l.created_at DESC, l.chat_export_log_id DESC';
        if ($list !== null) {
            $total = (int) ($this->core->db->select(
                'SELECT COUNT(*) AS n FROM chat_export_log l LEFT JOIN users u ON u.user_id = l.actor WHERE ' . $filter,
                $params,
                true
            )['n'] ?? 0);
            $state = $list->state($src, $total);
            $order = Manage::order_by(self::LOG_SORT, $state['sort'], $state['dir'], 'l.chat_export_log_id');
            $limit = ' LIMIT ' . (int) $state['limit'] . ' OFFSET ' . (int) $state['offset'];
        }

        $rows = $this->core->db->select(
            'SELECT l.*, u.user_first, u.user_last FROM chat_export_log l LEFT JOIN users u ON u.user_id = l.actor WHERE '
            . $filter . ' ORDER BY ' . $order . $limit,
            $params
        ) ?: [];

        // one query for the page's conversations; a deleted one still has
        // its row (deleted = 1), so it is named all the same
        $labels = [];
        $cids   = array_values(array_unique(array_map('intval', array_column($rows, 'conversation_id'))));
        if ($cids !== []) {
            [$in, $bind] = self::in_list($cids, 'c');
            $labels = $this->labels($this->core->db->select(
                'SELECT * FROM chat_conversations WHERE chat_conversations_id IN (' . $in . ')',
                $bind
            ) ?: []);
        }

        $out = [];
        foreach ($rows as $row) {
            $name  = trim(((string) ($row['user_first'] ?? '')) . ' ' . ((string) ($row['user_last'] ?? '')));
            $out[] = $row + [
                'actor_name'   => $name !== '' ? $name : Presenter::NOBODY,
                'kind_label'   => self::KIND_LABELS[(string) $row['kind']] ?? (string) $row['kind'],
                'conversation' => $labels[(int) $row['conversation_id']] ?? 'A deleted conversation',
                'dates'        => self::range_text(['from' => $row['date_from'] ?: null, 'to' => $row['date_to'] ?: null]),
            ];
        }

        return ['rows' => $out, 'state' => $state];
    }

    /* ------------------------------------------------------------ helpers */

    /** A live conversation I can read, or null (not there, or not mine: the same answer). */
    private function readable(int $id): ?array
    {
        $conv = $id > 0 ? $this->access->conversation($id) : null;

        return ($conv !== null && $this->access->can_read($conv)) ? $conv : null;
    }

    private function account_open(int $user_id): bool
    {
        if ($user_id < 1) {
            return false;
        }
        $row = $this->core->db->select('SELECT active, deleted FROM user_registry WHERE user_id = :u', ['u' => $user_id], true);

        return is_array($row) && $row !== [] && (int) $row['active'] === 1 && (int) $row['deleted'] === 0;
    }

    /** A file name's middle: a room's name; never the people in a DM or group. */
    private static function file_label(array $conv): string
    {
        return match ((string) ($conv['kind'] ?? '')) {
            'room'  => trim((string) $conv['name']) !== '' ? (string) $conv['name'] : 'room',
            'dm'    => 'direct message',
            default => 'group',
        };
    }

    /** A stored server time as ISO 8601 in the site's timezone. */
    private function iso(string $stored): string
    {
        $ts = strtotime($stored);

        return $ts === false ? '' : (new DateTimeImmutable('@' . $ts))->setTimezone($this->zone())->format('c');
    }

    private function display(string $stored, string $format): string
    {
        $ts = strtotime($stored);

        return $ts === false ? '' : (new DateTimeImmutable('@' . $ts))->setTimezone($this->zone())->format($format);
    }

    private function zone(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) ($this->core->config['timezone'] ?? 'America/New_York'));
        } catch (\Throwable) {
            return new DateTimeZone('America/New_York');
        }
    }

    /** @return array{0:string, 1:array<string,int>} ":x0, :x1" and its values */
    private static function in_list(array $ids, string $prefix): array
    {
        $in     = [];
        $params = [];
        foreach (array_values($ids) as $i => $id) {
            $in[]                  = ':' . $prefix . $i;
            $params[$prefix . $i] = (int) $id;
        }

        return [implode(', ', $in), $params];
    }

    private function presenter(): Presenter
    {
        return $this->presenter ??= new Presenter($this->core, $this->sealer, $this->access);
    }

    private function bells(): CoreNotifications
    {
        return $this->bells ??= new CoreNotifications($this->core, [], [], $this->core->session);
    }

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
