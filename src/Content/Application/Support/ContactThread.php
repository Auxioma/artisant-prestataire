<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Shared\Application\Bus\Query;

/** Message de contact et réponses du support. Réponse : ContactThreadView ou null. */
final readonly class ContactThread implements Query
{
    public function __construct(public string $messageId)
    {
    }
}
