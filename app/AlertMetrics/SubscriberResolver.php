<?php

namespace App\AlertMetrics;

use App\Models\Project;
use App\Models\Subscriber;

/**
 * Resolves a Subscriber by email or external_id within a given Project scope.
 * Accepts Project as a parameter — no global state.
 */
class SubscriberResolver
{
    /**
     * Resolve a Subscriber by email within the given Project.
     */
    public function resolveByEmail(Project $project, string $email): ?Subscriber
    {
        return Subscriber::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->where('email', $email)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * Resolve a Subscriber by external_id within the given Project.
     */
    public function resolveByExternalId(Project $project, string $externalId): ?Subscriber
    {
        return Subscriber::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->where('external_id', $externalId)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * Resolve a Subscriber by email or external_id within the given Project.
     * Tries email first, then external_id.
     */
    public function resolve(Project $project, ?string $email = null, ?string $externalId = null): ?Subscriber
    {
        if ($email !== null) {
            $subscriber = $this->resolveByEmail($project, $email);
            if ($subscriber !== null) {
                return $subscriber;
            }
        }

        if ($externalId !== null) {
            return $this->resolveByExternalId($project, $externalId);
        }

        return null;
    }
}
