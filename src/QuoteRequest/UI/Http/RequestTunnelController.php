<?php

declare(strict_types=1);

namespace App\QuoteRequest\UI\Http;

use App\ArtisanProfile\Application\Offer\ActiveOffer;
use App\ArtisanProfile\Application\Offer\ActiveOfferView;
use App\ArtisanProfile\Application\PublicProfile\PublicArtisanProfile;
use App\ArtisanProfile\Application\PublicProfile\PublicProfileView;
use App\Catalog\Application\Geo\Query\CommunesByInsee;
use App\Catalog\Application\Geo\Query\CommuneSummary;
use App\Catalog\Application\Proposal\JobProposalOf;
use App\Catalog\Application\Proposal\JobProposalView;
use App\Catalog\Application\Proposal\ProposeJob;
use App\Catalog\Application\Query\JobBySlug;
use App\Catalog\Application\Query\JobIndexEntries;
use App\Catalog\Application\Query\JobIndexEntry;
use App\Catalog\Application\Questionnaire\JobQuestionnaire;
use App\Catalog\Application\Questionnaire\JobQuestionnaireView;
use App\Catalog\Domain\Exception\CatalogRuleViolation;
use App\Catalog\Domain\Questionnaire\QuestionnaireField;
use App\Catalog\Domain\Questionnaire\QuestionnaireSchema;
use App\QuoteRequest\Application\Draft\AddDraftAttachment;
use App\QuoteRequest\Application\Draft\AdoptVisitorDraft;
use App\QuoteRequest\Application\Draft\CurrentRequestDraft;
use App\QuoteRequest\Application\Draft\DraftAttachmentView;
use App\QuoteRequest\Application\Draft\DraftOwner;
use App\QuoteRequest\Application\Draft\DraftRejected;
use App\QuoteRequest\Application\Draft\MarkDraftAccount;
use App\QuoteRequest\Application\Draft\RemoveDraftAttachment;
use App\QuoteRequest\Application\Draft\RequestDraftEditor;
use App\QuoteRequest\Application\Draft\RequestDraftSubmission;
use App\QuoteRequest\Application\Draft\RequestDraftView;
use App\QuoteRequest\Application\Draft\SaveDraftStep;
use App\QuoteRequest\Application\Draft\StartRequestDraft;
use App\QuoteRequest\Application\Draft\SubmitRequestDraft;
use App\QuoteRequest\Application\Port\DispatchTargets;
use App\QuoteRequest\Domain\Request\BudgetRange;
use App\QuoteRequest\Domain\Request\ContactPreference;
use App\QuoteRequest\Domain\Request\OccupantStatus;
use App\QuoteRequest\Domain\Request\PreferredSlot;
use App\QuoteRequest\Domain\Request\ProjectType;
use App\QuoteRequest\Domain\Request\QuoteRequestId;
use App\QuoteRequest\Domain\Request\QuoteRequestRepository;
use App\QuoteRequest\Domain\Request\RequestDetails;
use App\QuoteRequest\Domain\Request\RequestRuleViolation;
use App\QuoteRequest\Domain\Request\RequestSource;
use App\QuoteRequest\Domain\Request\RequestStatus;
use App\QuoteRequest\Domain\Request\Timing;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Identity\AccountCreationRejected;
use App\Shared\Application\Identity\ChangeUserPhone;
use App\Shared\Application\Identity\CreateClientAccount;
use App\Shared\Application\Identity\UserContact;
use App\Shared\Application\Identity\UserContactDetails;
use App\Shared\Application\Identity\UserPhone;
use App\Shared\Application\Integration\ExternalServiceUnavailable;
use App\Shared\Application\Security\CurrentUser;
use App\Shared\Application\Security\HumanVerification;
use App\Shared\Application\Security\IpAnonymizer;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\Port\ImageThumbnailer;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\Domain\Exception\InvalidValue;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\UI\Http\RequestValue;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * P11 (/demande-de-devis) — tunnel de dépôt, étapes 1 à 3 (T-402a) : besoin, détails (questionnaire du métier), photos.
 * Formulaires classiques (fonctionnent sans JavaScript) ; brouillon enregistré à chaque étape et automatiquement toutes
 * les 10 s (RG-060), rattaché au compte connecté ou, pour un visiteur, à un jeton aléatoire en cookie.
 */
#[Route('/demande-de-devis')]
final class RequestTunnelController extends AbstractController
{
    public const array STEPS = ['Votre besoin', 'Détails', 'Photos', 'Lieu & délai', 'Coordonnées', 'Récapitulatif'];
    public const string COOKIE = 'tm_demande';
    private const string CSRF = 'request_tunnel';
    /** Valeur « Autre catégorie » du formulaire de proposition de métier (BO06). */
    private const string NEW_CATEGORY = 'autre';
    private const int TOKEN_BYTES = 32;
    private const string TURNSTILE_FIELD = 'cf-turnstile-response';
    private const string CAPTCHA_ACTION = 'request';
    private const string CONFIRM_MESSAGE = 'Confirmez l’exactitude des informations fournies.';
    /** Côté de la vignette d'aperçu (pixels) : nette sur écran haute densité, quelques dizaines de Ko. */
    private const int THUMBNAIL_SIDE = 480;
    private const string EXPIRED_MESSAGE = 'La page a expiré : rechargez-la puis réessayez (vos photos déjà ajoutées sont conservées).';
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** Attribut de requête portant le cookie à émettre (jamais une propriété : le contrôleur est un service partagé). */
    private const string NEW_COOKIE = '_tm_new_draft_cookie';

