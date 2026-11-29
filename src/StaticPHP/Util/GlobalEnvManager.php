<?php

declare(strict_types=1);

namespace StaticPHP\Util;

use StaticPHP\Exception\EnvironmentException;
use StaticPHP\Exception\SPCInternalException;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\GccNativeToolchain;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Util\System\LinuxUtil;
use StaticPHP\Util\System\MacOSUtil;

/**
 * Environment variable manager
 */
class GlobalEnvManager
{
    private static array $env_cache = [];

    private static bool $ccache_enabled = false;

    private static bool $initialized = false;

    public static function getInitializedEnv(): array
    {
        return self::$env_cache;
    }

    /**
     * Initialize the environment variables.
     */
    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        // Check pre-defined env vars exists
        if (getenv('BUILD_ROOT_PATH') === false) {
            throw new SPCInternalException('You must include src/globals/internal-env.php before using GlobalEnvManager');
        }

        // Define env vars for unix
        if (SystemTarget::isUnix()) {
            self::addPathIfNotExists(BUILD_BIN_PATH);
            self::addPathIfNotExists(PKG_ROOT_PATH . '/bin');
            $pkgConfigPath = getenv('PKG_CONFIG_PATH');
            if ($pkgConfigPath !== false) {
                self::putenv('PKG_CONFIG_PATH=' . BUILD_LIB_PATH . "/pkgconfig:{$pkgConfigPath}");
            } else {
                self::putenv('PKG_CONFIG_PATH=' . BUILD_LIB_PATH . '/pkgconfig');
            }
        }

        $ini = self::readIniFile();

        $default_put_list = [];
        foreach ($ini['global'] as $k => $v) {
            if (getenv($k) === false) {
                $default_put_list[$k] = $v;
                self::putenv("{$k}={$v}");
            }
        }
        $os_ini = match (PHP_OS_FAMILY) {
            'Windows' => $ini['windows'] ?? [],
            'Darwin' => $ini['macos'] ?? [],
            'Linux' => $ini['linux'] ?? [],
            'BSD' => $ini['freebsd'] ?? [],
            default => [],
        };
        foreach ($os_ini as $k => $v) {
            if (getenv($k) === false) {
                $default_put_list[$k] = $v;
                self::putenv("{$k}={$v}");
            }
        }

        self::applyProxy();

        ToolchainManager::initToolchain();

        // apply second time
        $ini2 = self::readIniFile();

