<?php

declare(strict_types=1);

namespace StaticPHP\Runtime\Executor;

use StaticPHP\DI\ApplicationContext;
use StaticPHP\Exception\SPCException;
use StaticPHP\Exception\SPCInternalException;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Package\ToolPackage;
use StaticPHP\Runtime\Shell\UnixShell;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\InteractiveTerm;
use StaticPHP\Util\PkgConfigUtil;
use StaticPHP\Util\SPCConfigUtil;
use ZM\Logger\ConsoleColor;

/**
 * Unix-like OS cmake command executor.
 */
class UnixCMakeExecutor extends Executor
{
    protected UnixShell $shell;

    protected array $configure_args = [];

    protected array $ignore_args = [];

    protected ?string $build_dir = null;

    protected ?array $custom_default_args = null;

    protected int $steps = 3;

    protected bool $reset = true;

    protected PackageInstaller $installer;

    public function __construct(protected LibraryPackage|ToolPackage $package, ?PackageInstaller $installer = null)
    {
        parent::__construct($package);
        if ($installer !== null) {
            $this->installer = $installer;
        } elseif (ApplicationContext::has(PackageInstaller::class)) {
            $this->installer = ApplicationContext::get(PackageInstaller::class);
        } else {
            throw new SPCInternalException('PackageInstaller not found in container');
        }
        $this->initShell();

        // judge that this package has artifact.source and defined build stage
        if (!$this->package->hasStage('build')) {
            throw new SPCInternalException("Package {$this->package->getName()} does not have a build stage defined.");
        }
    }

    /**
     * Run cmake configure, build and install.
     *
     * @param string $build_pos Build position relative to build directory
     */
    public function build(string $build_pos = '..'): static
    {
        return $this->seekLogFileOnException(function () use ($build_pos) {
            // set cmake dir
            $this->initBuildDir();

            if ($this->reset) {
                FileSystem::resetDir($this->build_dir);
            }

            $this->shell = $this->shell->cd($this->build_dir);

            // config
            if ($this->steps >= 1) {
                $args = array_merge($this->configure_args, $this->getDefaultCMakeArgs());
                $args = array_diff($args, $this->ignore_args);
                $configure_args = implode(' ', $args);
                InteractiveTerm::setMessage('Building package: ' . ConsoleColor::yellow($this->package->getName()) . ' (cmake configure)');
                $this->shell->exec("cmake {$configure_args} {$build_pos}");
            }

            // make
            if ($this->steps >= 2) {
                $concurrency = ApplicationContext::get(PackageBuilder::class)->concurrency;
                InteractiveTerm::setMessage('Building package: ' . ConsoleColor::yellow($this->package->getName()) . ' (cmake build)');
                $this->shell->exec("cmake --build . -j {$concurrency}");
            }

            // install
            if ($this->steps >= 3) {
                InteractiveTerm::setMessage('Building package: ' . ConsoleColor::yellow($this->package->getName()) . ' (cmake install)');
                $this->shell->exec('make install');
            }

            return $this;
        });
    }

    /**
     * Execute a custom command.
     */
    public function exec(string $cmd): static
    {
        $this->shell->exec($cmd);
        return $this;
    }

    /**
     * Add optional package configuration.
     * This method checks if a package is available and adds the corresponding arguments to the CMake configuration.
     *
     * @param  string          $name       package name to check
     * @param  \Closure|string $true_args  arguments to use if the package is available (allow closure, returns string)
     * @param  string          $false_args arguments to use if the package is not available
     * @return $this
     */
    public function optionalPackage(string $name, \Closure|string $true_args, string $false_args = ''): static
    {
        if ($get = $this->installer->getResolvedPackages()[$name] ?? null) {
            logger()->info("Building package [{$this->package->getName()}] with {$name} support");
            $args = $true_args instanceof \Closure ? $true_args($get) : $true_args;
        } else {
            logger()->info("Building package [{$this->package->getName()}] without {$name} support");
            $args = $false_args;
        }
        $this->addConfigureArgs($args);
        return $this;
    }

