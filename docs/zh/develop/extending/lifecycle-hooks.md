# 生命周期 Hook

Hook 让某个 package 类能够观察或修补另一个 package 的构建，而无需修改那个 package。StaticPHP 有两类 hook：

- **Stage hook**（`#[BeforeStage]`、`#[AfterStage]`）包围任意 package 的任意已注册 stage。
- **Patch hook**（`#[PatchBeforeBuild]`）在 package 的 `build` stage 之前运行一次。

Artifact 解压 hook（`#[AfterSourceExtract]`、`#[AfterBinaryExtract]` 等）是另一类，见[自定义 Artifact](./custom-artifact)。

## Hook 的触发时机

Package 构建路径如下：

```text
PackageInstaller::run()
  resolve packages
  download artifacts
  extract sources
  validatePackage()                         # #[Validate]
  for each package in dependency order:
    install a platform binary, or buildPackage():
      emitPatchBeforeBuild()                # #[PatchBeforeBuild]
      runStage('build')
        before hooks                        # #[BeforeStage('pkg', 'build')]
        build callback                      # #[BuildFor] / #[Stage('build')]
        after hooks                         # #[AfterStage('pkg', 'build')]
      install license
      write install stamp
  post-install events
    runStage('postInstall') for packages that define it
  write build manifest
```

每次调用 `Package::runStage()`——包括从构建方法内部发起的调用——都会触发该 stage 的 hook。例如 PHP target 会把 `buildconfForUnix`、`configureForUnix`、`makeForUnix` 和 `unixBuildSharedExt` 作为独立 stage 运行，因此定位到 `'php'`/`'configureForUnix'` 的 hook 会在 `buildconf` 与实际 configure 步骤之间触发。默认共享扩展构建也会把 `phpizeForUnix`、`configureForUnix` 和 `makeForUnix` 作为 stage 调用。

`#[PatchBeforeBuild]` 比 stage hook 更早触发：在源码解压和 `#[Validate]` 之后、`build` stage 之前，并且只针对非 virtual target。它不会为 `postInstall` 或内部 stage 触发。

## Hook 的方法签名

Hook 没有固定签名。它们通过 `ApplicationContext::invoke()` 调用，参数按以下顺序解析：

1. 按类型名匹配 context 数组。
2. 按参数名匹配 context 数组。
3. 按类型从 DI 容器解析。
4. 参数的默认值。
5. 如果参数可为 null，则为 `null`。
6. 否则抛出异常。

Context 总是同时以 `Package::class` 和具体 package 类包含 package 实例，并包含调用方传给 `runStage()` 的键。`#[AfterStage]` 还会添加 `return_value`。

典型形式：

```php
// Only the package object.
#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void { /* ... */ }

// Inject services as well.
#[BeforeStage('php', [php::class, 'makeForUnix'], 'ext-intl')]
public function forceLocale(PackageInstaller $installer): void { /* ... */ }

// Receive the result of the stage callback.
#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg, mixed $return_value = null): void { /* ... */ }
```

`BeforeStage` 和 `AfterStage` 的返回值会被忽略。对于 `#[PatchBeforeBuild]`，返回 `true` 会把源码标记为已修补（见下文）。

::: tip
Context 中的 package 对象是框架的 package 实例，不一定是 hook 的 `$this`。如果 recipe 类没有继承 `Package`，请使用注入的参数调用 `getSourceDir()` 等方法。
:::

## Hook 的注册、合并与顺序

一个 package/stage 对的所有 hook 都按注册顺序存储在一个扁平列表中。注册发生在 Registry 加载期间：

1. 先加载 `core`。
2. 在 Vendor 模式下，接着加载工作目录的 `spc.registry.yml`。
3. 之后按给定顺序加载 `SPC_REGISTRIES` 中列出的 Registry。

在一个 Registry 内，`psr-4` package 目录按目录项顺序递归扫描（对 core 树实际上就是字母顺序），类按方法声明顺序注册 hook。随后回调按该顺序追加。

**没有优先级、没有排序、没有去重。** 两个类 hook 同一个 stage 时按注册顺序运行。不要把跨 package 的顺序当作稳定契约：core 的扫描顺序是实现细节。当顺序重要时，把工作合并到一个 hook 中，或者使用 `only_when_package_resolved`/`#[ConditionalOn]` 让各 hook 相互独立。

Registry 在启动时由 `Registry::resolve()` 校验：

- Hook 指向未知 package 会抛 `RegistryException`。
- Hook 指向目标 package 上不存在的 stage 会抛 `RegistryException`，除非该目标 package 在当前 OS 上没有构建函数（例如在 Linux 上检查仅 Windows 的 stage）。
- 未知的 `only_when_package_resolved` package 会抛 `RegistryException`。

由于这些检查，面向平台特定 stage 的 hook 必须使用类/方法注册中存在的 stage 名，并用 `only_when_package_resolved` 或运行时平台检查加以保护。

### `only_when_package_resolved`

`#[BeforeStage]`/`#[AfterStage]` 的第三个参数是 package 名称。除非该 package 属于当前构建的已解析集合，否则 hook 在分发时会被跳过：

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
#[PatchDescription('Patch clickhouse config.m4 before buildconf')]
public function patchBeforeBuildconf(): void
{
    // Only runs when ext-clickhouse is being built.
}
```

这通常比在 hook 内部检查配置或环境变量更好：package 不存在时 hook 根本不会被调用。

### `#[ConditionalOn]`

