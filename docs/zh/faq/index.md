# 常见问题

这里将会编写一些你容易遇到的问题。

## php.ini 的路径是什么？

在 Linux、macOS 和 FreeBSD 上，`php.ini` 的路径是 `/usr/local/etc/php/php.ini`。
在 Windows 中，路径是 `C:\windows\php.ini` 或 `php.exe` 所在的当前目录。
可以在 *nix 系统中使用构建选项 `--with-config-file-path` 来更改查找 `php.ini` 的目录。

此外，在 Linux、macOS 和 FreeBSD 上，`/usr/local/etc/php/conf.d` 目录中的 `.ini` 文件也会被加载。
在 Windows 中，该路径默认为空。
可以使用构建选项 `--with-config-file-scan-dir` 更改该目录。

PHP 默认也会从 [其他标准位置](https://www.php.net/manual/zh/configuration.file.php) 中搜索 `php.ini`。

## 静态编译的 PHP 可以安装扩展吗？

因为传统架构下的 PHP 安装扩展的原理是使用 `.so` 类型的动态链接的库方式安装新扩展，而使用本项目编译的静态链接的 PHP。但是静态链接在不同操作系统有不同的定义。

首先，对于 Linux 系统，静态链接的二进制文件不会链接系统的动态链接库。纯静态链接的二进制文件（`-all-static`）无法加载动态库，因此无法添加新扩展。
同时，在纯静态模式下，你也不能使用 `ffi` 等扩展来加载外部 `.so` 模块。

你可以使用命令 `ldd buildroot/bin/php` 来检查你在 Linux 下构建的二进制文件是否为纯静态链接。

如果你构建了基于 GNU libc 的 PHP，你可以使用 `ffi` 扩展来加载外部 `.so` 模块，并加载具有相同 ABI 的 `.so` 扩展。

例如，你可以使用以下命令构建一个与 glibc 动态链接的静态 PHP 二进制文件，支持 FFI 扩展并加载相同 PHP 版本和相同 TS 类型的 `xdebug.so` 扩展：

```bash
SPC_TARGET=native-native-gnu.2.17 spc build:php "ffi,xml" --build-cli -vvv

buildroot/bin/php -d "zend_extension=/path/to/php{PHP_VER}-{ts/nts}/xdebug.so" --ri xdebug
```

这将使用 Zig 工具链构建出一个动态链接 glibc 2.17 的准静态二进制，无需 Docker，也无需额外的交叉编译工具链。

对于 macOS 平台，macOS 下的几乎所有二进制文件都无法真正纯静态链接，几乎所有二进制文件都会链接 macOS 系统库：`/usr/lib/libresolv.9.dylib` 和 `/usr/lib/libSystem.B.dylib`。
因此，在 macOS 上，你可以**直接**使用 SPC 构建具有动态链接扩展的静态编译 PHP 二进制文件：

1. 使用 `--build-shared=XXX` 选项构建共享扩展 `xxx.so`。例如：`spc build:php "bcmath,zlib" --build-shared=xdebug --build-cli`
2. 你将获得 `buildroot/modules/xdebug.so` 和 `buildroot/bin/php`。
3. `xdebug.so` 文件可用于版本和线程安全相同的 php。

对于 Windows 平台，由于官方构建的扩展（如 `php_yaml.dll`）强制使用了 `php8.dll` 动态库作为链接，静态构建的 PHP 不包含任何系统库以外的动态库，
所以 Windows 下无法加载官方构建的动态扩展。由于 StaticPHP 还暂未支持构建动态扩展，所以目前还没有让 static-php 加载动态扩展的方法。

不过，Windows 可以正常使用 `FFI` 扩展加载其他的 dll 文件并调用。

## 可以支持 Oracle 数据库扩展吗？

部分依赖库闭源的扩展，如 `oci8`、`sourceguardian` 等，它们没有提供纯静态编译的依赖库文件（`.a`），仅提供了动态依赖库文件（`.so`），
这些扩展无法使用源码的形式编译到 StaticPHP 中，所以本项目可能永远也不会支持这些扩展。不过，理论上你可以根据上面的问题在 macOS 和 Linux 下接入和使用这类扩展。

## 支持 Windows 吗？

该项目目前支持 Windows，但支持的扩展数量较少。Windows 支持并不完善。主要有以下问题：

1. Windows 的编译过程与 *nix 不同，使用的工具链也不同。用于编译每个扩展依赖库的编译工具也几乎完全不同。
2. Windows 版本的需求也会根据所有使用本项目的人的需求推进。如果很多人需要，我会尽快支持相关扩展。

## 我可以使用 micro 保护我的源代码吗？

可以，但需要借助外部加密工具。StaticPHP 本身没有内置加密功能，micro.sfx 只是将 PHP 和你的代码合并为一个文件：
任何拿到该二进制文件的人都可以从中提取代码。你需要在打包之前先加密代码，并让 PHP 能够使用加密工具的加载器（即负责解密代码的扩展）。
有以下两种方式。

### 将加载器编译进 PHP

这种方式适用于完全静态的构建，最终用户拿到的仍然是单个文件。加密工具必须以静态库或源代码的形式提供其加载器。

[CaraPHPace](https://caraphpace.dev) 是一款商业加密工具，它为 Linux 和 macOS 提供静态库，并提供用于将其加入 StaticPHP 的外部 Registry：

```bash
SPC_REGISTRIES=$PWD/caraphpace-spc/spc.registry.yml spc build:php "caraphpace,phar,tokenizer" --enable-zts --build-micro
```

它也适用于 `cli`、`embed` 和 `frankenphp` SAPI。完整步骤参见 [StaticPHP 指南](https://caraphpace.dev/docs/static)。

### 以动态扩展的形式加载

其他商业加密工具（如 SourceGuardian）通常只以 `.so` 或 `.dll` 文件的形式分发加载器。
它们无法编译进 StaticPHP，原因见[上文](#可以支持-oracle-数据库扩展吗)，
但支持[动态扩展加载](../guide/sapi-reference#动态扩展加载)的构建可以加载它们：
即 macOS 构建，以及以 glibc 为目标的 Linux 构建。默认的 Linux 构建（musl）和 Windows 构建不支持。

请使用与你的 PHP 版本和线程安全模式匹配的加载器，并将其与二进制文件一起分发，例如在 Linux 上：

```bash
SPC_TARGET=native-native-gnu.2.17 spc build:php "phar,tokenizer" --build-micro
spc micro:combine your-encoded-app.phar --output=your-app -I "extension=/opt/your-app/loader.so"
```

路径必须是绝对路径。部分加载器需要使用 `zend_extension` 而不是 `extension`，请查阅加密工具的文档。
对于 `cli` 和 `frankenphp`，请在 `php.ini` 中设置相同的指令。

StaticPHP 和 phpmicro 本身不编译 PHP 代码：StaticPHP 构建的是 PHP 解释器，phpmicro 是其中一种 SAPI。
将 PHP 代码编译为原生二进制文件属于另一类项目，而且仅靠编译也不足以保护代码：编译后的代码同样可以被逆向工程。

## 无法使用 ssl

**更新：该问题已在最新版本的 StaticPHP 中修复，现在默认读取系统的证书文件。如果你仍然遇到问题，请尝试下面的解决方案。**

使用 curl、pgsql 等请求 HTTPS 网站或建立 SSL 连接时，可能会出现 `error:80000002:system library::No such file or directory` 错误。
此错误是由于静态编译的 PHP 未通过 `php.ini` 指定 `openssl.cafile` 导致的。

你可以通过在使用 PHP 前指定 `php.ini` 并在 INI 中添加 `openssl.cafile=/path/to/your-cert.pem` 来解决此问题。

对于 Linux 系统，你可以从 curl 官方网站下载 [cacert.pem](https://curl.se/docs/caextract.html) 文件，也可以使用系统自带的证书文件。
有关不同发行版的证书位置，请参考 [Golang 文档](https://go.dev/src/crypto/x509/root_linux.go)。

> INI 配置 `openssl.cafile` 不能使用 `ini_set()` 函数动态设置，因为 `openssl.cafile` 是 `PHP_INI_SYSTEM` 类型的配置，只能在 `php.ini` 文件中设置。

## 为什么不支持旧版本的 PHP？

因为旧版本的 PHP 有很多问题，如安全问题、性能问题和功能问题。此外，许多旧版本的 PHP 与最新的依赖库不兼容，这也是不支持旧版本 PHP 的原因之一。

你可以使用 StaticPHP 早期编译的旧版本，如 PHP 8.0，但早期版本将不会被明确支持。

