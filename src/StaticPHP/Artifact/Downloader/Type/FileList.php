<?php

declare(strict_types=1);

namespace StaticPHP\Artifact\Downloader\Type;

use StaticPHP\Artifact\ArtifactDownloader;
use StaticPHP\Artifact\Downloader\DownloadResult;
use StaticPHP\Exception\DownloaderException;

/** filelist */
class FileList implements DownloadTypeInterface, CheckUpdateInterface
{
    public function download(string $name, array $config, ArtifactDownloader $downloader): DownloadResult
    {
        [$file, $version] = $this->fetchFileList($name, $config, $downloader);
        if (isset($config['download-url'])) {
            $url = str_replace(['{file}', '{version}'], [$file, $version], $config['download-url']);
        } else {
            $url = $config['url'] . $file;
        }
        $filename = basename($file);
        $path = DOWNLOAD_PATH . DIRECTORY_SEPARATOR . $filename;
        logger()->debug("Downloading {$name} from URL: {$url}");
        default_shell()->executeCurlDownload($url, $path, retries: $downloader->getRetry());
        return DownloadResult::archive(
            $filename,
            $config,
            $config['extract'] ?? null,
            version: $version,
            metadata: ['resolved_url' => $url],
            downloader: static::class,
        );
    }

    public function checkUpdate(string $name, array $config, ?string $old_version, ArtifactDownloader $downloader): CheckUpdateResult
    {
        [, $version] = $this->fetchFileList($name, $config, $downloader);
        return new CheckUpdateResult(
            old: $old_version,
            new: $version,
            needUpdate: $old_version === null || $version !== $old_version,
        );
    }

    protected function fetchFileList(string $name, array $config, ArtifactDownloader $downloader): array
    {
        // curl only retries some HTTP errors, and a mirror can answer with a page that lists nothing
        $retries = $downloader->getRetry();
        while (true) {
            logger()->debug("Fetching file list from {$config['url']}");
            $page = $this->fetchPage($config['url'], $downloader->getRetry());
            if ($page === false) {
                $error = "Failed to get {$name} file list from {$config['url']}";
            } else {
                preg_match_all($config['regex'], $page, $matches);
                if (count($matches['version'] ?? []) > 0) {
                    break;
                }
                $error = "Failed to get {$name} file list from {$config['url']}: no version parsed";
            }
            if ($retries <= 0) {
                throw new DownloaderException($error);
            }
            logger()->warning("{$error}, retrying... ({$retries} retries left)");
            --$retries;
            $this->waitBeforeRetry();
        }
        $versions = [];
        $cnt = count($matches['version']);
        logger()->debug("Matched {$cnt} versions for {$name}");
        foreach ($matches['version'] as $i => $version) {
            $lower = strtolower($version);
            foreach (['alpha', 'beta', 'rc', 'pre', 'nightly', 'snapshot', 'dev'] as $beta) {
                if (str_contains($lower, $beta)) {
                    continue 2;
                }
            }
            $versions[$version] = $matches['file'][$i];
        }
        uksort($versions, 'version_compare');
        $filename = end($versions);
        $version = array_key_last($versions);
        return [$filename, $version, $versions];
    }

    protected function fetchPage(string $url, int $retries): false|string
    {
        return default_shell()->executeCurl($url, retries: $retries);
    }

    protected function waitBeforeRetry(): void
    {
        sleep(2);
    }
}
