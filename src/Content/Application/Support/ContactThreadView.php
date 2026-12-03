<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Content\Application\Contact\ContactMessage;

final readonly class ContactThreadView
{
    /** @param list<array{admin: string, body: string, created_at: \DateTimeImmutable}> $replies */
    public function __construct(public ContactMessage $message, public string $status, public ?\DateTimeImmutable $statusChangedAt, public array $replies)
    {
    }
}
