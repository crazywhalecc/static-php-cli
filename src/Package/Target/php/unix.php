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
use StaticPHP\Registry\PackageLoader;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\Interface\ToolchainInterface;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Toolchain\ZigToolchain;
use StaticPHP\Util\DirDiff;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\GlobalEnvManager;
use StaticPHP\Util\InteractiveTerm;
use StaticPHP\Util\Pgo\PgoTraining;
use StaticPHP\Util\SharedLibraryUtil;
use StaticPHP\Util\SourcePatcher;
use StaticPHP\Util\SPCConfigUtil;
use StaticPHP\Util\System\UnixUtil;
use ZM\Logger\ConsoleColor;

trait unix
{
    private ?PgoTraining $training = null;

    #[BeforeStage('php', [self::class, 'buildconfForUnix'], 'php')]
    #[PatchDescription('Patch SPC_MICRO_PATCHES defined patches (e.g. cli_checks, disable_huge_page)')]
    #[PatchDescription('Patch configure.ac for musl and musl-toolchain')]
    #[PatchDescription('Let php m4 tools use static pkg-config')]
    public function patchBeforeBuildconf(TargetPackage $package): void
    {
        // php-src patches from micro (reads SPC_MICRO_PATCHES env var)
        SourcePatcher::patchPhpSrc();

        $microFileinfo = "{$package->getSourceDir()}/sapi/micro/php_micro_fileinfo.c";
        if (is_file($microFileinfo) && !str_contains((string) file_get_contents($microFileinfo), 'Elf32_Shdr')) {
            FileSystem::replaceFileStr(
                $microFileinfo,
                'typedef Elf32_Ehdr Elf_Ehdr;',
                'typedef Elf32_Ehdr Elf_Ehdr; typedef Elf32_Shdr Elf_Shdr;',
            );
        }

        // patch libc detection for musl and musl-toolchain
        $musl = SystemTarget::getTargetOS() === 'Linux' && SystemTarget::getLibc() === 'musl';
        FileSystem::backupFile(SOURCE_PATH . '/php-src/configure.ac');
        foreach (['configure.ac', 'build/php.m4'] as $libc_probe_file) {
            FileSystem::replaceFileStr(
                SOURCE_PATH . "/php-src/{$libc_probe_file}",
                'command -v ldd >/dev/null && ldd --version 2>&1 | grep ^musl >/dev/null 2>&1',
                $musl ? 'true' : 'false'
            );
        }

        $from = SharedLibraryUtil::enabled() ? 'PKG_CHECK_MODULES_STATIC(' : 'PKG_CHECK_MODULES(';
        $to = SharedLibraryUtil::enabled() ? 'PKG_CHECK_MODULES(' : 'PKG_CHECK_MODULES_STATIC(';
        FileSystem::replaceFileStr("{$package->getSourceDir()}/build/php.m4", $from, $to);

        // also patch extension config.m4 files (they call PKG_CHECK_MODULES directly, not via php.m4)
        foreach (glob("{$package->getSourceDir()}/ext/*/*.m4") as $m4file) {
            FileSystem::replaceFileStr($m4file, $from, $to);
        }

        if (self::getPHPVersionID() >= 80300 && self::getPHPVersionID() < 80400) {
            SourcePatcher::patchFile('spc_fix_avx512_cache_before_80400.patch', SOURCE_PATH . '/php-src');
        }
    }