    /**
     * Add configure args.
     */
    public function addConfigureArgs(string ...$args): static
    {
        $this->configure_args = [...$this->configure_args, ...$args];
        return $this;
    }

    /**
     * Remove some configure args, to bypass the configure option checking for some libs.
     */
    public function removeConfigureArgs(string ...$args): static
    {
        $this->ignore_args = [...$this->ignore_args, ...$args];
        return $this;
    }

    public function setEnv(array $env): static
    {
        $this->shell->setEnv($env);
        return $this;
    }

    public function appendEnv(array $env): static
    {
        $this->shell->appendEnv($env);
        return $this;
    }

    /**
     * To build steps.
     *
     * @param  int   $step Step number, accept 1-3
     * @return $this
     */
    public function toStep(int $step): static
    {
        $this->steps = $step;
        return $this;
    }

    /**
     * Set custom CMake build directory.
     *
     * @param string $dir custom CMake build directory
     */
    public function setBuildDir(string $dir): static
    {
        $this->build_dir = $dir;
        return $this;
    }

    /**
     * Set the custom default args.
     */
    public function setCustomDefaultArgs(...$args): static
    {
        $this->custom_default_args = $args;
        return $this;
    }

    /**
     * Set the reset status.
     * If we set it to false, it will not clean and create the specified cmake working directory.
     */
    public function setReset(bool $reset): static
    {
        $this->reset = $reset;
        return $this;
    }

    /**
     * Get configure argument string.
     */
    public function getConfigureArgsString(): string
    {
        return implode(' ', array_merge($this->configure_args, $this->getDefaultCMakeArgs()));
    }

    /**
     * Returns the default CMake args.
     */
    private function getDefaultCMakeArgs(): array
    {
        $args = $this->custom_default_args ?? [
            '-DCMAKE_BUILD_TYPE=Release',
            "-DCMAKE_INSTALL_PREFIX={$this->package->getBuildRootPath()}",
            '-DCMAKE_INSTALL_BINDIR=bin',
            '-DCMAKE_INSTALL_LIBDIR=lib',
            '-DCMAKE_INSTALL_INCLUDEDIR=include',
            '-DPOSITION_INDEPENDENT_CODE=ON',
            '-DBUILD_SHARED_LIBS=OFF',
            "-DCMAKE_TOOLCHAIN_FILE={$this->makeCmakeToolchainFile()}",
        ];

        // EXE linker flags: framework flags for target packages (Darwin). On Linux the
        // runtime libs (-ldl & co.) are NOT passed here: CMake puts EXE_LINKER_FLAGS before
        // the objects/archives, where -Wl,--as-needed (Debian gcc default, and our own
        // LDFLAGS) discards them and breaks try_compile probes linking static archives that
        // need them (curl's SSL_set_quic_tls_cbs check vs libcrypto.a needing dlopen on
        // glibc < 2.34). They go into the toolchain file as CMAKE_<LANG>_STANDARD_LIBRARIES
        // instead, which cmake appends AFTER the objects — correct order, as-needed intact,
        // and the toolchain file is re-evaluated inside every try_compile.
        $exeLinkerFlags = SystemTarget::getTargetOS() === 'Linux' ? '' : SystemTarget::getRuntimeLibs();
        if ($this->package instanceof TargetPackage && SystemTarget::getTargetOS() === 'Darwin') {
            $resolvedNames = array_keys($this->installer->getResolvedPackages());
            $resolvedNames[] = $this->package->getName();
            $fwFlags = new SPCConfigUtil()->getFrameworksString($resolvedNames);
            if ($fwFlags !== '') {
                $exeLinkerFlags .= " {$fwFlags}";
            }
        }
        $args[] = "-DCMAKE_EXE_LINKER_FLAGS=\"{$exeLinkerFlags}\"";

        return $args;
    }

    /**
     * Initialize the CMake build directory.
     * If the directory is not set, it defaults to the package's source directory with '/build' appended.
     */
    private function initBuildDir(): void
    {
        if ($this->build_dir === null) {
            $this->build_dir = "{$this->package->getSourceRoot()}/build";
        }
    }

