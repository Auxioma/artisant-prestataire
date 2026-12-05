<?php

declare(strict_types=1);

namespace App\Shared\Application\Storage;

use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Bus\EventHandler;
use App\Shared\Application\Storage\Port\ObjectStorage;
use App\Shared\Application\Storage\Port\StorageZone;
use App\Shared\Application\Storage\Port\StoredFileRepository;
use App\Shared\Application\Transaction\TransactionManager;
use App\Shared\Domain\Storage\FileAvailable;
use App\Shared\Domain\Storage\FileQuarantined;
use App\Shared\Domain\Storage\FileStatus;
use App\Shared\Domain\Time\Clock;

/**
 * Fichiers déposés avant la suppression de l'analyse antivirus et restés en quarantaine : rangés dans `documents`
 * (chiffrés si l'usage l'exige) et rendus disponibles. Appelé pour les anciens événements `FileQuarantined` encore en
 * file, et par `app:storage:release-quarantine` pour ceux dont l'analyse n'a jamais abouti.
 * Idempotent : un fichier qui n'est plus en quarantaine est ignoré.
 */
final readonly class ReleaseQuarantinedFile implements EventHandler
{
    public function __construct(
        private StoredFileRepository $files,
        private ObjectStorage $storage,
        private DocumentZoneWriter $writer,
        private EventBus $events,
        private TransactionManager $transactions,
        private Clock $clock,
    ) {
    }

    public function __invoke(FileQuarantined $event): void
    {
        $this->release($event->fileId);
    }

    /** @return bool vrai si le fichier a été libéré */
    public function release(string $fileId): bool
    {
        $file = $this->files->find($fileId);
        if (null === $file || FileStatus::Quarantined !== $file->status) {
            return false;
        }

        $copy = $this->localCopy($file->id);
        try {
            $key = $this->writer->write($file->id, $file->purpose, $copy);
        } finally {
            fclose($copy);
        }

        $now = $this->clock->now();
        $this->transactions->run(function () use ($file, $key, $now): void {
            $this->files->markAvailable($file->id, $key, $now);
            $this->events->publish(new FileAvailable($file->id, $file->purpose->value, $now));
        });
        $this->storage->delete(StorageZone::Quarantine, $file->id);

        return true;
    }

    /**
     * Copie locale : un seul téléchargement, et aucune lecture ultérieure d'un objet qui aurait pu être remplacé.
     *
     * @return resource
     */
    private function localCopy(string $id)
    {
        $source = $this->storage->read(StorageZone::Quarantine, $id);
        $copy = fopen('php://temp/maxmemory:2097152', 'w+');
        if (false === $copy) {
            fclose($source);
            throw new \RuntimeException('Flux temporaire indisponible.');
        }
        try {
            stream_copy_to_stream($source, $copy);
        } finally {
            fclose($source);
        }
        rewind($copy);

        return $copy;
    }
}
