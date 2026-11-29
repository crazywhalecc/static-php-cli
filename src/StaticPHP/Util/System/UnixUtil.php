<?php

declare(strict_types=1);

namespace StaticPHP\Util\System;

use StaticPHP\Exception\ExecutionException;
use StaticPHP\Exception\SPCInternalException;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Toolchain\ToolchainManager;
use StaticPHP\Toolchain\ZigToolchain;

abstract class UnixUtil
{
    /**
     * Write the archive's export list and, on Linux, the linker script used by Zig.
     *
     * @param string $lib_file Static library file path (e.g. /path/to/libxxx.a)
     */
    public static function exportDynamicSymbols(string $lib_file): void
    {
        // check
        if (!is_file($lib_file)) {
            throw new WrongUsageException("The lib archive file {$lib_file} does not exist, please build it first.");
        }
        // shell out
        $cmd = 'nm -g --defined-only -P ' . escapeshellarg($lib_file);
        $result = shell()->execWithResult($cmd);
        if ($result[0] !== 0) {
            throw new ExecutionException($cmd, 'Failed to get defined symbols from ' . $lib_file);
        }
        // parse shell output and filter
        $defined = [];
        foreach ($result[1] as $line) {
            $line = trim($line);
            // POSIX nm prints "name type value [size]"; LLVM uses dashes for bitcode addresses.
            if (!preg_match('/^(.+?)\s+\S\s+[[:xdigit:]-]+(?:\s+[[:xdigit:]]+)?$/', $line, $match)) {
                continue;
            }
            $name = preg_replace('/@.*$/', '', $match[1]);
            if (!empty($name)) {
                $defined[] = $name;
            }
        }
        $defined = array_unique($defined);
        sort($defined);
        // export
        if (SystemTarget::getTargetOS() === 'Linux') {
            $symbols = implode("\n", array_map(fn ($name) => '  "' . addcslashes($name, '"\\') . '";', $defined));
            file_put_contents("{$lib_file}.dynsym", "{\n{$symbols}\n};\n");
            // zig cc forwards -T to ELF LLD for executables, but only forwards --version-script for shared libraries.
            $globals = $symbols === '' ? '' : "global:\n{$symbols}\n";
            file_put_contents("{$lib_file}.dynsym.ld", "VERSION { {\n{$globals}local: *;\n}; }\n");
        } else {
            file_put_contents("{$lib_file}.dynsym", implode("\n", $defined) . "\n");
        }
    }

    /**
     * Get linker flag to export dynamic symbols from a static library.
     *
     * @param  string      $lib_file Static library file path (e.g. /path/to/libxxx.a)
     * @return null|string Linker flag to export dynamic symbols, null if no .dynsym file found
     */
    public static function getDynamicExportedSymbols(string $lib_file): ?string
    {
        $target_os = SystemTarget::getTargetOS();
        $zig = ToolchainManager::getToolchainClass() === ZigToolchain::class;
        $linux_zig = $target_os === 'Linux' && $zig;
        $symbol_file = $linux_zig ? "{$lib_file}.dynsym.ld" : "{$lib_file}.dynsym";
        if (!is_file($symbol_file)) {
            self::exportDynamicSymbols($lib_file);
        }
        if (!is_file($symbol_file)) {
            throw new SPCInternalException("The symbol file {$symbol_file} does not exist, please check if nm command is available.");
        }
        if ($linux_zig) {
            return "-Wl,--export-dynamic,-T,{$symbol_file}";
        }
        if ($target_os === 'Darwin' || $zig) {
            return "-Wl,-exported_symbols_list,{$symbol_file}";
        }
        return "-Wl,--dynamic-list={$symbol_file}";
    }

    /**
     * Find a command in given paths or system PATH.
     * If $name is an absolute path, check if it exists.
     *
     * @param  string      $name  Command name or absolute path
     * @param  array       $paths Paths to search, if empty, use system PATH
     * @return null|string Absolute path of the command if found, null otherwise
     */
    public static function findCommand(string $name, array $paths = []): ?string
    {
        if (!$paths) {
            $paths = explode(PATH_SEPARATOR, getenv('PATH'));
        }
        if (str_starts_with($name, '/')) {
            return file_exists($name) ? $name : null;
        }
        foreach ($paths as $path) {
            if (file_exists($path . DIRECTORY_SEPARATOR . $name)) {
                return $path . DIRECTORY_SEPARATOR . $name;
            }
        }
        return null;
    }

    /**
     * Make environment variable string for shell command.
     *
     * @param  array  $vars Variables, like: ["CFLAGS" => "-Ixxx"]
     * @return string like: CFLAGS="-Ixxx"
     */
    public static function makeEnvVarString(array $vars): string
    {
        $str = '';
        foreach ($vars as $key => $value) {
            if ($str !== '') {
                $str .= ' ';
            }
            $str .= $key . '=' . escapeshellarg($value);
        }
        return $str;
    }
}
