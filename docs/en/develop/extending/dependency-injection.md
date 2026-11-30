# Dependency Injection

StaticPHP uses [PHP-DI](https://php-di.org/) 7 behind a small static facade, `StaticPHP\DI\ApplicationContext`. Autowiring and PHP attributes are enabled on the container, and callbacks (package stages, hooks, artifact callbacks, Doctor fixes) are invoked through it so their parameters can be resolved automatically.

## The container lifecycle

`ApplicationContext` owns one container per process:

- `getContainer()` lazily initializes the container with default definitions.
- `initialize(array $options)` builds it explicitly. It throws if a container already exists and accepts `debug` and `definitions` (PHP-DI definitions). Calling `initialize()` after anything has resolved a service is an error; use `reset()` first only in tests.
- `get($id)`, `has($id)`, `set($id, $value)` read and write entries.
- `invoke(callable $callback, array $context = [])` resolves a callback's parameters and calls it.
- `reset()` drops the container; intended for test isolation.

The facade is normally initialized on first use, so there is no separate bootstrap step for extension code.

## Resolution rules

`CallbackInvoker::invoke()` resolves each parameter in order:

1. **Context by type name** — for example `LibraryPackage::class => $package`.
2. **Context by parameter name** — for example `$env`, `$old_version`, `$target_path`, `$platform`, `$shared`.
3. **Container by type** — any class or interface bound in the container.
4. The parameter's default value.
5. `null` if the parameter is nullable.
6. Otherwise a `SPCInternalException` (“Cannot resolve parameter …”).

Object values in the context are expanded to their concrete class, every parent class, and every implemented interface, so a parameter typed `Package`, `LibraryPackage`, or `ToolPackage` matches the same injected object.

Primitive parameters are never autowired. They are supplied by context (by name) or must have a default. If a callback needs an `int $concurrency`, inject `PackageBuilder` and read `->concurrency` instead.

Callbacks that throw `StaticPHP\Exception\SkipException` are treated as skipped: the invoker logs a debug message and returns `null`.

## Built-in services

These entries are set up by the framework and are safe to inject:

| Service | Registered by | Notes |
|---|---|---|
| `PackageInstaller` | `PackageInstaller::__construct()` | Current build/install run |
| `PackageBuilder` | `PackageInstaller::__construct()` | Concurrency, options, arguments |
| `ToolchainInterface` | `ToolchainManager::initToolchain()` | Active compiler toolchain |
| `ArtifactCache` | autowired | Download cache, defaults to `downloads/.cache.json` |
| `InputInterface` / `OutputInterface` | `ApplicationContext::bindCommandContext()` | Available once a command is executing |
| `ContainerInterface` / `Container` | default definitions | The container itself |
| `CallbackInvoker` | default definitions | Used by `ApplicationContext::invoke()` |
| `DirDiff` | `PackageInstaller` in pack mode | Only bound while tracking buildroot changes |

Resolved container entries are cached for the container's lifetime, so `ApplicationContext::get(ArtifactCache::class)` returns the same instance throughout a run.

## Using `ApplicationContext::get()`

Inside a command, a stage, or a hook:

```php
use StaticPHP\Artifact\ArtifactCache;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Package\PackageBuilder;

$cache = ApplicationContext::get(ArtifactCache::class);
$concurrency = ApplicationContext::get(PackageBuilder::class)->concurrency;

if (ApplicationContext::has(SomeOptionalService::class)) {
    ApplicationContext::get(SomeOptionalService::class)->run();
}
```

`has()` is the supported way to check for optional bindings. `get()` on a missing entry throws a PHP-DI `NotFoundException`; `getContainer()->get()` has the same behavior.

## Injecting into commands

StaticPHP commands are Symfony Console commands. Built-in commands are constructed by `ConsoleApplication`, and commands contributed by a Registry are constructed with `new $class()` by `Registry::loadRegistry()`. **Constructor injection is therefore not available**: a custom command must have a no-argument constructor.

Register services in `configure()`/`handle()` time instead:

```php
use StaticPHP\Command\BaseCommand;
use StaticPHP\DI\ApplicationContext;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('my-command', 'Do something useful')]
class MyCommand extends BaseCommand
{
    public function handle(): int
    {
        $service = ApplicationContext::get(MyService::class);
        $this->output->writeln($service->describe());

        return self::SUCCESS;
    }
}
```

`BaseCommand` binds the current input/output into the container before `handle()`, so `InputInterface` and `OutputInterface` can also be injected into callbacks that run from a command. Registry command classes must live in the directory mapped by `command.psr-4`, and they must be instantiable without arguments.

## Registering custom services

There is no `services` section in `spc.registry.yml`; the registry loader has no service-definition support. A Registry can register services in code. The earliest reliable hook is `#[InitPackage]`, which runs while the Registry is being loaded, before commands execute:

```php
use StaticPHP\Attribute\Package\InitPackage;
use StaticPHP\Attribute\Package\Library;
use StaticPHP\DI\ApplicationContext;

#[Library('mylib')]
class mylib
{
    #[InitPackage]
    public function registerServices(): void
    {
        if (!ApplicationContext::has(MyService::class)) {
            ApplicationContext::set(MyService::class, new MyService());
        }
    }

    #[BuildFor('Linux')]
    public function build(LibraryPackage $lib, MyService $service): void
    {
        $service->beforeBuild($lib);
    }
}
```

Guidelines:

- Prefer binding a class or interface ID (`MyService::class`) over an arbitrary string. Several core recipes use string IDs such as `'mpir_vs_ver_dir'` as lightweight run-scoped values; that is convenient but not type-safe.
- Call `has()` before `set()` if other code might have registered the service already. `set()` overwrites an existing entry, including framework entries.
- Do not overwrite `PackageInstaller`, `PackageBuilder`, `ToolchainInterface`, `InputInterface`, or `OutputInterface`. They are owned by the framework and are replaced at specific points in the run.
- `ApplicationContext::initialize(['definitions' => [...]])` can add PHP-DI definitions, but it is only usable before the container is created. A normal `spc` run creates the container lazily on first use, and other recipes may already have resolved services by the time your `#[InitPackage]` runs, so this is not a reliable registry hook; the API is intended for embedding and tests.
- `ApplicationContext::reset()` is for test isolation. Do not call it during a build; all framework bindings would be lost.

## Injecting into stages, build methods, and hooks

Any callback invoked through `ApplicationContext::invoke()` can receive services and the package context. The framework uses this for build stages (`Package::runStage()`), hooks, artifact callbacks, Doctor fixes, and `#[Info]`/`#[Validate]` callbacks.

```php
#[BuildFor('Linux')]
public function build(LibraryPackage $lib, PackageInstaller $installer, PackageBuilder $builder): void
{
    $toolchain = ApplicationContext::get(ToolchainInterface::class);
    // ...
}
```

The package object is also available under `Package::class` and the concrete class in the context, so these signatures are equivalent for a library stage:

```php
public function build(LibraryPackage $lib): void {}
public function build(Package $package): void {}
```

A hook that needs a value supplied by its caller reads it by parameter name:

```php
#[AfterStage('ext-phar', 'build')]
public function afterBuild(PhpExtensionPackage $pkg, mixed $return_value = null): void
{
    // $return_value is added to the context by Package::runStage()
}
```

Artifact callbacks work the same way. `#[CustomBinary]` callbacks receive `Artifact` and `ArtifactDownloader` from context, and `#[CustomSourceCheckUpdate]` callbacks receive `old_version` by name:

```php
#[CustomSourceCheckUpdate('my-artifact')]
public function checkUpdate(ArtifactDownloader $downloader, ?string $old_version): CheckUpdateResult
{
    // ...
}
```

When in doubt, use `ApplicationContext::has()` for an optional service and give the parameter a default or nullable type. That keeps a callback usable in contexts where the optional subsystem is not active.
