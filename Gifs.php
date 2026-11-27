<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use Closure;
use estuaries\Core;
use estuaries\Flood;
use estuaries\Integrations;
use estuaries\Secrets;
use estuaries\Settings;

/**
 * GIF search in the composer, optional and proxied.
 *
 * On only when the chat_gifs setting is '1' AND a GIPHY key is saved under
 * Admin → Integrations. The browser never contacts GIPHY: search runs on
 * the server, each result's preview is drawn through Chat's own
 * rout_gif_preview, and a pick is fetched on the server and stored as a
 * sealed attachment (Attachments::store_bytes(), which checks the bytes
 * again and counts toward the chat_upload flood limit).
 *
 * The browser is handed signed tokens, never GIPHY addresses: base64url of
 * "{purpose}|{unix time}|{url}", a dot, and base64url of its HMAC-SHA256
 * under a key derived from this server's secrets.key with KEY_LABEL. A
 * token names what it is for (PREVIEW or FULL), lasts TOKEN_TTL seconds,
 * and its URL must pass GiphyProvider::is_media_url() when it is made and
 * again when it is used — so a client can never make the server fetch an
 * address it chose.
 */
final class Gifs
{
    public const KEY_LABEL = 'estuaries chat gif v1';

    /** What a token is for: a preview drawn in the popover, or the GIF a pick stores. */
    public const PREVIEW = 'p';
    public const FULL    = 'f';

    /** A token's life, seconds. */
    public const TOKEN_TTL = 3600;

    /** Results asked for per search. */
    public const RESULTS = 24;

    /** Longest search text passed on. */
    public const QUERY_MAX = 50;

    /** Searches per user per window (each one spends the site's GIPHY quota). */
    public const SEARCH_FLOOD_EVENT  = 'chat_gif_search';
    public const SEARCH_FLOOD_LIMIT  = 120;
    public const SEARCH_FLOOD_WINDOW = 600;

    /**
     * Preview fetches per user per window. A preview token can be replayed
     * for TOKEN_TTL, and each fetch holds a worker on GIPHY for up to 8 s;
     * 600 is 25 full result grids every ten minutes.
     */
    public const PREVIEW_FLOOD_EVENT  = 'chat_gif_preview';
    public const PREVIEW_FLOOD_LIMIT  = 600;
    public const PREVIEW_FLOOD_WINDOW = 600;

    public const OFF         = 'GIFs are turned off.';
    public const TOO_FAST    = "You're searching too fast — wait a few minutes.";
    public const GONE        = "That GIF isn't available any more — search again.";
    public const NOT_FETCHED = "That GIF couldn't be fetched — pick another.";

    private Core $core;
    private Access $access;
    private Attachments $attachments;
    private ?GifProvider $provider;
    private string $preview_link;
    private Closure $clock;
    private ?Flood $flood;

    /** Memoized: the saved key, false when none. */
    private string|false|null $api_key = null;

    public function __construct(Core $core, Access $access, Attachments $attachments, ?GifProvider $provider = null,
                                string $preview_link = '/chat/m~/gif/preview', ?Closure $clock = null, ?Flood $flood = null)
    {
        $this->flood        = $flood;
        $this->core         = $core;
        $this->access       = $access;
        $this->attachments  = $attachments;
        $this->provider     = $provider;
        $this->preview_link = $preview_link;
        $this->clock        = $clock ?? static fn(): int => time();
    }

    /** chat_gifs is '1' and a GIPHY key is saved. */
    public function enabled(): bool
    {
        return Settings::get($this->core, 'chat_gifs') === '1' && $this->api_key() !== null;
    }

    /** Whether a GIPHY key is saved under Admin → Integrations (the Settings screen warns when the switch is on without one). */
    public function key_saved(): bool
    {
        return $this->api_key() !== null;
    }

    /** chat_gif_rating, 'g' unless it says 'pg'. */
    public function rating(): string
    {
        return Settings::get($this->core, 'chat_gif_rating') === 'pg' ? 'pg' : 'g';
    }

    /**
     * Results for $q with every address replaced: `preview` is Chat's proxy
     * (`{preview_link}?u={token}`), `token` is what a pick sends back.
     * [] when switched off, for a blank search, or when GIPHY fails.
     *
     * @return list<array{title:string, preview:string, token:string, width:int, height:int}>
     */
    public function search(string $q): array
    {
        $q = trim(mb_substr(trim($q), 0, self::QUERY_MAX));
        if ($q === '' || !$this->enabled()) {
            return [];
        }

        $results = [];
        foreach ($this->provider()->search($q, $this->rating(), self::RESULTS) as $gif) {
            $preview = $this->sign((string) ($gif['preview_url'] ?? ''), self::PREVIEW);
            $full    = $this->sign((string) ($gif['full_url'] ?? ''), self::FULL);
            if ($preview === null || $full === null) {
                continue;
            }
            $results[] = [
                'title'   => (string) ($gif['title'] ?? ''),
                'preview' => $this->preview_link . '?u=' . $preview,
                'token'   => $full,
                'width'   => (int) ($gif['width'] ?? 0),
                'height'  => (int) ($gif['height'] ?? 0),
            ];
        }

        return $results;
    }

