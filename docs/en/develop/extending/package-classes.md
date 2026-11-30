# Writing Package Classes

YAML is enough for a package that only needs a download and a standard build. A PHP **package class** is needed when the build requires commands, source patching, validation, custom configure arguments, or lifecycle hooks.

A package class is a normal PHP class whose public methods carry package attributes. The Registry loader scans the configured PSR-4 directories, requires the files when necessary, and calls `PackageLoader::loadFromClass()`. The YAML definition must already exist: an attribute that references an undefined package name (or a class whose attribute type does not match the YAML `type`) aborts Registry loading with an exception.

## Where classes live and how they are named

In the `core` Registry, package classes use the `Package\` namespace, which Composer maps to `src/Package/`:

| Package type | Directory | Example class | Example file |
|---|---|---|---|
| `library` | `src/Package/Library/` | `Package\Library\brotli` | `src/Package/Library/brotli.php` |
| `php-extension` | `src/Package/Extension/` | `Package\Extension\redis` | `src/Package/Extension/redis.php` |
| `target` / `virtual-target` | `src/Package/Target/` | `Package\Target\php` | `src/Package/Target/php.php` |
| `tool` | `src/Package/Tool/` | `Package\Tool\pkgconfig` | `src/Package/Tool/pkgconfig.php` |

The path inside the scanned directory must match the namespace suffix. For an external Registry mapped as

```yaml
package:
  psr-4:
    Acme\Spc: vendor/acme/spc-packages/src
```

the class `Acme\Spc\Library\Mylib` must live in `vendor/acme/spc-packages/src/Library/Mylib.php`. The scanner also supports an explicit `classes` map when a class cannot be autoloaded:

```yaml
package:
  classes:
    Acme\Spc\Library\Mylib: vendor/acme/spc-packages/src/Library/Mylib.php
```

`psr-4` emits class names by concatenating the namespace, the relative directory, and the file basename, so file names and class names must match exactly (including case). For external registries the loader can `require` the file itself; for `core` the Composer autoloader already handles it.

## Two ways to structure a recipe class

### Plain recipe class

Most core recipes are plain classes. The framework's package instance is passed to the build/hook methods:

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

Use a plain class when the recipe only needs stateless helpers around the injected package. `$this` is the recipe object, not the package, so all package state (`getSourceDir()`, `getLibDir()`, build flags, outputs) must come from the injected parameter.

### Package subclass

A class may extend the corresponding package class instead. The loader then constructs it as the package instance with `(string $name, string $type)` and binds stages to `$this`:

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

This is optional. A subclass that extends `Package` must keep a constructor compatible with `(string $name, string $type)`; the loader calls it when it creates the package instance. Do not instantiate package classes directly in recipes — use `PackageLoader::getPackage()` or the typed getters (`getLibraryPackage()`, `getTargetPackage()`, `getPhpExtensionPackage()`), or inject `PackageInstaller` and ask it for resolved packages.

## Annotated library class

The `brotli` recipe from `core` uses one CMake path for Linux/macOS and a separate Windows path:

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

A class is not required to cover every OS. A package with no `#[BuildFor]` method for the current host has no `build` stage and cannot be built on that host (`build:libs` fails with “does not define build process for current OS”). If a platform is unsupported, leave it out and let the package fail clearly, or declare a platform binary in the Artifact.

## Annotated extension class

Extensions are built inside PHP. Most recipes therefore use `#[CustomPhpConfigureArg]` for configure flags and hooks that patch the in-tree source before `buildconf`/`configure`/`make`:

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

Key points for extension classes:

- `#[Extension('name')]` prefixes `ext-` unless the name already starts with it.
- `#[CustomPhpConfigureArg('')]` (empty OS) registers the method for Linux, macOS, and Windows; otherwise pass `Linux`, `Darwin`, or `Windows`. The method must return the complete configure argument string.
- The default `build` stage for extensions on Linux/macOS is the phpize-based shared build (`phpizeForUnix` → `configureForUnix` → `makeForUnix`), unless the package config sets `php-extension.build-shared: false` or the class defines its own stage.
- Static extensions are compiled inside the `php` target. Use `getBuildDir()` for patches that must hit the tree being compiled; `getSourceDir()`/`getSourceRoot()` refer to the artifact source.

## Annotated target class

Targets own CLI options, dependency expansion, and the final build steps. A minimal target class:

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

