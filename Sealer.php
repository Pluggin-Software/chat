<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Secrets;

/**
 * Seals Chat message bodies and attachment original names with this
 * server's own secrets.key (estuaries\Secrets; config.php's 'sealed' key
 * names where the result lives, for SealedColumnsTest and DevSnapshot), and
 * turns message text into whole-word search tokens so a search never reads
 * the plaintext dictionary.
 *
 * Chat never writes a value through Secrets::encrypt_with() except from
 * here, and never writes plain text. open()/open_bytes() go through
 * Secrets::decrypt(), which (via Secrets::open_with()/decrypt_with()) hands
 * back an unprefixed stored value as-is — that is core's own migration path
 * for a value written before encryption existed, not something Chat does;
 * every value Chat writes carries the `esx2:` prefix.
 */
final class Sealer
{
    private string $config_root;

    /** The HMAC key search tokens are derived with, cached per instance. */
    private ?string $search_key = null;

    public function __construct(string $config_root)
    {
        $this->config_root = $config_root;
    }

    /**
     * @throws \RuntimeException if this site has no secrets key and cannot
     *                            create one (Secrets::key() returned null)
     */
    public function seal(string $plain): string
    {
        return Secrets::encrypt_with($plain, $this->site_key());
    }

    /** Opens a value sealed on this server (or readable from its keyring), or null if it won't open. */
    public function open(string $stored): ?string
    {
        return Secrets::decrypt($this->config_root, $stored);
    }

    /** Same as seal(): files are bytes too. */
    public function seal_bytes(string $bytes): string
    {
        return $this->seal($bytes);
    }

    public function open_bytes(string $stored): ?string
    {
        return $this->open($stored);
    }

    /**
     * Whole-word search tokens: 16-byte HMAC-SHA256 digests of each
     * normalized word, so a search matches without ever storing or
     * comparing the plaintext.
     *
     * @return list<string> 16-byte binary tokens, de-duplicated
     */
    public function tokens(string $text): array
    {
        $search_key = $this->search_key();
        $tokens     = [];

        foreach (self::words($text) as $word) {
            $tokens[] = substr(hash_hmac('sha256', $word, $search_key, true), 0, 16);
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Normalization only, exposed for search: lowercased, every character
     * that is not a letter or a number becomes a space, split on
     * whitespace, words under 3 characters dropped, de-duplicated.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $lower  = mb_strtolower($text);
        $spaced = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower);
        $parts  = preg_split('/\s+/u', trim($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $words = array_filter($parts, static function (string $word): bool {
            return mb_strlen($word) >= 3;
        });

        return array_values(array_unique($words));
    }

    /** @throws \RuntimeException if this site has no secrets key */
    private function site_key(): string
    {
        $key = Secrets::key($this->config_root);

        if ($key === null) {
            throw new \RuntimeException('Chat cannot store messages: this site has no secrets key.');
        }

        return $key;
    }

    private function search_key(): string
    {
        if ($this->search_key === null) {
            $this->search_key = hash_hmac('sha256', 'estuaries chat search v1', $this->site_key(), true);
        }

        return $this->search_key;
    }
}
