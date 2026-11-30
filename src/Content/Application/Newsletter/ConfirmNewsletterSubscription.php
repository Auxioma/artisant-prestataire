<?php

declare(strict_types=1);

namespace App\Content\Application\Newsletter;

use App\Shared\Application\Bus\Command;

/** Double opt-in : confirmation par le lien personnel de l'e-mail E-91. */
final readonly class ConfirmNewsletterSubscription implements Command
{
    public function __construct(public string $token)
    {
    }
}
