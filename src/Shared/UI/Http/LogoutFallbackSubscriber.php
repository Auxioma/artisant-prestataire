<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Twig\Environment;

/**
 * Déconnexion refusée faute de jeton (ancien lien GET, favori, page périmée) : jamais d'erreur 403 « Invalid CSRF
 * token ». Déjà déconnecté → page d'arrivée ; encore connecté → confirmation en un clic (formulaire POST).
 * Passe avant l'ExceptionListener du pare-feu (priorité 1).
 */
final readonly class LogoutFallbackSubscriber implements EventSubscriberInterface
{
    public function __construct(private Security $security, private UrlGeneratorInterface $urls, private Environment $twig)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 2]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        while (!$e instanceof LogoutException && null !== $e->getPrevious()) {
            $e = $e->getPrevious();
        }
        if (!$e instanceof LogoutException) {
            return;
        }
        $admin = str_starts_with($event->getRequest()->getPathInfo(), '/admin');
        if (null === $this->security->getUser()) {
            $event->setResponse(new RedirectResponse($this->urls->generate($admin ? 'admin_login' : 'public_home'), Response::HTTP_SEE_OTHER));

            return;
        }
        $response = new Response($this->twig->render($admin ? 'admin/security/logout_confirm.html.twig' : 'security/logout_confirm.html.twig'));
        $response->headers->set('Cache-Control', 'no-store');
        $event->allowCustomResponseCode(); // page de confirmation en 200, pas le code de l'exception
        $event->setResponse($response);
    }
}
