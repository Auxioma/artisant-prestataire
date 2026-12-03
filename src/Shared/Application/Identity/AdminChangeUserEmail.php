<?php

declare(strict_types=1);

namespace App\Shared\Application\Identity;

use App\Shared\Application\Bus\Command;

/**
 * Back-office (traitée par Identity) : nouvelle adresse e-mail d'un compte. Comme le changement demandé par le titulaire (A06), elle ne
 * s'applique qu'après le clic sur le lien envoyé à la nouvelle adresse ; l'ancienne reste active d'ici là. Journalisée.
 */
final readonly class AdminChangeUserEmail implements Command
{
    public function __construct(public string $userId, public string $adminId, public string $newEmail, public ?string $ip = null)
    {
    }
}
