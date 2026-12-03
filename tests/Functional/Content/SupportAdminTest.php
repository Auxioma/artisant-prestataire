<?php

declare(strict_types=1);

namespace App\Tests\Functional\Content;

use App\Shared\Infrastructure\Persistence\DbalValue;
use App\Tests\Support\AdminSession;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Back-office « Messages de contact » : pastille des messages nouveaux, liste et message complet, réponse par e-mail
 * (E-93) historisée et journalisée, clôture / réouverture ; réponse réservée aux rôles qui traitent le support.
 */
final class SupportAdminTest extends WebTestCase
{
    use AdminSession;

    private const string SUPER = '0190f5e4-0000-7000-8000-0000000b5101';
    private const string MODERATOR = '0190f5e4-0000-7000-8000-0000000b5102';
    private const string CONTENT = '0190f5e4-0000-7000-8000-0000000b5103';
    private const string MESSAGE = '0190f5e4-0000-7000-8000-0000000b5110';
    private const string OTHER = '0190f5e4-0000-7000-8000-0000000b5111';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->connection->executeStatement('DELETE FROM content.contact_message');
        foreach ([[self::MESSAGE, 'CT-TEST-0001', 'Camille Fictive', 'new'], [self::OTHER, 'CT-TEST-0002', 'Dominique Fictif', 'closed']] as [$id, $ref, $name, $status]) {
            $this->connection->insert('content.contact_message', [
                'id' => $id, 'reference' => $ref, 'reason' => 'Question sur un devis', 'name' => $name, 'email' => strtolower(explode(' ', $name)[0]).'@exemple.test',
                'phone' => null, 'request_reference' => 'DM-2026-000123', 'message' => 'Bonjour, je ne retrouve pas le devis reçu hier : pouvez-vous m’aider ?',
                'status' => $status, 'created_at' => '2026-12-01T10:00:00+00:00',
            ]);
        }
    }

    public function testBadgeListAndFullMessage(): void
    {
        $this->adminSession($this->client, self::SUPER, 'super_admin');
        $page = $this->client->request('GET', '/admin/messages-contact');
        self::assertResponseIsSuccessful();
        $link = $page->filter('.tm-admin__link[href="/admin/messages-contact"]');
        self::assertSame('Messages de contact1 en attente', $link->text(), 'menu et pastille : un message nouveau');
        self::assertStringContainsString('Camille Fictive', $page->filter('.tm-admin-table')->text());
        self::assertStringNotContainsString('Dominique Fictif', $page->filter('.tm-admin-table')->text(), 'onglet « À traiter » : messages nouveaux seulement');

        $all = $this->client->request('GET', '/admin/messages-contact?statut=tous');
        self::assertStringContainsString('Dominique Fictif', $all->filter('.tm-admin-table')->text());

        $thread = $this->client->request('GET', '/admin/messages-contact?message='.self::MESSAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('je ne retrouve pas le devis reçu hier', $thread->filter('.tm-support__thread')->text());
        self::assertStringContainsString('DM-2026-000123', $thread->filter('.tm-support__thread')->text());

        $this->client->request('GET', '/admin/messages-contact?message=0190f5e4-0000-7000-8000-0000000b5199');
        self::assertResponseStatusCodeSame(404);
    }

    public function testReplyIsEmailedKeptAndJournaledThenTheMessageIsClosedAndReopened(): void
    {
        $this->adminSession($this->client, self::SUPER, 'super_admin');
        $thread = $this->client->request('GET', '/admin/messages-contact?message='.self::MESSAGE);
        $this->client->submit($thread->filter('.tm-support__reply')->form(['body' => "Bonjour,\nle devis est dans « Mes demandes ».\nBonne journée"]));
        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $email = self::getMailerMessage(0);
        \assert($email instanceof Email);
        self::assertSame('E-93', $email->getHeaders()->getHeaderBody('X-TrouveMoi-Template'));
        self::assertSame('camille@exemple.test', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('le devis est dans « Mes demandes »', (string) $email->getTextBody());
        self::assertStringContainsString('CT-TEST-0001', (string) $email->getSubject());

        self::assertSame('answered', $this->connection->fetchOne('SELECT status FROM content.contact_message WHERE id = :id', ['id' => self::MESSAGE]));
        self::assertSame(1, DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM admin.audit_log WHERE action = 'content.contact_replied' AND subject_id = :id", ['id' => self::MESSAGE])));
        $after = $this->client->followRedirect();
        self::assertStringContainsString('le devis est dans « Mes demandes »', $after->filter('.tm-support__replies')->text());
        self::assertStringContainsString('Admin super_admin', $after->filter('.tm-support__replies')->text(), 'signature : nom de l’administrateur');

        $this->client->submit($after->selectButton('Clôturer')->form());
        self::assertSame('closed', $this->connection->fetchOne('SELECT status FROM content.contact_message WHERE id = :id', ['id' => self::MESSAGE]));
        $closed = $this->client->followRedirect();
        $this->client->submit($closed->selectButton('Rouvrir le message')->form());
        self::assertSame('new', $this->connection->fetchOne('SELECT status FROM content.contact_message WHERE id = :id', ['id' => self::MESSAGE]));
    }

    public function testEmptyReplyIsRefused(): void
    {
        $this->adminSession($this->client, self::SUPER, 'super_admin');
        $thread = $this->client->request('GET', '/admin/messages-contact?message='.self::MESSAGE);
        $this->client->submit($thread->filter('.tm-support__reply')->form(['body' => ' ']));
        self::assertEmailCount(0);
        self::assertSame('new', $this->connection->fetchOne('SELECT status FROM content.contact_message WHERE id = :id', ['id' => self::MESSAGE]));
        self::assertStringContainsString('La réponse doit contenir', $this->client->followRedirect()->filter('.tm-toasts')->text());
    }

    public function testModeratorReadsButCannotReply(): void
    {
        $this->adminSession($this->client, self::MODERATOR, 'moderator');
        $thread = $this->client->request('GET', '/admin/messages-contact?message='.self::MESSAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $thread->filter('.tm-support__reply'));
        $this->client->request('POST', '/admin/messages-contact/'.self::MESSAGE.'/statut', ['status' => 'closed', '_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testContentRoleHasNoAccess(): void
    {
        $this->adminSession($this->client, self::CONTENT, 'content');
        $this->client->request('GET', '/admin/messages-contact');
        self::assertResponseStatusCodeSame(403);
    }
}
