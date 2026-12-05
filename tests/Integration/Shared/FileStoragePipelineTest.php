<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\FileShredder;
use App\Shared\Application\Storage\FileUploader;
use App\Shared\Application\Storage\Port\ObjectStorage;
use App\Shared\Application\Storage\Port\StorageZone;
use App\Shared\Application\Storage\Port\StoredFileRepository;
use App\Shared\Application\Storage\RejectedUpload;
use App\Shared\Application\Storage\ReleaseQuarantinedFile;
use App\Shared\Application\Storage\StoredFile;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\Domain\Storage\FileAvailable;
use App\Shared\Domain\Storage\FilePurpose;
use App\Shared\Domain\Storage\FileQuarantined;
use App\Shared\Domain\Storage\FileStatus;
use App\Shared\Domain\Storage\FileType;
use App\Shared\Infrastructure\Persistence\DbalValue;
use App\Tests\Support\StorageSamples;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** ADR-0008 de bout en bout : upload → assainissement → (chiffrement) → disponible aussitôt → lecture journalisée → destruction. */
final class FileStoragePipelineTest extends KernelTestCase
{
    private FileUploader $uploader;
    private ReleaseQuarantinedFile $release;
    private FileReader $reader;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $uploader = $c->get(FileUploader::class);
        $release = $c->get(ReleaseQuarantinedFile::class);
        $reader = $c->get(FileReader::class);
        $connection = $c->get(Connection::class);
        \assert($uploader instanceof FileUploader && $release instanceof ReleaseQuarantinedFile && $reader instanceof FileReader && $connection instanceof Connection);
        [$this->uploader, $this->release, $this->reader, $this->connection] = [$uploader, $release, $reader, $connection];
        $this->setMaxFileMb(10);
    }

    protected function tearDown(): void
    {
        StorageSamples::cleanup();
        parent::tearDown();
    }

    private function setMaxFileMb(int $mb): void
    {
        $this->connection->executeStatement("INSERT INTO admin.setting (key, value, type, updated_at) VALUES ('requests.max_file_mb', :v, 'int', now()) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value", ['v' => (string) $mb]);
        $cache = self::getContainer()->get('cache.settings');
        \assert($cache instanceof \Psr\Cache\CacheItemPoolInterface);
        $cache->clear();
    }

    private function storage(StorageZone $zone): FilesystemOperator
    {
        $storage = self::getContainer()->get(StorageZone::Quarantine === $zone ? 'quarantine.storage' : 'documents.storage');
        \assert($storage instanceof FilesystemOperator);

        return $storage;
    }

    private function exists(StorageZone $zone, string $id): bool
    {
        return $this->storage($zone)->fileExists(substr($id, 0, 2).'/'.$id);
    }

    private function fileStatus(string $id): string
    {
        return DbalValue::string($this->connection->fetchOne('SELECT status FROM shared.stored_file WHERE id = :id', ['id' => $id]));
    }

    /** @param array<string, string> $params */
    private function rows(string $sql, array $params = []): int
    {
        return DbalValue::int($this->connection->fetchOne($sql, $params));
    }

    public function testPhotoIsAvailableAtOnceAndServedBySignedUrl(): void
    {
        $file = $this->uploader->upload(StorageSamples::file(StorageSamples::jpegWithExif(1, 'GPS-SECRET')), "../../etc/Photo \"cuisine\"\x07<1>.jpg", FilePurpose::RequestPhoto);

        self::assertSame(FileStatus::Available, $file->status);
        self::assertSame('available', $this->fileStatus($file->id), 'aucune attente : pas d’analyse antivirus');
        self::assertSame('Photo cuisine1.jpg', $file->originalName, 'chemin, balises et caractères de contrôle retirés');
        self::assertFalse($this->exists(StorageZone::Quarantine, $file->id));
        self::assertSame(1, $this->rows('SELECT count(*) FROM shared.outbox_message WHERE message_type = :t', ['t' => FileAvailable::class]));
        self::assertSame(0, $this->rows('SELECT count(*) FROM shared.outbox_message WHERE message_type = :t', ['t' => FileQuarantined::class]));
        self::assertStringNotContainsString('GPS-SECRET', (string) $this->storage(StorageZone::Documents)->read(substr($file->id, 0, 2).'/'.$file->id));
        $url = $this->reader->signedUrl($file->id);
        self::assertStringContainsString('ResponseContentDisposition=attachment', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertEqualsWithDelta(time() + 300, (int) $query['expires'], 5, 'documents.signed_url_ttl_sec');
    }

    public function testArtisanDocumentIsEncryptedAndEveryReadIsAudited(): void
    {
        $pdf = StorageSamples::pdf('BT (KBIS FICTIF NUMERO 123) Tj ET');
        $file = $this->uploader->upload(StorageSamples::file($pdf), 'kbis.pdf', FilePurpose::ArtisanDocument);

        $stored = (string) $this->storage(StorageZone::Documents)->read(substr($file->id, 0, 2).'/'.$file->id);
        self::assertStringNotContainsString('KBIS FICTIF', $stored);
        self::assertSame(1, $this->rows('SELECT count(*) FROM shared.stored_file WHERE id = :id AND wrapped_dek IS NOT NULL AND kek_id = :k', ['id' => $file->id, 'k' => 'dev-1']));

        try {
            $this->reader->signedUrl($file->id);
            self::fail('URL signée émise pour un justificatif chiffré');
        } catch (StoredFileNotFound) {
        }

        $plain = $this->reader->openForActor($file->id, 'admin', '0190f5e4-0000-7000-8000-000000000001', '203.0.113.7');
        self::assertSame($pdf, stream_get_contents($plain));
        self::assertSame(1, $this->rows("SELECT count(*) FROM admin.audit_log WHERE action = 'file.read' AND subject_id = :id AND ip = '203.0.113.7'", ['id' => $file->id]));
    }

    public function testFileLeftInQuarantineIsReleasedOnce(): void
    {
        // Fichier déposé avant la suppression de l'antivirus, jamais analysé.
        $id = '0190f5e4-0000-7000-8000-0000000000ab';
        $stream = fopen('php://memory', 'w+');
        \assert(false !== $stream);
        fwrite($stream, StorageSamples::pdf('BT (ANCIEN KBIS) Tj ET'));
        rewind($stream);
        $storage = self::getContainer()->get(ObjectStorage::class);
        $files = self::getContainer()->get(StoredFileRepository::class);
        \assert($storage instanceof ObjectStorage && $files instanceof StoredFileRepository);
        $storage->write(StorageZone::Quarantine, $id, $stream);
        $files->add(new StoredFile($id, FilePurpose::ArtisanDocument, FileStatus::Quarantined, FileType::Pdf, 10, str_repeat('0', 64), 'kbis.pdf', new \DateTimeImmutable()));

        self::assertTrue($this->release->release($id));
        self::assertFalse($this->release->release($id), 'relancé : sans effet');

        self::assertSame('available', $this->fileStatus($id));
        self::assertFalse($this->exists(StorageZone::Quarantine, $id));
        self::assertStringNotContainsString('ANCIEN KBIS', (string) $this->storage(StorageZone::Documents)->read(substr($id, 0, 2).'/'.$id), 'chiffré');
        self::assertStringContainsString('ANCIEN KBIS', (string) stream_get_contents($this->reader->openForActor($id, 'admin', '0190f5e4-0000-7000-8000-000000000001', null)));
    }

    public function testShreddingDestroysKeyAndObject(): void
    {
        $file = $this->uploader->upload(StorageSamples::file(StorageSamples::jpeg()), 'piece-identite.jpg', FilePurpose::ArtisanDocument);
        $shredder = self::getContainer()->get(FileShredder::class);
        \assert($shredder instanceof FileShredder);

        $shredder->shred($file->id, 'q16_after_verification');

        self::assertSame('shredded', $this->fileStatus($file->id));
        self::assertSame(0, $this->rows('SELECT count(*) FROM shared.stored_file WHERE id = :id AND wrapped_dek IS NOT NULL', ['id' => $file->id]));
        self::assertFalse($this->exists(StorageZone::Documents, $file->id));
        self::assertSame(1, $this->rows("SELECT count(*) FROM admin.audit_log WHERE action = 'file.shredded' AND subject_id = :id", ['id' => $file->id]));
        $this->expectException(StoredFileNotFound::class);
        $this->reader->openForActor($file->id, 'admin', '0190f5e4-0000-7000-8000-000000000001', null);
    }

    public function testSizeLimitComesFromSettingsAndRejectedFilesLeaveNoTrace(): void
    {
        $this->setMaxFileMb(1);
        $before = $this->rows('SELECT count(*) FROM shared.stored_file');

        foreach ([[str_repeat('a', 1_048_577), RejectedUpload::TOO_LARGE], ['', RejectedUpload::EMPTY], ['<?php echo 1;', RejectedUpload::TYPE_NOT_ALLOWED]] as [$content, $reason]) {
            try {
                $this->uploader->upload(StorageSamples::file($content), 'x.jpg', FilePurpose::RequestPhoto);
                self::fail('Fichier accepté : '.$reason);
            } catch (RejectedUpload $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        self::assertSame($before, $this->rows('SELECT count(*) FROM shared.stored_file'));
    }

    public function testDatabaseRefusesAnUnencryptedAvailableArtisanDocument(): void
    {
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->connection->executeStatement("INSERT INTO shared.stored_file (id, purpose, status, mime, size, sha256, created_at) VALUES ('0190f5e4-0000-7000-8000-0000000000aa', 'artisan_document', 'available', 'application/pdf', 1, repeat('0', 64), now())");
    }

    public function testStorageKeysMustBeUuids(): void
    {
        $storage = self::getContainer()->get(ObjectStorage::class);
        \assert($storage instanceof ObjectStorage);

        $this->expectException(\InvalidArgumentException::class);
        $storage->read(StorageZone::Documents, '../../etc/passwd');
    }
}
