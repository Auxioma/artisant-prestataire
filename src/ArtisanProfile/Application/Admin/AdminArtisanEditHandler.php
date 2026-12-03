<?php

declare(strict_types=1);

namespace App\ArtisanProfile\Application\Admin;

use App\ArtisanProfile\Application\Edit\PublicProfileEditor;
use App\ArtisanProfile\Application\Signup\ChooseJobs;
use App\ArtisanProfile\Application\Signup\ChooseJobsHandler;
use App\ArtisanProfile\Domain\Profile\ArtisanProfileId;
use App\ArtisanProfile\Domain\Profile\ArtisanProfileRepository;
use App\ArtisanProfile\Domain\Profile\ArtisanRuleViolation;
use App\ArtisanProfile\Domain\Profile\CompanyDetails;
use App\ArtisanProfile\Domain\Profile\VatStatus;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Application\Bus\CommandHandler;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Audit\AuditRecord;
use App\Shared\Domain\Identifier\IdGenerator;
use App\Shared\Domain\Time\Clock;

/**
 * Back-office : corrections du profil artisan par un administrateur. Les sections du profil passent par les cas
 * d'usage de l'artisan (PublicProfileEditor, ChooseJobsHandler) ; l'entreprise par
 * ArtisanProfile::correctCompany (SIRET inchangé). Journal : acteur administrateur et section, sans les valeurs.
 */
final readonly class AdminArtisanEditHandler implements CommandHandler
{
    public const array SECTIONS = ['presentation', 'services', 'availability', 'jobs'];

    public function __construct(
        private ArtisanProfileRepository $profiles,
        private PublicProfileEditor $editor,
        private ChooseJobsHandler $jobs,
        private EventBus $events,
        private AuditTrail $audit,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    public function __invoke(AdminCorrectCompany|AdminEditArtisan $command): void
    {
        if ($command instanceof AdminCorrectCompany) {
            $this->company($command);

            return;
        }
        if (!\in_array($command->section, self::SECTIONS, true)) {
            throw new ArtisanRuleViolation('Section inconnue.');
        }
        $change = $command->change;
        match (true) {
            $change instanceof ChooseJobs => ($this->jobs)($change),
            default => ($this->editor)($change),
        };
        $profile = $this->profiles->findByUserId($change->userId) ?? throw new ArtisanRuleViolation('Profil professionnel introuvable.');
        $this->record($command->adminId, $profile->id()->value, $command->section, $command->ip);
    }

    private function company(AdminCorrectCompany $command): void
    {
        $profile = $this->profiles->find(new ArtisanProfileId($command->profileId)) ?? throw new ArtisanRuleViolation('Profil professionnel introuvable.');
        $siret = $profile->siret() ?? throw new ArtisanRuleViolation('Entreprise non déclarée : l’artisan doit d’abord renseigner son SIRET.');
        $vatStatus = VatStatus::tryFrom($command->vatStatus) ?? throw new ArtisanRuleViolation('Régime de TVA inconnu.');
        $vatNumber = strtoupper((string) preg_replace('/[\s.\-]/', '', (string) $command->vatNumber));
        if ('' !== $vatNumber && 1 !== preg_match('/^[A-Z]{2}[0-9A-Z]{2,12}$/', $vatNumber)) {
            throw new ArtisanRuleViolation('Numéro de TVA intracommunautaire invalide (ex. : FR12345678901).');
        }
        $postal = self::clean($command->hqPostalCode);
        $profile->correctCompany(new CompanyDetails(
            $siret,
            $command->companyName,
            self::clean($command->tradeName),
            self::clean($command->legalForm),
            self::clean($command->ape),
            VatStatus::Franchise === $vatStatus || '' === $vatNumber ? null : $vatNumber,
            $vatStatus,
            self::clean($command->hqStreet),
            $postal,
            self::clean($command->hqCity),
            null,
            $profile->companyCreatedOn(),
            $profile->isSiretVerified(),
        ), $this->clock->now());
        $this->events->publish(...$profile->releaseEvents());
        $this->record($command->adminId, $profile->id()->value, 'company', $command->ip);
    }

    private static function clean(?string $value): ?string
    {
        $value = null === $value ? '' : trim($value);

        return '' === $value ? null : $value;
    }

    private function record(string $adminId, string $profileId, string $section, ?string $ip): void
    {
        $this->audit->record(new AuditRecord(
            id: $this->ids->next(),
            occurredAt: $this->clock->now(),
            actorType: 'admin',
            actorId: $adminId,
            action: 'artisan.profile_updated_by_admin',
            subjectType: 'artisan_profile',
            subjectId: $profileId,
            ip: $ip,
            context: ['section' => $section],
        ));
    }
}
