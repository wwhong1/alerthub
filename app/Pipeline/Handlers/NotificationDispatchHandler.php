<?php

namespace App\Pipeline\Handlers;

use App\Events\NotificationCreated;
use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Pipeline\HandlerInterface;
use App\Pipeline\HandlerResult;
use App\Pipeline\WebhookContext;

class NotificationDispatchHandler implements HandlerInterface
{
    /**
     * Handle the incoming webhook context.
     *
     * Creates a Notification record with status 'pending', fires the
     * NotificationCreated event, dispatches SendNotificationJob, and
     * returns CONTINUE.
     */
    public function handle(WebhookContext $context): HandlerResult
    {
        $notification = Notification::withoutGlobalScopes()->create([
            'project_id'    => $context->project->id,
            'subscriber_id' => $context->subscriber?->id,
            'alert_rule_id' => $context->alertRule?->id,
            'payload'       => $context->payload,
            'status'        => 'pending',
        ]);

        event(new NotificationCreated($notification));

        SendNotificationJob::dispatch($notification);

        return HandlerResult::CONTINUE;
    }
}
