<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use App\Shared\Application\Storage\ReleaseQuarantinedFile;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Libère les fichiers restés en quarantaine (déposés quand l'analyse antivirus existait encore et jamais analysés) :
 * ils deviennent disponibles. Sans risque à relancer (déploiement).
 */
#[AsCommand(name: 'app:storage:release-quarantine', description: 'Rend disponibles les fichiers restés en quarantaine')]
final class ReleaseQuarantineCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly ReleaseQuarantinedFile $release)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM shared.stored_file WHERE status = 'quarantined' ORDER BY created_at");
        $released = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $released += $this->release->release($id) ? 1 : 0;
            } catch (\Throwable $e) {
                ++$failed;
                $io->warning(\sprintf('Fichier %s : %s', $id, $e->getMessage()));
            }
        }
        $io->success(\sprintf('%d fichier(s) libéré(s), %d en échec.', $released, $failed));

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
