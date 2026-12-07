<?php

declare(strict_types=1);

namespace Package\Extension;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;

#[Extension('wikidiff2')]
class wikidiff2 extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-wikidiff2')]
    #[PatchDescription('Copy src/php_wikidiff2.h to extension root so php-src build/genif.sh finds phpext_wikidiff2_ptr')]
    public function copyHeaderForStaticBuild(PackageInstaller $installer): bool
    {
        $ext_dir = $installer->getTargetPackage('php')->getSourceDir() . '/ext/wikidiff2';
        $src_h = "{$ext_dir}/src/php_wikidiff2.h";
        $dst_h = "{$ext_dir}/php_wikidiff2.h";
        if (file_exists($src_h)) {
            FileSystem::copy($src_h, $dst_h);
            return true;
        }
        return false;
    }
}
