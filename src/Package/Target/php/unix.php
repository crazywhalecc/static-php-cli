<?php

declare(strict_types=1);

namespace Package\Target\php;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Stage;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Exception\PatchException;
use StaticPHP\Exception\SPCException;
use StaticPHP\Exception\ValidationException;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\Interface\ToolchainInterface;
use StaticPHP\Toolchain\ZigToolchain;
use StaticPHP\Util\DirDiff;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\GlobalEnvManager;
use StaticPHP\Util\InteractiveTerm;
use StaticPHP\Util\SourcePatcher;
use StaticPHP\Util\SPCConfigUtil;
use StaticPHP\Util\System\UnixUtil;
use ZM\Logger\ConsoleColor;

trait unix
{
    #[BeforeStage('php', [self::class, 'buildconfForUnix'], 'php')]
    #[PatchDescription('Patch SPC_MICRO_PATCHES defined patches (e.g. cli_checks, disable_huge_page)')]
    #[PatchDescription('Patch configure.ac for musl and musl-toolchain')]
    #[PatchDescription('Let php m4 tools use static pkg-config')]
    public function patchBeforeBuildconf(TargetPackage $package): void
    {
        // php-src patches from micro (reads SPC_MICRO_PATCHES env var)
        SourcePatcher::patchPhpSrc();

        // patch libc detection for musl and musl-toolchain
        $musl = SystemTarget::getTargetOS() === 'Linux' && SystemTarget::getLibc() === 'musl';
        foreach (['configure.ac', 'build/php.m4'] as $libc_probe_file) {
            FileSystem::replaceFileStr(
                SOURCE_PATH . "/php-src/{$libc_probe_file}",
                'command -v ldd >/dev/null && ldd --version 2>&1 | grep ^musl >/dev/null 2>&1',
                $musl ? 'true' : 'false'
            );
        }

        // let php m4 tools use static pkg-config
        FileSystem::replaceFileStr("{$package->getSourceDir()}/build/php.m4", 'PKG_CHECK_MODULES(', 'PKG_CHECK_MODULES_STATIC(');

        // also patch extension config.m4 files (they call PKG_CHECK_MODULES directly, not via php.m4)
        foreach (glob("{$package->getSourceDir()}/ext/*/*.m4") as $m4file) {
            FileSystem::replaceFileStr($m4file, 'PKG_CHECK_MODULES(', 'PKG_CHECK_MODULES_STATIC(');
        }

        if (self::getPHPVersionID() >= 80300 && self::getPHPVersionID() < 80400) {
            SourcePatcher::patchFile('spc_fix_avx512_cache_before_80400.patch', $package->getSourceDir());
        }
    }

    #[BeforeStage('php', [self::class, 'configureForUnix'], 'php')]
    #[PatchDescription('Patch configure to use -std=gnu17 instead of -std=gnu23 for PHP <= 8.2')]
    public function patchBeforeConfigure(TargetPackage $package): void
    {
        if (SystemTarget::isUnix() && self::getPHPVersionID() < 80300) {
            FileSystem::replaceFileStr(
                "{$package->getSourceDir()}/configure",
                "for ac_arg in '' -std=gnu23",
                "for ac_arg in '' -std=gnu17",
            );
        }
    }

