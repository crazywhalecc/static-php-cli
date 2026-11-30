# 预构建 PHP 二进制

StaticPHP 项目为常见扩展组合提供开箱即用的静态 PHP 二进制，无需在本机做任何编译：
选定组合、PHP 大版本和平台，下载压缩包即可使用。

::: tip
本页讲的是**使用**已发布的二进制。如果你需要自定义扩展集合，请参考
[第一次构建](./first-build) 自行编译。
:::

## 发布了什么

| 组合 | 扩展数量 | 平台 | 典型用途 |
|---|---|---|---|
| `minimal` | 7 | Linux、macOS（x86_64、aarch64） | 小型 CLI 工具 |
| `common` | 37 | Linux、macOS（x86_64、aarch64） | 典型 Web 应用（curl、gd、PDO、redis、zip 等） |
| `bulk` | 56 | Linux、macOS（x86_64、aarch64） | 全量，含 swoole、imagick、opentelemetry、protobuf |
| `gnu-bulk` | 56 | Linux（x86_64、aarch64），glibc 2.17 目标 | 面向较旧 glibc 发行版的 `bulk` |
| `spc-min` | 7 | Windows（x86_64） | Windows 上的小型 CLI 工具 |
| `spc-max` | 50 | Windows（x86_64） | Windows 上的全量组合 |

每个组合都提供 `cli`、`micro`、`fpm` 三种 SAPI，Windows 只有 `cli` 和 `micro`。

某次构建的确切扩展列表记录在该版本的元数据里（`build-command` 字段），可以随时查证。

::: info PHP 8.6
hosted 发布目前提供 PHP 8.2–8.5。构建器已支持 PHP 8.6，但 `bulk`/`gnu-bulk` 包含尚不支持
PHP 8.6 的 Swoole，因此暂未发布 8.6 的预编译组合。如现在需要 8.6，请从源码构建并排除 Swoole。
:::

## 下载地址布局

每个组合一个目录：

```
https://dl.static-php.dev/v3/php-bin/<combination>/<file>
```

文件名遵循修订（revision）规则：

```
rev 0   php-<version>-<sapi>-<platform>.<ext>
rev N   php-<version>-N-<sapi>-<platform>.<ext>
```

| 字段 | 取值 |
|---|---|
| `<version>` | 完整 PHP 补丁版本，例如 `8.4.28` |
| `<sapi>` | `cli`、`micro`、`fpm`（Windows 没有 `fpm`） |
| `<platform>` | `linux-x86_64`、`linux-aarch64`、`macos-x86_64`、`macos-aarch64`、`win` |
| `<ext>` | Linux/macOS 为 `tar.gz`，Windows 为 `zip` |

压缩包内容：

| SAPI | Linux / macOS 成员 | Windows 成员 |
|---|---|---|
| `cli` | `php` | `php.exe` |
| `micro` | `micro.sfx` | `micro.sfx` |
| `fpm` | `php-fpm` | — |

## 元数据

有两个 JSON 文档描述当前发布内容：每次发布时重写，而压缩包本身永不修改。

`versions.json` —— 各大版本当前指向的 PHP 补丁版本：

```json
{
  "latest": { "8.3": "8.3.37", "8.4": "8.4.28" },
  "version-files": { "8.3": "version_83.json", "8.4": "version_84.json" }
}
```

`version_<MM>.json` —— 按平台记录文件名、大小与校验和（节选）：

```json
{
  "combination": "bulk",
  "php-version": "8.3.37",
  "revision": 1,
  "revisions": [0, 1],
  "spc-ref": "v3@565e5eb",
  "built-at": "2026-11-16T13:42:02Z",
  "build-command": "bin/spc build --build-cli --build-micro --build-fpm \"...\" --dl-with-php=\"8.3.37\"",
  "artifacts": {
    "linux-aarch64": {
      "revision": 1,
      "spc-target": null,
      "cli": {
        "file": "php-8.3.37-1-cli-linux-aarch64.tar.gz",
        "size": 31673079,
        "sha256": "05d98942f389441d8522a350e02ad11b77fb3e57d0101cc4dd50a4dcbd12deb9"
      }
    }
  }
}
```

每个压缩包旁边都有 `<file>.sha256` 校验文件，格式与 `sha256sum` 一致。

