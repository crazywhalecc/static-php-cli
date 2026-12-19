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
修改优化参数前，请先阅读[性能](../develop/performance)，了解当前编译默认值、参数传递规则和基准测试注意事项。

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

## 构建体积更小的 Linux 静态 CLI

全静态 musl 可执行文件会自动跳过动态符号导出。Linux 构建仍默认使用 `-O3` 并生成位置无关可执行文件（PIE）。

使用默认的 Zig 工具链时，可用 `-Oz` 优先优化体积，或用 `-Os` 进行较温和的优化。请在干净的构建目录中运行命令，让依赖库也使用新的参数。

`SPC_DEFAULT_CFLAGS` 会替换整组默认参数。请保留 `-ffunction-sections -fdata-sections`，让链接器能够移除未使用的代码和数据。以下示例还允许编译器省略帧指针。

```shell
SPC_DEFAULT_CFLAGS="-fPIC -Oz -pipe -fno-plt -fno-semantic-interposition -fstack-clash-protection -ffunction-sections -fdata-sections -Wno-unused-command-line-argument" \
spc build:php "session,mysqli,mysqlnd,openssl,pgsql,sqlite3,zlib" --build-cli
```

以上命令保留了 PIE。添加 `-no-pie` 可去掉静态 PIE 的重定位表，同时也会关闭主程序的地址空间布局随机化保护。

- 如需将 `-no-pie` 同时传给依赖库和 PHP，请将其加入 `SPC_DEFAULT_LDFLAGS`。单独设置 `SPC_DEFAULT_LDFLAGS="-no-pie"` 会替换全部默认链接参数。如需保留 Linux 的其他默认参数，请在构建前执行以下命令。

  ```shell
  export SPC_DEFAULT_LDFLAGS="-Wl,-z,relro -Wl,--as-needed -Wl,-z,now -Wl,-z,noexecstack -Wl,--gc-sections -no-pie"
  ```

- 如需仅对 CLI、CGI、FPM 和 micro 可执行文件禁用 PIE，请设置 `SPC_CMD_VAR_PHP_MAKE_EXTRA_LDFLAGS_PROGRAM="-no-pie"`。
