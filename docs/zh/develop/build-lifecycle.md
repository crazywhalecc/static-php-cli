# 构建生命周期

## PHP PGO 阶段 {#pgo}

启用 [`--pgo-train`](../guide/cli-reference#pgo) 后，`instrumentPgo` 阶段会编译带插桩的 PHP。
所选模块和服务器就绪后，`trainPgo` 阶段会在最终编译和冒烟测试前运行各个工作负载。
使用 `BeforeStage` 或 `AfterStage` 添加训练步骤，也可以指定 `--pgo-train=hooks` 自行完成全部训练。

例如，将以下类放在注册表的包命名空间中，并将 `workload.php` 放在同一目录下。

```php
use StaticPHP\Attribute\Package\AfterStage;
use StaticPHP\Util\Pgo\PgoTraining;

class AppTraining
{
    #[AfterStage('php', 'trainPgo')]
    public function train(PgoTraining $training): void
    {
        shell()->setEnv($training->env)->exec(
            escapeshellarg($training->php) . ' ' . escapeshellarg(__DIR__ . '/workload.php')
        );
    }
}
```

请将[训练环境](../guide/env-vars#pgo-env)传给各个进程。
在 `instrumentPgo` 之前，钩子可以调用 `$training->useFrankenphp($binary)` 选择链接到共享 PHP 库的现有服务器。
在 `trainPgo` 之前，钩子可以通过 `$training->loadExtensions($installer, ['pdo', 'pdo_sqlite'])` 加载共享扩展并准备训练数据。
如果准备工作运行了插桩版 PHP，请在训练开始前调用 `$training->resetProfiles()` 清空准备期间的计数。
使用 `$training->addWorkloads(['zend', 'hello'])` 追加训练任务。
所有钩子执行完毕后，SPC 会检查是否生成了新的性能数据，使用 `llvm-profdata` 合并 Clang 数据，重新编译 PHP 并删除临时训练目录。

<!-- TODO: 完整构建流水线阶段顺序说明。
  各 Hook 触发时机：#[BeforeStage]、#[AfterStage]、#[PatchBeforeBuild]。
  #[BuildFor] 运行时平台选择机制。典型 library 和 extension 构建的阶段顺序图示。 -->
