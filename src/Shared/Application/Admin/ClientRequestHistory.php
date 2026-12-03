<?php

declare(strict_types=1);

namespace App\Shared\Application\Admin;

use App\Shared\Application\Bus\Query;

/**
 * Fiche client du back-office : demandes de devis du client (traitée par QuoteRequest), les plus récentes d'abord.
 * Réponse : array{total: int, items: list<array{id: string, number: string, title: string, status: string, status_label: string, quotes: int, created_at: \DateTimeImmutable}>}.
 */
final readonly class ClientRequestHistory implements Query
{
    public function __construct(public string $userId, public int $limit = 10)
    {
    }
}
