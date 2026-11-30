<?php

declare(strict_types=1);

namespace App\Catalog\Application\Geo\Port;

use App\Shared\Application\Integration\ExternalServiceUnavailable;
use App\Shared\Domain\ValueObject\GeoPoint;

/**
 * Géocodage d'adresse (BAN, ADR-0004) : adresse d'intervention d'une demande, adresse de l'entreprise. Le centroïde
 * de commune (PostGIS) reste le repli quand l'adresse n'est pas trouvée (RG-022).
 */
interface AddressGeocoder
{
    /**
     * @param string|null $inseeCode  restreint la recherche à une commune (fortement recommandé)
     * @param string|null $postalCode restreint la recherche à un code postal
     *
     * @return GeocodedAddress|null meilleure correspondance, null si aucune
     *
     * @throws ExternalServiceUnavailable
     */
    public function geocode(string $address, ?string $inseeCode = null, ?string $postalCode = null): ?GeocodedAddress;

    /**
     * Suggestions d'adresses pour l'autocomplétion (P11.5), meilleures correspondances d'abord, éventuellement dans une
     * seule commune (champ « Ville ou code postal », Figma 5:110).
     *
     * @return list<GeocodedAddress>
     *
     * @throws ExternalServiceUnavailable
     */
    public function suggest(string $query, int $limit, ?string $inseeCode = null): array;

    /**
     * Géocodage inverse (« Autour de moi ») : adresse la plus proche du point, avec son vrai code postal (arrondissement
     * à Paris, Lyon, Marseille) ; null si aucune adresse à proximité (mer, étranger).
     *
     * @throws ExternalServiceUnavailable
     */
    public function reverse(GeoPoint $point): ?GeocodedAddress;
}
