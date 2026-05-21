<?php

// Feature: alert-hub, Property 9: Uniqueness constraints are enforced within project scope

use App\Models\Organization;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Helper: create an Organization and two Projects (P1, P2), bypassing
 * TenantScope during factory creation by temporarily binding the org to
 * the container.
 */
function setupForUniqueness(Organization $org): array
{
    app()->instance(Organization::class, $org);
    $p1 = Project::factory()->forOrganization($org)->create();
    $p2 = Project::factory()->forOrganization($org)->create();
    app()->forgetInstance(Organization::class);

    return [$p1, $p2];
}

/**
 * Property 9: Uniqueness constraints are enforced within project scope.
 *
 * For any Project, attempting to create a second Subscriber with the same
 * email as an existing Subscriber in that Project SHALL return a 422 response.
 * For any Project, attempting to create a second WebhookSource with the same
 * source_key as an existing WebhookSource in that Project SHALL return a 422
 * response. These constraints SHALL NOT apply across different Projects.
 *
 * Validates: Requirements 4.6, 6.2, 14.7, 14.8
 */
it('enforces uniqueness constraints within project scope across random inputs', function () {
    $iterations = 5;

    for ($i = 0; $i < $iterations; $i++) {
        $org = Organization::factory()->create();
        [$p1, $p2] = setupForUniqueness($org);

        $email     = fake()->unique()->safeEmail();
        $sourceKey = fake()->unique()->slug(3);

        // ── Subscriber uniqueness ─────────────────────────────────────────

        // Create a subscriber with $email in P1 → expect 201
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p1->uuid}/subscribers", [
                'email' => $email,
            ])
            ->assertStatus(201);

        // Attempt to create another subscriber with the SAME email in P1 → expect 422
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p1->uuid}/subscribers", [
                'email' => $email,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['email']]);

        // Create a subscriber with the SAME email in P2 → expect 201 (cross-project allowed)
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p2->uuid}/subscribers", [
                'email' => $email,
            ])
            ->assertStatus(201);

        // ── WebhookSource uniqueness ──────────────────────────────────────

        // Create a webhook source with $sourceKey in P1 → expect 201
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p1->uuid}/webhook-sources", [
                'name'       => 'Source ' . $i,
                'source_key' => $sourceKey,
                'is_active'  => true,
            ])
            ->assertStatus(201);

        // Attempt to create another webhook source with the SAME source_key in P1 → expect 422
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p1->uuid}/webhook-sources", [
                'name'       => 'Source Duplicate ' . $i,
                'source_key' => $sourceKey,
                'is_active'  => true,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['source_key']]);

        // Create a webhook source with the SAME source_key in P2 → expect 201 (cross-project allowed)
        $this->withToken($org->api_token)
            ->postJson("/api/projects/{$p2->uuid}/webhook-sources", [
                'name'       => 'Source P2 ' . $i,
                'source_key' => $sourceKey,
                'is_active'  => true,
            ])
            ->assertStatus(201);
    }
});
