<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Back-office « Messages de contact » : réponses du support envoyées depuis le back-office (e-mail E-93), historisées
 * avec le message ; supprimées avec lui (conservation CDC §11). Date du dernier changement de statut.
 */
final class Version20261221090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'content.contact_reply (réponses du support) ; content.contact_message.status_changed_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE content.contact_reply (
                id uuid PRIMARY KEY,
                message_id uuid NOT NULL REFERENCES content.contact_message (id) ON DELETE CASCADE,
                admin_id uuid NOT NULL,
                admin_name varchar(100) NOT NULL,
                body text NOT NULL CHECK (char_length(body) BETWEEN 2 AND 5000),
                created_at timestamptz NOT NULL
            )
            SQL);
        $this->addSql('CREATE INDEX contact_reply_message_idx ON content.contact_reply (message_id, created_at)');
        $this->addSql('ALTER TABLE content.contact_message ADD status_changed_at timestamptz NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content.contact_message DROP status_changed_at');
        $this->addSql('DROP TABLE content.contact_reply');
    }
}
