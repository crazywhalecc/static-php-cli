# Build Lifecycle

This page describes what happens between a build command and the finished buildroot: the packages resolved, the order of downloads/extractions/builds, the stages a library, extension, or target runs, and where hooks fire.

## Entry points

Several commands reach the same pipeline:

| Command | Scope |
|---|---|
| `build:<target>` (for example `build:php-cli`, `build:curl`) | Build one target and everything it depends on |
| `build:libs <libraries>` | Build one or more library packages directly |
| `install-pkg <packages>` | Install declared artifacts; build from source when no binary exists |
| `craft` | Run the pipeline from `craft.yml` |
| `download` / `extract` | Standalone artifact utilities; do not run the package build loop |

`build:*` and `build:libs` call `PackageInstaller::run()`, which is the pipeline described below. `download` and `extract` are useful for debugging a failing artifact without rebuilding.

## The pipeline

```text
PackageInstaller::run()
│
├─ 1. resolvePackages()
│     ├─ #[ResolveBuild] on each target adds extra dependencies
│     ├─ DependencyResolver builds the package graph
│     ├─ toolchain packages are prepended when something is compiled
│     └─ 'tools' dependencies are prepended so they install first
│
├─ 2. validatePackagesBeforeBuild()
│     ├─ extension OS support (php-extension.os)
│     └─ library must have a build stage or a platform binary
│
├─ 3. download artifacts (unless --no-download)
│     ├─ build packages prefer source
│     ├─ packages without a build stage force their platform binary
│     └─ tools may be downloaded as binaries
│
├─ 4. extractSourceArtifacts()
│     └─ php-src is extracted first, then other sources
│
├─ 5. validatePackage() (#[Validate]) for every package
│
├─ 6. for each package in dependency order
│     ├─ not a build package + platform binary → installBinary()
│     └─ has source and a build stage (or is a build package) → buildPackage()
│           ├─ #[PatchBeforeBuild] for non-virtual targets
│           ├─ runStage('build')
│           │     BeforeStage hooks → build callback → AfterStage hooks
│           ├─ install the package license (config `license`)
│           ├─ record the tool version (tool packages built from source)
│           └─ write the install stamp
│
├─ 7. emitPostInstallEvents()
│     ├─ runStage('postInstall') for packages that define it
│     └─ export license files to buildroot/license
│
├─ 8. ensure required tools; warn about missing toolchain packages
└─ 9. write buildroot/build-manifest.json
```

`--with-suggests` (`-L`/`-E`) promotes `suggests` entries to dependencies before resolution. `--with-packages` adds explicit packages. A package resolved only as a dependency is installed from a platform binary when one exists; a package explicitly passed to `build:libs` or selected as a target is always built from source.

## Stages by package type

### Library and tool packages

`#[BuildFor('OS')]` registers a method as the package's `build` stage when the OS matches the host. A recipe can register additional stages with `#[Stage]`, and `packPrebuilt` exists for libraries in pack mode.

```text
build:libs zlib
  resolve → download → extract → validate
  package zlib:
    PatchBeforeBuild hooks
    build
      BeforeStage('zlib', 'build')
      zlib build callback (configure/make or CMake)
      AfterStage('zlib', 'build')
    license + install stamp
```

Build executors (`UnixAutoconfExecutor`, `UnixCMakeExecutor`, `WindowsCMakeExecutor`) configure, compile, and install into the package's `buildroot` prefix. A library's `getInstallFiles()` is derived from `static-libs`, `headers`, `pkg-configs`, and `static-bins`; tools declare `tool.provides`. If those outputs exist and the install stamp matches, a later run skips the build (`isInstalled()`).

### Extension packages

On Linux and macOS, an extension whose config allows shared builds gets a default `build` stage implemented with phpize. Its internal steps are themselves stages, so they can be hooked:

```text
ext-<name>:
  PatchBeforeBuild hooks
  build
    BeforeStage('ext-<name>', 'build')
    buildSharedForUnix
      phpizeForUnix      ← BeforeStage/AfterStage hooks
      configureForUnix   ← BeforeStage/AfterStage hooks
      makeForUnix        ← BeforeStage/AfterStage hooks
    AfterStage('ext-<name>', 'build')
```

