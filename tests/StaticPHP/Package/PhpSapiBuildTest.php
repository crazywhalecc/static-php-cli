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
use StaticPHP\Registry\PackageLoader;
use StaticPHP\Toolchain\Interface\ToolchainInterface;
use StaticPHP\Util\FileSystem;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class PhpSapiBuildTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Requires a Unix shell and make.');
        }
        $this->dir = sys_get_temp_dir() . '/spc-sapi-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/Makefile', <<<'MAKE'
EXTENSION_DIR = /modules
OVERALL_TARGET = libphp$(PHP_MAJOR).la
EXTRA_LDFLAGS = -avoid-version -module
EXTRA_LIBS = -lconfigured
$(shell echo $(MAKECMDGOALS) >> invocations)
cli cgi fpm: %: bin-%
bin-cli bin-cgi bin-fpm: core.lo
libphp$(PHP_MAJOR).la: core.lo embed.lo
bin-cli bin-cgi bin-fpm libphp$(PHP_MAJOR).la:
	@echo $(EXTRA_LDFLAGS) $(EXTRA_LIBS) >> $@
	@echo $(MAKECMDGOALS) > $@.goals
micro:
	@echo $(EXTRA_CFLAGS) > $@
%.lo:
	@echo $(EXTRA_CFLAGS) >> $@
install-sapi: $(OVERALL_TARGET)
install-modules: module.lo
install-build install-programs install-headers clean:
	@:

MAKE);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            FileSystem::removeDir($this->dir);
        }
    }

    public function testOneMakeBuildsAllSapisWithTheirOwnLinkFlags(): void
    {
        $calls = $this->build(['cli', 'cgi', 'fpm', 'embed']);
        self::assertSame(['clean', 'cli cgi fpm spc-embed', 'install-sapi install-modules install-build install-headers install-programs'], $calls);
        foreach (['core.lo', 'embed.lo', 'module.lo'] as $object) {
            self::assertSame("-O2\n", file_get_contents($this->dir . '/' . $object));
        }
        foreach (['cli', 'cgi', 'fpm'] as $sapi) {
            self::assertSame("-Wl,-z,now -lprogram\n", file_get_contents($this->dir . '/bin-' . $sapi));
        }
        self::assertSame("-avoid-version -module -lconfigured\n", file_get_contents($this->dir . '/libphp.la'));
    }

    public function testVersionedEmbedTargetWithoutCli(): void
    {
        $makefile = $this->dir . '/Makefile';
        file_put_contents($makefile, "PHP_MAJOR = 7\n" . file_get_contents($makefile));
        $this->build(['fpm', 'embed']);
        self::assertSame("fpm spc-embed\n", file_get_contents($this->dir . '/libphp7.la.goals'));
    }

    public function testMicroKeepsItsOwnFlagsAndRunsBeforeEmbed(): void
    {
        mkdir($this->dir . '/sapi/micro', 0700, true);
        touch($this->dir . '/sapi/micro/php_micro_fileinfo.c');
        FileSystem::replaceFileStr($this->dir . '/Makefile', 'OVERALL_TARGET = libphp$(PHP_MAJOR).la', 'OVERALL_TARGET =');
        $calls = $this->build(['cli', 'micro', 'embed']);
        self::assertSame(['clean', 'cli', 'micro', 'install-sapi install-modules install-build install-headers install-programs'], $calls);
        self::assertSame("-O2 -DPHP_MICRO_FAKE_CLI\n", file_get_contents($this->dir . '/micro'));
        self::assertSame("-O2\n", file_get_contents($this->dir . '/embed.lo'));
    }

    public function testOnlySelectedExecutablesAreBuilt(): void
    {
        self::assertSame(['clean', 'cgi fpm'], $this->build(['cgi', 'fpm']));
    }

    public function testLaterStageHookRunsBeforeItsBuild(): void
    {
        $before_fpm = function (): void {
            file_put_contents($this->dir . '/invocations', "before-fpm\n", FILE_APPEND);
        };
        $hooks = PackageLoader::getAllBeforeStages();
        $hooks['php']['makeFpmForUnix'][] = [$before_fpm, null];
        (new \ReflectionProperty(PackageLoader::class, 'before_stages'))->setValue(null, $hooks);
        self::assertSame(['clean', 'cli', 'before-fpm', 'fpm'], $this->build(['cli', 'fpm']));
    }

    public function testBootstrapOnlyBuildsCliWithoutDeployment(): void
    {
        self::assertSame(['clean', 'cli'], $this->build(['cli', 'cgi', 'fpm', 'embed'], true));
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
        $installer->method('isPackageResolved')->willReturnCallback(static fn ($name) => in_array($name, $resolved, true));
        $installer->method('getResolvedPackages')->willReturn([$extension]);
        ApplicationContext::set(PackageInstaller::class, $installer);
        ApplicationContext::set(ToolchainInterface::class, $this->createMock(ToolchainInterface::class));
        $builder = $this->getMockBuilder(PackageBuilder::class)->setConstructorArgs([['with-micro-fake-cli' => true]])->onlyMethods(['deployBinary'])->getMock();
        $builder->expects(self::exactly($bootstrap ? 0 : count(array_diff($sapis, ['embed']))))->method('deployBinary');
        $target = new class {
            use unix;

            private function makeVars(PackageInstaller $installer): array
            {
                return ['EXTRA_CFLAGS' => '-O2', 'EXTRA_LDFLAGS' => '-Wl,-z,now', 'EXTRA_LIBS' => '-lprogram'];
            }
        };
        foreach (['makeCliForUnix', 'makeCgiForUnix', 'makeFpmForUnix', 'makeMicroForUnix', 'makeEmbedForUnix'] as $stage) {
            $package->addStage($stage, [$target, $stage]);
        }
        $package->addStage('patchUnixEmbedScripts', static function (): void {});
        $target->makeForUnix($package, $installer, $bootstrap);
        return file($this->dir . '/invocations', FILE_IGNORE_NEW_LINES);
    }
}
