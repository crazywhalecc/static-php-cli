<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Artifact\Downloader\Type;

use PHPUnit\Framework\TestCase;
use StaticPHP\Artifact\ArtifactDownloader;
use StaticPHP\Artifact\Downloader\Type\FileList;
use StaticPHP\Exception\DownloaderException;

/**
 * @internal
 */
class FileListTest extends TestCase
{
    private const array CONFIG = [
        'url' => 'https://example.com/',
        'regex' => '/href="(?<file>foo-(?<version>[^"]+)\.tar\.gz)"/',
    ];

    public function testRetriesWhenTheFetchFails(): void
    {
        $list = $this->fileList([false, '<a href="foo-1.0.tar.gz">']);

        $result = $list->checkUpdate('foo', self::CONFIG, null, new ArtifactDownloader(['retry' => 1], false));

        $this->assertSame('1.0', $result->new);
        $this->assertSame(2, $list->calls);
    }

    public function testRetriesWhenNoVersionIsParsed(): void
    {
        $list = $this->fileList(['<html></html>', '<a href="foo-1.0.tar.gz"><a href="foo-1.2.tar.gz">']);

        $result = $list->checkUpdate('foo', self::CONFIG, null, new ArtifactDownloader(['retry' => 1], false));

        $this->assertSame('1.2', $result->new);
        $this->assertSame(2, $list->calls);
    }

    public function testThrowsOnceRetriesAreExhausted(): void
    {
        $list = $this->fileList(['<html></html>', '<html></html>', '<html></html>']);

        try {
            $list->checkUpdate('foo', self::CONFIG, null, new ArtifactDownloader(['retry' => 2], false));
            $this->fail('Expected a DownloaderException');
        } catch (DownloaderException $e) {
            $this->assertStringContainsString('no version parsed', $e->getMessage());
        }
        $this->assertSame(3, $list->calls);
    }

    /**
     * @param list<false|string> $pages
     */
    private function fileList(array $pages): FileList
    {
        return new class($pages) extends FileList {
            public int $calls = 0;

            /** @param list<false|string> $pages */
            public function __construct(private array $pages) {}

            protected function fetchPage(string $url, int $retries): false|string
            {
                ++$this->calls;
                return array_shift($this->pages) ?? false;
            }

            protected function waitBeforeRetry(): void {}
        };
    }
}
