<?php

declare(strict_types=1);

namespace Package\Extension;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\Package\Validate;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Runtime\Executor\UnixCargoExecutor;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\System\LinuxUtil;

#[Extension('pqcrypto')]
class pqcrypto
{
    #[Validate]
    public function validate(PhpExtensionPackage $package, PackageInstaller $installer): void
    {
        if (!$package->isBuildShared()) {
            return;
        }

        $host_libc = PHP_OS_FAMILY === 'Linux' ? (LinuxUtil::isMuslDist() ? 'musl' : 'glibc') : null;
        if (SystemTarget::isCrossCompiling() || SystemTarget::getLibc() !== $host_libc) {
            throw new WrongUsageException('pqcrypto requires a native build matching the host libc.');
        }
        if (!$installer->isPackageResolved('php-cli')) {
            throw new WrongUsageException('pqcrypto requires PHP CLI for bindgen. Use build:php with --build-cli.');
        }
    }

    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(PhpExtensionPackage $package, PackageBuilder $builder): void
    {
        // ext-php-rs tracks the PHP executable paths but not changes to the ABI at those paths.
        $release_dir = (new UnixCargoExecutor($package))->build([
            'PHP' => BUILD_BIN_PATH . '/php',
            'PHP_CONFIG' => BUILD_BIN_PATH . '/php-config',
            'PHPRC' => '/dev/null',
            'PHP_INI_SCAN_DIR' => '/dev/null',
            'CARGO_PROFILE_RELEASE_STRIP' => 'none',
        ], rebuild_dependency: 'ext-php-rs');

        $module = BUILD_MODULES_PATH . '/pqcrypto.so';
        $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
        $builder->deployBinary("{$release_dir}/libpqcrypto.{$suffix}", $module, false);
        $package->setOutput('Shared extension path', $module);
    }
}
