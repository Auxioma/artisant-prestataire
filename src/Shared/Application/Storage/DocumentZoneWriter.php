<?php

declare(strict_types=1);

namespace App\Shared\Application\Storage;

use App\Shared\Application\Storage\Port\EnvelopeEncryption;
use App\Shared\Application\Storage\Port\ObjectStorage;
use App\Shared\Application\Storage\Port\StorageZone;
use App\Shared\Domain\Storage\FilePurpose;

/** Écrit un fichier dans la zone `documents`, chiffré (enveloppe) si son usage l'exige. */
final readonly class DocumentZoneWriter
{
    public function __construct(private ObjectStorage $storage, private EnvelopeEncryption $encryption)
    {
    }

    /**
     * @param resource $plain
     *
     * @return WrappedKey|null clé enveloppée à conserver, null si le fichier est stocké en clair
     */
    public function write(string $id, FilePurpose $purpose, $plain): ?WrappedKey
    {
        if (!$purpose->encryptedAtRest()) {
            $this->storage->write(StorageZone::Documents, $id, $plain);

            return null;
        }
        $cipher = fopen('php://temp/maxmemory:2097152', 'w+');
        if (false === $cipher) {
            throw new \RuntimeException('Flux temporaire indisponible.');
        }
        try {
            $key = $this->encryption->encrypt($plain, $cipher);
            rewind($cipher);
            $this->storage->write(StorageZone::Documents, $id, $cipher);
        } finally {
            fclose($cipher);
        }

        return $key;
    }
}
