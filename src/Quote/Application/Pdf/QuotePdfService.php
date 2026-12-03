<?php

declare(strict_types=1);

namespace App\Quote\Application\Pdf;

use App\ArtisanProfile\Application\Quote\QuoteIssuerView;
use App\Quote\Application\Port\QuotePdfRenderer;
use App\Quote\Application\Port\QuotePdfStore;
use App\Quote\Domain\Quote\QuoteContent;
use App\Quote\Domain\Quote\QuotePdf;
use App\Quote\Domain\Quote\QuoteRuleViolation;
use App\QuoteRequest\Application\Pro\ProRequestView;
use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\Port\ImageThumbnailer;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Domain\Storage\FileType;

/**
 * PR04.4 — aperçu d'un brouillon (non stocké, filigrane) ; PDF figé d'une version envoyée (stockage privé, empreinte
 * SHA-256 conservée) ; relecture avec contrôle d'empreinte (ADR-0008).
 */
final readonly class QuotePdfService
{
    /** Côté maximal d'une page photographiée dans le PDF (lisible à l'impression, mémoire de rendu maîtrisée). */
    private const int PAGE_IMAGE_SIDE = 1800;

    public function __construct(private QuotePdfRenderer $renderer, private QuotePdfStore $store, private FileReader $files, private ImageThumbnailer $images, private IdGenerator $ids)
    {
    }

    public function document(QuoteIssuerView $issuer, ProRequestView $request, QuoteContent $content, ?string $number, int $version, \DateTimeImmutable $issuedAt, bool $preview): QuotePdfDocument
    {
        $client = trim(($request->clientFirstName ?? 'Client').' · '.$request->card->city);

        return new QuotePdfDocument(
            $issuer,
            $this->logo($issuer->logoFileId),
            $client,
            $request->card->number,
            $content,
            $number,
            $version,
            $issuedAt,
            $issuedAt->modify(\sprintf('+%d days', $content->conditions->validityDays)),
            $preview,
        );
    }

    public function preview(QuotePdfDocument $document): string
    {
        return $this->bytes($document);
    }

    /** Rend, stocke et renvoie la référence du PDF figé de la version (à poser à l'envoi ou à la révision). */
    public function freeze(QuotePdfDocument $document): QuotePdf
    {
        $bytes = $this->bytes($document);
        $sha = hash('sha256', $bytes);
        $key = $this->ids->next(); // clé opaque (UUID) : le stockage n'accepte aucun nom construit
        $this->store->put($key, $bytes);

        return new QuotePdf($key, $sha);
    }

    /** PDF d'une version envoyée, refusé si son empreinte ne correspond plus (altération du stockage). */
    public function read(QuotePdf $pdf): string
    {
        $bytes = $this->store->get($pdf->key);
        if (!hash_equals($pdf->sha256, hash('sha256', $bytes))) {
            throw new QuoteRuleViolation('Le PDF de ce devis est altéré : téléchargement bloqué.');
        }

        return $bytes;
    }

    /**
     * PDF de la version : généré depuis le formulaire, ou devis joint — le PDF de l'artisan tel quel, ses photos mises
     * en page après un récapitulatif. Copié dans le PDF figé : il ne dépend plus du fichier déposé ensuite.
     */
    private function bytes(QuotePdfDocument $document): string
    {
        $content = $document->content;
        if (!$content->documentMode) {
            return $this->renderer->render($document);
        }
        if ([] === $content->documentFiles) {
            throw new QuoteRuleViolation('Joignez votre devis (PDF ou photos) pour obtenir son aperçu.');
        }
        $pages = [];
        foreach ($content->documentFiles as $id) {
            try {
                $file = $this->files->available($id);
                $stream = $this->files->openForActor($id, 'system', null, null);
            } catch (StoredFileNotFound) {
                throw new QuoteRuleViolation('Analyse antivirus de votre devis en cours : patientez quelques secondes.');
            }
            try {
                if (FileType::Pdf === $file->type) {
                    return (string) stream_get_contents($stream);
                }
                try {
                    $pages[] = 'data:'.ImageThumbnailer::MIME.';base64,'.base64_encode($this->images->thumbnail($stream, self::PAGE_IMAGE_SIDE));
                } catch (\RuntimeException $e) {
                    throw new QuoteRuleViolation('Une photo de votre devis est illisible : retirez-la et joignez-la de nouveau.', previous: $e);
                }
            } finally {
                fclose($stream);
            }
        }

        return $this->renderer->render($document->withPages($pages));
    }

    private function logo(?string $fileId): ?string
    {
        if (null === $fileId) {
            return null;
        }
        try {
            $file = $this->files->available($fileId);
            $stream = $this->files->openPublic($fileId);
        } catch (StoredFileNotFound) {
            return null;
        }
        $bytes = stream_get_contents($stream);
        fclose($stream);

        return false === $bytes ? null : 'data:'.$file->type->value.';base64,'.base64_encode($bytes);
    }
}
