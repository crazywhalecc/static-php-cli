# Compilation Tools

<!-- TODO: Migrate and update from v2 system-build-tools.md.
  Cover v3 additions: WindowsCMakeExecutor, vswhere.exe detection, LLVM/Clang for FrankenPHP. -->

| Executor | Platform | Behavior |
|---|---|---|
| `UnixCargoExecutor` | Linux/macOS, Cargo | Runs locked release builds with the host's Rust toolchain and resolves CFLAGS for the selected C toolchain. Returns the Cargo release directory |
| `UnixExtPhpRsExecutor` | Native Linux/macOS, ext-php-rs | Builds shared extensions or links one Rust extension into PHP. For static pqcrypto, first run `bin/spc build:php "" --build-cli --build-embed` to install the CLI, php-config and headers. Then run `bin/spc build:php pqcrypto --build-cli` with the same PHP version and ZTS setting. |

**Dead code elimination**: `-ffunction-sections -fdata-sections` combined with `--gc-sections` on Linux removes unused functions and data, keeping binaries smaller. macOS does not enable dead stripping by default: symbols that appear unused to the static linker may still be referenced by dynamically loaded shared extensions, so retaining them preserves extension compatibility.
