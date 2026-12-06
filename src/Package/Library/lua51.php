<?php

declare(strict_types=1);

namespace Package\Library;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Util\FileSystem;

#[Library('lua51')]
class lua51
{
    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(LibraryPackage $lib, PackageBuilder $builder): void
    {
        $src = $lib->getSourceDir() . '/src';
        $cc = getenv('SPC_DEFAULT_CC') ?: (getenv('CC') ?: 'cc');
        $ar = getenv('SPC_DEFAULT_AR') ?: (getenv('AR') ?: 'ar');
        $ranlib = getenv('SPC_DEFAULT_RANLIB') ?: (getenv('RANLIB') ?: 'ranlib');
        $cflags = trim((string) getenv('SPC_DEFAULT_CFLAGS') . ' -fPIC -DLUA_USE_POSIX');

        shell()->cd($src)
            ->initializeEnv($lib)
            ->exec('make clean')
            ->exec("make -j{$builder->concurrency} CC=" . escapeshellarg($cc)
                . ' AR=' . escapeshellarg("{$ar} rcu")
                . ' RANLIB=' . escapeshellarg($ranlib)
                . ' MYCFLAGS=' . escapeshellarg($cflags)
                . ' liblua.a');

        $inc = $lib->getIncludeDir() . '/lua5.1';
        FileSystem::createDir($inc);
        foreach (['lua.h', 'luaconf.h', 'lualib.h', 'lauxlib.h'] as $h) {
            FileSystem::copy("{$src}/{$h}", "{$inc}/{$h}");
        }
        if (file_exists("{$lib->getSourceDir()}/etc/lua.hpp")) {
            FileSystem::copy("{$lib->getSourceDir()}/etc/lua.hpp", "{$inc}/lua.hpp");
        }
        FileSystem::copy("{$src}/liblua.a", $lib->getLibDir() . '/liblua5.1.a');

        $version = '5.1.5';
        $lua_h = file_get_contents("{$src}/lua.h");
        if (is_string($lua_h) && preg_match('/#define\s+LUA_RELEASE\s+"Lua\s+([^"]+)"/', $lua_h, $m) === 1) {
            $version = $m[1];
        }

        $pc_dir = $lib->getLibDir() . '/pkgconfig';
        FileSystem::createDir($pc_dir);
        $prefix = $lib->getBuildRootPath();
        $pc = <<<PC
prefix={$prefix}
exec_prefix=\${prefix}
libdir=\${exec_prefix}/lib
includedir=\${prefix}/include/lua5.1

Name: Lua
Description: An Extensible Extension Language
Version: {$version}
Libs: -L\${libdir} -llua5.1 -lm
Cflags: -I\${includedir}
PC;
        FileSystem::writeFile("{$pc_dir}/lua5.1.pc", $pc . "\n");
    }
}
