<?php

declare(strict_types=1);

namespace App\Tests\Functional\Quote;

use App\ArtisanProfile\Application\Verification\ApproveArtisan;
use App\Billing\Application\Credit\CreditLedger;
use App\Identity\Application\Command\RegisterUser;
use App\QuoteRequest\Application\Dispatch\DispatchQuoteRequest;
use App\QuoteRequest\Application\Submission\SubmitQuoteRequest;
use App\Shared\Application\Storage\ScanQuarantinedFile;
use App\Shared\Domain\Storage\FileQuarantined;
use App\Shared\Infrastructure\Persistence\DbalValue;
use App\Tests\Support\ArtisanDossier;
use App\Tests\Support\StorageSamples;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Devis joint : l'artisan envoie le PDF ou les photos du devis fait dans son logiciel, avec l'objet et les montants HT
 * par taux, au lieu de remplir les lignes. Mêmes règles d'envoi (crédit, mentions, PDF figé), antivirus attendu.
 */
final class QuoteDocumentPageTest extends WebTestCase
{
    use ArtisanDossier;

    private const string CLIENT = '0190f5e4-0000-7000-8000-0000000f2001';
    private const string ADMIN = '0190f5e4-0000-7000-8000-0000000a2001';
    private const string REQUEST = '0190f5e4-0000-7000-8000-0000000f2101';
    private const string OUTSIDE = '0190f5e4-0000-7000-8000-0000000f2102';

    private KernelBrowser $client;
    private string $artisan;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->prepareReferentials();
        $artisan = $this->artisan = $this->submittedDossier(200);
        $this->uploadPiece('kbis');
        $this->uploadPiece('insurance_rc');
        $this->dossierDispatch(new ApproveArtisan($artisan, self::ADMIN));
        $connection->executeStatement("UPDATE identity.user_account SET status = 'active', email_verified_at = date_trunc('second', now()) WHERE id = :id", ['id' => self::DOSSIER_USER]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->dossierDispatch(new RegisterUser(self::CLIENT, 'camille.pr04@exemple.test', 'cheval agrafe batterie', 'client', 'Camille', 'Devis'));
        $job = $this->dossierValue("SELECT id FROM catalog.job WHERE slug = 'plombier'");
        $this->dossierDispatch(new SubmitQuoteRequest(self::REQUEST, self::CLIENT, $job, '76351', '76600', '1 rue Fictive', 'repair', 'Fuite sous l’évier de la cuisine depuis ce matin (fictif).', [], null, 'week', null, title: 'Fuite sous l’évier'));
        $this->dossierDispatch(new SubmitQuoteRequest(self::OUTSIDE, self::CLIENT, $job, '14118', '14000', '2 rue Fictive', 'repair', 'Robinet de la cuisine qui goutte en permanence (fictif).', [], null, 'week', null));
        $this->dossierDispatch(new DispatchQuoteRequest(self::REQUEST));

        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->request('POST', '/connexion', ['_username' => 'dominique.verif@exemple.test', '_password' => 'cheval agrafe batterie', '_csrf_token' => (string) $crawler->filter('input[name="_csrf_token"]')->attr('value')]);
    }

    protected function tearDown(): void
    {
        StorageSamples::cleanup();
        parent::tearDown();
    }

