<?php

declare(strict_types=1);

namespace App\ArtisanProfile\Application\EventHandler;

use App\ArtisanProfile\Domain\Document\ArtisanDocumentRepository;
use App\Shared\Application\Bus\EventHandler;
use App\Shared\Domain\Storage\FileAvailable;
use App\Shared\Domain\Storage\FilePurpose;
use App\Shared\Domain\Time\Clock;

/** Justificatif déposé avant la suppression de l'analyse antivirus, libéré depuis la quarantaine : à contrôler (BO03). */
final readonly class TrackDocumentScan implements EventHandler
{
    public function __construct(private ArtisanDocumentRepository $documents, private Clock $clock)
    {
    }

    public function __invoke(FileAvailable $event): void
    {
        if (FilePurpose::ArtisanDocument->value !== $event->purpose) {
            return;
        }
        $document = $this->documents->findByFileId($event->fileId);
        if (null === $document) {
            return;
        }
        $document->markScanned($this->clock->now());
    }
}
