<?php

declare(strict_types=1);

namespace StaticPHP\Runtime\Executor;

use Package\Target\php;
use StaticPHP\Exception\WrongUsageException;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\System\LinuxUtil;

class UnixExtPhpRsExecutor
{
    public function __construct(private readonly PhpExtensionPackage $extension) {}

    public function validate(): void
    {
        $host_libc = PHP_OS_FAMILY === 'Linux' ? (LinuxUtil::isMuslDist() ? 'musl' : 'glibc') : null;
        if (SystemTarget::getTargetOS() !== PHP_OS_FAMILY || SystemTarget::getTargetArch() !== GNU_ARCH || SystemTarget::getLibc() !== $host_libc) {
            throw new WrongUsageException($this->extension->getName() . ' requires a native build matching the host libc.');
        }
        if ($this->extension->isBuildShared() && !$this->extension->getInstaller()->isPackageResolved('php-cli')) {
            throw new WrongUsageException($this->extension->getName() . ' requires PHP CLI for bindgen. Use build:php with --build-cli.');
        }
    }

    public function prepareGlue(): void
    {
        $name = $this->extension->getExtensionName();
        $upper = strtoupper($name);
        $dir = SOURCE_PATH . "/php-src/ext/{$name}";
        FileSystem::createDir($dir);
        FileSystem::writeFile("{$dir}/config.m4", <<<M4
            PHP_ARG_ENABLE([{$name}], [whether to enable {$name}], [AS_HELP_STRING([--enable-{$name}], [Enable {$name}])], [no])
            if test "\$PHP_{$upper}" != "no"; then
              PHP_NEW_EXTENSION([{$name}], [{$name}_glue.c], [no])
              PHP_GLOBAL_OBJS="\$PHP_GLOBAL_OBJS ext/{$name}/{$name}_rust.lo"
              PHP_ADD_MAKEFILE_FRAGMENT
            fi

            M4);
        // Match php-src's libtool object format for both executable and embed links.
        FileSystem::writeFile("{$dir}/Makefile.frag", <<<MAKE
            ext/{$name}/{$name}_rust.lo: ext/{$name}/{$name}_glue.lo
            \tsed -e 's@\\.libs/@@g' -e 's/{$name}_glue\\.o/{$name}_rust.o/g' \$< > \$@

            MAKE);
        FileSystem::writeFile("{$dir}/php_{$name}.h", <<<C
            #include "php.h"
            extern zend_module_entry {$name}_module_entry;
            #define phpext_{$name}_ptr &{$name}_module_entry

            C);
        FileSystem::writeFile("{$dir}/{$name}_glue.c", <<<C
            #include "php_{$name}.h"
            extern zend_module_entry *{$name}_get_module(void);
            zend_module_entry {$name}_module_entry;
            __attribute__((constructor)) static void register_{$name}(void) {
                {$name}_module_entry = *{$name}_get_module();
            }

            C);
    }

    public function buildStatic(php $php): void
    {
        $name = $this->extension->getExtensionName();
        $cli = BUILD_BIN_PATH . '/php';
        $version = php::getPHPVersionID();
        $zts = (int) $php->getBuildOption('enable-zts', false);
        $headers = BUILD_INCLUDE_PATH . '/php';
        $config = $headers . '/main/php_config.h';
        $probe = escapeshellarg($cli) . " -n -r 'exit((int) (PHP_VERSION_ID !== {$version} || (int) PHP_ZTS !== {$zts}));'";
        if (!is_executable($cli) || !is_executable(BUILD_BIN_PATH . '/php-config') || !is_file($headers . '/main/php.h')
            || php::getPHPVersionID($headers, true) !== $version || !is_file($config)
            || preg_match('/^#define ZTS 1$/m', FileSystem::readFile($config)) !== $zts
            || shell()->execWithResult($probe, false)[0] !== 0) {
            logger()->info('Building the PHP CLI and headers for ext-php-rs');
            $php->configureForUnix($php, $php->getInstaller(), bootstrap_cli: true);
            $php->runStage([php::class, 'makeForUnix'], ['bootstrap_cli' => true]);
            shell()->cd($php->getSourceDir())->exec('make INSTALL_ROOT=' . escapeshellarg(BUILD_ROOT_PATH) . ' install-headers install-programs');
            $php->patchUnixEmbedScripts();
            $cli = $php->getSourceDir() . '/sapi/cli/php';
        }
        $release = $this->build(true, $cli);
        // A relocatable object also becomes a regular member of a static libphp.a.
        $symbol = (SystemTarget::getTargetOS() === 'Darwin' ? '_' : '') . "{$name}_get_module";
        $compiler = getenv('CC') ?: 'cc';
        $object = "{$release}/{$name}_rust.o";
        shell()->cd($release)->exec("{$compiler} -nostdlib -r -Wl,-u,{$symbol} -o " . escapeshellarg($object) . ' ' . escapeshellarg("lib{$name}.a"));
        shell()->exec('ln -sf ' . escapeshellarg($object) . ' ' . escapeshellarg(SOURCE_PATH . "/php-src/ext/{$name}/{$name}_rust.o"));
    }

    public function buildShared(): void
    {
        $name = $this->extension->getExtensionName();
        $release = $this->build(false);
        $suffix = SystemTarget::getTargetOS() === 'Darwin' ? 'dylib' : 'so';
        $module = $this->extension->getUnixSharedModulePath();
        $this->extension->getBuilder()->deployBinary("{$release}/lib{$name}.{$suffix}", $module, false);
        $alias = BUILD_MODULES_PATH . "/{$name}.so";
        if ($module !== $alias) {
            shell()->exec('ln -sfn ' . escapeshellarg(basename($module)) . ' ' . escapeshellarg($alias));
        }
        $this->extension->setOutput('Shared extension path', $module);
    }

    private function build(bool $static, string $cli = BUILD_BIN_PATH . '/php'): string
    {
        // The PHP ABI may change even when php-config and php keep the same paths.
        return (new UnixCargoExecutor($this->extension))->build([
            'PHP' => $cli,
            'PHP_CONFIG' => BUILD_BIN_PATH . '/php-config',
            'PHPRC' => '/dev/null',
            'PHP_INI_SCAN_DIR' => '/dev/null',
            'EXT_PHP_RS_STATIC_EXT' => $static ? '1' : '0',
            'CARGO_PROFILE_RELEASE_STRIP' => 'none',
        ], rebuild_dependency: 'ext-php-rs', staticlib: $static);
    }
}
