<?php

namespace App\Listeners;

use App\Events\NotificationCreated;
use App\Models\AlertRule;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Log;

class CheckEscalation
{
    /**
     * Handle the NotificationCreated event.
     *
     * Reads the updated notification_count from the subscriber and compares
     * it against the alert rule's escalation_threshold. Logs a warning if
     * the threshold is exceeded.
     * Uses withoutGlobalScopes() to avoid TenantScope issues in queue context.
     */
    public function handle(NotificationCreated $event): void
    {
        $notification = $event->notification;

        $subscriber = Subscriber::withoutGlobalScopes()
            ->find($notification->subscriber_id);

        $alertRule = AlertRule::withoutGlobalScopes()
            ->find($notification->alert_rule_id);

        if ($subscriber && $alertRule && $alertRule->escalation_threshold !== null) {
            if ($subscriber->notification_count > $alertRule->escalation_threshold) {
                Log::warning('Escalation threshold exceeded', [
                    'subscriber_uuid'      => $subscriber->uuid,
                    'notification_count'   => $subscriber->notification_count,
                    'escalation_threshold' => $alertRule->escalation_threshold,
                    'alert_rule_uuid'      => $alertRule->uuid,
                ]);
            }
        }
    }
}
