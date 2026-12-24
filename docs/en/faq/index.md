# FAQ

Here will be some questions that you may encounter easily.

## What is the path of php.ini?

On Linux, macOS and FreeBSD, the path of `php.ini` is `/usr/local/etc/php/php.ini`.
On Windows, the path is `C:\windows\php.ini` or the current directory of `php.exe`.
The directory where to look for `php.ini` can be changed on *nix using the build option `--with-config-file-path`.

In addition, on Linux, macOS and FreeBSD, `.ini` files present in the `/usr/local/etc/php/conf.d` directory will also be loaded.
On Windows, this path is empty by default.
The directory can be changed using the build option `--with-config-file-scan-dir`.

`php.ini` will also be searched for in [the other standard locations](https://www.php.net/manual/configuration.file.php).

## Can statically-compiled PHP install extensions?

Because the principle of installing PHP extensions under the normal mode is to use `.so` type dynamic link library to install new extensions,
and we use the static link PHP compiled by this project. However, static linking has different definitions in different operating systems.

First of all, for Linux systems, statically linked binaries will not link the system's dynamic link library.
Purely statically linked binaries (`build with -all-static`) cannot load dynamic libraries, so new extensions cannot be added.
At the same time, in pure static mode, you cannot use extensions such as `ffi` to load external `.so` modules.

You can use the command `ldd buildroot/bin/php` to check whether the binary you built under Linux is purely statically linked.

If you build GNU libc based PHP, you can use the `ffi` extension to load external `.so` modules and load `.so` extensions with the same ABI.

For example, you can use the following command to build a static PHP binary dynamically linked with glibc,
supporting FFI extensions and loading the `xdebug.so` extension of the same PHP version and the same TS type:

```bash
SPC_TARGET=native-native-gnu.2.17 spc build:php "ffi,xml" --build-cli -vvv

buildroot/bin/php -d "zend_extension=/path/to/php{PHP_VER}-{ts/nts}/xdebug.so" --ri xdebug
```

This uses the Zig toolchain to produce a partially static binary dynamically linked against glibc 2.17. No Docker and no extra cross-compilation toolchain are required.

For macOS platform, almost all binaries under macOS cannot be truly purely statically linked, and almost all binaries will link macOS system libraries: `/usr/lib/libresolv.9.dylib` and `/usr/lib/libSystem.B.dylib`.
So on macOS, you can **directly** use SPC to build statically compiled PHP binaries with dynamically linked extensions:

1. Build shared extension `xxx.so` using: `--build-shared=XXX` option. e.g. `spc build:php "bcmath,zlib" --build-shared=xdebug --build-cli`
2. You will get `buildroot/modules/xdebug.so` and `buildroot/bin/php`.
3. The `xdebug.so` file could be used for php that version and thread-safe are the same.

For the Windows platform, since officially built extensions (such as `php_yaml.dll`) force the use of the `php8.dll` dynamic library as a link, and statically built PHP does not include any dynamic libraries other than system libraries,
php.exe built by static-php cannot load officially built dynamic extensions. Since StaticPHP does not yet support building dynamic extensions, there is currently no way to load dynamic extensions with static-php.

However, Windows can normally use the `FFI` extension to load other dll files and call them.

## Can it support Oracle database extension?

Some extensions that rely on closed source libraries, such as `oci8`, `sourceguardian`, etc.,
they do not provide purely statically compiled dependent library files (`.a`), only dynamic dependent library files (`.so`).
These extensions cannot be compiled into StaticPHP using source code, so this project may never support these extensions.
However, in theory you can access and use such extensions under macOS and Linux according to the above questions.

## Does it support Windows?

The project currently supports Windows, but the number of supported extensions is small. Windows support is not perfect. There are mainly the following problems:

1. The compilation process of Windows is different from that of *nix, and the toolchain used is also different. The compilation tools used to compile the dependent libraries of each extension are almost completely different.
2. The demand for the Windows version will also be advanced based on the needs of all people who use this project. If many people need it, I will support related extensions as soon as possible.

## Can I protect my source code with micro?

Yes, with an external encoder. StaticPHP has no built-in encryption, and micro.sfx only combines PHP and your code into one file:
anyone who has the binary can extract the code. Encrypt your code before packing it, and make the loader of the encoder,
the extension that decrypts the code, available to PHP. There are two ways to do it.

### Compile the loader into PHP

This works with fully static builds, and your users still get a single file.
The encoder must provide its loader as a static library or as source code.

[CaraPHPace](https://caraphpace.dev), a commercial encoder, provides a static library for Linux and macOS
and an external Registry that adds it to StaticPHP:

```bash
SPC_REGISTRIES=$PWD/caraphpace-spc/spc.registry.yml spc build:php "caraphpace,phar,tokenizer" --enable-zts --build-micro
```

It also works with the `cli`, `embed` and `frankenphp` SAPIs.
See [its StaticPHP guide](https://caraphpace.dev/docs/static) for the complete steps.

### Load the loader as a shared extension

The loaders of other commercial encoders, such as SourceGuardian, are usually only distributed as `.so` or `.dll` files.
They can't be compiled into StaticPHP, as explained [above](#can-it-support-oracle-database-extension),
but builds that support [dynamic extension loading](../guide/sapi-reference#dynamic-extension-loading) can load them:
macOS builds, and Linux builds targeting glibc. Default Linux builds (musl) and Windows builds can't.

Use the loader built for your PHP version and thread-safety mode, and ship it next to your binary, for example on Linux:

```bash
SPC_TARGET=native-native-gnu.2.17 spc build:php "phar,tokenizer" --build-micro
spc micro:combine your-encoded-app.phar --output=your-app -I "extension=/opt/your-app/loader.so"
```

The path must be absolute. Some loaders need `zend_extension` instead of `extension`: check the documentation of the encoder.
With `cli` and `frankenphp`, set the same directive in `php.ini`.

StaticPHP and phpmicro don't compile PHP code themselves: StaticPHP builds the PHP interpreter, and phpmicro is one of its SAPIs.
Compiling PHP code to a native binary is the job of a different kind of project, and wouldn't be enough to protect it:
compiled code can be reverse engineered too.

## Unable to use ssl

**Update: This issue has been fixed in the latest version of StaticPHP, which now reads the system's certificate file by default. If you still have problems, try the solution below.**

When using curl, pgsql, etc. to request an HTTPS website or establish an SSL connection, there may be an `error:80000002:system library::No such file or directory` error.
This error is caused by statically compiled PHP without specifying `openssl.cafile` via `php.ini`.

You can solve this problem by specifying `php.ini` before using PHP and adding `openssl.cafile=/path/to/your-cert.pem` in the INI.

For Linux systems, you can download the [cacert.pem](https://curl.se/docs/caextract.html) file from the curl official website, or you can use the certificate file that comes with the system.
For the certificate locations of different distros, please refer to [Golang docs](https://go.dev/src/crypto/x509/root_linux.go).

> INI configuration `openssl.cafile` cannot be set dynamically using the `ini_set()` function, because `openssl.cafile` is a `PHP_INI_SYSTEM` type configuration and can only be set in the `php.ini` file.

## Why don't we support older versions of PHP?

Because older versions of PHP have many problems, such as security issues, performance issues, and functional issues.
In addition, many older versions of PHP are not compatible with the latest dependency libraries,
which is one of the reasons why older versions of PHP are not supported.

You can use older versions compiled earlier by StaticPHP, such as PHP 8.0, but earlier versions will not be explicitly supported.

