<?php

declare(strict_types=1);

namespace App\Tests\Support\Fake;

use App\Shared\Application\Storage\Port\ObjectStorage;
use App\Shared\Application\Storage\Port\StorageZone;

/** Stockage de test : délègue au stockage en mémoire ; `$down` simule un stockage S3 injoignable. */
final class SwitchableObjectStorage implements ObjectStorage
{
    public static bool $down = false;

    public function __construct(private readonly ObjectStorage $inner)
    {
    }

    public function write(StorageZone $zone, string $key, $stream): void
    {
        $this->failIfDown();
        $this->inner->write($zone, $key, $stream);
    }

    public function read(StorageZone $zone, string $key)
    {
        $this->failIfDown();

        return $this->inner->read($zone, $key);
    }

    public function delete(StorageZone $zone, string $key): void
    {
        $this->failIfDown();
        $this->inner->delete($zone, $key);
    }

    public function temporaryUrl(string $key, \DateTimeImmutable $expiresAt, string $downloadName, string $contentType): string
    {
        return $this->inner->temporaryUrl($key, $expiresAt, $downloadName, $contentType);
    }

    private function failIfDown(): void
    {
        if (self::$down) {
            throw new \RuntimeException('Could not contact remote server (test).');
        }
    }
}
