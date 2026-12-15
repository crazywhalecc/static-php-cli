<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class CraftBuildCacheTest extends TestCase
{
    public function testReusesNativeTargetsIndependentlyOfTheEmbeddedApp(): void
    {
        $dir = sys_get_temp_dir() . '/spc-craft-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $fixture = <<<'FIXTURE'
            <?php
            require $argv[1] . '/vendor/autoload.php';
            require $argv[1] . '/src/bootstrap.php';
            use StaticPHP\Artifact\ArtifactCache;
            use StaticPHP\DI\ApplicationContext;
            use StaticPHP\Package\Package;
            use StaticPHP\Package\CraftBuildCache;
            use StaticPHP\Package\PackageBuilder;
            use StaticPHP\Package\PackageInstaller;
            use StaticPHP\Package\TargetPackage;

            mkdir(BUILD_INCLUDE_PATH . '/php/main', 0777, true);
            mkdir(BUILD_LIB_PATH, 0777, true);
            mkdir(SOURCE_PATH . '/php-src/main', 0777, true);
            mkdir(SOURCE_PATH . '/frankenphp/caddy', 0777, true);
            mkdir(DOWNLOAD_PATH, 0777, true);
            file_put_contents(SOURCE_PATH . '/php-src/main/php_version.h', '#define PHP_VERSION "8.5.13"');
            file_put_contents(SOURCE_PATH . '/frankenphp/caddy/go.mod', 'module fixture');
            file_put_contents(BUILD_LIB_PATH . '/libphp.a', 'runtime');
            file_put_contents(BUILD_INCLUDE_PATH . '/php/main/php.h', 'header');
            file_put_contents(DOWNLOAD_PATH . '/.cache.json', json_encode([
                'php-src' => ['source' => ['cache_type' => 'archive', 'hash' => 'fixture-source'], 'binary' => []],
            ]));
            ApplicationContext::set(ArtifactCache::class, new ArtifactCache());

            mkdir(BUILD_BIN_PATH, 0777, true);
            mkdir(BUILD_MODULES_PATH, 0777, true);
            mkdir('app');
            file_put_contents('app/index.php', 'first');
            $installer = new PackageInstaller([], false);
            $builder = new class(['with-frankenphp-app' => 'app']) extends PackageBuilder {
                public bool $fail = false;

                public function changeApp(string $path): void
                {
                    $this->options['with-frankenphp-app'] = $path;
                }

                public function buildPackage(Package $package, bool $force = false): int
                {
                    if ($this->fail) {
                        throw new RuntimeException('build failed');
                    }
                    if ($package->getName() === 'php') {
                        file_put_contents(BUILD_BIN_PATH . '/php', 'cli');
                        file_put_contents(BUILD_MODULES_PATH . '/example.so', 'extension');
                    } else {
                        file_put_contents(BUILD_BIN_PATH . '/frankenphp', file_get_contents($this->getOption('with-frankenphp-app') . '/index.php'));
                    }
                    return SPC_STATUS_BUILT;
                }
            };
            $builder->setArgument('extensions', 'json');
            $php = new TargetPackage('php', 'target');
            $franken = new class('frankenphp', 'target') extends TargetPackage {
                public function getInstallFiles(): array
                {
                    return [BUILD_BIN_PATH . '/frankenphp'];
                }
            };
            $check = static function (TargetPackage $target, int $expected) use ($installer, $builder): void {
                $actual = CraftBuildCache::build($target, $installer, $builder);
                if ($actual !== $expected) {
                    throw new RuntimeException("Unexpected status for {$target->name}: {$actual}, expected {$expected}");
                }
            };
            $check($php, SPC_STATUS_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            $check($php, SPC_STATUS_ALREADY_BUILT);
            $check($franken, SPC_STATUS_ALREADY_BUILT);
            file_put_contents('app/index.php', 'second');
            $check($php, SPC_STATUS_ALREADY_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            unlink(BUILD_BIN_PATH . '/frankenphp');
            $check($franken, SPC_STATUS_BUILT);
            unlink(BUILD_MODULES_PATH . '/example.so');
            $check($php, SPC_STATUS_BUILT);
            file_put_contents(BUILD_INCLUDE_PATH . '/php/main/php.h', 'changed');
            $check($php, SPC_STATUS_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            $builder->setArgument('extensions', 'json,curl');
            $check($php, SPC_STATUS_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            $builder->setArgument('craft-env', ['CFLAGS' => '-Os']);
            $check($php, SPC_STATUS_BUILT);
            $check($php, SPC_STATUS_ALREADY_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            mkdir('other-app');
            file_put_contents('other-app/index.php', 'new app');
            $builder->changeApp('other-app');
            $check($php, SPC_STATUS_ALREADY_BUILT);
            $check($franken, SPC_STATUS_BUILT);
            $check($franken, SPC_STATUS_ALREADY_BUILT);
            $builder->fail = true;
            unlink(BUILD_BIN_PATH . '/php');
            try {
                $check($php, SPC_STATUS_BUILT);
                throw new RuntimeException('Missing build failure');
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'build failed') {
                    throw $error;
                }
            }
            $builder->fail = false;
            file_put_contents(BUILD_BIN_PATH . '/php', 'cli');
            $check($php, SPC_STATUS_BUILT);
            FIXTURE;
        try {
            $script = $dir . '/fixture.php';
            file_put_contents($script, $fixture);
            $process = proc_open(
                [PHP_BINARY, $script, ROOT_DIR],
                [1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                $pipes,
                $dir,
                env_vars: array_replace(getenv(), [
                    'BUILD_ROOT_PATH' => $dir . '/buildroot',
                    'BUILD_BIN_PATH' => $dir . '/buildroot/bin',
                    'BUILD_MODULES_PATH' => $dir . '/buildroot/modules',
                    'BUILD_LIB_PATH' => $dir . '/buildroot/lib',
                    'BUILD_INCLUDE_PATH' => $dir . '/buildroot/include',
                    'SOURCE_PATH' => $dir . '/source',
                    'DOWNLOAD_PATH' => $dir . '/downloads',
                    'SPC_ENABLE_LOG_FILE' => '0',
                ]),
            );
            $this->assertIsResource($process);
            $this->assertSame(0, proc_close($process), (string) file_get_contents($dir . '/stderr'));
        } finally {
            FileSystem::removeDir($dir);
        }
    }
}
