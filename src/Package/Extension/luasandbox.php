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

#[Extension('luasandbox')]
class luasandbox extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-luasandbox')]
    #[PatchDescription('Fix luasandbox config.m4 for in-tree static builds: replace relative m4/pkg.m4 include and remove unused PHP_ADD_MAKEFILE_FRAGMENT')]
    public function patchBeforeBuildconf(PackageInstaller $installer): void
    {
        $ext_dir = $installer->getTargetPackage('php')->getSourceDir() . '/ext/luasandbox';
        $m4 = "{$ext_dir}/config.m4";
        if (file_exists($m4)) {
            FileSystem::replaceFileStr($m4, 'm4_include([m4/pkg.m4])', 'm4_sinclude([ext/luasandbox/m4/pkg.m4])');
            FileSystem::replaceFileStr($m4, 'PHP_ADD_MAKEFILE_FRAGMENT', '');
        }
    }
}