        foreach ($ini2['global'] as $k => $v) {
            if (isset($default_put_list[$k]) && $default_put_list[$k] !== $v) {
                self::putenv("{$k}={$v}");
            }
        }
        $os_ini2 = match (PHP_OS_FAMILY) {
            'Windows' => $ini2['windows'] ?? [],
            'Darwin' => $ini2['macos'] ?? [],
            'Linux' => $ini2['linux'] ?? [],
            'BSD' => $ini2['freebsd'] ?? [],
            default => [],
        };
        foreach ($os_ini2 as $k => $v) {
            if (isset($default_put_list[$k]) && $default_put_list[$k] !== $v) {
                self::putenv("{$k}={$v}");
            }
        }
        self::$initialized = true;
    }

    public static function putenv(string $val): void
    {
        f_putenv($val);
        self::$env_cache[] = $val;
    }

    public static function addPathIfNotExists(string $path): void
    {
        if (SystemTarget::isUnix() && !str_contains(getenv('PATH'), $path)) {
            self::putenv("PATH={$path}:" . getenv('PATH'));
        } elseif (SystemTarget::getTargetOS() === 'Windows' && !str_contains(getenv('PATH'), $path)) {
            self::putenv("PATH={$path};" . getenv('PATH'));
        }
    }

    public static function appendEnv(string $key, string $value): void
    {
        $existing = getenv($key);
        if ($existing !== false && $existing !== '') {
            $separator = SystemTarget::isUnix() ? ':' : ';';
            self::putenv("{$key}={$value}{$separator}{$existing}");
        } else {
            self::putenv("{$key}={$value}");
        }
    }

    /**
     * Initialize the toolchain after the environment variables are set.
     * The toolchain or environment availability check is done here.
     */
    public static function afterInit(): void
    {
        if (!self::$ccache_enabled && filter_var(getenv('SPC_CCACHE'), FILTER_VALIDATE_BOOLEAN)) {
            self::enableCcache();
        }
        if (!filter_var(getenv('SPC_SKIP_TOOLCHAIN_CHECK'), FILTER_VALIDATE_BOOL)) {
            ToolchainManager::afterInitToolchain();
        }
        // test bison
        if (PHP_OS_FAMILY === 'Darwin') {
            if ($bison = MacOSUtil::findCommand('bison', ['/opt/homebrew/opt/bison/bin', '/usr/local/opt/bison/bin', '/opt/local/bin/bison'])) {
                self::putenv("BISON={$bison}");
            }
            if ($yacc = MacOSUtil::findCommand('yacc', ['/opt/homebrew/opt/bison/bin', '/usr/local/opt/bison/bin', '/opt/local/bin/yacc'])) {
                self::putenv("YACC={$yacc}");
            }
        }
    }

    private static function enableCcache(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || ToolchainManager::getToolchainClass() !== GccNativeToolchain::class
            || getenv('CC') !== 'gcc' || getenv('CXX') !== 'g++') {
            throw new WrongUsageException('SPC_CCACHE requires the native Linux GCC toolchain with CC=gcc and CXX=g++.');
        }

        $ccache = LinuxUtil::findCommand('ccache');
        $executable = $ccache === null ? false : realpath($ccache);
        if ($executable === false || !is_executable($executable)) {
            throw new EnvironmentException('SPC_CCACHE is enabled, but ccache was not found on PATH. Install ccache first.');
        }

        $wrappers = sys_get_temp_dir() . '/spc-ccache-' . bin2hex(random_bytes(16));
        if (!mkdir($wrappers, 0700)) {
            throw new EnvironmentException('Could not create the ccache wrapper directory.');
        }
        register_shutdown_function(static fn () => FileSystem::removeDir($wrappers));
        // Use ccache's compiler-name mode. Build scripts still receive gcc/g++ as single executable names.
        if (!symlink($executable, $wrappers . '/gcc') || !symlink($executable, $wrappers . '/g++')) {
            throw new EnvironmentException('Could not create the ccache compiler wrappers.');
        }
        self::putenv("PATH={$wrappers}:" . getenv('PATH'));
        self::$ccache_enabled = true;
    }

    /**
     * Apply the proxy settings from the environment variable `SPC_PROXY` to the appropriate environment variables for different tools (curl, git, Go toolchain).
     */
    private static function applyProxy(): void
    {
        $proxy = trim(getenv('SPC_PROXY') ?: '');
        if ($proxy === '') {
            return;
        }

        foreach (['ALL_PROXY', 'all_proxy'] as $name) {
            self::putenv("{$name}={$proxy}");
        }

        // apply go proxy
        $goproxy = preg_replace('#^socks5h://#i', 'socks5://', $proxy);
        foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'] as $name) {
            self::putenv("{$name}={$goproxy}");
        }

        spc_add_log_filter($proxy);
        spc_add_log_filter($goproxy);

        logger()->debug('Detected SPC_PROXY, applied to ALL_PROXY, all_proxy, HTTP_PROXY, HTTPS_PROXY, http_proxy, https_proxy');
    }

    private static function readIniFile(): array
    {
        // Init env.ini file, read order:
        //      WORKING_DIR/config/env.ini
        //      ROOT_DIR/config/env.ini
        $ini_files = [
            WORKING_DIR . '/config/env.ini',
            ROOT_DIR . '/config/env.ini',
        ];
        $ini_custom = [
            WORKING_DIR . '/config/env.custom.ini',
            ROOT_DIR . '/config/env.custom.ini',
        ];
        $ini = null;
        foreach ($ini_files as $ini_file) {
            if (file_exists($ini_file)) {
                $ini = parse_ini_file($ini_file, true);
                break;
            }
        }
        if ($ini === null) {
            throw new WrongUsageException('env.ini not found');
        }
        if ($ini === false || !isset($ini['global'])) {
            throw new WrongUsageException('Failed to parse ' . $ini_file);
        }
        // apply custom env
        foreach ($ini_custom as $ini_file) {
            if (file_exists($ini_file)) {
                $ini_custom = parse_ini_file($ini_file, true);
                if ($ini_custom !== false) {
                    $ini['global'] = array_merge($ini['global'], $ini_custom['global'] ?? []);
                    match (PHP_OS_FAMILY) {
                        'Windows' => $ini['windows'] = array_merge($ini['windows'], $ini_custom['windows'] ?? []),
                        'Darwin' => $ini['macos'] = array_merge($ini['macos'], $ini_custom['macos'] ?? []),
                        'Linux' => $ini['linux'] = array_merge($ini['linux'], $ini_custom['linux'] ?? []),
                        'BSD' => $ini['freebsd'] = array_merge($ini['freebsd'], $ini_custom['freebsd'] ?? []),
                        default => null,
                    };
                }
                break;
            }
        }
        return $ini;
    }
}
