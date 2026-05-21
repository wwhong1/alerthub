<?php

namespace App\Pipeline\Handlers;

use App\Models\Scopes\TenantScope;
use App\Models\Subscriber;
use App\Pipeline\HandlerInterface;
use App\Pipeline\HandlerResult;
use App\Pipeline\WebhookContext;

class SubscriberMatchHandler implements HandlerInterface
{
    /**
     * Handle the incoming webhook context.
     *
     * Resolves a Subscriber from the payload using 'email' or 'external_id' fields
     * within the Project. Uses withoutGlobalScopes() to avoid TenantScope issues
     * in queue worker context.
     *
     * Returns QUIT if no matching Subscriber is found.
     * Sets $context->subscriber and returns CONTINUE on a match.
     */
    public function handle(WebhookContext $context): HandlerResult
    {
        $subscriber = $this->resolveSubscriber($context);

        if ($subscriber === null) {
            return HandlerResult::QUIT;
        }

        $context->subscriber = $subscriber;

        return HandlerResult::CONTINUE;
    }

    /**
     * Attempt to resolve a Subscriber from the payload within the Project.
     *
     * Tries email first, then external_id.
     */
    private function resolveSubscriber(WebhookContext $context): ?Subscriber
    {
        $payload   = $context->payload;
        $projectId = $context->project->id;

        // Try email match
        if (!empty($payload['email'])) {
            $subscriber = Subscriber::withoutGlobalScopes()
                ->where('project_id', $projectId)
                ->where('email', $payload['email'])
                ->whereNull('deleted_at')
                ->first();

            if ($subscriber !== null) {
                return $subscriber;
            }
        }

        // Try external_id match
        if (!empty($payload['external_id'])) {
            $subscriber = Subscriber::withoutGlobalScopes()
                ->where('project_id', $projectId)
                ->where('external_id', $payload['external_id'])
                ->whereNull('deleted_at')
                ->first();

            if ($subscriber !== null) {
                return $subscriber;
            }
        }

        return null;
    }
}
