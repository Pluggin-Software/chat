<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Core;
use estuaries\Modules;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Paths;

/**
 * updates.php's 1.0.0.1 creates Chat's page through Modules::ensure_page().
 * run_updates() records a version whose function RETURNED, whatever the line
 * said, so a pass that cannot make the page must throw instead: the runner
 * shows it in red and leaves the version unrecorded, to run again.
 */
final class UpdatesTest extends TestCase
{
    protected function setUp(): void
    {
        $updates = null;
        require_once Paths::module('Chat') . '/updates.php';
    }

    private function module(array $site): Modules
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->site = $site;

        $module = $this->getMockBuilder(Modules::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['ensure_page'])
            ->getMock();
        $module->core = $core;

        return $module;
    }

    public function testTheUpdateIsDeclared(): void
    {
        $updates = null;
        include Paths::module('Chat') . '/updates.php';

        self::assertSame(['__run_update_function__' => 'chat_1_0_0_1_create_page'], $updates['1.0.0.1']);
    }

    public function testWithASiteItCreatesThePage(): void
    {
        $module = $this->module(['core_sites_id' => 3]);
        $module->expects(self::once())
            ->method('ensure_page')
            ->with(['title' => 'Chat', 'url' => '/chat', 'roles' => '3', 'full_page' => true])
            ->willReturn('created');

        self::assertSame('created', \chat_1_0_0_1_create_page($module));
    }

    public function testWithNoSiteItThrowsSoTheVersionIsNotRecorded(): void
    {
        $module = $this->module([]);
        $module->expects(self::never())->method('ensure_page');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no site is loaded');

        \chat_1_0_0_1_create_page($module);
    }
}
