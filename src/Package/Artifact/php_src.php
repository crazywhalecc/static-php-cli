<?php

declare(strict_types=1);

namespace Package\Artifact;

use Package\Target\php;
use StaticPHP\Attribute\Artifact\AfterSourceExtract;
use StaticPHP\Attribute\PatchDescription;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\SourcePatcher;

class php_src
{
    #[AfterSourceExtract('php-src')]
    #[PatchDescription('Patch PHP source for libxml2 2.12 compatibility on Alpine Linux')]
    public function patchPhpLibxml212(): bool
    {
        $ver_id = php::getPHPVersionID(return_null_if_failed: true);
        if ($ver_id) {
            if ($ver_id < 80000) {
                SourcePatcher::patchFile('spc_fix_alpine_build_php80.patch', SOURCE_PATH . '/php-src');
                return true;
            }
            if ($ver_id < 80100) {
                SourcePatcher::patchFile('spc_fix_libxml2_12_php80.patch', SOURCE_PATH . '/php-src');
                SourcePatcher::patchFile('spc_fix_alpine_build_php80.patch', SOURCE_PATH . '/php-src');
                return true;
            }
            if ($ver_id < 80200) {
                // self::patchFile('spc_fix_libxml2_12_php81.patch', SOURCE_PATH . '/php-src');
                SourcePatcher::patchFile('spc_fix_alpine_build_php80.patch', SOURCE_PATH . '/php-src');
                return true;
            }
        }
        return false;
    }

    #[AfterSourceExtract('php-src')]
    #[PatchDescription('Patch GD extension for Windows builds')]
    public function patchGDWin32(): bool
    {
        $ver_id = php::getPHPVersionID(return_null_if_failed: true);
        if ($ver_id) {
            if ($ver_id < 80200) {
                // see: https://github.com/php/php-src/commit/243966177e39eb71822935042c3f13fa6c5b9eed
                FileSystem::replaceFileStr(SOURCE_PATH . '/php-src/ext/gd/libgd/gdft.c', '#ifndef MSWIN32', '#ifndef _WIN32');
            }
            // custom config.w32, because official config.w32 is hard-coded many things
            if ($ver_id >= 80600) {
                $origin = file_get_contents(ROOT_DIR . '/src/globals/extra/gd_config_86.w32');
            } elseif ($ver_id >= 80500) {
                $origin = file_get_contents(ROOT_DIR . '/src/globals/extra/gd_config_85.w32');
            } elseif ($ver_id >= 80100) {
                $origin = file_get_contents(ROOT_DIR . '/src/globals/extra/gd_config_81.w32');
            } else {
                $origin = file_get_contents(ROOT_DIR . '/src/globals/extra/gd_config_80.w32');
            }
            file_put_contents(SOURCE_PATH . '/php-src/ext/gd/config.w32.bak', file_get_contents(SOURCE_PATH . '/php-src/ext/gd/config.w32'));
            file_put_contents(SOURCE_PATH . '/php-src/ext/gd/config.w32', $origin);
            return true;
        }
        return false;
    }

    #[AfterSourceExtract('php-src')]
    #[PatchDescription('Add LICENSE file to IMAP extension if missing')]
    public function patchImapLicense(): bool
    {
        $imap_dir = SOURCE_PATH . '/php-src/ext/imap';
        // only bundled imap (PHP < 8.4) needs a license file; newer php-src may keep
        // an ext/imap/tests stub that is not a buildable extension
        if (is_file("{$imap_dir}/config.m4") && !file_exists("{$imap_dir}/LICENSE")) {
            file_put_contents("{$imap_dir}/LICENSE", file_get_contents(ROOT_DIR . '/src/globals/extra/Apache_LICENSE'));
            return true;
        }
        return false;
    }
}
