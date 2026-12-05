<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Login\RecordLogin;
use App\Identity\Application\Port\KnownDevices;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Security\IpAnonymizer;
use App\Shared\Domain\Audit\AuditRecord;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Domain\Time\Clock;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * E-05 autour du formulaire de connexion : échecs journalisés, appareil de connexion, audit. Aucune limite d'essais.
 */
final readonly class LoginSubscriber implements EventSubscriberInterface
{
    public const string DEVICE_COOKIE = KnownDevices::COOKIE;
    public const string SESSION_TRACK = 'identity.login_track';
    private const int DEVICE_COOKIE_DAYS = 400;

    public function __construct(
        private CommandBus $commands,
        private AuditTrail $audit,
        private IpAnonymizer $ipAnonymizer,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginFailureEvent::class => 'onLoginFailure',
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $badge = $event->getPassport()?->getBadge(UserBadge::class);
        $email = $badge instanceof UserBadge ? $badge->getUserIdentifier() : $request->request->getString('_username');
        $this->audit->record(new AuditRecord(
            id: $this->ids->next(),
            occurredAt: $this->clock->now(),
            actorType: 'system', // visiteur non authentifié : seule l'empreinte de l'adresse saisie est conservée
            actorId: null,
            action: 'security.login_failed',
            ip: $request->getClientIp(),
            context: ['email_hash' => hash('sha256', mb_strtolower(trim($email))), 'reason' => new \ReflectionClass($event->getException())->getShortName()],
        ));
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof SecurityUser || $event->getAuthenticator() instanceof ImpersonationAuthenticator) {
            return; // connexion assistée : ni appareil, ni dernière connexion (journalisée par le back-office)
        }
        $request = $event->getRequest();
        $rememberMe = $event->getAuthenticator() instanceof RememberMeAuthenticator;
        $device = $request->cookies->getString(self::DEVICE_COOKIE);
        $newCookie = 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $device);
        if ($newCookie) {
            $device = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }
        $this->commands->dispatch(new RecordLogin(
            userId: $user->id,
            deviceToken: $device,
            userAgent: $request->headers->get('User-Agent'),
            ip: $request->getClientIp(),
            ipHash: $this->ipAnonymizer->hash($request->getClientIp()),
            method: $rememberMe ? 'remember_me' : 'password',
        ));
        if (!$rememberMe) {
            $request->getSession()->set(self::SESSION_TRACK, 'password');
        }

        $response = $event->getResponse();
        if ($newCookie && null !== $response) {
            // Identifiant d'appareil aléatoire (aucune empreinte navigateur) : sert uniquement à l'alerte E-05.
            $response->headers->setCookie(Cookie::create(self::DEVICE_COOKIE, $device, $this->clock->now()->modify(\sprintf('+%d days', self::DEVICE_COOKIE_DAYS)), '/', null, null, true, false, Cookie::SAMESITE_LAX));
        }
    }
}
