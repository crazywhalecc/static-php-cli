# Annotations Reference

StaticPHP uses PHP 8 attributes to connect YAML definitions to PHP classes. The Registry loader reflects over each discovered class, instantiates it, and registers the public methods whose attributes match a package, artifact, or Doctor item. This page lists the attributes that exist in the current source tree and the parameters they accept.

::: tip
`#[BeforeStage]`, `#[AfterStage]`, and `#[PatchBeforeBuild]` are covered in depth in [Lifecycle Hooks](./lifecycle-hooks). Artifact callbacks are covered in [Custom Artifact](./custom-artifact). Doctor registration is covered in [Doctor Module](../doctor-module).
:::

## Quick index

| Attribute | Applies to | Repeatable | Purpose |
|---|---|---|---|
| `#[Library]` | class | yes | Declare a `library` package |
| `#[Extension]` | class | yes | Declare a `php-extension` package |
| `#[Target]` | class | yes | Declare a `target` or `virtual-target` package |
| `#[Tool]` | class | yes | Declare a `tool` package |
| `#[BuildFor]` | method | yes | Register a build function for one OS |
| `#[Stage]` | method | yes | Register a named stage |
| `#[BeforeStage]` | method | yes | Run a hook before a stage of another package |
| `#[AfterStage]` | method | yes | Run a hook after a stage of another package |
| `#[PatchBeforeBuild]` | method | yes | Patch source once before the `build` stage |
| `#[CustomPhpConfigureArg]` | method | yes | Supply PHP configure arguments for an extension |
| `#[ConditionalOn]` | class, method | yes | Run a hook only when a DI binding exists |
| `#[InitPackage]` | method | no | Prepare a package at Registry load time |
| `#[ResolveBuild]` | method | no | Expand a target's dependencies at build time |
| `#[Info]` | method | yes | Provide package information for summaries |
| `#[Validate]` | method | yes | Validate a package before building |
| `#[PatchDescription]` | method | yes | Log a human-readable description of a patch |
| `#[CustomSource]` | method | yes | Custom source downloader for an Artifact |
| `#[CustomBinary]` | method | yes | Custom binary downloader for an Artifact |
| `#[CustomSourceCheckUpdate]` | method | yes | Custom source update check |
| `#[CustomBinaryCheckUpdate]` | method | yes | Custom binary update check |
| `#[SourceExtract]` | method | no | Take over source extraction |
| `#[BinaryExtract]` | method | no | Take over binary extraction |
| `#[AfterSourceExtract]` | method | yes | Hook after source extraction |
| `#[AfterBinaryExtract]` | method | yes | Hook after binary extraction |
| `#[CheckItem]` | method | yes | Register a Doctor check |
| `#[FixItem]` | method | no | Register a Doctor fix |
| `#[OptionalCheck]` | class, method | no | Make a Doctor check conditional |

An attribute is only processed when the class is discovered through a Registry (`package.psr-4`, `artifact.psr-4`, `doctor.psr-4`, or the corresponding `classes` map). Merely defining a class in the repository does nothing.

## Package declaration attributes

These attributes tell the loader which YAML package a class implements. The package must already exist in a loaded Registry, and its `type` must be compatible:

| Attribute | Compatible YAML `type` | Name handling |
|---|---|---|
| `#[Library('name')]` | `library` | Used as-is |
| `#[Extension('name')]` | `php-extension` | `ext-` is prepended unless already present |
| `#[Target('name')]` | `target`, `virtual-target` | Used as-is |
| `#[Tool('name')]` | `tool` | Used as-is |

```php
#[Library('zlib')]
class zlib { /* ... */ }

#[Extension('curl')]          // package: ext-curl
class curl { /* ... */ }

#[Extension('ext-openssl')]   // package: ext-openssl (no double prefix)
class openssl { /* ... */ }

#[Target('frankenphp')]
class php { /* ... */ }

#[Tool('pkg-config')]
class pkgconfig { /* ... */ }
```

