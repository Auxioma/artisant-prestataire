<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

final readonly class ContactInboxPage
{
    /**
     * @param list<array{id: string, reference: string, reason: string, name: string, email: string, excerpt: string, status: string, attachment: bool, replies: int, created_at: \DateTimeImmutable}> $items
     * @param array<string, int>                                                                                                                                                                       $counts messages par statut (new, answered, closed)
     */
    public function __construct(public array $items, public int $total, public int $page, public int $perPage, public array $counts)
    {
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }
}
