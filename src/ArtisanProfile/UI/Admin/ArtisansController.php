<?php

declare(strict_types=1);

namespace App\ArtisanProfile\UI\Admin;

use App\ArtisanProfile\Application\Admin\AdminCorrectCompany;
use App\ArtisanProfile\Application\Admin\AdminEditArtisan;
use App\ArtisanProfile\Application\Admin\ArtisanList;
use App\ArtisanProfile\Application\Admin\ArtisanListPage;
use App\ArtisanProfile\Application\Edit\EditablePublicProfile;
use App\ArtisanProfile\Application\Edit\EditablePublicProfileView;
use App\ArtisanProfile\Application\Edit\UpdateAvailability;
use App\ArtisanProfile\Application\Edit\UpdatePublicPresentation;
use App\ArtisanProfile\Application\Edit\UpdateServices;
use App\ArtisanProfile\Application\Signup\ChooseJobs;
use App\ArtisanProfile\Application\Verification\DossierView;
use App\ArtisanProfile\Application\Verification\ReinstateArtisan;
use App\ArtisanProfile\Application\Verification\SuspendArtisan;
use App\ArtisanProfile\Application\Verification\VerificationDossier;
use App\ArtisanProfile\Domain\Profile\ArtisanRuleViolation;
use App\ArtisanProfile\Domain\Profile\OpeningHours;
use App\ArtisanProfile\Domain\Profile\PublicPresentation;
use App\ArtisanProfile\Domain\Profile\ServiceOffer;
use App\Catalog\Application\Query\JobIndexEntries;
use App\Catalog\Application\Query\JobIndexEntry;
use App\Shared\Application\Admin\AdminExportJournal;
use App\Shared\Application\Admin\ArtisanQuoteHistory;
use App\Shared\Application\Billing\RemainingCredits;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Identity\AccountReview;
use App\Shared\Application\Identity\AccountReviewDetails;
use App\Shared\Application\Identity\AdminChangeUserEmail;
use App\Shared\Application\Identity\AdminUpdateUserIdentity;
use App\Shared\Application\Identity\UserPhone;
use App\Shared\Application\Security\CurrentAdministrator;
use App\Shared\UI\Http\RequestValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * BO03.1 (liste des comptes pros) et BO03.3 (fiche artisan) : statut de vérification, métiers, département, crédits
 * restants, complétude ; suspension motivée / réactivation (RG-043, E-26). Forfait, note, devis, avis, gestes
 * commerciaux et connexion « en tant que » arrivent avec leurs lots.
 */
