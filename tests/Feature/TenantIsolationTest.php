<?php

// Feature: alert-hub, Property 1: Tenant isolation — no cross-tenant resource access

use App\Models\Organization;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Helper: create a Project for a given Organization, bypassing TenantScope
 * by temporarily binding the org to the container during factory creation.
 */
function createProjectForOrg(Organization $org): Project
{
    app()->instance(Organization::class, $org);

    $project = Project::factory()->forOrganization($org)->create();

    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Property 1: Tenant isolation — no cross-tenant resource access.
 *
 * For any two distinct Organizations (A and B), any resource belonging to
 * Organization A SHALL NOT be returned in any query made in the context of
 * Organization B, and vice versa.
 *
 * Validates: Requirements 1.4, 1.5, 3.3
 */
it('blocks cross-tenant project access', function () {
    // Run at least 5 iterations with randomly generated org pairs (Faker-driven)
    $iterations = 5;

    for ($i = 0; $i < $iterations; $i++) {
        // Create two independent organizations with their own projects
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();

        // Create projects scoped to each org (TenantScope satisfied during creation)
        $projectA = createProjectForOrg($orgA);
        $projectB = createProjectForOrg($orgB);

        // --- Scenario 1: Org A context — should see A's project, not B's ---
        app()->instance(Organization::class, $orgA);

        $foundInOrgAContext = Project::where('uuid', $projectA->uuid)->first();
        expect($foundInOrgAContext)->not->toBeNull(
            "Iteration {$i}: Org A should be able to access its own project."
        );
        expect($foundInOrgAContext->id)->toBe($projectA->id);

        $crossTenantInOrgAContext = Project::where('uuid', $projectB->uuid)->first();
        expect($crossTenantInOrgAContext)->toBeNull(
            "Iteration {$i}: Org A context must not return Org B's project (cross-tenant leak)."
        );

        // --- Scenario 2: Org B context — should see B's project, not A's ---
        app()->instance(Organization::class, $orgB);

        $foundInOrgBContext = Project::where('uuid', $projectB->uuid)->first();
        expect($foundInOrgBContext)->not->toBeNull(
            "Iteration {$i}: Org B should be able to access its own project."
        );
        expect($foundInOrgBContext->id)->toBe($projectB->id);

        $crossTenantInOrgBContext = Project::where('uuid', $projectA->uuid)->first();
        expect($crossTenantInOrgBContext)->toBeNull(
            "Iteration {$i}: Org B context must not return Org A's project (cross-tenant leak)."
        );

        // Clean up the container binding between iterations to avoid state bleed
        app()->forgetInstance(Organization::class);
    }
});