    /**
     * The picked GIF, fetched here and stored sealed and unsent, for the
     * composer to send as a message with that attachment. Readability
     * decides first (NOT_THERE), then posting, then the token, then the
     * fetch.
     *
     * @return array{ok:bool, message?:string, id?:int, name?:string, mime?:string, size?:int}
     */
    public function pick(int $conversation_id, string $full_url_token, string $title): array
    {
        if ($this->access->me() < 1) {
            return self::refuse('Sign in to use chat.');
        }
        if (!$this->enabled()) {
            return self::refuse(self::OFF);
        }

        $conv = $conversation_id > 0 ? $this->access->conversation($conversation_id) : null;
        if ($conv === null || !$this->access->can_read($conv)) {
            return self::refuse(Access::NOT_THERE);
        }
        if (!$this->access->can_post($conv)) {
            return self::refuse($this->access->why_not_post($conv));
        }

        $url = $this->verify($full_url_token, self::FULL);
        if ($url === null) {
            return self::refuse(self::GONE);
        }
        // the upload limit store_bytes() would refuse at, asked before the fetch it would waste
        if (!$this->attachments->upload_allowed()) {
            return self::refuse(Attachments::TOO_FAST);
        }

        $bytes = $this->provider()->fetch($url);
        $mime  = $bytes === null ? '' : self::media_mime($bytes);
        if ($mime === '') {
            return self::refuse(self::NOT_FETCHED);
        }

        $name = 'gif' . (self::slug($title) !== '' ? '-' . self::slug($title) : '') . ($mime === 'image/webp' ? '.webp' : '.gif');

        return $this->attachments->store_bytes($conversation_id, $bytes, $name, $mime);
    }

    /**
     * What rout_gif_preview sends for a preview token: the image (a GIF or
     * WebP by its bytes) to a signed-in reader, or a plain 404 for anything
     * else — switched off, signed out, a bad or expired token, over the
     * preview flood limit (PREVIEW_FLOOD_*, checked before any fetch), an
     * answer that is not a picture.
     *
     * @return array{status:int, headers:list<string>, body:string}
     */
    public function preview(string $token): array
    {
        $me    = $this->access->me();
        $url   = ($me > 0 && $this->enabled()) ? $this->verify($token, self::PREVIEW) : null;
        $bytes = null;
        if ($url !== null && $this->flood()->is_allowed(self::PREVIEW_FLOOD_EVENT, (string) $me, self::PREVIEW_FLOOD_LIMIT, self::PREVIEW_FLOOD_WINDOW)) {
            // counted per fetch attempted, whatever GIPHY answers
            $this->flood()->register(self::PREVIEW_FLOOD_EVENT, (string) $me, self::PREVIEW_FLOOD_WINDOW);
            $bytes = $this->provider()->fetch($url);
        }
        $mime  = $bytes !== null ? self::media_mime($bytes) : '';

        if ($mime === '') {
            return [
                'status'  => 404,
                'headers' => ['Content-Type: text/plain; charset=utf-8', 'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store'],
                'body'    => Attachments::NOT_FOUND,
            ];
        }

        return [
            'status'  => 200,
            'headers' => [
                'Content-Type: ' . $mime,
                'X-Content-Type-Options: nosniff',
                "Content-Security-Policy: default-src 'none'; sandbox",
                'Cache-Control: private, max-age=3600',
                'Content-Disposition: inline',
                'Content-Length: ' . strlen($bytes),
            ],
            'body'    => $bytes,
        ];
    }

    /** A token for $url, or null when $url is not GIPHY media or there is no key to sign with. */
    public function sign(string $url, string $purpose): ?string
    {
        $key = $this->token_key();
        if ($key === null || !GiphyProvider::is_media_url($url) || !in_array($purpose, [self::PREVIEW, self::FULL], true)) {
            return null;
        }

        $payload = $purpose . '|' . ($this->clock)() . '|' . $url;

        return self::b64($payload) . '.' . self::b64(hash_hmac('sha256', $payload, $key, true));
    }

    /** The URL a token carries, when it is ours, for $purpose, not expired, and GIPHY media; else null. */
    public function verify(string $token, string $purpose): ?string
    {
        $key = $this->token_key();
        if ($key === null || substr_count($token, '.') !== 1) {
            return null;
        }

        [$p, $m] = explode('.', $token);
        $payload = self::unb64($p);
        $mac     = self::unb64($m);
        if ($payload === null || $mac === null || !hash_equals(hash_hmac('sha256', $payload, $key, true), $mac)) {
            return null;
        }

        $fields = explode('|', $payload, 3);
        if (count($fields) !== 3 || $fields[0] !== $purpose || preg_match('/^\d{1,12}$/', $fields[1]) !== 1) {
            return null;
        }

        $age = ($this->clock)() - (int) $fields[1];
        if ($age > self::TOKEN_TTL || $age < -60) {
            return null;
        }

        return GiphyProvider::is_media_url($fields[2]) ? $fields[2] : null;
    }

    /* ---------------------------------------------------------- helpers */

    private function api_key(): ?string
    {
        if ($this->api_key === null) {
            $key           = Integrations::secret($this->core, 'giphy', 'api_key');
            $this->api_key = ($key === null || trim($key) === '') ? false : trim($key);
        }

        return $this->api_key === false ? null : $this->api_key;
    }

    private function provider(): GifProvider
    {
        return $this->provider ??= new GiphyProvider((string) $this->api_key());
    }

    private function flood(): Flood
    {
        return $this->flood ??= new Flood($this->core->db);
    }

    private function token_key(): ?string
    {
        $secret = Secrets::key($this->core->config_root);

        return $secret === null ? null : hash_hmac('sha256', self::KEY_LABEL, $secret, true);
    }

    /** 'image/gif' or 'image/webp' by the bytes themselves (and under the cap), '' otherwise. */
    private static function media_mime(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > GifProvider::MAX_BYTES) {
            return '';
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return in_array($mime, GiphyProvider::MEDIA_MIMES, true) ? $mime : '';
    }

    /** "Happy Dance GIF" → "happy-dance-gif": letters and digits, hyphens between, at most 40. */
    private static function slug(string $title): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');

        return trim(substr($slug, 0, 40), '-');
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }

    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
