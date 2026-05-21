<?php

namespace App\AlertMetrics;

use App\Models\Notification;
use App\Models\Subscriber;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Aggregates notification metrics per Subscriber for a given time window.
 */
class MetricsAggregator
{
    /**
     * Aggregate notification count and last activity timestamp for a Subscriber
     * within the given time window.
     *
     * @return array{count: int, last_notified_at: Carbon|null}
     */
    public function aggregate(Subscriber $subscriber, Carbon $from, Carbon $to): array
    {
        $notifications = Notification::withoutGlobalScopes()
            ->where('subscriber_id', $subscriber->id)
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->get();

        return [
            'count'           => $notifications->count(),
            'last_notified_at' => $notifications->first()?->created_at,
        ];
    }

    /**
     * Aggregate notification counts for multiple subscribers within a time window.
     *
     * @param  Collection<int, Subscriber>  $subscribers
     * @return Collection<int, array{subscriber_id: int, count: int, last_notified_at: Carbon|null}>
     */
    public function aggregateMany(Collection $subscribers, Carbon $from, Carbon $to): Collection
    {
        return $subscribers->map(function (Subscriber $subscriber) use ($from, $to) {
            $metrics = $this->aggregate($subscriber, $from, $to);
            return array_merge(['subscriber_id' => $subscriber->id], $metrics);
        });
    }
}
