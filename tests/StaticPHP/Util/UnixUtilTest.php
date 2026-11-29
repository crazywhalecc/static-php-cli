<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Util;

use PHPUnit\Framework\TestCase;
use StaticPHP\Toolchain\ZigToolchain;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\System\UnixUtil;

/**
 * @internal
 */
class UnixUtilTest extends TestCase
{
    public function testZigExportsOnlyTheLinkedArchiveSymbolsOnLinux(): void
    {
        $zig = UnixUtil::findCommand('zig', [PKG_ROOT_PATH . '/zig']) ?? UnixUtil::findCommand('zig');
        if (PHP_OS_FAMILY !== 'Linux' || $zig === null || UnixUtil::findCommand('nm') === null) {
            $this->markTestSkipped('Requires Linux, Zig and nm.');
        }

        $dir = sys_get_temp_dir() . '/spc-zig-exports-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $target = GNU_ARCH . '-linux-gnu';
        $saved_target = getenv('SPC_TARGET');
        $saved_toolchain = getenv('SPC_TOOLCHAIN');
        putenv("SPC_TARGET={$target}");
        putenv('SPC_TOOLCHAIN=' . ZigToolchain::class);
        try {
            file_put_contents("{$dir}/api.c", 'int php_api(void) { return 1; }');
            file_put_contents("{$dir}/unused.c", 'int unused_api(void) { return 2; }');
            file_put_contents("{$dir}/embed.c", 'int php_api(void); int host_only(void) { return 3; } int main(void) { return php_api() + host_only(); }');
            // Older builds already have a GNU dynamic list next to the archive.
            file_put_contents("{$dir}/libphp.a.dynsym", "{\n  php_api;\n  unused_api;};\n");

            $cc = escapeshellarg($zig) . " cc -target {$target}";
            $shell = shell()->cd($dir);
            $shell->exec("{$cc} -c api.c -o api.lo");
            $shell->exec("{$cc} -c unused.c -o unused.o");
            $shell->exec(escapeshellarg($zig) . ' ar rcs libphp.a api.lo unused.o');
            $exports = UnixUtil::getDynamicExportedSymbols("{$dir}/libphp.a");
            $shell->exec("{$cc} -fPIE -pie embed.c libphp.a {$exports} -o embed");

            [$status, $symbols] = $shell->execWithResult('nm -D --defined-only -j embed');
            $this->assertSame(0, $status);
            $this->assertContains('php_api', $symbols);
            $this->assertNotContains('host_only', $symbols);
            $this->assertNotContains('unused_api', $symbols);
        } finally {
            putenv($saved_target === false ? 'SPC_TARGET' : "SPC_TARGET={$saved_target}");
            putenv($saved_toolchain === false ? 'SPC_TOOLCHAIN' : "SPC_TOOLCHAIN={$saved_toolchain}");
            FileSystem::removeDir($dir);
        }
    }
}
