<?php

declare(strict_types=1);

namespace StaticPHP\Doctor\Item;

use StaticPHP\Attribute\Doctor\CheckItem;
use StaticPHP\Attribute\Doctor\FixItem;
use StaticPHP\Attribute\Doctor\OptionalCheck;
use StaticPHP\DI\ApplicationContext;
use StaticPHP\Doctor\CheckResult;
use StaticPHP\Runtime\Executor\UnixCargoExecutor;
use StaticPHP\Util\System\LinuxUtil;
use StaticPHP\Util\System\UnixUtil;
use Symfony\Component\Console\Input\InputInterface;

#[OptionalCheck([self::class, 'isRequested'])]
class RustCheck
{
    private const MINIMUM_RUSTC_VERSION = '1.85.0';

    public static function isRequested(): bool
    {
        $input = ApplicationContext::getContainer()->get(InputInterface::class);
        return (getenv('SPC_DOCTOR_WITH_RUST') === '1')
            || ($input instanceof InputInterface && $input->hasOption('with-rust') && (bool) $input->getOption('with-rust'));
    }

    #[CheckItem('if the host Rust toolchain is installed', limit_os: 'Linux')]
    #[CheckItem('if the host Rust toolchain is installed', limit_os: 'Darwin')]
    public function checkRust(): CheckResult
    {
        $missing = UnixCargoExecutor::missingCommands();
        if (UnixUtil::findCommand(getenv('RUSTFMT') ?: 'rustfmt') === null) {
            $missing[] = 'rustfmt';
        }
        if ($missing !== []) {
            return CheckResult::fail('Missing Rust tools: ' . implode(', ', $missing), 'install-rust');
        }

        $rustc = getenv('RUSTC') ?: 'rustc';
        [$status, $output] = shell(false)->execWithResult(escapeshellarg($rustc) . ' --version', false);
        if ($status !== 0 || !preg_match('/\brustc\s+(\d+\.\d+\.\d+)/', implode("\n", $output), $matches)) {
            return CheckResult::fail(
                'Could not determine the Rust compiler version; pqcrypto requires rustc >= ' . self::MINIMUM_RUSTC_VERSION . '. Please upgrade Rust (for example, with rustup).'
            );
        }
        if (version_compare($matches[1], self::MINIMUM_RUSTC_VERSION, '<')) {
            return CheckResult::fail(
                'Rust compiler ' . $matches[1] . ' is too old; pqcrypto requires rustc >= ' . self::MINIMUM_RUSTC_VERSION . '. Please upgrade Rust (for example, with rustup).'
            );
        }

        return CheckResult::ok();
    }

    #[FixItem('install-rust')]
    public function installRust(): bool
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            $installed = (new MacOSToolCheck())->fixBuildTools(['rust']);
        } else {
            $distro = LinuxUtil::getOSRelease();
            $family = explode(' ', strtolower($distro['family']));
            $packages = match (true) {
                in_array($distro['dist'], ['arch', 'manjaro'], true) || in_array('arch', $family, true) => ['rust'],
                LinuxUtil::isDebianDist() => ['rustc', 'cargo', 'rustfmt'],
                default => ['rust', 'cargo', 'rustfmt'],
            };
            $installed = (new LinuxToolCheck())->fixBuildTools($distro, $packages);
        }
        return $installed && $this->checkRust()->isOK();
    }

    #[CheckItem('if libclang is installed', limit_os: 'Linux')]
    public function checkLinuxLibclang(): CheckResult
    {
        $distro = LinuxUtil::getOSRelease();
        $family = explode(' ', strtolower($distro['family']));
        if ($distro['dist'] === 'alpine') {
            $installed = (glob('/usr/lib/libclang.so*') ?: []) !== [];
        } else {
            [$status, $libraries] = shell(false)->execWithResult('/sbin/ldconfig -p', false);
            $installed = $status === 0 && array_any(
                $libraries,
                static fn (string $library): bool => preg_match('/^\s*libclang(?:-[\d.]+)?\.so(?:\.[\d.]+)?\s/', $library) === 1
            );
        }
        if ($installed) {
            return CheckResult::ok();
        }

        $packages = match (true) {
            $distro['dist'] === 'alpine' => ['clang-dev'],
            in_array($distro['dist'], ['arch', 'manjaro'], true) || in_array('arch', $family, true) => ['clang'],
            LinuxUtil::isDebianDist() => ['clang', 'libclang-dev'],
            default => ['clang', 'clang-libs'],
        };
        return CheckResult::fail('libclang is not installed', 'install-linux-tools', ['distro' => $distro, 'missing' => $packages]);
    }

    #[CheckItem('if libclang is installed', limit_os: 'Darwin')]
    public function checkMacLibclang(): CheckResult
    {
        [$status, $output] = shell(false)->execWithResult('xcrun --find clang', false);
        $toolchain = dirname(trim($output[0]), 2);
        return $status === 0 && is_readable($toolchain . '/lib/libclang.dylib')
            ? CheckResult::ok()
            : CheckResult::fail('libclang is missing from the selected Xcode toolchain', 'install-xcode-command-line-tools');
    }

    #[FixItem('install-xcode-command-line-tools')]
    public function installMacLibclang(): bool
    {
        shell()->exec('xcode-select --install');
        return $this->checkMacLibclang()->isOK();
    }
}
