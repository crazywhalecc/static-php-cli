<?php

declare(strict_types=1);

namespace Package\Target;

use Package\Target\php\frankenphp;
use Package\Target\php\unix;
use Package\Target\php\windows;
use StaticPHP\Artifact\ArtifactCache;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Info;
use StaticPHP\Attribute\Package\InitPackage;
use StaticPHP\Attribute\Package\ResolveBuild;
use StaticPHP\Attribute\Package\Stage;
use StaticPHP\Attribute\Package\Target;
use StaticPHP\Attribute\Package\Validate;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Config\PackageConfig;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\Package;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Package\TargetPackage;
use StaticPHP\Registry\ArtifactLoader;
use StaticPHP\Registry\PackageLoader;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\Interface\ToolchainInterface;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Util\DependencyResolver;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\InteractiveTerm;
use StaticPHP\Util\SourcePatcher;
use StaticPHP\Util\V2CompatLayer;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[Target('php')]
#[Target('php-cli')]
#[Target('php-fpm')]
#[Target('php-micro')]
#[Target('php-cgi')]
#[Target('php-embed')]
#[Target('frankenphp')]
class php extends TargetPackage
{
    use unix;
    use windows;
    use frankenphp;

    /** @var string[] Supported major PHP versions */
    public const array SUPPORTED_MAJOR_VERSIONS = ['7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];

    /**
     * Get PHP version ID from php_version.h
     *
     * @param  null|string $from_custom_source    Where to read php_version.h from custom source
     * @param  bool        $return_null_if_failed Whether to return null if failed to get version ID
     * @return null|int    PHP version ID (e.g., 80400 for PHP 8.4.0) or null if failed
     */
    public static function getPHPVersionID(?string $from_custom_source = null, bool $return_null_if_failed = false): ?int
    {
        $source_dir = $from_custom_source ?? ArtifactLoader::getArtifactInstance('php-src')->getSourceDir();
        if (!file_exists("{$source_dir}/main/php_version.h")) {
            if ($return_null_if_failed) {
                return null;
            }
            throw new WrongUsageException('PHP source files are not available, you need to download them first');
        }

        $file = file_get_contents("{$source_dir}/main/php_version.h");
        if (preg_match('/PHP_VERSION_ID (\d+)/', $file, $match) !== 0) {
            return intval($match[1]);
        }

        if ($return_null_if_failed) {
            return null;
        }
        throw new WrongUsageException('PHP version file format is malformed, please remove "./source/php-src" dir and download/extract again');
    }

    /**
     * Get PHP version from php_version.h
     *
     * @param  null|string $from_custom_source    Where to read php_version.h from custom source
     * @param  bool        $return_null_if_failed Whether to return null if failed to get version
     * @return null|string PHP version (e.g., "8.4.0") or null if failed
     */
    public static function getPHPVersion(?string $from_custom_source = null, bool $return_null_if_failed = false): ?string
    {
        $source_dir = $from_custom_source ?? ArtifactLoader::getArtifactInstance('php-src')->getSourceDir();
        if (!file_exists("{$source_dir}/main/php_version.h")) {
            if ($return_null_if_failed) {
                return null;
            }
            throw new WrongUsageException('PHP source files are not available, you need to download them first');
        }

        $file = file_get_contents("{$source_dir}/main/php_version.h");
        if (preg_match('/PHP_VERSION "(.*)"/', $file, $match) !== 0) {
            return $match[1];
        }

        if ($return_null_if_failed) {
            return null;
        }
        throw new WrongUsageException('PHP version file format is malformed, please remove "./source/php-src" dir and download/extract again');
    }

    /**
     * Get PHP version from source archive filename
     *
     * @return null|string PHP version (e.g., "8.4.0")
     */
    public static function getPHPVersionFromArchive(bool $return_null_if_failed = false): ?string
    {
        $archives = ApplicationContext::get(ArtifactCache::class)->getSourceInfo('php-src');
        $filename = $archives['filename'] ?? '';
        if (!preg_match('/php-(\d+\.\d+\.\d+(?:RC\d+|alpha\d+|beta\d+)?)\.tar\.(?:gz|bz2|xz)/', $filename, $match)) {
            if ($return_null_if_failed) {
                return null;
            }
            throw new WrongUsageException('PHP source archive filename format is malformed (got: ' . $filename . ')');
        }
        return $match[1];
    }

    #[InitPackage]
    public function init(TargetPackage $package): void
    {
        // universal build options (may move to base class later)
        $package->addBuildOption('with-added-patch', 'P', InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED, 'Inject patch script outside');

        // basic build argument and options for PHP
        $package->addBuildArgument('extensions', InputArgument::REQUIRED, 'Comma-separated list of static extensions to build');
        $package->addBuildOption('no-strip', null, null, 'build without strip, keep symbols to debug');
        $package->addBuildOption('with-upx-pack', null, null, 'Compress / pack binary using UPX tool (linux/windows only)');

        // php configure and extra patch options
        $package->addBuildOption('disable-opcache-jit', null, null, 'Disable opcache jit');
        $package->addBuildOption('with-config-file-path', null, InputOption::VALUE_REQUIRED, 'Set the path in which to look for php.ini', PHP_OS_FAMILY === 'Windows' ? null : '/usr/local/etc/php');
        $package->addBuildOption('with-config-file-scan-dir', null, InputOption::VALUE_REQUIRED, 'Set the directory to scan for .ini files after reading php.ini', PHP_OS_FAMILY === 'Windows' ? null : '/usr/local/etc/php/conf.d');
        $package->addBuildOption('with-sysconfdir', null, InputOption::VALUE_REQUIRED, 'Set the sysconfdir (e.g. /etc/php-zts) used by configure (not available on Windows)');
        $package->addBuildOption('with-hardcoded-ini', 'I', InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED, 'Patch PHP source code, inject hardcoded INI');
        $package->addBuildOption('enable-zts', null, null, 'Enable thread safe support');
        $package->addBuildOption('no-smoke-test', null, InputOption::VALUE_OPTIONAL, 'Disable smoke test for specific SAPIs, or all if no value provided', false);

        // phpmicro build options
        if ($package->getName() === 'php' || $package->getName() === 'php-micro') {
            $package->addBuildOption('with-micro-fake-cli', null, null, 'Let phpmicro\'s PHP_SAPI use "cli" instead of "micro"');
            $package->addBuildOption('without-micro-ext-test', null, null, 'Disable phpmicro with extension test code');
            $package->addBuildOption('with-micro-logo', null, InputOption::VALUE_REQUIRED, 'Use custom .ico for micro.sfx (windows only)');
            $package->addBuildOption('enable-micro-win32', null, null, 'Enable win32 mode for phpmicro (Windows only)');
        }

        // frankenphp build options
        if ($package->getName() === 'php' || $package->getName() === 'frankenphp') {
            $package->addBuildOption('with-frankenphp-app', null, InputOption::VALUE_REQUIRED, 'Path to a folder to be embedded in FrankenPHP');
        }

        // embed build options
        if ($package->getName() === 'php' || $package->getName() === 'php-embed') {
            $package->addBuildOption('build-shared', 'D', InputOption::VALUE_REQUIRED, 'Shared extensions to build, comma separated', '');
            $package->addBuildOption('maintainer-skip-build', null, null, '(maintainer only) skip embed build if exists');
        }

        // legacy php target build options
        V2CompatLayer::addLegacyBuildOptionsForPhp($package);
        if ($package->getName() === 'php') {
            $package->addBuildOption('build-micro', null, null, 'Build micro SAPI');
            $package->addBuildOption('build-cli', null, null, 'Build cli SAPI');
            $package->addBuildOption('build-fpm', null, null, 'Build fpm SAPI (not available on Windows)');
            $package->addBuildOption('build-embed', null, null, 'Build embed SAPI');
            $package->addBuildOption('build-frankenphp', null, null, 'Build FrankenPHP SAPI');
            $package->addBuildOption('build-cgi', null, null, 'Build cgi SAPI');
            $package->addBuildOption('build-all', null, null, 'Build all SAPI');
        }
    }

    #[ResolveBuild]
    public function resolveBuild(TargetPackage $package, PackageInstaller $installer): array
    {
        // Parse extensions and additional packages for all php-* targets
        $static_extensions = parse_extension_list($package->getBuildArgument('extensions'));
        $additional_libraries = parse_comma_list($package->getBuildOption('with-libs'));
        $additional_packages = parse_comma_list($package->getBuildOption('with-packages'));
        $additional_packages = array_merge($additional_libraries, $additional_packages);
        $shared_extensions = parse_extension_list($package->getBuildOption('build-shared') ?? []);

        $extensions_pkg = array_map(
            fn ($x) => "ext-{$x}",
            array_values(array_unique([...$static_extensions, ...$shared_extensions]))
        );

        // get instances
        foreach ($extensions_pkg as $extension) {
            $extname = substr($extension, 4);
            $config = PackageConfig::get($extension, 'php-extension', []);
            if (!PackageLoader::hasPackage($extension)) {
                throw new WrongUsageException("Extension [{$extname}] does not exist. Please check your extension name.");
            }
            $instance = PackageLoader::getPackage($extension);
            if (!$instance instanceof PhpExtensionPackage) {
                throw new WrongUsageException("Package [{$extension}] is not a PHP extension package");
            }
            // set build static/shared
            if (in_array($extname, $static_extensions)) {
                if (($config['build-static'] ?? true) === false) {
                    throw new WrongUsageException("Extension [{$extname}] cannot be built as static extension.");
                }
                $instance->setBuildStatic();
            }
            if (in_array($extname, $shared_extensions)) {
                if (($config['build-shared'] ?? true) === false) {
                    throw new WrongUsageException("Extension [{$extname}] cannot be built as shared extension, please remove it from --build-shared option.");
                }
                $instance->setBuildShared();
                $instance->setBuildWithPhp($config['build-with-php'] ?? false);
            }
        }

        // Mark transitive PHP extension dependencies of static/shared extensions as static too.
        // For static extensions: their ext deps must also be static.
        // For shared extensions: their ext deps that are not themselves shared must be compiled
        // into the static PHP build so their headers and symbols are available when linking the .so.
        $all_input_ext_pkgs = array_map(fn ($x) => "ext-{$x}", array_values(array_unique([...$static_extensions, ...$shared_extensions])));
        if (!empty($all_input_ext_pkgs)) {
            $transitive_deps = DependencyResolver::resolve($all_input_ext_pkgs, include_suggests: (bool) $package->getBuildOption('with-suggests', false));
            foreach ($transitive_deps as $dep_name) {
                if (!str_starts_with($dep_name, 'ext-') || !PackageLoader::hasPackage($dep_name)) {
                    continue;
                }
                $dep_extname = substr($dep_name, 4);
                if (in_array($dep_extname, $shared_extensions)) {
                    continue; // already designated as shared
                }
                $dep_instance = PackageLoader::getPackage($dep_name);
                if (!$dep_instance instanceof PhpExtensionPackage || $dep_instance->isBuildStatic() || $dep_instance->isBuildShared()) {
                    continue;
                }
                $dep_config = PackageConfig::get($dep_name, 'php-extension', []);
                if (($dep_config['build-static'] ?? true) !== false) {
                    $dep_instance->setBuildStatic();
                }
            }
        }

        // building shared extensions need embed SAPI
        if (!empty($shared_extensions) && !$package->getBuildOption('build-embed', false) && $package->getName() === 'php') {
            $installer->addBuildPackage('php-embed');
        }

        // frankenphp depends on embed SAPI (libphp.a)
        if ($package->getName() === 'frankenphp') {
            $installer->addBuildPackage('php-embed');
        }

        // UPX compression: ensure the upx tool package is installed when requested.
        // upx is a ToolPackage now, so it's installed directly rather than added as a
        // library dependency (tool packages bypass the DependencyResolver graph).
        if ($package->getBuildOption('with-upx-pack')) {
            $installer->addInstallPackage('upx');
        }

        return [...$extensions_pkg, ...$additional_packages];
    }

    #[Validate]
    public function validate(Package $package): void
    {
        // frankenphp
        if ($package->getName() === 'frankenphp' && $package instanceof TargetPackage) {
            if (!$package->getBuildOption('enable-zts')) {
                throw new WrongUsageException('FrankenPHP SAPI requires ZTS enabled PHP, build with `--enable-zts`!');
            }
        }
        // linux does not support loading shared libraries when target is pure static
        $embed_type = getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') ?: 'static';
        if (SystemTarget::getTargetOS() === 'Linux' && ApplicationContext::get(ToolchainInterface::class)->isStatic() && $embed_type === 'shared') {
            throw new WrongUsageException(
                'Linux does not support loading shared libraries when linking libc statically. ' .
                'Change SPC_CMD_VAR_PHP_EMBED_TYPE to static.'
            );
        }
    }

    #[Info]
    public function info(Package $package, PackageInstaller $installer): array
    {
        /** @var TargetPackage $package */
        if ($package->getName() !== 'php') {
            return [];
        }
        $sapis = array_filter([
            $installer->isPackageResolved('php-cli') ? 'cli' : null,
            $installer->isPackageResolved('php-fpm') ? 'fpm' : null,
            $installer->isPackageResolved('php-micro') ? 'micro' : null,
            $installer->isPackageResolved('php-cgi') ? 'cgi' : null,
            $installer->isPackageResolved('php-embed') ? 'embed' : null,
            $installer->isPackageResolved('frankenphp') ? 'frankenphp' : null,
        ]);
        $static_extensions = array_filter($installer->getResolvedPackages(), fn ($x) => $x instanceof PhpExtensionPackage &&
            $x->isBuildStatic());
        $shared_extensions = parse_extension_list($package->getBuildOption('build-shared') ?? []);
        $install_packages = array_filter($installer->getResolvedPackages(), fn ($x) => $x->getType() !== 'php-extension' && $x->getName() !== 'php' && !str_starts_with($x->getName(), 'php-'));

        $builder = ApplicationContext::get(PackageBuilder::class);
        $ignore_cache = $builder->getOption('dl-ignore-cache', false);
        $php_will_be_refreshed = $ignore_cache !== false && (
            $ignore_cache === null ||   // --dl-ignore-cache with no value (ignore all)
            str_contains((string) $ignore_cache, 'php-src')
        );

        $info = [
            'Build OS' => SystemTarget::getTargetOS() . ' (' . SystemTarget::getTargetArch() . ')',
            'Build Target' => getenv('SPC_TARGET') ?: '',
            'Build Toolchain' => ToolchainManager::getToolchainClass(),
            'Build SAPI' => implode(', ', $sapis),
        ];
        if (!$php_will_be_refreshed) {
            $info['PHP Version'] = self::getPHPVersion(return_null_if_failed: true) ?? self::getPHPVersionFromArchive(return_null_if_failed: true) ?? 'Unknown';
        }
        $info['Static Extensions (' . count($static_extensions) . ')'] = implode(',', array_map(fn ($x) => substr($x->getName(), 4), $static_extensions));
        $info['Shared Extensions (' . count($shared_extensions) . ')'] = implode(',', $shared_extensions);
        $info['Install Packages (' . count($install_packages) . ')'] = implode(',', array_map(fn ($x) => $x->getName(), $install_packages));
        $info['Strip Binaries'] = $package->getBuildOption('no-strip') ? 'No' : 'Yes';
        $info['Enable ZTS'] = $package->getBuildOption('enable-zts') ? 'Yes' : 'No';
        return $info;
    }

    public function getBuildManifestData(PackageInstaller $installer): array
    {
        if ($this->getName() !== 'php') {
            return [];
        }

        $all_extensions = [];
        $static_extensions = [];
        $shared_extensions = [];
        foreach ($installer->getResolvedPackages(PhpExtensionPackage::class) as $extension) {
            $extension_name = $extension->getExtensionName();
            if ($extension->isBuildStatic() || $extension->isBuildShared()) {
                $all_extensions[] = $extension_name;
            }
            if ($extension->isBuildStatic()) {
                $static_extensions[] = $extension_name;
            }
            if ($extension->isBuildShared()) {
                $shared_extensions[] = $extension_name;
            }
        }

        $sapis = array_values(array_filter([
            $installer->isPackageResolved('php-cli') ? 'cli' : null,
            $installer->isPackageResolved('php-fpm') ? 'fpm' : null,
            $installer->isPackageResolved('php-micro') ? 'micro' : null,
            $installer->isPackageResolved('php-cgi') ? 'cgi' : null,
            $installer->isPackageResolved('php-embed') ? 'embed' : null,
            $installer->isPackageResolved('frankenphp') ? 'frankenphp' : null,
        ]));

        return [
            'version' => static::getPHPVersion(return_null_if_failed: true),
            'thread-safety' => $this->getBuildOption('enable-zts', false) ? 'zts' : 'nts',
            'sapis' => $sapis,
            'extensions' => [
                'all' => $all_extensions,
                'static' => $static_extensions,
                'shared' => $shared_extensions,
            ],
        ];
    }

    #[BeforeStage('php', 'build')]
    public function beforeBuild(PackageBuilder $builder, Package $package): void
    {
        // Process -I option
        $custom_ini = [];
        foreach ($builder->getOption('with-hardcoded-ini', []) as $value) {
            [$source_name, $ini_value] = explode('=', $value, 2);
            $custom_ini[$source_name] = $ini_value;
            logger()->info("Adding hardcoded INI [{$source_name} = {$ini_value}]");
        }
        if (!empty($custom_ini)) {
            ApplicationContext::invoke([SourcePatcher::class, 'patchHardcodedINI'], ['php_source_dir' => $package->getSourceDir(), 'ini' => $custom_ini]);
        }

        // Patch StaticPHP version
        // detect patch (remove this when 8.3 deprecated)
        $file = FileSystem::readFile("{$package->getSourceDir()}/main/main.c");
        if (!str_contains($file, 'StaticPHP.version')) {
            $version = SPC_VERSION;
            logger()->debug('Inserting StaticPHP.version to php-src');
            $file = str_replace('PHP_INI_BEGIN()', "PHP_INI_BEGIN()\n\tPHP_INI_ENTRY(\"StaticPHP.version\",\t\"{$version}\",\tPHP_INI_ALL,\tNULL)", $file);
            FileSystem::writeFile("{$package->getSourceDir()}/main/main.c", $file);
        }

        // clean old modules that may conflict with the new php build
        FileSystem::removeDir(BUILD_MODULES_PATH);
    }

    /**
     * Ensure every resolved extension with an artifact is present in php-src/ext.
     * Extension sources are extracted to the default source dir (source/{name}); the
     * in-tree PHP build requires each extension at php-src/ext/{name} with
     * config.m4/config.w32 directly inside, so link the extension source root into
     * place before buildconf: a symlink on Unix, an NTFS junction on Windows (with a
     * plain copy as fallback), so patches always hit the tree actually compiled.
     *
     * Existing dirs are classified by markers: a link/junction is our own (refreshed
     * when its target differs), a .spc-ext-sync marker is our Windows copy fallback
     * (refreshed), a directory with a configure script is bundled with php-src
     * (e.g. zip, or imap on PHP < 8.4) and left untouched. Directories without a
     * configure script (e.g. the ext/imap/tests leftover in PHP 8.4.27 / 8.5.12)
     * are stubs and get replaced by the extension artifact.
     */
    #[BeforeStage('php', 'build')]
    public function syncExtensionSources(PackageInstaller $installer): void
    {
        foreach ($installer->getResolvedPackages(PhpExtensionPackage::class) as $ext) {
            if ($ext->getArtifact() === null) {
                continue;
            }
            $source_root = $ext->getInTreeSourceRoot();
            if (!is_dir($source_root)) {
                continue;
            }
            $ext_dir = FileSystem::convertPath(SOURCE_PATH . '/php-src/ext/' . $ext->getExtensionName());
            // shared-only extensions are built by phpize in their own source root and are
            // never compiled in-tree, so they do not belong in php-src/ext - unlink them from there
            if (!$ext->isBuildStatic() && !$ext->isBuildWithPhp()) {
                if (FileSystem::isLink($ext_dir)) {
                    logger()->debug("Extension [{$ext->getName()}] is shared-only, unlinking {$ext_dir}.");
                    FileSystem::removeLink($ext_dir);
                } elseif (is_dir($ext_dir) && file_exists("{$ext_dir}/.spc-ext-sync")) {
                    FileSystem::removeDir($ext_dir);
                }
                continue;
            }
            // already in place: bundled with php-src (getBuildDir prefers it for static
            // builds), extracted directly in-tree, or a correct link/junction
            if (realpath($ext_dir) === realpath($source_root)) {
                continue;
            }
            if (FileSystem::isLink($ext_dir)) {
                FileSystem::removeLink($ext_dir);
            } elseif (is_dir($ext_dir)) {
                if (!file_exists("{$ext_dir}/.spc-ext-sync") && $ext->hasConfigureScript($ext_dir)) {
                    // bundled with php-src, keep it
                    logger()->debug("Extension [{$ext->getName()}] keeps bundled source at {$ext_dir}.");
                    continue;
                }
                // stub dir left by php-src for an unbundled extension, or our stale copy
                FileSystem::removeDir($ext_dir);
            }
            if (PHP_OS_FAMILY === 'Windows') {
                logger()->debug("Junctioning extension [{$ext->getName()}] source root to {$ext_dir}...");
                if (!FileSystem::linkDir($source_root, $ext_dir)) {
                    logger()->notice("Cannot junction extension [{$ext->getName()}] source root, falling back to copy.");
                    FileSystem::copyDir($source_root, $ext_dir);
                    FileSystem::writeFile("{$ext_dir}/.spc-ext-sync", $source_root);
                }
            } else {
                logger()->debug("Linking extension [{$ext->getName()}] source root to {$ext_dir}...");
                symlink($source_root, $ext_dir);
            }
        }
    }

    #[BeforeStage('php', 'build')]
    #[PatchDescription('Replace XtOffsetOf (removed in PHP 8.6) with offsetof in extension sources')]
    public function patchExtensionXtOffsetOf(PackageInstaller $installer): bool
    {
        if (self::getPHPVersionID() < 80600) {
            return false;
        }
        foreach ($installer->getResolvedPackages(PhpExtensionPackage::class) as $ext) {
            // extensions bundled with php-src are already 8.6-clean
            if ($ext->getArtifact() === null) {
                continue;
            }
            $build_dir = $ext->getBuildDir();
            if (!is_dir($build_dir)) {
                continue;
            }
            foreach (FileSystem::scanDirFiles($build_dir) ?: [] as $file) {
                if (!in_array(FileSystem::extname($file), ['c', 'cc', 'cpp', 'cxx', 'h', 'hpp'], true)) {
                    continue;
                }
                $content = FileSystem::readFile($file);
                if (!str_contains($content, 'XtOffsetOf')) {
                    continue;
                }
                logger()->debug("Replacing XtOffsetOf with offsetof in {$file}");
                FileSystem::writeFile($file, str_replace('XtOffsetOf', 'offsetof', $content));
            }
        }
        return true;
    }

    /**
     * PHP 8.6 dropped a batch of long-deprecated macros that third-party extensions still use.
     * Append guarded compatibility definitions to a php.h copy so both static extension builds
     * (compiled against the extracted php-src tree) and phpize builds (against buildroot/include)
     * keep compiling until the extensions catch up.
     */
    public static function installRemovedMacroCompatHeader(string $header): void
    {
        if (self::getPHPVersionID() < 80600) {
            return;
        }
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
        logger()->info('Restored macros removed in PHP 8.6 for extension builds');
    }

    #[Stage('postInstall')]
    public function postInstall(TargetPackage $package, PackageInstaller $installer): void
    {
        // Cross builds produce binaries for the target architecture, which cannot execute on
        // the build host: every smoke test below (cli, cgi, micro, embed, frankenphp) would
        // fail with an exec-format error after an otherwise successful build.
        if (SystemTarget::isCrossCompiling()) {
            logger()->notice('Cross-compiling: skipping post-install smoke tests, target binaries cannot run on the build host.');
            return;
        }
        if ($package->getName() === 'frankenphp') {
            if (SystemTarget::getTargetOS() === 'Windows') {
                $package->runStage([$this, 'smokeTestFrankenphpForWindows']);
            } else {
                $package->runStage([$this, 'smokeTestFrankenphpForUnix']);
            }
            return;
        }
        if ($package->getName() !== 'php') {
            return;
        }
        if (SystemTarget::isUnix()) {
            if ($installer->interactive) {
                InteractiveTerm::indicateProgress('Running PHP smoke tests');
            }
            $package->runStage([$this, 'smokeTestForUnix']);
            if ($installer->interactive) {
                InteractiveTerm::finish('PHP smoke tests passed');
            }
        } elseif (SystemTarget::getTargetOS() === 'Windows') {
            if ($installer->interactive) {
                InteractiveTerm::indicateProgress('Running PHP smoke tests');
            }
            $package->runStage([$this, 'smokeTestForWindows']);
            if ($installer->interactive) {
                InteractiveTerm::finish('PHP smoke tests passed');
            }
        }
    }

    private function makeStaticExtensionString(PackageInstaller $installer): string
    {
        $arg = [];
        foreach ($installer->getResolvedPackages() as $package) {
            if ($package->getType() !== 'php-extension' || !$package instanceof PhpExtensionPackage) {
                continue;
            }

            // build-shared=true, build-static=false, build-with-php=true
            if ($package->isBuildShared() && !$package->isBuildStatic() && $package->isBuildWithPhp()) {
                $arg[] = $package->getPhpConfigureArg(SystemTarget::getTargetOS(), true);
            } elseif ($package->isBuildStatic()) {
                $arg[] = $package->getPhpConfigureArg(SystemTarget::getTargetOS(), false);
            }
        }
        $str = implode(' ', $arg);
        logger()->debug("Static extension configure args: {$str}");
        return $str;
    }
}