    public function testArtisanSendsHisOwnPdfQuote(): void
    {
        $crawler = $this->client->request('GET', '/espace-pro/devis/nouveau?demande='.self::REQUEST);
        self::assertCount(2, $crawler->filter('input[name="mode"]'), 'formulaire ou devis joint');
        self::assertSame('multipart/form-data', $crawler->filter('form.tm-qedit')->attr('enctype'));
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/espace-pro/devis/document?demande='.self::REQUEST, ['_token' => $token, 'subject' => 'Réparation de la fuite', 'validity_days' => '30', 'amounts' => ['2000' => '1 000,00', '1000' => '']], ['documents' => [$this->upload(StorageSamples::pdf(), 'devis-logiciel.pdf', 'application/pdf')]]);
        self::assertResponseRedirects('/espace-pro/devis/nouveau?demande='.self::REQUEST);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('analyse antivirus en cours', $crawler->filter('.tm-toasts')->text());
        self::assertSame('document', $crawler->filter('input[name="mode"]:checked')->attr('value'));
        self::assertStringContainsString('devis-logiciel.pdf', $crawler->filter('.tm-qedoc__files')->text());
        self::assertSame('1000,00', preg_replace('/\s/u', '', (string) $crawler->filter('#amount-2000')->attr('value')));
        self::assertCount(0, $crawler->filter('.tm-qedit__mentions .is-missing'), 'détail et déplacement : dans le devis joint');
        $version = $this->connection()->fetchAssociative('SELECT v.document_mode, v.document_files::text AS files, v.total_ttc_cents FROM quote.quote_version v JOIN quote.quote q ON q.id = v.quote_id WHERE q.request_id = :r', ['r' => self::REQUEST]);
        \assert(\is_array($version));
        self::assertSame([true, 120000], [$version['document_mode'], $version['total_ttc_cents']], 'montants repris : totaux, comparaison, e-mails');

        $ledger = self::getContainer()->get(CreditLedger::class);
        \assert($ledger instanceof CreditLedger);
        $ledger->grantFree('0190f5e4-0000-7000-8000-0000000f2301', $this->artisan, self::DOSSIER_USER, 1, null, new \DateTimeImmutable());

        // Analyse antivirus en cours : envoi refusé, sans débit, avec une explication.
        $send = ['_token' => $token, 'mode' => 'document', 'subject' => 'Réparation de la fuite', 'validity_days' => '30', 'amounts' => ['2000' => '1 000,00']];
        $this->client->request('POST', '/espace-pro/devis/envoyer?demande='.self::REQUEST, $send);
        self::assertResponseRedirects();
        self::assertStringContainsString('Analyse antivirus', $this->client->followRedirect()->filter('.tm-toasts')->text());
        self::assertSame('draft', $this->dossierValue("SELECT status FROM quote.quote WHERE request_id = '".self::REQUEST."'"));

        $this->scanAll();
        $this->client->request('POST', '/espace-pro/devis/envoyer?demande='.self::REQUEST, $send);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('envoyé au client', $crawler->filter('.tm-toasts')->text());
        self::assertSame('1', $this->dossierValue("SELECT count(*)::text FROM billing.credit_ledger_entry WHERE type = 'quote_debit'"));
        self::assertCount(0, $crawler->filter('.tm-qedoc__remove'), 'devis envoyé : fichiers figés');

        // Le client reçoit le PDF de l'artisan, tel quel (figé et vérifié comme un PDF généré).
        $this->client->request('GET', (string) $crawler->filter('.tm-qedit__sent a')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('Attestation fictive de test', (string) $this->client->getResponse()->getContent());
    }

    public function testPhotosBecomeOnePdfAndCompositionRulesAreExplained(): void
    {
        $crawler = $this->client->request('GET', '/espace-pro/devis/nouveau?demande='.self::REQUEST);
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $form = ['_token' => $token, 'subject' => 'Réparation de la fuite', 'validity_days' => '30', 'amounts' => ['2000' => '150', '1000' => '300']];

        $this->client->request('POST', '/espace-pro/devis/document?demande='.self::REQUEST, $form, ['documents' => [
            $this->upload(StorageSamples::png(900, 1200), 'page1.png', 'image/png'),
            $this->upload(StorageSamples::png(900, 1200), 'page2.png', 'image/png'),
        ]]);
        $this->client->request('POST', '/espace-pro/devis/document?demande='.self::REQUEST, $form, ['documents' => [$this->upload(StorageSamples::pdf(), 'devis.pdf', 'application/pdf')]]);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Un PDF se joint seul', $crawler->filter('.tm-toasts')->text(), 'PDF après des photos : refusé, expliqué');
        self::assertCount(2, $crawler->filter('.tm-qedoc__file'));
        self::assertStringContainsString('Analyse antivirus…', $crawler->filter('.tm-qedoc__files')->text());

        // Aperçu avant la fin de l'analyse : explication dans l'éditeur, pas de page d'erreur.
        $this->client->request('GET', '/espace-pro/devis/apercu?demande='.self::REQUEST);
        self::assertResponseRedirects();
        $this->client->followRedirect();

        $this->scanAll();
        $this->client->request('GET', '/espace-pro/devis/document/etat?demande='.self::REQUEST);
        $state = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($state);
        self::assertFalse($state['pending']);

        $this->client->request('GET', '/espace-pro/devis/apercu?demande='.self::REQUEST);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent(), 'récapitulatif puis pages photographiées');
        self::assertSame(45000, DbalValue::int($this->dossierValue("SELECT v.total_ht_cents FROM quote.quote_version v JOIN quote.quote q ON q.id = v.quote_id WHERE q.request_id = '".self::REQUEST."'")));

        // Retrait d'une page (fichier détruit), puis retour au formulaire : rien n'est perdu ni cassé.
        $crawler = $this->client->request('GET', '/espace-pro/devis/nouveau?demande='.self::REQUEST);
        $first = (string) $crawler->filter('.tm-qedoc__file')->first()->attr('data-file-id');
        $this->client->request('POST', '/espace-pro/devis/document?demande='.self::REQUEST, $form + ['remove_document' => $first]);
        self::assertSame('shredded', $this->dossierValue("SELECT status FROM shared.stored_file WHERE id = '".$first."'"));
        $this->client->request('POST', '/espace-pro/devis/brouillon?demande='.self::REQUEST, ['_token' => $token, 'mode' => 'form', 'subject' => 'Réparation de la fuite', 'validity_days' => '30', 'lines' => [['type' => 'labour', 'label' => 'Recherche de fuite', 'quantity' => '1', 'unit_price' => '90', 'vat' => '1000']]], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $version = $this->connection()->fetchAssociative('SELECT v.document_mode, jsonb_array_length(v.document_files) AS files FROM quote.quote_version v JOIN quote.quote q ON q.id = v.quote_id WHERE q.request_id = :r', ['r' => self::REQUEST]);
        self::assertSame(['document_mode' => false, 'files' => 1], $version, 'formulaire : la photo restante est gardée pour un retour au devis joint');
    }

    public function testRevisionReplacesTheAttachedQuoteWithoutTouchingTheSentVersion(): void
    {
        $crawler = $this->client->request('GET', '/espace-pro/devis/nouveau?demande='.self::REQUEST);
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $form = ['_token' => $token, 'subject' => 'Réparation de la fuite', 'validity_days' => '30', 'amounts' => ['2000' => '100']];
        $this->client->request('POST', '/espace-pro/devis/document?demande='.self::REQUEST, $form, ['documents' => [$this->upload(StorageSamples::pdf(), 'v1.pdf', 'application/pdf')]]);
        $this->scanAll();
        $ledger = self::getContainer()->get(CreditLedger::class);
        \assert($ledger instanceof CreditLedger);
        $ledger->grantFree('0190f5e4-0000-7000-8000-0000000f2301', $this->artisan, self::DOSSIER_USER, 1, null, new \DateTimeImmutable());
        $this->client->request('POST', '/espace-pro/devis/envoyer?demande='.self::REQUEST, $form + ['mode' => 'document']);
        $v1 = DbalValue::string($this->dossierValue("SELECT v.document_files->>0 FROM quote.quote_version v JOIN quote.quote q ON q.id = v.quote_id WHERE q.request_id = '".self::REQUEST."'"));

        // Révision : le PDF envoyé est retiré de la nouvelle version (sans être détruit), une photo le remplace.
        $url = '/espace-pro/devis/document?demande='.self::REQUEST.'&reviser=1';
        $this->client->request('POST', $url, $form + ['remove_document' => $v1]);
        self::assertResponseRedirects('/espace-pro/devis/nouveau?demande='.self::REQUEST.'&reviser=1');
        self::assertSame('available', $this->dossierValue("SELECT status FROM shared.stored_file WHERE id = '".$v1."'"), 'figé avec la version 1');
        $this->client->request('POST', $url, $form, ['documents' => [$this->upload(StorageSamples::png(900, 1200), 'v2.png', 'image/png')]]);
        $crawler = $this->client->followRedirect();
        self::assertSame(['v2.png'], $crawler->filter('.tm-qedoc__name')->each(static fn ($n): string => $n->text()));

        // Envoi pendant l'analyse : refus expliqué, version 1 inchangée.
        $this->client->request('POST', '/espace-pro/devis/reviser?demande='.self::REQUEST, ['mode' => 'document', 'amounts' => ['2000' => '120']] + $form);
        self::assertStringContainsString('Analyse antivirus', (string) $this->client->getResponse()->getContent());
        $this->scanAll();
        $this->client->request('POST', '/espace-pro/devis/reviser?demande='.self::REQUEST, ['mode' => 'document', 'amounts' => ['2000' => '120']] + $form);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('/Version 2 du devis/', $this->client->followRedirect()->filter('.tm-toasts')->text());

        $versions = $this->connection()->fetchAllAssociative('SELECT v.version, v.document_files->>0 AS file, v.total_ht_cents FROM quote.quote_version v JOIN quote.quote q ON q.id = v.quote_id WHERE q.request_id = :r ORDER BY v.version', ['r' => self::REQUEST]);
        self::assertSame($v1, $versions[0]['file']);
        self::assertNotSame($v1, $versions[1]['file']);
        self::assertSame([10000, 12000], [$versions[0]['total_ht_cents'], $versions[1]['total_ht_cents']]);
        $this->client->request('GET', '/espace-pro/devis/nouveau?demande='.self::REQUEST.'&reviser=1');
        self::assertStringContainsString('v2.png', (string) $this->client->getResponse()->getContent(), 'session de révision vidée : fichiers de la version 2');
    }

    private function upload(string $content, string $name, string $mime): UploadedFile
    {
        return new UploadedFile(StorageSamples::file($content), $name, $mime, null, true);
    }

    private function scanAll(): void
    {
        $scan = self::getContainer()->get(ScanQuarantinedFile::class);
        \assert($scan instanceof ScanQuarantinedFile);
        foreach ($this->connection()->fetchFirstColumn("SELECT id FROM shared.stored_file WHERE purpose = 'quote_pdf' AND status = 'quarantined'") as $id) {
            $scan(new FileQuarantined(DbalValue::string($id), 'quote_pdf', new \DateTimeImmutable()));
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        return $connection;
    }
}
