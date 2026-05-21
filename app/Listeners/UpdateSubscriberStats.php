<?php

namespace App\Listeners;

use App\Events\NotificationCreated;
use App\Models\Subscriber;

class UpdateSubscriberStats
{
    /**
     * Handle the NotificationCreated event.
     *
     * Increments the subscriber's notification_count by 1 and updates
     * last_notified_at to the current timestamp.
     * Uses withoutGlobalScopes() to avoid TenantScope issues in queue context.
     */
    public function handle(NotificationCreated $event): void
    {
        $notification = $event->notification;

        Subscriber::withoutGlobalScopes()
            ->where('id', $notification->subscriber_id)
            ->increment('notification_count');

        Subscriber::withoutGlobalScopes()
            ->where('id', $notification->subscriber_id)
            ->update(['last_notified_at' => now()]);
    }
}
