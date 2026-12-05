<?php

declare(strict_types=1);

namespace StaticPHP\Runtime\Executor;

use StaticPHP\Exception\EnvironmentException;
use StaticPHP\Package\Package;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\GccNativeToolchain;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Toolchain\ZigToolchain;
use StaticPHP\Util\SPCConfigUtil;
use StaticPHP\Util\System\UnixUtil;

class UnixCargoExecutor
{
    public function __construct(private readonly Package $package) {}

    /**
     * @param  array<string, string> $env Build environment overrides
     * @return list<string>
     */
    public static function missingCommands(array $env = []): array
    {
        $missing = [];
        $paths = isset($env['PATH']) ? explode(PATH_SEPARATOR, $env['PATH']) : [];
        $rustc = $env['RUSTC'] ?? (getenv('RUSTC') ?: 'rustc');
        foreach (['cargo' => 'cargo', 'rustc' => $rustc] as $name => $command) {
            $path = UnixUtil::findCommand($command, $paths);
            if ($path === null || !is_executable($path)) {
                $missing[] = $name;
            }
        }
        return $missing;
    }

    /**
     * Run a locked Cargo release build and return the release directory.
     *
     * @param array<string, string> $env                Build environment
     * @param null|string           $rebuild_dependency Cargo package whose cached build output must be invalidated
     */
    public function build(array $env = [], ?string $rebuild_dependency = null, bool $staticlib = false): string
    {
        if (($missing = self::missingCommands($env)) !== []) {
            throw new EnvironmentException(
                'Missing Rust build tools: ' . implode(', ', $missing),
                'Run bin/spc doctor --with-rust.'
            );
        }

        $source = $this->package->getSourceRoot();
        if (is_a(ToolchainManager::getToolchainClass(), GccNativeToolchain::class, true)) {
            // Use the target whose standard library ships with the host compiler.
            $rustc = $env['RUSTC'] ?? (getenv('RUSTC') ?: 'rustc');
            [$status, $output] = shell()->setEnv($env)->execWithResult(escapeshellarg($rustc) . ' --print host-tuple');
            $target = trim($output[0] ?? '');
            if ($status !== 0 || $target === '') {
                throw new EnvironmentException("Cannot determine the native Rust target using {$rustc}.");
            }
        } else {
            $arch = SystemTarget::getTargetArch();
            $libc = SystemTarget::getLibc() === 'musl' ? 'musl' : 'gnu';
            $target = SystemTarget::getTargetOS() === 'Darwin' ? "{$arch}-apple-darwin" : "{$arch}-unknown-linux-{$libc}";
        }
        $release_dir = "{$source}/target/{$target}/release";
        $options = '--locked --release --target ' . escapeshellarg($target) . ' --target-dir target';

        $config = (new SPCConfigUtil(['no_php' => !$this->package instanceof PhpExtensionPackage]))
            ->configForResolvedBuild([$this->package->getName()], $this->package->getInstaller());
        $shell = shell()->cd($source)->setEnv(['CFLAGS' => $config['cflags']])->setEnv($env);
        if (ToolchainManager::getToolchain() instanceof ZigToolchain) {
            // The cc crate adds a Rust target triple that Zig rejects. SPC's wrapper supplies the target.
            $shell->setEnv(['CRATE_CC_NO_DEFAULTS' => '1']);
        }

        if ($rebuild_dependency !== null && is_dir($release_dir)) {
            $shell->exec("cargo clean {$options} -p " . escapeshellarg($rebuild_dependency));
        }
        $jobs = $this->package->getBuilder()->concurrency;
        $command = $staticlib ? 'cargo rustc --lib --crate-type staticlib' : 'cargo build';
        $shell->exec("{$command} {$options} --jobs {$jobs}");

        return $release_dir;
    }
}
