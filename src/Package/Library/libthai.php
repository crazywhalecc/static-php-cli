<?php

declare(strict_types=1);

namespace Package\Library;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Runtime\Executor\UnixAutoconfExecutor;

#[Library('libthai')]
class libthai
{
    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function buildUnix(LibraryPackage $lib): void
    {
        // Override dictdatadir only at build time so the static binary falls
        // back to /usr/share/libthai/thbrk.tri without `make install` touching /usr/share.
        UnixAutoconfExecutor::create($lib)
            ->addConfigureArgs('--disable-doxygen-doc', '--disable-dict')
            ->configure()
            ->make('dictdatadir=/usr/share/libthai');
    }
}
