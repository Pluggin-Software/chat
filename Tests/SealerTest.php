<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Secrets;
use estuaries_modules\Chat\Sealer;
use PHPUnit\Framework\TestCase;

/**
 * Sealer wraps estuaries\Secrets for Chat: message bodies and attachment
 * names are sealed with the server's own secrets.key (never copied between
 * servers in the clear), and search works over 16-byte HMAC tokens rather
 * than the plaintext dictionary.
 */
final class SealerTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        Secrets::reset();

        foreach ($this->scratchDirs as $dir) {
            @unlink($dir . '/config/' . Secrets::KEY_FILE);
            @rmdir($dir . '/config');
            @rmdir($dir);
        }
        $this->scratchDirs = [];
    }

    /** A fresh scratch config_root with its own secrets.key, written exactly as Secrets::key() expects. */
    private function makeRoot(): string
    {
        $dir = sys_get_temp_dir() . '/chat_sealer_test_' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0700, true);
        file_put_contents(
            $dir . '/config/' . Secrets::KEY_FILE,
            base64_encode(sodium_crypto_secretbox_keygen())
        );
        $this->scratchDirs[] = $dir;

        return $dir;
    }

    public function testRoundTrip(): void
    {
        $sealer = new Sealer($this->makeRoot());

        $sealed = $sealer->seal('Hello, chat.');

        self::assertSame('Hello, chat.', $sealer->open($sealed));
    }

    public function testSealedTextStartsWithEsx2AndDoesNotContainThePlaintext(): void
    {
        $sealer = new Sealer($this->makeRoot());

        $sealed = $sealer->seal('a secret message body');

        self::assertStringStartsWith('esx2:', $sealed);
        self::assertStringNotContainsString('a secret message body', $sealed);
    }

    public function testAValueSealedUnderAnotherKeyOpensToNull(): void
    {
        $root1 = $this->makeRoot();
        $sealer1 = new Sealer($root1);
        $sealed = $sealer1->seal('only root1 can read this');

        // Secrets::key() caches per request; a different root needs a reset
        // before it is read, same as ChatHarness does between tests.
        Secrets::reset();

        $root2 = $this->makeRoot();
        $sealer2 = new Sealer($root2);

        self::assertNull($sealer2->open($sealed));
    }

    public function testWordsNormalizesLowercasesAndDropsShortWords(): void
    {
        self::assertSame(
            ['budget', 'budgets', 'the'],
            Sealer::words('Budget, budgets & the BUDGET!')
        );
    }

    public function testTokensAreStableSameInputDifferByKeyAndAreSixteenBytes(): void
    {
        $root1 = $this->makeRoot();
        $sealer1 = new Sealer($root1);

        $tokensA = $sealer1->tokens('the budget meeting is at noon');
        $tokensB = $sealer1->tokens('the budget meeting is at noon');

        self::assertSame($tokensA, $tokensB);
        foreach ($tokensA as $token) {
            self::assertSame(16, strlen($token));
        }

        Secrets::reset();

        $root2 = $this->makeRoot();
        $sealer2 = new Sealer($root2);
        $tokensC = $sealer2->tokens('the budget meeting is at noon');

        self::assertNotSame($tokensA, $tokensC);
    }

    public function testTokensAreDeduplicated(): void
    {
        $sealer = new Sealer($this->makeRoot());

        $tokens = $sealer->tokens('budget budget budget');

        self::assertCount(1, $tokens);
    }

    public function testSealBytesRoundTripsRandomBinary(): void
    {
        $sealer = new Sealer($this->makeRoot());
        $bytes  = random_bytes(100 * 1024);

        $sealed = $sealer->seal_bytes($bytes);

        self::assertSame($bytes, $sealer->open_bytes($sealed));
    }

    public function testSealThrowsWhenThereIsNoSecretsKey(): void
    {
        // A corrupted key file: wrong length after base64 decode, so
        // Secrets::key() refuses it and returns null rather than "working"
        // and decrypting nothing (Secrets.php's own comment on that path).
        $root = sys_get_temp_dir() . '/chat_sealer_test_bad_' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        file_put_contents($root . '/config/' . Secrets::KEY_FILE, base64_encode('too short'));
        $this->scratchDirs[] = $root;

        $sealer = new Sealer($root);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Chat cannot store messages: this site has no secrets key.');

        $sealer->seal('anything');
    }
}
