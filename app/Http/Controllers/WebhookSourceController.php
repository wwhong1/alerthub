<?php

namespace App\Http\Controllers;

use App\Http\Requests\WebhookSourceFormRequest;
use App\Http\Resources\WebhookSourceResource;
use App\Models\Project;
use App\Models\WebhookSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class WebhookSourceController extends Controller
{
    /**
     * Display a paginated listing of webhook sources scoped to the specified Project.
     */
    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        return WebhookSourceResource::collection(
            $project->webhookSources()->paginate(15)
        );
    }

    /**
     * Store a newly created webhook source for the specified Project.
     *
     * Returns 201 with the WebhookSourceResource representation.
     */
    public function store(WebhookSourceFormRequest $request, Project $project): JsonResponse
    {
        $webhookSource = $project->webhookSources()->create([
            'name'           => $request->name,
            'source_key'     => $request->source_key,
            'is_active'      => $request->is_active,
            'signing_secret' => $request->signing_secret,
        ]);

        return (new WebhookSourceResource($webhookSource))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified webhook source.
     */
    public function show(Project $project, WebhookSource $webhookSource): WebhookSourceResource
    {
        return new WebhookSourceResource($webhookSource);
    }

    /**
     * Update the specified webhook source.
     */
    public function update(WebhookSourceFormRequest $request, Project $project, WebhookSource $webhookSource): WebhookSourceResource
    {
        $webhookSource->update([
            'name'           => $request->name,
            'source_key'     => $request->source_key,
            'is_active'      => $request->is_active,
            'signing_secret' => $request->signing_secret,
        ]);

        return new WebhookSourceResource($webhookSource);
    }

    /**
     * Soft-delete the specified webhook source.
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Project $project, WebhookSource $webhookSource): Response
    {
        $webhookSource->delete();

        return response()->noContent();
    }
}
