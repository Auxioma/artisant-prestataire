<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Catalog\Application\Geo\GeoReferentialImporter;
use App\Catalog\Application\Geo\Port\GeoReferentialSourceFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** GET /api/commune-proche (P01.2, « Autour de moi ») : adresse la plus proche (BAN), sinon centre de commune le plus proche. */
final class NearestCommuneEndpointTest extends WebTestCase
{
    public function testPositionIsResolvedByReverseGeocodingThenByNearestCommune(): void
    {
        $client = self::createClient();
        $importer = self::getContainer()->get(GeoReferentialImporter::class);
        $sources = self::getContainer()->get(GeoReferentialSourceFactory::class);
        \assert($importer instanceof GeoReferentialImporter && $sources instanceof GeoReferentialSourceFactory);
        $importer->import($sources->file(__DIR__.'/../../fixtures/geo/normandie.json'), false);

        // Adresse connue de la BAN (géocodeur de test) : sa commune et son code postal.
        $client->request('GET', '/api/commune-proche?lat=49.4945&lng=0.1080');
        self::assertResponseIsSuccessful();
        self::assertSame(['insee' => '76351', 'label' => 'Le Havre (76600)'], json_decode((string) $client->getResponse()->getContent(), true));

        // Aucune adresse proche selon la BAN : commune dont le centre est le plus proche.
        $client->request('GET', '/api/commune-proche?lat=49.52&lng=0.14');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"insee"', (string) $client->getResponse()->getContent());

        $client->request('GET', '/api/commune-proche?lat=abc&lng=0');
        self::assertResponseStatusCodeSame(400);
    }
}
