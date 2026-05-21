<?php

namespace App\AlertMetrics;

use App\Models\Subscriber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Schedules digest delivery jobs for active Subscribers based on their
 * configured digest frequency.
 */
class DigestScheduler
{
    /**
     * Schedule digest delivery for a collection of active subscribers.
     *
     * In a production implementation this would dispatch a queued job per
     * subscriber. Here we log the scheduling action so the behaviour is
     * observable in tests without requiring a real queue driver.
     *
     * @param  Collection<int, Subscriber>  $subscribers
     * @param  string  $frequency  e.g. 'daily', 'weekly', 'hourly'
     */
    public function schedule(Collection $subscribers, string $frequency = 'daily'): void
    {
        $activeSubscribers = $subscribers->filter(fn (Subscriber $s) => $s->deleted_at === null);

        foreach ($activeSubscribers as $subscriber) {
            Log::info('Scheduling digest for subscriber', [
                'subscriber_uuid' => $subscriber->uuid,
                'frequency'       => $frequency,
            ]);

            // Dispatch a digest job (placeholder — real implementation would
            // dispatch a concrete DigestDeliveryJob here).
        }
    }

    /**
     * Schedule digests for all active subscribers in a project.
     *
     * @param  int     $projectId
     * @param  string  $frequency
     */
    public function scheduleForProject(int $projectId, string $frequency = 'daily'): void
    {
        $subscribers = Subscriber::withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->whereNull('deleted_at')
            ->get();

        $this->schedule($subscribers, $frequency);
    }
}
