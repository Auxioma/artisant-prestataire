<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Review\ReviewWindow;
use App\Shared\Application\Bus\QueryHandler;
use App\Shared\Application\Review\ClientReviewStatus;
use App\Shared\Application\Review\ClientReviewStatusView;
use App\Shared\Application\Settings\SettingKey;
use App\Shared\Application\Settings\SettingsProvider;
use App\Shared\Domain\Time\Clock;

/** Mêmes règles que « Mes avis » (fenêtre ReviewWindow, réglage reviews.window_days) pour une seule demande. */
final readonly class ClientReviewStatusHandler implements QueryHandler
{
    public function __construct(private ReviewReader $reader, private SettingsProvider $settings, private Clock $clock)
    {
    }

    public function __invoke(ClientReviewStatus $query): ?ClientReviewStatusView
    {
        foreach ($this->reader->ofClient($query->clientUserId) as $review) {
            if ($review->requestId === $query->requestId) {
                return new ClientReviewStatusView('given', reviewId: $review->id);
            }
        }
        foreach ($this->reader->reviewable($query->clientUserId) as $r) {
            if ($r['request_id'] !== $query->requestId) {
                continue;
            }
            [$opens, $closes] = ReviewWindow::of($r['accepted_at'], $r['service_at'], $this->settings->int(SettingKey::ReviewsWindowDays));
            $now = $this->clock->now();

            return new ClientReviewStatusView($now < $opens ? 'upcoming' : ($now > $closes ? 'closed' : 'open'), $opens, $closes);
        }

        return null;
    }
}
