<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Package;

use Package\Target\php;
use PHPUnit\Framework\TestCase;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class MicroUpxPatchTest extends TestCase
{
    public function testPatchKeepsPrefixAndDoesNotExtendShortBinary(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Exercises the Unix micro patcher.');
        }
        $dir = sys_get_temp_dir() . '/spc-micro-upx-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $previousPath = getenv('PATH');
        $readelf = $dir . '/readelf';
        $binary = $dir . '/micro.sfx';
        file_put_contents($readelf, "#!/bin/sh\nprintf '%s\\n' 'LOAD 0x00 0x00 0x00 0x01' 'LOAD 0x00 0x00 0x00 0x04'\n");
        chmod($readelf, 0755);
        putenv('PATH=' . $dir . PATH_SEPARATOR . $previousPath);
        try {
            $patch = new \ReflectionMethod(php::class, 'patchMicroUpxPackedBinary');
            file_put_contents($binary, 'abcdef');
            chmod($binary, 0755);

            $patch->invoke(null, $binary);
            $this->assertSame('abcd', file_get_contents($binary));
            $this->assertTrue(is_executable($binary));

            file_put_contents($binary, 'ab');
            $patch->invoke(null, $binary);
            $this->assertSame('ab', file_get_contents($binary));
        } finally {
            putenv($previousPath === false ? 'PATH' : 'PATH=' . $previousPath);
            FileSystem::removeDir($dir);
        }
    }
}
