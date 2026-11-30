# Lifecycle Hooks

Hooks let a package class observe or patch another package's build without editing that package. StaticPHP has two hook families:

- **Stage hooks** (`#[BeforeStage]`, `#[AfterStage]`) surround any registered stage of any package.
- **Patch hooks** (`#[PatchBeforeBuild]`) run once before a package's `build` stage.

Artifact extraction hooks (`#[AfterSourceExtract]`, `#[AfterBinaryExtract]`, …) are a separate family documented in [Custom Artifact](./custom-artifact).

## When hooks fire

The package build path is:

```text
PackageInstaller::run()
  resolve packages
  download artifacts
  extract sources
  validatePackage()                         # #[Validate]
  for each package in dependency order:
    install a platform binary, or buildPackage():
      emitPatchBeforeBuild()                # #[PatchBeforeBuild]
      runStage('build')
        before hooks                        # #[BeforeStage('pkg', 'build')]
        build callback                      # #[BuildFor] / #[Stage('build')]
        after hooks                         # #[AfterStage('pkg', 'build')]
      install license
      write install stamp
  post-install events
    runStage('postInstall') for packages that define it
  write build manifest
```

Every call to `Package::runStage()` — including calls made from inside a build method — emits that stage's hooks. The PHP target, for example, runs `buildconfForUnix`, `configureForUnix`, `makeForUnix`, and `unixBuildSharedExt` as separate stages, so a hook on `'php'`/`'configureForUnix'` fires between `buildconf` and the actual configure step. The default shared-extension build calls `phpizeForUnix`, `configureForUnix`, and `makeForUnix` as stages too.

`#[PatchBeforeBuild]` fires earlier than stage hooks: after source extraction and `#[Validate]`, immediately before the `build` stage, and only for non-virtual targets. It is not fired for `postInstall` or for internal stages.

## Hook signatures

Hooks have no fixed signature. They are invoked through `ApplicationContext::invoke()`, which resolves each parameter in this order:

1. Context array by type name.
2. Context array by parameter name.
3. DI container by type.
4. The parameter's default value.
5. `null` if the parameter is nullable.
6. Otherwise, an exception is thrown.

The context always contains the package instance under both `Package::class` and the concrete package class, plus the keys the caller supplied to `runStage()`. `#[AfterStage]` adds `return_value`.

Typical forms:

```php
// Only the package object.
#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void { /* ... */ }

// Inject services as well.
#[BeforeStage('php', [php::class, 'makeForUnix'], 'ext-intl')]
public function forceLocale(PackageInstaller $installer): void { /* ... */ }

// Receive the result of the stage callback.
#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg, mixed $return_value = null): void { /* ... */ }
```

Return values are ignored for `BeforeStage` and `AfterStage`. For `#[PatchBeforeBuild]`, returning `true` marks the source as patched (see below).

::: tip
The package object in the context is the framework package instance, not necessarily `$this` of the hook. If the recipe class does not extend `Package`, use the injected parameter for `getSourceDir()` and friends.
:::

## Hook registration, merging, and ordering

All hooks for a package/stage pair are stored in one flat list in the order they are registered. Registration happens while Registries are loaded:

1. `core` is loaded first.
2. In vendor mode, the working directory's `spc.registry.yml` is loaded next.
3. Registries listed in `SPC_REGISTRIES` are loaded afterwards, in the order given.

Within a registry, `psr-4` package directories are scanned recursively in directory-entry order (effectively alphabetical for the core tree), and a class registers its hooks in method declaration order. The callbacks are then appended in that order.

There is **no priority, no sorting, and no deduplication**. Two classes hooking the same stage run in registration order. Do not rely on cross-package ordering as a stable contract: core scanning order is an implementation detail. When order matters, combine the work into one hook, or use `only_when_package_resolved`/`#[ConditionalOn]` to make hooks independent.

The registry is validated at startup by `Registry::resolve()`:

- A hook targeting an unknown package throws `RegistryException`.
- A hook targeting a stage that does not exist on the target package throws `RegistryException`, unless the target package has no build function for the current OS (for example a Windows-only stage inspected on Linux).
- An unknown `only_when_package_resolved` package throws `RegistryException`.

Because of the last checks, hooks for platform-specific stages must use a stage name that exists in the class/method registration, and should be guarded with `only_when_package_resolved` or a runtime platform check.

### `only_when_package_resolved`

The third `#[BeforeStage]`/`#[AfterStage]` argument is a package name. The hook is skipped at dispatch time unless that package is part of the current build's resolved set:

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
#[PatchDescription('Patch clickhouse config.m4 before buildconf')]
public function patchBeforeBuildconf(): void
{
    // Only runs when ext-clickhouse is being built.
}
```

This is usually better than checking a config or environment variable inside the hook: the hook is not even invoked when the package is absent.

### `#[ConditionalOn]`

`#[ConditionalOn(SomeClass::class)]` filters a stage hook by DI binding. The hook runs only when every listed class is bound in the container:

