<?php

declare(strict_types=1);

namespace Package\Extension;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;

#[Extension('gmssl')]
class gmssl extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-gmssl')]
    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-gmssl')]
    #[PatchDescription('Fix ext-gmssl compatibility with GmSSL versions where SM2_VERIFY_CTX was removed (unified into SM2_SIGN_CTX)')]
    public function patchSm2VerifyCtx(): bool
    {
        // See: https://github.com/crazywhalecc/static-php-cli/issues/1182
        $header = BUILD_INCLUDE_PATH . '/gmssl/sm2.h';
        if (file_exists($header) && str_contains(FileSystem::readFile($header), 'SM2_VERIFY_CTX')) {
            return false;
        }
        FileSystem::replaceFileStr(
            "{$this->getBuildDir()}/gmssl.c",
            'SM2_VERIFY_CTX',
            'SM2_SIGN_CTX'
        );
        return true;
    }

    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-gmssl')]
    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-gmssl')]
    #[PatchDescription('Fix ext-gmssl v1.1.1: pbkdf2_hmac_sm3_genkey was renamed to sm3_pbkdf2 in GmSSL >= 3.2.0')]
    public function patchPbkdf2Rename(): void
    {
        FileSystem::replaceFileStr(
            "{$this->getBuildDir()}/gmssl.c",
            'pbkdf2_hmac_sm3_genkey',
            'sm3_pbkdf2'
        );
    }

    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-gmssl')]
    #[PatchDescription('Add CHECK_LIB to config.w32 for static Windows builds')]
    public function patchBeforeBuildconfWin(): bool
    {
        $configW32 = "{$this->getBuildDir()}/config.w32";
        if (str_contains(FileSystem::readFile($configW32), 'CHECK_LIB(')) {
            return false;
        }
        FileSystem::replaceFileStr(
            $configW32,
            'AC_DEFINE(',
            'CHECK_LIB("gmssl.lib", "gmssl", PHP_GMSSL);' . PHP_EOL . 'AC_DEFINE('
        );
        return true;
    }
}
