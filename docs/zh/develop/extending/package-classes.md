# 编写 Package 类

对于只需要下载和标准构建的 package，YAML 已经足够。当构建需要命令、源码修补、校验、自定义 configure 参数或生命周期 hook 时，才需要 PHP **package 类**。

Package 类就是普通 PHP 类，其公共方法带有 package 注解。Registry 加载器会扫描配置的 PSR-4 目录，在需要时 require 文件，并调用 `PackageLoader::loadFromClass()`。YAML 定义必须已经存在：注解引用了未定义的 package 名称（或类的注解类型与 YAML `type` 不匹配）会中止 Registry 加载并抛出异常。

## 类的位置与命名

在 `core` Registry 中，package 类使用 `Package\` 命名空间，Composer 将其映射到 `src/Package/`：

| Package 类型 | 目录 | 示例类 | 示例文件 |
|---|---|---|---|
| `library` | `src/Package/Library/` | `Package\Library\brotli` | `src/Package/Library/brotli.php` |
| `php-extension` | `src/Package/Extension/` | `Package\Extension\redis` | `src/Package/Extension/redis.php` |
| `target` / `virtual-target` | `src/Package/Target/` | `Package\Target\php` | `src/Package/Target/php.php` |
| `tool` | `src/Package/Tool/` | `Package\Tool\pkgconfig` | `src/Package/Tool/pkgconfig.php` |

被扫描目录内的路径必须与命名空间后缀匹配。对于映射为

```yaml
package:
  psr-4:
    Acme\Spc: vendor/acme/spc-packages/src
```

的外部 Registry，类 `Acme\Spc\Library\Mylib` 必须位于 `vendor/acme/spc-packages/src/Library/Mylib.php`。如果类无法自动加载，扫描器也支持显式的 `classes` 映射：

```yaml
package:
  classes:
    Acme\Spc\Library\Mylib: vendor/acme/spc-packages/src/Library/Mylib.php
```

`psr-4` 通过拼接命名空间、相对目录和文件 basename 生成类名，因此文件名与类名必须完全一致（包括大小写）。对于外部 Registry，加载器可以自行 `require` 文件；对于 `core`，Composer 自动加载器已经处理。

## 两种 recipe 类结构

### 普通 recipe 类

大多数 core recipe 是普通类。框架的 package 实例会传给 build/hook 方法：

```php
#[Library('mylib')]
class Mylib
{
    #[BuildFor('Linux')]
    public function build(LibraryPackage $lib): void
    {
        // $lib is the framework LibraryPackage instance
    }
}
```

当 recipe 只需要围绕注入的 package 做无状态辅助工作时，使用普通类。此时 `$this` 是 recipe 对象，而不是 package，因此所有 package 状态（`getSourceDir()`、`getLibDir()`、构建标志、outputs）都必须来自注入的参数。

### Package 子类

类也可以继承对应的 package 类。加载器随后会用 `(string $name, string $type)` 将它构造为 package 实例，并把 stage 绑定到 `$this`：

```php
#[Extension('myext')]
class myext extends PhpExtensionPackage
{
    #[CustomPhpConfigureArg('Linux')]
    public function configure(bool $shared): string
    {
        // $this is the PhpExtensionPackage; helpers such as isBuildStatic() are available
        return '--enable-myext' . ($shared ? '=shared' : '');
    }
}
```

这是可选的。继承 `Package` 的子类必须保持与 `(string $name, string $type)` 兼容的构造函数；加载器创建 package 实例时会调用它。不要在 recipe 中直接实例化 package 类——请使用 `PackageLoader::getPackage()` 或类型化 getter（`getLibraryPackage()`、`getTargetPackage()`、`getPhpExtensionPackage()`），或者注入 `PackageInstaller` 并向它索取已解析的 package。

## 带注释的 Library 类

`core` 中的 `brotli` recipe 在 Linux/macOS 使用 CMake，在 Windows 使用另一条路径：

```php
<?php

declare(strict_types=1);

namespace Package\Library;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Runtime\Executor\UnixCMakeExecutor;
use StaticPHP\Runtime\Executor\WindowsCMakeExecutor;
use StaticPHP\Util\FileSystem;