#[Route('/admin/artisans')]
final class ArtisansController extends AbstractController
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const int EXPORT_BATCH = 100;
    private const int EXPORT_MAX = 50000;
    private const int PER_PAGE = 25;

    public function __construct(private readonly CommandBus $commands, private readonly QueryBus $queries, private readonly CurrentAdministrator $admin)
    {
    }

    #[Route('', name: 'admin_artisans', methods: ['GET'])]
    #[IsGranted('admin.artisans.view')]
    public function index(Request $request): Response
    {
        $filters = ['q' => mb_substr(trim($request->query->getString('q')), 0, 100), 'statut' => $request->query->getString('statut')];
        $page = $this->queries->ask(new ArtisanList($filters['q'], $filters['statut'] ?: null, max(1, RequestValue::int($request->query, 'page', 1)), self::PER_PAGE));
        \assert($page instanceof ArtisanListPage);

        return $this->render('admin/artisans/list.html.twig', ['page' => $page, 'filters' => $filters]);
    }

    /** BO15.2 — export CSV de la liste filtrée : raison sociale, SIRET (entrepreneurs individuels) → journalisé. */
    #[Route('/export.csv', name: 'admin_artisans_export', methods: ['GET'])]
    #[IsGranted('admin.artisans.export')]
    public function export(Request $request, AdminExportJournal $journal): StreamedResponse
    {
        $filters = array_filter(['q' => mb_substr(trim($request->query->getString('q')), 0, 100), 'statut' => $request->query->getString('statut')], static fn (string $v): bool => '' !== $v);
        $rows = [];
        for ($page = 1; \count($rows) < self::EXPORT_MAX; ++$page) {
            $result = $this->queries->ask(new ArtisanList($filters['q'] ?? '', ($filters['statut'] ?? '') ?: null, $page, self::EXPORT_BATCH));
            \assert($result instanceof ArtisanListPage);
            $rows = [...$rows, ...$result->items];
            if ($page >= $result->pages()) {
                break;
            }
        }
        $journal->record('artisans', $filters, \count($rows), $request->getClientIp());
        $response = new StreamedResponse(static function () use ($rows): void {
            $out = fopen('php://output', 'w');
            \assert(\is_resource($out));
            fputcsv($out, ['nom', 'siret', 'metiers', 'departement', 'statut', 'masque', 'completude', 'credits', 'inscrit_le'], ';', '"', '');
            foreach ($rows as $r) {
                fputcsv($out, [$r['name'], $r['siret'] ?? '', $r['jobs'], $r['department'] ?? '', $r['status'], $r['hidden'] ? 'oui' : 'non', (string) $r['completion'], null === $r['credits'] ? '' : (string) $r['credits'], $r['created_at']->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i')], ';', '"', '');
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="artisans.csv"');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/{id}', name: 'admin_artisans_show', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted('admin.artisans.view')]
    public function show(string $id, ?string $errorSection = null, ?string $error = null): Response
    {
        $dossier = $this->queries->ask(new VerificationDossier($id));
        if (!$dossier instanceof DossierView) {
            throw $this->createNotFoundException();
        }
        $credits = $this->queries->ask(new RemainingCredits([$dossier->userId]));
        $profile = $this->queries->ask(new EditablePublicProfile($dossier->userId));
        $account = $this->queries->ask(new AccountReview($dossier->userId));
        $phone = $this->queries->ask(new UserPhone($dossier->userId));

        return $this->render('admin/artisans/show.html.twig', [
            'dossier' => $dossier,
            'credits' => \is_array($credits) && \is_int($credits[$dossier->userId] ?? null) ? $credits[$dossier->userId] : null,
            'profile' => $profile instanceof EditablePublicProfileView ? $profile : null,
            'account' => $account instanceof AccountReviewDetails ? $account : null,
            'phone' => \is_string($phone) ? $phone : null,
            'quotes' => $this->queries->ask(new ArtisanQuoteHistory($id, 10)),
            'job_categories' => $this->jobCategories(),
            'languages' => PublicPresentation::LANGUAGES,
            'clients' => PublicPresentation::CLIENTS,
            'days' => OpeningHours::DAYS,
            'limits' => ['services' => ServiceOffer::MAX, 'ranges' => OpeningHours::RANGES_PER_DAY, 'strengths' => PublicPresentation::STRENGTHS_MAX, 'description' => PublicPresentation::DESCRIPTION_MAX, 'slogan' => PublicPresentation::SLOGAN_MAX],
            'error_section' => $errorSection,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Fiche artisan : correction d'une section par un administrateur (entreprise, dirigeant, adresse e-mail,
     * présentation, prestations, horaires, métiers), avec les règles des écrans de l'artisan. Journalisée.
     */
    #[Route('/{id}/modifier', name: 'admin_artisans_edit', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('admin.artisans.edit')]
    public function edit(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid('admin_artisan_edit_'.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
        $dossier = $this->queries->ask(new VerificationDossier($id));
        if (!$dossier instanceof DossierView) {
            throw $this->createNotFoundException();
        }
        $admin = $this->admin->id() ?? throw new AccessDeniedHttpException();
        $r = $request->request;
        $ip = $request->getClientIp();
        $userId = $dossier->userId;
        $section = $r->getString('section');
        try {
            $this->commands->dispatch(match ($section) {
                'company' => new AdminCorrectCompany($id, $admin, $r->getString('company'), $r->getString('trade'), $r->getString('legal'), $r->getString('ape'), $r->getString('vat_status'), $r->getString('vat'), $r->getString('street'), $r->getString('postal'), $r->getString('city'), $ip),
                'identity' => new AdminUpdateUserIdentity($userId, $admin, $r->getString('firstName'), $r->getString('lastName'), $r->getString('phone'), $ip),
                'email' => new AdminChangeUserEmail($userId, $admin, $r->getString('email'), $ip),
                'presentation' => new AdminEditArtisan($admin, 'presentation', new UpdatePublicPresentation(
                    $userId,
                    $r->getString('trade_name'),
                    $r->getString('slogan'),
                    $r->getString('description'),
                    self::strings($r->all('strengths')),
                    self::strings($r->all('languages')),
                    '' === trim($r->getString('years')) ? null : RequestValue::int($r, 'years'),
                    self::strings($r->all('clients')),
                ), $ip),
                'services' => new AdminEditArtisan($admin, 'services', new UpdateServices($userId, array_values(array_map(
                    static fn (mixed $row): array => ['title' => \is_array($row) && \is_string($row['title'] ?? null) ? $row['title'] : '', 'price' => \is_array($row) && \is_string($row['price'] ?? null) ? $row['price'] : ''],
                    $r->all('services'),
                ))), $ip),
                'availability' => new AdminEditArtisan($admin, 'availability', new UpdateAvailability(
                    $userId,
                    array_map(static fn (mixed $ranges): array => self::strings(\is_array($ranges) ? $ranges : []), array_intersect_key($r->all('days'), array_flip(OpeningHours::DAYS))),
                    $r->getBoolean('emergencies'),
                    $r->getString('emergency_note'),
                    $r->getBoolean('phone_public'),
                ), $ip),
                'jobs' => new AdminEditArtisan($admin, 'jobs', new ChooseJobs($userId, self::strings($r->all('jobs')), $r->getString('main') ?: (self::strings($r->all('jobs'))[0] ?? '')), $ip),
                default => throw new AccessDeniedHttpException(),
            });
        } catch (\DomainException $e) {
            return $this->show($id, $section, $e->getMessage());
        }
        $this->addFlash('success', 'email' === $section
            ? 'Lien de confirmation envoyé à la nouvelle adresse : elle remplacera l’actuelle dès que l’artisan aura cliqué.'
            : 'Fiche artisan enregistrée : le profil public et la recherche sont à jour.');

        return $this->redirectToRoute('admin_artisans_show', ['id' => $id, '_fragment' => 'modifier-'.$section], Response::HTTP_SEE_OTHER);
    }

    /** @return array<string, list<JobIndexEntry>> métiers proposés au public, par catégorie */
    private function jobCategories(): array
    {
        $entries = $this->queries->ask(new JobIndexEntries());
        $categories = [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if ($entry instanceof JobIndexEntry && $entry->searchable) {
                $categories[$entry->categoryName][] = $entry;
            }
        }
        ksort($categories);

        return $categories;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, \is_string(...)));
    }

    #[Route('/{id}/statut', name: 'admin_artisans_status', requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], methods: ['POST'])]
    #[IsGranted('admin.artisans.edit')]
    public function status(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid('admin_artisan_status_'.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
        $admin = $this->admin->id() ?? throw new AccessDeniedHttpException();
        try {
            if ('suspend' === $request->request->getString('action')) {
                $this->commands->dispatch(new SuspendArtisan($id, $admin, $request->request->getString('reason')));
                $this->addFlash('success', 'Compte professionnel suspendu : retiré de la recherche et de la diffusion, artisan prévenu (E-26).');
            } else {
                $this->commands->dispatch(new ReinstateArtisan($id, $admin));
                $this->addFlash('success', 'Suspension levée : artisan prévenu (E-26).');
            }
        } catch (ArtisanRuleViolation $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_artisans_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }
}
