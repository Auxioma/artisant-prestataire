<?php

declare(strict_types=1);

namespace App\Tests\Functional\Administration;

use App\Administration\Infrastructure\Settings\DbalSettingsProvider;
use App\Quote\Application\Vat\OfferedVatRates;
use App\Shared\Infrastructure\Persistence\DbalValue;
use App\Tests\Support\AdminSession;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\CacheInterface;

/** BO13 « TVA des devis » : ajout, modification, taux par défaut, retrait (jamais le dernier), journal ; éditeur à jour. */
final class VatRatesAdminTest extends WebTestCase
{
    use AdminSession;

    private const string SUPER = '0190f5e4-0000-7000-8000-0000000b5201';
    private const string SUPPORT = '0190f5e4-0000-7000-8000-0000000b5202';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
    }

    protected function tearDown(): void
    {
        $this->clearCache();
        parent::tearDown();
    }

    public function testAddUpdateDefaultAndRemoveRates(): void
    {
        $this->adminSession($this->client, self::SUPER, 'super_admin');
        $page = $this->client->request('GET', '/admin/tva-devis');
        self::assertResponseIsSuccessful();
        self::assertSame(['20 %', '10 %', '5,5 %', '0 %'], $this->rates($page));
        self::assertStringContainsString('TVA des devis', $page->filter('.tm-bo13-rubric.is-active')->text());

        $page = $this->post($page->filter('.tm-vat-add')->form(['rate' => '8,5']), 'add');
        self::assertSame(['20 %', '10 %', '8,5 %', '5,5 %', '0 %'], $this->rates($page));
        self::assertStringContainsString('Taux 8,5 % ajouté.', $page->filter('.tm-toasts')->text());

        $page = $this->post($page->filter('.tm-vat-add')->form(['rate' => '8.5']), 'add');
        self::assertStringContainsString('Le taux 8,5 % est déjà proposé.', $page->filter('.tm-toasts')->text());

        $form = $page->filter('#vat-850')->closest('form')?->form(['rate' => '9']);
        \assert(null !== $form);
        $page = $this->post($form, 'update');
        self::assertSame(['20 %', '10 %', '9 %', '5,5 %', '0 %'], $this->rates($page));

        $page = $this->post($this->actions($page, 900)->form(), 'default');
        self::assertStringContainsString('Par défaut', $page->filter('tr')->reduce(static fn (Crawler $r): bool => str_starts_with($r->text(), '9 %'))->text());
        $this->clearCache();
        $offered = self::getContainer()->get(OfferedVatRates::class);
        \assert($offered instanceof OfferedVatRates);
        self::assertSame(900, $offered->default()->value, 'éditeur de devis : nouveau taux par défaut');

        $page = $this->post($this->actions($page, 900)->form(), 'delete');
        self::assertSame(['20 %', '10 %', '5,5 %', '0 %'], $this->rates($page));
        self::assertSame('2000', DbalValue::string($this->connection->fetchOne("SELECT value FROM admin.setting WHERE key = 'vat.quote_default_rate'")), 'taux retiré : le plus élevé devient le taux par défaut');
        self::assertSame(3, DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM admin.audit_log WHERE action = 'administration.setting_changed' AND subject_id = 'vat.quote_rates'")), 'ajout, modification, retrait journalisés');
    }

    public function testInvalidRateAndLastRateAreRefused(): void
    {
        $this->adminSession($this->client, self::SUPER, 'super_admin');
        $page = $this->client->request('GET', '/admin/tva-devis');
        $page = $this->post($page->filter('.tm-vat-add')->form(['rate' => '120']), 'add');
        self::assertStringContainsString('100 % au plus', $page->filter('.tm-toasts')->text());
        foreach ([2000, 1000, 550] as $rate) {
            $page = $this->post($this->actions($page, $rate)->form(), 'delete');
        }
        self::assertSame(['0 %'], $this->rates($page));
        self::assertCount(0, $page->filter('.tm-vat-actions button[value=delete]'), 'dernier taux : pas de bouton « Retirer »');
    }

    public function testSupportRoleCannotOpenTheScreen(): void
    {
        $this->adminSession($this->client, self::SUPPORT, 'support');
        $this->client->request('GET', '/admin/tva-devis');
        self::assertResponseStatusCodeSame(403);
    }

    /** @return list<string> */
    private function rates(Crawler $page): array
    {
        return $page->filter('.tm-vat-table tbody th')->each(static fn (Crawler $c): string => $c->text());
    }

    private function actions(Crawler $page, int $rate): Crawler
    {
        return $page->filter('.tm-vat-actions')->reduce(static fn (Crawler $f): bool => (string) $rate === $f->filter('input[name=original]')->attr('value'));
    }

    private function post(\Symfony\Component\DomCrawler\Form $form, string $action): Crawler
    {
        $values = $form->getPhpValues();
        $values['action'] = $action;
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects('/admin/tva-devis', 303);

        return $this->client->followRedirect();
    }

    private function clearCache(): void
    {
        $cache = self::getContainer()->get('cache.settings');
        \assert($cache instanceof CacheInterface);
        $cache->delete(DbalSettingsProvider::CACHE_KEY);
        $provider = self::getContainer()->get(DbalSettingsProvider::class);
        \assert($provider instanceof DbalSettingsProvider);
        $provider->reset();
    }
}
