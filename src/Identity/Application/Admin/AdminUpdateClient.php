<?php

declare(strict_types=1);

namespace App\Identity\Application\Admin;

use App\Shared\Application\Bus\Command;

/**
 * Fiche client du back-office : correction des données du compte par un administrateur (mêmes règles que « Mon
 * profil » C07 : identité, téléphone, localisation, rayon, centres d'intérêt, newsletter, type de compte). Journalisée.
 */
final readonly class AdminUpdateClient implements Command
{
    /** @param list<string> $interests valeurs de ClientInterest */
    public function __construct(
        public string $userId,
        public string $adminId,
        public string $firstName,
        public string $lastName,
        public string $phone,
        public string $postalCode,
        public ?int $searchRadiusKm,
        public array $interests,
        public bool $newsletter,
        public bool $business,
        public ?string $companyName,
        public ?string $siret,
        public ?string $ip = null,
    ) {
    }
}
