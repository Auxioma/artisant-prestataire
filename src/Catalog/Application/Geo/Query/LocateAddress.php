<?php

declare(strict_types=1);

namespace App\Catalog\Application\Geo\Query;

use App\Shared\Application\Bus\Query;

/** Géocodage inverse d'une position (« Autour de moi », BAN). Réponse : ?GeocodedAddress ; ExternalServiceUnavailable si la BAN ne répond pas. */
final readonly class LocateAddress implements Query
{
    public function __construct(public float $latitude, public float $longitude)
    {
    }
}
