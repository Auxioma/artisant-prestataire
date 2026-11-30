<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

interface NewsletterMailer
{
    /** E-91 — lien de confirmation de l'inscription (double opt-in). */
    public function askConfirmation(string $email, string $token): void;
}
