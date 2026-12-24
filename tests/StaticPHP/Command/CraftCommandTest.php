<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StaticPHP\ConsoleApplication;
use StaticPHP\DI\ApplicationContext;

/**
 * @internal
 */
class CraftCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        ApplicationContext::reset();
        parent::tearDown();
    }

    #[DataProvider('ignoreCacheProvider')]
    public function testPhpVersionKeepsIgnoreCacheOption(string $download_options, bool|string|null $expected): void
    {
        $craft_file = tempnam(sys_get_temp_dir(), 'craft');
        file_put_contents($craft_file, "php-version: 8.4\nextensions: bcmath\nsapi: cli\n{$download_options}");

        try {
            $command = (new ConsoleApplication())->find('craft');
            $craft = (new \ReflectionMethod($command, 'validateAndParseCraftFile'))->invoke($command, $craft_file);
        } finally {
            unlink($craft_file);
        }

        $this->assertSame($expected, $craft['download-options']['ignore-cache']);
    }

    public static function ignoreCacheProvider(): array
    {
        return [
            'not set' => ['', 'php-src'],
            'false' => ["download-options:\n  ignore-cache: false\n", 'php-src'],
            'empty string' => ["download-options:\n  ignore-cache: ''\n", 'php-src'],
            'true' => ["download-options:\n  ignore-cache: true\n", true],
            'no value' => ["download-options:\n  ignore-cache:\n", null],
            'comma separated' => ["download-options:\n  ignore-cache: openssl,curl\n", 'openssl,curl,php-src'],
            'list' => ["download-options:\n  ignore-cache: [openssl, curl]\n", 'openssl,curl,php-src'],
            'already has php-src' => ["download-options:\n  ignore-cache: php-src,openssl\n", 'php-src,openssl'],
        ];
    }
}
