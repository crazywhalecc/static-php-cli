# 环境变量

本页面的环境变量列表中所提到的所有环境变量都具有默认值，除非另有说明。你可以通过设置这些环境变量来覆盖默认值。

## 环境变量列表

StaticPHP 将环境变量集中到了 `config/env.ini` 文件中，你可以通过修改这个文件来设置环境变量。

我们将 StaticPHP 支持的环境变量分为三种：

- **全局内部环境变量**：在 StaticPHP 启动后即声明，你可以在 StaticPHP 的内部使用 `getenv()` 来获取他们，也可以在启动 StaticPHP 前覆盖。
- **固定环境变量**：在 StaticPHP 启动后声明，你仅可使用 `getenv()` 获取，但无法通过 shell 脚本对其覆盖。
- **配置文件环境变量**：在 StaticPHP 构建前声明，你可以通过修改 `config/env.ini` 文件或通过 shell 脚本来设置这些环境变量。

你可以阅读 [config/env.ini](https://github.com/crazywhalecc/static-php-cli/blob/v3/config/env.ini) 中每项参数的注释来了解其作用（仅限英文版）。

## 自定义环境变量

一般情况下，你不需要修改任何以下环境变量，因为它们已经被设置为最佳值。
但是，如果你有特殊需求，你可以通过设置这些环境变量来满足你的需求（比如你需要调试不同编译参数下的 PHP 性能表现）。

如需使用自定义环境变量，你可以在终端中使用 `export` 命令或者在命令前直接设置环境变量，例如：

```shell
# export 方式
export SPC_CONCURRENCY=4
spc build:php "mbstring,pcntl" --build-cli

# 直接设置方式
SPC_CONCURRENCY=4 spc build:php "mbstring,pcntl" --build-cli
```

或者，如果你需要长期修改某个环境变量，你可以通过修改 `config/env.ini` 文件来实现。

`config/env.ini` 分为三段，其中 `[global]` 全局有效，`[windows]`、`[macos]`、`[linux]` 仅对应的操作系统有效。

例如，你需要修改编译 PHP 的 `./configure` 命令，你可以在 `config/env.ini` 文件中找到 `SPC_CMD_PREFIX_PHP_CONFIGURE` 环境变量，然后修改其值即可。

但如果你的构建条件比较复杂，需要多种 env.ini 进行切换，我们推荐你使用 `config/env.custom.ini` 文件，这样你可以在不修改默认的 `config/env.ini` 文件的情况下，
通过写入额外的重载项目指定你的环境变量。

```ini
; This is an example of `config/env.custom.ini` file,
; we modify the `SPC_CONCURRENCY` and linux default CFLAGS passing to libs and PHP
[global]
SPC_CONCURRENCY=4

[linux]
SPC_DEFAULT_CFLAGS="-O3"
```

## 同时构建多个 PHP SAPI

在 Unix 上，SPC 会在一次 `make` 调用中构建兼容的 CLI、CGI、FPM 和 embed 目标。
`SPC_CONCURRENCY` 限制并发任务数，包括各个目标的链接任务。
手动执行 LLVM PGO 时，SPC 会为每个 SAPI 的性能数据单独调用 `make`。[自动训练](./cli-reference#pgo)时，每轮编译都可以一起构建兼容的目标。

`SPC_CMD_VAR_PHP_MAKE_EXTRA_CFLAGS_LIBPHP` 仅为 libphp 添加额外的编译参数。
在 Linux 上构建共享库时，如果 libtool 分别生成位置无关代码（PIC）目标文件和可执行程序的目标文件，SPC 会将这些参数用于 libphp 的 PIC 目标文件及其链接步骤。
如果无法分开生成这两类目标文件，SPC 会使用指定的参数单独重新构建 libphp。共享扩展仍使用各自的编译参数。

## PGO 训练环境 {#pgo-env}

SPC 会将以下变量传给 `exec:` 指定的程序。[阶段钩子](../develop/build-lifecycle#pgo)可以通过 `$training->env` 获取这些变量。

| 变量 | 值 |
|---|---|
| `SPC_PGO_PHP` | 插桩后的 PHP CLI 路径。 |
| `SPC_PGO_FRANKENPHP` | 构建包含 FrankenPHP 或 `instrumentPgo` 钩子提供该程序时，值为 FrankenPHP 的路径。 |
| `SPC_PGO_JIT` | 指定 `--pgo-jit` 时为 `1`，否则为 `0`。 |

启动子进程时，请保留环境变量，其中包含训练用的 INI 路径、库搜索路径，以及 Clang 使用的 `LLVM_PROFILE_FILE`。等待各进程正常退出，以便它们写入性能数据。
