# 注解参考

StaticPHP 使用 PHP 8 attribute 把 YAML 定义连接到 PHP 类。Registry 加载器会反射每个被发现的类，实例化它，并注册那些带有 package、artifact 或 Doctor item 匹配注解的公共方法。本页列出当前源码树中实际存在的 attribute 及其参数。

::: tip
`#[BeforeStage]`、`#[AfterStage]` 和 `#[PatchBeforeBuild]` 在[生命周期 Hook](./lifecycle-hooks)中有深入说明。Artifact 回调见[自定义 Artifact](./custom-artifact)。Doctor 注册见 [Doctor 模块](../doctor-module)。
:::

## 快速索引

| 注解 | 作用目标 | 可重复 | 用途 |
|---|---|---|---|
| `#[Library]` | class | 是 | 声明 `library` package |
| `#[Extension]` | class | 是 | 声明 `php-extension` package |
| `#[Target]` | class | 是 | 声明 `target` 或 `virtual-target` package |
| `#[Tool]` | class | 是 | 声明 `tool` package |
| `#[BuildFor]` | method | 是 | 为一个 OS 注册构建函数 |
| `#[Stage]` | method | 是 | 注册命名 stage |
| `#[BeforeStage]` | method | 是 | 在另一个 package 的 stage 之前运行 hook |
| `#[AfterStage]` | method | 是 | 在另一个 package 的 stage 之后运行 hook |
| `#[PatchBeforeBuild]` | method | 是 | 在 `build` stage 之前修补源码一次 |
| `#[CustomPhpConfigureArg]` | method | 是 | 为扩展提供 PHP configure 参数 |
| `#[ConditionalOn]` | class, method | 是 | 仅当 DI 绑定存在时运行 hook |
| `#[InitPackage]` | method | 否 | 在 Registry 加载时准备 package |
| `#[ResolveBuild]` | method | 否 | 在构建时展开 target 的依赖 |
| `#[Info]` | method | 是 | 为摘要提供 package 信息 |
| `#[Validate]` | method | 是 | 构建前校验 package |
| `#[PatchDescription]` | method | 是 | 记录补丁的人类可读描述 |
| `#[CustomSource]` | method | 是 | Artifact 的自定义源码下载器 |
| `#[CustomBinary]` | method | 是 | Artifact 的自定义二进制下载器 |
| `#[CustomSourceCheckUpdate]` | method | 是 | 自定义源码更新检查 |
| `#[CustomBinaryCheckUpdate]` | method | 是 | 自定义二进制更新检查 |
| `#[SourceExtract]` | method | 否 | 接管源码解压 |
| `#[BinaryExtract]` | method | 否 | 接管二进制解压 |
| `#[AfterSourceExtract]` | method | 是 | 源码解压后的 hook |
| `#[AfterBinaryExtract]` | method | 是 | 二进制解压后的 hook |
| `#[CheckItem]` | method | 是 | 注册 Doctor 检查项 |
| `#[FixItem]` | method | 否 | 注册 Doctor 修复项 |
| `#[OptionalCheck]` | class, method | 否 | 让 Doctor 检查项变为条件式 |

只有通过 Registry（`package.psr-4`、`artifact.psr-4`、`doctor.psr-4` 或对应的 `classes` 映射）发现的类，其注解才会被处理。仅在仓库中定义类不会产生任何效果。

## Package 声明注解

这些注解告诉加载器某个类实现哪个 YAML package。Package 必须已经存在于已加载的 Registry 中，且其 `type` 必须兼容：

| 注解 | 兼容的 YAML `type` | 名称处理 |
|---|---|---|
| `#[Library('name')]` | `library` | 原样使用 |
| `#[Extension('name')]` | `php-extension` | 若尚未包含，则添加 `ext-` 前缀 |
| `#[Target('name')]` | `target`、`virtual-target` | 原样使用 |
| `#[Tool('name')]` | `tool` | 原样使用 |

```php
#[Library('zlib')]
class zlib { /* ... */ }

#[Extension('curl')]          // package: ext-curl
class curl { /* ... */ }

#[Extension('ext-openssl')]   // package: ext-openssl (no double prefix)
class openssl { /* ... */ }

#[Target('frankenphp')]
class php { /* ... */ }

#[Tool('pkg-config')]
class pkgconfig { /* ... */ }
```

