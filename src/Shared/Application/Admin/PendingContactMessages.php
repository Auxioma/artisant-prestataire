<?php

declare(strict_types=1);

namespace App\Shared\Application\Admin;

use App\Shared\Application\Bus\Query;

/** Back-office « Messages de contact » : messages reçus non traités (statut « nouveau » ; traités par Content). Réponse : int. */
final readonly class PendingContactMessages implements Query
{
}
