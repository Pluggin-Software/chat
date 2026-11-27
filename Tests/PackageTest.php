<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\ModulePackage;
use estuaries_modules\Chat\Tests\Support\ChatSchema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SqliteDB;

/**
 * The module's own packaging: module.json matches config.php, every declared
 * table has exactly one install script, the SQLite mirror of those scripts
 * holds the same columns, and nothing hardcodes the module's folder (it runs
 * from web/modules-added/, not web/modules/).
 */
final class PackageTest extends TestCase
{
    private string $moduleDir;

    protected function setUp(): void
    {
        $this->moduleDir = Paths::module('Chat');
    }

    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->moduleDir . '/module.json'), true);
    }

    private function config(): array
    {
        $config = null;
        include $this->moduleDir . '/config.php';

        return $config ?? [];
    }

    public function testTheManifestPassesTheStoresCheck(): void
    {
        $result = ModulePackage::validate_manifest($this->manifest());

        self::assertTrue($result['ok']);
        self::assertNull($result['problem']);
        self::assertSame('Chat', $result['manifest']['name']);
    }

    public function testManifestAndConfigAgreeOnTheVersion(): void
    {
        self::assertSame($this->config()['version_number'], $this->manifest()['version']);
    }

    public function testEveryDeclaredTableHasAnInstallScriptAndNoOther(): void
    {
        $declared = $this->config()['db_tables'] ?? [];

        $onDisk = array_map(
            static fn(string $path): string => basename($path, '.sql'),
            glob($this->moduleDir . '/assets/install/*.sql') ?: []
        );

        self::assertEqualsCanonicalizing($declared, $onDisk);
    }

    public function testTheSqliteSchemaHasTheInstallScriptsColumns(): void
    {
        $db = new SqliteDB();
        ChatSchema::create($db);

        foreach ($this->config()['db_tables'] ?? [] as $table) {
            $sql = (string) file_get_contents($this->moduleDir . "/assets/install/{$table}.sql");

            preg_match_all('/^\s*`(\w+)`/m', $sql, $matches);
            $fromSql = $matches[1];

            $fromSqlite = array_map(
                static fn(array $row): string => (string) $row['name'],
                $db->pdo->query("PRAGMA table_info({$table})")->fetchAll(\PDO::FETCH_ASSOC)
            );

            self::assertEqualsCanonicalizing($fromSql, $fromSqlite, "{$table}: SQLite mirror columns differ from the install script");
        }
    }

    public function testNoHardcodedModulePaths(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->moduleDir, \FilesystemIterator::SKIP_DOTS)
        );

        // Built from parts so this check is never itself a hit.
        $needle = '/' . 'modules' . '/Chat/';

        $offenders = [];
        foreach ($it as $file) {
            $path = $file->getPathname();
            if ($path === __FILE__ || str_contains($path, '/.git/') || !preg_match('/\.(php|twig|js|css)$/', $path)) {
                continue;
            }
            if (str_contains((string) file_get_contents($path), $needle)) {
                $offenders[] = $path;
            }
        }

        self::assertSame([], $offenders);
    }
}
