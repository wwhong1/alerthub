<?php

use App\Models\Organization;
use App\Models\Project;
use App\Models\WebhookSource;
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
function makeProjectForWebhookSourceTest(Organization $org, array $attributes = []): Project
{
    app()->instance(Organization::class, $org);
    $project = Project::factory()->forOrganization($org)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Create a WebhookSource for a given Project, bypassing TenantScope.
 */
function makeWebhookSource(Organization $org, Project $project, array $attributes = []): WebhookSource
{
    app()->instance(Organization::class, $org);
    $webhookSource = WebhookSource::factory()->forProject($project)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $webhookSource;
}

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/webhook-sources — paginated list
// ─────────────────────────────────────────────────────────────────────────────

it('returns paginated list of webhook sources with data, links, and meta keys', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    makeWebhookSource($org, $project, ['name' => 'Source One', 'source_key' => 'source-one']);
    makeWebhookSource($org, $project, ['name' => 'Source Two', 'source_key' => 'source-two']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/webhook-sources");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data'  => [['uuid', 'name', 'source_key', 'is_active', 'created_at', 'updated_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta'  => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('meta.total'))->toBe(2);
});

it('returns only webhook sources belonging to the specified project', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForWebhookSourceTest($org);
    $project2 = makeProjectForWebhookSourceTest($org);

    makeWebhookSource($org, $project1, ['name' => 'Project1 Source', 'source_key' => 'p1-source']);
    makeWebhookSource($org, $project2, ['name' => 'Project2 Source', 'source_key' => 'p2-source']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project1->uuid}/webhook-sources");

    $response->assertStatus(200);
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.name'))->toBe('Project1 Source');
});

// ─────────────────────────────────────────────────────────────────────────────
// POST /api/projects/{project}/webhook-sources — create
// ─────────────────────────────────────────────────────────────────────────────

it('creates a webhook source and returns 201 without signing_secret in response', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/webhook-sources", [
            'name'           => 'GitHub Webhooks',
            'source_key'     => 'github-webhooks',
            'is_active'      => true,
            'signing_secret' => 'super-secret-value',
        ]);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'source_key', 'is_active', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.name', 'GitHub Webhooks')
        ->assertJsonPath('data.source_key', 'github-webhooks')
        ->assertJsonPath('data.is_active', true);

    // signing_secret must NOT be exposed in the response
    expect($response->json('data'))->not->toHaveKey('signing_secret');
    expect($response->json('data.uuid'))->not->toBeEmpty();
});

it('returns 422 when source_key is duplicated within the same project', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    makeWebhookSource($org, $project, ['source_key' => 'duplicate-key']);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/webhook-sources", [
            'name'       => 'Another Source',
            'source_key' => 'duplicate-key',
            'is_active'  => true,
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['source_key']]);
});

it('allows the same source_key in different projects', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForWebhookSourceTest($org);
    $project2 = makeProjectForWebhookSourceTest($org);

    makeWebhookSource($org, $project1, ['source_key' => 'shared-key']);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project2->uuid}/webhook-sources", [
            'name'       => 'Source in Project 2',
            'source_key' => 'shared-key',
            'is_active'  => true,
        ]);

    $response->assertStatus(201);
});

it('returns 422 when name is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/webhook-sources", [
            'source_key' => 'some-key',
            'is_active'  => true,
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['name']]);
});

it('returns 422 when source_key is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/webhook-sources", [
            'name'      => 'Missing Key Source',
            'is_active' => true,
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['source_key']]);
});

it('returns 422 when is_active is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/webhook-sources", [
            'name'       => 'Missing Active Source',
            'source_key' => 'missing-active',
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['is_active']]);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/webhook-sources/{webhookSource} — show
// ─────────────────────────────────────────────────────────────────────────────

it('returns webhook source data on show', function () {
    $org           = Organization::factory()->create();
    $project       = makeProjectForWebhookSourceTest($org);
    $webhookSource = makeWebhookSource($org, $project, ['name' => 'Show Source', 'source_key' => 'show-source']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/webhook-sources/{$webhookSource->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'source_key', 'is_active', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $webhookSource->uuid)
        ->assertJsonPath('data.name', 'Show Source')
        ->assertJsonPath('data.source_key', 'show-source');

    // signing_secret must NOT be exposed
    expect($response->json('data'))->not->toHaveKey('signing_secret');
});

it('returns 404 when webhook source is not found', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/webhook-sources/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('returns 404 when accessing a webhook source belonging to a different organization (tenant scoping)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $projectB       = makeProjectForWebhookSourceTest($orgB);
    $webhookSourceB = makeWebhookSource($orgB, $projectB, ['source_key' => 'orgb-source']);

    $response = $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/webhook-sources/{$webhookSourceB->uuid}");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// PUT /api/projects/{project}/webhook-sources/{webhookSource} — update
// ─────────────────────────────────────────────────────────────────────────────

it('updates a webhook source and returns 200', function () {
    $org           = Organization::factory()->create();
    $project       = makeProjectForWebhookSourceTest($org);
    $webhookSource = makeWebhookSource($org, $project, [
        'name'       => 'Old Name',
        'source_key' => 'old-key',
        'is_active'  => true,
    ]);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/webhook-sources/{$webhookSource->uuid}", [
            'name'       => 'Updated Name',
            'source_key' => 'updated-key',
            'is_active'  => false,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.uuid', $webhookSource->uuid)
        ->assertJsonPath('data.name', 'Updated Name')
        ->assertJsonPath('data.source_key', 'updated-key')
        ->assertJsonPath('data.is_active', false);

    expect($webhookSource->fresh()->name)->toBe('Updated Name');
    expect($webhookSource->fresh()->is_active)->toBeFalse();
});

it('allows updating a webhook source with its own source_key (no false duplicate)', function () {
    $org           = Organization::factory()->create();
    $project       = makeProjectForWebhookSourceTest($org);
    $webhookSource = makeWebhookSource($org, $project, [
        'name'       => 'Same Key Source',
        'source_key' => 'same-key',
        'is_active'  => true,
    ]);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/webhook-sources/{$webhookSource->uuid}", [
            'name'       => 'Updated Name',
            'source_key' => 'same-key',
            'is_active'  => true,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.source_key', 'same-key');
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE /api/projects/{project}/webhook-sources/{webhookSource} — soft-delete
// ─────────────────────────────────────────────────────────────────────────────

it('soft-deletes a webhook source and returns 204', function () {
    $org           = Organization::factory()->create();
    $project       = makeProjectForWebhookSourceTest($org);
    $webhookSource = makeWebhookSource($org, $project);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/webhook-sources/{$webhookSource->uuid}");

    $response->assertStatus(204);

    // Record should be soft-deleted
    expect(WebhookSource::withTrashed()->find($webhookSource->id))->not->toBeNull();
    expect(WebhookSource::withoutGlobalScopes()->whereNull('deleted_at')->find($webhookSource->id))->toBeNull();
});

it('returns 404 when deleting a non-existent webhook source', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForWebhookSourceTest($org);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/webhook-sources/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});
