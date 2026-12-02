<?php

declare(strict_types=1);

namespace App\ArtisanProfile\Application\EventHandler;

use App\ArtisanProfile\Application\Port\CoverageProjection;
use App\ArtisanProfile\Application\Port\SignupMailer;
use App\ArtisanProfile\Domain\Profile\ArtisanProfileRepository;
use App\Catalog\Application\Proposal\JobProposers;
use App\Catalog\Domain\Event\JobProposalDecided;
use App\Catalog\Domain\Job\JobId;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Bus\EventHandler;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Identity\UserContact;
use App\Shared\Application\Identity\UserContactDetails;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use App\Shared\Domain\Time\Clock;

/**
 * BO06 — métier proposé par un artisan à l'inscription : à la décision du back-office, le métier retenu (ajouté ou
 * existant) rejoint ses métiers (ArtisanProfile::addValidatedJob) et l'artisan est prévenu (E-92), motif compris en
 * cas de refus. Les propositions des clients sont traitées par le module Demandes.
 */
final readonly class ApplyJobProposalDecision implements EventHandler
{
    public function __construct(
        private ArtisanProfileRepository $profiles,
        private CoverageProjection $coverage,
        private QueryBus $queries,
        private SignupMailer $mailer,
        private SettingsProvider $settings,
        private EventBus $events,
        private Clock $clock,
    ) {
    }

    public function __invoke(JobProposalDecided $event): void
    {
        $proposers = $this->queries->ask(new JobProposers($event->proposedJobId));
        foreach (\is_array($proposers) ? $proposers : [] as $userId) {
            $profile = \is_string($userId) ? $this->profiles->findByUserId($userId) : null;
            if (null === $profile) {
                continue; // proposition d'un client
            }
            $added = null !== $event->finalJobId
                && $profile->addValidatedJob(new JobId($event->finalJobId), $this->settings->int(SettingKey::ProMaxJobs), $this->clock->now());
            if ($added) {
                $this->coverage->replaceJobs($profile->id()->value, $profile->jobAssignments());
                $this->events->publish(...$profile->releaseEvents());
            }
            $contact = $this->queries->ask(new UserContact($profile->userId()));
            if ($contact instanceof UserContactDetails) {
                $this->mailer->sendJobProposalDecision($contact->email, $contact->firstName, $event->proposedName, $event->finalJobName, $added, $event->note, $profile->userId());
            }
        }
    }
}
