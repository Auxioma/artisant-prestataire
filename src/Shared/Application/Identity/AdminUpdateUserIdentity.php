<?php

declare(strict_types=1);

namespace App\Shared\Application\Identity;

use App\Shared\Application\Bus\Command;

/**
 * Back-office (traitée par Identity) : prénom, nom et téléphone du titulaire d'un compte (dirigeant d'un compte
 * artisan). Téléphone vide ou null : numéro inchangé. Journalisée.
 */
final readonly class AdminUpdateUserIdentity implements Command
{
    public function __construct(public string $userId, public string $adminId, public string $firstName, public string $lastName, public ?string $phone, public ?string $ip = null)
    {
    }
}
