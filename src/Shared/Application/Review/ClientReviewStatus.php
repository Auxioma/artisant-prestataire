<?php

declare(strict_types=1);

namespace App\Shared\Application\Review;

use App\Shared\Application\Bus\Query;

/** Où en est l'avis du client sur la prestation d'une demande (suivi du rendez-vous) ; rend un ClientReviewStatusView ou null. */
final readonly class ClientReviewStatus implements Query
{
    public function __construct(public string $clientUserId, public string $requestId)
    {
    }
}
