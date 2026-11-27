<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use estuaries_modules\Chat\GifProvider;

/**
 * A GifProvider that never touches the network: search() answers the rows
 * it was given and records what it was asked; fetch() answers the bytes
 * held for a URL (or null) and records every URL asked for.
 */
final class FakeGifProvider implements GifProvider
{
    /** @var list<array{id:string, title:string, preview_url:string, full_url:string, width:int, height:int}> */
    public array $results = [];

    /** @var array<string,string> url => bytes */
    public array $bytes = [];

    /** @var list<array{q:string, rating:string, limit:int}> */
    public array $searches = [];

    /** @var list<string> */
    public array $fetched = [];

    public function search(string $q, string $rating, int $limit = 24): array
    {
        $this->searches[] = ['q' => $q, 'rating' => $rating, 'limit' => $limit];

        return $this->results;
    }

    public function fetch(string $url): ?string
    {
        $this->fetched[] = $url;

        return $this->bytes[$url] ?? null;
    }
}