`#[ConditionalOn(SomeClass::class)]` 通过 DI 绑定过滤 stage hook。仅当列出的每个类都绑定在容器中时，hook 才运行：

```php
#[ConditionalOn(PgoContext::class)]
#[BeforeStage('php', 'build')]
public function injectPgoFlags(PgoContext $ctx): void { /* ... */ }
```

类级和方法级 `#[ConditionalOn]` 注解会合并；多个注解之间是 AND 关系。这对于只在激活时才绑定服务的可选子系统很有用。

## `#[PatchBeforeBuild]` 详解

`#[PatchBeforeBuild]` 是 package 级 hook，而不是 stage hook。它在 `PackageBuilder::buildPackage()` 中、`runStage('build')` 之前运行，此时 package 已确认需要构建。它的 context 只包含 package 实例。

```php
#[PatchBeforeBuild]
#[PatchDescription('Replace SODIUM_STATIC define guard with unconditional #if 1 for MSVC static linking')]
public function patchBeforeBuild(LibraryPackage $lib): void
{
    spc_skip_if(SystemTarget::getTargetOS() !== 'Windows', 'This patch is only for Windows builds.');
    FileSystem::replaceFileStr($lib->getSourceDir() . '/src/libsodium/include/sodium/export.h', '#ifdef SODIUM_STATIC', '#if 1');
}
```

补丁只应用一次的语义：

- 如果 `{source_dir}/.spc-patched` 存在，整个 patch 步骤会被跳过。
- 如果某个 patch 回调返回 `true`，框架会写入 `.spc-patched`。
- 多个回调会在同一次调用中全部运行；标记只影响之后的构建，不影响本次剩余回调。
- 不返回任何值（`null`）表示“不写标记”。只有幂等、绝不能重复应用的补丁（例如第二次应用会破坏文件的一次性字符串替换）才应返回 `true`。
- 标记位于已解压的源码目录中，因此重新解压源码会删除它。

一次性源码修改使用 `#[PatchBeforeBuild]`。如果补丁需要在每次构建尝试时运行，或者必须观察 package 的构建标志/状态，请使用 `#[BeforeStage('pkg', 'build')]`。

## 常见模式

### 围绕单次构建修补 `config.m4`

`phar` 扩展只在共享构建期间修补 `config.m4`，然后恢复：

```php
#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void
{
    FileSystem::replaceFileStr(
        "{$pkg->getBuildDir()}/config.m4",
        ['$ext_dir/phar.1', '$ext_dir/phar.phar.1'],
        ['${ext_dir}phar.1', '${ext_dir}phar.phar.1']
    );
}

#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg): void
{
    FileSystem::replaceFileStr(
        "{$pkg->getBuildDir()}/config.m4",
        ['${ext_dir}phar.1', '${ext_dir}phar.phar.1'],
        ['$ext_dir/phar.1', '$ext_dir/phar.phar.1']
    );
}
```

这种模式需要两个 hook：`BeforeStage` 应用修改，`AfterStage` 撤销修改，以便下一次构建（或另一个 SAPI）看到原始文件。

### 在 `buildconf` 之前修补 PHP 源码树

需要在 `php-src` 本身做修改的扩展会 hook target 的 stage，并使用注入的 installer：

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
public function patchBeforeBuildconf(PackageInstaller $installer): void
{
    $php_src = $installer->getTargetPackage('php')->getSourceDir();
    FileSystem::replaceFileStr("{$php_src}/build/php.m4", 'PKG_CHECK_MODULES(', 'PKG_CHECK_MODULES_STATIC(');
}
```

当 target 是扩展自己的源码树目录时（如 `phar` 示例），改用 `getBuildDir()`：它解析到 PHP 构建实际编译的树。

### 注入编译标志

在 before hook 中修改的环境变量对后续 stage 可见：

```php
#[BeforeStage('php', [php::class, 'makeForUnix'], 'ext-intl')]
public function forceLibcxxLocaleBeforePhpHeaders(): void
{
    $cxxflags = getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS') ?: '';
    GlobalEnvManager::putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS=' . trim("{$cxxflags} -include locale"));
}
```

### Stage 之后的修复

`#[AfterStage]` 适合移动或复制产物、恢复文件，或校验 stage 生成的构建产物。请保持幂等：构建失败后 stage 可能再次运行。

## Artifact hook 不同

Artifact 解压 hook 绑定到 Artifact，而不是 package stage。它们在 `ArtifactExtractor::extract()` 期间运行：

```text
custom source download → extractSource()
  #[SourceExtract] or standard extraction
  #[AfterSourceExtract] hooks
```

```text
custom binary download → extractBinary()
  #[BinaryExtract] or standard extraction
  #[AfterBinaryExtract] hooks
```

它们通过 `#[AfterSourceExtract('artifact-name')]` / `#[AfterBinaryExtract('artifact-name', ['platform'])]` 注册，不受 stage hook 顺序影响。参见[自定义 Artifact](./custom-artifact)。
