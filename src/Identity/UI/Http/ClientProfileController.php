<?php

declare(strict_types=1);

namespace App\Identity\UI\Http;

use App\Identity\Application\Client\ChangeClientAvatar;
use App\Identity\Application\Client\ChangeClientType;
use App\Identity\Application\Client\ClientProfilePage;
use App\Identity\Application\Client\ClientProfileRejected;
use App\Identity\Application\Client\ClientProfileView;
use App\Identity\Application\Client\UpdateClientProfile;
use App\Identity\Domain\Client\ClientInterest;
use App\Notification\Application\Preference\ChangeEmailPreferences;
use App\Notification\Application\Preference\EmailPreferences;
use App\Notification\Application\Preference\NotificationTopic;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Client\ClientActivity;
use App\Shared\Application\Client\ClientActivityCounts;
use App\Shared\Application\Security\CurrentUser;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use App\Shared\Application\Storage\FileReader;
use App\Shared\Application\Storage\StoredFileNotFound;
use App\Shared\Domain\Storage\FileStatus;
use App\Shared\UI\Http\RequestValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * C07 « Mon profil » (Figma 231:12840) : synthèse (photo, identité, coordonnées, type de compte), informations
 * personnelles, adresse et rayon de recherche, domaines d'intérêt et notifications e-mail, complétude, badges, activité.
 */
