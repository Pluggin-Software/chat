<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use Closure;

/**
 * GIPHY's search API and media, called from the server only.
 *
 * Search may only call https://api.giphy.com; media only an https host
 * ending in .giphy.com (media0.giphy.com, i.giphy.com…), with no user, no
 * password and no port. Both are checked on the address itself before any
 * request, and redirects are never followed, so nothing GIPHY answers can
 * send the server anywhere else.
 *
 * The transport is the test seam, shaped like GeoApify's: a Closure taking
 * the URL and answering {status, body, type}, or null when nothing came
 * back. The real one (curl_get()) verifies TLS, speaks https only, gives up
 * after 4 seconds connecting and 8 in all, and stops reading past
 * MAX_BYTES. The API key goes in the search URL (GIPHY's own scheme), so
 * neither the URL nor anything built from it is ever logged or shown.
 */
final class GiphyProvider implements GifProvider
{
    public const API_HOST    = 'api.giphy.com';
    public const SEARCH_URL  = 'https://api.giphy.com/v1/gifs/search';
    public const MEDIA_SUFFIX = '.giphy.com';

    /** What a fetched GIF must be, by its bytes (finfo), never by the server's word. */
    public const MEDIA_MIMES = ['image/gif', 'image/webp'];

    public const RATINGS = ['g', 'pg'];

    private const CONNECT_TIMEOUT = 4;
    private const TIMEOUT         = 8;

    private string $api_key;
    private Closure $transport;

    /** @param ?Closure $transport fn(string $url): ?array{status:int, body:string, type:string} */
    public function __construct(string $api_key, ?Closure $transport = null)
    {
        $this->api_key   = $api_key;
        $this->transport = $transport ?? Closure::fromCallable([self::class, 'curl_get']);
    }

    public function search(string $q, string $rating, int $limit = 24): array
    {
        $answer = $this->ask(self::search_url($this->api_key, $q, $rating, $limit));
        if ($answer === null || $answer['status'] !== 200) {
            return [];
        }

        $data = json_decode($answer['body'], true);
        if (!is_array($data) || !is_array($data['data'] ?? null)) {
            return [];
        }

        $results = [];
        foreach ($data['data'] as $gif) {
            $preview = $gif['images']['fixed_width_small'] ?? null;
            $full    = $gif['images']['downsized']['url'] ?? null;
            if (!is_array($preview) || !is_string($preview['url'] ?? null) || !is_string($full)) {
                continue;
            }
            if (!self::is_media_url($preview['url']) || !self::is_media_url($full)) {
                continue;
            }
            $results[] = [
                'id'          => (string) ($gif['id'] ?? ''),
                'title'       => trim((string) ($gif['title'] ?? '')),
                'preview_url' => $preview['url'],
                'full_url'    => $full,
                'width'       => (int) ($preview['width'] ?? 0),
                'height'      => (int) ($preview['height'] ?? 0),
            ];
        }

        return $results;
    }

    public function fetch(string $url): ?string
    {
        if (!self::is_media_url($url)) {
            return null;
        }

        $answer = $this->ask($url);
        if ($answer === null || $answer['status'] !== 200) {
            return null;
        }

        $bytes = $answer['body'];
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return in_array($mime, self::MEDIA_MIMES, true) ? $bytes : null;
    }

    /**
     * The connection test the Integrations screen runs: one search for a
     * single result. The answer never carries the key or the URL.
     *
     * @return array{0:bool, 1:string}
     */
    public function probe(): array
    {
        $answer = $this->ask(self::search_url($this->api_key, 'hello', 'g', 1));

        if ($answer === null) {
            return [false, 'GIPHY could not be reached.'];
        }
        if ($answer['status'] === 200 && is_array(json_decode($answer['body'], true))) {
            return [true, 'GIPHY answered.'];
        }
        if (in_array($answer['status'], [401, 403], true)) {
            return [false, 'GIPHY refused the key (' . $answer['status'] . ').'];
        }

        return [false, 'GIPHY answered with an error (' . $answer['status'] . ').'];
    }

    /** True for an https address on api.giphy.com, under /v1/gifs/, with no user, password or port. */
    public static function is_api_url(string $url): bool
    {
        $parts = self::plain_https($url);

        return $parts !== null
            && $parts['host'] === self::API_HOST
            && str_starts_with((string) ($parts['path'] ?? ''), '/v1/gifs/');
    }

    /** True for an https address on a host ending in .giphy.com, with no user, password or port. */
    public static function is_media_url(string $url): bool
    {
        $parts = self::plain_https($url);
        if ($parts === null) {
            return false;
        }
        $host = $parts['host'];

        return str_ends_with($host, self::MEDIA_SUFFIX) && strlen($host) > strlen(self::MEDIA_SUFFIX);
    }

    /** GIPHY's search address for these terms. */
    public static function search_url(string $api_key, string $q, string $rating, int $limit): string
    {
        return self::SEARCH_URL . '?' . http_build_query([
            'api_key' => $api_key,
            'q'       => $q,
            'limit'   => max(1, min(50, $limit)),
            'rating'  => in_array($rating, self::RATINGS, true) ? $rating : 'g',
            'lang'    => 'en',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /* ---------------------------------------------------------- helpers */

    /**
     * parse_url()'s parts for a plain https address (lower-cased host of
     * letters, digits, dots and hyphens; no user, password or port; nothing
     * parse_url() and curl might read differently — no whitespace, no
     * backslash), or null.
     */
    private static function plain_https(string $url): ?array
    {
        if ($url === '' || preg_match('/[\s\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return null;
        }
        $parts['host'] = $host;

        return $parts;
    }

    /** The transport's answer in a known shape, or null; the URL is checked first. */
    private function ask(string $url): ?array
    {
        if (!self::is_api_url($url) && !self::is_media_url($url)) {
            return null;
        }

        try {
            $answer = ($this->transport)($url);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($answer)) {
            return null;
        }

        return [
            'status' => (int) ($answer['status'] ?? 0),
            'body'   => (string) ($answer['body'] ?? ''),
            'type'   => (string) ($answer['type'] ?? ''),
        ];
    }

    /**
     * The real transport: one GET, TLS verified, https only, no redirects,
     * 4 s to connect and 8 s in all. A Content-Length over MAX_BYTES is
     * refused before the body (CURLOPT_MAXFILESIZE), and reading stops the
     * moment the body passes it when no length was sent. null on any
     * transport error; any HTTP status is answered, so the probe can tell
     * a refused key (403) from no answer.
     *
     * @return ?array{status:int, body:string, type:string}
     */
    private static function curl_get(string $url): ?array
    {
        $ch   = curl_init();
        $body = '';

        //CURLOPT_PROTOCOLS_STR needs libcurl >= 7.85; the older spelling is
        //the identical restriction (Turnstile::curl_post()).
        $protocol_option = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];

        curl_setopt_array($ch, $protocol_option + [
            CURLOPT_URL            => $url,
            CURLOPT_HTTPGET        => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_MAXFILESIZE    => self::MAX_BYTES,
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;   // anything but the chunk's length aborts the transfer
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type   = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($ok === false || $status === 0) {
            return null;
        }

        return ['status' => $status, 'body' => $body, 'type' => $type];
    }
}
