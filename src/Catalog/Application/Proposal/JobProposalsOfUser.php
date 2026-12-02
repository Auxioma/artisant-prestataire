<?php

declare(strict_types=1);

namespace App\Catalog\Application\Proposal;

use App\Shared\Application\Bus\Query;

/** BO06 — propositions faites par un compte, la plus récente d'abord (réponse : list<JobProposalView>). */
final readonly class JobProposalsOfUser implements Query
{
    public const int LIMIT = 10;

    public function __construct(public string $userId)
    {
    }
}
