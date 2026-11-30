<?php

declare(strict_types=1);

namespace App\Tests\Functional\Content;

use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/** Newsletter du pied de page en double opt-in : e-mail E-91, confirmation par bouton, aucune énumération des abonnés. */
final class NewsletterTest extends WebTestCase
{
    private const string EMAIL = 'lecteur.fictif@exemple.test';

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

    public function testSubscriptionIsEffectiveOnlyOnceConfirmedFromTheEmail(): void
    {
        $this->subscribe();
        self::assertResponseRedirects('http://localhost/#newsletter', 303);
        self::assertEmailCount(1);
        $email = self::getMailerMessage(0);
        \assert($email instanceof Email);
        self::assertStringContainsString('cliquez sur le lien que nous venons de vous envoyer', $this->client->followRedirect()->filter('.tm-toasts')->text());
        self::assertSame('E-91', $email->getHeaders()->getHeaderBody('X-TrouveMoi-Template'));
        self::assertSame(self::EMAIL, $email->getTo()[0]->getAddress());
        self::assertFalse($this->confirmed(), 'pas inscrit avant le clic');

        self::assertSame(1, preg_match('#/newsletter/confirmation/([0-9a-f]{64})#', (string) $email->getTextBody(), $link));
        $crawler = $this->client->request('GET', '/newsletter/confirmation/'.$link[1]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->confirmed(), 'ouvrir le lien (logiciel de sécurité) ne suffit pas');
        $this->client->submit($crawler->filter('form[action*="/newsletter/confirmation/"]')->form());
        self::assertSelectorTextContains('h1', 'Inscription confirmée');
        self::assertTrue($this->confirmed());

        // Adresse déjà confirmée : même réponse, aucun nouvel e-mail.
        $this->subscribe();
        self::assertResponseRedirects('http://localhost/#newsletter', 303);
        self::assertEmailCount(0);

        // Désinscription puis réinscription : nouvelle confirmation demandée.
        $this->client->request('POST', '/newsletter/desinscription/'.$link[1]);
        self::assertSelectorTextContains('h1', 'Vous êtes désinscrit');
        $this->subscribe();
        self::assertEmailCount(1);
        self::assertFalse($this->confirmed());

        $this->client->request('POST', '/newsletter/confirmation/'.str_repeat('0', 64));
        self::assertSelectorTextContains('[role="alert"]', 'Ce lien de confirmation n’est pas valide');
    }

    private function subscribe(): void
    {
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('#newsletter')->form(['email' => self::EMAIL]));
    }

    private function confirmed(): bool
    {
        return null !== DbalValue::nullableString($this->connection->fetchOne('SELECT confirmed_at FROM content.newsletter_subscriber WHERE email = :e AND unsubscribed_at IS NULL', ['e' => self::EMAIL]));
    }
}