    #[Stage]
    public function buildconfForUnix(TargetPackage $package): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('./buildconf'));
        shell()->cd($package->getSourceDir())->exec(getenv('SPC_CMD_PREFIX_PHP_BUILDCONF'));
    }

    #[Stage]
    public function configureForUnix(TargetPackage $package, PackageInstaller $installer): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('./configure'));
        $cmd = getenv('SPC_CMD_PREFIX_PHP_CONFIGURE');

        $args = [];
        // Cross builds: tell autoconf it must not execute compiled test programs
        if (SystemTarget::isCrossCompiling()) {
            $host = SystemTarget::getTargetOS() === 'Darwin'
                ? SystemTarget::getTargetArch() . '-apple-darwin'
                : SystemTarget::getCanonicalTriple();
            $args[] = '--build=' . SystemTarget::getBuildTriple();
            $args[] = '--host=' . $host;
        }
        $version_id = self::getPHPVersionID();

        // disable undefined behavior sanitizer when opcache JIT is enabled (Linux only)
        if (SystemTarget::getTargetOS() === 'Linux' && !$package->getBuildOption('disable-opcache-jit', false)) {
            if ($version_id >= 80500 || $installer->isPackageResolved('ext-opcache')) {
                $compiler_extra = getenv('SPC_COMPILER_EXTRA') ?: '';
                GlobalEnvManager::putenv('SPC_COMPILER_EXTRA=' . trim($compiler_extra . ' -fno-sanitize=undefined'));
            }
        }
        // PHP JSON extension is built-in since PHP 8.0
        if ($version_id < 80000) {
            $args[] = '--enable-json';
        }
        // zts
        if ($package->getBuildOption('enable-zts', false)) {
            $args[] = '--enable-zts --disable-zend-signals';
            if ($version_id >= 80100 && SystemTarget::getTargetOS() === 'Linux') {
                $args[] = '--enable-zend-max-execution-timers';
            }
        }
        // config-file-path and config-file-scan-dir
        if ($option = $package->getBuildOption('with-config-file-path', false)) {
            $args[] = "--with-config-file-path={$option}";
        }
        if ($option = $package->getBuildOption('with-config-file-scan-dir', false)) {
            $args[] = "--with-config-file-scan-dir={$option}";
        }
        if ($option = $package->getBuildOption('with-sysconfdir', false)) {
            $args[] = "--sysconfdir={$option}";
        }
        // perform enable cli options
        // PHP >= 8.6 links the CLI objects into libphp for do_php_cli()
        $cli = $installer->isPackageResolved('php-cli')
            || ($version_id >= 80600 && $installer->isPackageResolved('php-embed'));
        $args[] = $cli ? '--enable-cli' : '--disable-cli';
        $args[] = $installer->isPackageResolved('php-fpm')
            ? '--enable-fpm' . ($installer->isPackageResolved('libacl') ? ' --with-fpm-acl' : '')
            : '--disable-fpm';
        $args[] = $installer->isPackageResolved('php-micro') ? match (SystemTarget::getTargetOS()) {
            'Linux' => '--enable-micro=all-static',
            default => '--enable-micro',
        } : null;
        $args[] = $installer->isPackageResolved('php-cgi') ? '--enable-cgi' : '--disable-cgi';
        $embed_type = getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') ?: 'static';
        $args[] = $installer->isPackageResolved('php-embed') ? "--enable-embed={$embed_type}" : '--disable-embed';
        $args[] = getenv('SPC_EXTRA_PHP_VARS') ?: null;
        $args = implode(' ', array_filter($args));

        $static_extension_str = $this->makeStaticExtensionString($installer);

        $configure_str = "{$cmd} {$args} {$static_extension_str}";
        if ($version_id >= 80600) {
            $configure_str = str_replace('--with-pic', '--enable-pic', $configure_str);
        }

        // Configure probes need macOS frameworks, but not static libraries that expose polyfills.
        $config_util = new SPCConfigUtil();
        $resolved_package_names = array_keys($installer->getResolvedPackages());
        $libs = SystemTarget::getRuntimeLibs();
        // Extension configure checks link against static C++ libraries (e.g. -lgearman, -lsnappy),
        // so the probe link lines need the C++ runtime for the same reason the final link does.
        if ($libcpp = $config_util->getCppRuntimeLib($resolved_package_names)) {
            $libs = trim("{$libs} {$libcpp}");
        }
        if (SystemTarget::getTargetOS() === 'Darwin') {
            $frameworks = $config_util->getFrameworksString($resolved_package_names);
            $libs = trim("{$libs} {$frameworks}");

            // ext/gettext's probe (AC_CHECK_LIB(intl, bindtextdomain)) links the static
            // libintl.a built by us, which references GNU libiconv symbols
            // (_libiconv/_libiconv_open) because gettext is configured with
            // --with-iconv-prefix. macOS libc has no gettext, so the probe cannot fall back
            // to -lc and fails with "Unable to find required gettext library".
            if ($installer->isPackageResolved('gettext') && $installer->getLibraryPackage('libiconv') !== null) {
                $libs = trim("{$libs} -liconv -lcharset");
            }
        }

        // run ./configure with args
        $this->seekPhpSrcLogFileOnException(fn () => shell()->cd($package->getSourceDir())->setEnv([
            'CFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS'),
            'CPPFLAGS' => "-I{$package->getIncludeDir()}",
            'LDFLAGS' => "-L{$package->getLibDir()} " . getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS'),
            'LIBS' => $libs,
        ])->exec($configure_str), $package->getSourceDir());
    }

    #[BeforeStage('php', [self::class, 'makeForUnix'], 'php')]
    #[PatchDescription('Patch TSRM.h to fix musl TLS symbol visibility for non-static builds')]
    public function beforeMakeUnix(ToolchainInterface $toolchain): void
    {
        if (!$toolchain->isStatic() && SystemTarget::getLibc() === 'musl') {
            // we need to patch the symbol to global visibility, otherwise extensions with `initial-exec` TLS model will fail to load
            FileSystem::replaceFileStr(
                SOURCE_PATH . '/php-src/TSRM/TSRM.h',
                '#define TSRMLS_MAIN_CACHE_DEFINE() TSRM_TLS void *TSRMLS_CACHE TSRM_TLS_MODEL_ATTR = NULL;',
                '#define TSRMLS_MAIN_CACHE_DEFINE() TSRM_TLS __attribute__((visibility("default"))) void *TSRMLS_CACHE TSRM_TLS_MODEL_ATTR = NULL;',
            );
        } else {
            FileSystem::replaceFileStr(
                SOURCE_PATH . '/php-src/TSRM/TSRM.h',
                '#define TSRMLS_MAIN_CACHE_DEFINE() TSRM_TLS __attribute__((visibility("default"))) void *TSRMLS_CACHE TSRM_TLS_MODEL_ATTR = NULL;',
                '#define TSRMLS_MAIN_CACHE_DEFINE() TSRM_TLS void *TSRMLS_CACHE TSRM_TLS_MODEL_ATTR = NULL;',
            );
        }
    }

    #[BeforeStage('php', [self::class, 'makeForUnix'], 'php')]
    #[PatchDescription('Patch Makefile to fix //lib path for Linux builds')]
    #[PatchDescription('Patch BUILD_CC to use system cc instead of zig-cc (prevents minilua crash)')]
    public function tryPatchMakefileUnix(TargetPackage $package, ToolchainInterface $toolchain): void
    {
        if (SystemTarget::getTargetOS() !== 'Linux') {
            return;
        }

        // replace //lib with /lib in Makefile
        shell()->cd($package->getSourceDir())->exec('sed -i "s|//lib|/lib|g" Makefile');

        if ($toolchain instanceof ZigToolchain) {
            $makefile = "{$package->getSourceDir()}/Makefile";
            FileSystem::replaceFileRegex($makefile, '/^BUILD_CC\s*=\s*zig-cc\s*$/m', 'BUILD_CC = cc');
        }
    }

    #[BeforeStage('php', [self::class, 'makeForUnix'], 'php')]
    #[PatchDescription('Patch info.c to hide configure command in release builds')]
    public function patchInfoCForRelease(): void
    {
        if (str_contains((string) getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS'), '-release')) {
            FileSystem::replaceFileLineContainsString(
                SOURCE_PATH . '/php-src/ext/standard/info.c',
                '#ifdef CONFIGURE_COMMAND',
                '#ifdef NO_CONFIGURE_COMMAND',
            );
        } else {
            FileSystem::replaceFileLineContainsString(
                SOURCE_PATH . '/php-src/ext/standard/info.c',
                '#ifdef NO_CONFIGURE_COMMAND',
                '#ifdef CONFIGURE_COMMAND',
            );
        }
    }

    #[Stage]
    public function makeForUnix(TargetPackage $package, PackageInstaller $installer): void
    {
        logger()->info('cleaning up php-src build files');
        shell()->cd($package->getSourceDir())->exec('make clean');
        $this->cleanLinkedExtensionBuildState($package->getSourceDir());

        if ($installer->isPackageResolved('php-cli')) {
            $package->runStage([self::class, 'makeCliForUnix']);
        }
        if ($installer->isPackageResolved('php-cgi')) {
            $package->runStage([self::class, 'makeCgiForUnix']);
        }
        if ($installer->isPackageResolved('php-fpm')) {
            $package->runStage([self::class, 'makeFpmForUnix']);
        }
        if ($installer->isPackageResolved('php-micro')) {
            $package->runStage([self::class, 'makeMicroForUnix']);
        }
        if ($installer->isPackageResolved('php-embed')) {
            $package->runStage([self::class, 'makeEmbedForUnix']);
        }
    }

    #[Stage]
    public function makeCliForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('make cli'));
        $concurrency = $builder->concurrency;
        $vars = $this->makeVars($installer);
        $makeArgs = $this->makeVarsToArgs($vars);
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("make -j{$concurrency} {$makeArgs} cli");

        $builder->deployBinary("{$package->getSourceDir()}/sapi/cli/php", BUILD_BIN_PATH . '/php');
        $package->setOutput('Binary path for cli SAPI', BUILD_BIN_PATH . '/php');
    }

    #[Stage]
    public function makeCgiForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('make cgi'));
        $concurrency = $builder->concurrency;
        $vars = $this->makeVars($installer);
        $makeArgs = $this->makeVarsToArgs($vars);
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("make -j{$concurrency} {$makeArgs} cgi");

        $builder->deployBinary("{$package->getSourceDir()}/sapi/cgi/php-cgi", BUILD_BIN_PATH . '/php-cgi');
        $package->setOutput('Binary path for cgi SAPI', BUILD_BIN_PATH . '/php-cgi');
    }

    #[Stage]
    public function makeFpmForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('make fpm'));
        $concurrency = $builder->concurrency;
        $vars = $this->makeVars($installer);
        $makeArgs = $this->makeVarsToArgs($vars);
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("make -j{$concurrency} {$makeArgs} fpm");

        $builder->deployBinary("{$package->getSourceDir()}/sapi/fpm/php-fpm", BUILD_BIN_PATH . '/php-fpm');
        $package->setOutput('Binary path for fpm SAPI', BUILD_BIN_PATH . '/php-fpm');
    }

    #[Stage]
    #[PatchDescription('Patch phar extension for micro SAPI to support compressed phar')]
    public function makeMicroForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('make micro'));
        // apply --with-micro-fake-cli option
        $vars = $this->makeVars($installer);
        $vars['EXTRA_CFLAGS'] .= $package->getBuildOption('with-micro-fake-cli', false) ? ' -DPHP_MICRO_FAKE_CLI' : '';
        $makeArgs = $this->makeVarsToArgs($vars);
        // build
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("make -j{$builder->concurrency} {$makeArgs} micro");

        $dst = BUILD_BIN_PATH . '/micro.sfx';
        $builder->deployBinary($package->getSourceDir() . '/sapi/micro/micro.sfx', $dst);
        // patch after UPX-ed micro.sfx (Linux only)
        if (SystemTarget::getTargetOS() === 'Linux' && $builder->getOption('with-upx-pack')) {
            self::patchMicroUpxPackedBinary($dst);
        }
        $package->setOutput('Binary path for micro SAPI', $dst);
    }

    #[Stage]
    public function makeEmbedForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('make embed'));
        $shared_exts = array_filter(
            $installer->getResolvedPackages(),
            static fn ($x) => $x instanceof PhpExtensionPackage && $x->isBuildShared() && $x->isBuildWithPhp()
        );
        $install_modules = $shared_exts ? 'install-modules' : '';

        // detect changes in module path
        $diff = new DirDiff(BUILD_MODULES_PATH, true);

        $root = BUILD_ROOT_PATH;
        $sed_prefix = SystemTarget::getTargetOS() === 'Darwin' ? 'sed -i ""' : 'sed -i';

        shell()->cd($package->getSourceDir())
            ->setEnv($this->makeVars($installer))
            ->exec("{$sed_prefix} \"s|^EXTENSION_DIR = .*|EXTENSION_DIR = /" . basename(BUILD_MODULES_PATH) . '|" Makefile')
            ->exec("make -j{$builder->concurrency} INSTALL_ROOT={$root} install-sapi {$install_modules} install-build install-headers install-programs");

        // ------------- SPC_CMD_VAR_PHP_EMBED_TYPE=shared -------------

        // process libphp.so for shared embed
        $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
        $libphp_so = "{$package->getLibDir()}/libphp.{$suffix}";
        if (file_exists($libphp_so)) {
            // rename libphp.so if -release is set
            if (SystemTarget::getTargetOS() === 'Linux') {
                $this->processLibphpSoFile($libphp_so, $installer);
            }
            // deploy
            $builder->deployBinary($libphp_so, $libphp_so, false);
            $package->setOutput('Library path for embed SAPI', $libphp_so);
        }

        // process shared extensions that built-with-php
        $increment_files = $diff->getChangedFiles();
        $files = [];
        foreach ($increment_files as $increment_file) {
            $builder->deployBinary($increment_file, $increment_file, false);
            $files[] = basename($increment_file);
        }
        if (!empty($files)) {
            $package->setOutput('Built shared extensions', implode(', ', $files));
        }

        // ------------- SPC_CMD_VAR_PHP_EMBED_TYPE=static -------------

        // process libphp.a for static embed (only when present)
        if (file_exists("{$package->getLibDir()}/libphp.a")) {
            $ar = getenv('AR') ?: 'ar';
            $libphp_a = "{$package->getLibDir()}/libphp.a";
            shell()->exec("{$ar} -t {$libphp_a} | grep '\\.a$' | xargs -n1 {$ar} d {$libphp_a}");
            UnixUtil::exportDynamicSymbols($libphp_a);
        }

        // deploy embed php scripts
        $package->runStage([$this, 'patchUnixEmbedScripts']);
    }

    #[Stage]
    public function unixBuildSharedExt(PackageInstaller $installer, ToolchainInterface $toolchain): void
    {
        // collect shared extensions
        /** @var PhpExtensionPackage[] $shared_extensions */
        $shared_extensions = array_filter(
            $installer->getResolvedPackages(PhpExtensionPackage::class),
            fn ($x) => $x->isBuildShared() && !$x->isBuildWithPhp()
        );
        if (!empty($shared_extensions)) {
            if ($toolchain->isStatic()) {
                throw new WrongUsageException(
                    "You're building against musl libc statically (the default on Linux), but you're trying to build shared extensions.\n" .
                    'Static musl libc does not implement `dlopen`, so your php binary is not able to load shared extensions.' . "\n" .
                    'Either use SPC_LIBC=glibc to link against glibc on a glibc OS, or use SPC_TARGET="native-native-musl -dynamic" to link against musl libc dynamically using `zig cc`.'
                );
            }
            FileSystem::createDir(BUILD_MODULES_PATH);

            // backup
            FileSystem::backupFile(BUILD_BIN_PATH . '/php-config');
            FileSystem::backupFile(BUILD_LIB_PATH . '/php/build/phpize.m4');

            FileSystem::replaceFileLineContainsString(BUILD_BIN_PATH . '/php-config', 'extension_dir=', 'extension_dir="' . BUILD_MODULES_PATH . '"');
            FileSystem::replaceFileStr(BUILD_LIB_PATH . '/php/build/phpize.m4', 'test "[$]$1" = "no" && $1=yes', '# test "[$]$1" = "no" && $1=yes');
            $this->installRemovedMacroCompatHeader();
        }

        try {
            logger()->debug('Building shared extensions...');
            foreach ($shared_extensions as $extension) {
                InteractiveTerm::setMessage('Building shared PHP extension: ' . ConsoleColor::yellow($extension->getName()));
                $extension->buildShared();
            }
        } finally {
            // restore php-config
            if (!empty($shared_extensions)) {
                FileSystem::restoreBackupFile(BUILD_BIN_PATH . '/php-config');
                FileSystem::restoreBackupFile(BUILD_LIB_PATH . '/php/build/phpize.m4');
            }
        }
    }

    #[Stage]
    public function smokeTestForUnix(PackageBuilder $builder, TargetPackage $package, PackageInstaller $installer): void
    {
        // analyse --no-smoke-test option
        $no_smoke_test = $builder->getOption('no-smoke-test');
        // validate option
        $option = match ($no_smoke_test) {
            false => false, // default value, run all smoke tests
            null => 'all', // --no-smoke-test without value, skip all smoke tests
            default => parse_comma_list($no_smoke_test), // --no-smoke-test=cli,fpm, skip specified smoke tests
        };
        $valid_tests = ['cli', 'cgi', 'micro', 'micro-exts', 'embed', 'frankenphp'];
        // compat: --without-micro-ext-test is equivalent to --no-smoke-test=micro-exts
        if ($builder->getOption('without-micro-ext-test', false)) {
            $valid_tests = array_diff($valid_tests, ['micro-exts']);
        }
        if (is_array($option)) {
            /*
            1. if option is not in valid tests, throw WrongUsageException
            2. if all passed options are valid, remove them from $valid_tests, and run the remaining tests
            */
            foreach ($option as $test) {
                if (!in_array($test, $valid_tests, true)) {
                    throw new WrongUsageException("Invalid value for --no-smoke-test: {$test}. Valid values are: " . implode(', ', $valid_tests));
                }
                $valid_tests = array_diff($valid_tests, [$test]);
            }
        } elseif ($option === 'all') {
            $valid_tests = [];
        }
        // run cli tests
        if (in_array('cli', $valid_tests, true) && $installer->isPackageResolved('php-cli')) {
            $package->runStage([$this, 'smokeTestCliForUnix']);
        }
        // run cgi tests
        if (in_array('cgi', $valid_tests, true) && $installer->isPackageResolved('php-cgi')) {
            $package->runStage([$this, 'smokeTestCgiForUnix']);
        }
        // run micro tests
        if (in_array('micro', $valid_tests, true) && $installer->isPackageResolved('php-micro')) {
            $skipExtTest = !in_array('micro-exts', $valid_tests, true);
            $package->runStage([$this, 'smokeTestMicroForUnix'], ['skipExtTest' => $skipExtTest]);
        }
        // run embed tests
        if (in_array('embed', $valid_tests, true) && $installer->isPackageResolved('php-embed')) {
            $package->runStage([$this, 'smokeTestEmbedForUnix']);
        }
    }

    #[BuildFor('Darwin')]
    #[BuildFor('Linux')]
    public function build(TargetPackage $package, PackageInstaller $installer): void
    {
        // frankenphp is not a php sapi, it's a standalone Go binary that depends on libphp.a (embed)
        if ($package->getName() === 'frankenphp') {
            /* @var php $this */
            $package->runStage([$this, 'buildFrankenphpForUnix']);
            $package->runStage([$this, 'smokeTestFrankenphpForUnix']);
            return;
        }
        // virtual target, do nothing
        if ($package->getName() !== 'php') {
            return;
        }

        // maintainer can skip build though ...
        $skip_build = false;
        if ($installer->isPackageResolved('php-embed')
            && $installer->getTargetPackage('php-embed')->getBuildOption('maintainer-skip-build')
        ) {
            $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
            $skip_build = file_exists(BUILD_LIB_PATH . '/libphp.a')
                || file_exists(BUILD_LIB_PATH . "/libphp.{$suffix}");
        }

        if (!$skip_build) {
            $package->runStage([$this, 'buildconfForUnix']);
            $package->runStage([$this, 'configureForUnix']);
            $package->runStage([$this, 'makeForUnix']);
        }

        $package->runStage([$this, 'unixBuildSharedExt']);
    }

    /**
     * Patch phpize and php-config if needed
     */
    #[Stage]
    public function patchUnixEmbedScripts(): void
    {
        // patch phpize
        if (file_exists(BUILD_BIN_PATH . '/phpize')) {
            logger()->debug('Patching phpize prefix');
            FileSystem::replaceFileStr(BUILD_BIN_PATH . '/phpize', "prefix=''", "prefix='" . BUILD_ROOT_PATH . "'");
            FileSystem::replaceFileStr(BUILD_BIN_PATH . '/phpize', 's##', 's#/usr/local#');
            $this->setOutput('phpize script path for embed SAPI', BUILD_BIN_PATH . '/phpize');
        }
        // patch php-config
        if (file_exists(BUILD_BIN_PATH . '/php-config')) {
            logger()->debug('Patching php-config prefix and libs order');
            $php_config_str = FileSystem::readFile(BUILD_BIN_PATH . '/php-config');
            // anchor to start-of-line so we don't also match `program_prefix=""`
            $php_config_str = preg_replace('/^prefix=""/m', 'prefix="' . BUILD_ROOT_PATH . '"', $php_config_str);
            // move mimalloc to the beginning of libs
            $php_config_str = preg_replace('/(libs=")(.*?)\s*(' . preg_quote(BUILD_LIB_PATH, '/') . '\/mimalloc\.o)\s*(.*?)"/', '$1$3 $2 $4"', $php_config_str);
            // move lstdc++ to the end of libs
            $php_config_str = preg_replace('/(libs=")(.*?)\s*(-lstdc\+\+)\s*(.*?)"/', '$1$2 $4 $3"', $php_config_str);
            FileSystem::writeFile(BUILD_BIN_PATH . '/php-config', $php_config_str);
            $this->setOutput('php-config script path for embed SAPI', BUILD_BIN_PATH . '/php-config');
        }
    }

    #[Stage]
    public function smokeTestCliForUnix(PackageInstaller $installer): void
    {
        InteractiveTerm::setMessage('Running basic php-cli smoke test');
        [$ret, $output] = shell()->execWithResult(BUILD_BIN_PATH . '/php -n -r "echo \"hello\";"');
        $raw_output = implode('', $output);
        if ($ret !== 0 || trim($raw_output) !== 'hello') {
            throw new ValidationException("cli failed smoke test. code: {$ret}, output: {$raw_output}", validation_module: 'php-cli smoke test');
        }

        $exts = $installer->getResolvedPackages(PhpExtensionPackage::class);
        foreach ($exts as $ext) {
            InteractiveTerm::setMessage('Running php-cli smoke test for ' . ConsoleColor::yellow($ext->getExtensionName()) . ' extension');
            $ext->runSmokeTestCliUnix();
        }
    }

    #[Stage]
    public function smokeTestCgiForUnix(): void
    {
        InteractiveTerm::setMessage('Running basic php-cgi smoke test');
        [$ret, $output] = shell()->execWithResult("echo '<?php echo \"<h1>Hello, World!</h1>\";' | " . BUILD_BIN_PATH . '/php-cgi -n');
        $raw_output = implode('', $output);
        if ($ret !== 0 || !str_contains($raw_output, 'Hello, World!') || !str_contains($raw_output, 'text/html')) {
            throw new ValidationException("cgi failed smoke test. code: {$ret}, output: {$raw_output}", validation_module: 'php-cgi smoke test');
        }
    }

    #[Stage]
    public function smokeTestMicroForUnix(PackageInstaller $installer, bool $skipExtTest = false): void
    {
        $micro_sfx = BUILD_BIN_PATH . '/micro.sfx';

        // micro_ext_test
        InteractiveTerm::setMessage('Running php-micro ext smoke test');
        $content = $skipExtTest
            ? '<?php echo "[micro-test-start][micro-test-end]";'
            : $this->generateMicroExtTests($installer);
        $test_file = SOURCE_PATH . '/micro_ext_test.exe';
        if (file_exists($test_file)) {
            @unlink($test_file);
        }
        file_put_contents($test_file, file_get_contents($micro_sfx) . $content);
        chmod($test_file, 0755);
        [$ret, $out] = shell()->execWithResult($test_file);
        $raw_out = trim(implode('', $out));
        if ($ret !== 0 || !str_starts_with($raw_out, '[micro-test-start]') || !str_ends_with($raw_out, '[micro-test-end]')) {
            throw new ValidationException(
                "micro_ext_test failed. code: {$ret}, output: {$raw_out}",
                validation_module: 'phpmicro sanity check item [micro_ext_test]'
            );
        }

        // micro_zend_bug_test
        InteractiveTerm::setMessage('Running php-micro zend bug smoke test');
        $content = file_get_contents(ROOT_DIR . '/src/globals/common-tests/micro_zend_mm_heap_corrupted.txt');
        $test_file = SOURCE_PATH . '/micro_zend_bug_test.exe';
        if (file_exists($test_file)) {
            @unlink($test_file);
        }
        file_put_contents($test_file, file_get_contents($micro_sfx) . $content);
        chmod($test_file, 0755);
        [$ret, $out] = shell()->execWithResult($test_file);
        if ($ret !== 0) {
            $raw_out = trim(implode('', $out));
            throw new ValidationException(
                "micro_zend_bug_test failed. code: {$ret}, output: {$raw_out}",
                validation_module: 'phpmicro sanity check item [micro_zend_bug_test]'
            );
        }
    }

    #[Stage]
    public function smokeTestEmbedForUnix(PackageInstaller $installer, ToolchainInterface $toolchain): void
    {
        $sample_file_path = SOURCE_PATH . '/embed-test';
        FileSystem::createDir($sample_file_path);
        // copy embed test files
        copy(ROOT_DIR . '/src/globals/common-tests/embed.c', $sample_file_path . '/embed.c');
        copy(ROOT_DIR . '/src/globals/common-tests/embed.php', $sample_file_path . '/embed.php');

        $config = new SPCConfigUtil()->configForResolvedBuild(['php'], $installer);
        $lens = "{$config['cflags']} {$config['ldflags']} {$config['libs']}";
        if ($toolchain->isStatic()) {
            $lens .= ' -static';
        }

        $dynamic_exports = '';
        $envVars = [];
        $embedType = 'static';
        if (getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') === 'shared') {
            $embedType = 'shared';
            $libPathKey = SystemTarget::getTargetOS() === 'Darwin' ? 'DYLD_LIBRARY_PATH' : 'LD_LIBRARY_PATH';
            $envVars[$libPathKey] = BUILD_LIB_PATH . (($existing = getenv($libPathKey)) ? ':' . $existing : '');
            FileSystem::removeFileIfExists(BUILD_LIB_PATH . '/libphp.a');
        } else {
            $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
            foreach (glob(BUILD_LIB_PATH . "/libphp*.{$suffix}") as $file) {
                unlink($file);
            }
            // calling getDynamicExportedSymbols on non-Linux is okay
            if ($dynamic_exports = UnixUtil::getDynamicExportedSymbols(BUILD_LIB_PATH . '/libphp.a')) {
                $dynamic_exports = ' ' . $dynamic_exports;
            }
        }

        $cc = getenv('CC');
        InteractiveTerm::setMessage('Running php-embed build smoke test');
        [$ret, $out] = shell()->cd($sample_file_path)->execWithResult("{$cc} -o embed embed.c {$lens}{$dynamic_exports}");
        if ($ret !== 0) {
            throw new ValidationException(
                'embed failed to build. Error message: ' . implode("\n", $out),
                validation_module: $embedType . ' libphp embed build smoke test'
            );
        }

        InteractiveTerm::setMessage('Running php-embed run smoke test');
        [$ret, $output] = shell()->cd($sample_file_path)->setEnv($envVars)->execWithResult('./embed');
        if ($ret !== 0 || trim(implode('', $output)) !== 'hello') {
            throw new ValidationException(
                'embed failed to run. Error message: ' . implode("\n", $output),
                validation_module: $embedType . ' libphp embed run smoke test'
            );
        }
    }

    /**
     * Remove build artifacts that `make clean` cannot reach.
     *
     * Extension sources are linked into php-src/ext (symlinks on Unix, junctions on Windows), so
     * the `find` commands of `make clean` do not descend into them: *.lo/*.o/*.dep files from an
     * earlier build survive. Stale .dep files are not just garbage - they carry absolute header
     * prerequisites of the tree that produced them, so a build after a PHP version switch can
     * fail with "No rule to make target .../main/php_config.h" (or silently reuse stale objects).
     *
     * @param string $php_src_dir The extracted php-src directory
     */
    protected function cleanLinkedExtensionBuildState(string $php_src_dir): void
    {
        $php_src_dir = FileSystem::convertPath($php_src_dir);
        $php_src_real = realpath($php_src_dir);
        if ($php_src_real === false) {
            return;
        }
        $php_src_prefix = rtrim(FileSystem::convertPath($php_src_real), '/\\') . DIRECTORY_SEPARATOR;

        foreach (glob($php_src_dir . '/ext/*') ?: [] as $link_dir) {
            if (!FileSystem::isLink($link_dir)) {
                continue;
            }
            $target = realpath($link_dir);
            if ($target === false) {
                continue;
            }
            $target = FileSystem::convertPath($target);
            if (str_starts_with($target . DIRECTORY_SEPARATOR, $php_src_prefix)) {
                continue;
            }
            self::removeExtensionBuildArtifacts($target);
        }
    }

    /**
     * Seek php-src/config.log when building PHP, add it to exception.
     */
    protected function seekPhpSrcLogFileOnException(callable $callback, string $source_dir): void
    {
        try {
            $callback();
        } catch (SPCException $e) {
            if (file_exists("{$source_dir}/config.log")) {
                $e->addExtraLogFile('php-src config.log', 'php-src.config.log');
                copy("{$source_dir}/config.log", SPC_LOGS_DIR . '/php-src.config.log');
            }
            throw $e;
        }
    }

    /**
     * Generate micro extension test php code.
     */
    protected function generateMicroExtTests(PackageInstaller $installer): string
    {
        $php = "<?php\n\necho '[micro-test-start]' . PHP_EOL;\n";
        foreach ($installer->getResolvedPackages(PhpExtensionPackage::class) as $ext) {
            if (!$ext->isBuildStatic()) {
                continue;
            }
            $ext_name = $ext->getDistName();
            if (!empty($ext_name)) {
                $php .= "echo 'Running micro with {$ext_name} test' . PHP_EOL;\n";
                $php .= "assert(extension_loaded('{$ext_name}'));\n\n";
            }
        }
        $php .= "echo '[micro-test-end]';\n";
        return $php;
    }

    /**
     * Recursively delete libtool/compiler build artifacts (*.lo, *.o, *.dep, *.la, .libs/) inside
     * an out-of-tree extension source root. Links themselves are left untouched.
     *
     * @param string $dir Directory to clean
     */
    private static function removeExtensionBuildArtifacts(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..' || $item === '.git') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                if ($item === '.libs') {
                    FileSystem::removeDir($path);
                    continue;
                }
                self::removeExtensionBuildArtifacts($path);
                continue;
            }
            if (preg_match('/\.(?:lo|o|dep|la)$/', $item) === 1) {
                @unlink($path);
            }
        }
    }

    /**
     * Remove the extra segment appended by UPX when packing phpmicro.
     */
    private static function patchMicroUpxPackedBinary(string $binaryPath): void
    {
        [$ret, $out] = shell()->execWithResult('readelf -W -l ' . escapeshellarg($binaryPath));
        if ($ret !== 0) {
            throw new PatchException('phpmicro UPX patcher', 'Cannot find offset in readelf output');
        }

        $fileSizes = [];
        foreach ($out as $index => $line) {
            $line = trim($line);
            if (!preg_match('/^(LOAD|GNU_STACK)\s+/', $line)) {
                continue;
            }

            $columns = preg_split('/\s+/', $line);
            if (isset($columns[4]) && preg_match('/^0x[[:xdigit:]]+$/', $columns[4]) === 1) {
                $fileSizes[] = $columns[4];
                continue;
            }

            $next = $out[$index + 1] ?? '';
            if (preg_match('/^\s*(0x[[:xdigit:]]+)\s+0x[[:xdigit:]]+/', $next, $matches)) {
                $fileSizes[] = $matches[1];
            }
        }

        $offset = $fileSizes[1] ?? null;
        if ($offset === null) {
            throw new PatchException('phpmicro UPX patcher', 'Cannot find offset in readelf output');
        }

        $binary = fopen($binaryPath, 'r+b');
        if ($binary === false) {
            throw new PatchException('phpmicro UPX patcher', "Cannot open {$binaryPath}");
        }
        try {
            $stat = fstat($binary);
            // An offset past EOF must not grow the file.
            if ($stat === false || !ftruncate($binary, (int) min($stat['size'], hexdec($offset)))) {
                throw new PatchException('phpmicro UPX patcher', "Cannot truncate {$binaryPath}");
            }
        } finally {
            fclose($binary);
        }
    }

    /**
     * Rename libphp.so to libphp-<release>.so if -release is set in LDFLAGS.
     */
    private function processLibphpSoFile(string $libphpSo, PackageInstaller $installer): void
    {
        $ldflags = getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS') ?: '';
        $libDir = BUILD_LIB_PATH;
        $modulesDir = BUILD_MODULES_PATH;
        $realLibName = 'libphp.so';
        $cwd = getcwd();

        if (preg_match('/-release\s+(\S+)/', $ldflags, $matches)) {
            $release = $matches[1];
            $realLibName = "libphp-{$release}.so";
            $libphpRelease = "{$libDir}/{$realLibName}";
            if (!file_exists($libphpRelease) && file_exists($libphpSo)) {
                rename($libphpSo, $libphpRelease);
            }
            if (file_exists($libphpRelease)) {
                chdir($libDir);
                if (file_exists($libphpSo)) {
                    unlink($libphpSo);
                }
                symlink($realLibName, 'libphp.so');
                shell()->exec(sprintf(
                    'patchelf --set-soname %s %s',
                    escapeshellarg($realLibName),
                    escapeshellarg($libphpRelease)
                ));
            }
            if (is_dir($modulesDir)) {
                chdir($modulesDir);
                foreach ($installer->getResolvedPackages(PhpExtensionPackage::class) as $ext) {
                    if (!$ext->isBuildShared()) {
                        continue;
                    }
                    $name = $ext->getName();
                    $versioned = "{$name}-{$release}.so";
                    $unversioned = "{$name}.so";
                    $src = "{$modulesDir}/{$versioned}";
                    $dst = "{$modulesDir}/{$unversioned}";
                    if (is_file($src)) {
                        rename($src, $dst);
                        shell()->exec(sprintf(
                            'patchelf --set-soname %s %s',
                            escapeshellarg($unversioned),
                            escapeshellarg($dst)
                        ));
                    }
                }
            }
            chdir($cwd);
        }

        $target = "{$libDir}/{$realLibName}";
        if (file_exists($target)) {
            [, $output] = shell()->execWithResult('readelf -d ' . escapeshellarg($target));
            $output = implode("\n", $output);
            if (preg_match('/SONAME.*\[(.+)]/', $output, $sonameMatch)) {
                $currentSoname = $sonameMatch[1];
                if ($currentSoname !== basename($target)) {
                    shell()->exec(sprintf(
                        'patchelf --set-soname %s %s',
                        escapeshellarg(basename($target)),
                        escapeshellarg($target)
                    ));
                }
            }
        }
    }

    /**
     * PHP 8.6 dropped a batch of long-deprecated aliases
     */
    private function installRemovedMacroCompatHeader(): void
    {
        if (php::getPHPVersionID() < 80600) {
            return;
        }
        $header = BUILD_ROOT_PATH . '/include/php/main/php.h';
        if (!file_exists($header) || str_contains((string) file_get_contents($header), 'SPC_REMOVED_MACRO_COMPAT')) {
            return;
        }
        FileSystem::writeFile($header, <<<'C'

            #ifndef SPC_REMOVED_MACRO_COMPAT
            #define SPC_REMOVED_MACRO_COMPAT
            #ifndef XtOffsetOf
            # define XtOffsetOf(s_type, field) offsetof(s_type, field)
            #endif
            #ifndef ZVAL_IS_NULL
            # define ZVAL_IS_NULL(z) (Z_TYPE_P(z) == IS_NULL)
            #endif
            #ifndef zval_dtor
            # define zval_dtor(zvalue) zval_ptr_dtor_nogc(zvalue)
            #endif
            #ifndef zval_is_true
            # define zval_is_true(op) zend_is_true(op)
            #endif
            #ifndef INI_INT
            # define INI_INT(name) zend_ini_long((name), strlen(name), 0)
            #endif
            #ifndef INI_FLT
            # define INI_FLT(name) zend_ini_double((name), strlen(name), 0)
            #endif
            #ifndef INI_STR
            # define INI_STR(name) zend_ini_string_ex((name), strlen(name), 0, NULL)
            #endif
            #ifndef INI_BOOL
            # define INI_BOOL(name) ((bool) INI_INT(name))
            #endif
            #ifndef ZEND_PARSE_PARAMS_THROW
            # define ZEND_PARSE_PARAMS_THROW 0
            #endif
            #ifndef EMPTY_SWITCH_DEFAULT_CASE
            # define EMPTY_SWITCH_DEFAULT_CASE() default: ZEND_UNREACHABLE(); break;
            #endif
            #ifndef zend_parse_parameters_throw
            # define zend_parse_parameters_throw(num_args, ...) zend_parse_parameters(num_args, __VA_ARGS__)
            #endif
            #ifndef ZEND_WRONG_PARAM_COUNT
            # define ZEND_WRONG_PARAM_COUNT() { zend_wrong_param_count(); return; }
            #endif
            #ifndef WRONG_PARAM_COUNT
            # define WRONG_PARAM_COUNT ZEND_WRONG_PARAM_COUNT()
            #endif
            #ifndef OPENBASEDIR_CHECKPATH
            # define OPENBASEDIR_CHECKPATH(filename) php_check_open_basedir(filename)
            #endif
            #endif

            C, FILE_APPEND);
        logger()->info('Restored macros removed in PHP 8.6 for phpize builds');
    }

    /**
     * Make environment variables for php make.
     * This will call SPCConfigUtil to generate proper LDFLAGS and LIBS for static linking.
     */
    private function makeVars(PackageInstaller $installer): array
    {
        $config = new SPCConfigUtil(['libs_only_deps' => true])->configForResolvedBuild(['php'], $installer);
        $static = ApplicationContext::get(ToolchainInterface::class)->isStatic() ? '-all-static' : '';
        $pie = SystemTarget::getTargetOS() === 'Linux' ? '-pie' : '';

        // Append SPC_EXTRA_LIBS to libs for dynamic linking support (e.g., X11)
        $extra_libs = getenv('SPC_EXTRA_LIBS') ?: '';
        $libs = trim($config['libs'] . ' ' . $extra_libs);

        return array_filter([
            'EXTRA_CFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS'),
            'EXTRA_CXXFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS'),
            'EXTRA_LDFLAGS_PROGRAM' => deduplicate_flags(getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS') . " {$config['ldflags']} {$static} {$pie}"),
            'EXTRA_LDFLAGS' => $config['ldflags'],
            'EXTRA_LIBS' => $libs,
        ]);
    }

    /**
     * Convert make variables array to command line argument string.
     * This is needed because make command line arguments have higher priority than environment variables.
     */
    private function makeVarsToArgs(array $vars): string
    {
        $args = [];
        foreach ($vars as $key => $value) {
            if (trim($value) !== '') {
                $args[] = $key . '=' . escapeshellarg($value);
            }
        }
        return implode(' ', $args);
    }
}
