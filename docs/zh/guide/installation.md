# 安装 StaticPHP

## 系统要求

| 平台 | 架构 | 说明 |
|---|---|---|
| Linux | x86_64、aarch64 | 支持主流发行版（Alpine、Debian/Ubuntu、RHEL/CentOS 等） |
| macOS | x86_64 (Intel)、arm64 (Apple Silicon) | 需要 macOS 12 或更高版本 |
| Windows | x86_64 | 需要 Windows 10 Build 17063 或更高版本 |

::: tip
Linux 下，glibc 环境（Debian、Ubuntu、Arch 等）和 musl 环境（Alpine）均受支持。
`doctor` 命令会自动检测当前环境并在必要时引导安装合适的工具链。
:::

StaticPHP 有多种安装方式，选择适合你的场景：

| 方式 | 适合谁 |
|---|---|
| 预编译二进制 | 大多数用户，直接下载开箱即用 |
| PHAR | 已安装 PHP >= 8.4，偏好单个 `.phar` 文件的用户 |
| 从源码安装 | 参与开发、或需要修改核心构建逻辑的开发者 |
| Vendor 模式 | 在已有 PHP 项目中集成 StaticPHP 能力 |

## 预编译二进制

spc 无须任何依赖，下载即可运行，支持 Linux、macOS 和 Windows。

> spc 本身是由 StaticPHP 构建的静态 PHP 二进制，幽默地说：我们用 StaticPHP 构建了 StaticPHP 的构建工具。

稳定版按版本号发布且不可变。先从 `LATEST_VERSION.txt` 解析当前稳定版 tag，再下载对应平台的二进制：

```bash
ver=$(curl -fsSL https://dl.static-php.dev/v3/spc-bin/LATEST_VERSION.txt)

# Linux x86_64
curl -#fSL "https://dl.static-php.dev/v3/spc-bin/${ver}/spc-linux-x86_64" -o spc
# Linux arm64
curl -#fSL "https://dl.static-php.dev/v3/spc-bin/${ver}/spc-linux-aarch64" -o spc
# macOS x86_64
curl -#fSL "https://dl.static-php.dev/v3/spc-bin/${ver}/spc-macos-x86_64" -o spc
# macOS arm64
curl -#fSL "https://dl.static-php.dev/v3/spc-bin/${ver}/spc-macos-aarch64" -o spc
```

```powershell [Windows x64]
$ver = (Invoke-WebRequest -UseBasicParsing https://dl.static-php.dev/v3/spc-bin/LATEST_VERSION.txt).Content.Trim()
curl.exe -#fSL "https://dl.static-php.dev/v3/spc-bin/$ver/spc-windows-x64.exe" -o spc.exe
```

如果您不需要锁定构建内容到特定版本，也可以使用 nightly 构建的 spc，它会使用所有最新的依赖，也会包含最及时的上游补丁：

::: code-group
```shell [Linux x86_64]
curl -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc-linux-x86_64 -o spc
```
```shell [Linux arm64]
curl -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc-linux-aarch64 -o spc
```
```shell [macOS x86_64]
curl -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc-macos-x86_64 -o spc
```
```shell [macOS arm64]
curl -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc-macos-aarch64 -o spc
```
```powershell [Windows x64]
curl.exe -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc-windows-x64.exe -o spc.exe
```
:::

*nix 系统下载完成后需要赋予可执行权限：

```bash
chmod +x spc && ./spc --version
```

## PHAR

如果你已经安装了 PHP >= 8.4，可以直接使用随每个版本一同发布的 `spc.phar`。它需要 `mbstring,posix,pcntl,iconv,phar,zlib` 扩展。

```bash
# 稳定版
ver=$(curl -fsSL https://dl.static-php.dev/v3/spc-bin/LATEST_VERSION.txt)
curl -#fSL "https://dl.static-php.dev/v3/spc-bin/${ver}/spc.phar" -o spc.phar

# nightly
curl -#fSL https://dl.static-php.dev/v3/spc-bin/nightly/spc.phar -o spc.phar

chmod +x spc.phar && ./spc.phar --version
# 也可以显式通过 PHP 运行
php spc.phar --version
```

`spc.phar` 也会作为附件发布到每个 [GitHub Release](https://github.com/crazywhalecc/static-php-cli/releases)。

## 从源码安装

适合想参与开发、或需要修改核心注册表和构建脚本的开发者。需要系统已安装 PHP >= 8.4、Composer，以及 `mbstring,posix,pcntl,iconv,phar,zlib` 扩展。

```bash
git clone https://github.com/crazywhalecc/static-php-cli.git --branch v3
cd static-php-cli
composer install
```

如果系统还没有 PHP 和 Composer，可以用内置脚本一键安装运行环境：

::: code-group
```bash [Linux / macOS]
bin/setup-runtime
```
```powershell [Windows]
.\bin\setup-runtime.ps1
.\bin\setup-runtime.ps1 add-path   # 将 runtime/ 加入 PATH
```
:::

脚本执行完成后，会在项目目录下生成 `runtime/` 子目录，其中包含 `php` 和 `composer` 两个可执行文件。安装完成后有两种使用方式：

1. **直接通过路径调用**（无需修改环境变量）：
   ```bash
   runtime/php bin/spc --help
   runtime/php runtime/composer install
   ```

2. **将 `runtime/` 加入 PATH**（之后可直接使用 `php`、`composer`、`bin/spc`）：
   ```bash
   export PATH="/path/to/static-php/runtime:$PATH"
   # 建议写入 ~/.bashrc 或 ~/.zshrc 使其永久生效
   ```

## Vendor 模式

适合在已有 PHP 项目中直接集成 StaticPHP 能力，或通过自定义 registry 支持私有库和扩展的构建。

```bash
composer require crazywhalecc/static-php-cli
```

Vendor 模式的详细用法见 [扩展 StaticPHP](../develop/extending/)。

## 验证构建环境

> **Vendor 模式用户可跳过此步骤。**

安装完成后，运行 `doctor` 检查系统构建工具链是否就绪（cmake、make、编译器等）：

```bash
# 使用 spc 二进制
./spc doctor
# 使用源码安装
bin/spc doctor
```

如有缺失，`--auto-fix` 会尝试自动安装修复：

```bash
./spc doctor --auto-fix
```

检查通过后，继续阅读[第一次构建](./first-build)。
