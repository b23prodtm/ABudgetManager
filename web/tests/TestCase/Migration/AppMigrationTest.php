<?php
declare(strict_types=1);

namespace App\Test\TestCase\Migration;

use App\Migration\AppMigration;
use Cake\TestSuite\TestCase;
use RuntimeException;

/**
 * Guards the 32-bit-safe migration version convention (issue #14):
 * upstream 14-digit versions saturate to 2147483647 on armhf PHP.
 */
class AppMigrationTest extends TestCase
{
    private function migration(int $version): AppMigration
    {
        return new class ($version) extends AppMigration {
            public function change(): void
            {
            }
        };
    }

    public function testShortVersionsAreAccepted(): void
    {
        $this->assertSame(20261101, $this->migration(20261101)->getVersion());
        $this->assertSame(20261102, $this->migration(20261102)->getVersion());
        $this->assertSame(2026110101, $this->migration(2026110101)->getVersion());
    }

    public function testArmhfSentinelIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->migration(2147483647);
    }

    public function testOtherLengthsAreRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->migration(202611);
    }
}
