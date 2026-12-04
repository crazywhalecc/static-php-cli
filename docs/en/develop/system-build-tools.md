# Compilation Tools

<!-- TODO: Migrate and update from v2 system-build-tools.md.
  Cover v3 additions: WindowsCMakeExecutor, vswhere.exe detection, LLVM/Clang for FrankenPHP. -->

| Executor | Platform | Behavior |
|---|---|---|
| `UnixCargoExecutor` | Linux/macOS, Cargo | Runs locked release builds with the host's Rust toolchain and resolves CFLAGS for the selected C toolchain. Returns the Cargo release directory |
