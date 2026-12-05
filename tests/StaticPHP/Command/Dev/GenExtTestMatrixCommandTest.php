<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Command\Dev;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use StaticPHP\Command\Dev\GenExtTestMatrixCommand;
use StaticPHP\Config\PackageConfig;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
class GenExtTestMatrixCommandTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        // Reset PackageConfig static state
        $ref = new \ReflectionClass(PackageConfig::class);
        $prop = $ref->getProperty('package_configs');
        $prop->setValue(null, []);

        // Register fixture packages
        PackageConfig::loadFromArray(self::buildFixture(), 'test');

        // Set up Symfony Application with the command under test
        $this->app = new Application();
        $this->app->add(new GenExtTestMatrixCommand());
        $this->app->setAutoExit(false);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Reset PackageConfig static state
        $ref = new \ReflectionClass(PackageConfig::class);
        $prop = $ref->getProperty('package_configs');
        $prop->setValue(null, []);

        // Restore logger level (BaseCommand::execute() may have changed it)
        logger()->setLevel(LogLevel::ERROR);
    }

    /**
     * Host-libc-only extensions must be isolated in their own entry.
     */
    public function testHostLibcExtensionIsIsolated(): void
    {
        $matrix = $this->runMatrix(['--os' => 'Linux']);

        $entries = $this->findEntriesContaining($matrix, 'pqcrypto');
        $this->assertCount(1, $entries, 'Expected exactly one entry containing pqcrypto');
        $this->assertSame('pqcrypto', $entries[0]['extension'], 'pqcrypto entry must contain only pqcrypto');
    }

    /**
     * Linux entries for host-libc-only extensions must build against the host libc,
     * not the default static musl target.
     */
    public function testHostLibcExtensionUsesNativeLibcTargetOnLinux(): void
    {
        $matrix = $this->runMatrix(['--os' => 'Linux']);

        $entries = $this->findEntriesContaining($matrix, 'pqcrypto');
        $this->assertCount(1, $entries);
        $this->assertStringStartsWith('SPC_TARGET=native-native ./bin/spc build ', $entries[0]['build-args']);
    }

    /**
     * macOS is already native, so host-libc-only extensions must not override the target.
     */
    public function testHostLibcExtensionKeepsDefaultTargetOnMacos(): void
    {
        $matrix = $this->runMatrix(['--os' => 'Darwin']);

        $entries = $this->findEntriesContaining($matrix, 'pqcrypto');
        $this->assertCount(1, $entries);
        $this->assertStringStartsWith('./bin/spc build ', $entries[0]['build-args']);
        $this->assertStringNotContainsString('SPC_TARGET=', $entries[0]['build-args']);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Run the command with the given options and return the parsed JSON matrix.
     */
    private function runMatrix(array $options = []): array
    {
        $tester = new CommandTester($this->app->find('dev:gen-ext-test-matrix'));
        $tester->execute($options, ['decorated' => false]);
        $output = $tester->getDisplay();
        $matrix = json_decode($output, true);
        $this->assertIsArray($matrix, "Command output is not valid JSON. Output:\n{$output}");
        return $matrix;
    }

    /**
     * Find matrix entries whose 'extension' field contains all of the given names.
     *
     * @return array[] matching entries
     */
    private function findEntriesContaining(array $matrix, string ...$names): array
    {
        return array_values(array_filter($matrix, static function (array $entry) use ($names): bool {
            $parts = explode(',', $entry['extension']);
            foreach ($names as $name) {
                if (!in_array($name, $parts, true)) {
                    return false;
                }
            }
            return true;
        }));
    }

    private static function buildFixture(): array
    {
        return [
            'ext-pqcrypto' => ['type' => 'php-extension', 'php-extension' => ['native-libc' => true]],
            'ext-other' => ['type' => 'php-extension', 'php-extension' => ['arg-type' => 'standard']],
        ];
    }
}