    #[BeforeStage('php', [self::class, 'configureForUnix'], 'php')]
    #[PatchDescription('Patch configure to use -std=gnu17 instead of -std=gnu23 for PHP <= 8.2')]
    #[PatchDescription('Strip build-time env vars from phpinfo\'s "Configure Command"')]
    public function patchBeforeConfigure(TargetPackage $package): void
    {
        if (SystemTarget::isUnix() && self::getPHPVersionID() < 80300) {
            FileSystem::replaceFileStr(
                "{$package->getSourceDir()}/configure",
                "for ac_arg in '' -std=gnu23",
                "for ac_arg in '' -std=gnu17",
            );
        }

        // strip our build-time env vars from phpinfo's "Configure Command" ('|' delimiter: PHP_BUILD_PROVIDER may contain '#')
        if (SystemTarget::isUnix()) {
            FileSystem::replaceFileStr(
                "{$package->getSourceDir()}/configure",
                'for var in CFLAGS CXXFLAGS CPPFLAGS LDFLAGS EXTRA_LDFLAGS_PROGRAM LIBS CC CXX; do',
                'for var in CFLAGS CXXFLAGS CPPFLAGS LDFLAGS EXTRA_LDFLAGS_PROGRAM LIBS CC CXX '
                . 'PKG_CONFIG PKG_CONFIG_PATH EXTENSION_DIR OPENSSL_LIBS '
                . 'PHP_BUILD_SYSTEM PHP_BUILD_PROVIDER PHP_BUILD_COMPILER PHP_BUILD_ARCH; do',
            );
            FileSystem::replaceFileStr(
                "{$package->getSourceDir()}/configure",
                'clean_configure_args=$(echo $clean_configure_args | $SED -e "s#\'$var=$val\'##")',
                'clean_configure_args=$(echo $clean_configure_args | $SED -e "s|\'$var=$val\'||")',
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
    public function configureForUnix(TargetPackage $package, PackageInstaller $installer, bool $bootstrap_cli = false): void
    {
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow('./configure'));
        $cmd = getenv('SPC_CMD_PREFIX_PHP_CONFIGURE');

        $args = [];
        $version_id = self::getPHPVersionID();

        // disable undefined behavior sanitizer for zig, trips up on lua minijit and opcache-jit
        if (SystemTarget::getTargetOS() === 'Linux' && ToolchainManager::getToolchainClass() === ZigToolchain::class) {
            $compiler_extra = getenv('SPC_COMPILER_EXTRA') ?: '';
            GlobalEnvManager::putenv('SPC_COMPILER_EXTRA=' . trim($compiler_extra . ' -fno-sanitize=undefined'));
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
        $cli = $this->training !== null || $installer->isPackageResolved('php-cli')
            || ($version_id >= 80600 && $installer->isPackageResolved('php-embed'));
        $args[] = $cli ? '--enable-cli' : '--disable-cli';
        if ($this->training?->disableGccGlobalRegs && !str_contains($cmd, '--disable-gcc-global-regs')) {
            $args[] = '--disable-gcc-global-regs';
        }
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
        // Cross-compile: pass --host so configure picks the correct fiber asm file and host_cpu logic
        if ($host_triple = SystemTarget::getAutoconfHostTriple()) {
            $args[] = "--host={$host_triple}";
        }
        $args[] = getenv('SPC_EXTRA_PHP_VARS') ?: null;
        $args = implode(' ', array_filter($args));

        $static_extension_str = $bootstrap_cli ? '--enable-cli' : $this->makeStaticExtensionString($installer);

        $configure_str = "{$cmd} {$args} {$static_extension_str}";
        if ($version_id >= 80600) {
            $configure_str = str_replace('--with-pic', '--enable-pic', $configure_str);
        }

        // reuse the same make vars so configure conftest links use the same LIBS (incl. -framework flags)
        $vars = $this->makeVars($installer);

        // run ./configure with args
        $this->seekPhpSrcLogFileOnException(fn () => shell()->cd($package->getSourceDir())->setEnv([
            'CFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS'),
            'CPPFLAGS' => "-I{$package->getIncludeDir()}",
            'LDFLAGS' => "-L{$package->getLibDir()}",
            'LIBS' => $vars['EXTRA_LIBS'] ?? '',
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
    #[PatchDescription('Under CI: patch BUILD_CC to system cc — zig-cc-built minilua segfaults there for reasons we cannot reproduce locally')]
    public function tryPatchMakefileUnix(TargetPackage $package, ToolchainInterface $toolchain): void
    {
        if (SystemTarget::getTargetOS() !== 'Linux') {
            return;
        }

        // replace //lib with /lib in Makefile
        shell()->cd($package->getSourceDir())->exec('sed -i "s|//lib|/lib|g" Makefile');

        // CI escape hatch: in CI, zig-cc-built minilua segfaults
        if ($toolchain instanceof ZigToolchain && getenv('CI')) {
            $makefile = "{$package->getSourceDir()}/Makefile";
            FileSystem::replaceFileRegex($makefile, '/^BUILD_CC\s*=\s*zig-cc\s*$/m', 'BUILD_CC = cc');
        }
    }

    #[BeforeStage('php', [self::class, 'makeForUnix'], 'php')]
    #[PatchDescription('Keep libphp linker flags out of shared extensions')]
    public function patchLibphpLdflags(TargetPackage $package): void
    {
        // Symbolic binding in shared extensions isolates libxml from PHP's stream callbacks.
        FileSystem::replaceFileRegex(
            $package->getSourceDir() . '/Makefile',
            '/^(\t.*\$\((?:LIBPHP_CFLAGS|MH_BUNDLE_FLAGS)\).*\$\(EXTRA_LDFLAGS\))(?! \$\(EXTRA_LDFLAGS_LIBPHP\))/m',
            '$1 $(EXTRA_LDFLAGS_LIBPHP)',
        );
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
    public function makeForUnix(TargetPackage $package, PackageInstaller $installer, bool $bootstrap_cli = false): void
    {
        logger()->info('cleaning up php-src build files');
        shell()->cd($package->getSourceDir())->exec('make clean');

        if ($bootstrap_cli) {
            $package->runStage([self::class, 'makeCliForUnix'], ['deploy' => false]);
            return;
        }

        $programs = array_filter([
            'cli' => 'makeCliForUnix',
            'cgi' => 'makeCgiForUnix',
            'fpm' => 'makeFpmForUnix',
        ], static fn ($sapi) => $installer->isPackageResolved('php-' . $sapi), ARRAY_FILTER_USE_KEY);
        $micro = $installer->isPackageResolved('php-micro');
        if ($this->training?->instrumenting()) {
            $programs = ['cli' => 'makeCliForUnix'];
            $micro = false;
        }
        $embed = $installer->isPackageResolved('php-embed');
        $targets = array_keys($programs);

        // A later SAPI's pre-build hooks may change the flags or clean the tree (e.g. PGO).
        $separate = array_any(array_slice($programs, 1), self::hasBeforeMakeHook(...))
            || (isset($programs['cli']) && $installer->isPackageResolved('ext-readline') && ApplicationContext::get(ToolchainInterface::class)->isStatic());
        $embed_target = null;
        if ($embed && $targets && !$separate && !$micro && !self::hasBeforeMakeHook('makeEmbedForUnix')) {
            $embed_target = $this->prepareCombinedEmbed($package);
            if ($embed_target !== null) {
                $targets[] = $embed_target;
            }
        }

        // The first selected stage runs make. Each stage still deploys its own output.
        foreach ($programs as $sapi => $stage) {
            $package->runStage([self::class, $stage], ['targets' => $separate ? [$sapi] : $targets]);
            $targets = [];
        }
        if ($micro) {
            $package->runStage([self::class, 'makeMicroForUnix']);
        }
        if ($embed) {
            $package->runStage([self::class, 'makeEmbedForUnix'], ['prebuilt' => $embed_target !== null]);
        }
    }

    #[Stage]
    public function makeCliForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder, bool $deploy = true, array $targets = ['cli']): void
    {
        $start = microtime(true);
        $this->makeProgramTargets($package, $installer, $builder, $targets);

        if ($this->training?->instrumenting() && !$installer->isPackageResolved('php-cli')) {
            // A separate embed build can clean the CLI from the source tree.
            FileSystem::copy("{$package->getSourceDir()}/sapi/cli/php", $this->training->php);
            chmod($this->training->php, 0755);
        } elseif ($deploy) {
            $builder->deployBinary("{$package->getSourceDir()}/sapi/cli/php", BUILD_BIN_PATH . '/php');
            $package->setOutput('Binary path for cli SAPI', BUILD_BIN_PATH . '/php');
        }
        InteractiveTerm::success('Built SAPI: ' . ConsoleColor::green('php-cli'), true, $start);
    }

    #[Stage]
    public function makeCgiForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder, array $targets = ['cgi']): void
    {
        $start = microtime(true);
        $this->makeProgramTargets($package, $installer, $builder, $targets);

        $builder->deployBinary("{$package->getSourceDir()}/sapi/cgi/php-cgi", BUILD_BIN_PATH . '/php-cgi');
        $package->setOutput('Binary path for cgi SAPI', BUILD_BIN_PATH . '/php-cgi');
        InteractiveTerm::success('Built SAPI: ' . ConsoleColor::green('php-cgi'), true, $start);
    }

    #[Stage]
    public function makeFpmForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder, array $targets = ['fpm']): void
    {
        $start = microtime(true);
        $this->makeProgramTargets($package, $installer, $builder, $targets);

        $builder->deployBinary("{$package->getSourceDir()}/sapi/fpm/php-fpm", BUILD_BIN_PATH . '/php-fpm');
        $package->setOutput('Binary path for fpm SAPI', BUILD_BIN_PATH . '/php-fpm');
        InteractiveTerm::success('Built SAPI: ' . ConsoleColor::green('php-fpm'), true, $start);
    }

    #[Stage]
    #[PatchDescription('Patch phar extension for micro SAPI to support compressed phar')]
    public function makeMicroForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder): void
    {
        $start = microtime(true);
        $phar_patched = false;
        try {
            if ($installer->isPackageResolved('ext-phar')) {
                $phar_patched = true;
                SourcePatcher::patchMicroPhar(self::getPHPVersionID());
            }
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
                // cut binary with readelf to remove UPX extra segment
                [$ret, $out] = shell()->execWithResult("readelf -l {$dst} | awk '/LOAD|GNU_STACK/ {getline; print \\$1, \\$2, \\$3, \\$4, \\$6, \\$7}'");
                $out[1] = explode(' ', $out[1]);
                $offset = $out[1][0];
                if ($ret !== 0 || !str_starts_with($offset, '0x')) {
                    throw new PatchException('phpmicro UPX patcher', 'Cannot find offset in readelf output');
                }
                $offset = hexdec($offset);
                // remove upx extra wastes
                file_put_contents($dst, substr(file_get_contents($dst), 0, $offset));
            }
            $package->setOutput('Binary path for micro SAPI', $dst);
            InteractiveTerm::success('Built SAPI: ' . ConsoleColor::green('php-micro'), true, $start);
        } finally {
            if ($phar_patched) {
                SourcePatcher::unpatchMicroPhar();
            }
        }
    }

    #[Stage]
    public function makeEmbedForUnix(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder, bool $prebuilt = false): void
    {
        $start = microtime(true);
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

        $vars = $this->makeVars($installer);
        $libphp_cflags = trim(getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP') ?: '');
        if (!$prebuilt && $libphp_cflags !== '') {
            $libphp_vars = $vars;
            $libphp_vars['EXTRA_CFLAGS'] = clean_spaces(($vars['EXTRA_CFLAGS'] ?? '') . ' ' . $libphp_cflags);
            $libphp_make_args = $this->makeVarsToArgs($libphp_vars);
            $libphp_target = SystemTarget::getTargetOS() === 'Darwin' && getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') === 'shared'
                ? 'libphp.dylib' : 'libphp.la';
            // Core objects may already have been compiled for an executable SAPI with different flags.
            shell()->cd($package->getSourceDir())
                ->exec('make clean')
                ->setEnv($libphp_vars)
                ->exec("make -j{$builder->concurrency} {$libphp_make_args} {$libphp_target}");
        }
        $makeArgs = $this->makeVarsToArgs($vars);
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("{$sed_prefix} \"s|^EXTENSION_DIR = .*|EXTENSION_DIR = /" . basename(BUILD_MODULES_PATH) . '|" Makefile')
            ->exec("make -j{$builder->concurrency} {$makeArgs} INSTALL_ROOT={$root} install-sapi {$install_modules} install-build install-headers install-programs");

        // install-modules deref'd libtool's `$ext.so → $ext-X.so` symlink for each built-with-php ext; restore them.
        $release = null;
        if (preg_match('/-release\s+(\S+)/', (string) getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS'), $m)) {
            $release = $m[1];
            foreach ($shared_exts as $ext) {
                $name = $ext->getExtensionName();
                $u = BUILD_MODULES_PATH . "/{$name}.so";
                $v = BUILD_MODULES_PATH . "/{$name}-{$release}.so";
                if (file_exists($v) && file_exists($u) && !is_link($u)) {
                    unlink($u);
                    symlink(basename($v), $u);
                }
            }
        }

        // ------------- SPC_CMD_VAR_PHP_EMBED_TYPE=shared -------------

        // INSTALL_IT for embed copies through libtool's symlink, leaving only unversioned libphp.{so,dylib} — rename and symlink back so shared exts can `-lphp`. (static libphp.a is never versioned, even with -release.)
        $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
        $libphp_so = "{$package->getLibDir()}/libphp.{$suffix}";
        if (file_exists($libphp_so)) {
            if ($release !== null) {
                $versioned = "{$package->getLibDir()}/libphp-{$release}.{$suffix}";
                if (file_exists($versioned)) {
                    @unlink($versioned);
                }
                rename($libphp_so, $versioned);
                symlink(basename($versioned), $libphp_so);
                $libphp_so = $versioned;
            }
            $builder->deployBinary($libphp_so, $libphp_so, false);
            $package->setOutput('Library path for embed SAPI', $libphp_so);
        }

        // process shared extensions that built-with-php
        $increment_files = $diff->getChangedFiles();
        $files = [];
        foreach ($increment_files as $increment_file) {
            if (is_link($increment_file) || !file_exists($increment_file)) {
                continue;
            }
            $builder->deployBinary($increment_file, $increment_file, false);
            $files[] = basename($increment_file);
        }
        if (!empty($files)) {
            $package->setOutput('Built shared extensions', implode(', ', $files));
        }

        // phpize needs prefix patched whether libphp is .a or .so
        $package->runStage([$this, 'patchUnixEmbedScripts']);

        InteractiveTerm::success('Built SAPI: ' . ConsoleColor::green('php-embed'), true, $start);

        // ------------- SPC_CMD_VAR_PHP_EMBED_TYPE=static -------------

        // process libphp.a for static embed (only when present)
        if (file_exists("{$package->getLibDir()}/libphp.a")) {
            $ar = getenv('AR') ?: 'ar';
            $libphp_a = "{$package->getLibDir()}/libphp.a";
            shell()->exec("{$ar} -t {$libphp_a} | grep '\\.a$' | xargs -n1 {$ar} d {$libphp_a}");
            UnixUtil::exportDynamicSymbols($libphp_a);
        }
    }

    #[Stage]
    public function unixBuildSharedExt(PackageInstaller $installer, ToolchainInterface $toolchain, PackageBuilder $builder): void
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

        $allow_failure = (bool) $builder->getOption('allow-shared-ext-failure', false);
        if ($allow_failure) {
            logger()->warning('allow-shared-ext-failure is ON: shared extension build/load failures will be skipped, not fatal.');
        }

        try {
            logger()->debug('Building shared extensions...');
            foreach ($shared_extensions as $extension) {
                $ext_start = microtime(true);
                InteractiveTerm::setMessage('Building shared extension: ' . ConsoleColor::yellow($extension->getName()));
                try {
                    $extension->buildShared();
                } catch (\Throwable $e) {
                    InteractiveTerm::error('Building shared extension failed: ' . ConsoleColor::red($extension->getName()));
                    if (!$allow_failure) {
                        throw $e;
                    }
                    $extension->markSharedSkipped('build', $e);
                    InteractiveTerm::error('SKIPPING shared extension ' . ConsoleColor::red($extension->getName()) . ' (allow-shared-ext-failure): ' . $e->getMessage());
                    continue;
                }
                InteractiveTerm::success('Built shared extension: ' . ConsoleColor::green($extension->getName()), true, $ext_start);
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
            if ($workloads = $package->getBuildOption('pgo-train')) {
                $dir = BUILD_ROOT_PATH . '/pgo-' . bin2hex(random_bytes(6));
                $this->training = new PgoTraining(
                    $package->getSourceDir(),
                    $dir,
                    $workloads,
                    $installer->isPackageResolved('frankenphp'),
                    self::getPHPVersionID(),
                    (bool) $package->getBuildOption('pgo-jit'),
                    $installer->isPackageResolved('php-cli'),
                );
                register_shutdown_function(static fn () => FileSystem::removeDir($dir));
            }
            $package->runStage([$this, 'buildconfForUnix']);
            $package->runStage([$this, 'configureForUnix']);
            if ($this->training !== null) {
                $package->runStage('instrumentPgo', [PgoTraining::class => $this->training]);
            } else {
                $package->runStage([$this, 'makeForUnix']);
            }
        }

        // shared extensions build before frankenphp so their undefined references are
        // collected into libphp's exported dynamic-symbol list.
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
    public function smokeTestCliForUnix(PackageInstaller $installer, PackageBuilder $builder): void
    {
        InteractiveTerm::setMessage('Running basic php-cli smoke test');
        [$ret, $output] = shell()->execWithResult(BUILD_BIN_PATH . '/php -n -r "echo \"hello\";"');
        $raw_output = implode('', $output);
        if ($ret !== 0 || trim($raw_output) !== 'hello') {
            throw new ValidationException("cli failed smoke test. code: {$ret}, output: {$raw_output}", validation_module: 'php-cli smoke test');
        }

        $allow_failure = (bool) $builder->getOption('allow-shared-ext-failure', false);
        $exts = $installer->getResolvedPackages(PhpExtensionPackage::class);
        foreach ($exts as $ext) {
            if ($ext->isSharedSkipped()) {
                continue;
            }
            InteractiveTerm::setMessage('Running php-cli smoke test for ' . ConsoleColor::yellow($ext->getExtensionName()) . ' extension');
            try {
                $ext->runSmokeTestCliUnix();
            } catch (\Throwable $e) {
                // only shared, separately-built extensions are skippable; static and build-with-php ones stay fatal
                if (!$allow_failure || !$ext->isBuildShared() || $ext->isBuildWithPhp()) {
                    throw $e;
                }
                $ext->markSharedSkipped('load', $e);
                InteractiveTerm::error('SKIPPING shared extension ' . ConsoleColor::red($ext->getExtensionName()) . ' — failed to load (allow-shared-ext-failure): ' . $e->getMessage());
            }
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

        $config = new SPCConfigUtil()->config(['php']);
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

    private static function hasBeforeMakeHook(string $stage): bool
    {
        return iterator_count(PackageLoader::getBeforeStageCallbacks('php', $stage)) > 0;
    }

    private function prepareCombinedEmbed(TargetPackage $package): ?string
    {
        $source = $package->getSourceDir();
        $makefile = FileSystem::readFile($source . '/Makefile');
        if (!preg_match('/^OVERALL_TARGET[ \t]*=[ \t]*(libphp\d*\.(?:la|dylib))[ \t]*$/m', $makefile, $match)) {
            return null;
        }
        if (trim(getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP') ?: '') === '') {
            return $match[1];
        }
        if ($match[1] !== 'libphp.la' || SystemTarget::getTargetOS() !== 'Linux'
            || getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') !== 'shared' || !is_file($source . '/libtool')) {
            return null;
        }

        // Only the first libtool compile produces the PIC sibling used by shared libphp.
        $libtool = FileSystem::readFile($source . '/libtool');
        if (!preg_match('/^build_libtool_libs=yes$/m', $libtool) || !preg_match('/^build_old_libs=yes$/m', $libtool)
            || !preg_match('/^pic_mode=default$/m', $libtool)) {
            return null;
        }
        $compile = 'command="$base_compile $qsrcfile $pic_flag"';
        $pic_compile = 'command="$base_compile $qsrcfile $pic_flag ${SPC_LIBPHP_PIC_FLAGS-}"';
        if (!str_contains($libtool, $pic_compile)) {
            $offset = strpos($libtool, $compile);
            if ($offset === false) {
                return null;
            }
            FileSystem::writeFile($source . '/libtool', substr_replace($libtool, $pic_compile, $offset, strlen($compile)));
        }
        $rules = <<<'MAKE'

            $(PHP_GLOBAL_OBJS) $(PHP_SAPI_OBJS): private export SPC_LIBPHP_PIC_FLAGS := $(SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP)
            libphp.la: private override EXTRA_CFLAGS += $(SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP)

            MAKE;
        if (!str_contains($makefile, $rules)) {
            FileSystem::writeFile($source . '/Makefile', $rules, FILE_APPEND);
        }
        return $match[1];
    }

    private function makeProgramTargets(TargetPackage $package, PackageInstaller $installer, PackageBuilder $builder, array $targets): void
    {
        if (!$targets) {
            return;
        }
        $goals = implode(' ', $targets);
        InteractiveTerm::setMessage('Building php: ' . ConsoleColor::yellow("make {$goals}"));
        $vars = $this->makeVars($installer);
        $makeArgs = $this->makeVarsToArgs($vars);
        shell()->cd($package->getSourceDir())
            ->setEnv($vars)
            ->exec("make -j{$builder->concurrency} {$makeArgs} {$goals}");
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
        $config = new SPCConfigUtil(['libs_only_deps' => true])->config(['php']);
        $static = ApplicationContext::get(ToolchainInterface::class)->isStatic() ? '-all-static' : '';
        $pie = SystemTarget::getTargetOS() === 'Linux' ? '-pie' : '';

        // Append SPC_EXTRA_LIBS to libs for dynamic linking support (e.g., X11)
        $extra_libs = getenv('SPC_EXTRA_LIBS') ?: '';
        $libs = trim($config['libs'] . ' ' . $extra_libs);

        // libtool input (libphp.la). `make EXTRA_LDFLAGS=…` cmdline overrides fully replace the Makefile value, so re-include $config['ldflags'] for -L paths.
        $extra_ldflags = clean_spaces($config['ldflags'] . ' ' . getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS'));
        if (getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') === 'shared'
            && !str_contains($extra_ldflags, '-avoid-version')
            && !preg_match('/-release\s+\S+/', $extra_ldflags)) {
            $extra_ldflags = trim($extra_ldflags . ' -avoid-version -module');
        }

        $extra_ldflags_program_env = getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_PROGRAM') ?: '';
        // PHP programs use EXTRA_LDFLAGS_PROGRAM instead of libphp's EXTRA_LDFLAGS.
        $extra_ldflags_program = deduplicate_flags(clean_spaces("{$config['ldflags']} {$static} {$pie} {$extra_ldflags_program_env}"));

        return array_filter([
            'PROF_FLAGS' => $this->training?->flags,
            'EXTRA_CFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS'),
            'EXTRA_CXXFLAGS' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS'),
            'EXTRA_LDFLAGS' => $extra_ldflags,
            'EXTRA_LDFLAGS_LIBPHP' => getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_LIBPHP'),
            'EXTRA_LDFLAGS_PROGRAM' => $extra_ldflags_program,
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
