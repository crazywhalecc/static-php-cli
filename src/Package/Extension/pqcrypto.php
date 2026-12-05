<?php

declare(strict_types=1);

namespace Package\Extension;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\Package\Validate;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Runtime\Executor\UnixExtPhpRsExecutor;

#[Extension('pqcrypto')]
class pqcrypto extends PhpExtensionPackage
{
    #[Validate]
    public function validateBuild(): void
    {
        (new UnixExtPhpRsExecutor($this))->validate();
    }

    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-pqcrypto')]
    public function prepareStaticGlue(): void
    {
        if ($this->isBuildStatic()) {
            (new UnixExtPhpRsExecutor($this))->prepareGlue();
        }
    }

    #[BeforeStage('php', [php::class, 'configureForUnix'], 'ext-pqcrypto')]
    public function buildStatic(php $package): void
    {
        if ($this->isBuildStatic()) {
            (new UnixExtPhpRsExecutor($this))->buildStatic($package);
        }
    }

    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(): void
    {
        (new UnixExtPhpRsExecutor($this))->buildShared();
    }
}
