<?php

declare(strict_types=1);

namespace Package\Artifact;

use StaticPHP\Attribute\Artifact\AfterSourceExtract;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Util\FileSystem;

class gmssl
{
    #[AfterSourceExtract('gmssl')]
    #[PatchDescription('Patch gmssl hex.c to rename OPENSSL functions to GMSSL')]
    public function patch(string $target_path): void
    {
        FileSystem::replaceFileStr($target_path . '/src/hex.c', 'unsigned char *OPENSSL_hexstr2buf(const char *str, size_t *len)', 'unsigned char *GMSSL_hexstr2buf(const char *str, size_t *len)');
        FileSystem::replaceFileStr($target_path . '/src/hex.c', 'OPENSSL_hexchar2int', 'GMSSL_hexchar2int');
    }

    #[AfterSourceExtract('gmssl')]
    #[PatchDescription('Rename GmSSL symbols that collide with OpenSSL')]
    public function patchOpenSSLSymbolCollisions(string $target_path): void
    {
        $pattern = '/\b(bn_sub|sha512_224_init|sha512_256_init|tls13_generate_master_secret)\b/';

        foreach (FileSystem::scanDirFiles($target_path) ?: [] as $file) {
            if (!in_array(pathinfo($file, PATHINFO_EXTENSION), ['c', 'h'], true)) {
                continue;
            }
            $content = FileSystem::readFile($file);
            $patched = preg_replace($pattern, 'GMSSL_$1', $content);
            if ($patched !== null && $patched !== $content) {
                FileSystem::writeFile($file, $patched);
            }
        }
    }

    #[AfterSourceExtract('ext-gmssl')]
    #[PatchDescription('Rename pbkdf2_hmac_sm3_genkey() to sm3_pbkdf2() (renamed upstream in GmSSL 3.2+; identical signature)')]
    public function patchExt(string $target_path): void
    {
        FileSystem::replaceFileStr($target_path . '/gmssl.c', 'pbkdf2_hmac_sm3_genkey(', 'sm3_pbkdf2(');
    }
}