```php
#[ConditionalOn(PgoContext::class)]
#[BeforeStage('php', 'build')]
public function injectPgoFlags(PgoContext $ctx): void { /* ... */ }
```

Class-level and method-level `#[ConditionalOn]` attributes are combined; multiple attributes are ANDed. This is useful for optional subsystems that bind a service only when they are active.

## `#[PatchBeforeBuild]` in detail

`#[PatchBeforeBuild]` is a package-level hook rather than a stage hook. It runs in `PackageBuilder::buildPackage()` before `runStage('build')`, after a package is confirmed as needing a build. Its context contains only the package instance.

```php
#[PatchBeforeBuild]
#[PatchDescription('Replace SODIUM_STATIC define guard with unconditional #if 1 for MSVC static linking')]
public function patchBeforeBuild(LibraryPackage $lib): void
{
    spc_skip_if(SystemTarget::getTargetOS() !== 'Windows', 'This patch is only for Windows builds.');
    FileSystem::replaceFileStr($lib->getSourceDir() . '/src/libsodium/include/sodium/export.h', '#ifdef SODIUM_STATIC', '#if 1');
}
```

Patch-once semantics:

- If `{source_dir}/.spc-patched` exists, the whole patch step is skipped.
- If a patch callback returns `true`, the framework writes `.spc-patched`.
- Multiple callbacks all run in the same invocation; the marker affects later builds, not the remaining callbacks.
- Returning nothing (`null`) means “no marker”. Use `true` only for idempotent patches that must not run twice, for example a one-way string replacement that would corrupt the file on a second application.
- The marker lives in the extracted source directory, so re-extracting the source removes it.

Use `#[PatchBeforeBuild]` for one-time source edits. Use `#[BeforeStage('pkg', 'build')]` when the patch should run on every build attempt, or when it must observe the package's build flags/state.

## Common patterns

### Patch `config.m4` around a single build

The `phar` extension patches `config.m4` only while its shared build runs, then restores it:

```php
#[BeforeStage('ext-phar', 'build')]
public function beforeBuildShared(PhpExtensionPackage $pkg): void
{
    FileSystem::replaceFileStr(
        "{$pkg->getBuildDir()}/config.m4",
        ['$ext_dir/phar.1', '$ext_dir/phar.phar.1'],
        ['${ext_dir}phar.1', '${ext_dir}phar.phar.1']
    );
}

#[AfterStage('ext-phar', 'build')]
public function afterBuildShared(PhpExtensionPackage $pkg): void
{
    FileSystem::replaceFileStr(
        "{$pkg->getBuildDir()}/config.m4",
        ['${ext_dir}phar.1', '${ext_dir}phar.phar.1'],
        ['$ext_dir/phar.1', '$ext_dir/phar.phar.1']
    );
}
```

This pattern needs both hooks: `BeforeStage` applies the change and `AfterStage` undoes it so the next build (or another SAPI) sees the original file.

### Patch the in-tree PHP source before `buildconf`

Extensions that need changes in `php-src` itself hook the target's stage and use the injected installer:

```php
#[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-clickhouse')]
public function patchBeforeBuildconf(PackageInstaller $installer): void
{
    $php_src = $installer->getTargetPackage('php')->getSourceDir();
    FileSystem::replaceFileStr("{$php_src}/build/php.m4", 'PKG_CHECK_MODULES(', 'PKG_CHECK_MODULES_STATIC(');
}
```

Use `getBuildDir()` instead when the target is the extension's own in-tree directory (as in the `phar` example): it resolves to the tree the PHP build actually compiles.

### Inject compile flags

Environment changes made in a before hook are visible to the following stage:

```php
#[BeforeStage('php', [php::class, 'makeForUnix'], 'ext-intl')]
public function forceLibcxxLocaleBeforePhpHeaders(): void
{
    $cxxflags = getenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS') ?: '';
    GlobalEnvManager::putenv('SPC_CMD_VAR_PHP_MAKE_EXTRA_CXXFLAGS=' . trim("{$cxxflags} -include locale"));
}
```

### Post-stage fixups

`#[AfterStage]` is the right place to move or copy outputs, restore files, or validate a build artifact produced by the stage. Keep the work idempotent: the stage can run again after a failed build.

## Artifact hooks are different

Artifact extraction hooks are bound to an Artifact, not to a package stage. They run during `ArtifactExtractor::extract()`:

```text
custom source download → extractSource()
  #[SourceExtract] or standard extraction
  #[AfterSourceExtract] hooks
```

```text
custom binary download → extractBinary()
  #[BinaryExtract] or standard extraction
  #[AfterBinaryExtract] hooks
```

They are registered with `#[AfterSourceExtract('artifact-name')]` / `#[AfterBinaryExtract('artifact-name', ['platform'])]` and are not affected by stage-hook ordering. See [Custom Artifact](./custom-artifact).
