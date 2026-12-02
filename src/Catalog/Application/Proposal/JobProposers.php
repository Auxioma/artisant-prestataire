<?php

declare(strict_types=1);

namespace App\Catalog\Application\Proposal;

use App\Shared\Application\Bus\Query;

/** BO06 — comptes ayant proposé ce métier (réponse : list<string>, identifiants distincts ; visiteurs exclus). */
final readonly class JobProposers implements Query
{
    public function __construct(public string $proposedJobId)
    {
    }
}
