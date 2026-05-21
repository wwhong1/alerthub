<?php

namespace App\AlertMetrics;

use App\Models\Notification;
use App\Models\Subscriber;
use Carbon\Carbon;

/**
 * Computes an engagement score for each Subscriber based on the ratio of
 * acknowledged (sent) Notifications to total Notifications within a
 * configurable rolling window.
 */
class EngagementScorer
{
    /**
     * Compute the engagement score for a Subscriber within the given window.
     *
     * Score = acknowledged_count / total_count (0.0 – 1.0).
     * Returns 0.0 if there are no notifications in the window.
     *
     * @param  Subscriber  $subscriber
     * @param  Carbon      $from        Start of the rolling window
     * @param  Carbon      $to          End of the rolling window (defaults to now)
     * @return float  Score between 0.0 and 1.0
     */
    public function score(Subscriber $subscriber, Carbon $from, ?Carbon $to = null): float
    {
        $to ??= now();

        $notifications = Notification::withoutGlobalScopes()
            ->where('subscriber_id', $subscriber->id)
            ->whereBetween('created_at', [$from, $to])
            ->get();

        $total = $notifications->count();

        if ($total === 0) {
            return 0.0;
        }

        // "Acknowledged" means the notification was successfully sent
        $acknowledged = $notifications->where('status', 'sent')->count();

        return round($acknowledged / $total, 4);
    }

    /**
     * Compute engagement scores for multiple subscribers within the same window.
     *
     * @param  iterable<Subscriber>  $subscribers
     * @param  Carbon                $from
     * @param  Carbon|null           $to
     * @return array<string, float>  Keyed by subscriber UUID
     */
    public function scoreMany(iterable $subscribers, Carbon $from, ?Carbon $to = null): array
    {
        $scores = [];

        foreach ($subscribers as $subscriber) {
            $scores[$subscriber->uuid] = $this->score($subscriber, $from, $to);
        }

        return $scores;
    }
}