不匹配是硬失败：未知 package 名称会抛 `RegistryException`，YAML 与注解类型不匹配同样会抛 `RegistryException`。一个类上允许有多个 package 注解（`php` target 声明了 `php`、`php-cli`、`php-fpm`、`php-micro`、`php-cgi`、`php-embed` 和 `frankenphp`），并为每个 package 注册相同的方法。

## 构建选择与注册

### `#[BuildFor('OS')]`

- **目标**：method，可重复。
- **参数**：`string $os` —— `'Linux'`、`'Darwin'` 或 `'Windows'`（`PHP_OS_FAMILY` 的取值）。

`#[BuildFor]` 调用 `Package::addBuildFunction($os, $callback)`。当该值与运行 `spc` 的 PHP 进程的 OS family 匹配时，方法还会被安装为 package 的 `build` stage。由于选择使用**宿主机**的 `PHP_OS_FAMILY`，为交叉构建中的目标 OS 编写的方法仍然按照宿主机 OS 选择。

```php
#[BuildFor('Linux')]
#[BuildFor('Darwin')]
public function build(LibraryPackage $lib): void { /* Unix build */ }

#[BuildFor('Windows')]
public function buildWin(LibraryPackage $lib): void { /* MSVC build */ }
```

没有当前宿主机 OS 对应 `build` stage 的 package 无法直接构建（`addBuildPackage()` 和 `build:libs` 会拒绝它）。Artifact 中的平台特定二进制仍然可以让它可安装。

### `#[Stage('name')]`

- **目标**：method，可重复。
- **参数**：`?string $function = null`。

把方法注册为 stage。无参数时 stage 名称就是方法名；有参数时使用该字符串：

```php
#[Stage]
public function postInstall(TargetPackage $package): void { /* stage 'postInstall' */ }

#[Stage('build')]
public function customBuild(LibraryPackage $package): void { /* stage 'build' */ }
```

Stage 可以由框架运行（`build`、`postInstall`、`packPrebuilt`），也可以由其他 recipe 通过 `$package->runStage('name')` 显式运行。Hook 可以定位任何已注册的 stage，包括内部 stage，如 `phpizeForUnix`、`configureForUnix`、`makeForUnix` 和 `buildconfForUnix`。

### `#[InitPackage]`

- **目标**：method，不可重复。
- **上下文**：package 实例作为 `$package` 传入。

在 Registry 加载期间立即运行。它用于在 target package 上注册 CLI 选项和参数：

```php
#[InitPackage]
public function init(TargetPackage $package): void
{
    $package->addBuildArgument('extensions', InputArgument::REQUIRED, 'Comma-separated extensions');
    $package->addBuildOption('build-cli', null, null, 'Build the CLI SAPI');
}
```

只有 target 暴露 `addBuildOption()`/`addBuildArgument()`；在其他 package 类型上调用会产生类型错误。

### `#[ResolveBuild]`

- **目标**：method，不可重复；仅对 `TargetPackage` 生效。
- **上下文**：`TargetPackage` 和 `PackageInstaller`。

由 `PackageInstaller` 在依赖解析之前调用。返回的 package 名称数组会合并进 target 的依赖列表：

```php
#[ResolveBuild]
public function resolveBuild(TargetPackage $package, PackageInstaller $installer): array
{
    return array_map(fn (string $ext): string => "ext-{$ext}", parse_comma_list($package->getBuildArgument('extensions')));
}
```

## 生命周期 Hook

### `#[BeforeStage]`

- **目标**：method，可重复。
- **参数**：
  - `string $package_name = ''` —— 被 hook 的 package。仅当声明类同时带有 package 注解时才能为空；此时默认使用该 package。
  - `array|string $stage = ''` —— stage 名称。数组形式 `[Class::class, 'method']` 使用第二个元素作为 stage 名称。
  - `?string $only_when_package_resolved = null` —— 仅当该 package 在当前构建中已解析时运行。

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
public function patchBeforeBuildconf(): void { /* ... */ }

