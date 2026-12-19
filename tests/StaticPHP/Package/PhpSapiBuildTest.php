<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use Package\Target\php\unix;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\Pgo\PgoContext;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class PhpSapiBuildTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (SystemTarget::getTargetOS() !== 'Linux') {
            self::markTestSkipped('This fixture uses GNU make and the Linux shared libphp target.');
        }
        $this->dir = sys_get_temp_dir() . '/spc-sapi-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        putenv('SPC_CMD_VAR_PHP_EMBED_TYPE=shared');
        putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP=-ftls-model=initial-exec');
        putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS=');
        file_put_contents($this->dir . '/libtool', <<<'SH'
build_old_libs=yes
build_libtool_libs=yes
pic_mode=default
pic_flag=-fPIC
command="$base_compile $qsrcfile $pic_flag"
echo $command
SH);
        file_put_contents($this->dir . '/Makefile', <<<'MAKE'
EXTENSION_DIR = /modules
OVERALL_TARGET = libphp.la
PHP_GLOBAL_OBJS = core.lo
PHP_SAPI_OBJS = embed.lo cli.lo
$(shell echo $(MAKECMDGOALS) >> invocations)
cli: core.lo cli.lo
cgi: core.lo cgi.lo
fpm: core.lo fpm.lo
libphp.la: $(PHP_GLOBAL_OBJS) $(PHP_SAPI_OBJS)
cli cgi fpm libphp.la:
	@echo $(EXTRA_CFLAGS) >> $@
%.lo:
	@echo $(EXTRA_CFLAGS) > $@
	@sh libtool >> $@
	@echo $@ >> compiled
install-sapi: libphp.la
install-modules: module.lo
install-build install-programs install-headers:
	@:
clean:
	@rm -f *.lo libphp.la

MAKE);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            FileSystem::removeDir($this->dir);
        }
    }

    public function testOneMakeBuildsAllSapisAndIsolatesPicFlags(): void
    {
        $calls = $this->build(['cli', 'cgi', 'fpm', 'embed']);
        self::assertSame(['clean', 'cli cgi fpm libphp.la', 'install-sapi install-modules install-build install-headers install-programs'], $calls);
        $compiled = file($this->dir . '/compiled', FILE_IGNORE_NEW_LINES);
        sort($compiled);
        self::assertSame(['cgi.lo', 'cli.lo', 'core.lo', 'embed.lo', 'fpm.lo', 'module.lo'], $compiled);
        foreach (['core.lo', 'cli.lo', 'embed.lo'] as $object) {
            self::assertSame("-O2\n-fPIC -ftls-model=initial-exec\n", file_get_contents($this->dir . '/' . $object));
        }
        foreach (['cgi.lo', 'fpm.lo', 'module.lo'] as $object) {
            self::assertSame("-O2\n-fPIC\n", file_get_contents($this->dir . '/' . $object));
        }
        self::assertSame("-O2 -ftls-model=initial-exec\n", file_get_contents($this->dir . '/libphp.la'));
        foreach (['cli', 'cgi', 'fpm'] as $sapi) {
            self::assertSame("-O2\n", file_get_contents($this->dir . '/' . $sapi));
        }
    }

    public function testDefaultFlagsNeedNoLibtoolPatch(): void
    {
        putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP=');
        $libtool = file_get_contents($this->dir . '/libtool');
        $calls = $this->build(['fpm', 'embed']);
        self::assertSame('fpm libphp.la', $calls[1]);
        self::assertSame($libtool, file_get_contents($this->dir . '/libtool'));
    }

    public function testVersionedEmbedTargetComesFromPhpMakefile(): void
    {
        putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP=');
        $makefile = $this->dir . '/Makefile';
        file_put_contents($makefile, str_replace('libphp.la', 'libphp7.la', file_get_contents($makefile)));
        self::assertSame('cli libphp7.la', $this->build(['cli', 'embed'])[1]);
    }

    public function testPartialBuildWithoutCli(): void
    {
        self::assertSame(['clean', 'cgi fpm'], $this->build(['cgi', 'fpm']));
    }

    public function testBootstrapOnlyBuildsCliWithoutDeployment(): void
    {
        self::assertSame(['clean', 'cli'], $this->build(['cli', 'cgi', 'fpm', 'embed'], true));
    }

    public function testIncompatibleLibtoolKeepsSeparateEmbedBuild(): void
    {
        $libtool = $this->dir . '/libtool';
        file_put_contents($libtool, str_replace('pic_mode=default', 'pic_mode=yes', file_get_contents($libtool)));
        $calls = $this->build(['cli', 'fpm', 'embed']);
        self::assertSame(['clean', 'cli fpm', 'clean', 'libphp.la'], array_slice($calls, 0, 4));
        self::assertSame("-O2 -ftls-model=initial-exec\n", file_get_contents($this->dir . '/libphp.la'));
    }

    public function testPgoHooksKeepSeparateBuilds(): void
    {
        ApplicationContext::set(PgoContext::class, new PgoContext(PgoContext::MODE_USE, $this->dir));
        self::assertSame(['clean', 'cli', 'cgi', 'fpm'], $this->build(['cli', 'cgi', 'fpm']));
    }

    private function build(array $sapis, bool $bootstrap = false): array
    {
        $package = $this->getMockBuilder(TargetPackage::class)->setConstructorArgs(['php', 'target'])
            ->onlyMethods(['getSourceDir', 'getLibDir'])->getMock();
        $package->method('getSourceDir')->willReturn($this->dir);
        $package->method('getLibDir')->willReturn($this->dir);
        $extension = $this->createMock(PhpExtensionPackage::class);
        $extension->method('isBuildShared')->willReturn(true);
        $extension->method('isBuildWithPhp')->willReturn(true);
        $installer = $this->createMock(PackageInstaller::class);
        $resolved = array_map(static fn ($sapi) => 'php-' . $sapi, $sapis);
        $installer->method('isPackageResolved')->willReturnCallback(static fn ($name) => $name === 'php' || in_array($name, $resolved, true));
        $installer->method('getResolvedPackages')->willReturn([$extension]);
        ApplicationContext::set(PackageInstaller::class, $installer);
        $builder = $this->getMockBuilder(PackageBuilder::class)->onlyMethods(['deployBinary'])->getMock();
        $builder->expects(self::exactly($bootstrap ? 0 : count(array_diff($sapis, ['embed']))))->method('deployBinary');
        $target = new class {
            use unix;

            private function makeVars(PackageInstaller $installer): array
            {
                return ['EXTRA_CFLAGS' => '-O2'];
            }
        };
        foreach (['makeCliForUnix', 'makeCgiForUnix', 'makeFpmForUnix', 'makeEmbedForUnix'] as $stage) {
            $package->addStage($stage, [$target, $stage]);
        }
        $package->addStage('patchUnixEmbedScripts', static function (): void {});
        $target->makeForUnix($package, $installer, $bootstrap);
        return file($this->dir . '/invocations', FILE_IGNORE_NEW_LINES);
    }
}
