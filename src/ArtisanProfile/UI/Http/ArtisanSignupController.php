<?php

declare(strict_types=1);

namespace App\ArtisanProfile\UI\Http;

use App\ArtisanProfile\Application\Signup\ChooseJobs;
use App\ArtisanProfile\Application\Signup\CompanyLookupResult;
use App\ArtisanProfile\Application\Signup\DeclareCompany;
use App\ArtisanProfile\Application\Signup\LookupCompany;
use App\ArtisanProfile\Application\Signup\SignupRejected;
use App\ArtisanProfile\Domain\Profile\ArtisanRuleViolation;
use App\Catalog\Application\Proposal\JobProposalOf;
use App\Catalog\Application\Proposal\JobProposalsOfUser;
use App\Catalog\Application\Proposal\JobProposalView;
use App\Catalog\Application\Proposal\ProposeJob;
use App\Catalog\Application\Query\JobIndexEntries;
use App\Catalog\Application\Query\JobIndexEntry;
use App\Catalog\Domain\Exception\CatalogRuleViolation;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Domain\Exception\InvalidValue;
use App\Shared\Domain\Identifier\IdGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A03 — étapes 2 (entreprise, Figma 228:11720) et 3 (métiers, 228:11875) du tunnel d'inscription professionnelle, et
 * reprise du tunnel. Progression conservée (« Terminer plus tard »).
 */
#[Route('/inscription/pro')]
final class ArtisanSignupController extends AbstractSignupController
{
    /** Valeur « Autre catégorie » du formulaire de proposition de métier (BO06), comme dans le tunnel de devis. */
    private const string NEW_CATEGORY = 'autre';
    private const array MESSAGES = [
        SignupRejected::SIRET_INVALID => 'Ce numéro SIRET est invalide.',
        SignupRejected::SIRET_TAKEN => 'Cette entreprise est déjà inscrite. Contactez-nous si vous pensez qu’il s’agit d’une erreur.',
        SignupRejected::SIRET_CLOSED => 'Cet établissement est indiqué comme fermé.',
        SignupRejected::MANUAL_REQUIRED => 'Le répertoire des entreprises ne répond pas : saisissez la raison sociale et le code postal du siège (vérification différée).',
    ];

    #[Route('/reprendre', name: 'artisan_signup_resume', methods: ['GET'])]
    public function resume(): Response
    {
        $state = $this->state();
        if ($state->submitted) {
            return $this->redirectToRoute('artisan_signup_submitted');
        }

        return $this->redirectToRoute(self::STEP_ROUTES[min(7, max(2, $state->completedStep + 1))]);
    }

    #[Route('/entreprise', name: 'artisan_signup_company', methods: ['GET', 'POST'])]
    public function company(Request $request): Response
    {
        $userId = $this->userId();
        $state = $this->state();
        $values = [
            'siret' => $state->siret ?? '',
            'trade_name' => $state->tradeName ?? '',
            'vat_number' => $state->vatNumber ?? '',
            'vat_status' => $state->vatStatus ?? 'assujetti',
            'company_name' => $state->companyName ?? '',
            'postal_code' => $state->hqPostalCode ?? '',
            'city' => $state->hqCity ?? '',
        ];
        $lookup = null;
        $error = null;

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'artisan_company');
            foreach (array_keys($values) as $key) {
                $values[$key] = trim($request->request->getString($key));
            }
            $values['siret'] = (string) preg_replace('/\D/', '', $values['siret']);
            $lookup = $this->queries->ask(new LookupCompany($userId, $values['siret']));
            \assert($lookup instanceof CompanyLookupResult);
            if ('' === $values['vat_number'] && null !== $lookup->suggestedVatNumber) {
                $values['vat_number'] = $lookup->suggestedVatNumber;
            }