#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void { /* ... */ }
```

顺序和上下文见[生命周期 Hook](./lifecycle-hooks)。

### `#[AfterStage]`

参数与 `#[BeforeStage]` 相同，另外 stage 回调的返回值会以 `$return_value` 暴露给 hook：

```php
#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg, mixed $return_value = null): void { /* ... */ }
```

### `#[PatchBeforeBuild]`

- **目标**：method，可重复。
- **参数**：无。

在 `build` stage 之前、下载/解压/校验之后运行。返回 `true` 的 hook 会在源码目录写入 `.spc-patched` 标记；在之后的构建中，只要该标记存在，整个 patch 步骤都会被跳过。返回 `null`/`false` 则不写标记，下次仍会运行 patch。

```php
#[PatchBeforeBuild]
#[PatchDescription('Replace SODIUM_STATIC define guard with unconditional #if 1 for MSVC')]
public function patchBeforeBuild(LibraryPackage $lib): void
{
    spc_skip_if(SystemTarget::getTargetOS() !== 'Windows', 'This patch is only for Windows builds.');
    FileSystem::replaceFileStr($lib->getSourceDir() . '/src/libsodium/include/sodium/export.h', '#ifdef SODIUM_STATIC', '#if 1');
}
```

### `#[ConditionalOn(SomeClass::class)]`

- **目标**：class、method；可重复。
- **参数**：`class-string $class`。

过滤 `#[BeforeStage]`/`#[AfterStage]` hook。仅当列出的每个类当前都绑定在 DI 容器中时，hook 才运行；多个注解使用 AND 语义。类级和方法级注解会合并。

```php
#[ConditionalOn(PgoContext::class)]
#[BeforeStage('php', 'build')]
public function injectPgoFlags(PgoContext $ctx): void { /* ... */ }
```

### `#[PatchDescription('text')]`

- **目标**：method，可重复。
- **参数**：`string $description`。

当被注解的回调通过 `ApplicationContext::invoke()` 调用时（所有 package 回调和 hook 都是如此），记录 `[PATCH] text`。它是对意图的说明，不改变执行。

## PHP configure 参数

### `#[CustomPhpConfigureArg('OS')]`

- **目标**：method，可重复。
- **参数**：`string $os = ''` —— `'Linux'`、`'Darwin'`、`'Windows'`，或空字符串表示三者全部。

方法必须返回完整的 configure 参数字符串。它可以接收 `bool $shared` 以及任意 DI 服务：

```php
#[CustomPhpConfigureArg('Linux')]
#[CustomPhpConfigureArg('Darwin')]
public function getUnixConfigureArg(bool $shared, PackageInstaller $installer): string
{
    $arg = '--enable-redis' . ($shared ? '=shared' : '');
    if ($installer->getPhpExtensionPackage('session')) {
        $arg .= ' --enable-redis-session';
    }
    return $arg;
}
```

该注解要求 package 是 `PhpExtensionPackage`。通常与 YAML 中的 `php-extension.arg-type: custom` 或 `none` 配合使用，以免自动参数也被传入。

## Package 信息与校验

### `#[Info]`

- **目标**：method，可重复。
- **上下文**：package 实例和 `PackageInstaller`。

返回 package 信息数组，由安装器显示给即将构建的 package。Target 专用的构建清单数据来自 `TargetPackage::getBuildManifestData()`，而不是 `#[Info]`。

```php
#[Info]
public function info(Package $package, PackageInstaller $installer): array
{
    return ['version' => self::getPHPVersion(return_null_if_failed: true)];
}
```

### `#[Validate]`

- **目标**：method，可重复。
- **上下文**：package 实例。

在下载/解压之后、构建循环之前运行。抛出异常即可中止构建：

```php
#[Validate]
public function validate(): void
{
    if (php::getPHPVersionID() < 80000 && getenv('SPC_SKIP_PHP_VERSION_CHECK') !== 'yes') {
        throw new ValidationException('This extension requires PHP 8.0 or later');
    }
}
```

## Artifact 注解

