<?php

declare(strict_types=1);

namespace StaticPHP\Util\Pgo;

use StaticPHP\Exception\ValidationException;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\System\UnixUtil;

final class PgoTraining
{
    public readonly string $php;

    public readonly bool $disableGccGlobalRegs;

    public private(set) array $env;

    public private(set) string $flags;

    private readonly ?string $profdata;

    /** @var list<array{string, ?string}> */
    private array $workloads = [];

    private array $lastProfile = [];

    private bool $sharedEmbed = false;

    public function __construct(
        public readonly string $source,
        public readonly string $dir,
        array $workloads,
        bool $frankenphp,
        int $phpVersion,
        private readonly bool $jit = false,
        private readonly bool $deployCli = false,
    ) {
        $this->php = ($deployCli ? BUILD_BIN_PATH : $dir) . '/php';

        // Probe CC itself: a toolchain's default can be overridden, and Zig drives Clang.
        $cc = getenv('CC') ?: 'cc';
        [$status, $macros] = shell()->execWithResult("{$cc} -dM -E -x c /dev/null", false);
        $defines = implode("\n", $macros);
        $clang = preg_match('/^#define __clang_major__ (\d+)/m', $defines, $version);
        if ($status !== 0 || (!$clang && !preg_match('/^#define __GNUC__ (\d+)/m', $defines, $version))) {
            throw new WrongUsageException('PHP PGO requires GCC or Clang.');
        }
        $this->disableGccGlobalRegs = !$clang && (int) $version[1] >= 16 && $phpVersion >= 80600
            && preg_match('/^#define __(x86_64|aarch64)__ /m', $defines);
        $this->profdata = $clang ? self::findProfdata($version[1]) : null;
        $this->flags = "-fprofile-generate={$dir}/raw -fprofile-update=atomic";
        $this->env = [
            'SPC_PGO_PHP' => $this->php,
            'PHPRC' => "{$dir}/php.ini",
            'PHP_INI_SCAN_DIR' => "{$dir}/conf.d",
            'SPC_PGO_JIT' => $jit ? '1' : '0',
            ...($clang ? ['LLVM_PROFILE_FILE' => "{$dir}/raw/%p-%m.profraw"] : []),
            (PHP_OS_FAMILY === 'Darwin' ? 'DYLD_LIBRARY_PATH' : 'LD_LIBRARY_PATH') => BUILD_LIB_PATH,
        ];
        if ($frankenphp) {
            $this->useFrankenphp(BUILD_BIN_PATH . '/frankenphp');
        }
        $this->addWorkloads($workloads);
        FileSystem::createDir("{$dir}/raw");
    }

    /** A before-instrumentation hook can select a staged server linked to shared libphp. */
    public function useFrankenphp(string $binary): void
    {
        $this->env['SPC_PGO_FRANKENPHP'] = $binary;
    }

    public function instrumenting(): bool
    {
        return str_starts_with($this->flags, '-fprofile-generate=');
    }

    public function prepare(PackageInstaller $installer): void
    {
        $this->sharedEmbed = $installer->isPackageResolved('php-embed') && getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') === 'shared';
        $ini = $this->jit ? <<<'INI'
            opcache.enable=1
            opcache.enable_cli=1
            opcache.memory_consumption=256
            opcache.jit=tracing
            opcache.jit_buffer_size=128M
            opcache.jit_max_root_traces=65536
            opcache.jit_max_side_traces=4096
            opcache.jit_max_exit_counters=1048576
            opcache.jit_max_loop_unrolls=9
            opcache.jit_max_recursive_calls=9
            opcache.jit_max_recursive_returns=3
            opcache.jit_max_polymorphic_calls=16
            opcache.jit_max_trace_length=1024
            INI : '';
        $kinds = array_column($this->workloads, 0);
        $extensions = ['opcache'];
        if (in_array('symfony', $kinds, true)) {
            $extensions = [...$extensions, 'intl', 'pdo', 'pdo_sqlite'];
        }
        if (in_array('windows', $kinds, true)) {
            $extensions = [...$extensions, 'mysqlnd', 'mysqli'];
        }
        FileSystem::createDir($this->env['PHP_INI_SCAN_DIR']);
        FileSystem::createDir("{$this->dir}/sessions");
        FileSystem::writeFile($this->env['PHPRC'], $ini . "\nsession.save_path=\"{$this->dir}/sessions\"\n");
        $this->loadExtensions($installer, $extensions);
        if ($this->jit) {
            $probe = '$j = opcache_get_status(false)["jit"] ?? []; exit(!empty($j["on"]) && $j["kind"] === 5 ? 0 : 1);';
            shell()->setEnv($this->env)->exec(escapeshellarg($this->php) . ' -r ' . escapeshellarg($probe));
        }
        // Build helpers and the JIT check may have executed the instrumented CLI.
        $this->resetProfiles();
    }

