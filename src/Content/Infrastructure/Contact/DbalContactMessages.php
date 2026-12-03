<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Contact;

use App\Content\Application\Contact\ContactMessage;
use App\Content\Application\Port\ContactMessages;
use App\Content\Application\Support\ContactInboxPage;
use App\Content\Application\Support\ContactThreadView;
use App\Shared\Infrastructure\Persistence\DbalValue;
use Doctrine\DBAL\Connection;

final readonly class DbalContactMessages implements ContactMessages
{
    private const array STATUSES = ['new', 'answered', 'closed'];
    private const int MAX_PER_PAGE = 100;

    public function __construct(private Connection $connection)
    {
    }

    public function add(ContactMessage $m): void
    {
        $this->connection->insert('content.contact_message', [
            'id' => $m->id, 'reference' => $m->reference, 'reason' => $m->reason, 'name' => $m->name, 'email' => $m->email,
            'phone' => $m->phone, 'request_reference' => $m->requestReference, 'message' => $m->message,
            'attachment_file_id' => $m->attachmentFileId, 'user_id' => $m->userId, 'ip_hash' => $m->ipHash,
            'created_at' => $m->createdAt->format(\DATE_ATOM),
        ]);
    }

    public function find(string $id): ?ContactMessage
    {
        $r = self::isUuid($id) ? $this->connection->fetchAssociative('SELECT * FROM content.contact_message WHERE id = :id', ['id' => $id]) : false;

        return false === $r ? null : self::message($r);
    }

    public function inbox(?string $status, string $search, int $page, int $perPage): ContactInboxPage
    {
        $where = ['TRUE'];
        $params = [];
        if (\in_array($status, self::STATUSES, true)) {
            $where[] = 'm.status = :status';
            $params['status'] = $status;
        }
        $term = trim($search);
        if ('' !== $term) {
            $where[] = '(lower(m.name) LIKE :term OR lower(m.email) LIKE :term OR lower(m.reference) LIKE :term OR lower(coalesce(m.request_reference, \'\')) LIKE :term)';
            $params['term'] = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term)).'%';
        }
        $conditions = implode(' AND ', $where);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $page = max(1, $page);
        $total = DbalValue::int($this->connection->fetchOne('SELECT count(*) FROM content.contact_message m WHERE '.$conditions, $params));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.id, m.reference, m.reason, m.name, m.email, left(m.message, 160) AS excerpt, m.status, m.attachment_file_id IS NOT NULL AS attachment, m.created_at,
                    (SELECT count(*) FROM content.contact_reply r WHERE r.message_id = m.id) AS replies
             FROM content.contact_message m WHERE '.$conditions.'
             ORDER BY (m.status = \'new\') DESC, m.created_at DESC LIMIT :limit OFFSET :offset',
            $params + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage],
        );
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->connection->fetchAllAssociative('SELECT status, count(*) AS n FROM content.contact_message GROUP BY status') as $c) {
            $counts[DbalValue::string($c['status'])] = DbalValue::int($c['n']);
        }

        return new ContactInboxPage(array_map(static fn (array $r): array => [
            'id' => DbalValue::string($r['id']),
            'reference' => DbalValue::string($r['reference']),
            'reason' => DbalValue::string($r['reason']),
            'name' => DbalValue::string($r['name']),
            'email' => DbalValue::string($r['email']),
            'excerpt' => DbalValue::string($r['excerpt']),
            'status' => DbalValue::string($r['status']),
            'attachment' => true === $r['attachment'],
            'replies' => DbalValue::int($r['replies']),
            'created_at' => new \DateTimeImmutable(DbalValue::string($r['created_at'])),
        ], $rows), $total, $page, $perPage, $counts);
    }

    public function countNew(): int
    {
        return DbalValue::int($this->connection->fetchOne("SELECT count(*) FROM content.contact_message WHERE status = 'new'"));
    }

    public function thread(string $id): ?ContactThreadView
    {
        $r = self::isUuid($id) ? $this->connection->fetchAssociative('SELECT * FROM content.contact_message WHERE id = :id', ['id' => $id]) : false;
        if (false === $r) {
            return null;
        }
        $replies = array_map(static fn (array $x): array => [
            'admin' => DbalValue::string($x['admin_name']),
            'body' => DbalValue::string($x['body']),
            'created_at' => new \DateTimeImmutable(DbalValue::string($x['created_at'])),
        ], $this->connection->fetchAllAssociative('SELECT admin_name, body, created_at FROM content.contact_reply WHERE message_id = :id ORDER BY created_at', ['id' => $id]));

        return new ContactThreadView(self::message($r), DbalValue::string($r['status']), null === $r['status_changed_at'] ? null : new \DateTimeImmutable(DbalValue::string($r['status_changed_at'])), $replies);
    }

    public function addReply(string $messageId, string $replyId, string $adminId, string $adminName, string $body, \DateTimeImmutable $at): void
    {
        $this->connection->insert('content.contact_reply', [
            'id' => $replyId, 'message_id' => $messageId, 'admin_id' => $adminId, 'admin_name' => mb_substr($adminName, 0, 100),
            'body' => $body, 'created_at' => $at->format(\DATE_ATOM),
        ]);
    }

    public function changeStatus(string $id, string $status, \DateTimeImmutable $at): bool
    {
        if (!self::isUuid($id) || !\in_array($status, self::STATUSES, true)) {
            return false;
        }

        return 1 === $this->connection->executeStatement(
            'UPDATE content.contact_message SET status = :status, status_changed_at = :at WHERE id = :id AND status <> :status',
            ['id' => $id, 'status' => $status, 'at' => $at->format(\DATE_ATOM)],
        );
    }

    private static function isUuid(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
    }

    /** @param array<string, mixed> $r */
    private static function message(array $r): ContactMessage
    {
        return new ContactMessage(
            DbalValue::string($r['id']),
            DbalValue::string($r['reference']),
            DbalValue::string($r['reason']),
            DbalValue::string($r['name']),
            DbalValue::string($r['email']),
            DbalValue::nullableString($r['phone']),
            DbalValue::nullableString($r['request_reference']),
            DbalValue::string($r['message']),
            DbalValue::nullableString($r['attachment_file_id']),
            DbalValue::nullableString($r['user_id']),
            DbalValue::nullableString($r['ip_hash']),
            new \DateTimeImmutable(DbalValue::string($r['created_at'])),
        );
    }

    public function purgeBefore(\DateTimeImmutable $before): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $f): ?string => \is_string($f) ? $f : null,
            $this->connection->fetchFirstColumn('DELETE FROM content.contact_message WHERE created_at < :b RETURNING attachment_file_id', ['b' => $before->format(\DATE_ATOM)]),
        )));
    }
}
