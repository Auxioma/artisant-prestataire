<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

/** Inscrits à la newsletter : une ligne par adresse (insensible à la casse), réactivée si l'adresse se réinscrit. */
interface NewsletterSubscribers
{
    /**
     * Inscrit l'adresse (à confirmer), ou la réactive si elle s'était désinscrite ; sans effet si elle est déjà inscrite
     * et confirmée.
     *
     * @return string|null lien personnel à envoyer pour confirmer, null si l'adresse est déjà confirmée
     */
    public function subscribe(string $id, string $email, string $token, string $source, ?string $ipHash, \DateTimeImmutable $at): ?string;

    /** @return bool false si le lien est inconnu ou l'inscription retirée */
    public function confirm(string $token, \DateTimeImmutable $at): bool;

    /** @return bool false si le lien est inconnu */
    public function unsubscribe(string $token, \DateTimeImmutable $at): bool;
}
