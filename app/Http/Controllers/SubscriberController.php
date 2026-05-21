<?php

namespace App\Http\Controllers;

use App\Http\Requests\SubscriberFormRequest;
use App\Http\Resources\SubscriberResource;
use App\Models\Project;
use App\Models\Subscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class SubscriberController extends Controller
{
    /**
     * Display a paginated listing of subscribers scoped to the specified Project.
     */
    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        return SubscriberResource::collection(
            $project->subscribers()->paginate(15)
        );
    }

    /**
     * Store a newly created subscriber for the specified Project.
     *
     * Returns 201 with the SubscriberResource representation.
     */
    public function store(SubscriberFormRequest $request, Project $project): JsonResponse
    {
        $subscriber = $project->subscribers()->create([
            'email'       => $request->email,
            'external_id' => $request->external_id,
        ]);

        return (new SubscriberResource($subscriber))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified subscriber.
     *
     * TenantScope ensures the subscriber belongs to the resolved Organization.
     */
    public function show(Project $project, Subscriber $subscriber): SubscriberResource
    {
        return new SubscriberResource($subscriber);
    }

    /**
     * Update the specified subscriber's email and external_id.
     */
    public function update(SubscriberFormRequest $request, Project $project, Subscriber $subscriber): SubscriberResource
    {
        $subscriber->update([
            'email'       => $request->email,
            'external_id' => $request->external_id,
        ]);

        return new SubscriberResource($subscriber);
    }

    /**
     * Soft-delete the specified subscriber.
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Project $project, Subscriber $subscriber): Response
    {
        $subscriber->delete();

        return response()->noContent();
    }
}
