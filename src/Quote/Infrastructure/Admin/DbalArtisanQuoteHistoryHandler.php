<?php

declare(strict_types=1);

namespace App\Quote\Infrastructure\Admin;

use App\Quote\Domain\Quote\QuoteStatus;
use App\Shared\Application\Admin\ArtisanQuoteHistory;
use App\Shared\Application\Bus\QueryHandler;
use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;

/** Fiche artisan du back-office : devis de l'artisan (version en cours : objet et montant TTC). */
final readonly class DbalArtisanQuoteHistoryHandler implements QueryHandler
{
    private const int MAX = 50;

    public function __construct(private Connection $connection)
    {
    }

    /** @return array{total: int, items: list<array{id: string, number: ?string, request_id: string, subject: string, status: string, status_label: string, ttc: int, sent_at: ?\DateTimeImmutable}>} */
    public function __invoke(ArtisanQuoteHistory $query): array
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $query->artisanProfileId)) {
            return ['total' => 0, 'items' => []];
        }
        $total = DbalValue::int($this->connection->fetchOne('SELECT count(*) FROM quote.quote WHERE artisan_id = :id', ['id' => $query->artisanProfileId]));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT q.id, q.number, q.request_id, q.status, q.sent_at, v.subject, v.total_ttc_cents
               FROM quote.quote q JOIN quote.quote_version v ON v.quote_id = q.id AND v.version = q.current_version
              WHERE q.artisan_id = :id ORDER BY coalesce(q.sent_at, q.updated_at) DESC LIMIT :limit',
            ['id' => $query->artisanProfileId, 'limit' => max(1, min($query->limit, self::MAX))],
        );

        return ['total' => $total, 'items' => array_map(static function (array $r): array {
            $status = DbalValue::string($r['status']);

            return [
                'id' => DbalValue::string($r['id']),
                'number' => DbalValue::nullableString($r['number']),
                'request_id' => DbalValue::string($r['request_id']),
                'subject' => DbalValue::string($r['subject']),
                'status' => $status,
                'status_label' => QuoteStatus::tryFrom($status)?->label() ?? $status,
                'ttc' => DbalValue::int($r['total_ttc_cents']),
                'sent_at' => null === $r['sent_at'] ? null : new \DateTimeImmutable(DbalValue::string($r['sent_at'])),
            ];
        }, $rows)];
    }
}
