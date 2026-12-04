# 编译工具

<!-- TODO: 从 v2 system-build-tools.md 迁移并更新。
  涵盖 v3 新增内容：WindowsCMakeExecutor、vswhere.exe 检测、FrankenPHP 的 LLVM/Clang 支持。 -->

| Executor | 平台 | 用途 |
|---|---|---|
| `UnixCargoExecutor` | Linux/macOS，Cargo | 使用宿主机的 Rust 工具链执行锁定依赖版本的 release 构建，根据所选 C 工具链解析 CFLAGS，并返回 Cargo release 输出目录 |
| `UnixExtPhpRsExecutor` | Linux/macOS 原生构建，ext-php-rs | 构建共享扩展，或将一个 Rust 扩展静态链接到 PHP。静态构建 pqcrypto 时，先运行 `bin/spc build:php "" --build-cli --build-embed` 安装 CLI、php-config 和头文件，再使用相同的 PHP 版本和 ZTS 设置运行 `bin/spc build:php pqcrypto --build-cli`。 |

**无用代码消除**：在 Linux 上，`-ffunction-sections -fdata-sections` 配合 `--gc-sections` 可移除未使用的函数和数据，让二进制更精简。macOS 默认不启用 dead stripping：静态链接器认为未使用的符号仍可能被动态加载的共享扩展引用，因此保留这些符号有助于确保扩展兼容性。
