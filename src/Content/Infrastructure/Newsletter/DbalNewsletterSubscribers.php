<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Newsletter;

use App\Content\Application\Port\NewsletterSubscribers;
use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;

final readonly class DbalNewsletterSubscribers implements NewsletterSubscribers
{
    public function __construct(private Connection $connection)
    {
    }

    public function subscribe(string $id, string $email, string $token, string $source, ?string $ipHash, \DateTimeImmutable $at): ?string
    {
        // Réinscription après désinscription : nouvelle confirmation ; inscription non confirmée : même lien renvoyé.
        $row = $this->connection->fetchAssociative(
            'INSERT INTO content.newsletter_subscriber (id, email, token, source, ip_hash, subscribed_at)
             VALUES (:id, :email, :token, :source, :ip, :at)
             ON CONFLICT (lower(email)) DO UPDATE SET unsubscribed_at = NULL,
                 confirmed_at = CASE WHEN content.newsletter_subscriber.unsubscribed_at IS NULL THEN content.newsletter_subscriber.confirmed_at END,
                 subscribed_at = EXCLUDED.subscribed_at, source = EXCLUDED.source, ip_hash = EXCLUDED.ip_hash
             WHERE content.newsletter_subscriber.unsubscribed_at IS NOT NULL OR content.newsletter_subscriber.confirmed_at IS NULL
             RETURNING token',
            ['id' => $id, 'email' => $email, 'token' => $token, 'source' => $source, 'ip' => $ipHash, 'at' => $at->format(\DATE_ATOM)],
        );

        return false === $row ? null : DbalValue::string($row['token']);
    }

    public function confirm(string $token, \DateTimeImmutable $at): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE content.newsletter_subscriber SET confirmed_at = coalesce(confirmed_at, :at) WHERE token = :token AND unsubscribed_at IS NULL',
            ['token' => $token, 'at' => $at->format(\DATE_ATOM)],
        );
    }

    public function unsubscribe(string $token, \DateTimeImmutable $at): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE content.newsletter_subscriber SET unsubscribed_at = coalesce(unsubscribed_at, :at) WHERE token = :token',
            ['token' => $token, 'at' => $at->format(\DATE_ATOM)],
        );
    }
}
