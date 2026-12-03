<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

use App\Content\Application\Contact\ContactMessage;
use App\Content\Application\Support\ContactInboxPage;
use App\Content\Application\Support\ContactThreadView;

/** Messages reçus par le formulaire de contact (traitement par le support ; tickets BO16 en V2). */
interface ContactMessages
{
    public function add(ContactMessage $message): void;

    public function find(string $id): ?ContactMessage;

    /** Back-office : liste filtrée et paginée, avec le nombre de messages par statut. */
    public function inbox(?string $status, string $search, int $page, int $perPage): ContactInboxPage;

    /** Messages reçus non traités (statut « nouveau ») : pastille du menu. */
    public function countNew(): int;

    public function thread(string $id): ?ContactThreadView;

    public function addReply(string $messageId, string $replyId, string $adminId, string $adminName, string $body, \DateTimeImmutable $at): void;

    /** @return bool false si le message est introuvable ou déjà dans ce statut */
    public function changeStatus(string $id, string $status, \DateTimeImmutable $at): bool;

    /**
     * CDC §11 (« prospects : 3 ans après le dernier contact ») — messages reçus avant `$before` supprimés.
     *
     * @return list<string> pièces jointes à détruire
     */
    public function purgeBefore(\DateTimeImmutable $before): array;
}
