<?php

declare(strict_types=1);

namespace App\QuoteRequest\Infrastructure\Admin;

use App\QuoteRequest\Domain\Request\RequestStatus;
use App\Shared\Application\Admin\ClientRequestHistory;
use App\Shared\Application\Bus\QueryHandler;
use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;

/** Fiche client du back-office : demandes du client (brouillons exclus), avec le nombre de devis reçus. */
final readonly class DbalClientRequestHistoryHandler implements QueryHandler
{
    private const int MAX = 50;

    public function __construct(private Connection $connection)
    {
    }

    /** @return array{total: int, items: list<array{id: string, number: string, title: string, status: string, status_label: string, quotes: int, created_at: \DateTimeImmutable}>} */
    public function __invoke(ClientRequestHistory $query): array
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $query->userId)) {
            return ['total' => 0, 'items' => []];
        }
        $where = "client_id = :id AND status <> 'draft'";
        $total = DbalValue::int($this->connection->fetchOne('SELECT count(*) FROM request.quote_request WHERE '.$where, ['id' => $query->userId]));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, number, coalesce(title, number) AS title, status, received_quotes_count, coalesce(submitted_at, updated_at) AS created_at
               FROM request.quote_request WHERE '.$where.' ORDER BY coalesce(submitted_at, updated_at) DESC LIMIT :limit',
            ['id' => $query->userId, 'limit' => max(1, min($query->limit, self::MAX))],
        );

        return ['total' => $total, 'items' => array_map(static function (array $r): array {
            $status = DbalValue::string($r['status']);

            return [
                'id' => DbalValue::string($r['id']),
                'number' => DbalValue::string($r['number']),
                'title' => DbalValue::string($r['title']),
                'status' => $status,
                'status_label' => RequestStatus::tryFrom($status)?->label() ?? $status,
                'quotes' => DbalValue::int($r['received_quotes_count']),
                'created_at' => new \DateTimeImmutable(DbalValue::string($r['created_at'])),
            ];
        }, $rows)];
    }
}
