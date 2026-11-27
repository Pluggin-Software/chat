<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\CoreUploads;
use estuaries\Flood;
use estuaries\Settings;

/**
 * Files attached to messages, stored sealed.
 *
 * An upload is checked (who may post, PHP's own error, the size setting, an
 * extension the site allows and Chat knows how to check, and contents that
 * finfo agrees are that kind of file), then its bytes are sealed with the
 * server's secrets.key (Sealer::seal_bytes()) and written under
 * {uploads}/chat/ with a random name and no extension, through a temp file
 * and a rename so a reader never sees half a file. The folder carries its
 * own "Require all denied" .htaccess on top of web/.htaccess's rule for
 * uploads; what is in it is ciphertext anyway. The original name is sealed
 * in its row. Nothing is ever served from the folder: rout_file asks
 * fetch()/response(), which open the file only for a reader of its
 * conversation (and, before it is sent, only for the person who uploaded it).
 *
 * Sealing base64-encodes, so a file takes about 1.33 times its size on disk
 * and in memory while it is sealed or opened.
 *
 * A row with message_id 0 is uploaded but not sent yet; Messages::send()
 * links it, Messages::delete() removes it with its message, and
 * delete_unsent_older_than() is Retention's sweep for the ones never sent.
 */
final class Attachments
{
    public const FOLDER = 'chat';

    /** What every refusal of a file someone may not have, or that is not there, answers. */
    public const NOT_FOUND = 'Not found';

    /** Shown inline (Content-Disposition: inline) and drawn as a picture by the page. */
    public const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * The extensions Chat can check, each with the mime family finfo must
     * report for it (a prefix ending in "/", or a list of whole types). An
     * extension the site allows that is not here is refused: there is no
     * check to make for it. Nothing that runs or renders as a page (php,
     * html, svg, js) is here, whatever the site allows, and agrees() refuses
     * a markup or script mime under any family (FORBIDDEN_MIMES).
     */
    public const FAMILIES = [
        'png'  => 'image/', 'jpg' => 'image/', 'jpeg' => 'image/', 'gif' => 'image/', 'webp' => 'image/',
        'bmp'  => 'image/', 'tif' => 'image/', 'tiff' => 'image/',
        'pdf'  => ['application/pdf'],
        'doc'  => 'application/', 'docx' => 'application/', 'xls' => 'application/', 'xlsx' => 'application/',
        'ppt'  => 'application/', 'pptx' => 'application/', 'odt' => 'application/', 'ods' => 'application/',
        'odp'  => 'application/', 'zip' => 'application/',
        'txt'  => ['text/plain'],
        'csv'  => ['text/plain', 'text/csv'],
    ];

    /** Never stored, whatever the extension: these render or run. Also anything with javascript/ecmascript in it, and any *xml but OOXML and ODF. */
    public const FORBIDDEN_MIMES = ['text/html', 'application/xhtml+xml', 'text/x-php', 'application/x-httpd-php', 'application/x-php'];

    /** The office types that carry "xml" in their name and are still allowed. */
    public const OFFICE_XML_PREFIXES = ['application/vnd.openxmlformats-officedocument.', 'application/vnd.oasis.opendocument.'];

    /** Files one person may upload in FLOOD_WINDOW seconds (Flood event FLOOD_EVENT). */
    public const FLOOD_EVENT  = 'chat_upload';
    public const FLOOD_LIMIT  = 30;
    public const FLOOD_WINDOW = 600;
    public const TOO_FAST     = "You're uploading too fast — wait a few minutes.";

