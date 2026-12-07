<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use PHPUnit\Framework\TestCase;
use StaticPHP\Config\PackageConfig;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;

/**
 * @internal
 */
class PackageInstallerTest extends TestCase
{
    private mixed $savedConfig;

    protected function setUp(): void
    {
        parent::setUp();
        // other tests replace the loaded package configs, so load the built-in ones again
        $this->savedConfig = new \ReflectionProperty(PackageConfig::class, 'package_configs')->getValue();
        foreach (['ext', 'lib', 'target', 'tool'] as $dir) {
            PackageConfig::loadFromDir(ROOT_DIR . "/config/pkg/{$dir}", 'core');
        }
        ApplicationContext::reset();
        ApplicationContext::initialize();
    }

    protected function tearDown(): void
    {
        new \ReflectionProperty(PackageConfig::class, 'package_configs')->setValue(null, $this->savedConfig);
        ApplicationContext::reset();
        parent::tearDown();
    }

    /**
     * `with-upx-pack` adds the upx tool as an install package while php is being resolved.
     * It must be ordered before php, otherwise php is built and packed before upx exists.
     */
    public function testUpxToolIsInstalledBeforePhpWhenUpxPackIsEnabled(): void
    {
        $installer = new PackageInstaller(['build-cli' => true, 'with-upx-pack' => true, 'no-tracker' => true], false);
        ApplicationContext::get(PackageBuilder::class)->setArgument('extensions', '');
        $installer->addBuildPackage('php');

        new \ReflectionMethod($installer, 'resolvePackages')->invoke($installer);

        $order = array_keys($installer->getResolvedPackages());
        $this->assertContains('upx', $order);
        $this->assertLessThan(array_search('php', $order, true), array_search('upx', $order, true));
    }
}