// 1. Declare the package this class implements. The YAML config must define
//    brotli with type: library, otherwise Registry loading fails.
#[Library('brotli')]
class brotli
{
    // 2. One build method per host OS family. Only Darwin/Linux/Windows are valid.
    #[BuildFor('Windows')]
    public function buildWin(LibraryPackage $package): void
    {
        WindowsCMakeExecutor::create($package)->build();
    }

    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(LibraryPackage $lib): void
    {
        // 3. Executors configure, compile, and install into buildroot. Anything the
        //    build system does not install correctly is fixed here.
        UnixCMakeExecutor::create($lib)
            ->setBuildDir($lib->getSourceDir() . '/build-dir')
            ->addConfigureArgs('-DBROTLI_DISABLE_TESTS=ON')
            ->build();

        // 4. pkg-config prefix rewriting is the standard post-install step for
        //    libraries that other packages consume through pkg-config.
        $lib->patchPkgconfPrefix(['libbrotlicommon.pc', 'libbrotlidec.pc', 'libbrotlienc.pc'], PKGCONF_PATCH_PREFIX);

        // 5. Extra fixups are plain PHP/shell operations.
        FileSystem::replaceFileLineContainsString(
            $lib->getLibDir() . '/pkgconfig/libbrotlidec.pc',
            'Libs: -L${libdir} -lbrotlidec',
            'Libs: -L${libdir} -lbrotlidec -lbrotlicommon'
        );
        shell()->cd($lib->getLibDir())->exec('ln -sf libbrotlicommon.a libbrotli.a');
    }
}
```

类不需要覆盖所有 OS。如果某个 package 没有针对当前宿主机的 `#[BuildFor]` 方法，它就没有 `build` stage，无法在该宿主机上构建（`build:libs` 会报错“does not define build process for current OS”）。如果某个平台不受支持，可以不写该方法并让 package 明确失败，或者在 Artifact 中声明平台二进制。

## 带注释的 Extension 类

扩展在 PHP 内部构建。因此大多数 recipe 使用 `#[CustomPhpConfigureArg]` 提供 configure 参数，并使用 hook 在 `buildconf`/`configure`/`make` 之前修补源码树：

```php
<?php

declare(strict_types=1);

namespace Package\Extension;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\CustomPhpConfigureArg;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\Package\PatchDescription;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;

// 1. 'clickhouse' expands to the package name 'ext-clickhouse'.
#[Extension('clickhouse')]
class clickhouse extends PhpExtensionPackage
{
    // 2. Configure arguments are returned as a string. The callback receives
    //    bool $shared and is DI-invoked, so services can be requested here.
    #[CustomPhpConfigureArg('Darwin')]
    #[CustomPhpConfigureArg('Linux')]
    public function getUnixConfigureArg(bool $shared, PackageInstaller $installer): string
    {
        $arg = '--enable-clickhouse' . ($shared ? '=shared' : '');
        if ($installer->getLibraryPackage('openssl')) {
            $arg .= ' --enable-clickhouse-openssl';
        }
        return $arg;
    }

    // 3. The in-tree source is linked into php-src/ext/{name} before buildconf.
    //    Patch getBuildDir(), not getSourceDir(), when the compiled tree matters.
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
    #[PatchDescription('Remove Darwin -exported_symbol ldflag that breaks static conftests')]
    public function patchBeforeBuildconf(): void
    {
        if ($this->isBuildStatic()) {
            FileSystem::replaceFileStr(
                $this->getBuildDir() . '/config.m4',
                'LDFLAGS="$LDFLAGS -Wl,-exported_symbol,_get_module"',
                ''
            );
        }
    }
}
```

Extension 类的关键点：

- `#[Extension('name')]` 会自动添加 `ext-` 前缀，除非名称已经以它开头。
- `#[CustomPhpConfigureArg('')]`（空 OS）会把方法注册到 Linux、macOS 和 Windows；否则传入 `Linux`、`Darwin` 或 `Windows`。方法必须返回完整的 configure 参数字符串。
- 在 Linux/macOS 上，扩展的默认 `build` stage 是基于 phpize 的共享构建（`phpizeForUnix` → `configureForUnix` → `makeForUnix`），除非 package 配置设置了 `php-extension.build-shared: false`，或者类定义了自己的 stage。
- 静态扩展在 `php` target 内部编译。对于必须命中实际编译树的补丁，使用 `getBuildDir()`；`getSourceDir()`/`getSourceRoot()` 指向 artifact 源码。

## 带注释的 Target 类

Target 负责 CLI 选项、依赖展开和最终构建步骤。一个最小 target 类：

```php
<?php

declare(strict_types=1);

namespace Package\Target;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\InitPackage;
use StaticPHP\Attribute\Package\ResolveBuild;
use StaticPHP\Attribute\Package\Target;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Package\TargetPackage;
use Symfony\Component\Console\Input\InputArgument;

#[Target('my-cli')]
class my_cli extends TargetPackage
{
    // Runs while the Registry is loaded, before any command executes.
    // TargetPackage exposes addBuildOption()/addBuildArgument().
    #[InitPackage]
    public function init(TargetPackage $package): void
    {
        $package->addBuildArgument('extensions', InputArgument::REQUIRED, 'Comma-separated extensions');
    }

    // Returns additional package names that must be resolved for this target.
    #[ResolveBuild]
    public function resolveBuild(TargetPackage $package, PackageInstaller $installer): array
    {
        return array_map(fn (string $ext): string => "ext-{$ext}", parse_comma_list($package->getBuildArgument('extensions')));
    }

    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(TargetPackage $package, PackageInstaller $installer): void
    {
        // Build using resolved packages; read options with $package->getBuildOption().
    }
}
```

