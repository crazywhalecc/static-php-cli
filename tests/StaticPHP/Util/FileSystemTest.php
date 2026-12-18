<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Util;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class FileSystemTest extends TestCase
{
    public function testIsRelativePath(): void
    {
        $this->assertTrue(FileSystem::isRelativePath('LICENSE'));
        $this->assertTrue(FileSystem::isRelativePath('docs/LICENSE.txt'));
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->assertFalse(FileSystem::isRelativePath('C:\spc\LICENSE'));
        } else {
            $this->assertFalse(FileSystem::isRelativePath('/opt/spc/LICENSE'));
        }
    }

    public function testStreamWrapperPathIsNotRelative(): void
    {
        // When running from spc.phar, ROOT_DIR is a phar:// path, e.g. for bundled '@/' license files
        $this->assertFalse(FileSystem::isRelativePath('phar:///usr/local/bin/spc/src/globals/licenses/zlib.txt'));
        $this->assertFalse(FileSystem::isRelativePath('phar://C:/spc/spc.phar/src/globals/licenses/zlib.txt'));
    }
}
