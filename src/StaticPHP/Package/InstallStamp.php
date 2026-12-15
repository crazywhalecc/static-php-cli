<?php

declare(strict_types=1);

namespace StaticPHP\Package;

use StaticPHP\Util\FileSystem;

/**
 * An install stamp: the fingerprint of the inputs that produced a package's installed files, plus
 * the file it is recorded in.
 *
 * The two belong together - a fingerprint that is not written anywhere cannot be compared later -
 * so packages declare them as one value instead of overriding two separate methods.
 */
readonly class InstallStamp
{
    public function __construct(
        public string $file,
        public string $value,
    ) {}

    public function matches(): bool
    {
        return is_file($this->file) && trim((string) file_get_contents($this->file)) === $this->value;
    }

    public function write(): void
    {
        FileSystem::writeFile($this->file, $this->value);
    }
}
