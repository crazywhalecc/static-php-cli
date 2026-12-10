<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class FrankenPhpRuntimeTest extends TestCase
{
    public function testStampRejectsChangedNativeOptionsAndRuntimeFiles(): void
    {
        $dir = sys_get_temp_dir() . '/spc-frankenphp-runtime-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $fixture = <<<'FIXTURE'
            <?php
            require $argv[1] . '/vendor/autoload.php';
            require $argv[1] . '/src/bootstrap.php';
            use StaticPHP\Artifact\ArtifactCache;
            use StaticPHP\DI\ApplicationContext;
            use StaticPHP\Exception\ValidationException;
            use StaticPHP\Package\FrankenPhpRuntime;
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

            $installer = new class([], false) extends PackageInstaller {
                public function getTargetPackage(string $package_name): ?TargetPackage
                {
                    return new TargetPackage('frankenphp', 'target');
                }
            };
            $builder = ApplicationContext::get(PackageBuilder::class);
            $builder->setArgument('extensions', 'json');

            $expectRejection = static function (string $reason) use ($installer): void {
                try {
                    FrankenPhpRuntime::validate($installer);
                } catch (ValidationException $error) {
                    if (str_contains($error->getMessage(), $reason)) {
                        return;
                    }
                    throw $error;
                }
                throw new RuntimeException("Expected rejection for {$reason}");
            };

            $expectRejection('missing or unsupported runtime stamp');
            FrankenPhpRuntime::record($installer);
            $key = FrankenPhpRuntime::validate($installer);
            file_put_contents(BUILD_LIB_PATH . '/frankenphp', 'previous app executable');
            if ($key !== FrankenPhpRuntime::validate($installer)) {
                throw new RuntimeException('An app output altered the native fingerprint.');
            }

            $builder->setArgument('extensions', 'json,curl');
            $expectRejection('changed options');
            $builder->setArgument('extensions', 'json');
            file_put_contents(BUILD_INCLUDE_PATH . '/php/main/php.h', 'changed header');
            $expectRejection('changed files');
            unlink(BUILD_LIB_PATH . '/libphp.a');
            $expectRejection('libphp.a');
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
