<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Core prints a module's scripts in <head>, before the page body exists. A
 * script that looks for its page the moment it loads finds nothing and quits,
 * which is how 1.0.0 shipped a chat page and manage screens where nothing
 * responded. Each script must wait for DOMContentLoaded (or run at once when
 * the page has already loaded).
 */
final class ScriptStartTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        return [
            'chat.js'   => ['chat.js'],
            'manage.js' => ['manage.js'],
        ];
    }

    #[DataProvider('scripts')]
    public function testTheScriptWaitsForThePage(string $file): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/' . $file);

        $this->assertStringContainsString("document.readyState === 'loading'", $js);
        $this->assertStringContainsString("addEventListener('DOMContentLoaded'", $js);
        $this->assertDoesNotMatchRegularExpression('/^\(function\s*\(/m', $js,
            'A script that runs as soon as it loads finds no page in <head>.');
    }
}
