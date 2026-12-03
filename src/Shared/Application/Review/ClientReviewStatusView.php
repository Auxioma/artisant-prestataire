<?php

declare(strict_types=1);

namespace App\Shared\Application\Review;

/**
 * État de l'avis : `open` (avis possible maintenant, jusqu'à `closes`), `upcoming` (à partir de `opens`), `given`
 * (déjà déposé : `reviewId`), `closed` (délai dépassé).
 */
final readonly class ClientReviewStatusView
{
    public function __construct(
        public string $state,
        public ?\DateTimeImmutable $opens = null,
        public ?\DateTimeImmutable $closes = null,
        public ?string $reviewId = null,
    ) {
    }
}
