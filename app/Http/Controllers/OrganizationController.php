<?php

namespace App\Http\Controllers;

use App\Http\Requests\OrganizationFormRequest;
use App\Http\Resources\OrganizationResource;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class OrganizationController extends Controller
{
    /**
     * Store a newly created organization.
     *
     * Creates a new Organization with a securely generated unique api_token.
     * Returns 201 with the OrganizationResource representation.
     */
    public function store(OrganizationFormRequest $request): JsonResponse
    {
        do {
            $token = Str::random(64);
        } while (Organization::where('api_token', $token)->exists());

        $organization = Organization::create([
            'name'      => $request->name,
            'api_token' => $token,
        ]);

        return (new OrganizationResource($organization))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified organization.
     *
     * Route model binding resolves Organization by uuid (getRouteKeyName = 'uuid').
     */
    public function show(Organization $organization): OrganizationResource
    {
        return new OrganizationResource($organization);
    }

    /**
     * Update the specified organization's name.
     *
     * Route model binding resolves Organization by uuid.
     */
    public function update(OrganizationFormRequest $request, Organization $organization): OrganizationResource
    {
        $organization->update(['name' => $request->name]);

        return new OrganizationResource($organization);
    }

    /**
     * Soft-delete the specified organization.
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Organization $organization): Response
    {
        $organization->delete();

        return response()->noContent();
    }
}
