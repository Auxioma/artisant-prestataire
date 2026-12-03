<?php

declare(strict_types=1);

namespace App\Shared\Application\Admin;

use App\Shared\Application\Bus\Query;

/**
 * Fiche artisan du back-office : devis de l'artisan (traitée par Quote), les plus récents d'abord.
 * Réponse : array{total: int, items: list<array{id: string, number: ?string, request_id: string, subject: string, status: string, status_label: string, ttc: int, sent_at: ?\DateTimeImmutable}>}.
 */
final readonly class ArtisanQuoteHistory implements Query
{
    public function __construct(public string $artisanProfileId, public int $limit = 10)
    {
    }
}
