<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Devis joint par l'artisan (PDF ou photos de son propre devis, à la place du formulaire en ligne) : mode de la version
 * et fichiers joints (identifiants shared.stored_file, purpose quote_pdf). Colonnes ajoutées avec une valeur par
 * défaut : les versions existantes restent des devis « formulaire », sans réécriture des lignes figées.
 */
final class Version20261222090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'quote.quote_version.document_mode, document_files (devis joint par l’artisan)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote.quote_version ADD document_mode boolean NOT NULL DEFAULT false');
        $this->addSql("ALTER TABLE quote.quote_version ADD document_files jsonb NOT NULL DEFAULT '[]'::jsonb");
        $this->addSql("ALTER TABLE quote.quote_version ADD CONSTRAINT quote_version_document_files_check CHECK (jsonb_typeof(document_files) = 'array' AND jsonb_array_length(document_files) <= 8)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote.quote_version DROP CONSTRAINT quote_version_document_files_check');
        $this->addSql('ALTER TABLE quote.quote_version DROP document_files');
        $this->addSql('ALTER TABLE quote.quote_version DROP document_mode');
    }
}