    public function resetProfiles(): void
    {
        $this->lastProfile = [];
        FileSystem::resetDir("{$this->dir}/raw");
    }

    public function loadExtensions(PackageInstaller $installer, array $names): void
    {
        foreach ($names as $name) {
            $ext = $installer->getPhpExtensionPackage($name);
            if ($ext?->isBuildShared() && !$ext->isBuildStatic()) {
                $key = $name === 'opcache' ? 'zend_extension' : 'extension';
                FileSystem::writeFile($this->env['PHPRC'], "{$key}=\"" . $ext->getUnixSharedModulePath() . "\"\n", FILE_APPEND);
            }
        }
    }

    public function dumpCall(): string
    {
        return $this->profdata === null
            ? 'extern void __gcov_dump(void); __gcov_dump();'
            : 'extern int __llvm_profile_dump(void); __llvm_profile_dump();';
    }

    public function train(): void
    {
        foreach ($this->workloads as [$kind, $path]) {
            logger()->info(rtrim("Running PHP PGO training: {$kind} {$path}"));
            switch ($kind) {
                case 'hooks':
                    continue 2;
                case 'hello':
                    HttpTraining::hello($this->env['SPC_PGO_FRANKENPHP'], $this->dir, $this->env, $this->checkProfile(...));
                    continue 2;
                case 'embed':
                    if (!$this->sharedEmbed) {
                        throw new WrongUsageException('The embed workload requires shared libphp.');
                    }
                    FileSystem::copy(ROOT_DIR . '/src/globals/common-tests/embed.c', "{$this->dir}/embed.c");
                    FileSystem::copy("{$this->source}/Zend/bench.php", "{$this->dir}/embed.php");
                    $cc = getenv('CC') ?: 'cc';
                    $include = escapeshellarg(BUILD_INCLUDE_PATH . '/php');
                    shell()->cd($this->dir)->setEnv($this->env)
                        ->exec("{$cc} -I{$include} -I{$include}/main -I{$include}/Zend -I{$include}/TSRM embed.c -o embed -L" . escapeshellarg(BUILD_LIB_PATH) . ' -lphp')
                        ->exec('./embed');
                    break;
                case 'symfony':
                    HttpTraining::symfony($this->env['SPC_PGO_FRANKENPHP'], $path, $this->env, $this->checkProfile(...));
                    continue 2;
                case 'windows':
                    HttpTraining::windows($this->php, $path, $this->env, $this->dir, $this->checkProfile(...));
                    continue 2;
                case 'exec':
                    shell()->setEnv($this->env)->exec(escapeshellarg($path));
                    break;
                case 'script':
                    $this->runScript($path);
                    break;
                case 'zend':
                case 'homebrew':
                    $this->runScript("{$this->source}/Zend/bench.php");
                    if ($kind === 'homebrew') {
                        for ($i = 0; $i < 3; ++$i) {
                            $this->runScript($path);
                        }
                    }
                    break;
            }
            $this->checkProfile($kind);
        }
    }