Mismatches are hard failures: an unknown package name throws `RegistryException`, and a type mismatch between YAML and attribute throws `RegistryException` as well. Multiple package attributes on one class are allowed (the `php` target declares `php`, `php-cli`, `php-fpm`, `php-micro`, `php-cgi`, `php-embed`, and `frankenphp`) and register the same methods for each package.

## Build selection and registration

### `#[BuildFor('OS')]`

- **Target**: method, repeatable.
- **Parameter**: `string $os` — `'Linux'`, `'Darwin'`, or `'Windows'` (the values of `PHP_OS_FAMILY`).

`#[BuildFor]` calls `Package::addBuildFunction($os, $callback)`. When the value matches the OS family of the PHP process running `spc`, the method is also installed as the package's `build` stage. Because selection uses the **host** `PHP_OS_FAMILY`, a method written for the target OS in a cross build still follows the host OS.

```php
#[BuildFor('Linux')]
#[BuildFor('Darwin')]
public function build(LibraryPackage $lib): void { /* Unix build */ }

#[BuildFor('Windows')]
public function buildWin(LibraryPackage $lib): void { /* MSVC build */ }
```

A package without a `build` stage for the host OS cannot be built directly (`addBuildPackage()` and `build:libs` reject it). Platform-specific binaries in the Artifact can still make it installable.

### `#[Stage('name')]`

- **Target**: method, repeatable.
- **Parameter**: `?string $function = null`.

Registers the method as a stage. With no argument, the stage name is the method name; with an argument, that string is used:

```php
#[Stage]
public function postInstall(TargetPackage $package): void { /* stage 'postInstall' */ }

#[Stage('build')]
public function customBuild(LibraryPackage $package): void { /* stage 'build' */ }
```

A stage can be run by the framework (`build`, `postInstall`, `packPrebuilt`) or explicitly by another recipe with `$package->runStage('name')`. Hooks can target any registered stage, including internal ones such as `phpizeForUnix`, `configureForUnix`, `makeForUnix`, and `buildconfForUnix`.

### `#[InitPackage]`

- **Target**: method, not repeatable.
- **Context**: the package instance is passed as `$package`.

Runs immediately while the Registry is being loaded. It is used to register CLI options and arguments on target packages:

```php
#[InitPackage]
public function init(TargetPackage $package): void
{
    $package->addBuildArgument('extensions', InputArgument::REQUIRED, 'Comma-separated extensions');
    $package->addBuildOption('build-cli', null, null, 'Build the CLI SAPI');
}
```

Only targets expose `addBuildOption()`/`addBuildArgument()`; calling them on other package types is a type error.

### `#[ResolveBuild]`

- **Target**: method, not repeatable; only honoured for `TargetPackage`.
- **Context**: `TargetPackage` and `PackageInstaller`.

Called by `PackageInstaller` before dependency resolution. The returned array of package names is merged into the target's dependency list:

```php
#[ResolveBuild]
public function resolveBuild(TargetPackage $package, PackageInstaller $installer): array
{
    return array_map(fn (string $ext): string => "ext-{$ext}", parse_comma_list($package->getBuildArgument('extensions')));
}
```

## Lifecycle hooks

### `#[BeforeStage]`

- **Target**: method, repeatable.
- **Parameters**:
  - `string $package_name = ''` — package whose stage is hooked. May be empty only when the declaring class also has a package attribute; it then defaults to that package.
  - `array|string $stage = ''` — stage name. In the array form `[Class::class, 'method']`, the second element is used as the stage name.
  - `?string $only_when_package_resolved = null` — run only when that package is resolved in the current build.

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
public function patchBeforeBuildconf(): void { /* ... */ }

#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void { /* ... */ }
```

See [Lifecycle Hooks](./lifecycle-hooks) for ordering and context.

### `#[AfterStage]`