该目录下还有随最新构建滚动更新的文件：`README.txt`、`build-manifest.json` 和 `license/`。

### 修订（revision）是按平台记录的

压缩包永不覆盖。重新发布会在旧文件旁边写入新的修订（`rev N`），`revision` / `revisions`
记录这段历史。由于重新发布是按平台逐个构建的，某个平台构建失败时会停留在它上一次的修订，因此：

- `artifacts.<platform>.revision` 对该平台才是权威值；
- 顶层的 `revision` 只是这个组合最新的修订号，**并不保证每个平台都存在该修订**；
- 取文件名时请始终使用 `artifacts.<platform>.<sapi>.file`，不要用顶层 `revision` 自己拼。

## 使用前校验

每个压缩包都有校验文件，元数据里也有同一个哈希：

```bash
base=https://dl.static-php.dev/v3/php-bin/bulk
file=php-8.4.28-1-cli-linux-x86_64.tar.gz
curl -fsSLO "$base/$file"
curl -fsSLO "$base/$file.sha256"
sha256sum -c "$file.sha256"
```

## 一次请求拿到地址

`staticphp.sh` 提供一个单端点，直接解析出最新压缩包并跳转：

```bash
# 为 Linux aarch64 下载最新的 bulk 8.3 CLI 构建
curl -fL -o php "https://staticphp.sh/fetch.php?combination=bulk&version=8.3&os=linux&arch=aarch64&sapi=cli"

# 只看会跳转到哪里，不下载
curl -fsSL "https://staticphp.sh/fetch.php?combination=bulk&version=8.3&format=json"
```

| 参数 | 取值 | 默认值 |
|---|---|---|
| `combination` | `minimal` `common` `bulk` `gnu-bulk` `spc-min` `spc-max` | `common` |
| `version` | `8.2` `8.3` `8.4` `8.5`、精确补丁版本（如 `8.3.37`）或 `latest` | `latest` |
| `os` | `linux` `macos` `windows` | `linux` |
| `arch` | `x86_64` `aarch64`（也接受 `amd64`、`x64`、`arm64`） | `x86_64` |
| `sapi` | `cli` `micro` `fpm`（`fpm` 仅 unix） | `cli` |
| `format` | `json` 时返回解析结果而不跳转 | — |

带 `format=json` 时响应里还有校验和，因此下载后无需再请求一次即可校验：

```json
{
  "combination": "bulk",
  "version": "8.3.37",
  "platform": "linux-aarch64",
  "sapi": "cli",
  "revision": 1,
  "file": "php-8.3.37-1-cli-linux-aarch64.tar.gz",
  "size": 31673079,
  "sha256": "05d98942f389441d8522a350e02ad11b77fb3e57d0101cc4dd50a4dcbd12deb9",
  "url": "https://dl.static-php.dev/v3/php-bin/bulk/php-8.3.37-1-cli-linux-aarch64.tar.gz"
}
```

出错时响应带机器可读的错误码（`invalid_combination`、`version_not_published`、
`sapi_not_published` 等）以及 400、404 或 502 状态码。

该端点只是上面那套元数据之上的便利层：它同样只从 `artifacts.<platform>.<sapi>.file`
取文件名，因此不会给出从未发布过的文件名；如果你不想依赖第三方服务，元数据本身仍然是权威来源。

## 自己解析元数据

不用端点的话，两次请求就够了：

```bash
base=https://dl.static-php.dev/v3/php-bin/bulk
minor=8.3

ver=$(curl -fsSL "$base/versions.json" | jq -r --arg m "$minor" '.latest[$m]')
mm=$(printf '%s' "$ver" | awk -F. '{print $1 $2}')
file=$(curl -fsSL "$base/version_$mm.json" |
  jq -r '.artifacts["linux-aarch64"].cli.file')

curl -fLO "$base/$file"
curl -fsSL "$base/$file.sha256" | sha256sum -c
```

## 辅助脚本

两个客户端封装了上面的全部步骤：自动识别平台、通过端点解析（不可达时回退到元数据）、
校验 SHA-256，并可选解包。

### POSIX shell

```bash
curl -fsSLO https://staticphp.sh/fetch.sh && chmod +x fetch.sh

./fetch.sh                              # 本机适用的最新 common/cli
./fetch.sh -v 8.3 -c bulk               # bulk 8.3 的 cli
./fetch.sh -v 8.3 -c bulk -s micro -e   # 下载 micro.sfx 并解包
./fetch.sh --direct -v 8.3 --json       # 仅走元数据解析，输出 JSON
```

