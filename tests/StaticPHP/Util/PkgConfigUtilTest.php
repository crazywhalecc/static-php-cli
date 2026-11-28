<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Util;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\PkgConfigUtil;

/**
 * @internal
 */
class PkgConfigUtilTest extends TestCase
{
    public function testLinkerFlagsKeepLibraryOrderAndHandleEscapedFlags(): void
    {
        exec('pkg-config --version 2>&1', $output, $status);
        if ($status !== 0) {
            $this->markTestSkipped('pkg-config is unavailable.');
        }

        $dir = sys_get_temp_dir() . '/spc-pc-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $previous = getenv('PKG_CONFIG_PATH');
        putenv('PKG_CONFIG_PATH=' . $dir);

        try {
            $template = "Name: SPC test\nDescription: SPC test fixture\nVersion: 1.0\nLibs: ";
            file_put_contents($dir . '/spc-simple.pc', $template . "-L/no-search -lone -Wl,--as-needed -ltwo\n");
            file_put_contents($dir . '/spc-escaped.pc', $template . "-lone -Xlinker /path\\ with\\ space/flag\n");

            $this->assertSame(['-lone', '-ltwo', '-Wl,--as-needed'], array_values(PkgConfigUtil::getLibsArray('spc-simple')));

            exec('pkg-config --static --libs-only-other spc-escaped', $other, $status);
            $this->assertSame(0, $status);
            $this->assertSame(
                ['-lone', ...explode(' ', trim(implode("\n", $other)))],
                array_values(PkgConfigUtil::getLibsArray('spc-escaped')),
            );
        } finally {
            putenv($previous === false ? 'PKG_CONFIG_PATH' : 'PKG_CONFIG_PATH=' . $previous);
            unlink($dir . '/spc-simple.pc');
            unlink($dir . '/spc-escaped.pc');
            rmdir($dir);
        }
    }
}