Same parameters as `#[BeforeStage]`, plus the stage callback's return value is exposed to the hook as `$return_value`:

```php
#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg, mixed $return_value = null): void { /* ... */ }
```

### `#[PatchBeforeBuild]`

- **Target**: method, repeatable.
- **Parameters**: none.

Runs before the `build` stage, after download/extraction/validation. A hook that returns `true` writes a `.spc-patched` marker into the source directory; on later builds the entire patch step is skipped while that marker exists. Returning `null`/`false` leaves no marker and the patch runs again next time.

```php
#[PatchBeforeBuild]
#[PatchDescription('Replace SODIUM_STATIC define guard with unconditional #if 1 for MSVC')]
public function patchBeforeBuild(LibraryPackage $lib): void
{
    spc_skip_if(SystemTarget::getTargetOS() !== 'Windows', 'This patch is only for Windows builds.');
    FileSystem::replaceFileStr($lib->getSourceDir() . '/src/libsodium/include/sodium/export.h', '#ifdef SODIUM_STATIC', '#if 1');
}
```

### `#[ConditionalOn(SomeClass::class)]`

- **Target**: class, method; repeatable.
- **Parameter**: `class-string $class`.

Filters `#[BeforeStage]`/`#[AfterStage]` hooks. The hook runs only when every listed class is currently bound in the DI container; multiple attributes use AND semantics. Class-level and method-level attributes are combined.

```php
#[ConditionalOn(PgoContext::class)]
#[BeforeStage('php', 'build')]
public function injectPgoFlags(PgoContext $ctx): void { /* ... */ }
```

### `#[PatchDescription('text')]`

- **Target**: method, repeatable.
- **Parameter**: `string $description`.

Logs `[PATCH] text` whenever the annotated callback is invoked through `ApplicationContext::invoke()` (all package callbacks and hooks are). It is documentation of intent, not a change to execution.

## PHP configure arguments

### `#[CustomPhpConfigureArg('OS')]`

- **Target**: method, repeatable.
- **Parameter**: `string $os = ''` — `'Linux'`, `'Darwin'`, `'Windows'`, or an empty string for all three.

The method must return the complete configure argument string. It may receive `bool $shared` plus any DI services:

```php
#[CustomPhpConfigureArg('Linux')]
#[CustomPhpConfigureArg('Darwin')]
public function getUnixConfigureArg(bool $shared, PackageInstaller $installer): string
{
    $arg = '--enable-redis' . ($shared ? '=shared' : '');
    if ($installer->getPhpExtensionPackage('session')) {
        $arg .= ' --enable-redis-session';
    }
    return $arg;
}
```

This attribute requires the package to be a `PhpExtensionPackage`. It is normally paired with `php-extension.arg-type: custom` or `none` in YAML so the automatic argument is not also passed.

## Package information and validation

### `#[Info]`

- **Target**: method, repeatable.
- **Context**: the package instance and `PackageInstaller`.

Returns an array of package information displayed by the installer for packages that are about to be built. Target-specific data for the build manifest comes from `TargetPackage::getBuildManifestData()`, not from `#[Info]`.

```php
#[Info]
public function info(Package $package, PackageInstaller $installer): array
{
    return ['version' => self::getPHPVersion(return_null_if_failed: true)];
}
```

### `#[Validate]`

- **Target**: method, repeatable.
- **Context**: the package instance.

Runs after download/extraction and before the build loop. Throw an exception to abort the build:

```php
#[Validate]
public function validate(): void
{
    if (php::getPHPVersionID() < 80000 && getenv('SPC_SKIP_PHP_VERSION_CHECK') !== 'yes') {
        throw new ValidationException('This extension requires PHP 8.0 or later');
    }
}
```

## Artifact attributes

Artifact classes live under the registry's `artifact.psr-4` mapping (`Package\Artifact` → `src/Package/Artifact/` in `core`). Their methods are bound to an artifact by name; the artifact must exist when the class is loaded.

