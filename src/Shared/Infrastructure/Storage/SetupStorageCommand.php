<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Prépare les deux espaces privés sur le disque du serveur (config/packages/flysystem.yaml) : dossiers créés au besoin
 * (0700) et écriture vérifiée. Sans risque à relancer (déploiement).
 */
#[AsCommand(name: 'app:storage:setup', description: 'Prépare le stockage privé des fichiers (quarantaine, documents)')]
final class SetupStorageCommand extends Command
{
    private const string PROBE = '.setup-probe';

    public function __construct(
        #[Target('quarantine.storage')]
        private readonly FilesystemOperator $quarantine,
        #[Target('documents.storage')]
        private readonly FilesystemOperator $documents,
        #[Autowire('%app.storage_dir%')]
        private readonly string $directory,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $failed = false;
        foreach (['quarantaine' => $this->quarantine, 'documents' => $this->documents] as $name => $storage) {
            try {
                $storage->write(self::PROBE, 'ok', ['visibility' => 'private']);
                $storage->delete(self::PROBE);
                $io->writeln(\sprintf('Espace « %s » prêt.', $name));
            } catch (FilesystemException $e) {
                $failed = true;
                $io->error(\sprintf('Espace « %s » : écriture impossible (%s).', $name, $e->getMessage()));
            }
        }
        if ($failed) {
            $io->writeln(\sprintf('Vérifiez que le dossier %s existe ou peut être créé, et qu’il appartient à l’utilisateur du site.', $this->directory));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Stockage prêt (%s).', $this->directory));

        return Command::SUCCESS;
    }
}
