<?php

declare(strict_types=1);

namespace StaticPHP\Package;

use StaticPHP\Artifact\ArtifactCache;
use StaticPHP\Config\PackageConfig;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Exception\FileSystemException;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Util\FileSystem;

/**
 * PHP builds its SAPIs and extensions together. FrankenPHP consumes the embed
 * library but also depends on the application, so it has a separate stamp.
 */
final class CraftBuildCache
{
    public static function build(TargetPackage $target, PackageInstaller $installer, PackageBuilder $builder): int
    {
        $name = $target->getName();
        $stampPath = BUILD_ROOT_PATH . '/.spc-' . $name . '.stamp';
        $cache = ApplicationContext::get(ArtifactCache::class);
        $source = $cache->getSourceInfo('php-src');
        if (empty($source['hash']) || $builder->getOption('maintainer-skip-build') || $builder->getOption('pack-mode')) {
            FileSystem::removeFileIfExists($stampPath);
            return $builder->buildPackage($target, true);
        }

        $inputs = self::inputs($installer, $builder, $cache, $source['hash']);
        if ($inputs === null) {
            FileSystem::removeFileIfExists($stampPath);
            return $builder->buildPackage($target, true);
        }
        if ($name === 'frankenphp') {
            $runtime = self::nativeFiles($inputs);
            $builder->setArgument('frankenphp-runtime-key', $runtime);
            $app = trim((string) $target->getBuildOption('with-frankenphp-app'), "\"'");
            $hash = hash_init('sha256');
            hash_update($hash, $runtime . "\0" . getenv('FRANKENPHP_VERSION'));
            if ($app !== '') {
                if (!is_dir($app)) {
                    // Let the regular build report the invalid option.
                    return $builder->buildPackage($target, true);
                }
                self::hashDirectory($hash, $app);
            }
            $inputs = hash_final($hash);
        }

        $stamp = self::stamp($target, $stampPath, $inputs);
        if ($stamp->matches()) {
            logger()->notice("Reusing unchanged {$name} build.");
            return SPC_STATUS_ALREADY_BUILT;
        }

        // A failed rebuild must never make a partially updated tree reusable.
        FileSystem::removeFileIfExists($stampPath);
        $status = $builder->buildPackage($target, true);
        self::stamp($target, $stampPath, $inputs)->write();
        return $status;
    }

    private static function stamp(TargetPackage $target, string $path, string $inputs): InstallStamp
    {
        if ($target->getName() === 'php') {
            return new InstallStamp($path, self::nativeFiles($inputs));
        }
        $hash = hash_init('sha256');
        hash_update($hash, $inputs);
        foreach ($target->getInstallFiles() as $file) {
            self::hashFile($hash, $file);
        }
        return new InstallStamp($path, hash_final($hash));
    }

    private static function nativeFiles(string $inputs): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, $inputs);
        foreach ([BUILD_BIN_PATH, BUILD_INCLUDE_PATH, BUILD_LIB_PATH, BUILD_MODULES_PATH] as $path) {
            if (is_dir($path)) {
                self::hashDirectory($hash, $path, true);
            }
        }
        return hash_final($hash);
    }

    private static function inputs(PackageInstaller $installer, PackageBuilder $builder, ArtifactCache $cache, string $phpHash): ?string
    {
        $options = $builder->getOptions();
        unset($options['with-frankenphp-app']);
        ksort($options);
        $packages = [];
        foreach ($installer->getResolvedPackages() as $name => $package) {
            $artifact = $package->getArtifact();
            $artifactName = $artifact?->getName();
            $source = $artifactName === null ? null : $cache->getSourceInfo($artifactName);
            $binary = $artifactName === null ? null : $cache->getBinaryInfo($artifactName, $artifact->getBinaryPlatform());
            // Local artifacts have no content hash. Never infer freshness from the path alone.
            if (($source['cache_type'] ?? null) === 'local' || ($binary['cache_type'] ?? null) === 'local') {
                return null;
            }
            $packages[$name] = [
                PackageConfig::get($name),
                $artifact?->getDownloadConfig('source'),
                $artifact?->getBinaryDownloadConfig(),
                $source['hash'] ?? null,
                $binary['hash'] ?? null,
            ];
        }

        $env = [];
        foreach (getenv() as $name => $value) {
            if (str_starts_with($name, 'SPC_CMD_') || str_starts_with($name, 'SPC_DEFAULT_')
                || in_array($name, ['CC', 'CXX', 'CPP', 'LD', 'AR', 'AS', 'RANLIB', 'NM', 'CFLAGS', 'CXXFLAGS',
                    'CPPFLAGS', 'LDFLAGS', 'LIBS', 'PKG_CONFIG_PATH', 'PKG_CONFIG_LIBDIR', 'PKG_CONFIG_SYSROOT_DIR',
                    'SPC_TARGET', 'SPC_LIBC', 'SPC_MUSL_DYNAMIC', 'SPC_USE_LLVM', 'SPC_COMPILER_EXTRA', 'SPC_EXTRA_PHP_VARS', 'SPC_MICRO_PATCHES', 'PHP_BUILD_COMPILER', 'GOROOT', 'PKG_CONFIG', 'GOOS', 'GOARCH', 'GOFLAGS'], true)) {
                $env[$name] = $value;
            }
        }
        ksort($env);
        return hash('sha256', json_encode([
            SPC_VERSION, SystemTarget::getCurrentPlatformString(), SystemTarget::getLibcVersion(),
            ToolchainManager::getToolchainClass(), $options, $builder->getArgument('extensions'),
            $phpHash, $packages, $env, $builder->getArgument('craft-env'),
        ], JSON_THROW_ON_ERROR));
    }

    private static function hashDirectory(\HashContext $hash, string $dir, bool $native = false): void
    {
        hash_update($hash, $dir . "\0");
        $entries = iterator_to_array(new \FilesystemIterator($dir));
        ksort($entries);
        foreach ($entries as $entry) {
            if ($native && in_array($entry->getFilename(), ['frankenphp', 'frankenphp.exe'], true)) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                self::hashDirectory($hash, $entry->getPathname());
            } else {
                self::hashFile($hash, $entry->getPathname());
            }
        }
    }

    private static function hashFile(\HashContext $hash, string $file): void
    {
        if (!is_file($file) && !is_link($file)) {
            hash_update($hash, "missing\0" . $file . "\0");
            return;
        }
        $digest = is_link($file) ? readlink($file) : hash_file('sha256', $file);
        if ($digest === false) {
            throw new FileSystemException("Cannot fingerprint {$file}");
        }
        hash_update($hash, $file . "\0" . filetype($file) . "\0" . $digest . "\0");
    }
}
