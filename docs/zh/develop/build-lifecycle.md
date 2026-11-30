# 构建生命周期

本页说明从执行构建命令到生成 buildroot 之间发生了什么：解析了哪些 package、下载/解压/构建的顺序、library、extension 或 target 会运行哪些 stage，以及 hook 在哪里触发。

## 入口命令

多个命令最终进入同一流水线：

| 命令 | 范围 |
|---|---|
| `build:<target>`（例如 `build:php-cli`、`build:curl`） | 构建一个 target 及其全部依赖 |
| `build:libs <libraries>` | 直接构建一个或多个 library package |
| `install-pkg <packages>` | 安装已声明的 artifact；没有二进制时从源码构建 |
| `craft` | 根据 `craft.yml` 运行流水线 |
| `download` / `extract` | 独立的 artifact 工具；不运行 package 构建循环 |

`build:*` 和 `build:libs` 调用 `PackageInstaller::run()`，也就是下面描述的流水线。`download` 和 `extract` 适合在不重新构建的情况下调试失败的 artifact。

## 流水线

```text
PackageInstaller::run()
│
├─ 1. resolvePackages()
│     ├─ #[ResolveBuild] on each target adds extra dependencies
│     ├─ DependencyResolver builds the package graph
│     ├─ toolchain packages are prepended when something is compiled
│     └─ 'tools' dependencies are prepended so they install first
│
├─ 2. validatePackagesBeforeBuild()
│     ├─ extension OS support (php-extension.os)
│     └─ library must have a build stage or a platform binary
│
├─ 3. download artifacts (unless --no-download)
│     ├─ build packages prefer source
│     ├─ packages without a build stage force their platform binary
│     └─ tools may be downloaded as binaries
│
├─ 4. extractSourceArtifacts()
│     └─ php-src is extracted first, then other sources
│
├─ 5. validatePackage() (#[Validate]) for every package
│
├─ 6. for each package in dependency order
│     ├─ not a build package + platform binary → installBinary()
│     └─ has source and a build stage (or is a build package) → buildPackage()
│           ├─ #[PatchBeforeBuild] for non-virtual targets
│           ├─ runStage('build')
│           │     BeforeStage hooks → build callback → AfterStage hooks
│           ├─ install the package license (config `license`)
│           ├─ record the tool version (tool packages built from source)
│           └─ write the install stamp
│
├─ 7. emitPostInstallEvents()
│     ├─ runStage('postInstall') for packages that define it
│     └─ export license files to buildroot/license
│
├─ 8. ensure required tools; warn about missing toolchain packages
└─ 9. write buildroot/build-manifest.json
```

`--with-suggests`（`-L`/`-E`）会在解析前把 `suggests` 条目提升为依赖。`--with-packages` 添加显式 package。仅作为依赖被解析的 package，在存在平台二进制时会从二进制安装；显式传给 `build:libs` 或作为 target 选中的 package 则始终从源码构建。

## 各类 package 的 stage

### Library 和 Tool package

当 OS 与宿主机匹配时，`#[BuildFor('OS')]` 把方法注册为 package 的 `build` stage。Recipe 可以用 `#[Stage]` 注册额外 stage，library 在 pack 模式下还有 `packPrebuilt`。

```text
build:libs zlib
  resolve → download → extract → validate
  package zlib:
    PatchBeforeBuild hooks
    build
      BeforeStage('zlib', 'build')
      zlib build callback (configure/make or CMake)
      AfterStage('zlib', 'build')
    license + install stamp
```

构建 executor（`UnixAutoconfExecutor`、`UnixCMakeExecutor`、`WindowsCMakeExecutor`）负责 configure、编译，并安装到 package 的 `buildroot` 前缀。Library 的 `getInstallFiles()` 由 `static-libs`、`headers`、`pkg-configs` 和 `static-bins` 推导；tool 声明 `tool.provides`。如果这些产物存在且 install stamp 匹配，后续运行会跳过构建（`isInstalled()`）。

### Extension package

在 Linux 和 macOS 上，配置允许共享构建的扩展会获得一个基于 phpize 的默认 `build` stage。它的内部步骤本身也是 stage，因此可以被 hook：

```text
ext-<name>:
  PatchBeforeBuild hooks
  build
    BeforeStage('ext-<name>', 'build')
    buildSharedForUnix
      phpizeForUnix      ← BeforeStage/AfterStage hooks
      configureForUnix   ← BeforeStage/AfterStage hooks
      makeForUnix        ← BeforeStage/AfterStage hooks
    AfterStage('ext-<name>', 'build')
```

静态扩展则在 PHP target 内部编译：在 `buildconf` 之前，target 会把每个扩展的源码根目录链接到 `php-src/ext/{name}`；target 的 `configure` 接收 `--enable-*` 参数，`make` 把扩展编译进 PHP。需要修补编译树的扩展类使用 `getBuildDir()`；`getSourceDir()`/`getSourceRoot()` 仍是 artifact 源码。

