<?php

use App\Models\AlertRule;
use App\Models\Organization;
use App\Models\Project;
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
function makeProjectForAlertRuleTest(Organization $org, array $attributes = []): Project
{
    app()->instance(Organization::class, $org);
    $project = Project::factory()->forOrganization($org)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Create an AlertRule for a given Project, bypassing TenantScope.
 */
function makeAlertRule(Organization $org, Project $project, array $attributes = []): AlertRule
{
    app()->instance(Organization::class, $org);
    $alertRule = AlertRule::factory()->forProject($project)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $alertRule;
}

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/alert-rules — paginated list
// ─────────────────────────────────────────────────────────────────────────────

it('returns paginated list of alert rules with data, links, and meta keys', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    makeAlertRule($org, $project, ['name' => 'Rule One']);
    makeAlertRule($org, $project, ['name' => 'Rule Two']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/alert-rules");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data'  => [['uuid', 'name', 'conditions', 'is_active', 'escalation_threshold', 'created_at', 'updated_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta'  => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('meta.total'))->toBe(2);
});

it('returns only alert rules belonging to the specified project', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForAlertRuleTest($org);
    $project2 = makeProjectForAlertRuleTest($org);

    makeAlertRule($org, $project1, ['name' => 'Project1 Rule']);
    makeAlertRule($org, $project2, ['name' => 'Project2 Rule']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project1->uuid}/alert-rules");

    $response->assertStatus(200);
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.name'))->toBe('Project1 Rule');
});

// ─────────────────────────────────────────────────────────────────────────────
// POST /api/projects/{project}/alert-rules — create
// ─────────────────────────────────────────────────────────────────────────────

it('creates an alert rule and returns 201 with uuid and fields', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/alert-rules", [
            'name'       => 'High Error Rate',
            'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
            'is_active'  => true,
        ]);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'conditions', 'is_active', 'escalation_threshold', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.name', 'High Error Rate')
        ->assertJsonPath('data.is_active', true);

    expect($response->json('data.uuid'))->not->toBeEmpty();
});

it('returns 422 when name is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/alert-rules", [
            'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
            'is_active'  => true,
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['name']]);
});

it('returns 422 when conditions is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/alert-rules", [
            'name'      => 'Missing Conditions',
            'is_active' => true,
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['conditions']]);
});

it('returns 422 when is_active is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/alert-rules", [
            'name'       => 'Missing Is Active',
            'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['is_active']]);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/alert-rules/{alertRule} — show
// ─────────────────────────────────────────────────────────────────────────────

it('returns alert rule data on show', function () {
    $org       = Organization::factory()->create();
    $project   = makeProjectForAlertRuleTest($org);
    $alertRule = makeAlertRule($org, $project, ['name' => 'Show Rule']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/alert-rules/{$alertRule->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'conditions', 'is_active', 'escalation_threshold', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $alertRule->uuid)
        ->assertJsonPath('data.name', 'Show Rule');
});

it('returns 404 when alert rule is not found', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/alert-rules/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('returns 404 when accessing an alert rule belonging to a different organization (tenant scoping)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $projectB   = makeProjectForAlertRuleTest($orgB);
    $alertRuleB = makeAlertRule($orgB, $projectB, ['name' => 'OrgB Rule']);

    $response = $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/alert-rules/{$alertRuleB->uuid}");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// PUT /api/projects/{project}/alert-rules/{alertRule} — update
// ─────────────────────────────────────────────────────────────────────────────

it('updates an alert rule and returns 200', function () {
    $org       = Organization::factory()->create();
    $project   = makeProjectForAlertRuleTest($org);
    $alertRule = makeAlertRule($org, $project, ['name' => 'Old Name', 'is_active' => true]);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/alert-rules/{$alertRule->uuid}", [
            'name'       => 'Updated Name',
            'conditions' => [['field' => 'level', 'operator' => '=', 'value' => 'critical']],
            'is_active'  => false,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.uuid', $alertRule->uuid)
        ->assertJsonPath('data.name', 'Updated Name')
        ->assertJsonPath('data.is_active', false);

    expect($alertRule->fresh()->name)->toBe('Updated Name');
    expect($alertRule->fresh()->is_active)->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE /api/projects/{project}/alert-rules/{alertRule} — soft-delete
// ─────────────────────────────────────────────────────────────────────────────

it('soft-deletes an alert rule and returns 204', function () {
    $org       = Organization::factory()->create();
    $project   = makeProjectForAlertRuleTest($org);
    $alertRule = makeAlertRule($org, $project);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/alert-rules/{$alertRule->uuid}");

    $response->assertStatus(204);

    // Record should be soft-deleted
    expect(AlertRule::withTrashed()->find($alertRule->id))->not->toBeNull();
    expect(AlertRule::withoutGlobalScopes()->whereNull('deleted_at')->find($alertRule->id))->toBeNull();
});

it('returns 404 when deleting a non-existent alert rule', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForAlertRuleTest($org);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/alert-rules/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});
