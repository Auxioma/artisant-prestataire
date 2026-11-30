<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Newsletter en double opt-in : l'inscription n'est effective qu'après le clic sur le lien de l'e-mail E-91. Les
 * inscriptions antérieures (consentement explicite et horodaté au pied de page) restent valables.
 */
final class Version20261220090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'content.newsletter_subscriber.confirmed_at (double opt-in)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content.newsletter_subscriber ADD confirmed_at timestamptz NULL');
        $this->addSql('UPDATE content.newsletter_subscriber SET confirmed_at = subscribed_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content.newsletter_subscriber DROP confirmed_at');
    }
}
