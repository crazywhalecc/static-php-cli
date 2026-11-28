<?php

declare(strict_types=1);

namespace StaticPHP\Util;

use StaticPHP\Exception\ExecutionException;

/**
 * Utility class for pkg-config operations
 *
 * This class provides methods to interact with pkg-config to get
 * compilation flags and library information for building extensions.
 */
class PkgConfigUtil
{
    /**
     * Find the pkg-config executable which is compatible with static builds.
     *
     * @return null|string Path to pkg-config executable, or null if not found
     */
    public static function findPkgConfig(): ?string
    {
        // Find pkg-config executable
        $find_list = [
            PKG_ROOT_PATH . '/bin/pkg-config',
            BUILD_BIN_PATH . '/pkg-config',
        ];
        $found = null;
        foreach ($find_list as $file) {
            $exists = file_exists($file);
            $executable = is_executable($file);
            if (!$exists) {
                continue;
            }
            if (!$executable && chmod($file, 0755) || $executable) {
                $found = $file;
                break;
            }
        }
        return $found;
    }

    /**
     * Returns the version of a module.
     * This method uses `pkg-config --modversion` to get the version of the specified module.
     *
     * @param  string $pkg_config_str .pc file str, accepts multiple files
     * @return string version string, e.g. "1.2.3"
     */
    public static function getModuleVersion(string $pkg_config_str): string
    {
        $result = self::execWithResult("pkg-config --modversion {$pkg_config_str}");
        return trim($result);
    }

    /**
     * Get CFLAGS from pkg-config
     *
     * Returns full --cflags output (not --cflags-only-other) because:
     * 1. Libraries like ImageMagick and libxml2 install headers into include
     *    subdirectories whose -I paths are dropped by --cflags-only-other.
     * 2. Extensions that can only be linked dynamically (glfw, webview, ...)
     *    intentionally resolve system .pc files via a user-set PKG_CONFIG_PATH;
     *    their -I paths are required. pkg-config itself already filters -I/usr/include,
     *    so only genuinely needed subdirectory includes appear here.
     * The reason we return the string is we cannot use array_unique() on cflags,
     * some cflags may contains spaces.
     *
     * @param  string $pkg_config_str .pc file string, accepts multiple files
     * @return string CFLAGS string, e.g. "-I/path/to/include -Wno-implicit-int-float-conversion ..."
     */
    public static function getCflags(string $pkg_config_str): string
    {
        $result = self::execWithResult("pkg-config --static --cflags {$pkg_config_str}");
        return trim($result);
    }

    /**
     * Get library flags from pkg-config
     *
     * Returns --libs-only-l and --libs-only-other output.
     * The reason we return the array is to avoid duplicate lib defines.
     *
     * @param  string $pkg_config_str .pc file string, accepts multiple files
     * @return array  Unique libs array, e.g. [-lz, -lxml, ...]
     */
    public static function getLibsArray(string $pkg_config_str): array
    {
        [$libs, $other_flags] = self::getLinkerFlags($pkg_config_str);
        // Convert archive paths to -l flags.
        foreach ($other_flags as $item) {
            if (str_starts_with($item, '-L')) {
                $libs[] = $item;
                continue;
            }
            // if item ends with .a, convert it to -lxxx
            if (str_ends_with($item, '.a') && (str_starts_with($item, 'lib') || str_starts_with($item, BUILD_LIB_PATH))) {
                $name = pathinfo($item, PATHINFO_BASENAME);
                $name = substr($name, 3, -2); // remove 'lib' prefix and '.a' suffix
                $shortlib = "-l{$name}";
                if (!in_array($shortlib, $libs)) {
                    $libs[] = $shortlib;
                }
            } elseif (!in_array($item, $libs)) {
                $libs[] = $item;
            }
        }

        // enhancement for linker
        return array_reverse(array_unique(array_reverse($libs)));
    }

    /** @return array{list<string>, list<string>} */
    private static function getLinkerFlags(string $pkg_config_str): array
    {
        if (preg_match('/^[a-zA-Z0-9_+.][-a-zA-Z0-9_+.]*+(?: +[a-zA-Z0-9_+.][-a-zA-Z0-9_+.]*+)*$/D', $pkg_config_str)) {
            $cmd = "pkg-config --static --libs-only-l --libs-only-other {$pkg_config_str}";
            try {
                $combined = trim(self::execWithResult($cmd));
                $libs = [];
                $other = [];
                // Options with values, escaping, or unusual syntax use the original queries.
                foreach (explode(' ', $combined) as $flag) {
                    if (preg_match('/^-l[:a-zA-Z0-9_+.-]+$/D', $flag)) {
                        $libs[] = $flag;
                    } elseif (preg_match('/^(?:-pthread|-Wl,[-a-zA-Z0-9_+.,=]+)$/D', $flag)) {
                        $other[] = $flag;
                    } else {
                        $libs = $other = [];
                        break;
                    }
                }
                if ($combined === '' || $libs !== [] || $other !== []) {
                    return [$libs ?: [''], $other ?: ['']];
                }
            } catch (ExecutionException) {
                // Fall back to separate queries and their original error handling.
            }
        }

        return [
            explode(' ', trim(self::execWithResult("pkg-config --static --libs-only-l {$pkg_config_str}"))),
            explode(' ', trim(self::execWithResult("pkg-config --static --libs-only-other {$pkg_config_str}"))),
        ];
    }

    /**
     * Execute pkg-config command and return result
     *
     * @param  string $cmd The pkg-config command to execute
     * @return string The command output
     */
    private static function execWithResult(string $cmd): string
    {
        f_exec($cmd, $output, $result_code);
        if ($result_code !== 0) {
            throw new ExecutionException($cmd, "pkg-config command failed with code: {$result_code}");
        }
        return implode("\n", $output);
    }
}
