<?php

declare(strict_types=1);

namespace StaticPHP\Package;

use Package\Target\php;
use StaticPHP\Artifact\ArtifactCache;
use StaticPHP\Config\PackageConfig;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Exception\ValidationException;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Util\FileSystem;

final class FrankenPhpRuntime
{
    private const string STAMP = BUILD_ROOT_PATH . '/.frankenphp-runtime.json';

    private const int FORMAT = 1;

    public static function record(PackageInstaller $installer): void
    {
        $stamp = json_encode(self::snapshot($installer), JSON_THROW_ON_ERROR) . "\n";
        $tmp = tempnam(BUILD_ROOT_PATH, '.frankenphp-runtime-');
        if ($tmp === false) {
            throw new ValidationException('Cannot create FrankenPHP runtime stamp.');
        }
        try {
            if (file_put_contents($tmp, $stamp) !== strlen($stamp) || !rename($tmp, self::STAMP)) {
                throw new ValidationException('Cannot write FrankenPHP runtime stamp.');
            }
        } finally {
            FileSystem::removeFileIfExists($tmp);
        }
    }

    public static function requireStamp(): void
    {
        if (!is_file(self::STAMP)) {
            throw self::invalid('missing or unsupported runtime stamp');
        }
    }

    public static function validate(PackageInstaller $installer): string
    {
        $raw = is_file(self::STAMP) ? file_get_contents(self::STAMP) : false;
        $expected = $raw === false ? null : json_decode($raw, true);
        if (!is_array($expected) || ($expected['format'] ?? null) !== self::FORMAT) {
            throw self::invalid('missing or unsupported runtime stamp');
        }
        $current = self::snapshot($installer);
        foreach ($current as $section => $value) {
            if (($expected[$section] ?? null) !== $value) {
                throw self::invalid("changed {$section}");
            }
        }
        return self::digest($current);
    }

    /** @return array{format:int, platform:string, options:string, packages:string, environment:string, files:string} */
    private static function snapshot(PackageInstaller $installer): array
    {
        $cache = ApplicationContext::get(ArtifactCache::class);
        $phpSource = $cache->getSourceInfo('php-src');
        $phpVersion = php::getPHPVersion(return_null_if_failed: true);
        $frankenphp = $installer->getTargetPackage('frankenphp');
        if (!isset($phpSource['hash']) || $phpVersion === null || $frankenphp === null
            || !is_file($frankenphp->getSourceDir() . '/caddy/go.mod')
            || !is_file(BUILD_LIB_PATH . '/libphp.a') || !is_file(BUILD_INCLUDE_PATH . '/php/main/php.h')) {
            throw self::invalid('PHP source identity, FrankenPHP sources, libphp.a or PHP headers are missing');
        }

        $builder = ApplicationContext::get(PackageBuilder::class);
        $options = array_diff_key($builder->getOptions(), array_flip([
            'prepare-frankenphp-runtime', 'reuse-frankenphp-runtime', 'with-frankenphp-app',
            'no-download', 'dl-ignore-cache',
        ]));
        ksort($options);

        $packages = [];
        foreach ($installer->getResolvedPackages() as $name => $package) {
            $artifact = $package->getArtifact();
            $artifactName = $artifact?->getName();
            $source = $artifactName === null ? null : $cache->getSourceInfo($artifactName);
            $binary = $artifactName === null ? null : $cache->getBinaryInfo($artifactName, $artifact->getBinaryPlatform());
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
        $files = hash_init('sha256');
        self::hashDirectory($files, BUILD_INCLUDE_PATH);
        self::hashDirectory($files, BUILD_LIB_PATH, 'frankenphp');

        return [
            'format' => self::FORMAT,
            'platform' => self::digest([SPC_VERSION, SystemTarget::getCurrentPlatformString(), SystemTarget::getLibcVersion(),
                ToolchainManager::getToolchainClass(), BUILD_LIB_PATH, BUILD_INCLUDE_PATH]),
            'options' => self::digest([$options, $builder->getArgument('extensions'), $phpVersion, $phpSource['hash']]),
            'packages' => self::digest($packages),
            'environment' => self::digest($env),
            'files' => hash_final($files),
        ];
    }

    private static function hashDirectory(\HashContext $hash, string $dir, ?string $exclude = null): void
    {
        $entries = scandir($dir);
        if ($entries === false) {
            throw self::invalid("cannot scan {$dir}");
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $exclude) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_link($path) && is_dir($path)) {
                self::hashDirectory($hash, $path);
                continue;
            }
            $digest = is_file($path) ? hash_file('sha256', $path) : false;
            if ($digest === false) {
                throw self::invalid("unreadable runtime file {$path}");
            }
            hash_update($hash, $path . "\0" . $digest . "\0");
        }
    }

    private static function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function invalid(string $reason): ValidationException
    {
        return new ValidationException("Cannot reuse the FrankenPHP runtime ({$reason}). Run craft --prepare-frankenphp-runtime with a matching configuration and fresh buildroot.");
    }
}
