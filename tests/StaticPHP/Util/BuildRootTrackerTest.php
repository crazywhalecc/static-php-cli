<?php

declare(strict_types=1);

namespace Tests\StaticPHP\Util;

use PHPUnit\Framework\TestCase;
use StaticPHP\Util\BuildRootTracker;
use StaticPHP\Util\DirDiff;
use StaticPHP\Util\FileSystem;

/**
 * @internal
 */
class BuildRootTrackerTest extends TestCase
{
    public function testPackagingCanResetItsCopyOfTheSnapshotIndependently(): void
    {
        $dir = tempnam(sys_get_temp_dir(), 'spc-buildroot-');
        $this->assertNotFalse($dir);
        unlink($dir);
        mkdir($dir);

        try {
            $baseline = new DirDiff($dir);
            $tracker = new class($baseline) extends BuildRootTracker {
                public function __construct(DirDiff $baseline)
                {
                    $this->current_diff = $baseline;
                }
            };

            touch($dir . '/built.a');
            $snapshot = $tracker->copySnapshot();
            $this->assertNotNull($snapshot);
            $this->assertSame(['built.a'], $snapshot->getIncrementFiles(true));

            $snapshot->reset();
            touch($dir . '/packed.a');
            $this->assertSame(['packed.a'], array_values($snapshot->getIncrementFiles(true)));
            $this->assertSame(['built.a', 'packed.a'], $baseline->getIncrementFiles(true));
        } finally {
            FileSystem::removeDir($dir);
        }
    }
}
