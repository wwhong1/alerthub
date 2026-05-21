<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProjectFormRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ProjectController extends Controller
{
    /**
     * Display a paginated listing of projects scoped to the resolved Organization.
     *
     * Supports eager-loading via ?includes=subscribers,alert_rules
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Project::query();

        $includes = array_filter(explode(',', $request->query('includes', '')));
        $allowedIncludes = ['subscribers', 'alert_rules'];
        $validIncludes = array_intersect($includes, $allowedIncludes);

        if (in_array('subscribers', $validIncludes)) {
            $query->with('subscribers');
        }
        if (in_array('alert_rules', $validIncludes)) {
            $query->with('alertRules');
        }

        return ProjectResource::collection($query->paginate(15));
    }

    /**
     * Store a newly created project for the resolved Organization.
     *
     * Returns 201 with the ProjectResource representation.
     */
    public function store(ProjectFormRequest $request): JsonResponse
    {
        $organization = app(Organization::class);
        $project = Project::create([
            'name'            => $request->name,
            'organization_id' => $organization->id,
        ]);

        return (new ProjectResource($project->load('organization')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified project.
     *
     * TenantScope ensures the project belongs to the resolved Organization.
     */
    public function show(Project $project): ProjectResource
    {
        return new ProjectResource($project);
    }

    /**
     * Update the specified project's name.
     */
    public function update(ProjectFormRequest $request, Project $project): ProjectResource
    {
        $project->update(['name' => $request->name]);

        return new ProjectResource($project);
    }

    /**
     * Soft-delete the specified project.
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Project $project): Response
    {
        $project->delete();

        return response()->noContent();
    }
}
