<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Console;

use App\Shared\Application\Security\SecretBox;
use App\Shared\Application\Storage\Port\ObjectStorage;
use App\Shared\Application\Storage\Port\StorageZone;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Mime\Address;

/**
 * Contrôle de la configuration de production, lisible dans un journal public (workflow « Diagnostic serveur ») : états
 * seulement (OK / À CORRIGER), jamais une valeur, une clé ni un DSN. Les contrôles réels (chiffrement, transport e-mail)
 * sont ceux qui, mal configurés, provoquent une erreur 500 : étape 4 du tunnel (adresse chiffrée), formulaire de contact
 * (accusé de réception envoyé pendant la requête), étape 3 (photos : stockage des fichiers, file de messages et workers).
 */
#[AsCommand(name: 'app:config:check', description: 'Vérifie la configuration (clé de chiffrement, e-mail, envoi de fichiers) sans afficher de valeur')]
final class CheckConfigurationCommand extends Command
{
    /** @param \Closure(): TransportInterface $transport */
    public function __construct(
        private readonly SecretBox $secrets,
        #[AutowireServiceClosure('mailer.transports')]
        private readonly \Closure $transport,
        #[Autowire('%env(MAILER_DSN)%')]
        private readonly string $mailerDsn,
        #[Autowire('%env(MAILER_SENDER)%')]
        private readonly string $sender,
        #[Autowire('%env(SUPPORT_INBOX)%')]
        private readonly string $supportInbox,
        private readonly ObjectStorage $storage,
        #[Autowire(service: 'messenger.transport.async')]
        private readonly object $queue,
        private readonly Connection $connection,
        private readonly IdGenerator $ids,
        #[Autowire('%app.storage_dir%')]
        private readonly string $storageDir,
        #[Autowire('%kernel.project_dir%/public')]
        private readonly string $publicDir,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $defaultUri,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $checks = [
            // .env.local du serveur : APP_ENV=prod. En « dev », erreurs détaillées et barre de débogage visibles de tous.
            'Environnement (APP_ENV)' => function (): void {
                if ('prod' !== $this->environment || $this->debug) {
                    throw new \RuntimeException(\sprintf('environnement « %s »%s : mettre APP_ENV=prod dans .env.local, puis composer dump-env prod.', $this->environment, $this->debug ? ' avec débogage' : ''));
                }
            },
            // Liens des e-mails envoyés par les workers (aucune requête HTTP pour deviner l'adresse du site).
            'Adresse du site (DEFAULT_URI)' => function (): void {
                $host = parse_url($this->defaultUri, \PHP_URL_HOST);
                if ('https' !== parse_url($this->defaultUri, \PHP_URL_SCHEME) || !\is_string($host) || \in_array($host, ['localhost', '127.0.0.1'], true)) {
                    throw new \RuntimeException('pas une adresse https publique : les liens des e-mails (confirmation, devis) seraient faux.');
                }
            },
            'Clé de chiffrement (STORAGE_KEKS)' => function (): void {
                if ('ok' !== $this->secrets->open($this->secrets->seal('ok'))) {
                    throw new \RuntimeException('Déchiffrement incohérent.');
                }
            },
            'Transport e-mail (MAILER_DSN)' => function (): void {
                $scheme = parse_url($this->mailerDsn, \PHP_URL_SCHEME);
                if (!\is_string($scheme) || str_starts_with($scheme, 'null')) {
                    throw new \RuntimeException('Aucun transport : les e-mails ne partent pas.');
                }
                ($this->transport)();
            },
            'Expéditeur (MAILER_SENDER)' => fn (): Address => Address::create($this->sender),
            'Boîte support (SUPPORT_INBOX)' => fn (): Address => Address::create($this->supportInbox),
            // Étape 3 : chaque fichier déposé est assaini puis rangé directement en documents.
            'Stockage fichiers, documents' => fn () => $this->probeStorage(StorageZone::Documents),
            // Fichiers disponibles en base mais absents du dossier lu par le site : STORAGE_DIR modifié depuis leur dépôt,
            // ou fichiers rangés par un processus lancé avec un autre STORAGE_DIR.
            'Fichiers récents lisibles' => function (): void {
                $ids = $this->connection->fetchFirstColumn("SELECT id FROM shared.stored_file WHERE status = 'available' ORDER BY created_at DESC LIMIT 20");
                $missing = 0;
                $reason = '';
                foreach ($ids as $id) {
                    try {
                        $stream = $this->storage->read(StorageZone::Documents, DbalValue::string($id));
                        fclose($stream);
                    } catch (StoredFileNotFound $e) {
                        ++$missing;
                        $reason = '' !== $reason ? $reason : (string) $e->getPrevious()?->getMessage();
                    }
                }
                if ($missing > 0) {
                    // « Permission denied » : fichiers rangés par un worker lancé sous un autre utilisateur (root).
                    $hint = str_contains($reason, 'ermission')
                        ? 'fichiers illisibles par cet utilisateur : workers lancés sous un autre compte (root ?), propriétaire à rétablir (chown)'
                        : 'workers à redémarrer (messenger:stop-workers) et fichiers à replacer';
                    throw new \RuntimeException(\sprintf('%d fichier(s) récent(s) sur %d illisibles dans STORAGE_DIR : %s.', $missing, \count($ids), $hint));
                }
            },
            'File de messages (MESSENGER_*)' => function (): void {
                if ($this->queue instanceof MessageCountAwareInterface) {
                    $this->queue->getMessageCount();
                }
            },
            'Workers (traitements en arrière-plan)' => function (): void {
                $late = DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM shared.outbox_message WHERE dispatched_at IS NULL AND occurred_at < now() - interval '5 minutes'"));
                if ($late > 0) {
                    throw new \RuntimeException(\sprintf('%d événement(s) non relayé(s) depuis 5 min : relais ou worker arrêté.', $late));
                }
            },
            // Fichiers déposés quand l'antivirus existait et jamais analysés : à libérer une fois pour toutes.
            'Fichiers en quarantaine' => function (): void {
                $stuck = DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM shared.stored_file WHERE status = 'quarantined'"));
                if ($stuck > 0) {
                    throw new \RuntimeException(\sprintf('%d fichier(s) bloqué(s) : lancer app:storage:release-quarantine.', $stuck));
                }
            },
        ];
        $failures = 0;
        foreach ($checks as $label => $check) {
            try {
                $check();
                $output->writeln(mb_str_pad($label, 38).' OK');
            } catch (\Throwable $e) {
                ++$failures;
                // Classe et message seulement, sans ce qui ressemblerait à un DSN ou une adresse.
                $message = (string) preg_replace(['#\S+://\S*#', '#\S+@\S+#'], '…', $e->getMessage());
                $output->writeln(\sprintf('%s À CORRIGER — %s : %s', mb_str_pad($label, 38), new \ReflectionClass($e)->getShortName(), mb_substr($message, 0, 160)));
            }
        }
        $output->writeln(\sprintf('%s %d Mo (upload_max_filesize %s, post_max_size %s ; valeurs PHP en ligne de commande)', mb_str_pad('Taille de fichier acceptée', 38), intdiv((int) UploadedFile::getMaxFilesize(), 1024 * 1024), \ini_get('upload_max_filesize'), \ini_get('post_max_size')));

        return 0 === $failures ? Command::SUCCESS : Command::FAILURE;
    }

    /** Écrit, relit puis supprime un petit objet témoin dans la zone. */
    private function probeStorage(StorageZone $zone): void
    {
        // Jamais sous public/ : les fichiers seraient servis tels quels par le serveur web.
        $public = realpath($this->publicDir);
        $dir = realpath($this->storageDir) ?: $this->storageDir;
        if (false !== $public && ($dir === $public || str_starts_with($dir, $public.\DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('STORAGE_DIR est dans public/ : déplacez-le hors de la racine web.');
        }
        $key = $this->ids->next(); // les clés de stockage sont des UUID
        $stream = fopen('php://memory', 'w+');
        \assert(false !== $stream);
        fwrite($stream, 'ok');
        rewind($stream);
        $this->storage->write($zone, $key, $stream);
        try {
            if ('ok' !== stream_get_contents($this->storage->read($zone, $key))) {
                throw new \RuntimeException('Objet relu différent de l’objet écrit.');
            }
        } finally {
            $this->storage->delete($zone, $key);
        }
    }
}