    public function useProfile(): void
    {
        // Hooks can supply all training, including in an AfterStage callback.
        $this->checkProfile();
        if ($this->profdata !== null) {
            $file = "{$this->dir}/php.profdata";
            shell()->exec(escapeshellarg($this->profdata) . ' merge -o ' . escapeshellarg($file) . ' ' . escapeshellarg("{$this->dir}/raw"));
            $this->flags = "-fprofile-use={$file}";
        } else {
            if ($this->sharedEmbed) {
                $pic = array_filter(array_keys($this->lastProfile), static fn ($path) => str_contains($path, '#.libs#'));
                if (!$pic) {
                    throw new ValidationException('Missing GCC profile for shared libphp. Include hello or embed in --pgo-train.');
                }
                if ($this->deployCli && count($pic) === count($this->lastProfile)) {
                    throw new ValidationException('Missing GCC profile for the CLI. Include zend or a script in --pgo-train.');
                }
            }
            $this->flags = "-fprofile-use={$this->dir}/raw -fprofile-correction -fprofile-partial-training";
        }
    }

    /** A BeforeStage hook can supply additional workloads once its fixtures are ready. */
    public function addWorkloads(array $workloads): void
    {
        foreach ($workloads as $spec) {
            if (!is_string($spec)) {
                throw new WrongUsageException('Each PGO workload must be a string.');
            }
            [$kind, $path] = array_pad(explode(':', $spec, 2), 2, null);
            if ($path === null && !in_array($kind, ['zend', 'hello', 'embed', 'hooks'], true)) {
                [$kind, $path] = ['script', $kind];
            }
            if (in_array($kind, ['symfony', 'hello'], true) && !isset($this->env['SPC_PGO_FRANKENPHP'])) {
                throw new WrongUsageException("{$kind} training requires a FrankenPHP target with --enable-zts.");
            }
            $valid = match ($kind) {
                'zend', 'hello', 'embed', 'hooks' => $path === null,
                'symfony' => is_file("{$path}/public/index.php") && is_file("{$path}/vendor/autoload_runtime.php"),
                'windows' => is_file("{$path}/index.php"),
                'exec' => is_file($path) && is_executable($path),
                'homebrew', 'script' => is_file($path),
                default => false,
            };
            if (!$valid) {
                throw new WrongUsageException("Invalid --pgo-train workload or missing files: {$spec}");
            }
            $this->workloads[] = [$kind, $path === null ? null : realpath($path)];
        }
    }

    private function runScript(string $script): void
    {
        foreach ([1, 0] as $cache) {
            shell()->setEnv($this->env)->exec(escapeshellarg($this->php) . " -d opcache.enable_cli={$cache} " . escapeshellarg($script));
        }
    }

    private function checkProfile(?string $workload = null): void
    {
        // Clang writes per process. GCC accumulates in place, so check the VM counters changed.
        clearstatcache();
        $pattern = $this->profdata === null ? '*zend_execute.gcda' : '*.profraw';
        $profile = [];
        foreach (glob("{$this->dir}/raw/{$pattern}") ?: [] as $file) {
            if (filesize($file) > 0) {
                $profile[$file] = $this->profdata === null ? hash_file('sha256', $file) : true;
            }
        }
        if (!$profile || ($workload !== null && $this->lastProfile === $profile)) {
            $workload ??= 'trainPgo';
            throw new ValidationException("No fresh PHP profile from {$workload}. Check the instrumented binary and its shutdown.");
        }
        $this->lastProfile = $profile;
    }

    private static function findProfdata(string $major): string
    {
        foreach (["llvm-profdata-{$major}", 'llvm-profdata', PKG_ROOT_PATH . '/llvm-tools/bin/llvm-profdata'] as $name) {
            if ($path = UnixUtil::findCommand($name)) {
                return $path;
            }
        }
        throw new WrongUsageException("Clang PGO requires llvm-profdata matching Clang {$major} on PATH.");
    }
}
