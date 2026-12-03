<?php

declare(strict_types=1);

namespace App\ArtisanProfile\Application\Admin;

use App\Shared\Application\Bus\Command;

/** Fiche artisan du back-office : correction des données de l'entreprise (le SIRET ne change pas). Journalisée. */
final readonly class AdminCorrectCompany implements Command
{
    public function __construct(
        public string $profileId,
        public string $adminId,
        public string $companyName,
        public ?string $tradeName,
        public ?string $legalForm,
        public ?string $ape,
        public string $vatStatus,
        public ?string $vatNumber,
        public ?string $hqStreet,
        public ?string $hqPostalCode,
        public ?string $hqCity,
        public ?string $ip = null,
    ) {
    }
}
