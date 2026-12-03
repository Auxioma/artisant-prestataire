<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Shared\Application\Bus\Command;

/** Clôturer un message de contact traité, ou le rouvrir (statut « nouveau »). Journalisé. */
final readonly class ChangeContactMessageStatus implements Command
{
    public const array STATUSES = ['new', 'answered', 'closed'];

    public function __construct(public string $messageId, public string $status, public string $adminId, public ?string $ip = null)
    {
    }
}
