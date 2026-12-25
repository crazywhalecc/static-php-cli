---
aside: false
---

# craft.yml Configuration

<!--@include: ../../deps-craft-yml.md-->

## Automatic PGO training {#pgo}

List [training workloads](../guide/cli-reference#pgo) under `build-options.pgo-train` in execution order.
This example trains the CLI and FrankenPHP with tracing JIT. Run `spc craft` to build, train and rebuild.

```yaml
extensions: [opcache]
sapi: [cli, frankenphp]
build-options:
  enable-zts: true
  pgo-train: [zend, hello]
  pgo-jit: true
```

Omit `pgo-jit` to use the default JIT settings. Quote entries containing a colon, such as `'symfony:./demo'` or `'exec:./run.sh'`.
