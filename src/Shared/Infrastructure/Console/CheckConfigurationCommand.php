<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Console;

use App\Shared\Application\Security\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;

/**
 * Contrôle de la configuration de production, lisible dans un journal public (workflow « Diagnostic serveur ») : états
 * seulement (OK / À CORRIGER), jamais une valeur, une clé ni un DSN. Les contrôles réels (chiffrement, transport e-mail)
 * sont ceux qui, mal configurés, provoquent une erreur 500 : étape 4 du tunnel (adresse chiffrée), formulaire de contact
 * (accusé de réception envoyé pendant la requête).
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
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $checks = [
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
        ];
        $failures = 0;
        foreach ($checks as $label => $check) {
            try {
                $check();
                $output->writeln(mb_str_pad($label, 36).' OK');
            } catch (\Throwable $e) {
                ++$failures;
                // Classe et message seulement, sans ce qui ressemblerait à un DSN ou une adresse.
                $message = (string) preg_replace(['#\S+://\S*#', '#\S+@\S+#'], '…', $e->getMessage());
                $output->writeln(\sprintf('%s À CORRIGER — %s : %s', mb_str_pad($label, 36), new \ReflectionClass($e)->getShortName(), mb_substr($message, 0, 160)));
            }
        }
        $output->writeln(\sprintf('%s %d Mo (upload_max_filesize %s, post_max_size %s ; valeurs PHP en ligne de commande)', mb_str_pad('Taille de fichier acceptée', 36), intdiv((int) UploadedFile::getMaxFilesize(), 1024 * 1024), \ini_get('upload_max_filesize'), \ini_get('post_max_size')));

        return 0 === $failures ? Command::SUCCESS : Command::FAILURE;
    }
}
