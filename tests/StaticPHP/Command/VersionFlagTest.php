<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Command;

use PHPUnit\Framework\TestCase;
use StaticPHP\ConsoleApplication;

/**
 * @internal
 */
class VersionFlagTest extends TestCase
{
    public function testStandaloneVersionFlagsSkipRegistryLoading(): void
    {
        $registry = tempnam(sys_get_temp_dir(), 'spc-registry-');
        $this->assertNotFalse($registry);

        try {
            $this->assertNotFalse(file_put_contents($registry, 'invalid registry'));
            foreach (['--version', '-V'] as $flag) {
                $process = proc_open(
                    [PHP_BINARY, ROOT_DIR . '/bin/spc', $flag],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    env_vars: array_replace(getenv(), ['SPC_REGISTRIES' => $registry]),
                );
                $this->assertIsResource($process);
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), (string) $error);
                $this->assertSame('StaticPHP ' . ConsoleApplication::VERSION . PHP_EOL, $output);
                $this->assertSame('', $error);
            }
        } finally {
            unlink($registry);
        }
    }
}
