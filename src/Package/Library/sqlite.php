<?php

declare(strict_types=1);

namespace Package\Library;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Attribute\Package\PatchBeforeBuild;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Runtime\Executor\UnixAutoconfExecutor;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\SharedLibraryUtil;
use StaticPHP\Util\SPCConfigUtil;

#[Library('sqlite')]
class sqlite
{
    #[BuildFor('Darwin')]
    #[BuildFor('Linux')]
    public function buildUnix(LibraryPackage $lib, PackageInstaller $installer): void
    {
        // SQLite's autosetup builds PIC itself and rejects the autoconf flags.
        $executor = UnixAutoconfExecutor::create($lib)
            ->removeConfigureArgs('--with-pic', '--enable-pic');
        if (SharedLibraryUtil::buildsShared($lib)) {
            $executor->addConfigureArgs('--soname=legacy');
        }
        if ($installer->isPackageResolved('icu')) {
            // Record the target C++ runtime for consumers linking static ICU.
            $deps = new SPCConfigUtil()->getPackageDepsConfig($lib->getName(), array_keys($installer->getResolvedPackages()));
            $executor->addConfigureArgs('--with-icu-ldflags=' . escapeshellarg($deps['libs']), '--enable-icu-collations');
        }
        // Let autosetup discover the link dependencies it records for SQLite consumers.
        $executor->configure('--enable-all --enable-fts3 --enable-rbu --enable-column-metadata LIBS=')
            ->make('libsqlite3.a', 'install-lib install-dll install-headers install-pc');
        $lib->patchPkgconfPrefix(['sqlite3.pc']);
    }

    #[PatchBeforeBuild]
    public function patchBeforeBuild(LibraryPackage $lib): void
    {
        spc_skip_if(SystemTarget::getTargetOS() !== 'Windows', 'This patch is only for Windows builds.');
        FileSystem::copy(ROOT_DIR . '/src/globals/extra/Makefile-sqlite', "{$lib->getSourceDir()}\\Makefile");
    }

    #[BuildFor('Windows')]
    public function buildWin(LibraryPackage $lib): void
    {
        cmd()->cd($lib->getSourceDir())
            ->exec("nmake PREFIX={$lib->getBuildRootPath()} install-static");
    }
}
