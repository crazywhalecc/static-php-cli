---
aside: false
---

# craft.yml 配置详解

<!--@include: ../../deps-craft-yml.md-->

## 自动 PGO 训练 {#pgo}

在 `build-options.pgo-train` 下按执行顺序列出[训练工作负载](../guide/cli-reference#pgo)。
以下示例使用跟踪式 JIT 训练 CLI 和 FrankenPHP。执行 `spc craft` 即可完成编译、训练和重新编译。

```yaml
extensions: [opcache]
sapi: [cli, frankenphp]
build-options:
  enable-zts: true
  pgo-train: [zend, hello]
  pgo-jit: true
```

省略 `pgo-jit` 即可使用默认的 JIT 设置。含冒号的条目建议加上引号，如 `'symfony:./demo'` 或 `'exec:./run.sh'`。
