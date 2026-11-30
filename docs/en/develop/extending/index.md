# Extending StaticPHP

StaticPHP is extended through **Registries**. A Registry is a declaration file (`spc.registry.yml`) plus the YAML package/artifact definitions and PHP classes it points to. Every extension strategy below ends up feeding the same loader: the `core` Registry is loaded first, then optional registries, and all package definitions are merged into one build graph.

There are three practical ways to add packages:

| Strategy | Where the code lives | How it is loaded | Best for |
|---|---|---|---|
| Core contribution | `src/Package/` and `config/pkg/` in the StaticPHP repository | Built-in `core` Registry (`/spc.registry.yml`) | Packages that should ship with StaticPHP and be maintained upstream |
| External Registry | Any directory; declaration file passed via `SPC_REGISTRIES` | Loaded after `core` and the working-directory registry | Private, in-house, or experimental packages that should not be upstreamed |
| Vendor mode | A Composer library plus a registry file in the consuming project root | `spc_mode()` detects the `vendor/` install; the working directory's `spc.registry.yml` is loaded | Reusing build logic across projects or distributing it as a Composer package |

::: tip
All three strategies use the same Package and Artifact schemas. Moving a package between them is mostly a change of location and registry wiring, not a rewrite.
:::

## Strategy 1: Contribute to core

Add or edit files directly in the StaticPHP checkout:

- `config/pkg/ext/` for PHP extensions, `config/pkg/lib/` for libraries, `config/pkg/target/` for targets, `config/pkg/tool/` for host tools.
- `config/artifact/` only when an Artifact is shared by several packages or needs complex/custom behavior.
- `src/Package/<Type>/` for recipe classes (build commands, patches, hooks, custom configure arguments).

The root `spc.registry.yml` already maps the `Package` namespace to `src/Package/`, so new classes are discovered automatically by PSR-4. Classes are matched to packages by their `#[Library]`, `#[Extension]`, `#[Target]`, or `#[Tool]` attribute; the YAML definition must already exist with a matching `type`.

Use this strategy when the package is generally useful and you intend to open a pull request. Read [Contributing](/en/contributing/) first, and run `bin/spc dev:lint-config` plus `composer cs-fix` before submitting.

## Strategy 2: External Registry

An external Registry is a self-contained directory with a declaration file:

```text
my-spc-packages/
├── spc.registry.yml
├── config/
│   └── mylib.yml
└── src/
    └── MyLib.php
```

`spc.registry.yml`:

```yaml
name: my-spc-packages
package:
  config:
    - config/mylib.yml
  psr-4:
    MyExtension: src
```

`config/mylib.yml`:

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

`src/MyLib.php`:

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

Point `SPC_REGISTRIES` at one or more registry declaration files (separated by `:`, like `PATH`) and run a normal build:

```bash
SPC_REGISTRIES=/absolute/path/my-spc-packages/spc.registry.yml \
  bin/spc build:libs mylib
```

Notes:

- Paths inside a registry file are resolved relative to that file, so the external directory can live anywhere.
- External registries are loaded after `core`. Package names are global, not namespaced by registry: use a unique, preferably vendor-prefixed name to avoid colliding with a core package.
- Redefining an existing core package from an external registry is **not supported**. The current loader does not reject a duplicate name, but neither the class merge nor the resulting build behavior is covered by any compatibility guarantee.
- If the registry carries its own Composer dependencies, set `autoload` so they are required before the package classes are scanned. The path must exist; a missing autoload file aborts Registry loading.
- `SPC_REGISTRIES` must be present on every invocation; it is not persisted anywhere.

## Strategy 3: Vendor mode

Vendor mode is for projects that consume StaticPHP as a library:

```bash
composer require crazywhalecc/static-php-cli
```

When StaticPHP is installed under `vendor/`, it switches to vendor mode and, in addition to `core`, loads `spc.registry.yml` from the **current working directory** (the consuming project root). Put that registry in your project and point it at classes and configs shipped by your Composer package or by your own source tree:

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

Because the registry's `autoload` is the project's `vendor/autoload.php`, your classes are loaded by Composer and the registry scanner only needs to discover them. Run the Composer-provided binary from the project root:

```bash
vendor/bin/spc build:libs mylib
```

If the build logic lives in a separate Composer library, ship its `config/` and `src/` inside that library and have the consuming project's root registry list them with paths relative to the **project root registry**, for example `vendor/acme/spc-packages/config/`. A library's own `spc.registry.yml` is not loaded automatically, because vendor-mode detection reads the working directory, not each installed package.

## Minimal end-to-end example

The example above already contains the three required pieces. The complete flow is:

1. Define the package in YAML (`config/mylib.yml`) — type, artifact, outputs.
2. Write the recipe class (`src/MyLib.php`) — `#[Library('mylib')]` plus a `#[BuildFor]` method per OS.
3. Declare the registry (`spc.registry.yml`) — config paths and PSR-4 namespace.
4. Make the registry visible: `SPC_REGISTRIES=...` or a vendor-mode project root registry.
5. Run `bin/spc build:libs mylib` (or `vendor/bin/spc build:libs mylib`).

For extensions, the flow is the same but the package name must start with `ext-`, the type is `php-extension`, and the package is built through a PHP target:

```bash
SPC_REGISTRIES=/absolute/path/my-spc-packages/spc.registry.yml \
  bin/spc build:php "myext" --build-cli
```

See [Writing Package Classes](./package-classes) for class details, [Annotations Reference](./annotations) for every attribute, [Lifecycle Hooks](./lifecycle-hooks) for hook ordering, [Dependency Injection](./dependency-injection) for service access, and [Custom Artifact](./custom-artifact) for `type: custom`.