Target 必须为当前 OS 提供 `build` stage 才能构建（`addBuildPackage()` 会检查）。继承 `TargetPackage` 的 target 可以使用 `getBuildOption()`/`getBuildArgument()`、`getBuildManifestData()` 及其他 target 辅助方法。`virtual-target` package 使用相同的类机制，但它们是依赖聚合器，通常不需要 recipe 类。

## 构建 executor

Executor 封装已配置的 shell，应用项目的 include/library 路径，并在失败时保存有用的日志。通过 `::create($package)` 创建——package 必须已经拥有 `build` stage，否则构造函数会抛异常。

::: warning
Executor 接受 `LibraryPackage` 或 `ToolPackage`（`TargetPackage` 是 `LibraryPackage`）。它们本身不感知目标 OS：请在 `#[BuildFor]` 方法中选择与平台匹配的 executor，core recipe 就是这样做的。
:::

### `UnixAutoconfExecutor`

```php
UnixAutoconfExecutor::create($lib)
    ->configure('--enable-extra-encodings', '--enable-year2038')
    ->make()
    ->make('install-lib', with_install: false, dir: $lib->getSourceDir() . '/libcharset');
```

| 方法 | 用途 |
|---|---|
| `configure(...$args)` | 使用给定参数加默认参数运行 `./configure` |
| `make($target = '', $with_install = 'install', $with_clean = true, $after_env_vars = [], $dir = null, $concurrency = null)` | 运行 `make clean`（可选）、`make -jN` 和安装目标 |
| `exec(string $cmd)` | 在已配置 shell 中运行任意命令 |
| `optionalPackage(string $name, Closure\|string $true_args, string $false_args = '')` | package 已解析时添加参数，否则使用 fallback 参数 |
| `addConfigureArgs(...$args)` / `removeConfigureArgs(...$args)` | 追加或移除 configure 参数 |
| `setEnv(array $env)` / `appendEnv(array $env)` | 替换或扩展 shell 环境 |

默认参数包括 `--disable-shared --enable-static --prefix={build root} --with-pic --enable-pic`；交叉构建会添加 `--build`/`--host`。

### `UnixCMakeExecutor`

```php
UnixCMakeExecutor::create($lib)
    ->setBuildDir($lib->getSourceDir() . '/build-dir')
    ->addConfigureArgs('-DBUILD_TESTING=OFF')
    ->build();
```

| 方法 | 用途 |
|---|---|
| `build(string $build_pos = '..')` | 根据 `toStep()` 运行 configure、build 和 install |
| `toStep(int $step)` | 在 1（configure）、2（build）或 3（install）后停止 |
| `setBuildDir(string $dir)` | 选择 CMake 构建目录（默认 `{source-root}/build`） |
| `setCustomDefaultArgs(...$args)` | 替换默认 `-D` 参数 |
| `setReset(bool $reset)` | configure 前是否清空构建目录 |
| `addConfigureArgs(...$args)` / `removeConfigureArgs(...$args)` | 追加或忽略 configure 参数 |
| `optionalPackage(...)` | 条件参数，与 autoconf executor 相同 |
| `exec(string $cmd)` / `setEnv()` / `appendEnv()` | 额外命令和环境 |

默认参数使用 `Release`、`BUILD_SHARED_LIBS=OFF`、`POSITION_INDEPENDENT_CODE=ON` 和生成的 toolchain 文件安装到 package 构建根目录。Linux 上 toolchain 会固定 `AR`/`RANLIB`，并把运行时库作为标准库；macOS 上会忽略 `/usr/local`，避免 Homebrew 头文件泄漏进构建。

### `WindowsCMakeExecutor`

```php
WindowsCMakeExecutor::create($lib)
    ->addConfigureArgs('-DENABLE_TESTS=OFF')
    ->build();
```

Windows executor 默认执行两步：`cmake ...` 和 `cmake --build {build-dir} --config Release --target install -jN`。它默认使用 `-A x64`、静态库、`Release` 和 MSVC toolchain 文件。用 `setWorkingDir()` 改变 configure 命令的工作目录；`build()` 不接受参数。`toStep()`、`setBuildDir()`、`setCustomDefaultArgs()`、`setReset()`、`addConfigureArgs()`、`removeConfigureArgs()`、`optionalPackage()`、`setEnv()` 和 `appendEnv()` 与 Unix 上相同。

## 验证新类

```bash
# YAML schema/type check
bin/spc dev:lint-config

# Show the registered stages and the class/method behind them
bin/spc dev:dump-stages "mylib,ext-myext" /tmp/stages.json

# Show config and annotation metadata for a package
bin/spc dev:info mylib

# Build the package on its own
bin/spc build:libs mylib
```

stage dump 是确认 `#[BuildFor]`、`#[Stage]` 和 hook 是否按预期注册的最快方式。所有注解见[注解参考](./annotations)，执行顺序见[生命周期 Hook](./lifecycle-hooks)。
