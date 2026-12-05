<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

/** A04 vu de la page de connexion : page de retour admise ? */
interface LoginProtection
{
    /** Chemin interne admis pour le retour après connexion (liste blanche), null sinon. */
    public function safeTargetPath(?string $requested): ?string;
}
