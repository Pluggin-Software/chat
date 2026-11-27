<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The Chat tile wears the Dashboard's shared frame (Dashboard 2.5.0): its
 * template opens with the shared header inside a .dw-body. Core's
 * tests/Unit/Dashboard/WidgetFrameTest holds the release's own widgets to
 * the same rule (docs/architecture/dashboard-widgets.md: "add a new widget's
 * template to its list"); this is Chat's row of it, kept with the module,
 * modeled on Today's Tests/WidgetFrameTest.php.
 */
final class WidgetFrameTest extends TestCase
{
    public function testTheWidgetOpensWithTheSharedHeaderInsideItsBody(): void
    {
        $twig = (string) file_get_contents(dirname(__DIR__) . '/assets/templates/widget.twig');

        $this->assertMatchesRegularExpression('/class="[^"]*\bdw-body\b/', $twig, 'no .dw-body');
        $this->assertStringContainsString('<header class="dw-head">', $twig, 'no shared header');
        $this->assertMatchesRegularExpression('/<h2 class="dw-title">/', $twig, 'no .dw-title');
        $this->assertStringContainsString('class="dw-icon" aria-hidden="true"', $twig, 'no icon chip');
        //one action style: no Bootstrap button in a header
        if (preg_match('/<header class="dw-head">(.*?)<\/header>/s', $twig, $m)) {
            $this->assertDoesNotMatchRegularExpression('/\bbtn\b/', $m[1], 'a header action is a .dw-action, not a .btn');
        }
    }
}
