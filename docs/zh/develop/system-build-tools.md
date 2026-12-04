# 编译工具

<!-- TODO: 从 v2 system-build-tools.md 迁移并更新。
  涵盖 v3 新增内容：WindowsCMakeExecutor、vswhere.exe 检测、FrankenPHP 的 LLVM/Clang 支持。 -->

| Executor | 平台 | 用途 |
|---|---|---|
| `UnixCargoExecutor` | Linux/macOS，Cargo | 使用宿主机的 Rust 工具链执行锁定依赖版本的 release 构建，根据所选 C 工具链解析 CFLAGS，并返回 Cargo release 输出目录 |