    public function __construct(
        private readonly QueryBus $queries,
        private readonly CommandBus $commands,
        private readonly CurrentUser $currentUser,
        private readonly SettingsProvider $settings,
        private readonly IdGenerator $ids,
        private readonly HumanVerification $humans,
        private readonly IpAnonymizer $ipAnonymizer,
        #[Autowire(service: 'limiter.request_submit')]
        private readonly RateLimiterFactory $submitLimiter,
        #[Autowire(service: 'limiter.signup')]
        private readonly RateLimiterFactory $signupLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Entrée du tunnel (liens « Déposer une demande » du site) ; `?pro={id}` prépare une demande directe (RG-062), `&date=…&creneau=…` depuis un créneau P08, `&offre={id}` depuis une offre P09. */
    #[Route('', name: 'request_new', methods: ['GET'])]
    public function start(Request $request): Response
    {
        if (null !== ($blocked = $this->artisanBlocked())) {
            return $blocked;
        }
        $owner = $this->owner($request);
        $pro = $request->query->getString('pro');
        if ('' !== $pro) {
            try {
                $date = $request->query->getString('date');
                $slot = $request->query->getString('creneau');
                $offer = '' === $request->query->getString('offre') ? null : $this->queries->ask(new ActiveOffer($request->query->getString('offre'), $pro));
                $this->commands->dispatch(new StartRequestDraft(
                    $owner,
                    $this->ids->next(),
                    targetArtisanId: $pro,
                    source: RequestSource::Direct->value,
                    desiredDate: '' === $date ? null : $date,
                    preferredSlot: '' === $slot ? null : $slot,
                    offerLabel: $offer instanceof ActiveOfferView ? $offer->label() : null
                ));
            } catch (DraftRejected $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }
        $draft = $this->draft($owner);
        if ('' === $pro && null === $draft?->source) {
            $this->commands->dispatch(new StartRequestDraft($owner, $draft->id ?? $this->ids->next(), source: $this->source($request)->value));
            $draft = $this->draft($owner);
        }

        return $this->toStep($request, $draft->step ?? 1);
    }

    /** /demande-de-devis/{slug-metier} : métier pré-rempli (P11.2). */
    #[Route('/{job}', name: 'request_new_job', requirements: ['job' => '[a-z][a-z0-9-]*'], methods: ['GET'], priority: -10)]
    public function startWithJob(Request $request, string $job): Response
    {
        if (null !== ($blocked = $this->artisanBlocked())) {
            return $blocked;
        }
        $entry = $this->queries->ask(new JobBySlug($job));
        if (!$entry instanceof JobIndexEntry || !$entry->searchable) {
            throw $this->createNotFoundException('Métier inconnu.');
        }
        try {
            $this->commands->dispatch(new StartRequestDraft($this->owner($request), $this->ids->next(), jobId: $entry->id, source: $this->source($request)->value));
        } catch (DraftRejected $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->toStep($request, RequestDraftEditor::STEP_NEED);
    }

    #[Route('/{step}', name: 'request_step', requirements: ['step' => '[1-6]'], methods: ['GET', 'POST'])]
    public function step(Request $request, int $step): Response
    {
        if (null !== ($blocked = $this->artisanBlocked())) {
            return $blocked;
        }
        $owner = $this->owner($request);
        $draft = $this->draft($owner);
        if ($step > ($draft->step ?? 1)) {
            return $this->toStep($request, $draft->step ?? 1);
        }
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request);
            if (RequestDraftEditor::STEP_RECAP === $step && 'back' !== $request->request->getString('action')) {
                return $this->submit($request, $owner);
            }
            if ('back' === $request->request->getString('action')) {
                $this->save($owner, $draft, $step, $request->request->all(), false);

                return $this->toStep($request, max(1, $step - 1));
            }
            try {
                if (RequestDraftEditor::STEP_CONTACT === $step && null === $owner->userId && null === $draft?->pendingUserId) {
                    $this->createAccount($request, $owner, $draft, 'magic' === $request->request->getString('action'));
                } elseif (RequestDraftEditor::STEP_CONTACT === $step) {
                    $this->savePhone($request, $owner);
                }
                $input = RequestDraftEditor::STEP_NEED === $step && null === $draft?->targetArtisanId ? $this->withProposedJob($request->request->all(), $owner) : $request->request->all();
                $this->commands->dispatch(new SaveDraftStep($owner, $draft->id ?? $this->ids->next(), $step, $input, true));

                return $this->toStep($request, $step + 1);
            } catch (DraftRejected $e) {
                return $this->page($request, $owner, $step, $e, $request->request->all());
            }
        }

        return $this->page($request, $owner, $step, null, null);
    }

    /** Confirmation d'envoi (P11.7) : n° de demande, prochaines étapes ; réservée au client propriétaire. */
    #[Route('/envoyee/{id}', name: 'request_sent', requirements: ['id' => self::UUID], methods: ['GET'], priority: 10)]
    public function sent(string $id, QuoteRequestRepository $requests, DispatchTargets $targets): Response
    {
        $request = $requests->find(new QuoteRequestId($id));
        if (null === $request || $request->clientId() !== $this->currentUser->id()) {
            throw $this->createNotFoundException();
        }

        $city = null;
        $communes = $this->queries->ask(new CommunesByInsee([$request->cityInsee()]));
        foreach (\is_array($communes) ? $communes : [] as $commune) {
            $city = $commune instanceof CommuneSummary ? $commune->name : $city;
        }

        return $this->render('request/sent.html.twig', [
            'request' => $request,
            'city' => $city,
            // Figma 25:3 « Délai moyen de première réponse » : affiché une fois mesuré sur les devis (lot 5, P-64).
            'average_response' => null,
            'job' => $this->job($request->jobId()),
            'target' => null === $request->targetArtisanId() ? null : $this->artisan($request->targetArtisanId()),
            // CDC P11 « Zone non couverte » : envoi accepté, aucun artisan ne peut la recevoir (alerte BO04).
            'low_coverage' => RequestStatus::Open === $request->status()
                && (null === $request->targetArtisanId() || null === $targets->direct($request->targetArtisanId(), $request->clientId()))
                && [] === $targets->eligible($request->jobId(), $request->cityInsee(), $request->clientId()),
        ]);
    }

    /**
     * P11.7 — envoi : compte client à l'e-mail vérifié (RG-040), limite d'envoi, captcha invisible, puis demande créée
     * depuis le brouillon. En cas d'échec, le brouillon est conservé et l'erreur affichée sur le récapitulatif.
     */
    private function submit(Request $request, DraftOwner $owner): Response
    {
        $draft = $this->draft($owner);
        $awaitingActivation = (null === $owner->userId && null !== $draft?->pendingUserId) || (null !== $owner->userId && !$this->currentUser->isEmailVerified());
        $error = match (true) {
            null === $owner->userId && !$awaitingActivation => 'Créez votre compte ou connectez-vous (étape « Coordonnées ») pour envoyer votre demande : votre brouillon est conservé.',
            !$request->request->getBoolean('confirm') => self::CONFIRM_MESSAGE,
            default => $this->captchaError($request)
                // Limite comptée après le captcha (un essai refusé ne l'entame pas), par compte quand il existe : sur
                // mobile, l'adresse IP est partagée par de nombreux abonnés de l'opérateur.
                ?? self::limitError($this->submitLimiter->create(null !== $owner->userId ? 'u:'.$owner->userId : ($request->getClientIp() ?? 'unknown'))->consume(), 'Vous avez déjà envoyé plusieurs demandes'),
        };
        if (null !== $error) {
            return $this->page($request, $owner, RequestDraftEditor::STEP_RECAP, new DraftRejected($error, self::CONFIRM_MESSAGE === $error ? ['confirm' => 'Cochez cette case pour envoyer votre demande.'] : []), $request->request->all());
        }
        $broadcast = $request->request->has('broadcast') ? $request->request->getBoolean('broadcast') : null;
        if ($awaitingActivation || null === $owner->userId) {
            // RG-040 : la demande partira dès la validation de l'e-mail (SubmitDraftOnEmailVerified).
            $this->commands->dispatch(new RequestDraftSubmission($owner, $broadcast));

            return $this->redirectToRoute('request_step', ['step' => RequestDraftEditor::STEP_RECAP], Response::HTTP_SEE_OTHER);
        }
        $requestId = $this->ids->next();
        try {
            $this->commands->dispatch(new SubmitRequestDraft($owner->userId, $requestId, $this->ipAnonymizer->hash($request->getClientIp()), $broadcast));
        } catch (DraftRejected|RequestRuleViolation $e) {
            return $this->page($request, $owner, RequestDraftEditor::STEP_RECAP, new DraftRejected($e->getMessage()), null);
        }

        return $this->redirectToRoute('request_sent', ['id' => $requestId], Response::HTTP_SEE_OTHER);
    }

    /** Refus d'une limite d'envoi avec le délai réel (« dans 12 minutes ») plutôt qu'une heure forfaitaire. */
    private static function limitError(RateLimit $limit, string $reason): ?string
    {
        if ($limit->isAccepted()) {
            return null;
        }
        $minutes = max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time()) / 60));

        return \sprintf('%s : merci de réessayer dans %d minute%s.', $reason, $minutes, $minutes > 1 ? 's' : '');
    }

    private function captchaError(Request $request): ?string
    {
        try {
            return $this->humans->verify($request->request->getString(self::TURNSTILE_FIELD), $request->getClientIp(), self::CAPTCHA_ACTION)
                ? null
                : 'La vérification anti-robot a échoué. Merci de réessayer.';
        } catch (ExternalServiceUnavailable) {
            return 'Le service de vérification anti-robot est momentanément indisponible. Merci de réessayer dans quelques minutes.';
        }
    }

    /**
     * P11.6 (Figma 5:162) — compte créé dans le tunnel (A02 : CGU, mot de passe — ou aucun avec « Créer mon compte plus
     * tard », lien magique —, téléphone ; captcha, limite). Même issue
     * que l'adresse soit nouvelle ou déjà inscrite (anti-énumération) : l'identifiant réservé est noté sur le brouillon,
     * la demande partira à l'activation (E-11).
     */
    private function createAccount(Request $request, DraftOwner $owner, ?RequestDraftView $draft, bool $magic): void
    {
        $r = $request->request;
        $errors = [];
        $required = ['first_name' => 'Indiquez votre prénom.', 'last_name' => 'Indiquez votre nom.', 'email' => 'Indiquez votre adresse e-mail.', 'phone' => 'Indiquez votre téléphone mobile.'];
        if (!$magic) {
            $required['password'] = 'Choisissez un mot de passe, ou créez votre compte plus tard (lien magique).';
        }
        foreach ($required as $field => $message) {
            if ('' === trim($r->getString($field))) {
                $errors[$field] = $message;
            }
        }
        if (!$r->getBoolean('terms')) {
            $errors['terms'] = 'Acceptez les conditions d’utilisation pour créer votre compte.';
        }
        if ([] !== $errors) {
            throw new DraftRejected('Certaines informations sont manquantes.', $errors);
        }
        $captcha = $this->captchaError($request)
            ?? self::limitError($this->signupLimiter->create($request->getClientIp() ?? 'unknown')->consume(), 'Trop de tentatives d’inscription depuis votre connexion');
        if (null !== $captcha) {
            throw new DraftRejected($captcha);
        }
        $postalCode = $draft->address['postal_code'] ?? throw new DraftRejected('Indiquez d’abord le lieu de l’intervention.');
        $userId = $this->ids->next();
        try {
            $this->commands->dispatch(new CreateClientAccount($userId, trim($r->getString('email')), $magic ? null : $r->getString('password'), trim($r->getString('first_name')), trim($r->getString('last_name')), trim($r->getString('phone')), $postalCode, $r->getBoolean('newsletter'), $request->getClientIp(), $this->ipAnonymizer->hash($request->getClientIp())));
        } catch (AccountCreationRejected $e) {
            throw new DraftRejected($e->getMessage(), [\in_array($e->field, ['email', 'password', 'phone', 'terms'], true) ? $e->field : 'form' => $e->getMessage()]);
        }
        $this->commands->dispatch(new MarkDraftAccount($owner, $userId));
    }

    /** A02 : le téléphone, facultatif à l'inscription, est requis au premier dépôt ; il est porté par le compte. */
    private function savePhone(Request $request, DraftOwner $owner): void
    {
        if (null === $owner->userId || null !== $this->phone($owner->userId)) {
            return;
        }
        $phone = trim($request->request->getString('phone'));
        if ('' === $phone) {
            throw new DraftRejected('Indiquez votre téléphone mobile.', ['phone' => 'Votre numéro de mobile est requis pour votre première demande ; il n’est communiqué qu’au professionnel dont vous acceptez le devis.']);
        }
        try {
            $this->commands->dispatch(new ChangeUserPhone($owner->userId, $phone));
        } catch (InvalidValue) {
            throw new DraftRejected('Numéro de téléphone invalide.', ['phone' => 'Numéro de téléphone invalide (ex. 06 12 34 56 78).']);
        }
    }

    /** Sauvegarde automatique (toutes les 10 s, P11.1) : valeurs valides conservées, rien n'est exigé. */
    #[Route('/brouillon', name: 'request_autosave', methods: ['POST'], priority: 10)]
    public function autosave(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token')) || $this->currentUser->isArtisan()) {
            return new JsonResponse(['saved' => false], Response::HTTP_FORBIDDEN);
        }
        $owner = $this->owner($request);
        $draft = $this->draft($owner);
        $step = RequestValue::int($request->request, 'step');
        if ($step < 1 || $step > ($draft->step ?? RequestDraftEditor::STEP_NEED)) {
            return new JsonResponse(['saved' => false], Response::HTTP_CONFLICT);
        }
        // Le brouillon d'un nouveau visiteur naît de sa première saisie à l'étape 1.
        $this->save($owner, $draft ?? RequestDraftView::fromPayload($this->ids->next(), RequestDraftEditor::STEP_NEED, [], [], new \DateTimeImmutable()), $step, $request->request->all(), false);

        return $this->withCookie(new JsonResponse(['saved' => true]), $request);
    }

    /**
     * P11.4 — dépôt de photos ou de PDF (plusieurs fichiers à la fois), limité par IP. Avec JavaScript (Accept: JSON),
     * fichier par fichier : la réponse décrit les fichiers ajoutés (vignette, retrait) et les refus, sans rechargement.
     */
    #[Route('/fichiers', name: 'request_upload', methods: ['POST'], priority: 10)]
    public function upload(Request $request, #[Autowire(service: 'limiter.request_upload')] RateLimiterFactory $limiter): Response
    {
        $json = 'json' === $request->getPreferredFormat();
        // Au-delà de post_max_size, PHP vide toute la requête (jeton compris) : on le dit, plutôt qu'un refus de jeton.
        if (0 === $request->request->count() && 0 === $request->files->count() && (int) $request->headers->get('Content-Length') > 0) {
            return $this->uploadOutcome($request, [], [\sprintf('Fichier trop lourd : %d Mo maximum.', $this->maxUploadMb())], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if ($json && !$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            return $this->uploadOutcome($request, [], [self::EXPIRED_MESSAGE], Response::HTTP_FORBIDDEN);
        }
        $this->assertCsrf($request);
        $owner = $this->owner($request);
        $draft = $this->draft($owner);
        if (null === $draft) {
            return $this->uploadOutcome($request, [], [self::EXPIRED_MESSAGE], Response::HTTP_CONFLICT);
        }
        $files = $request->files->all('files');
        // « Remplacer » : un seul fichier, qui prend la place de celui-ci.
        $replaces = 1 === preg_match('/^'.self::UUID.'$/', $request->request->getString('replaces')) && 1 === \count($files) ? $request->request->getString('replaces') : null;
        $known = array_map(static fn (DraftAttachmentView $a): string => $a->fileId, $draft->attachments);
        $added = [];
        $errors = [];
        $unavailable = false;
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $name = mb_substr($file->getClientOriginalName(), 0, 60);
            if (!$file->isValid()) {
                $errors[] = \UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError()
                    ? \sprintf('« %s » : fichier trop lourd (%d Mo maximum).', $name, $this->maxUploadMb())
                    : \sprintf('« %s » : envoi interrompu, réessayez.', $name);
                continue;
            }
            if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $errors[] = \sprintf('« %s » : trop de fichiers envoyés depuis votre connexion, réessayez dans une heure.', $name);
                break;
            }
            try {
                $this->commands->dispatch(new AddDraftAttachment($owner, $draft->id, $file->getPathname(), $file->getClientOriginalName(), $replaces));
            } catch (DraftRejected $e) {
                $errors[] = \sprintf('« %s » : %s', $name, $e->getMessage());
            } catch (\Throwable $e) {
                // Stockage, base ou chiffrement indisponible : journalisé pour l'équipe, expliqué au visiteur, envoi arrêté.
                $this->logger->error('Étape 3 : enregistrement d’un fichier impossible.', ['exception' => $e]);
                $errors[] = \sprintf('« %s » : l’envoi de fichiers est momentanément indisponible (notre équipe est prévenue). Vous pouvez continuer votre demande sans photo.', $name);
                $unavailable = true;
                break;
            }
        }
        if ([] === $files) {
            $errors[] = 'Choisissez au moins un fichier.';
        }
        foreach ($this->draft($owner)->attachments ?? [] as $attachment) {
            if (!\in_array($attachment->fileId, $known, true)) {
                $added[] = $attachment;
            }
        }

        return $this->uploadOutcome($request, $added, $errors, match (true) {
            [] === $errors => Response::HTTP_OK,
            $unavailable => Response::HTTP_SERVICE_UNAVAILABLE,
            default => Response::HTTP_UNPROCESSABLE_ENTITY,
        });
    }

    /** État des fichiers du brouillon (analyse antivirus en cours, terminée ou refusée), interrogé par l'étape 3. */
    #[Route('/fichiers/etat', name: 'request_upload_status', methods: ['GET'], priority: 20)]
    public function uploadStatus(Request $request): JsonResponse
    {
        $draft = $this->draft($this->owner($request));

        return new JsonResponse(['files' => array_map($this->fileJson(...), $draft->attachments ?? [])], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/fichiers/{id}/supprimer', name: 'request_upload_delete', requirements: ['id' => self::UUID], methods: ['POST'], priority: 10)]
    public function deleteUpload(Request $request, string $id): Response
    {
        $json = 'json' === $request->getPreferredFormat();
        if ($json && !$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            return new JsonResponse(['removed' => false, 'error' => self::EXPIRED_MESSAGE], Response::HTTP_FORBIDDEN);
        }
        $this->assertCsrf($request);
        try {
            $this->commands->dispatch(new RemoveDraftAttachment($this->owner($request), $id));
        } catch (DraftRejected $e) {
            if ($json) {
                return new JsonResponse(['removed' => false, 'error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', $e->getMessage());

            return $this->toStep($request, RequestDraftEditor::STEP_PHOTOS);
        }
        if ($json) {
            return new JsonResponse(['removed' => true]);
        }
        $this->addFlash('success', 'Fichier retiré.');

        return $this->toStep($request, RequestDraftEditor::STEP_PHOTOS);
    }

    /**
     * Aperçu d'une pièce du brouillon, pour son seul propriétaire, une fois analysée (lecture journalisée) ; `?vignette=1` :
     * vignette légère (WebP) pour la liste, la photo d'origine pouvant peser plusieurs Mo.
     */
    #[Route('/fichiers/{id}', name: 'request_upload_view', requirements: ['id' => self::UUID], methods: ['GET'], priority: 10)]
    public function viewUpload(Request $request, string $id, FileReader $reader, ImageThumbnailer $thumbnails): Response
    {
        $owner = $this->owner($request);
        $draft = $this->draft($owner);
        $attachment = null;
        foreach ($draft->attachments ?? [] as $a) {
            $attachment = $a->fileId === $id ? $a : $attachment;
        }
        if (null === $attachment) {
            throw new NotFoundHttpException();
        }
        try {
            $file = $reader->available($id);
            $stream = null === $owner->userId
                ? $reader->openForActor($id, 'system', null, $request->getClientIp()) // visiteur sans compte : tracé par son IP
                : $reader->openForActor($id, 'user', $owner->userId, $request->getClientIp());
        } catch (StoredFileNotFound) {
            throw new NotFoundHttpException();
        }
        $headers = ['Content-Disposition' => 'inline', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($attachment->image && $request->query->getBoolean('vignette')) {
            try {
                return new Response($thumbnails->thumbnail($stream, self::THUMBNAIL_SIDE), Response::HTTP_OK, ['Content-Type' => ImageThumbnailer::MIME] + $headers);
            } catch (\RuntimeException) {
                throw new NotFoundHttpException(); // la vignette affiche alors l'icône du fichier
            } finally {
                fclose($stream);
            }
        }

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, Response::HTTP_OK, ['Content-Type' => $file->type->value] + $headers);
    }

    /**
     * Issue d'un envoi : JSON pour l'envoi avec progression (fichiers ajoutés et refus), sinon messages et retour à l'étape.
     *
     * @param list<DraftAttachmentView> $added
     * @param list<string>              $errors
     */
    private function uploadOutcome(Request $request, array $added, array $errors, int $status): Response
    {
        if ('json' === $request->getPreferredFormat()) {
            return $this->withCookie(new JsonResponse(['accepted' => \count($added), 'files' => array_map($this->fileJson(...), $added), 'errors' => $errors], $status), $request);
        }
        foreach ($errors as $error) {
            $this->addFlash('error', $error);
        }
        if ([] !== $added) {
            $this->addFlash('success', 1 === \count($added) ? 'Fichier ajouté : il sera visible après son analyse de sécurité.' : \sprintf('%d fichiers ajoutés : ils seront visibles après leur analyse de sécurité.', \count($added)));
        }

        return $this->toStep($request, RequestDraftEditor::STEP_PHOTOS);
    }

    /** @return array{id: string, name: string, status: string, image: bool, view: string, thumbnail: string, delete: string} */
    private function fileJson(DraftAttachmentView $file): array
    {
        $view = $this->generateUrl('request_upload_view', ['id' => $file->fileId]);

        return [
            'id' => $file->fileId,
            'name' => $file->name,
            'status' => $file->status,
            'image' => $file->image,
            'view' => $view,
            'thumbnail' => $view.'?vignette=1',
            'delete' => $this->generateUrl('request_upload_delete', ['id' => $file->fileId]),
        ];
    }

    /** @param array<array-key, mixed>|null $posted saisie refusée à réafficher */
    private function page(Request $request, DraftOwner $owner, int $step, ?DraftRejected $error, ?array $posted): Response
    {
        $draft = $this->draft($owner) ?? RequestDraftView::fromPayload($this->ids->next(), 1, [], [], new \DateTimeImmutable());
        $data = [
            'step' => $step,
            'steps' => self::STEPS,
            'draft' => $draft,
            'posted' => $posted,
            'error' => $error?->getMessage(),
            'errors' => $error->errors ?? [],
            'csrf_id' => self::CSRF,
            'target' => null === $draft->targetArtisanId ? null : $this->artisan($draft->targetArtisanId),
        ];
        $data += match ($step) {
            RequestDraftEditor::STEP_NEED => [
                'categories' => $this->jobsByCategory(),
                'project_types' => ProjectType::cases(),
                'proposed_job' => null === ($job = $this->job($draft->jobId)) || $job->searchable ? null : $job,
                'new_category' => self::NEW_CATEGORY,
            ],
            RequestDraftEditor::STEP_DETAILS => [
                'job' => $this->job($draft->jobId),
                'questionnaire' => $questionnaire = null === $draft->jobId ? null : $this->questionnaire($draft->jobId),
                'question_rows' => null === $questionnaire ? [] : self::questionRows($questionnaire->schema),
                'title_max' => RequestDetails::TITLE_MAX,
                'budget_ranges' => BudgetRange::cases(),
                'description_min' => RequestDetails::DESCRIPTION_MIN,
                'description_max' => RequestDetails::DESCRIPTION_MAX,
            ],
            RequestDraftEditor::STEP_PHOTOS => ['max_files' => $this->settings->int(SettingKey::RequestsMaxPhotos), 'max_mb' => $this->maxUploadMb()],
            RequestDraftEditor::STEP_PLACE => [
                'timings' => Timing::cases(), 'slots' => PreferredSlot::cases(), 'occupants' => OccupantStatus::cases(),
                'min_date' => new \DateTimeImmutable('today'), 'max_date' => new \DateTimeImmutable(\sprintf('today +%d months', RequestDraftEditor::DESIRED_DATE_MAX_MONTHS)),
            ],
            RequestDraftEditor::STEP_CONTACT => $this->contactData($owner, $request),
            default => $this->recapData($owner, $draft),
        };
        $template = 'request/step'.$step.'.html.twig';

        return $this->withCookie($this->render($template, $data, new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)), $request);
    }

    /** BO04.1 « Source » : page d'où vient le visiteur (même site uniquement ; rien n'est conservé de l'URL). */
    private function source(Request $request): RequestSource
    {
        $referer = (string) $request->headers->get('referer');
        if ('' === $referer || parse_url($referer, \PHP_URL_HOST) !== $request->getHost()) {
            return RequestSource::Other;
        }
        $path = (string) parse_url($referer, \PHP_URL_PATH);

        return match (true) {
            '/' === $path || str_starts_with($path, '/accueil') => RequestSource::Home,
            str_starts_with($path, '/recherche') || str_starts_with($path, '/nos-professionnels') => RequestSource::Search,
            str_starts_with($path, '/pro/') => RequestSource::Direct,
            str_starts_with($path, '/demande-de-devis') => RequestSource::Other,
            default => RequestSource::Seo, // pages catégorie, métier, ville (P03–P05)
        };
    }

    /** @return array<string, mixed> */
    private function contactData(DraftOwner $owner, Request $request): array
    {
        $contact = null === $owner->userId ? null : $this->queries->ask(new UserContact($owner->userId));

        return [
            'preferences' => ContactPreference::cases(),
            'contact' => $contact instanceof UserContactDetails ? $contact : null,
            'has_phone' => null !== $owner->userId && null !== $this->phone($owner->userId),
            'email_verified' => $this->currentUser->isEmailVerified(),
            'login_url' => $this->generateUrl('identity_login', ['redirect' => $request->getPathInfo()]),
            'password_min' => $this->settings->int(SettingKey::AuthPasswordMinLength),
        ];
    }

    /** @return array<string, mixed> */
    private function recapData(DraftOwner $owner, RequestDraftView $draft): array
    {
        $questionnaire = null === $draft->jobId ? null : $this->questionnaire($draft->jobId);

        return [
            'job' => $this->job($draft->jobId),
            'answers' => null === $questionnaire ? [] : $questionnaire->schema->describe($draft->answers),
            'project_type' => ProjectType::tryFrom($draft->projectType ?? ''),
            'budget' => BudgetRange::tryFrom($draft->budgetRange ?? ''),
            'timing' => Timing::tryFrom($draft->timing ?? ''),
            'slots' => array_values(array_filter(array_map(PreferredSlot::tryFrom(...), $draft->preferredSlots))),
            'occupant' => OccupantStatus::tryFrom($draft->occupantStatus ?? ''),
            'preference' => ContactPreference::tryFrom($draft->contactPreference ?? ''),
            'max_quotes' => $this->settings->int(SettingKey::QuotesMaxPerRequest),
            'signed_in' => null !== $owner->userId,
            'email_verified' => $this->currentUser->isEmailVerified(),
        ];
    }

    /**
     * Figma 5:57 : deux questions « demi-largeur » consécutives partagent une ligne (type de logement, étage).
     *
     * @return list<list<QuestionnaireField>>
     */
    private static function questionRows(QuestionnaireSchema $schema): array
    {
        $rows = [];
        $pending = null;
        foreach ($schema->fields as $field) {
            if ($field->half && null !== $pending) {
                $rows[] = [$pending, $field];
                $pending = null;
            } elseif ($field->half) {
                $pending = $field;
            } else {
                if (null !== $pending) {
                    $rows[] = [$pending];
                    $pending = null;
                }
                $rows[] = [$field];
            }
        }
        if (null !== $pending) {
            $rows[] = [$pending];
        }

        return $rows;
    }

    /** Taille maximale réellement acceptée : paramètre RG-061, borné par les limites PHP du serveur (upload_max_filesize, post_max_size). */
    private function maxUploadMb(): int
    {
        $server = intdiv((int) UploadedFile::getMaxFilesize(), 1024 * 1024);

        return max(1, min($this->settings->int(SettingKey::RequestsMaxFileMb), $server > 0 ? $server : \PHP_INT_MAX));
    }

    private function phone(string $userId): ?string
    {
        $phone = $this->queries->ask(new UserPhone($userId));

        return \is_string($phone) ? $phone : null;
    }

    /** @param array<array-key, mixed> $input */
    private function save(DraftOwner $owner, ?RequestDraftView $draft, int $step, array $input, bool $complete): void
    {
        if (null === $draft) {
            return;
        }
        try {
            $this->commands->dispatch(new SaveDraftStep($owner, $draft->id, $step, $input, $complete));
        } catch (DraftRejected) {
            // Sauvegarde partielle : rien d'exigé, une étape non encore accessible est simplement ignorée.
        }
    }

    /**
     * Propriétaire du brouillon : compte connecté, sinon jeton du cookie (créé à la première visite).
     */
    private function owner(Request $request): DraftOwner
    {
        $userId = $this->currentUser->id();
        if (null !== $userId) {
            // P11.6 : le brouillon commencé avant la connexion est rattaché au compte, puis le jeton est oublié.
            $token = $request->cookies->getString(self::COOKIE);
            if (1 === preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
                $this->commands->dispatch(new AdoptVisitorDraft(DraftOwner::visitor($token), $userId));
                $request->cookies->remove(self::COOKIE);
                $request->attributes->set(self::NEW_COOKIE, Cookie::create(self::COOKIE, '')->withExpires(1)->withPath('/demande-de-devis'));
            }

            return DraftOwner::user($userId);
        }
        $token = $request->cookies->getString(self::COOKIE);
        if (1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
            $request->attributes->set(self::NEW_COOKIE, Cookie::create(self::COOKIE, $token)
                ->withExpires(new \DateTimeImmutable(\sprintf('+%d days', $this->settings->int(SettingKey::RequestsDraftRetentionDays))))
                ->withPath('/demande-de-devis')
                ->withSecure($request->isSecure())
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX));
            $request->cookies->set(self::COOKIE, $token);
        }

        return DraftOwner::visitor($token);
    }

    private function withCookie(Response $response, Request $request): Response
    {
        $cookie = $request->attributes->get(self::NEW_COOKIE);
        if ($cookie instanceof Cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    private function toStep(Request $request, int $step): Response
    {
        return $this->withCookie($this->redirectToRoute('request_step', ['step' => $step], Response::HTTP_SEE_OTHER), $request);
    }

    /** Les demandes se déposent avec un compte client (P11 : visiteur ou client). */
    private function artisanBlocked(): ?Response
    {
        return $this->currentUser->isArtisan() ? $this->render('request/artisan_blocked.html.twig', [], new Response(status: Response::HTTP_FORBIDDEN)) : null;
    }

    private function draft(DraftOwner $owner): ?RequestDraftView
    {
        $draft = $this->queries->ask(new CurrentRequestDraft($owner));

        return $draft instanceof RequestDraftView ? $draft : null;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
    }

    /**
     * BO06 « Je ne trouve pas ma prestation » : sans prestation choisie, le métier saisi (dans une catégorie de la liste
     * ou une nouvelle) est proposé au référentiel ; la demande s'y rattache et sera publiée après validation.
     *
     * @param array<array-key, mixed> $input
     *
     * @return array<array-key, mixed>
     */
    private function withProposedJob(array $input, DraftOwner $owner): array
    {
        $name = trim(\is_string($input['proposal_job'] ?? null) ? $input['proposal_job'] : '');
        if ('' !== trim(\is_string($input['job_id'] ?? null) ? $input['job_id'] : '') || '' === $name) {
            return $input;
        }
        $category = \is_string($input['proposal_category'] ?? null) ? $input['proposal_category'] : '';
        $categoryName = trim(\is_string($input['proposal_category_name'] ?? null) ? $input['proposal_category_name'] : '');
        if ('' === $category || (self::NEW_CATEGORY === $category && '' === $categoryName)) {
            throw new DraftRejected('Certaines informations sont manquantes.', ['proposal_category' => self::NEW_CATEGORY === $category ? 'Indiquez le nom de la catégorie.' : 'Choisissez la catégorie la plus proche ou « Autre catégorie ».']);
        }
        $proposalId = $this->ids->next();
        try {
            $this->commands->dispatch(new ProposeJob($proposalId, $name, self::NEW_CATEGORY === $category ? null : $category, self::NEW_CATEGORY === $category ? $categoryName : null, $owner->userId));
        } catch (CatalogRuleViolation|InvalidValue $e) {
            throw new DraftRejected($e->getMessage(), ['proposal_job' => $e->getMessage()]);
        }
        $proposal = $this->queries->ask(new JobProposalOf($proposalId));

        return ['job_id' => $proposal instanceof JobProposalView ? $proposal->jobId : null] + $input;
    }

    /** @return array<string, list<JobIndexEntry>> */
    private function jobsByCategory(): array
    {
        $categories = [];
        $entries = $this->queries->ask(new JobIndexEntries());
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if ($entry instanceof JobIndexEntry && $entry->searchable) {
                $categories[$entry->categoryName][] = $entry;
            }
        }

        return $categories;
    }

    private function job(?string $jobId): ?JobIndexEntry
    {
        $entries = null === $jobId ? [] : $this->queries->ask(new JobIndexEntries([$jobId]));
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if ($entry instanceof JobIndexEntry) {
                return $entry;
            }
        }

        return null;
    }

    private function questionnaire(string $jobId): ?JobQuestionnaireView
    {
        $view = $this->queries->ask(new JobQuestionnaire($jobId));

        return $view instanceof JobQuestionnaireView ? $view : null;
    }

    private function artisan(string $profileId): ?PublicProfileView
    {
        $view = $this->queries->ask(new PublicArtisanProfile($profileId));

        return $view instanceof PublicProfileView ? $view : null;
    }
}
