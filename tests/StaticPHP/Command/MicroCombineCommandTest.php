<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Command;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class MicroCombineCommandTest extends TestCase
{
    public function testCombinesLargePayloadUnderMemoryLimitWithIniBetweenInputs(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !is_executable('/bin/cat')) {
            $this->markTestSkipped('Exercises the Unix streaming path.');
        }
        $dir = sys_get_temp_dir() . '/spc-micro-combine-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $size = 128 * 1024 * 1024;
        $ini = 'memory_limit=256M';
        $encodedIni = 'memory_limit="256M"';
        $prefix = "micro\xfd\xf6\x69\xe6" . pack('N', strlen($encodedIni)) . $encodedIni;
        try {
            file_put_contents($dir . '/micro file', 'micro');
            $payload = fopen($dir . '/-app.phar', 'wb');
            $this->assertIsResource($payload);
            $this->assertSame(0, fseek($payload, $size - 1));
            $this->assertSame(1, fwrite($payload, 'Z'));
            fclose($payload);

            $process = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=96M', ROOT_DIR . '/bin/spc', 'micro:combine', './-app.phar', '-M', 'micro file', '-I', $ini, '-O', 'combined'],
                [1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                $pipes,
                $dir,
            );
            $this->assertIsResource($process);
            $this->assertSame(0, proc_close($process), (string) file_get_contents($dir . '/stderr'));

            $combined = fopen($dir . '/combined', 'rb');
            $this->assertIsResource($combined);
            try {
                $this->assertSame($prefix, fread($combined, strlen($prefix)));
                $this->assertSame($size + strlen($prefix), fstat($combined)['size']);
                $this->assertSame(0, fseek($combined, -1, SEEK_END));
                $this->assertSame('Z', fread($combined, 1));
            } finally {
                fclose($combined);
            }
            $this->assertTrue(is_executable($dir . '/combined'));
        } finally {
            FileSystem::removeDir($dir);
        }
    }
}
