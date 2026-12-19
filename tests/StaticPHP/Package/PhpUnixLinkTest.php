<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use Package\Target\php\unix;
use PHPUnit\Framework\TestCase;
use StaticPHP\Config\PackageConfig;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Package\Package;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Toolchain\Interface\ToolchainInterface;
use StaticPHP\Toolchain\ZigToolchain;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class PhpUnixLinkTest extends TestCase
{
    public function testProgramFlagsControlPieAndLimitExportsOnlyOnStaticMusl(): void
    {
        $dir = sys_get_temp_dir() . '/spc-php-link-' . bin2hex(random_bytes(4));
        $php = new class($dir) {
            use unix {
                makeVars as public;
            }

            public function __construct(private string $dir) {}

            public function getLibDir(): string
            {
                return $this->dir;
            }
        };
        $installer = $this->createMock(PackageInstaller::class);
        $package = $this->createMock(TargetPackage::class);
        $installer->method('getResolvedPackages')->willReturnCallback(static fn (string $class = Package::class): array => $package instanceof $class ? ['php' => $package] : []);
        $configs = new \ReflectionProperty(PackageConfig::class, 'package_configs');
        $savedConfigs = $configs->getValue();
        $env = ['SPC_TARGET', 'SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_PROGRAM', 'SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS', 'SPC_DEFAULT_LDFLAGS', 'LDFLAGS'];
        $saved = [];
        foreach ($env as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }
        ApplicationContext::set(ToolchainInterface::class, new ZigToolchain());
        try {
            $configs->setValue(null, ['php' => ['type' => 'target']]);
            putenv('SPC_TARGET=x86_64-linux-musl');
            putenv('SPC_DEFAULT_LDFLAGS=-Wl,--gc-sections');
            putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS=-Wl,-z,now');
            $default = $php->makeVars($installer);
            $script = "{$dir}/php-static.ld";
            $this->assertStringContainsString("-all-static -pie -Wl,-T,{$script}", $default['EXTRA_LDFLAGS_PROGRAM']);
            $this->assertStringNotContainsString($script, $default['EXTRA_LDFLAGS']);
            $this->assertStringContainsString('local: *;', file_get_contents($script));

            putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_PROGRAM=-Wl,-s -no-pie');
            $vars = $php->makeVars($installer);
            $this->assertSame($default['EXTRA_LDFLAGS'], $vars['EXTRA_LDFLAGS']);
            $this->assertSame('-Wl,-z,now ' . $vars['EXTRA_LDFLAGS'] . " -all-static -Wl,-s -no-pie -Wl,-T,{$script}", $vars['EXTRA_LDFLAGS_PROGRAM']);

            putenv('SPC_DEFAULT_LDFLAGS=-no-pie');
            putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_PROGRAM=-Wl,-s');
            $global = $php->makeVars($installer);
            $this->assertStringContainsString('-no-pie', $global['EXTRA_LDFLAGS']);
            $this->assertSame('-Wl,-z,now ' . $global['EXTRA_LDFLAGS'] . " -all-static -Wl,-s -Wl,-T,{$script}", $global['EXTRA_LDFLAGS_PROGRAM']);

            putenv('SPC_DEFAULT_LDFLAGS=-Wl,--gc-sections');
            foreach (['x86_64-linux-musl -dynamic', 'x86_64-linux-gnu'] as $target) {
                putenv("SPC_TARGET={$target}");
                $this->assertSame('-Wl,-z,now ' . $vars['EXTRA_LDFLAGS'] . ' -Wl,-s -pie', $php->makeVars($installer)['EXTRA_LDFLAGS_PROGRAM']);
            }
            putenv('SPC_TARGET=aarch64-macos');
            $this->assertSame('-Wl,-z,now ' . $vars['EXTRA_LDFLAGS'] . ' -Wl,-s', $php->makeVars($installer)['EXTRA_LDFLAGS_PROGRAM']);
        } finally {
            $configs->setValue(null, $savedConfigs);
            foreach ($saved as $name => $value) {
                $value === false ? putenv($name) : putenv("{$name}={$value}");
            }
            ApplicationContext::reset();
            FileSystem::removeDir($dir);
        }
    }
}
