<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\WebhookSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function ingest(Request $request, string $project_uuid, string $source_key): JsonResponse
    {
        // 1. Look up Project by project_uuid (no TenantScope — this is a public endpoint)
        $project = Project::withoutGlobalScopes()
            ->where('uuid', $project_uuid)
            ->first();

        if (!$project) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        // 2. Look up WebhookSource by source_key scoped to that project
        $webhookSource = WebhookSource::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->where('source_key', $source_key)
            ->first();

        if (!$webhookSource) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        // 3. Check if active
        if (!$webhookSource->is_active) {
            return response()->json(['message' => 'Webhook source is inactive'], 422);
        }

        // 4. Verify signature if signing_secret is set
        if ($webhookSource->signing_secret !== null) {
            $signature = $request->header('X-Hub-Signature-256');
            $rawBody   = $request->getContent();
            $expected  = 'sha256=' . hash_hmac('sha256', $rawBody, $webhookSource->signing_secret);

            if (!hash_equals($expected, $signature ?? '')) {
                return response()->json(['message' => 'Invalid signature'], 401);
            }
        }

        // 5. Dispatch ProcessWebhookJob
        $payload = $request->all();

        \App\Jobs\ProcessWebhookJob::dispatch($project, $webhookSource, $payload);

        return response()->json(['message' => 'Accepted'], 202);
    }
}
