<?php

declare(strict_types=1);

namespace App\Content\Application\Support;

use App\Content\Application\Contact\ContactRuleViolation;
use App\Content\Application\Port\ContactMailer;
use App\Content\Application\Port\ContactMessages;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Application\Bus\CommandHandler;
use App\Shared\Domain\Audit\AuditRecord;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Domain\Time\Clock;

/**
 * Back-office « Messages de contact » : réponse à l'expéditeur (e-mail E-93, message « répondu ») et changement de
 * statut (clôturé, rouvert). Journal d'audit sans donnée personnelle (identifiant et référence du message).
 */
final readonly class SupportInboxHandler implements CommandHandler
{
    private const int REPLY_MIN = 2;
    private const int REPLY_MAX = 5000;

    public function __construct(
        private ContactMessages $messages,
        private ContactMailer $mailer,
        private AuditTrail $audit,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    public function __invoke(ReplyToContactMessage|ChangeContactMessageStatus $command): void
    {
        $message = $this->messages->find($command->messageId) ?? throw new ContactRuleViolation('message', 'Message introuvable.');
        $now = $this->clock->now();
        if ($command instanceof ReplyToContactMessage) {
            $body = trim(str_replace("\r\n", "\n", $command->body));
            $length = mb_strlen($body);
            if ($length < self::REPLY_MIN || $length > self::REPLY_MAX) {
                throw new ContactRuleViolation('body', \sprintf('La réponse doit contenir de %d à %d caractères.', self::REPLY_MIN, self::REPLY_MAX));
            }
            $this->messages->addReply($message->id, $this->ids->next(), $command->adminId, $command->adminName, $body, $now);
            $this->messages->changeStatus($message->id, 'answered', $now);
            $this->mailer->reply($message, $body);
            $this->record($command->adminId, 'content.contact_replied', $message->id, $message->reference, $command->ip, $now);

            return;
        }
        if (!\in_array($command->status, ChangeContactMessageStatus::STATUSES, true)) {
            throw new ContactRuleViolation('status', 'Statut inconnu.');
        }
        if ($this->messages->changeStatus($message->id, $command->status, $now)) {
            $this->record($command->adminId, 'content.contact_status_changed', $message->id, $message->reference, $command->ip, $now, ['status' => $command->status]);
        }
    }

    /** @param array<string, scalar|null> $context */
    private function record(string $adminId, string $action, string $messageId, string $reference, ?string $ip, \DateTimeImmutable $now, array $context = []): void
    {
        $this->audit->record(new AuditRecord(
            id: $this->ids->next(),
            occurredAt: $now,
            actorType: 'admin',
            actorId: $adminId,
            action: $action,
            subjectType: 'contact_message',
            subjectId: $messageId,
            ip: $ip,
            context: ['reference' => $reference] + $context,
        ));
    }
}
