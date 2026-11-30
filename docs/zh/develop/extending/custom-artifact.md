# 自定义 Artifact

大多数 package 使用内置的 Artifact 下载类型（`url`、`git`、`ghrel`、`ghtagtar`、`php-release`、`pecl`、`pie` 等）。只有内置下载器无法表达下载逻辑时才使用 `type: custom`：

- URL 或文件名依赖下载器无法发现的版本/API。
- 源码需要鉴权或签名 URL。
- 归档布局或解压规则不标准。
- 二进制通过内部系统分发，带有自己的元数据。

其他情况应保持声明式；自定义下载器是 PHP 代码，维护成本与任何 recipe 相同。

## 自定义分发的工作方式

自定义 Artifact 仍然在 YAML 中声明。下载类型只选择分发路径；实现是 Registry 的 `artifact.psr-4` 映射下某个 PHP 方法：

```yaml
acme-tool:
  source:
    type: custom
  binary:
    linux-x86_64:
      type: custom
      base-url: 'https://dl.example.com/acme/'
```

自定义类是由加载器以无参构造函数实例化的普通类。每个公共方法携带一个 artifact 注解，指明它实现的 Artifact：

```php
#[CustomSource('acme-tool')]
public function downloadSource(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult { /* ... */ }

#[CustomBinary('acme-tool', ['linux-x86_64', 'macos-aarch64'])]
public function downloadBinary(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult { /* ... */ }
```

在 Registry 加载时，`ArtifactLoader` 扫描配置的类，把这些方法绑定到匹配的 Artifact 实例。如果 Artifact 名称未知，加载会以 `ValidationException` 失败。下载时，`ArtifactDownloader` 调用已绑定的回调，并要求返回 `DownloadResult`。

::: warning
方法选择由注解决定，而不是 YAML 的 `func` 字段。对于 `type: custom`，`func` 会被配置校验接受，但当前 `ArtifactLoader` 和 `ArtifactDownloader` 从不读取它。自定义下载器也没有“默认方法”：没有匹配的 `#[CustomSource]`/`#[CustomBinary]` 注解时，下载会以“has no valid custom … download callback defined”失败。
:::

## 注册

在 `core` Registry 中，`spc.registry.yml` 已经映射了命名空间和目录：

```yaml
artifact:
  config:
    - config/artifact/
  psr-4:
    Package\Artifact: src/Package/Artifact
```

将类放在 `src/Package/Artifact/acme_tool.php`，命名空间为 `Package\Artifact`。在外部 Registry 中，使用你自己的路径和命名空间添加相同的两个段：

```yaml
artifact:
  config:
    - config/artifact/
  psr-4:
    Acme\Spc\Artifact: src/Artifact
```

Artifact YAML 必须在类被扫描之前从同一个（或更早的）Registry 加载：注解引用一个已存在的 Artifact 名称。对于内联 Artifact，在 package 内定义它；对于独立 Artifact，放在 `config/artifact/` 中。

## 方法约定

| 注解 | 参数 | 回调上下文 | 返回 |
|---|---|---|---|
| `#[CustomSource('artifact')]` | artifact 名称 | `Artifact`、`ArtifactDownloader` | `DownloadResult` |
| `#[CustomBinary('artifact', ['platform', …])]` | artifact 名称、宿主机平台 | `Artifact`、`ArtifactDownloader` | `DownloadResult` |
| `#[CustomSourceCheckUpdate('artifact')]` | artifact 名称 | `ArtifactDownloader`、`old_version`（`?string`） | `CheckUpdateResult` |
| `#[CustomBinaryCheckUpdate('artifact', ['platform', …])]` | artifact 名称、宿主机平台 | `ArtifactDownloader`、`old_version`（`?string`） | `CheckUpdateResult` |
| `#[SourceExtract('artifact')]` | artifact 名称 | `Artifact`、`source_file`、`target_path` | `void` |
| `#[BinaryExtract('artifact', ['platform', …])]` | artifact 名称、可选平台 | `Artifact`、`source_file`、`target_path`、`platform` | `void` |
| `#[AfterSourceExtract('artifact')]` | artifact 名称 | `target_path`、`Artifact` | `void` |
| `#[AfterBinaryExtract('artifact', ['platform', …])]` | artifact 名称、可选平台 | `target_path`、`platform`、`Artifact` | `void` |

平台列表使用宿主机平台字符串：`linux-x86_64`、`linux-aarch64`、`macos-x86_64`、`macos-aarch64`、`windows-x86_64`。`darwin-*` 不是有效键。解压注解上的空平台列表表示所有平台。任何带自定义二进制回调的 Artifact 都被视为宿主机运行（host-run）：即使在交叉构建中，它的二进制也按宿主机平台缓存和查找。

自定义源码/二进制回调会替代配置的下载类型被调用。通过 `ValidatorInterface` 进行的哈希校验只适用于基于类型的下载器；自定义回调负责自己的校验，并且只有在检查校验和或签名后才应返回 `verified: true`。

## `DownloadResult`

`StaticPHP\Artifact\Downloader\DownloadResult` 告诉缓存和解压器下载了什么：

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