Artifact 类位于 Registry 的 `artifact.psr-4` 映射下（`core` 中为 `Package\Artifact` → `src/Package/Artifact/`）。它们的方法按名称绑定到 artifact；类加载时 artifact 必须存在。

### 下载回调

| 注解 | 参数 | 回调约定 |
|---|---|---|
| `#[CustomSource]` | `string $artifact_name` | `fn(Artifact $artifact, ArtifactDownloader $downloader): DownloadResult` |
| `#[CustomBinary]` | `string $artifact_name`、`string[] $support_os` | 相同，但用于列出的宿主机平台 |
| `#[CustomSourceCheckUpdate]` | `string $artifact_name` | `fn(ArtifactDownloader $downloader, ?string $old_version): CheckUpdateResult` |
| `#[CustomBinaryCheckUpdate]` | `string $artifact_name`、`string[] $support_os` | 相同，但用于列出的宿主机平台 |

`support_os` 条目是宿主机平台字符串：`linux-x86_64`、`linux-aarch64`、`macos-x86_64`、`macos-aarch64`、`windows-x86_64`。它们会被校验为 `os-arch` 形式，且 `os` 只能是 `windows/linux/macos`；`darwin-*` 会被拒绝。

```php
#[CustomBinary('llvm-tools', ['linux-x86_64', 'linux-aarch64'])]
public function downBinary(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult
{
    $base = $artifact->getBinaryDownloadConfig()['base-url'];
    // ... download and verify ...
    return DownloadResult::archive($filename, ['url' => $url], extract: '{pkg_root_path}/llvm-tools', verified: true, version: $version);
}
```

方法选择由注解决定；artifact 配置的 `func` 字段会被 schema 校验器接受，但当前实现中的 `ArtifactLoader` 和 `ArtifactDownloader` 不会读取它。不要依赖它选择方法。

### 解压回调

| 注解 | 参数 | 回调约定 |
|---|---|---|
| `#[SourceExtract]` | `string $artifact_name` | `fn(Artifact $artifact, string $source_file, string $target_path): void` |
| `#[BinaryExtract]` | `string $artifact_name`、`string[] $platforms = []` | `fn(Artifact $artifact, string $source_file, string $target_path, string $platform): void` |
| `#[AfterSourceExtract]` | `string $artifact_name` | `fn(string $target_path)` |
| `#[AfterBinaryExtract]` | `string $artifact_name`、`string[] $platforms = []` | `fn(string $target_path, string $platform)` |

空平台列表表示“所有平台”。extract 回调会完全接管解压；after-extract 回调按注册顺序运行，并接收解析后的目标路径。路径规则见[自定义 Artifact](./custom-artifact)。

## Doctor 注解

这里列出 Doctor 注解以求完整。它们的行为和当前限制见 [Doctor 模块](../doctor-module)。

| 注解 | 参数 | 说明 |
|---|---|---|
| `#[CheckItem]` | `string $item_name`、`?string $limit_os = null`、`int $level = 100`、`bool $manual = false` | 检查回调不接收参数，返回 `null` 或 `CheckResult`；`level` 越大越先运行；`limit_os` 与 `PHP_OS_FAMILY` 比较；`manual` 当前执行器未使用 |
| `#[FixItem]` | `string $name` | 修复回调通过 `ApplicationContext` 调用，以检查项的原始 fix 参数作为上下文 |
| `#[OptionalCheck]` | `array $check`（一个 callable） | 类级或方法级；返回 false 时跳过该检查 |

```php
#[CheckItem('if cmake version >= 3.22', limit_os: 'Linux', level: 100)]
public function checkCmake(): ?CheckResult
{
    // return null to skip, CheckResult::ok(), or CheckResult::fail('message', 'install cmake')
}

#[FixItem('install cmake')]
public function fixCmake(): bool
{
    // invoked only when the check fails and a fix is requested
    return true;
}
```

::: warning
代码库中**不存在** `#[AsCheckItem]` 和 `#[AsFixItem]`。实际的 attribute 类是 `StaticPHP\Attribute\Doctor\CheckItem` 和 `StaticPHP\Attribute\Doctor\FixItem`，写作 `#[CheckItem]` 和 `#[FixItem]`。
:::
