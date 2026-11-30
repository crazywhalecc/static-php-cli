# 依赖注入

StaticPHP 在小型静态门面 `StaticPHP\DI\ApplicationContext` 后面使用 [PHP-DI](https://php-di.org/) 7。容器启用了自动装配和 PHP attribute，回调（package stage、hook、artifact 回调、Doctor fix）都通过它调用，因此参数可以自动解析。

## 容器生命周期

`ApplicationContext` 每个进程拥有一个容器：

- `getContainer()` 使用默认定义惰性初始化容器。
- `initialize(array $options)` 显式构建容器。如果容器已存在会抛异常，并接受 `debug` 和 `definitions`（PHP-DI 定义）。在任何服务被解析后调用 `initialize()` 都是错误的；仅可在测试中使用 `reset()` 后重新初始化。
- `get($id)`、`has($id)`、`set($id, $value)` 读写条目。
- `invoke(callable $callback, array $context = [])` 解析回调参数并调用它。
- `reset()` 丢弃容器，用于测试隔离。

门面通常在首次使用时初始化，因此扩展代码不需要单独的 bootstrap 步骤。

## 解析规则

`CallbackInvoker::invoke()` 按以下顺序解析每个参数：

1. **按类型名匹配 context** —— 例如 `LibraryPackage::class => $package`。
2. **按参数名匹配 context** —— 例如 `$env`、`$old_version`、`$target_path`、`$platform`、`$shared`。
3. **按类型从容器解析** —— 容器中绑定的任何类或接口。
4. 参数的默认值。
5. 如果参数可为 null，则为 `null`。
6. 否则抛出 `SPCInternalException`（“Cannot resolve parameter …”）。

Context 中的对象值会扩展为具体类、所有父类和所有实现的接口，因此类型为 `Package`、`LibraryPackage` 或 `ToolPackage` 的参数都能匹配同一个注入对象。

标量参数永远不会自动装配。它们由 context（按名称）提供，或者必须有默认值。如果回调需要 `int $concurrency`，请注入 `PackageBuilder` 并读取 `->concurrency`。

抛出 `StaticPHP\Exception\SkipException` 的回调会被视为跳过：invoker 记录调试消息并返回 `null`。

## 内置服务

以下条目由框架建立，可以安全注入：

| 服务 | 注册方 | 说明 |
|---|---|---|
| `PackageInstaller` | `PackageInstaller::__construct()` | 当前构建/安装运行 |
| `PackageBuilder` | `PackageInstaller::__construct()` | 并发数、选项、参数 |
| `ToolchainInterface` | `ToolchainManager::initToolchain()` | 当前编译器 toolchain |
| `ArtifactCache` | 自动装配 | 下载缓存，默认为 `downloads/.cache.json` |
| `InputInterface` / `OutputInterface` | `ApplicationContext::bindCommandContext()` | 命令执行期间可用 |
| `ContainerInterface` / `Container` | 默认定义 | 容器自身 |
| `CallbackInvoker` | 默认定义 | 由 `ApplicationContext::invoke()` 使用 |
| `DirDiff` | pack 模式下的 `PackageInstaller` | 仅在跟踪 buildroot 变更时绑定 |

解析后的容器条目会在容器生命周期内缓存，因此 `ApplicationContext::get(ArtifactCache::class)` 在一次运行中返回同一实例。

## 使用 `ApplicationContext::get()`

在命令、stage 或 hook 内部：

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

`has()` 是检查可选绑定的受支持方式。对不存在的条目调用 `get()` 会抛 PHP-DI `NotFoundException`；`getContainer()->get()` 行为相同。

## 注入到命令

StaticPHP 命令是 Symfony Console 命令。内置命令由 `ConsoleApplication` 构造，Registry 贡献的命令由 `Registry::loadRegistry()` 用 `new $class()` 构造。因此**构造函数注入不可用**：自定义命令必须有无参构造函数。

改为在 `configure()`/`handle()` 时注册服务：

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

`BaseCommand` 在 `handle()` 之前把当前 input/output 绑定到容器，因此从命令运行的回调也可以注入 `InputInterface` 和 `OutputInterface`。Registry 命令类必须位于 `command.psr-4` 映射的目录中，并且必须可以在无参数的情况下实例化。

## 注册自定义服务

`spc.registry.yml` 中没有 `services` 段；Registry 加载器不支持服务定义。Registry 可以用代码注册服务。最早的可靠 hook 是 `#[InitPackage]`，它在 Registry 加载期间、命令执行之前运行：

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

建议：

- 优先绑定类或接口 ID（`MyService::class`），而不是任意字符串。部分 core recipe 使用 `'mpir_vs_ver_dir'` 之类的字符串 ID 作为运行期轻量值；这很方便，但没有类型安全。
- 如果其他代码可能已经注册了该服务，先调用 `has()` 再 `set()`。`set()` 会覆盖已有条目，包括框架条目。
- 不要覆盖 `PackageInstaller`、`PackageBuilder`、`ToolchainInterface`、`InputInterface` 或 `OutputInterface`。它们由框架拥有，并会在运行中的特定时刻被替换。
- `ApplicationContext::initialize(['definitions' => [...]])` 可以添加 PHP-DI 定义，但只能在容器创建之前使用。正常的 `spc` 运行会在首次使用时惰性创建容器，而其他 recipe 在你的 `#[InitPackage]` 运行时可能已经解析过服务，因此它不是可靠的 Registry hook；该 API 面向嵌入和测试。
- `ApplicationContext::reset()` 用于测试隔离。不要在构建期间调用；所有框架绑定都会丢失。

## 注入到 stage、构建方法和 hook

任何通过 `ApplicationContext::invoke()` 调用的回调都可以接收服务和 package 上下文。框架在构建 stage（`Package::runStage()`）、hook、artifact 回调、Doctor fix 以及 `#[Info]`/`#[Validate]` 回调中都使用这一机制。

```php
#[BuildFor('Linux')]
public function build(LibraryPackage $lib, PackageInstaller $installer, PackageBuilder $builder): void
{
    $toolchain = ApplicationContext::get(ToolchainInterface::class);
    // ...
}
```

Package 对象也会以 `Package::class` 和具体类出现在 context 中，因此对于 library stage，以下签名等价：

```php
public function build(LibraryPackage $lib): void {}
public function build(Package $package): void {}
```

需要调用方提供值的 hook 按参数名读取：

```php
#[AfterStage('ext-phar', 'build')]
public function afterBuild(PhpExtensionPackage $pkg, mixed $return_value = null): void
{
    // $return_value is added to the context by Package::runStage()
}
```

Artifact 回调同理。`#[CustomBinary]` 回调从 context 接收 `Artifact` 和 `ArtifactDownloader`，而 `#[CustomSourceCheckUpdate]` 回调按名称接收 `old_version`：

```php
#[CustomSourceCheckUpdate('my-artifact')]
public function checkUpdate(ArtifactDownloader $downloader, ?string $old_version): CheckUpdateResult
{
    // ...
}
```

拿不准时，对可选服务使用 `ApplicationContext::has()`，并给参数默认值或可空类型。这样即使可选子系统未激活，回调仍然可用。