```text
-v, --version VERSION    8.2 | 8.3 | 8.4 | 8.5、精确补丁或 latest            （默认：latest）
-c, --combination NAME   minimal | common | bulk | gnu-bulk | spc-min | spc-max
                         （默认：Windows 上是 spc-max，其它平台是 common）
-s, --sapi NAME          cli | micro | fpm                                    （默认：cli）
-o, --os NAME            linux | macos | windows                              （默认：自动识别）
-a, --arch NAME          x86_64 | aarch64                                     （默认：自动识别）
-d, --dir PATH           下载目录                                             （默认：当前目录）
-e, --extract            在压缩包旁边解包出二进制
    --json               只输出解析结果，不下载
    --direct             跳过端点，直接读取 dl.static-php.dev 元数据
```

### PowerShell

PowerShell 客户端主要面向 Windows（默认组合是 `spc-max`、SAPI 是 `cli`），
也可以通过 PowerShell 7 在 Linux / macOS 上使用——那时请显式指定 Unix 组合或传 `-Os`：

```powershell
iwr -useb https://staticphp.sh/fetch.ps1 -OutFile fetch.ps1

.\fetch.ps1                                          # 本机适用的最新 Windows 构建（spc-max、cli）
.\fetch.ps1 -Version 8.3 -Combination spc-max -Sapi micro -Extract
.\fetch.ps1 -Version 8.3 -Combination spc-min -Extract   # Windows 精简组合
.\fetch.ps1 -Version 8.3 -Direct -Json
```

```text
-Version VERSION        8.2 | 8.3 | 8.4 | 8.5、精确补丁或 latest              （默认：latest）
-Combination NAME       minimal | common | bulk | gnu-bulk | spc-min | spc-max
                        （默认：Windows 上是 spc-max，其它平台是 common）
-Sapi NAME              cli | micro | fpm                                     （默认：cli）
-Os NAME                linux | macos | windows                               （默认：自动识别）
-Arch NAME              x86_64 | aarch64                                      （默认：自动识别）
-Dir PATH               下载目录                                              （默认：当前目录）
-Extract                在压缩包旁边解包出二进制
-Json                   只输出解析结果，不下载
-Direct                 跳过端点，直接读取 dl.static-php.dev 元数据
```

脚本与端点服务都在 [static-php/shell-web](https://github.com/static-php/shell-web)。

## 如何使用这些二进制

**CLI** —— 解包即用：

```bash
tar -xzf php-8.4.28-1-cli-linux-x86_64.tar.gz php
./php -v
./php -m
```

**micro** —— phpmicro 把解释器和你的代码合进一个文件，把你自己的 `.phar` 或 `.php` 追加到
`micro.sfx` 后面即可：

```bash
tar -xzf php-8.4.28-1-micro-linux-x86_64.tar.gz micro.sfx
cat micro.sfx app.phar > app
chmod +x app
./app
```

**fpm** —— 需要一个 `php-fpm.conf`，除此之外二进制本身不依赖系统库：

```bash
tar -xzf php-8.4.28-1-fpm-linux-x86_64.tar.gz php-fpm
./php-fpm -F -y ./php-fpm.conf
```

各 SAPI 的细节参见 [PHP SAPI 构建参考](./sapi-reference)。

## 注意事项

- 元数据只描述各大版本**最新**的补丁版本。旧压缩包仍在 CDN 上，但你需要知道确切修订才能定位。
- `gnu-bulk` 面向 glibc 2.17；压缩文件名仍使用普通的 `linux-x86_64` / `linux-aarch64` 后缀，
  而元数据里的平台键带 `-gnu`。
- Windows 压缩包是 `.zip`，内含 `php.exe` / `micro.sfx`。
- 这些二进制没有代码签名；部署前请务必校验 SHA-256。
- `README.txt`、`build-manifest.json` 和 `license/` 描述的是最新构建，不对应某个具体修订。

## 接下来

- [PHP SAPI 构建参考](./sapi-reference) —— CLI、micro、FPM、embed 各 SAPI 的用法
- [第一次构建](./first-build) —— 从源码构建自己的组合
- [支持的扩展列表](./extensions) —— 可用的扩展
