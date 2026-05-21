<?php

namespace App\Http\Controllers;

use App\Http\Requests\AlertRuleFormRequest;
use App\Http\Resources\AlertRuleResource;
use App\Models\AlertRule;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AlertRuleController extends Controller
{
    /**
     * Display a paginated listing of alert rules scoped to the specified Project.
     */
    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        return AlertRuleResource::collection(
            $project->alertRules()->paginate(15)
        );
    }

    /**
     * Store a newly created alert rule for the specified Project.
     *
     * Returns 201 with the AlertRuleResource representation.
     */
    public function store(AlertRuleFormRequest $request, Project $project): JsonResponse
    {
        $alertRule = $project->alertRules()->create([
            'name'                 => $request->name,
            'conditions'           => $request->conditions,
            'is_active'            => $request->is_active,
            'escalation_threshold' => $request->escalation_threshold,
        ]);

        return (new AlertRuleResource($alertRule))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified alert rule.
     *
     * TenantScope ensures the alert rule belongs to the resolved Organization.
     */
    public function show(Project $project, AlertRule $alertRule): AlertRuleResource
    {
        return new AlertRuleResource($alertRule);
    }

    /**
     * Update the specified alert rule's fields.
     */
    public function update(AlertRuleFormRequest $request, Project $project, AlertRule $alertRule): AlertRuleResource
    {
        $alertRule->update([
            'name'                 => $request->name,
            'conditions'           => $request->conditions,
            'is_active'            => $request->is_active,
            'escalation_threshold' => $request->escalation_threshold,
        ]);

        return new AlertRuleResource($alertRule);
    }

    /**
     * Soft-delete the specified alert rule.
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Project $project, AlertRule $alertRule): Response
    {
        $alertRule->delete();

        return response()->noContent();
    }
}
