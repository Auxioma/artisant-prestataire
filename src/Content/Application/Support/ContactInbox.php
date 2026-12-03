<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Shared\Application\Bus\Query;

/** Back-office « Messages de contact » : liste filtrée (statut, recherche nom / e-mail / référence) et paginée. Réponse : ContactInboxPage. */
final readonly class ContactInbox implements Query
{
    public function __construct(public ?string $status = null, public string $search = '', public int $page = 1, public int $perPage = 25)
    {
    }
}
