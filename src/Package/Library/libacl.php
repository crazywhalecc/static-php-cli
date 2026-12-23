<?php

declare(strict_types=1);

namespace Package\Library;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Runtime\Executor\UnixAutoconfExecutor;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\SharedLibraryUtil;

#[Library('libacl')]
class libacl
{
    #[BeforeStage('php', [php::class, 'makeForUnix'], 'libacl')]
    #[PatchDescription('Keep shared ACL linkage local to FPM and avoid duplicate static linkage')]
    public function patchBeforeMakePhpUnix(PackageInstaller $installer): void
    {
        if (!$installer->isPackageResolved('php-fpm')) {
            return;
        }
        $file_path = $installer->getPackage('php')->getSourceDir() . '/Makefile';
        $file_content = FileSystem::readFile($file_path);
        if (SharedLibraryUtil::enabled()) {
            // PHP 8.2/8.3 put -lacl in EXTRA_LIBS, which SPC overrides. Newer PHP
            // already sets FPM_EXTRA_LIBS. Keep other FPM libraries in either case.
            if (!preg_match('/^FPM_EXTRA_LIBS\h*\+?=.*\s-lacl(?:\s|$)/m', $file_content)) {
                FileSystem::writeFile($file_path, "\nFPM_EXTRA_LIBS += -lacl\n", FILE_APPEND);
            }
            return;
        }
        if (!preg_match('/FPM_EXTRA_LIBS =(.*)-lacl/', $file_content)) {
            return;
        }
        FileSystem::replaceFileRegex($file_path, '/FPM_EXTRA_LIBS =(.*)-lacl ?(.*)/', 'FPM_EXTRA_LIBS =$1$2');
    }

    #[BuildFor('Darwin')]
    #[BuildFor('Linux')]
    public function buildUnix(LibraryPackage $lib): void
    {
        UnixAutoconfExecutor::create($lib)
            ->exec('libtoolize --force --copy')
            ->exec('./autogen.sh || autoreconf -if')
            ->configure('--disable-nls', '--disable-tests')
            ->make('install-acl_h install-libacl_h install-data install-libLTLIBRARIES install-pkgincludeHEADERS install-sysincludeHEADERS install-pkgconfDATA', with_install: false);
        $lib->patchPkgconfPrefix(['libacl.pc'], PKGCONF_PATCH_PREFIX);
    }
}
