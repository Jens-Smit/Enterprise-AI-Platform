<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Knowledge\DocumentStorageInterface;
use App\Knowledge\FileStorage;
use App\Knowledge\StorageSelector;

/**
 * Storage backend wiring: the DocumentStorageInterface alias must resolve to the driver
 * configured via APP_STORAGE_DRIVER (local by default; the S3 backend itself is unit
 * tested with a mocked HTTP transport in tests/Unit/S3StorageTest.php).
 */
final class StorageTest extends FunctionalTestCase
{
    public function testDefaultDriverIsTheLocalVolume(): void
    {
        $selector = static::getContainer()->get(StorageSelector::class);
        self::assertInstanceOf(StorageSelector::class, $selector);
        $storage = $selector->select();

        self::assertInstanceOf(FileStorage::class, $storage);
        self::assertTrue($storage->isHealthy());
    }
}
