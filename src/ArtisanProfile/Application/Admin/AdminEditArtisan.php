<?php

declare(strict_types=1);

namespace App\ArtisanProfile\Application\Admin;

use App\ArtisanProfile\Application\Edit\UpdateAvailability;
use App\ArtisanProfile\Application\Edit\UpdatePublicPresentation;
use App\ArtisanProfile\Application\Edit\UpdateServices;
use App\ArtisanProfile\Application\Signup\ChooseJobs;
use App\Shared\Application\Bus\Command;

/**
 * Fiche artisan du back-office : modification d'une section du profil par un administrateur, avec le cas d'usage de
 * l'artisan (mêmes règles : présentation, prestations, horaires, métiers). Journalisée.
 */
final readonly class AdminEditArtisan implements Command
{
    public function __construct(
        public string $adminId,
        public string $section,
        public UpdatePublicPresentation|UpdateServices|UpdateAvailability|ChooseJobs $change,
        public ?string $ip = null,
    ) {
    }
}
