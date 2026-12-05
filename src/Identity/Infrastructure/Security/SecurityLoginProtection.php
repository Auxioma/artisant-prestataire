<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Port\LoginProtection;

final readonly class SecurityLoginProtection implements LoginProtection
{
    public function __construct(private TargetPathPolicy $targets)
    {
    }

    public function safeTargetPath(?string $requested): ?string
    {
        return $this->targets->sanitize($requested);
    }
}