    /** config/config.default.php's list, for a site whose config names none. */
    public const DEFAULT_ALLOWED = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'txt', 'ppt', 'pptx', 'docx', 'xlsx'];

    /** An original name is kept to this many characters. */
    public const NAME_MAX = 200;

    public const NO_FILE     = 'Choose a file to attach.';
    public const NOT_ARRIVED = "The file didn't arrive — try again.";
    public const WRONG_KIND  = "That kind of file can't be attached.";
    public const MISMATCH    = "That file isn't the kind its name says.";
    public const EMPTY_FILE  = 'That file is empty.';
    public const NOT_SAVED   = "The file couldn't be saved — try again.";

    private Core $core;
    private Access $access;
    private Sealer $sealer;

    /** is_uploaded_file(), unless a test hands in its own. */
    private $is_upload;

    /** ini_get(), unless a test hands in its own. */
    private $ini_get;

    private ?Flood $flood;

    public function __construct(Core $core, Access $access, Sealer $sealer, ?callable $is_upload = null, ?Flood $flood = null, ?callable $ini_get = null)
    {
        $this->core      = $core;
        $this->access    = $access;
        $this->sealer    = $sealer;
        $this->is_upload = $is_upload ?? 'is_uploaded_file';
        $this->flood     = $flood;
        $this->ini_get   = $ini_get ?? 'ini_get';
    }

    /**
     * The limit in MB that a file can actually arrive under: the
     * chat_max_upload_mb setting, lowered to PHP's upload_max_filesize and
     * to post_max_size less 1 MB for the rest of the form (a limit of 0 or
     * less in php.ini is none). Never under 1.
     */
    public function max_mb(): int
    {
        $set = Settings::get($this->core, 'chat_max_upload_mb');
        $mb  = ($set === null || trim($set) === '') ? Chat::UPLOAD_DEFAULT_MB : (int) $set;
        $mb  = $mb > 0 ? $mb : Chat::UPLOAD_DEFAULT_MB;

        $mib    = 1024 * 1024;
        $upload = self::ini_bytes((string) ($this->ini_get)('upload_max_filesize'));
        $post   = self::ini_bytes((string) ($this->ini_get)('post_max_size'));
        if ($upload > 0) {
            $mb = min($mb, intdiv($upload, $mib));
        }
        if ($post > 0) {
            $mb = min($mb, intdiv(max(0, $post - $mib), $mib));
        }

        return max(1, $mb);
    }

    /** PHP's shorthand ("2M", "1G", "512K", "1048576") in bytes; 0 for blank, negative for "-1". */
    public static function ini_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^(-?\d+)\s*([kKmMgG]?)$/', $value, $m) !== 1) {
            return 0;
        }

        $n = (int) $m[1];

        return match (strtolower($m[2])) {
            'k'     => $n * 1024,
            'm'     => $n * 1024 * 1024,
            'g'     => $n * 1024 * 1024 * 1024,
            default => $n,
        };
    }

    /** The words the page and the server both refuse an oversized file with. */
    public function too_big(): string
    {
        return 'That file is over ' . $this->max_mb() . ' MB.';
    }

    /**
     * @param array $file one $_FILES entry
     * @return array{ok:bool, message?:string, id?:int, name?:string, mime?:string, size?:int}
     */
    public function upload(int $conversation_id, array $file): array
    {
        $refused = $this->may_post($conversation_id);
        if ($refused !== null) {
            return self::refuse($refused);
        }

        if (!$this->flood_allows()) {
            return self::refuse(self::TOO_FAST);
        }

        if (is_array($file['name'] ?? null) || !isset($file['error'])) {
            return self::refuse(self::NO_FILE);
        }

        $error = (int) $file['error'];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return self::refuse(self::NO_FILE);
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return self::refuse($this->too_big());
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp) || !($this->is_upload)($tmp)) {
            return self::refuse(self::NOT_ARRIVED);
        }

        $size = max((int) @filesize($tmp), (int) ($file['size'] ?? 0));
        if ($size > $this->max_bytes()) {
            return self::refuse($this->too_big());
        }
        if ($size === 0) {
            return self::refuse(self::EMPTY_FILE);
        }

        $name = self::clean_name((string) ($file['name'] ?? ''));
        $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!$this->allowed_extension($ext)) {
            return self::refuse(self::WRONG_KIND);
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!self::agrees($ext, $mime)) {
            return self::refuse(self::MISMATCH);
        }

        $bytes = @file_get_contents($tmp);
        if (!is_string($bytes)) {
            return self::refuse(self::NOT_ARRIVED);
        }

        return $this->write($conversation_id, $bytes, $name, $mime);
    }

    /**
     * Bytes that did not arrive as a browser upload (the GIF pick): the same
     * who-may-post, flood and size rules, and pictures only — $mime must be
     * one of IMAGE_MIMES and what finfo finds in the bytes.
     *
     * @return array{ok:bool, message?:string, id?:int, name?:string, mime?:string, size?:int}
     */
    public function store_bytes(int $conversation_id, string $bytes, string $original_name, string $mime): array
    {
        $refused = $this->may_post($conversation_id);
        if ($refused !== null) {
            return self::refuse($refused);
        }
        if (!$this->flood_allows()) {
            return self::refuse(self::TOO_FAST);
        }
        if (strlen($bytes) > $this->max_bytes()) {
            return self::refuse($this->too_big());
        }
        if ($bytes === '') {
            return self::refuse(self::EMPTY_FILE);
        }
        if (!in_array($mime, self::IMAGE_MIMES, true)) {
            return self::refuse(self::WRONG_KIND);
        }
        if ((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
            return self::refuse(self::MISMATCH);
        }

        return $this->write($conversation_id, $bytes, self::clean_name($original_name), $mime);
    }

    /**
     * The opened bytes and the row (its `name` opened) when I may read it:
     * a reader of its conversation once it is sent, only its uploader
     * before; never a deleted message's.
     *
     * @return array{0:string, 1:array}|null
     */
    public function fetch(int $attachment_id): ?array
    {
        $row = $this->readable_row($attachment_id);
        if ($row === null) {
            return null;
        }

        $path = $this->folder() . '/' . $row['stored_name'];
        if (!is_file($path)) {
            return null;
        }

        $stored = @file_get_contents($path);
        $bytes  = is_string($stored) ? $this->sealer->open_bytes($stored) : null;
        if ($bytes === null) {
            return null;
        }

        $row['name'] = $this->sealer->open((string) $row['original_name']) ?? 'file';

        return [$bytes, $row];
    }

    /**
     * What rout_file sends: status, headers and body. Anyone who may not
     * have the file, and an id that is not there, get the same plain 404.
     *
     * @return array{status:int, headers:list<string>, body:string}
     */
    public function response(int $attachment_id): array
    {
        $found = $attachment_id > 0 ? $this->fetch($attachment_id) : null;
        if ($found === null) {
            return [
                'status'  => 404,
                'headers' => ['Content-Type: text/plain; charset=utf-8', 'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store'],
                'body'    => self::NOT_FOUND,
            ];
        }

        [$bytes, $row] = $found;
        $mime = (string) $row['mime'];

        if (in_array($mime, self::IMAGE_MIMES, true)) {
            $disposition = 'inline';
        } else {
            $fallback    = (string) preg_replace('/[^A-Za-z0-9._ -]/u', '_', (string) $row['name']);
            $disposition = 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode((string) $row['name']);
        }

        return [
            'status'  => 200,
            'headers' => [
                'Content-Type: ' . $mime,
                'X-Content-Type-Options: nosniff',
                "Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
                'Cache-Control: private, no-store',
                'Content-Disposition: ' . $disposition,
                'Content-Length: ' . strlen($bytes),
            ],
            'body'    => $bytes,
        ];
    }

    /**
     * The files of a page of messages, names opened, in one query however
     * many messages there are. The caller has already checked I may read
     * the messages.
     *
     * @return array<int, list<array{id:int, name:string, mime:string, size:int, is_image:bool}>>
     */
    public function for_messages(array $message_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $message_ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        [$in, $params] = self::in_list($ids, 'm');

        $rows = $this->core->db->select(
            'SELECT chat_attachments_id, message_id, original_name, mime, size FROM chat_attachments
             WHERE message_id IN (' . $in . ')
             ORDER BY chat_attachments_id',
            $params
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $mime = (string) $row['mime'];
            $out[(int) $row['message_id']][] = [
                'id'       => (int) $row['chat_attachments_id'],
                'name'     => $this->sealer->open((string) $row['original_name']) ?? 'file',
                'mime'     => $mime,
                'size'     => (int) $row['size'],
                'is_image' => in_array($mime, self::IMAGE_MIMES, true),
            ];
        }

        return $out;
    }

    /** The message's files, gone from disk and from the table. */
    public function delete_for_message(int $message_id): void
    {
        if ($message_id < 1) {
            return;
        }

        $rows = $this->core->db->select(
            'SELECT chat_attachments_id, stored_name FROM chat_attachments WHERE message_id = :m',
            ['m' => $message_id]
        ) ?: [];

        $this->remove($rows);
    }

    /**
     * Retention's sweep: files uploaded more than $seconds ago and never
     * sent. Answers how many went.
     */
    public function delete_unsent_older_than(int $seconds): int
    {
        $rows = $this->core->db->select(
            'SELECT chat_attachments_id, stored_name FROM chat_attachments
             WHERE message_id = 0 AND created_at < :cutoff',
            ['cutoff' => date('Y-m-d H:i:s', time() - max(0, $seconds))]
        ) ?: [];

        return $this->remove($rows);
    }

    /** {app_root}{site_upload_directory}/chat, made if missing, with its "Require all denied" .htaccess. */
    public function folder(): string
    {
        $uploads = CoreUploads::safe_folder($this->core->config['site_upload_directory'] ?? null) ?? '/assets/uploads';
        $dir     = rtrim((string) $this->core->app_root, '/') . $uploads . '/' . self::FOLDER;

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $htaccess = $dir . '/.htaccess';
        if (is_dir($dir) && !is_file($htaccess)) {
            @file_put_contents($htaccess, "# Chat's sealed files are served only through the chat page (rout_file).\nRequire all denied\n");
        }

        return $dir;
    }

    /* ---------------------------------------------------------- helpers */

    private function write(int $conversation_id, string $bytes, string $name, string $mime): array
    {
        try {
            $sealed      = $this->sealer->seal_bytes($bytes);
            $sealed_name = $this->sealer->seal($name);
        } catch (\RuntimeException $e) {
            return self::refuse($e->getMessage());
        }

        $dir = $this->folder();
        if (!is_dir($dir)) {
            return self::refuse(self::NOT_SAVED);
        }

        $stored = bin2hex(random_bytes(16));
        $path   = $dir . '/' . $stored;
        $tmp    = $path . '.tmp' . bin2hex(random_bytes(4));

        if (@file_put_contents($tmp, $sealed) === false || !@rename($tmp, $path)) {
            @unlink($tmp);

            return self::refuse(self::NOT_SAVED);
        }

        $id = (int) $this->core->db->insert(
            'INSERT INTO chat_attachments (message_id, conversation_id, user_id, stored_name, original_name, mime, size, created_at)
             VALUES (0, :c, :me, :stored, :name, :mime, :size, :now)',
            ['c' => $conversation_id, 'me' => $this->access->me(), 'stored' => $stored, 'name' => $sealed_name,
             'mime' => $mime, 'size' => strlen($bytes), 'now' => date('Y-m-d H:i:s')],
            true
        );

        if ($id < 1) {
            @unlink($path);

            return self::refuse(self::NOT_SAVED);
        }

        $this->flood()->register(self::FLOOD_EVENT, (string) $this->access->me(), self::FLOOD_WINDOW);

        return ['ok' => true, 'id' => $id, 'name' => $name, 'mime' => $mime, 'size' => strlen($bytes)];
    }

    /** null when I may post here; otherwise the words to refuse with. */
    private function may_post(int $conversation_id): ?string
    {
        if ($this->access->me() < 1) {
            return 'Sign in to use chat.';
        }

        $conv = $conversation_id > 0 ? $this->access->conversation($conversation_id) : null;
        if ($conv === null || !$this->access->can_read($conv)) {
            return Access::NOT_THERE;
        }
        if (!$this->access->can_post($conv)) {
            return "You can't post here.";
        }

        return null;
    }

    /** The row when I may read it (see fetch()). */
    private function readable_row(int $attachment_id): ?array
    {
        $me = $this->access->me();
        if ($me < 1 || $attachment_id < 1) {
            return null;
        }

        $row = $this->core->db->select(
            'SELECT a.*, m.deleted_at AS message_deleted_at
             FROM chat_attachments a
             LEFT JOIN chat_messages m ON m.chat_messages_id = a.message_id
             WHERE a.chat_attachments_id = :id
             LIMIT 1',
            ['id' => $attachment_id],
            true
        );
        if (!is_array($row) || $row === []) {
            return null;
        }

        if (preg_match('/^[0-9a-f]{32}$/', (string) ($row['stored_name'] ?? '')) !== 1) {
            return null;
        }

        $message_id = (int) $row['message_id'];
        if ($message_id === 0 && (int) $row['user_id'] !== $me) {
            return null;
        }
        if ($message_id > 0 && ($row['message_deleted_at'] ?? null) !== null) {
            return null;
        }

        $conv = $this->access->conversation((int) $row['conversation_id']);
        if ($conv === null || !$this->access->can_read($conv)) {
            return null;
        }

        return $row;
    }

    /** Unlinks each row's file and deletes the rows; answers how many rows went. */
    private function remove(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $dir = $this->folder();
        $ids = [];
        foreach ($rows as $row) {
            $stored = (string) $row['stored_name'];
            if (preg_match('/^[0-9a-f]{32}$/', $stored) === 1 && is_file($dir . '/' . $stored)) {
                @unlink($dir . '/' . $stored);
            }
            $ids[] = (int) $row['chat_attachments_id'];
        }

        [$in, $params] = self::in_list($ids, 'a');
        $this->core->db->delete('DELETE FROM chat_attachments WHERE chat_attachments_id IN (' . $in . ')', $params);

        return count($ids);
    }

    /**
     * Whether I am under the chat_upload flood limit, for a caller that
     * would otherwise do costly work before store_bytes() refuses (the GIF
     * pick asks before it fetches). store_bytes() still checks for itself.
     */
    public function upload_allowed(): bool
    {
        return $this->flood_allows();
    }

    private function flood_allows(): bool
    {
        return $this->flood()->is_allowed(self::FLOOD_EVENT, (string) $this->access->me(), self::FLOOD_LIMIT, self::FLOOD_WINDOW);
    }

    private function flood(): Flood
    {
        return $this->flood ??= new Flood($this->core->db);
    }

    private function max_bytes(): int
    {
        return $this->max_mb() * 1024 * 1024;
    }

    private function allowed_extension(string $ext): bool
    {
        if ($ext === '' || !isset(self::FAMILIES[$ext])) {
            return false;
        }

        $allowed = $this->core->config['upload_allowed_file_types'] ?? self::DEFAULT_ALLOWED;
        $allowed = array_map(static fn($e): string => strtolower(trim((string) $e)), (array) $allowed);

        return in_array($ext, $allowed, true);
    }

    /** Whether finfo's mime is the family the extension promises. */
    private static function agrees(string $ext, string $mime): bool
    {
        $family = self::FAMILIES[$ext] ?? null;
        $mime   = strtolower(trim($mime));
        if ($family === null || $mime === '' || self::forbidden($mime)) {
            return false;
        }

        return is_array($family) ? in_array($mime, $family, true) : str_starts_with($mime, $family);
    }

    /** Markup or script, whatever the extension claims (svg+xml included: it is *xml). */
    private static function forbidden(string $mime): bool
    {
        if (in_array($mime, self::FORBIDDEN_MIMES, true)
            || str_contains($mime, 'javascript') || str_contains($mime, 'ecmascript')) {
            return true;
        }
        if (str_contains($mime, 'xml')) {
            foreach (self::OFFICE_XML_PREFIXES as $prefix) {
                if (str_starts_with($mime, $prefix)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /** The name as shown: no path, no control characters, at most NAME_MAX characters. */
    private static function clean_name(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = trim($name);
        if (mb_strlen($name) > self::NAME_MAX) {
            $ext  = pathinfo($name, PATHINFO_EXTENSION);
            $keep = self::NAME_MAX - ($ext !== '' ? mb_strlen($ext) + 1 : 0);
            $name = mb_substr($name, 0, max(1, $keep)) . ($ext !== '' ? '.' . $ext : '');
        }

        return $name !== '' ? $name : 'file';
    }

    /** @return array{0:string, 1:array<string,int>} ":p0, :p1" and its values */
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

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