Static extensions are compiled inside the PHP target instead: before `buildconf`, the target links each extension's source root into `php-src/ext/{name}`; the target's `configure` receives the `--enable-*` arguments and `make` compiles the extension into PHP. Extension classes that need to patch the compiled tree use `getBuildDir()`; `getSourceDir()`/`getSourceRoot()` remain the artifact source.

On Windows there is no default phpize build stage; extensions are built in-tree by the PHP target.

### PHP targets

The `php` target (shared by `php-cli`, `php-fpm`, `php-micro`, `php-cgi`, `php-embed`, and `frankenphp`) is the largest stage graph:

```text
php (Unix):
  BeforeStage('php', 'build')      hardcoded INI, source sync, extension patches
  build
    buildconfForUnix
    configureForUnix
    makeForUnix
    unixBuildSharedExt
  postInstall
    smokeTestForUnix
      smokeTestCliForUnix
      smokeTestCgiForUnix
      smokeTestMicroForUnix
      smokeTestEmbedForUnix

php (Windows):
  build
    buildconfForWindows
    configureForWindows
    makeForWindows
  postInstall
    smokeTestForWindows
```

`frankenphp` is a separate Go binary built on top of the embed SAPI: its `build` stage calls `buildFrankenphpForUnix`/`buildFrankenphpForWindows`. On Unix the matching smoke test runs immediately after the build; on Windows it runs from `postInstall` like the other SAPIs. Cross builds skip the post-install smoke tests because the produced binaries cannot run on the build host.

## Hooks and the lifecycle

| Hook | Fires |
|---|---|
| `#[PatchBeforeBuild]` | Once per build, before `build`, after source extraction and `#[Validate]` |
| `#[BeforeStage('pkg', 'stage')]` | Immediately before the stage callback, for every `runStage()` call |
| `#[AfterStage('pkg', 'stage')]` | Immediately after the stage callback; receives `return_value` |
| `#[Validate]` | After download/extraction, before the build loop |
| `#[Info]` | When the installer prints build options for packages it is about to build |
| `#[AfterSourceExtract]` / `#[AfterBinaryExtract]` | During artifact extraction, before package validation/build |

A hook may target any registered stage, including the internal steps above (`buildconfForUnix`, `configureForUnix`, `makeForUnix`, `phpizeForUnix`, …). See [Lifecycle Hooks](./extending/lifecycle-hooks) for registration order, `only_when_package_resolved`, and `#[ConditionalOn]`.

## Platform selection

`#[BuildFor('OS')]` compares the value with `PHP_OS_FAMILY` of the process running `spc`, and `Package::addBuildFunction()` installs the method as the `build` stage only for that host. Consequences:

- A recipe with only `#[BuildFor('Windows')]` has no `build` stage when `spc` runs on Linux; `build:libs` rejects it and `install-pkg` can only use a platform binary.
- Selection is by **host**, not by `SPC_TARGET`. A cross build still runs the host OS's build method; use `SystemTarget::getTargetOS()`/`getTargetArch()` inside the method for target-specific flags.
- The stage list is validated at startup. A hook on a stage that does not exist is an error unless the target package has no build function for the current OS, which keeps platform-specific hook declarations loadable on other platforms.

## Failure and resumption

- A failing stage throws an `SPCException`; the package class, stage name, and call chain are attached to the error, and the exception handler prints the package/stage context. Executors copy `config.log`, `CMakeError.log`, `CMakeOutput.log`, and `CMakeConfigureLog.yaml` into `log/` when available.
- `#[PatchBeforeBuild]` can write a `.spc-patched` marker (by returning `true`) to avoid re-applying a one-way patch on the next run. A partial or failed build should not write the marker.
- A successful build writes the install stamp; the next run skips packages whose declared outputs and stamp still match. To force a rebuild, remove the package outputs or run `spc reset` (by default it removes `buildroot/` and `source/`; add `--with-pkgroot` and/or `--with-download` for those caches).
- `build-manifest.json` records the resolved packages, versions, target, and build options for the run; it is written only when at least one package is built, so a pure install does not overwrite an existing manifest.

## Inspecting the pipeline

```bash
# All stages and the class/method behind them
bin/spc dev:dump-stages "php,ext-redis,zlib" /tmp/stages.json

# Config, artifact, cache, and annotation metadata for a package
bin/spc dev:info php

# Is a package already considered installed?
bin/spc dev:is-installed zlib
```

The generated `buildroot/build-manifest.json` and the logs under `log/` are the best record of what a real run actually did.