A target must have a `build` stage for the current OS to be buildable (`addBuildPackage()` checks it). Targets extending `TargetPackage` can use `getBuildOption()`/`getBuildArgument()`, `getBuildManifestData()`, and the other target helpers. `virtual-target` packages share the same class machinery but are dependency aggregators; they usually do not need a recipe class.

## Build executors

The executors wrap a configured shell, apply the project's include/library paths, and save useful logs on failure. Create one with `::create($package)` — the package must already have a `build` stage, otherwise the constructor throws.

::: warning
The executors accept `LibraryPackage` or `ToolPackage` (a `TargetPackage` is a `LibraryPackage`). They are not aware of the target OS by themselves: choose the executor that matches the `#[BuildFor]` method you are in, as the core recipes do.
:::

### `UnixAutoconfExecutor`

```php
UnixAutoconfExecutor::create($lib)
    ->configure('--enable-extra-encodings', '--enable-year2038')
    ->make()
    ->make('install-lib', with_install: false, dir: $lib->getSourceDir() . '/libcharset');
```

| Method | Purpose |
|---|---|
| `configure(...$args)` | Runs `./configure` with the given args plus defaults |
| `make($target = '', $with_install = 'install', $with_clean = true, $after_env_vars = [], $dir = null, $concurrency = null)` | Runs `make clean` (optional), `make -jN`, and an install target |
| `exec(string $cmd)` | Runs an arbitrary command in the configured shell |
| `optionalPackage(string $name, Closure\|string $true_args, string $false_args = '')` | Adds args when a package is resolved, otherwise the fallback args |
| `addConfigureArgs(...$args)` / `removeConfigureArgs(...$args)` | Appends or removes configure arguments |
| `setEnv(array $env)` / `appendEnv(array $env)` | Replaces or extends the shell environment |

Defaults include `--disable-shared --enable-static --prefix={build root} --with-pic --enable-pic`; cross builds add `--build`/`--host`.

### `UnixCMakeExecutor`

```php
UnixCMakeExecutor::create($lib)
    ->setBuildDir($lib->getSourceDir() . '/build-dir')
    ->addConfigureArgs('-DBUILD_TESTING=OFF')
    ->build();
```

| Method | Purpose |
|---|---|
| `build(string $build_pos = '..')` | Runs configure, build, and install according to `toStep()` |
| `toStep(int $step)` | Stops after 1 (configure), 2 (build), or 3 (install) |
| `setBuildDir(string $dir)` | Selects the CMake build directory (default `{source-root}/build`) |
| `setCustomDefaultArgs(...$args)` | Replaces the default `-D` arguments |
| `setReset(bool $reset)` | Whether to clear the build directory before configuring |
| `addConfigureArgs(...$args)` / `removeConfigureArgs(...$args)` | Appends or ignores configure arguments |
| `optionalPackage(...)` | Conditional arguments, as in the autoconf executor |
| `exec(string $cmd)` / `setEnv()` / `appendEnv()` | Extra commands and environment |

The default arguments install into the package build root with `Release`, `BUILD_SHARED_LIBS=OFF`, `POSITION_INDEPENDENT_CODE=ON`, and the generated toolchain file. On Linux the toolchain pins `AR`/`RANLIB` and the runtime libraries as standard libraries; on macOS it ignores `/usr/local` so Homebrew headers do not leak into the build.

### `WindowsCMakeExecutor`

```php
WindowsCMakeExecutor::create($lib)
    ->addConfigureArgs('-DENABLE_TESTS=OFF')
    ->build();
```

The Windows executor runs two steps by default: `cmake ...` and `cmake --build {build-dir} --config Release --target install -jN`. It defaults to `-A x64`, static libraries, `Release`, and the MSVC toolchain file. Use `setWorkingDir()` to change the directory the configure command runs in; `build()` takes no arguments. `toStep()`, `setBuildDir()`, `setCustomDefaultArgs()`, `setReset()`, `addConfigureArgs()`, `removeConfigureArgs()`, `optionalPackage()`, `setEnv()`, and `appendEnv()` are available as on Unix.

## Validating a new class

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

The stage dump is the quickest way to confirm that `#[BuildFor]`, `#[Stage]`, and hooks were registered as intended. See [Annotations Reference](./annotations) for every attribute and [Lifecycle Hooks](./lifecycle-hooks) for execution order.
