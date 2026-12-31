<?php
declare(strict_types=1);

namespace App\Migration;

use Migrations\BaseMigration;
use RuntimeException;

/**
 * Base class for this application's migrations.
 *
 * The upstream Migrations plugin requires 14-digit timestamp versions
 * (YYYYMMDDHHMMSS) and stores the version in a PHP int. On 32-bit PHP
 * (armhf Raspberry Pi, our balena target) every 14-digit version exceeds
 * PHP_INT_MAX (2147483647) and saturates to that sentinel when the file
 * name is cast to int, which corrupts the migration log (issue #14).
 *
 * This application therefore uses short versions that fit a signed
 * 32-bit int: YYYYMMDD (8 digits) or YYYYMMDDNN (10 digits, NN a
 * same-day sequence), e.g. 20261101, 20261102. New migrations must
 * extend this class and follow that naming; a baked 14-digit file name
 * saturates to the sentinel on armhf and is rejected here with an
 * explicit error instead of silently corrupting the log.
 */
abstract class AppMigration extends BaseMigration
{
    protected function validateVersion(int $version): void
    {
        $length = strlen((string)$version);
        if (($length === 8 || $length === 10) && $version > 0 && $version < 2147483647) {
            return;
        }

        throw new RuntimeException(
            'Invalid migration version `' . $version . '`: this application uses '
            . '32-bit-safe YYYYMMDD or YYYYMMDDNN versions (see App\\Migration\\AppMigration). '
            . 'A 14-digit YYYYMMDDHHMMSS version saturates to 2147483647 on armhf.'
        );
    }
}
