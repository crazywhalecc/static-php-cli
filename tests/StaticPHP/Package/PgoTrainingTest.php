<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use Package\Target\php;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StaticPHP\Exception\ExecutionException;
use StaticPHP\Exception\ValidationException;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Registry\PackageLoader;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\Pgo\PgoContext;
use StaticPHP\Util\Pgo\PgoTraining;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;

/**
 * @internal
 */
class PgoTrainingTest extends TestCase
{
    private string $dir;

    private array $env;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('PGO training uses Unix toolchains');
        }
        $this->dir = sys_get_temp_dir() . '/spc-pgo-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0700);
        foreach (['CC', 'PATH', 'SPC_CMD_VAR_PHP_EMBED_TYPE', 'SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS'] as $name) {
            $this->env[$name] = getenv($name);
        }
        putenv("CC={$this->dir}/cc");
        putenv("PATH={$this->dir}:" . getenv('PATH'));
        $this->executable('cc', "echo '#define __GNUC__ 16'\necho '#define __aarch64__ 1'");
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            foreach ($this->env as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
            FileSystem::removeDir($this->dir);
        }
    }

    public function testRepeatableOptionTrainsGccWithTheInstrumentedCli(): void
    {
        $package = new php('php', 'target');
        $package->init($package);
        $options = $package->_exportBuildOptions();
        $definition = new InputDefinition([$options['pgo-train'], $options['pgo-jit']]);
        $defaults = new ArgvInput(['spc'], $definition);
        self::assertSame([], $defaults->getOption('pgo-train'));
        self::assertFalse($defaults->getOption('pgo-jit'));
        $args = new ArgvInput(['spc', '--pgo-train=zend', "--pgo-train=exec:{$this->dir}/run me", '--pgo-jit'], $definition);
        self::assertTrue($args->getOption('pgo-jit'));
        $this->executable('php', 'printf "%s\n" "$*" >> ' . $this->dir . '/raw/zend_execute.gcda');
        $this->executable('run me', '"$SPC_PGO_PHP" custom.php');
        $training = new PgoTraining($this->dir, $this->dir, $args->getOption('pgo-train'), false, 80600);
        self::assertTrue($training->disableGccGlobalRegs);
        self::assertStringContainsString('-fprofile-generate=', $training->flags);
        $package->addStage('trainPgo', [$package, 'trainPgo']);
        $package->runStage('trainPgo', [PgoTraining::class => $training]);
        $training->useProfile();
        self::assertStringContainsString("-fprofile-use={$this->dir}/raw", $training->flags);
        self::assertSame([
            "-d opcache.enable_cli=1 {$this->dir}/Zend/bench.php",
            "-d opcache.enable_cli=0 {$this->dir}/Zend/bench.php",
            'custom.php',
        ], file("{$this->dir}/raw/zend_execute.gcda", FILE_IGNORE_NEW_LINES));
    }

    public function testAutomaticTrainingConflictsWithManualPgo(): void
    {
        $input = $this->createStub(InputInterface::class);
        $input->method('getOption')->willReturnCallback(static fn ($name) => $name === 'pgo');
        $options = ['pgo-train' => ['zend']];
        $this->expectException(WrongUsageException::class);
        $this->expectExceptionMessage('cannot be combined');
        PgoContext::tryFromInput($input, ['cli'], $options);
    }

    public function testJitOptionRequiresTraining(): void
    {
        $package = $this->createStub(TargetPackage::class);
        $package->method('getName')->willReturn('php');
        $package->method('getBuildOption')->willReturnCallback(static fn ($key) => $key === 'pgo-jit');
        $this->expectException(WrongUsageException::class);
        $this->expectExceptionMessage('--pgo-jit requires --pgo-train');
        (new php('php', 'target'))->validate($package);
    }

    public function testJitProbeUsesTemporaryIniAndDiscardsItsOwnProfile(): void
    {
        putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS=-release zts-86');
        $this->executable('php', <<<'SH'
            test "$1" = -r
            test "$SPC_PGO_JIT" = 1
            test -f "$PHPRC"
            test -d "$PHP_INI_SCAN_DIR"
            printf "%s\n" "$2" > "$PHPRC.probe"
            echo probe > "$(dirname "$PHPRC")/raw/zend_execute.gcda"
            SH);
        $installer = $this->createStub(PackageInstaller::class);
        $installer->method('getPhpExtensionPackage')->willReturnCallback(static function (string $name): PhpExtensionPackage {
            $ext = new PhpExtensionPackage($name);
            $ext->setBuildShared();
            $ext->setBuildStatic($name === 'intl');
            return $ext;
        });
        mkdir("{$this->dir}/public");
        mkdir("{$this->dir}/vendor");
        touch("{$this->dir}/public/index.php");
        touch("{$this->dir}/vendor/autoload_runtime.php");
        $training = new PgoTraining($this->dir, $this->dir, ["symfony:{$this->dir}"], true, 80600, jit: true);
        $training->prepare($installer);
        $file = "{$this->dir}/php.ini";
        self::assertSame($file, $training->env['PHPRC']);
        self::assertSame("{$this->dir}/conf.d", $training->env['PHP_INI_SCAN_DIR']);
        $ini = file_get_contents($file);
        self::assertStringContainsString('opcache.jit=tracing', $ini);
        self::assertStringContainsString('opcache.jit_buffer_size=128M', $ini);
        self::assertStringContainsString('opcache.jit_max_root_traces=65536', $ini);
        self::assertStringContainsString('zend_extension="' . BUILD_MODULES_PATH . '/opcache-zts-86.so"', $ini);
        self::assertStringContainsString('extension="' . BUILD_MODULES_PATH . '/pdo-zts-86.so"', $ini);
        self::assertStringContainsString('extension="' . BUILD_MODULES_PATH . '/pdo_sqlite-zts-86.so"', $ini);
        self::assertStringNotContainsString('intl-', $ini);
        self::assertStringContainsString('opcache_get_status', file_get_contents("{$file}.probe"));
        self::assertFileDoesNotExist("{$this->dir}/raw/zend_execute.gcda");
    }

    public function testFailedJitProbeAbortsTraining(): void
    {
        $this->executable('php', 'exit 1');
        $training = new PgoTraining($this->dir, $this->dir, ['zend'], false, 80600, jit: true);
        $this->expectException(ExecutionException::class);
        $training->prepare($this->createStub(PackageInstaller::class));
    }

    public static function sharedProfileProvider(): array
    {
        $cli = '#php#Zend#zend_execute.gcda';
        $pic = '#php#Zend#.libs#zend_execute.gcda';
        return [
            'CLI only' => [[$cli], true, false],
            'shared libphp only' => [[$pic], true, false],
            'both' => [[$cli, $pic], true, true],
            'embed target with CLI profile' => [[$cli], false, false],
            'embed target with shared profile' => [[$pic], false, true],
        ];
    }

    #[DataProvider('sharedProfileProvider')]
    public function testGccNeedsProfilesForShippedTargets(array $profiles, bool $cli, bool $valid): void
    {
        putenv('SPC_CMD_VAR_PHP_EMBED_TYPE=shared');
        $installer = $this->createStub(PackageInstaller::class);
        $installer->method('isPackageResolved')->willReturnMap([['php-embed', true]]);
        $training = new PgoTraining($this->dir, $this->dir, ['hooks'], true, 80600, deployCli: $cli);
        self::assertSame(($cli ? BUILD_BIN_PATH : $this->dir) . '/php', $training->php);
        $training->prepare($installer);
        foreach ($profiles as $name) {
            file_put_contents("{$this->dir}/raw/{$name}", 'data');
        }
        if (!$valid) {
            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage('Missing GCC profile');
        }
        $training->useProfile();
        self::assertFalse($training->instrumenting());
    }

    public function testBeforeStageCanAddWorkloadsAfterPreparingFixtures(): void
    {
        $this->executable('php', 'echo "$3" >> ' . $this->dir . '/raw/zend_execute.gcda');
        $training = new PgoTraining($this->dir, $this->dir, ['hooks'], false, 80600);
        $this->runWithHook('before_stages', $training, static function (PgoTraining $training): void {
            file_put_contents("{$training->dir}/raw/zend_execute.gcda", 'setup counters');
            $training->resetProfiles();
            touch("{$training->dir}/fixture.php");
            $training->addWorkloads(["script:{$training->dir}/fixture.php"]);
        });
        $training->useProfile();
        self::assertSame(array_fill(0, 2, "{$this->dir}/fixture.php"), file("{$this->dir}/raw/zend_execute.gcda", FILE_IGNORE_NEW_LINES));
    }

    public function testClangMergesRawProfilesAfterHookTraining(): void
    {
        $this->executable('cc', "echo '#define __GNUC__ 4'\necho '#define __clang_major__ 22'");
        $this->executable('llvm-profdata-22', 'test "$1" = merge && test "$2" = -o && cat "$4"/*.profraw > "$3"');
        $training = new PgoTraining($this->dir, $this->dir, ['hooks'], true, 80600);
        self::assertFalse($training->disableGccGlobalRegs);
        self::assertStringContainsString('%p', $training->env['LLVM_PROFILE_FILE']);
        self::assertSame(BUILD_BIN_PATH . '/frankenphp', $training->env['SPC_PGO_FRANKENPHP']);
        $this->runWithHook('after_stages', $training, static function (PgoTraining $training): void {
            file_put_contents("{$training->dir}/raw/1.profraw", 'cli');
            file_put_contents("{$training->dir}/raw/2.profraw", 'worker');
        });
        $training->useProfile();
        self::assertSame("-fprofile-use={$this->dir}/php.profdata", $training->flags);
        self::assertSame('cliworker', file_get_contents("{$this->dir}/php.profdata"));
    }

    public function testHomebrewRunsTheMixedScriptThreeTimesPerCacheMode(): void
    {
        touch("{$this->dir}/mixed.php");
        $this->executable('php', 'echo "$2 ${3##*/}" >> ' . $this->dir . '/raw/zend_execute.gcda');
        $training = new PgoTraining($this->dir, $this->dir, ["homebrew:{$this->dir}/mixed.php"], false, 80600);
        $training->train();
        $runs = file("{$this->dir}/raw/zend_execute.gcda", FILE_IGNORE_NEW_LINES);
        self::assertSame([
            'opcache.enable_cli=1 bench.php' => 1,
            'opcache.enable_cli=0 bench.php' => 1,
            'opcache.enable_cli=1 mixed.php' => 3,
            'opcache.enable_cli=0 mixed.php' => 3,
        ], array_count_values($runs));
    }

    public function testMissingProfilesDoNotSilentlyProduceAnUntrainedBuild(): void
    {
        $training = new PgoTraining($this->dir, $this->dir, ['hooks'], false, 80500);
        self::assertFalse($training->disableGccGlobalRegs);
        touch("{$this->dir}/raw/zend_execute.gcda");
        $this->expectException(ValidationException::class);
        $training->useProfile();
    }

    public function testProfileMustStillExistAfterTrainingHooks(): void
    {
        $this->executable('php', 'echo data >> ' . $this->dir . '/raw/zend_execute.gcda');
        $training = new PgoTraining($this->dir, $this->dir, ['zend'], false, 80600);
        $training->train();
        unlink("{$this->dir}/raw/zend_execute.gcda");
        $this->expectException(ValidationException::class);
        $training->useProfile();
    }

    public function testFrankenphpInstrumentationIsRestoredOnFailure(): void
    {
        $training = new PgoTraining($this->dir, $this->dir, ['hooks'], false, 80600);
        $training->useFrankenphp("{$this->dir}/cached-server");
        $training->addWorkloads(['hello']);
        self::assertSame("{$this->dir}/cached-server", $training->env['SPC_PGO_FRANKENPHP']);
        $package = new php('php', 'target');
        mkdir("{$this->dir}/main");
        $main = "{$this->dir}/main/main.c";
        $original = 'void shutdown_wrapper(void) { php_module_shutdown(); }';
        file_put_contents($main, $original);
        $package->addStage('makeForUnix', static function () use ($main): void {
            self::assertStringContainsString('__gcov_dump()', file_get_contents($main));
            throw new ValidationException('build failed');
        });
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('build failed');
        try {
            $package->instrumentPgo($package, $training);
        } finally {
            self::assertSame($original, file_get_contents($main));
        }
    }

    public function testFailedCustomTrainerAbortsTheBuild(): void
    {
        $this->executable('fail', 'exit 1');
        $training = new PgoTraining($this->dir, $this->dir, ["exec:{$this->dir}/fail"], false, 80600);
        $this->expectException(ExecutionException::class);
        $training->train();
    }

    public function testSymfonyRequiresFrankenphp(): void
    {
        $this->expectException(WrongUsageException::class);
        $this->expectExceptionMessage('FrankenPHP');
        new PgoTraining($this->dir, $this->dir, ['symfony:demo'], false, 80600);
    }

    private function runWithHook(string $name, PgoTraining $training, callable $hook): void
    {
        $package = new php('php', 'target');
        $package->addStage('trainPgo', [$package, 'trainPgo']);
        $hooks = new \ReflectionProperty(PackageLoader::class, $name);
        $previous = $hooks->getValue();
        $hooks->setValue(null, ['php' => ['trainPgo' => [[$hook, null, []]]]]);
        try {
            $package->runStage('trainPgo', [PgoTraining::class => $training]);
        } finally {
            $hooks->setValue(null, $previous);
        }
    }

    private function executable(string $file, string $code): void
    {
        file_put_contents("{$this->dir}/{$file}", "#!/bin/sh\nset -eu\n{$code}\n");
        chmod("{$this->dir}/{$file}", 0700);
    }
}
