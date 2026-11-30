# 扩展 StaticPHP

StaticPHP 通过 **Registry（注册表）** 进行扩展。一个 Registry 由一个声明文件（`spc.registry.yml`）、它指向的 YAML package/artifact 定义以及 PHP 类组成。下面三种扩展方式最终都会进入同一套加载器：先加载 `core` Registry，再加载可选 Registry，所有 package 定义合并为一张构建图。

添加 package 有三种实用方式：

| 方式 | 代码位置 | 加载方式 | 适用场景 |
|---|---|---|---|
| 贡献到 core | StaticPHP 仓库中的 `src/Package/` 和 `config/pkg/` | 内置 `core` Registry（根目录 `/spc.registry.yml`） | 应随 StaticPHP 一起分发并由上游维护的 package |
| 外部 Registry | 任意目录；通过 `SPC_REGISTRIES` 传入声明文件 | 在 `core` 和工作目录 Registry 之后加载 | 不宜上游化的私有、内部或实验性 package |
| Vendor 模式 | 一个 Composer 库，加上使用方项目根目录的 Registry 文件 | `spc_mode()` 识别 `vendor/` 安装；加载工作目录的 `spc.registry.yml` | 跨项目复用构建逻辑，或作为 Composer 包分发 |

::: tip
三种方式使用相同的 Package 和 Artifact schema。在它们之间迁移 package，主要只是改变文件位置和 Registry 接线，而不是重写。
:::

## 方式一：贡献到 core

直接在 StaticPHP 检出目录中添加或修改文件：

- `config/pkg/ext/` 用于 PHP 扩展，`config/pkg/lib/` 用于库，`config/pkg/target/` 用于构建目标，`config/pkg/tool/` 用于宿主机工具。
- 仅当 Artifact 被多个 package 共用，或需要复杂/自定义行为时，才使用 `config/artifact/`。
- `src/Package/<Type>/` 用于 recipe 类（构建命令、补丁、hook、自定义 configure 参数）。

根目录的 `spc.registry.yml` 已经把 `Package` 命名空间映射到 `src/Package/`，因此新类会被 PSR-4 自动发现。类通过 `#[Library]`、`#[Extension]`、`#[Target]` 或 `#[Tool]` 注解与 package 匹配；YAML 定义必须已经存在，且 `type` 匹配。

当 package 具有普遍价值并且你打算提交 PR 时使用这种方式。请先阅读[贡献指南](/zh/contributing/)，提交前运行 `bin/spc dev:lint-config` 和 `composer cs-fix`。

## 方式二：外部 Registry

外部 Registry 是一个自包含目录，包含一个声明文件：

```text
my-spc-packages/
├── spc.registry.yml
├── config/
│   └── mylib.yml
└── src/
    └── MyLib.php
```

`spc.registry.yml`：

```yaml
name: my-spc-packages
package:
  config:
    - config/mylib.yml
  psr-4:
    MyExtension: src
```

`config/mylib.yml`：

```yaml
mylib:
  type: library
  artifact:
    source:
      type: url
      url: 'https://example.com/mylib-1.0.0.tar.gz'
  headers:
    - mylib.h
  static-libs:
    - libmylib.a
  pkg-configs:
    - mylib
```

`src/MyLib.php`：

```php
<?php

declare(strict_types=1);

namespace MyExtension;

use StaticPHP\Attribute\Package\BuildFor;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\Package\LibraryPackage;
use StaticPHP\Runtime\Executor\UnixCMakeExecutor;

#[Library('mylib')]
class MyLib
{
    #[BuildFor('Linux')]
    #[BuildFor('Darwin')]
    public function build(LibraryPackage $lib): void
    {
        UnixCMakeExecutor::create($lib)->build();
        $lib->patchPkgconfPrefix(['mylib.pc']);
    }
}
```

将 `SPC_REGISTRIES` 指向一个或多个 Registry 声明文件（以 `:` 分隔，类似 `PATH`），然后运行常规构建：

```bash
SPC_REGISTRIES=/absolute/path/my-spc-packages/spc.registry.yml \
  bin/spc build:libs mylib
```

注意：

- Registry 文件内的路径相对于该文件解析，因此外部目录可以放在任何位置。
- 外部 Registry 在 `core` 之后加载。Package 名称是全局的，不按 Registry 命名空间隔离：请使用唯一名称，最好带 vendor 前缀，以免与 core package 冲突。
- **不支持**从外部 Registry 重新定义已有的 core package。当前加载器不会拒绝重名，但类合并结果以及由此产生的构建行为不在任何兼容性保证范围内。
- 如果该 Registry 带有自己的 Composer 依赖，请设置 `autoload`，以便在扫描 package 类之前加载它们；该路径必须存在，否则加载会失败。
- `SPC_REGISTRIES` 必须在每次调用时提供，不会被持久化。

## 方式三：Vendor 模式

Vendor 模式适用于把 StaticPHP 作为库使用的项目：

```bash
composer require crazywhalecc/static-php-cli
```

当 StaticPHP 安装在 `vendor/` 下时，会切换到 Vendor 模式；除了 `core` 之外，它还会从**当前工作目录**（使用方项目根目录）加载 `spc.registry.yml`。把这个 Registry 放在你的项目中，并让它指向你的 Composer 包或源码树提供的类和配置：

```text
my-project/
├── composer.json
├── spc.registry.yml
├── config/mylib.yml
├── src/MyLib.php
└── vendor/
    ├── autoload.php
    └── crazywhalecc/static-php-cli/
```

```yaml
# my-project/spc.registry.yml
name: my-project
autoload: vendor/autoload.php

package:
  config:
    - config/mylib.yml
  psr-4:
    MyExtension: src
```

由于 Registry 的 `autoload` 是项目的 `vendor/autoload.php`，你的类由 Composer 加载，Registry 扫描器只需要发现它们。在项目根目录运行 Composer 提供的二进制：

```bash
vendor/bin/spc build:libs mylib
```

如果构建逻辑位于单独的 Composer 库中，请在该库内附带它的 `config/` 和 `src/`，并让使用方项目根目录的 Registry 以**项目根目录 Registry** 为基准的相对路径列出它们，例如 `vendor/acme/spc-packages/config/`。库自身的 `spc.registry.yml` 不会被自动加载，因为 Vendor 模式检测读取的是工作目录，而不是每个已安装的包。

## 最小端到端示例

上面的示例已经包含三个必要组成部分。完整流程是：

1. 在 YAML 中定义 package（`config/mylib.yml`）——类型、artifact、产物。
2. 编写 recipe 类（`src/MyLib.php`）——`#[Library('mylib')]` 加上每个 OS 的 `#[BuildFor]` 方法。
3. 声明 Registry（`spc.registry.yml`）——配置路径和 PSR-4 命名空间。
4. 让 Registry 可见：`SPC_REGISTRIES=...` 或 Vendor 模式的项目根 Registry。
5. 运行 `bin/spc build:libs mylib`（或 `vendor/bin/spc build:libs mylib`）。

对于扩展，流程相同，但 package 名称必须以 `ext-` 开头，类型为 `php-extension`，并通过 PHP target 构建：

```bash
SPC_REGISTRIES=/absolute/path/my-spc-packages/spc.registry.yml \
  bin/spc build:php "myext" --build-cli
```

类细节见[编写 Package 类](./package-classes)，所有注解见[注解参考](./annotations)，hook 顺序见[生命周期 Hook](./lifecycle-hooks)，服务访问见[依赖注入](./dependency-injection)，`type: custom` 见[自定义 Artifact](./custom-artifact)。
