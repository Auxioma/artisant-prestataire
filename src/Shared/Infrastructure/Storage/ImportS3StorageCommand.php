<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use AsyncAws\S3\S3Client;
use AsyncAws\S3\ValueObject\AwsObject;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Reprise unique des fichiers de l'ancien stockage S3 (SeaweedFS) vers le disque du serveur. Lit les variables S3_*
 * encore présentes dans l'environnement (.env.local) au moment de l'appel ; copie chaque objet du bucket des documents
 * absent du disque, sans rien supprimer côté S3. Relançable sans risque. La quarantaine n'est pas reprise : un fichier
 * resté en quarantaine n'a jamais été analysé, il sera redemandé à l'utilisateur.
 */
#[AsCommand(name: 'app:storage:import-s3', description: 'Copie une fois les fichiers de l’ancien stockage S3 vers le disque du serveur')]
final class ImportS3StorageCommand extends Command
{
    public function __construct(
        #[Target('documents.storage')]
        private readonly FilesystemOperator $documents,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compte les fichiers à copier sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $env = static fn (string $name): string => \is_string($v = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name)) ? trim($v) : '';
        $bucket = '' !== $env('S3_BUCKET_DOCUMENTS') ? $env('S3_BUCKET_DOCUMENTS') : 'trouvemoi-documents';
        if ('' === $env('S3_ENDPOINT') || '' === $env('S3_ACCESS_KEY') || '' === $env('S3_SECRET_KEY')) {
            $io->error('Variables S3_ENDPOINT, S3_ACCESS_KEY et S3_SECRET_KEY absentes : rien à reprendre (ou ajoutez-les le temps de la reprise dans .env.local).');

            return Command::FAILURE;
        }
        $s3 = new S3Client([
            'endpoint' => $env('S3_ENDPOINT'),
            'region' => '' !== $env('S3_REGION') ? $env('S3_REGION') : 'us-east-1',
            'accessKeyId' => $env('S3_ACCESS_KEY'),
            'accessKeySecret' => $env('S3_SECRET_KEY'),
            'pathStyleEndpoint' => 'true',
            'sendChunkedBody' => 'false',
        ]);
        $dryRun = (bool) $input->getOption('dry-run');
        $copied = $present = $failed = 0;
        foreach ($s3->listObjectsV2(['Bucket' => $bucket]) as $object) {
            if (!$object instanceof AwsObject) {
                continue;
            }
            $key = (string) $object->getKey();
            if ('' === $key || str_ends_with($key, '/') || str_starts_with(basename($key), '.')) {
                continue;
            }
            if ($this->documents->fileExists($key)) {
                ++$present;
                continue;
            }
            if ($dryRun) {
                ++$copied;
                continue;
            }
            try {
                $this->documents->writeStream($key, $s3->getObject(['Bucket' => $bucket, 'Key' => $key])->getBody()->getContentAsResource(), ['visibility' => 'private']);
                ++$copied;
            } catch (\Throwable $e) {
                ++$failed;
                $io->warning(\sprintf('%s : %s', $key, $e->getMessage()));
            }
        }
        $io->success(\sprintf('%s : %d fichier(s)%s, %d déjà présent(s), %d en échec.', $bucket, $copied, $dryRun ? ' à copier' : ' copié(s)', $present, $failed));

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