    /**
     * Generate cmake toolchain file for current spc instance, and return the file path.
     *
     * @return string CMake toolchain file path
     */
    private function makeCmakeToolchainFile(): string
    {
        static $created;
        if (isset($created)) {
            return $created;
        }
        $os = PHP_OS_FAMILY;
        $target_arch = arch2gnu(php_uname('m'));
        $cflags = getenv('SPC_DEFAULT_CFLAGS');
        $cc = getenv('CC');
        $cxx = getenv('CXX');
        $include = BUILD_INCLUDE_PATH;
        logger()->debug("making cmake tool chain file for {$os} {$target_arch} with CFLAGS='{$cflags}'");
        $root = BUILD_ROOT_PATH;
        $pkgConfigExecutable = PkgConfigUtil::findPkgConfig();
        $ccLine = '';
        if ($cc) {
            $ccLine = 'SET(CMAKE_C_COMPILER ' . $cc . ')';
        }
        $cxxLine = '';
        if ($cxx) {
            $cxxLine = 'SET(CMAKE_CXX_COMPILER ' . $cxx . ')';
        }
        $toolchain = <<<CMAKE
{$ccLine}
{$cxxLine}
SET(CMAKE_C_FLAGS "{$cflags}")
SET(CMAKE_CXX_FLAGS "{$cflags}")
SET(CMAKE_FIND_ROOT_PATH "{$root}")
SET(CMAKE_PREFIX_PATH "{$root}")
SET(CMAKE_INSTALL_PREFIX "{$root}")
SET(CMAKE_INSTALL_LIBDIR "lib")

set(PKG_CONFIG_EXECUTABLE "{$pkgConfigExecutable}" CACHE FILEPATH "pkg-config executable" FORCE)
set(PKG_CONFIG_ARGN "--static" CACHE STRING "Extra arguments for pkg-config" FORCE)
set(ENV{PKG_CONFIG_PATH} "{$root}/lib/pkgconfig")
set(CMAKE_FIND_ROOT_PATH_MODE_PROGRAM NEVER)
set(CMAKE_FIND_ROOT_PATH_MODE_LIBRARY ONLY)
set(CMAKE_FIND_ROOT_PATH_MODE_INCLUDE ONLY)
set(CMAKE_FIND_ROOT_PATH_MODE_PACKAGE ONLY)
CMAKE;
        // Makes the buildroot headers visible to every source file. CMake emits the standard
        // include directories with -isystem, and Apple clang searches /usr/local/include
        // before them: on Intel macOS, the headers of Homebrew then win over the ones spc
        // built, and packages are compiled against them (issue #1289). With -I, the
        // buildroot is searched before any system directory.
        if (PHP_OS_FAMILY === 'Darwin') {
            $toolchain .= "\nstring(APPEND CMAKE_C_FLAGS \" -I{$include}\")";
            $toolchain .= "\nstring(APPEND CMAKE_CXX_FLAGS \" -I{$include}\")";
        } else {
            $toolchain .= "\nset(CMAKE_C_STANDARD_INCLUDE_DIRECTORIES \"{$include}\")";
            $toolchain .= "\nset(CMAKE_CXX_STANDARD_INCLUDE_DIRECTORIES \"{$include}\")";
        }
        // pin AR/RANLIB so cmake uses zig-ar/zig-ranlib instead of system /usr/bin/ranlib (zig archives need it)
        if (PHP_OS_FAMILY === 'Linux') {
            $ar = getenv('SPC_DEFAULT_AR') ?: getenv('AR') ?: 'ar';
            $ranlib = getenv('SPC_DEFAULT_RANLIB') ?: (getenv('RANLIB') ?: 'ranlib');
            $toolchain .= "\nSET(CMAKE_AR \"{$ar}\")";
            $toolchain .= "\nSET(CMAKE_RANLIB \"{$ranlib}\")";
            // Runtime libs as standard libraries: appended after objects/archives on every
            // link line (incl. try_compile probes), so -Wl,--as-needed keeps the ones that
            // are actually referenced.
            $runtimeLibs = SystemTarget::getRuntimeLibs();
            if ($runtimeLibs !== '') {
                $toolchain .= "\nset(CMAKE_C_STANDARD_LIBRARIES_INIT \"{$runtimeLibs}\")";
                $toolchain .= "\nset(CMAKE_CXX_STANDARD_LIBRARIES_INIT \"{$runtimeLibs}\")";
            }
        }
        // Homebrew on Intel macOS installs into /usr/local: ignoring the prefix keeps the
        // find_* searches of cmake inside the buildroot on Darwin (issue #1289).
        if (PHP_OS_FAMILY === 'Darwin') {
            $toolchain .= "\nif(CMAKE_VERSION VERSION_GREATER_EQUAL 3.23)\n  set(CMAKE_IGNORE_PREFIX_PATH \"/usr/local\")\nendif()";
        }
        // Cross builds: declare the target system so cmake switches to cross mode
        if (SystemTarget::isCrossCompiling()) {
            $system_name = SystemTarget::getTargetOS();
            $processor = strtolower(explode('-', SystemTarget::getCanonicalTriple())[0]);
            $processor = match ($processor) {
                'amd64', 'x64' => 'x86_64',
                'arm64' => 'aarch64',
                default => $processor,
            };
            $toolchain .= "\nSET(CMAKE_SYSTEM_NAME \"{$system_name}\")";
            $toolchain .= "\nSET(CMAKE_SYSTEM_PROCESSOR \"{$processor}\")";
        }
        FileSystem::writeFile(SOURCE_PATH . '/toolchain.cmake', $toolchain);
        return $created = realpath(SOURCE_PATH . '/toolchain.cmake');
    }