#[Route('/espace-client/profil')]
final class ClientProfileController extends AbstractController
{
    private const string CSRF = 'client_profile';
    /** Badge « Fidèle TrouveMoi » : nombre de devis acceptés. */
    private const int LOYAL_ACCEPTED_QUOTES = 3;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly CommandBus $commands,
        private readonly CurrentUser $user,
        private readonly SettingsProvider $settings,
    ) {
    }

    #[Route('', name: 'client_profile', methods: ['GET', 'POST'])]
    public function index(Request $request, FileReader $files): Response
    {
        $userId = $this->userId();
        $profile = $this->profile($userId);
        $errors = [];
        $submitted = null;
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request);
            $submitted = $request->request->all();
            $radius = $request->request->getString('searchRadiusKm');
            /** @var list<string> $interests */
            $interests = array_values(array_filter($request->request->all('interests'), \is_string(...)));
            $notifications = $request->request->all('notifications');
            try {
                $this->commands->dispatch(new UpdateClientProfile(
                    $userId,
                    $request->request->getString('firstName'),
                    $request->request->getString('lastName'),
                    $request->request->getString('phone'),
                    $request->request->getString('postalCode'),
                    '' === $radius ? null : (int) $radius,
                    $interests,
                    $request->request->getBoolean('newsletter'),
                ));
                $topics = [];
                foreach (NotificationTopic::profileTopics() as $topic) {
                    $topics[$topic->value] = isset($notifications[$topic->value]);
                }
                $this->commands->dispatch(new ChangeEmailPreferences($userId, $topics));
                $this->addFlash('success', 'Vos modifications sont enregistrées.');

                return $this->redirectToRoute('client_profile', [], Response::HTTP_SEE_OTHER);
            } catch (ClientProfileRejected $e) {
                $errors[$e->field] = $e->getMessage();
            }
        }

        $activity = $this->queries->ask(new ClientActivity($userId));
        \assert($activity instanceof ClientActivityCounts);
        $emailPreferences = $this->queries->ask(new EmailPreferences($userId));
        $avatarState = self::avatarState($files, $profile->avatarFileId);
        $avatarReady = 'ready' === $avatarState;
        $radii = $this->settings->intList(SettingKey::SearchRadiusOptions);
        $completion = [
            'Informations personnelles' => null !== $profile->phone,
            'Adresse et zone' => null !== $profile->searchRadiusKm,
            'Préférences' => [] !== $profile->interests,
        ];

        return $this->render('client/profile/index.html.twig', [
            'profile' => $profile,
            'submitted' => $submitted,
            'errors' => $errors,
            'interests' => ClientInterest::cases(),
            'topics' => NotificationTopic::profileTopics(),
            'email_preferences' => $emailPreferences,
            'activity' => $activity,
            'badges' => [
                ['label' => 'Membre vérifié', 'icon' => 'check', 'earned' => $profile->emailVerified && null !== $profile->phone, 'tone' => 'green', 'hint' => 'Adresse e-mail validée et téléphone renseigné'],
                ['label' => 'Client actif', 'icon' => 'calCheck', 'earned' => $activity->requests > 0, 'tone' => 'blue', 'hint' => 'Au moins une demande déposée'],
                ['label' => 'Fidèle TrouveMoi', 'icon' => 'handshake', 'earned' => $activity->acceptedQuotes >= self::LOYAL_ACCEPTED_QUOTES, 'tone' => 'orange', 'hint' => self::LOYAL_ACCEPTED_QUOTES.' devis acceptés'],
            ],
            'completion' => $completion,
            'completion_percent' => (int) round(100 * \count(array_filter($completion)) / \count($completion)),
            'avatar_ready' => $avatarReady,
            'avatar_state' => $avatarState,
            'avatar_max_bytes' => self::uploadLimit(),
            'radius_min' => [] === $radii ? 1 : min($radii),
            'radius_max' => [] === $radii ? 100 : max($radii),
            'radius_default' => $this->settings->int(SettingKey::SearchDefaultRadiusKm),
            'csrf_id' => self::CSRF,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Nouvelle photo ou retrait. Depuis la page (JavaScript) : réponse JSON, sans rechargement — aperçu immédiat puis
     * suivi de l'analyse antivirus (client_profile_avatar_state). Sans JavaScript : redirection et message.
     */
    #[Route('/photo', name: 'client_profile_avatar', methods: ['POST'])]
    public function changeAvatar(Request $request, FileReader $files): Response
    {
        $json = \in_array('application/json', $request->getAcceptableContentTypes(), true);
        // Corps supérieur à post_max_size : PHP vide le formulaire (jeton compris) ; le dire plutôt qu'un refus CSRF.
        if (0 === $request->request->count() && 0 === $request->files->count() && RequestValue::int($request->server, 'CONTENT_LENGTH') > 0) {
            return $this->avatarResult($json, false, self::tooLarge());
        }
        $this->assertCsrf($request);
        $file = $request->files->get('avatar');
        $remove = $request->request->getBoolean('remove');
        if (!$remove && !$file instanceof UploadedFile) {
            return $this->avatarResult($json, false, 'Choisissez une photo.');
        }
        if (!$remove && $file instanceof UploadedFile && !$file->isValid()) {
            return $this->avatarResult($json, false, \in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? self::tooLarge() : 'L’envoi de la photo a échoué : réessayez.');
        }
        try {
            $this->commands->dispatch(new ChangeClientAvatar($this->userId(), $remove || !$file instanceof UploadedFile ? null : $file->getPathname(), $file instanceof UploadedFile ? $file->getClientOriginalName() : null));
        } catch (ClientProfileRejected $e) {
            return $this->avatarResult($json, false, $e->getMessage());
        }
        $state = self::avatarState($files, $this->profile($this->userId())->avatarFileId);

        return $this->avatarResult($json, true, $remove ? 'Votre photo est retirée.' : ('ready' === $state ? 'Votre photo est à jour.' : 'Photo reçue : vérification antivirus en cours, elle s’affiche dans un instant.'), $state);
    }

    /** Suivi de l'analyse antivirus de la photo (interrogé par la page après l'envoi). */
    #[Route('/photo/etat', name: 'client_profile_avatar_state', methods: ['GET'])]
    public function avatarStatus(FileReader $files): JsonResponse
    {
        return new JsonResponse(['state' => self::avatarState($files, $this->profile($this->userId())->avatarFileId)], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function avatarResult(bool $json, bool $ok, string $message, ?string $state = null): Response
    {
        if ($json) {
            return new JsonResponse(['ok' => $ok, 'message' => $message, 'state' => $state], $ok ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY, ['Cache-Control' => 'no-store']);
        }
        $this->addFlash($ok ? 'success' : 'error', $message);

        return $this->redirectToRoute('client_profile', [], Response::HTTP_SEE_OTHER);
    }

    /** ready (affichable) · pending (analyse en cours) · rejected (refusée par l'antivirus) · null (aucune photo). */
    private static function avatarState(FileReader $files, ?string $fileId): ?string
    {
        return match (null === $fileId ? null : $files->status($fileId)) {
            FileStatus::Available => 'ready',
            FileStatus::Quarantined => 'pending',
            FileStatus::Rejected => 'rejected',
            default => null,
        };
    }

    /** Taille maximale acceptée par PHP pour un fichier (upload_max_filesize et post_max_size), en octets. */
    private static function uploadLimit(): int
    {
        $bytes = static function (string $ini): int {
            $value = trim((string) \ini_get($ini));
            $number = (int) $value;

            return match (strtolower(substr($value, -1))) {
                'g' => $number * 1024 ** 3,
                'm' => $number * 1024 ** 2,
                'k' => $number * 1024,
                default => $number,
            };
        };
        $limits = array_filter([$bytes('upload_max_filesize'), $bytes('post_max_size')], static fn (int $b): bool => $b > 0);

        return [] === $limits ? 0 : min($limits);
    }

    private static function tooLarge(): string
    {
        $limit = self::uploadLimit();

        return 'Photo trop lourde'.($limit > 0 ? \sprintf(' (%d Mo au plus)', max(1, intdiv($limit, 1024 ** 2))) : '').' : choisissez une image plus légère.';
    }

    /** Photo du titulaire, servie une fois l'analyse antivirus passée. */
    #[Route('/photo', name: 'client_profile_avatar_show', methods: ['GET'])]
    public function avatar(Request $request, FileReader $files): StreamedResponse
    {
        $userId = $this->userId();
        $fileId = $this->profile($userId)->avatarFileId ?? throw new NotFoundHttpException();
        try {
            $file = $files->available($fileId);
            $stream = $files->openForActor($file->id, 'user', $userId, $request->getClientIp());
        } catch (StoredFileNotFound) {
            throw new NotFoundHttpException();
        }

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, Response::HTTP_OK, [
            'Content-Type' => $file->type->value,
            'Content-Length' => (string) $file->size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    #[Route('/type', name: 'client_profile_type', methods: ['POST'])]
    public function changeType(Request $request): Response
    {
        $this->assertCsrf($request);
        $business = 'professionnel' === $request->request->getString('type');
        try {
            $this->commands->dispatch(new ChangeClientType($this->userId(), $business, $request->request->getString('companyName'), $request->request->getString('siret')));
            $this->addFlash('success', $business ? 'Votre compte est désormais un compte professionnel.' : 'Votre compte est désormais un compte particulier.');
        } catch (ClientProfileRejected $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('client_profile', [], Response::HTTP_SEE_OTHER);
    }

    private function profile(string $userId): ClientProfileView
    {
        $profile = $this->queries->ask(new ClientProfilePage($userId));
        if (!$profile instanceof ClientProfileView) {
            throw new NotFoundHttpException();
        }

        return $profile;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException();
        }
    }

    private function userId(): string
    {
        return $this->user->id() ?? throw new AccessDeniedHttpException();
    }
}