            if ('continue' === $request->request->getString('action')) {
                try {
                    $this->commands->dispatch(new DeclareCompany($userId, $values['siret'], $values['trade_name'], $values['vat_number'], $values['vat_status'], $values['company_name'], $values['postal_code'], $values['city']));

                    return $this->redirectToRoute('artisan_signup_jobs', status: Response::HTTP_SEE_OTHER);
                } catch (SignupRejected $e) {
                    $error = self::MESSAGES[$e->reason] ?? $e->getMessage();
                } catch (ArtisanRuleViolation $e) {
                    $error = $e->getMessage();
                }
            }
        } elseif (null !== $state->siret) {
            $lookup = $this->queries->ask(new LookupCompany($userId, $state->siret));
        }

        return $this->render('pro_signup/company.html.twig', [
            'steps' => self::STEPS,
            'values' => $values,
            'lookup' => $lookup,
            'error' => $error,
            'state' => $state,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/metiers', name: 'artisan_signup_jobs', methods: ['GET', 'POST'])]
    public function jobs(Request $request, IdGenerator $ids): Response
    {
        $state = $this->state();
        if (null !== $redirect = $this->guardStep($state, 3)) {
            return $redirect;
        }
        $selected = $state->jobIds;
        $main = $state->mainJobId;
        $error = null;
        $proposalPosted = [];

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'artisan_jobs');
            $selected = array_values(array_filter($request->request->all('jobs'), \is_string(...)));
            $main = $request->request->getString('main') ?: ($selected[0] ?? null);
            $pending = null;
            try {
                $proposal = $this->proposeJob($request, $ids);
                if (null !== $proposal && !$proposal->isPending() && !\in_array($proposal->jobId, $selected, true)) {
                    $selected[] = $proposal->jobId; // métier déjà au référentiel, saisi au lieu d'être coché
                    $main ??= $proposal->jobId;
                }
                $pending = $proposal?->isPending() ? $proposal->proposedJobName : null;
            } catch (CatalogRuleViolation|InvalidValue $e) {
                $error = $e->getMessage();
                $proposalPosted = $request->request->all();
            }
            if (null === $error && [] === $selected) {
                $error = null === $pending
                    ? 'Choisissez au moins un métier.'
                    : \sprintf('Votre proposition « %s » est bien transmise. En attendant sa validation, cochez aussi le métier le plus proche pour continuer.', $pending);
            } elseif (null === $error) {
                try {
                    $this->commands->dispatch(new ChooseJobs($this->userId(), $selected, (string) $main));
                    if (null !== $pending) {
                        $this->addFlash('success', \sprintf('Proposition « %s » transmise : elle sera ajoutée à vos métiers dès sa validation par notre équipe (vous serez prévenu par e-mail).', $pending));
                    }

                    return $this->redirectToRoute('artisan_signup_area', status: Response::HTTP_SEE_OTHER);
                } catch (SignupRejected|ArtisanRuleViolation $e) {
                    $error = $e->getMessage();
                }
            }
        }

        $entries = $this->queries->ask(new JobIndexEntries());
        $categories = [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if ($entry instanceof JobIndexEntry && $entry->searchable) {
                $categories[$entry->categoryName][] = $entry;
            }
        }

        return $this->render('pro_signup/jobs.html.twig', [
            'steps' => self::STEPS,
            'categories' => $categories,
            'selected' => $selected,
            'main' => $main,
            'max_jobs' => $this->settings->int(SettingKey::ProMaxJobs),
            'error' => $error,
            'proposals' => $this->queries->ask(new JobProposalsOfUser($this->userId())),
            'posted' => $proposalPosted,
            'new_category' => self::NEW_CATEGORY,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * BO06 — « Mon métier n'est pas dans la liste » : proposé au référentiel (catégorie existante ou nouvelle), créé
     * invisible jusqu'à la décision du back-office ; l'artisan le reçoit alors dans ses métiers (ApplyJobProposalDecision).
     */
    private function proposeJob(Request $request, IdGenerator $ids): ?JobProposalView
    {
        $name = trim($request->request->getString('proposal_job'));
        if ('' === $name) {
            return null;
        }
        $category = $request->request->getString('proposal_category');
        $categoryName = trim($request->request->getString('proposal_category_name'));
        if ('' === $category) {
            throw new CatalogRuleViolation('Choisissez la catégorie la plus proche du métier proposé, ou « Autre catégorie ».');
        }
        if (self::NEW_CATEGORY === $category && '' === $categoryName) {
            throw new CatalogRuleViolation('Indiquez le nom de la nouvelle catégorie.');
        }
        $proposalId = $ids->next();
        $new = self::NEW_CATEGORY === $category;
        $this->commands->dispatch(new ProposeJob($proposalId, $name, $new ? null : $category, $new ? $categoryName : null, $this->userId()));
        $proposal = $this->queries->ask(new JobProposalOf($proposalId));

        return $proposal instanceof JobProposalView ? $proposal : null;
    }
}
