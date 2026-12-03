<?php

declare(strict_types=1);

namespace App\Identity\Application\Admin;

use App\Identity\Application\Client\ChangeClientType;
use App\Identity\Application\Client\ChangeClientTypeHandler;
use App\Identity\Application\Client\ClientProfileRejected;
use App\Identity\Application\Client\UpdateClientProfile;
use App\Identity\Application\Client\UpdateClientProfileHandler;
use App\Identity\Application\EmailVerification\EmailTokenPurpose;
use App\Identity\Application\EmailVerification\EmailVerificationSender;
use App\Identity\Domain\User\IdentityRuleViolation;
use App\Identity\Domain\User\PersonName;
use App\Identity\Domain\User\UserId;
use App\Identity\Domain\User\UserRepository;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Application\Bus\CommandHandler;
use App\Shared\Application\Identity\AdminChangeUserEmail;
use App\Shared\Application\Identity\AdminUpdateUserIdentity;
use App\Shared\Domain\Audit\AuditRecord;
use App\Shared\Domain\Exception\InvalidValue;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Domain\Time\Clock;
use App\Shared\Domain\ValueObject\Email;
use App\Shared\Domain\ValueObject\PhoneNumber;

/**
 * Back-office : corrections des données d'un compte par un administrateur, avec les règles et les cas d'usage du
 * titulaire (UpdateClientProfile, ChangeClientType, lien de confirmation A06 pour l'adresse e-mail). Chaque correction
 * est journalisée (acteur administrateur, champs concernés, sans les valeurs).
 */
final readonly class AdminAccountEditHandler implements CommandHandler
{
    public function __construct(
        private UserRepository $users,
        private UpdateClientProfileHandler $updateProfile,
        private ChangeClientTypeHandler $changeType,
        private EmailVerificationSender $sender,
        private AuditTrail $audit,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    public function __invoke(AdminUpdateClient|AdminUpdateUserIdentity|AdminChangeUserEmail $command): void
    {
        match (true) {
            $command instanceof AdminUpdateClient => $this->client($command),
            $command instanceof AdminUpdateUserIdentity => $this->identity($command),
            default => $this->email($command),
        };
    }

    private function client(AdminUpdateClient $command): void
    {
        ($this->updateProfile)(new UpdateClientProfile($command->userId, $command->firstName, $command->lastName, $command->phone, $command->postalCode, $command->searchRadiusKm, $command->interests, $command->newsletter));
        ($this->changeType)(new ChangeClientType($command->userId, $command->business, $command->companyName, $command->siret));
        $this->record($command->adminId, 'identity.client_updated_by_admin', $command->userId, $command->ip, ['fields' => 'identite,telephone,localisation,preferences,type']);
    }

    private function identity(AdminUpdateUserIdentity $command): void
    {
        $user = $this->users->get(new UserId($command->userId));
        $now = $this->clock->now();
        try {
            $first = new PersonName($command->firstName);
            $last = new PersonName($command->lastName);
        } catch (IdentityRuleViolation) {
            throw new ClientProfileRejected('firstName', 'Prénom ou nom invalide.');
        }
        $user->rename($first, $last, $now);
        if (null !== $command->phone && '' !== trim($command->phone)) {
            $user->changePhone($this->phone($command->phone), $now); // vide : numéro inchangé (le compte artisan en exige un)
        }
        $this->record($command->adminId, 'identity.user_updated_by_admin', $command->userId, $command->ip, ['fields' => 'identite,telephone']);
    }

    private function email(AdminChangeUserEmail $command): void
    {
        $user = $this->users->get(new UserId($command->userId));
        try {
            $email = new Email($command->newEmail);
        } catch (InvalidValue) {
            throw new ClientProfileRejected('email', 'Adresse e-mail invalide.');
        }
        if ($email->equals($user->email())) {
            throw new ClientProfileRejected('email', 'C’est déjà l’adresse du compte.');
        }
        if (null !== $this->users->findByEmail($email)) {
            throw new ClientProfileRejected('email', 'Cette adresse est déjà utilisée par un autre compte.');
        }
        $this->sender->send($user, EmailTokenPurpose::EmailChange, $email, respectCooldown: false);
        $this->record($command->adminId, 'identity.email_change_requested_by_admin', $command->userId, $command->ip);
    }

    private function phone(string $value): PhoneNumber
    {
        try {
            return new PhoneNumber($value);
        } catch (InvalidValue) {
            throw new ClientProfileRejected('phone', 'Numéro de téléphone invalide.');
        }
    }

    /** @param array<string, scalar|null> $context */
    private function record(string $adminId, string $action, string $userId, ?string $ip, array $context = []): void
    {
        $this->audit->record(new AuditRecord(
            id: $this->ids->next(),
            occurredAt: $this->clock->now(),
            actorType: 'admin',
            actorId: $adminId,
            action: $action,
            subjectType: 'user',
            subjectId: $userId,
            ip: $ip,
            context: $context,
        ));
    }
}
