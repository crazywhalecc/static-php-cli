# Build Lifecycle

## PHP PGO stages {#pgo}

With [`--pgo-train`](../guide/cli-reference#pgo), `instrumentPgo` builds an instrumented PHP.
Once the requested modules and server are available, `trainPgo` runs the workloads before the final build and smoke tests.
Use `BeforeStage` or `AfterStage` to add training, or select `--pgo-train=hooks` to provide all training yourself.

For example, place this class in your registry's package namespace with `workload.php` beside it.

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

Pass the [training environment](../guide/env-vars#pgo-env) to each process.
Before `instrumentPgo`, a hook can select an existing server linked to shared PHP with `$training->useFrankenphp($binary)`.
Before `trainPgo`, a hook can load shared modules with `$training->loadExtensions($installer, ['pdo', 'pdo_sqlite'])` and prepare its fixtures.
If setup ran the instrumented PHP, call `$training->resetProfiles()` before any training to discard the setup counters.
Use `$training->addWorkloads(['zend', 'hello'])` to append workloads.
After the hooks finish, SPC checks for fresh profiles, merges Clang data with `llvm-profdata`, rebuilds PHP and removes the temporary training directory.

<!-- TODO: Describe the full build pipeline stage sequence.
  When each hook fires: #[BeforeStage], #[AfterStage], #[PatchBeforeBuild].
  How platform selection (#[BuildFor]) works at runtime.
  Diagram of stage order for a typical library and extension build. -->