    /**
     * Initialize UnixShell class.
     */
    private function initShell(): void
    {
        $this->shell = shell()->cd($this->package->getSourceRoot())->initializeEnv($this->package)->appendEnv([
            'CFLAGS' => "-I{$this->package->getIncludeDir()}",
            'CXXFLAGS' => "-I{$this->package->getIncludeDir()}",
            'LDFLAGS' => "-L{$this->package->getLibDir()}",
        ]);
    }

    /**
     * When an exception occurs, this method will check if the cmake log file exists.
     */
    private function seekLogFileOnException(mixed $callable): static
    {
        try {
            $callable();
            return $this;
        } catch (SPCException $e) {
            // CMake configure log (CMake 3.26+)
            $cmake_configure_log = "{$this->build_dir}/CMakeFiles/CMakeConfigureLog.yaml";
            if (file_exists($cmake_configure_log)) {
                logger()->debug("CMake configure log file found: {$cmake_configure_log}");
                $log_file = "lib.{$this->package->getName()}.cmake-configure.log";
                logger()->debug('Saved CMake configure log file to: ' . SPC_LOGS_DIR . "/{$log_file}");
                $e->addExtraLogFile("{$this->package->getName()} library CMakeConfigureLog.yaml", $log_file);
                copy($cmake_configure_log, SPC_LOGS_DIR . "/{$log_file}");
            }

            // CMake error log
            $cmake_log = "{$this->build_dir}/CMakeFiles/CMakeError.log";
            if (file_exists($cmake_log)) {
                logger()->debug("CMake error log file found: {$cmake_log}");
                $log_file = "lib.{$this->package->getName()}.cmake-error.log";
                logger()->debug('Saved CMake error log file to: ' . SPC_LOGS_DIR . "/{$log_file}");
                $e->addExtraLogFile("{$this->package->getName()} library CMakeError.log", $log_file);
                copy($cmake_log, SPC_LOGS_DIR . "/{$log_file}");
            }

            // CMake output log
            $cmake_output = "{$this->build_dir}/CMakeFiles/CMakeOutput.log";
            if (file_exists($cmake_output)) {
                logger()->debug("CMake output log file found: {$cmake_output}");
                $log_file = "lib.{$this->package->getName()}.cmake-output.log";
                logger()->debug('Saved CMake output log file to: ' . SPC_LOGS_DIR . "/{$log_file}");
                $e->addExtraLogFile("{$this->package->getName()} library CMakeOutput.log", $log_file);
                copy($cmake_output, SPC_LOGS_DIR . "/{$log_file}");
            }
            throw $e;
        }
    }
}
