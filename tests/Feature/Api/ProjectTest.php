<?php

use App\Models\AlertRule;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a Project for a given Organization, bypassing TenantScope during
 * factory creation by temporarily binding the org to the container.
 */
function makeProjectForOrg(Organization $org, array $attributes = []): Project
{
    app()->instance(Organization::class, $org);

    $project = Project::factory()->forOrganization($org)->create($attributes);

    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Create a Subscriber for a given Project, bypassing TenantScope.
 */
function makeSubscriberForProject(Organization $org, Project $project, array $attributes = []): Subscriber
{
    app()->instance(Organization::class, $org);

    $subscriber = Subscriber::factory()->forProject($project)->create($attributes);

    app()->forgetInstance(Organization::class);

    return $subscriber;
}

/**
 * Create an AlertRule for a given Project, bypassing TenantScope.
 */
function makeAlertRuleForProject(Organization $org, Project $project, array $attributes = []): AlertRule
{
    app()->instance(Organization::class, $org);

    $rule = AlertRule::factory()->forProject($project)->create($attributes);

    app()->forgetInstance(Organization::class);

    return $rule;
}

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects — paginated list
// ─────────────────────────────────────────────────────────────────────────────

it('returns paginated list of projects with data, links, and meta keys', function () {
    $org = Organization::factory()->create();

    makeProjectForOrg($org, ['name' => 'Project Alpha']);
    makeProjectForOrg($org, ['name' => 'Project Beta']);

    $response = $this->withToken($org->api_token)
        ->getJson('/api/projects');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data'  => [['uuid', 'name', 'organization_uuid', 'created_at', 'updated_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta'  => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('meta.total'))->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// POST /api/projects — create
// ─────────────────────────────────────────────────────────────────────────────

it('creates a project and returns 201 with uuid, name, and organization_uuid', function () {
    $org = Organization::factory()->create();

    $response = $this->withToken($org->api_token)
        ->postJson('/api/projects', ['name' => 'My New Project']);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'organization_uuid', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.name', 'My New Project')
        ->assertJsonPath('data.organization_uuid', $org->uuid);

    expect($response->json('data.uuid'))->not->toBeEmpty();
});

it('returns 422 with errors.name when name is missing on create', function () {
    $org = Organization::factory()->create();

    $response = $this->withToken($org->api_token)
        ->postJson('/api/projects', []);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['name']]);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{uuid} — show
// ─────────────────────────────────────────────────────────────────────────────

it('returns project data on show', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForOrg($org, ['name' => 'Show Me']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'organization_uuid', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $project->uuid)
        ->assertJsonPath('data.name', 'Show Me')
        ->assertJsonPath('data.organization_uuid', $org->uuid);
});

it('returns 404 when project is not found', function () {
    $org = Organization::factory()->create();

    $response = $this->withToken($org->api_token)
        ->getJson('/api/projects/non-existent-uuid');

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('returns 404 when accessing a project belonging to a different organization (tenant scoping)', function () {
    // Org A and Org B are independent tenants
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    // Create a project under Org B
    $projectB = makeProjectForOrg($orgB, ['name' => 'Org B Project']);

    // Attempt to access Org B's project using Org A's token
    $response = $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// PUT /api/projects/{uuid} — update
// ─────────────────────────────────────────────────────────────────────────────

it('updates project name and returns 200', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForOrg($org, ['name' => 'Old Name']);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}", ['name' => 'New Name']);

    $response->assertStatus(200)
        ->assertJsonPath('data.uuid', $project->uuid)
        ->assertJsonPath('data.name', 'New Name');

    expect($project->fresh()->name)->toBe('New Name');
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE /api/projects/{uuid} — soft-delete
// ─────────────────────────────────────────────────────────────────────────────

it('soft-deletes a project and returns 204', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForOrg($org);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}");

    $response->assertStatus(204);

    // Record should be soft-deleted (exists with trashed scope, gone without)
    expect(Project::withTrashed()->find($project->id))->not->toBeNull();
    expect(Project::withoutGlobalScopes()->whereNull('deleted_at')->find($project->id))->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects?includes=subscribers,alert_rules — eager-loading
// ─────────────────────────────────────────────────────────────────────────────

it('eager-loads and includes subscribers and alert_rules when ?includes= is present', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForOrg($org);

    // Create related records bypassing TenantScope
    makeSubscriberForProject($org, $project, ['email' => 'alice@example.com']);
    makeAlertRuleForProject($org, $project, ['name' => 'High CPU Rule']);

    $response = $this->withToken($org->api_token)
        ->getJson('/api/projects?includes=subscribers,alert_rules');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                [
                    'uuid',
                    'name',
                    'organization_uuid',
                    'subscribers',
                    'alert_rules',
                ],
            ],
        ]);

    $projectData = collect($response->json('data'))
        ->firstWhere('uuid', $project->uuid);

    expect($projectData)->not->toBeNull();
    expect($projectData['subscribers'])->toHaveCount(1);
    expect($projectData['alert_rules'])->toHaveCount(1);
    expect($projectData['subscribers'][0]['email'])->toBe('alice@example.com');
    expect($projectData['alert_rules'][0]['name'])->toBe('High CPU Rule');
});
