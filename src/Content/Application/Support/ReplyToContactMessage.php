<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Shared\Application\Bus\Command;

/** Réponse du support à un message de contact : e-mail E-93 à l'expéditeur, message « répondu », journalisé. */
final readonly class ReplyToContactMessage implements Command
{
    public function __construct(public string $messageId, public string $adminId, public string $adminName, public string $body, public ?string $ip = null)
    {
    }
}
