<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Newsletter;

use App\Content\Application\Port\NewsletterMailer;
use App\Notification\Application\Notification;
use App\Notification\Application\Notifier;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class NotificationNewsletterMailer implements NewsletterMailer
{
    public function __construct(private Notifier $notifier, private UrlGeneratorInterface $urls)
    {
    }

    public function askConfirmation(string $email, string $token): void
    {
        $this->notifier->notify(new Notification('E-91', $email, null, [
            'lien' => $this->urls->generate('content_newsletter_confirm', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            'lien_desinscription' => $this->urls->generate('content_newsletter_unsubscribe', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));
    }
}