### Download callbacks

| Attribute | Parameters | Callback contract |
|---|---|---|
| `#[CustomSource]` | `string $artifact_name` | `fn(Artifact $artifact, ArtifactDownloader $downloader): DownloadResult` |
| `#[CustomBinary]` | `string $artifact_name`, `string[] $support_os` | Same, for the listed host platforms |
| `#[CustomSourceCheckUpdate]` | `string $artifact_name` | `fn(ArtifactDownloader $downloader, ?string $old_version): CheckUpdateResult` |
| `#[CustomBinaryCheckUpdate]` | `string $artifact_name`, `string[] $support_os` | Same, for the listed host platforms |

`support_os` entries are host platform strings: `linux-x86_64`, `linux-aarch64`, `macos-x86_64`, `macos-aarch64`, `windows-x86_64`. They are validated against `os-arch` with `os` in `windows/linux/macos`; `darwin-*` is rejected.

```php
#[CustomBinary('llvm-tools', ['linux-x86_64', 'linux-aarch64'])]
public function downBinary(ArtifactDownloader $downloader, Artifact $artifact): DownloadResult
{
    $base = $artifact->getBinaryDownloadConfig()['base-url'];
    // ... download and verify ...
    return DownloadResult::archive($filename, ['url' => $url], extract: '{pkg_root_path}/llvm-tools', verified: true, version: $version);
}
```

Method selection is by the attribute; the artifact config's `func` field is accepted by the schema validator but is not read by `ArtifactLoader` or `ArtifactDownloader` in the current implementation. Do not rely on it to select a method.

### Extraction callbacks

| Attribute | Parameters | Callback contract |
|---|---|---|
| `#[SourceExtract]` | `string $artifact_name` | `fn(Artifact $artifact, string $source_file, string $target_path): void` |
| `#[BinaryExtract]` | `string $artifact_name`, `string[] $platforms = []` | `fn(Artifact $artifact, string $source_file, string $target_path, string $platform): void` |
| `#[AfterSourceExtract]` | `string $artifact_name` | `fn(string $target_path)` |
| `#[AfterBinaryExtract]` | `string $artifact_name`, `string[] $platforms = []` | `fn(string $target_path, string $platform)` |

An empty platform list means “all platforms”. The extract callback takes over extraction completely; the after-extract callbacks run in registration order and receive the resolved target path. See [Custom Artifact](./custom-artifact) for the path rules.

## Doctor attributes

Doctor attributes are listed here for completeness. Their behavior and current limitations are documented in [Doctor Module](../doctor-module).

| Attribute | Parameters | Notes |
|---|---|---|
| `#[CheckItem]` | `string $item_name`, `?string $limit_os = null`, `int $level = 100`, `bool $manual = false` | Check callback receives no arguments and returns `null` or `CheckResult`; higher `level` runs first; `limit_os` is compared to `PHP_OS_FAMILY`; `manual` is not consumed by the current executor |
| `#[FixItem]` | `string $name` | Fix callback is invoked through `ApplicationContext` with the check's raw fix parameters as context |
| `#[OptionalCheck]` | `array $check` (a callable) | Class- or method-level; a false result skips the check |

```php
#[CheckItem('if cmake version >= 3.22', limit_os: 'Linux', level: 100)]
public function checkCmake(): ?CheckResult
{
    // return null to skip, CheckResult::ok(), or CheckResult::fail('message', 'install cmake')
}

#[FixItem('install cmake')]
public function fixCmake(): bool
{
    // invoked only when the check fails and a fix is requested
    return true;
}
```

::: warning
`#[AsCheckItem]` and `#[AsFixItem]` do **not** exist in the codebase. The actual attribute classes are `StaticPHP\Attribute\Doctor\CheckItem` and `StaticPHP\Attribute\Doctor\FixItem`, used as `#[CheckItem]` and `#[FixItem]`.
:::