- `archive()`/`file()` 的 `filename` 在构造时必须存在，可以是绝对路径，也可以是相对于 `DOWNLOAD_PATH` 的路径；否则结果会抛异常。
- `config` 存入下载缓存，供解压/更新逻辑使用。请包含 URL 以及你需要的任何标识。
- `extract` 覆盖默认解压目标。对于源码，省略时变为 `source/{artifact}`；返回值会存入缓存，并由 `Artifact::getSourceDir()` 使用。对于二进制，默认是 `PKG_ROOT_PATH`；自包含工具请使用 `{pkg_root_path}/...` 或绝对路径。
- 支持的 extract 路径变量：`{artifact_name}`、`{pkg_root_path}`、`{build_root_path}`、`{spc_msys2_path}`、`{working_dir}`、`{download_path}`、`{source_path}`。
- `verified` 表示回调已校验下载内容。它是缓存元数据中的信息，不会触发进一步检查。
- `version` 记录到缓存，供 `check-update` 使用；已知时请返回它。
- `metadata` 可通过 `getMeta()` 获取额外信息（commit hash、release notes 等）。

`archive()` 根据文件扩展名决定缓存类型是 `archive` 还是 `file`（`.zip`、`.tar`、`.tar.gz`、`.tgz`、`.tar.bz2`、`.tbz2`、`.tar.xz`、`.txz`、`.rar`、`.7z`）；其他扩展名作为普通文件缓存。当文件名看起来像文件但不应解压时，显式使用 `file()`。

## 读取配置

回调接收的是 `Artifact`，而不是它自己的配置数组。常用访问器：

| 调用 | 用途 |
|---|---|
| `$artifact->getName()` | Artifact 名称 |
| `$artifact->getBinaryPlatform()` | 二进制使用的平台键（host-run artifact 为宿主机） |
| `$artifact->getBinaryDownloadConfig()` | `binary.{platform}` 配置数组，或 `null` |
| `$artifact->getDownloadConfig('source')` | 原始 `source` 配置数组 |
| `$artifact->getDownloadConfig('binary')` | 所有二进制平台配置 |
| `$artifact->isHostRun()` | 二进制是否宿主机运行 |
| `$artifact->hasSource()` / `hasPlatformBinary()` | 存在性检查 |

`base-url` 等自定义键会针对 `type: custom` 做 schema 校验，因此推荐用它们传递端点或选项：

```php
$base = $artifact->getBinaryDownloadConfig()['base-url']
    ?? throw new DownloaderException('acme-tool: binary config has no base-url');
```

不要在下载回调中读取 artifact 的源码目录：此时尚未解压。下载期间使用 `DOWNLOAD_PATH`，让解压阶段创建源码树。

## 带注释的示例

`config/artifact/acme-tool.yml`：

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

`config/pkg/tool/acme-tool.yml`：

```yaml
acme-tool:
  type: tool
  artifact: acme-tool
  tool:
    provides:
      - acme
    binary-subdir: bin
```

`src/Package/Artifact/acme_tool.php`：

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

## 接管解压

如果归档需要的不仅是目标目录，可以绑定 `#[SourceExtract]` 或 `#[BinaryExtract]`：

```php
#[SourceExtract('acme-tool')]
public function extractSource(Artifact $artifact, string $source_file, string $target_path): void
{
    // $target_path is the resolved source dir from the callback's DownloadResult
    // or source.extract; the default is source/{artifact-name}.
    shell()->exec('tar -xf ' . escapeshellarg($source_file) . ' -C ' . escapeshellarg($target_path) . ' --strip-components=2');
}
```

- Extract 回调完全替代标准解压；请自行创建 `$target_path` 及其内容。
- `target_path` 已从缓存的 `extract` 字段（你的 `DownloadResult`）或 `source.extract` / `binary.extract` 解析。二进制解压在选择式解压模式下可能传入 `null`；请防御性处理。
- `#[AfterSourceExtract]` / `#[AfterBinaryExtract]` hook 仍会在自定义解压器之后运行。请用它们处理权限、符号链接或完整性检查，而不是重复下载逻辑。

## 更新检查

当缓存条目没有支持更新的基于类型的下载器时，`check-update` 会使用自定义检查回调：

```bash
bin/spc check-update acme-tool
```

返回 `CheckUpdateResult`，包含 `old`、`new`、`needUpdate`，以及可选的 `unsupported`。对于二进制检查，回调使用与缓存二进制相同的平台键查找。`old_version` 来自缓存；对于 tool package，`--installed` 可以使用磁盘上记录的版本。

## 测试自定义 Artifact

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

常见失败模式：

- `source: {type: custom}` 但没有 `#[CustomSource]` 方法：“has no valid custom … download callback defined”。
- 平台键写成 `darwin-aarch64`：被 `validatePlatformString()` 拒绝；请使用 `macos-aarch64`。
- 返回的文件名在 `DOWNLOAD_PATH` 下不存在：`DownloadResult` 在构造时抛异常。
- 以为自定义回调会自动做哈希校验：不会，除非它自行校验并返回 `verified: true`。
- 以为 `func` 会选择方法：不会；注解是唯一的分发机制。
