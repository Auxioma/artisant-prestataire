<?php

declare(strict_types=1);

namespace App\Quote\Application\Editor;

use App\Quote\Domain\Quote\QuoteContent;
use App\Quote\Domain\Quote\QuoteRuleViolation;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\FileShredder;
use App\Shared\Application\Storage\FileUploader;
use App\Shared\Application\Storage\RejectedUpload;
use App\Shared\Domain\Storage\FilePurpose;
use App\Shared\Domain\Storage\FileStatus;
use App\Shared\Domain\Storage\FileType;

/**
 * Devis joint par l'artisan : dépôt (assaini, mis en quarantaine puis analysé par l'antivirus comme tout fichier),
 * règles de composition (un PDF, ou jusqu'à 8 photos), description pour l'éditeur et retrait d'un brouillon.
 */
final readonly class QuoteDocuments
{
    private const string SHRED_REASON = 'quote_document_removed';

    public function __construct(private FileUploader $uploader, private FileReader $files, private FileShredder $shredder, private SettingsProvider $settings)
    {
    }

    /**
     * Dépose un fichier et le joint à la liste ; refus lisible (format, poids, composition).
     *
     * @param list<string> $current
     *
     * @return list<string>
     */
    public function add(array $current, string $path, ?string $clientName): array
    {
        $types = array_map(fn (string $id): ?FileType => $this->files->find($id)?->type, $current);
        if (\in_array(FileType::Pdf, $types, true)) {
            throw new QuoteRuleViolation('Un seul PDF par devis : retirez celui déjà joint pour en mettre un autre.');
        }
        if (\count($current) >= QuoteContent::DOCUMENTS_MAX) {
            throw new QuoteRuleViolation(\sprintf('%d photos au plus : regroupez les pages dans un PDF si besoin.', QuoteContent::DOCUMENTS_MAX));
        }
        try {
            $file = $this->uploader->upload($path, $clientName, FilePurpose::QuotePdf);
        } catch (RejectedUpload $e) {
            throw new QuoteRuleViolation(match ($e->reason) {
                RejectedUpload::TYPE_NOT_ALLOWED => 'Format non accepté : PDF, JPG, PNG ou WebP (une photo ou une capture de votre devis convient).', RejectedUpload::TOO_LARGE => \sprintf('Fichier trop lourd (%d Mo au plus) : exportez un PDF plus léger ou envoyez des photos.', $this->settings->int(SettingKey::RequestsMaxFileMb)), RejectedUpload::IMAGE_TOO_LARGE => 'Image trop grande : réduisez sa résolution.', RejectedUpload::PDF_ENCRYPTED => 'Ce PDF est protégé : exportez-le sans mot de passe, ou envoyez une photo ou une capture de chaque page.', RejectedUpload::PDF_ACTIVE_CONTENT => 'Ce PDF contient des éléments actifs (formulaire, script) : utilisez « Imprimer en PDF » depuis votre logiciel, ou envoyez une photo ou une capture de chaque page.', default => 'Ce fichier n’a pas pu être lu : réessayez, ou envoyez une photo ou une capture de votre devis.',
            }, previous: $e);
        }
        if (FileType::Pdf === $file->type && [] !== $current) {
            $this->shredder->shred($file->id, self::SHRED_REASON);
            throw new QuoteRuleViolation('Un PDF se joint seul : retirez d’abord les photos, ou joignez des photos de chaque page.');
        }

        return [...$current, $file->id];
    }

    /**
     * Retire un fichier d'un brouillon (détruit) ; sans effet s'il n'en fait pas partie.
     *
     * @param list<string> $current
     *
     * @return list<string>
     */
    public function remove(array $current, string $fileId, ?string $actorId, bool $shred = true): array
    {
        if (!\in_array($fileId, $current, true)) {
            return $current;
        }
        if ($shred) {
            $this->shredder->shred($fileId, self::SHRED_REASON, $actorId);
        }

        return array_values(array_filter($current, static fn (string $id): bool => $id !== $fileId));
    }

    /**
     * Pour l'éditeur : nom, type et état de l'analyse de chaque fichier.
     *
     * @param list<string> $ids
     *
     * @return list<array{id: string, name: string, image: bool, status: string}>
     */
    public function describe(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $file = $this->files->find($id);
            if (null === $file || FileStatus::Shredded === $file->status) {
                continue;
            }
            $out[] = ['id' => $id, 'name' => $file->originalName ?? ('devis.'.$file->type->extension()), 'image' => $file->type->isImage(), 'status' => $file->status->value];
        }

        return $out;
    }

    /**
     * Envoi possible : tous les fichiers analysés et sains.
     *
     * @param list<string> $ids
     */
    public function assertReady(array $ids): void
    {
        foreach ($ids as $id) {
            match ($this->files->status($id)) {
                FileStatus::Available => null,
                FileStatus::Quarantined => throw new QuoteRuleViolation('Analyse antivirus de votre devis en cours : patientez quelques secondes, puis renvoyez.'),
                default => throw new QuoteRuleViolation('Un fichier joint a été refusé par l’analyse antivirus : retirez-le et joignez-en un autre.'),
            };
        }
    }
}
