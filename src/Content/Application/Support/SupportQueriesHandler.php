<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Content\Application\Port\ContactMessages;
use App\Shared\Application\Admin\PendingContactMessages;
use App\Shared\Application\Bus\QueryHandler;

final readonly class SupportQueriesHandler implements QueryHandler
{
    public function __construct(private ContactMessages $messages)
    {
    }

    public function __invoke(ContactInbox|ContactThread|PendingContactMessages $query): ContactInboxPage|ContactThreadView|int|null
    {
        return match (true) {
            $query instanceof ContactInbox => $this->messages->inbox($query->status, $query->search, $query->page, $query->perPage),
            $query instanceof ContactThread => $this->messages->thread($query->messageId),
            default => $this->messages->countNew(),
        };
    }
}
