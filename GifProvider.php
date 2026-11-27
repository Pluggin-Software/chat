<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

/**
 * Where GIFs come from. GiphyProvider is the real one; a test hands Gifs a
 * fake. Both calls happen on the server only: the browser never contacts
 * the provider, not even for a preview (Gifs proxies those).
 */
interface GifProvider
{
    /** The most a fetched GIF may weigh, in bytes. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * Up to $limit results for $q at $rating ('g' or 'pg'); [] on any failure.
     *
     * @return list<array{id:string, title:string, preview_url:string, full_url:string, width:int, height:int}>
     */
    public function search(string $q, string $rating, int $limit = 24): array;

    /** The bytes at $url, a GIF or a WebP of at most MAX_BYTES; null otherwise. */
    public function fetch(string $url): ?string;
}
