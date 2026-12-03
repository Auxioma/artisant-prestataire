<?php

declare(strict_types=1);

namespace App\Tests\Functional\Administration;

use App\Identity\Application\Registration\RegisterClient;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Infrastructure\Persistence\DbalValue;
use App\Tests\Support\AdminSession;
use App\Tests\Support\ArtisanDossier;
use App\Tests\Support\StorageSamples;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** BO02 / BO03.3 : fiches client et artisan complètes, corrections par un administrateur (règles, journal, droits). */
final class UserRecordEditTest extends WebTestCase
{
    use AdminSession;
    use ArtisanDossier;

    private const string CLIENT = '0190f5e4-0000-7000-8000-0000000e0001';
    private const string ADMIN = '0190f5e4-0000-7000-8000-0000000a0001';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->prepareReferentials();
        $legal = array_map(DbalValue::string(...), $this->connection->fetchFirstColumn("SELECT id FROM identity.legal_document WHERE type IN ('cgu', 'privacy')"));
        $bus = self::getContainer()->get(CommandBus::class);
        \assert($bus instanceof CommandBus);
        $bus->dispatch(new RegisterClient(self::CLIENT, 'camille.client@exemple.test', 'cheval agrafe batterie', 'Camille', 'Renaud', '06 12 34 56 78', '76600', 'particulier', null, null, $legal, false));
    }

    protected function tearDown(): void
    {
        StorageSamples::cleanup();
        parent::tearDown();
    }

    public function testClientFullRecordShowsAllDataAndSavesCorrections(): void
    {
        $this->adminSession($this->client, self::ADMIN, 'support');
        $crawler = $this->client->request('GET', '/admin/clients?client='.self::CLIENT);
        self::assertSame('/admin/clients/'.self::CLIENT, $crawler->selectLink('Ouvrir la fiche complète')->attr('href'));

        $crawler = $this->client->request('GET', '/admin/clients/'.self::CLIENT);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Camille Renaud');
        self::assertStringContainsString('06 12 34 56 78', $crawler->filter('.tm-facts')->first()->text(), 'numéro complet pour qui peut modifier');
        self::assertStringContainsString('Aucune demande déposée', $crawler->filter('#demandes-titre')->ancestors()->first()->text());

        $form = $crawler->selectButton('Enregistrer la fiche')->form();
        $form['postalCode'] = '123';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.tm-form-alert');
        self::assertSame('76600', DbalValue::string($this->connection->fetchOne('SELECT postal_code FROM identity.client_profile WHERE user_id = :id', ['id' => self::CLIENT])));

        $crawler = $this->client->request('GET', '/admin/clients/'.self::CLIENT);
        $form = $crawler->selectButton('Enregistrer la fiche')->form();
        $form['firstName'] = 'Camilla';
        $form['postalCode'] = '76000';
        $form->setValues(['newsletter' => '1', 'type' => 'professionnel']);
        $form['companyName'] = 'SCI Renaud';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/clients/'.self::CLIENT);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.tm-toasts', 'Fiche client enregistrée');

        self::assertSame('Camilla', DbalValue::string($this->connection->fetchOne('SELECT first_name FROM identity.user_account WHERE id = :id', ['id' => self::CLIENT])));
        $profile = $this->connection->fetchAssociative('SELECT postal_code, type, company_name, newsletter_opt_in_at FROM identity.client_profile WHERE user_id = :id', ['id' => self::CLIENT]);
        \assert(\is_array($profile));
        self::assertSame(['76000', 'professionnel', 'SCI Renaud'], [$profile['postal_code'], $profile['type'], $profile['company_name']]);
        self::assertNotNull($profile['newsletter_opt_in_at']);
        self::assertSame('admin|'.self::ADMIN, DbalValue::string($this->connection->fetchOne("SELECT actor_type || '|' || actor_id FROM admin.audit_log WHERE action = 'identity.client_updated_by_admin'")));
    }

    public function testClientEmailChangeWaitsForTheOwnersConfirmation(): void
    {
        $this->adminSession($this->client, self::ADMIN, 'support');
        $crawler = $this->client->request('GET', '/admin/clients/'.self::CLIENT);
        $form = $crawler->selectButton('Envoyer le lien de confirmation')->form();
        $form['email'] = 'camille.nouvelle@exemple.test';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/clients/'.self::CLIENT);

        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame(['camille.nouvelle@exemple.test'], array_map(static fn (Address $a): string => $a->getAddress(), $mail->getTo()));
        self::assertSame('camille.client@exemple.test', DbalValue::string($this->connection->fetchOne('SELECT email FROM identity.user_account WHERE id = :id', ['id' => self::CLIENT])), 'adresse inchangée avant le clic');
        self::assertSame(1, DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM admin.audit_log WHERE action = 'identity.email_change_requested_by_admin'")));

        $crawler = $this->client->request('GET', '/admin/clients/'.self::CLIENT);
        $form = $crawler->selectButton('Envoyer le lien de confirmation')->form();
        $form['email'] = 'camille.client@exemple.test';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.tm-form-alert', 'déjà l’adresse du compte');
    }

    public function testClientRecordIsReadOnlyWithoutEditPermission(): void
    {
        $this->adminSession($this->client, self::ADMIN, 'read_only');
        $crawler = $this->client->request('GET', '/admin/clients/'.self::CLIENT);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form.tm-admin-edit'));
        self::assertStringNotContainsString('12 34 56', (string) $this->client->getResponse()->getContent(), 'téléphone masqué en lecture seule');

        $this->client->request('POST', '/admin/clients/'.self::CLIENT.'/modifier', ['_token' => 'x', 'section' => 'profil']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testArtisanRecordSectionsAreEditable(): void
    {
        $this->submittedDossier();
        $profile = DbalValue::string($this->connection->fetchOne('SELECT id FROM artisan.artisan_profile'));
        $this->adminSession($this->client, self::ADMIN, 'moderator');

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#modifier-titre', 'Modifier la fiche');
        self::assertSelectorExists('#devis-titre');

        $form = $crawler->selectButton('Enregistrer l’entreprise')->form();
        $form['trade'] = 'Plomberie du Port';
        $form['legal'] = 'SARL';
        $form->setValues(['vat_status' => 'franchise']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $row = $this->connection->fetchAssociative('SELECT trade_name, legal_form, vat_status, vat_number, siret FROM artisan.artisan_profile');
        \assert(\is_array($row));
        self::assertSame(['Plomberie du Port', 'SARL', 'franchise', null, '90000000100017'], [$row['trade_name'], $row['legal_form'], $row['vat_status'], $row['vat_number'], $row['siret']]);

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        $form = $crawler->selectButton('Enregistrer la présentation')->form();
        $form['description'] = 'Dépannage et rénovation de salles de bains depuis quinze ans, au Havre et alentour.';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringContainsString('quinze ans', DbalValue::string($this->connection->fetchOne('SELECT presentation FROM artisan.artisan_profile')));

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        $form = $crawler->selectButton('Enregistrer les prestations')->form();
        $form['services[0][title]'] = 'Recherche de fuite';
        $form['services[0][price]'] = 'dès 90 €';
        $this->client->submit($form);
        self::assertStringContainsString('Recherche de fuite', DbalValue::string($this->connection->fetchOne('SELECT services FROM artisan.artisan_profile')));

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        $form = $crawler->selectButton('Enregistrer les horaires')->form();
        $form['days[lundi][0]'] = '25:00-12:00';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#modifier-availability[open] .tm-form-alert');

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        $form = $crawler->selectButton('Enregistrer le dirigeant')->form();
        $phoneBefore = $this->connection->fetchOne('SELECT phone FROM identity.user_account WHERE id = :id', ['id' => self::DOSSIER_USER]);
        $form['firstName'] = 'Jean-Marc';
        $form['phone'] = '';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame('Jean-Marc', DbalValue::string($this->connection->fetchOne('SELECT first_name FROM identity.user_account WHERE id = :id', ['id' => self::DOSSIER_USER])));
        self::assertSame($phoneBefore, $this->connection->fetchOne('SELECT phone FROM identity.user_account WHERE id = :id', ['id' => self::DOSSIER_USER]), 'téléphone laissé vide : inchangé');

        $sections = array_map(DbalValue::string(...), $this->connection->fetchFirstColumn("SELECT context->>'section' FROM admin.audit_log WHERE action = 'artisan.profile_updated_by_admin' ORDER BY occurred_at"));
        self::assertSame(['company', 'presentation', 'services'], $sections);
        self::assertSame(1, DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM admin.audit_log WHERE action = 'identity.user_updated_by_admin'")));
    }

    public function testArtisanRecordEditNeedsTheEditPermission(): void
    {
        $this->submittedDossier();
        $profile = DbalValue::string($this->connection->fetchOne('SELECT id FROM artisan.artisan_profile'));
        $this->adminSession($this->client, self::ADMIN, 'support');

        $crawler = $this->client->request('GET', '/admin/artisans/'.$profile);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#modifier-titre'));
        $this->client->request('POST', '/admin/artisans/'.$profile.'/modifier', ['_token' => 'x', 'section' => 'company']);
        self::assertResponseStatusCodeSame(403);
    }
}