Windows 上没有默认的 phpize 构建 stage；扩展由 PHP target 在源码树内构建。

### PHP target

`php` target（由 `php-cli`、`php-fpm`、`php-micro`、`php-cgi`、`php-embed` 和 `frankenphp` 共享）拥有最大的 stage 图：

```text
php (Unix):
  BeforeStage('php', 'build')      hardcoded INI, source sync, extension patches
  build
    buildconfForUnix
    configureForUnix
    makeForUnix
    unixBuildSharedExt
  postInstall
    smokeTestForUnix
      smokeTestCliForUnix
      smokeTestCgiForUnix
      smokeTestMicroForUnix
      smokeTestEmbedForUnix

php (Windows):
  build
    buildconfForWindows
    configureForWindows
    makeForWindows
  postInstall
    smokeTestForWindows
```

`frankenphp` 是建立在 embed SAPI 之上的独立 Go 二进制：它的 `build` stage 调用 `buildFrankenphpForUnix`/`buildFrankenphpForWindows`。在 Unix 上，对应的 smoke test 紧接构建之后运行；在 Windows 上，它与其他 SAPI 一样从 `postInstall` 运行。交叉构建会跳过后安装 smoke test，因为生成的二进制无法在构建宿主机上运行。

## Hook 与生命周期

| Hook | 触发时机 |
|---|---|
| `#[PatchBeforeBuild]` | 每次构建一次，在 `build` 之前、源码解压和 `#[Validate]` 之后 |
| `#[BeforeStage('pkg', 'stage')]` | 在 stage 回调之前，每次 `runStage()` 调用都会触发 |
| `#[AfterStage('pkg', 'stage')]` | 在 stage 回调之后；接收 `return_value` |
| `#[Validate]` | 下载/解压之后、构建循环之前 |
| `#[Info]` | 安装器为即将构建的 package 打印构建选项时 |
| `#[AfterSourceExtract]` / `#[AfterBinaryExtract]` | Artifact 解压期间，在 package 校验/构建之前 |

Hook 可以定位任何已注册的 stage，包括上面的内部步骤（`buildconfForUnix`、`configureForUnix`、`makeForUnix`、`phpizeForUnix` 等）。注册顺序、`only_when_package_resolved` 和 `#[ConditionalOn]` 见[生命周期 Hook](./extending/lifecycle-hooks)。

## 平台选择

`#[BuildFor('OS')]` 将值与运行 `spc` 的进程的 `PHP_OS_FAMILY` 比较，`Package::addBuildFunction()` 只为该宿主机把方法安装为 `build` stage。影响：

- 只有 `#[BuildFor('Windows')]` 的 recipe 在 Linux 上运行 `spc` 时没有 `build` stage；`build:libs` 会拒绝它，`install-pkg` 只能使用平台二进制。
- 选择依据是**宿主机**，而不是 `SPC_TARGET`。交叉构建仍然运行宿主机 OS 的构建方法；请在方法内部使用 `SystemTarget::getTargetOS()`/`getTargetArch()` 处理目标特定标志。
- Stage 列表在启动时校验。指向不存在 stage 的 hook 会报错，除非目标 package 在当前 OS 上没有构建函数；这使平台特定的 hook 声明在其他平台仍可加载。

## 失败与恢复

- 失败的 stage 抛出 `SPCException`；package 类、stage 名称和调用链会附加到错误上，异常处理器会打印 package/stage 上下文。可用时，executor 会把 `config.log`、`CMakeError.log`、`CMakeOutput.log` 和 `CMakeConfigureLog.yaml` 复制到 `log/`。
- `#[PatchBeforeBuild]` 可以通过返回 `true` 写入 `.spc-patched` 标记，避免下一次运行重复应用一次性补丁。部分完成或失败的构建不应写入该标记。
- 成功构建会写入 install stamp；下一次运行会跳过声明产物和 stamp 仍然匹配的 package。要强制重建，请删除 package 产物或运行 `spc reset`（默认删除 `buildroot/` 和 `source/`；需要时加 `--with-pkgroot` 和/或 `--with-download`）。
- `build-manifest.json` 记录本次运行的已解析 package、版本、target 和构建选项；只有在至少构建一个 package 时才写入，因此纯安装不会覆盖已有 manifest。

## 检查流水线

```bash
# All stages and the class/method behind them
bin/spc dev:dump-stages "php,ext-redis,zlib" /tmp/stages.json

# Config, artifact, cache, and annotation metadata for a package
bin/spc dev:info php

# Is a package already considered installed?
bin/spc dev:is-installed zlib
```

生成的 `buildroot/build-manifest.json` 和 `log/` 下的日志是真实运行实际行为的最佳记录。
