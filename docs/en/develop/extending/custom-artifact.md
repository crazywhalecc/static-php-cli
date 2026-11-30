# Custom Artifact

Most packages use one of the built-in Artifact download types (`url`, `git`, `ghrel`, `ghtagtar`, `php-release`, `pecl`, `pie`, …). Use `type: custom` only when the built-in downloaders cannot express the download:

- The URL or filename depends on a version/API the downloader cannot discover.
- The source requires authentication or signed URLs.
- The archive layout or extraction rules are not standard.
- The binary is published through an internal system with its own metadata.

Everything else should stay declarative; a custom downloader is PHP code with the same maintenance burden as any other recipe.

## How custom dispatch works

A custom Artifact is still declared in YAML. The download type only selects the dispatch path; the implementation is a PHP method somewhere under the Registry's `artifact.psr-4` mapping:

```yaml
acme-tool:
  source:
    type: custom
  binary:
    linux-x86_64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
```

The custom class is a plain class instantiated by the loader with no constructor arguments. Each public method carries an artifact attribute naming the Artifact it implements:

```php
#[CustomSource('acme-tool')]
public function downloadSource(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult { /* ... */ }

#[CustomBinary('acme-tool', ['linux-x86_64', 'macos-aarch64'])]
public function downloadBinary(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult { /* ... */ }
```

At Registry load time, `ArtifactLoader` scans the configured classes and binds these methods to the matching Artifact instance. If the Artifact name is unknown, loading fails with a `ValidationException`. At download time, `ArtifactDownloader` invokes the bound callback and requires a `DownloadResult` back.

::: warning
Method selection is by the attribute, not by the YAML `func` field. `func` is accepted by config validation for `type: custom`, but the current `ArtifactLoader` and `ArtifactDownloader` never read it. A custom downloader also has no “default method”: without a matching `#[CustomSource]`/`#[CustomBinary]` attribute the download fails with “has no valid custom … download callback defined”.
:::

## Registration

In the `core` Registry, `spc.registry.yml` already maps the namespace and directory:

```yaml
artifact:
  config:
    - config/artifact/
  psr-4:
    Package\Artifact: src/Package/Artifact
```

Place the class at `src/Package/Artifact/acme_tool.php` with namespace `Package\Artifact`. In an external Registry, add the same two sections with your own paths and namespace:

```yaml
artifact:
  config:
    - config/artifact/
  psr-4:
    Acme\Spc\Artifact: src/Artifact
```

The Artifact YAML must be loaded from the same (or an earlier) Registry before the class is scanned: the attribute references an existing Artifact name. For an inline Artifact, define it inside the package; for a standalone one, put it in `config/artifact/`.

## Method contracts

| Attribute | Parameters | Callback context | Return |
|---|---|---|---|
| `#[CustomSource('artifact')]` | artifact name | `Artifact`, `ArtifactDownloader` | `DownloadResult` |
| `#[CustomBinary('artifact', ['platform', …])]` | artifact name, host platforms | `Artifact`, `ArtifactDownloader` | `DownloadResult` |
| `#[CustomSourceCheckUpdate('artifact')]` | artifact name | `ArtifactDownloader`, `old_version` (`?string`) | `CheckUpdateResult` |
| `#[CustomBinaryCheckUpdate('artifact', ['platform', …])]` | artifact name, host platforms | `ArtifactDownloader`, `old_version` (`?string`) | `CheckUpdateResult` |
| `#[SourceExtract('artifact')]` | artifact name | `Artifact`, `source_file`, `target_path` | `void` |
| `#[BinaryExtract('artifact', ['platform', …])]` | artifact name, optional platforms | `Artifact`, `source_file`, `target_path`, `platform` | `void` |
| `#[AfterSourceExtract('artifact')]` | artifact name | `target_path`, `Artifact` | `void` |
| `#[AfterBinaryExtract('artifact', ['platform', …])]` | artifact name, optional platforms | `target_path`, `platform`, `Artifact` | `void` |

Platform lists use host platform strings: `linux-x86_64`, `linux-aarch64`, `macos-x86_64`, `macos-aarch64`, `windows-x86_64`. `darwin-*` is not a valid key. An empty platform list on the extraction attributes means all platforms. Any Artifact with a custom binary callback is treated as host-run: its binary is cached and looked up under the host platform even during a cross build.

The custom source/binary callback is invoked instead of the configured download type. Hash validation through `ValidatorInterface` only applies to type-based downloaders; a custom callback is responsible for its own verification and should return `verified: true` only after checking a checksum or signature.

## `DownloadResult`

`StaticPHP\Artifact\Downloader\DownloadResult` tells the cache and extractor what was downloaded:

```php
// Archive or single file. The filename must exist, relative to DOWNLOAD_PATH or absolute.
DownloadResult::archive(
    filename: 'acme-1.2.3.tar.gz',
    config: ['url' => $url],
    extract: '{pkg_root_path}/acme-tool',
    verified: true,
    version: '1.2.3',
);

// A plain file without archive extraction.
DownloadResult::file('acme-license.txt', ['url' => $url]);

// Git/local directories.
DownloadResult::git('acme-repo', ['rev' => 'main'], version: 'main');
DownloadResult::local('/path/to/source', []);
```

- `filename` for `archive()`/`file()` must exist at construction time, either absolute or relative to `DOWNLOAD_PATH`; otherwise the result throws.
- `config` is stored in the download cache and is used by extraction/update logic. Include the URL and any identifier you need.
- `extract` overrides the default extraction target. For source it becomes `source/{artifact}` when omitted; the returned value is stored in the cache and used by `Artifact::getSourceDir()`. For binaries the default is `PKG_ROOT_PATH`; use `{pkg_root_path}/...` or an absolute path for a self-contained tool.
- Supported extract path variables: `{artifact_name}`, `{pkg_root_path}`, `{build_root_path}`, `{spc_msys2_path}`, `{working_dir}`, `{download_path}`, `{source_path}`.
- `verified` marks that the callback verified the download. It is informational for cache metadata; it does not trigger further checks.
- `version` is recorded in the cache and used by `check-update`; return it whenever it is known.
- `metadata` is available through `getMeta()` for extra facts (commit hash, release notes, …).

`archive()` decides between `archive` and `file` cache types from the file extension (`.zip`, `.tar`, `.tar.gz`, `.tgz`, `.tar.bz2`, `.tbz2`, `.tar.xz`, `.txz`, `.rar`, `.7z`); other extensions are cached as plain files. Use `file()` explicitly when the name looks like a file but no extraction should happen.

## Reading configuration

The callback receives the `Artifact`, not its own config array. Useful accessors:

| Call | Purpose |
|---|---|
| `$artifact->getName()` | Artifact name |
| `$artifact->getBinaryPlatform()` | Platform key used for the binary (host for host-run artifacts) |
| `$artifact->getBinaryDownloadConfig()` | The `binary.{platform}` config array, or `null` |
| `$artifact->getDownloadConfig('source')` | The raw `source` config array |
| `$artifact->getDownloadConfig('binary')` | All binary platform configs |
| `$artifact->isHostRun()` | Whether the binary is host-run |
| `$artifact->hasSource()` / `hasPlatformBinary()` | Presence checks |

Custom keys such as `base-url` are schema-validated for `type: custom`, so they are the recommended way to pass endpoints or options:

```php
$base = $artifact->getBinaryDownloadConfig()['base-url']
    ?? throw new DownloaderException('acme-tool: binary config has no base-url');
```

Do not read the artifact's source directory from a download callback: it is not extracted yet. Use `DOWNLOAD_PATH` while downloading and let the extraction stage create the source tree.

## Annotated example

`config/artifact/acme-tool.yml`:

```yaml
acme-tool:
  source:
    type: custom
  binary:
    linux-x86_64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
    linux-aarch64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
    macos-x86_64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
    macos-aarch64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
    windows-x86_64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
  metadata:
    license: MIT
    license-files: [LICENSE]
```

`config/pkg/tool/acme-tool.yml`:

```yaml
acme-tool:
  type: tool
  artifact: acme-tool
  tool:
    provides:
      - acme
    binary-subdir: bin
```

`src/Package/Artifact/acme_tool.php`:

```php
<?php

declare(strict_types=1);

namespace Package\Artifact;

use StaticPHP\Artifact\Artifact;
use StaticPHP\Artifact\ArtifactDownloader;
use StaticPHP\Artifact\Downloader\DownloadResult;
use StaticPHP\Artifact\Downloader\Type\CheckUpdateResult;
use StaticPHP\Attribute\Artifact\AfterBinaryExtract;
use StaticPHP\Attribute\Artifact\CustomBinary;
use StaticPHP\Attribute\Artifact\CustomBinaryCheckUpdate;
use StaticPHP\Attribute\Artifact\CustomSource;
use StaticPHP\Attribute\Artifact\CustomSourceCheckUpdate;
use StaticPHP\Exception\DownloaderException;

class acme_tool
{
    // A source callback only runs when the Artifact declares a source config
    // (source: {type: custom}); without it the queue has no source entry.
    #[CustomSource('acme-tool')]
    public function downloadSource(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult
    {
        $version = trim((string) default_shell()->executeCurl(
            'https://dl.example.com/acme/latest.txt',
            retries: $downloader->getRetry(),
        ));
        if ($version === '') {
            throw new DownloaderException('acme-tool: cannot resolve the latest version');
        }

        $filename = "acme-{$version}.tar.xz";
        $url = "https://dl.example.com/acme/{$filename}";
        default_shell()->executeCurlDownload(
            $url,
            DOWNLOAD_PATH . DIRECTORY_SEPARATOR . $filename,
            retries: $downloader->getRetry(),
        );

        // No extract: the source is extracted to source/acme-tool by default.
        return DownloadResult::archive($filename, ['url' => $url], version: $version);
    }

    // The platform list must use host platform strings. Custom binary artifacts
    // are host-run, so this is cached under the host platform in cross builds.
    #[CustomBinary('acme-tool', [
        'linux-x86_64',
        'linux-aarch64',
        'macos-x86_64',
        'macos-aarch64',
        'windows-x86_64',
    ])]
    public function downloadBinary(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult
    {
        $platform = $artifact->getBinaryPlatform();
        $base = $artifact->getBinaryDownloadConfig()['base-url'] ?? '';
        if ($base === '') {
            throw new DownloaderException("acme-tool: no base-url for {$platform}");
        }

        $filename = "acme-{$platform}.tar.gz";
        $url = $base . $filename;
        $path = DOWNLOAD_PATH . DIRECTORY_SEPARATOR . $filename;
        default_shell()->executeCurlDownload($url, $path, retries: $downloader->getRetry());

        // Custom callbacks bypass the built-in ValidatorInterface, so verify here.
        $sidecar = trim((string) default_shell()->executeCurl("{$url}.sha256", retries: $downloader->getRetry()));
        $expected = strtolower(strtok($sidecar, " \t") ?: '');
        if (!preg_match('/^[0-9a-f]{64}$/', $expected) || hash_file('sha256', $path) !== $expected) {
            @unlink($path);
            throw new DownloaderException("acme-tool: checksum mismatch for {$filename}");
        }

        return DownloadResult::archive(
            $filename,
            ['url' => $url],
            extract: '{pkg_root_path}/acme-tool',
            verified: true,
        );
    }

    #[CustomSourceCheckUpdate('acme-tool')]
    public function checkSourceUpdate(?string $old_version): CheckUpdateResult
    {
        $version = trim((string) default_shell()->executeCurl('https://dl.example.com/acme/latest.txt'));
        return new CheckUpdateResult(
            old: $old_version,
            new: $version,
            needUpdate: $version !== $old_version,
        );
    }

    // Runs after extraction, including custom extraction.
    #[AfterBinaryExtract('acme-tool', [
        'linux-x86_64',
        'linux-aarch64',
        'macos-x86_64',
        'macos-aarch64',
        'windows-x86_64',
    ])]
    public function makeExecutable(string $target_path, string $platform): void
    {
        $binary = $target_path . '/bin/acme' . ($platform === 'windows-x86_64' ? '.exe' : '');
        if (!is_file($binary)) {
            throw new DownloaderException("acme-tool: missing binary {$binary}");
        }
        @chmod($binary, 0755);
    }
}
```

## Taking over extraction

If the archive needs more than a destination directory, bind `#[SourceExtract]` or `#[BinaryExtract]`:

```php
#[SourceExtract('acme-tool')]
public function extractSource(Artifact $artifact, string $source_file, string $target_path): void
{
    // $target_path is the resolved source dir from the callback's DownloadResult
    // or source.extract; the default is source/{artifact-name}.
    shell()->exec('tar -xf ' . escapeshellarg($source_file) . ' -C ' . escapeshellarg($target_path) . ' --strip-components=2');
}
```

- The extract callback completely replaces standard extraction; create `$target_path` and its contents yourself.
- `target_path` is already resolved from the cache's `extract` field (your `DownloadResult`) or `source.extract` / `binary.extract`. Binary extraction may pass `null` in selective-extract mode; handle that case defensively.
- `#[AfterSourceExtract]` / `#[AfterBinaryExtract]` hooks still run after the custom extractor. Use them for permissions, symlinks, or completeness checks instead of duplicating download logic.

## Check updates

`check-update` uses the custom check callbacks when the cache entry has no type-based downloader supporting updates:

```bash
bin/spc check-update acme-tool
```

Return a `CheckUpdateResult` with `old`, `new`, `needUpdate`, and (optionally) `unsupported`. For binary checks the callback is looked up by the same platform key as the cached binary. The `old_version` value comes from the cache; for tool packages, `--installed` can use the version recorded on disk instead.

## Testing a custom artifact

```bash
# Download only, no build
bin/spc download acme-tool --no-interaction

# Extract cached artifacts
bin/spc extract acme-tool

# Inspect what the resolver thinks the artifact provides
bin/spc dev:info acme-tool

# Check update logic
bin/spc check-update acme-tool
```

Common failure modes:

- `source: {type: custom}` without a `#[CustomSource]` method: “has no valid custom … download callback defined”.
- A platform key such as `darwin-aarch64`: rejected by `validatePlatformString()`; use `macos-aarch64`.
- Returning a filename that does not exist under `DOWNLOAD_PATH`: `DownloadResult` throws at construction.
- Assuming a custom callback gets hash verification: it does not unless it verifies and returns `verified: true`.
- Assuming `func` selects a method: it does not; the attribute is the only dispatch mechanism.
