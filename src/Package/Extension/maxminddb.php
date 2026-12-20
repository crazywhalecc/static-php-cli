<?php

declare(strict_types=1);

namespace Package\Extension;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;

#[Extension('maxminddb')]
class maxminddb extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-maxminddb')]
    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-maxminddb')]
    #[PatchDescription('Patch maxminddb extension for buildconf to support new source structure')]
    public function patchBeforeBuildconf(): bool
    {
        if (file_exists("{$this->getBuildDir()}/config.m4")) {
            return false;
        }
        // move ext/maxminddb/ext/* to ext/maxminddb/
        $files = FileSystem::scanDirFiles("{$this->getBuildDir()}/ext", false, true);
        foreach ($files as $file) {
            rename("{$this->getBuildDir()}/ext/{$file}", "{$this->getBuildDir()}/{$file}");
        }
        return true;
    }
}
