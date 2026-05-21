<?php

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
function makeProjectForSubscriberTest(Organization $org, array $attributes = []): Project
{
    app()->instance(Organization::class, $org);
    $project = Project::factory()->forOrganization($org)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Create a Subscriber for a given Project, bypassing TenantScope.
 */
function makeSubscriber(Organization $org, Project $project, array $attributes = []): Subscriber
{
    app()->instance(Organization::class, $org);
    $subscriber = Subscriber::factory()->forProject($project)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $subscriber;
}

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/subscribers — paginated list
// ─────────────────────────────────────────────────────────────────────────────

it('returns paginated list of subscribers with data, links, and meta keys', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    makeSubscriber($org, $project, ['email' => 'alice@example.com']);
    makeSubscriber($org, $project, ['email' => 'bob@example.com']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/subscribers");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data'  => [['uuid', 'email', 'external_id', 'notification_count', 'last_notified_at', 'created_at', 'updated_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta'  => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('meta.total'))->toBe(2);
});

it('returns only subscribers belonging to the specified project', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForSubscriberTest($org);
    $project2 = makeProjectForSubscriberTest($org);

    makeSubscriber($org, $project1, ['email' => 'project1@example.com']);
    makeSubscriber($org, $project2, ['email' => 'project2@example.com']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project1->uuid}/subscribers");

    $response->assertStatus(200);
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.email'))->toBe('project1@example.com');
});

// ─────────────────────────────────────────────────────────────────────────────
// POST /api/projects/{project}/subscribers — create
// ─────────────────────────────────────────────────────────────────────────────

it('creates a subscriber and returns 201 with uuid and email', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/subscribers", [
            'email'       => 'new@example.com',
            'external_id' => 'ext-001',
        ]);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => ['uuid', 'email', 'external_id', 'notification_count', 'last_notified_at', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.email', 'new@example.com')
        ->assertJsonPath('data.external_id', 'ext-001');

    expect($response->json('data.uuid'))->not->toBeEmpty();
});

it('creates a subscriber without external_id', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/subscribers", [
            'email' => 'minimal@example.com',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.email', 'minimal@example.com')
        ->assertJsonPath('data.external_id', null);
});

it('returns 422 with errors.email when email is missing on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/subscribers", []);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

it('returns 422 with errors.email when email is invalid on create', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/subscribers", [
            'email' => 'not-an-email',
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

it('returns 422 when duplicate email exists within the same project', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    makeSubscriber($org, $project, ['email' => 'duplicate@example.com']);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project->uuid}/subscribers", [
            'email' => 'duplicate@example.com',
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

it('allows the same email in different projects', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForSubscriberTest($org);
    $project2 = makeProjectForSubscriberTest($org);

    makeSubscriber($org, $project1, ['email' => 'shared@example.com']);

    $response = $this->withToken($org->api_token)
        ->postJson("/api/projects/{$project2->uuid}/subscribers", [
            'email' => 'shared@example.com',
        ]);

    $response->assertStatus(201);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/subscribers/{subscriber} — show
// ─────────────────────────────────────────────────────────────────────────────

it('returns subscriber data on show', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForSubscriberTest($org);
    $subscriber = makeSubscriber($org, $project, ['email' => 'show@example.com']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'email', 'external_id', 'notification_count', 'last_notified_at', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $subscriber->uuid)
        ->assertJsonPath('data.email', 'show@example.com');
});

it('returns 404 when subscriber is not found', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/subscribers/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('returns 404 when accessing a subscriber belonging to a different organization (tenant scoping)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $projectB    = makeProjectForSubscriberTest($orgB);
    $subscriberB = makeSubscriber($orgB, $projectB, ['email' => 'orgb@example.com']);

    $response = $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/subscribers/{$subscriberB->uuid}");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// PUT /api/projects/{project}/subscribers/{subscriber} — update
// ─────────────────────────────────────────────────────────────────────────────

it('updates subscriber email and external_id and returns 200', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForSubscriberTest($org);
    $subscriber = makeSubscriber($org, $project, ['email' => 'old@example.com']);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}", [
            'email'       => 'new@example.com',
            'external_id' => 'updated-ext',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.uuid', $subscriber->uuid)
        ->assertJsonPath('data.email', 'new@example.com')
        ->assertJsonPath('data.external_id', 'updated-ext');

    expect($subscriber->fresh()->email)->toBe('new@example.com');
});

it('returns 422 when updating to a duplicate email within the same project', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForSubscriberTest($org);
    $subscriber = makeSubscriber($org, $project, ['email' => 'first@example.com']);

    makeSubscriber($org, $project, ['email' => 'second@example.com']);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}", [
            'email' => 'second@example.com',
        ]);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

it('allows updating a subscriber with its own email (no false duplicate)', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForSubscriberTest($org);
    $subscriber = makeSubscriber($org, $project, ['email' => 'same@example.com']);

    $response = $this->withToken($org->api_token)
        ->putJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}", [
            'email'       => 'same@example.com',
            'external_id' => 'new-ext-id',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.email', 'same@example.com')
        ->assertJsonPath('data.external_id', 'new-ext-id');
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE /api/projects/{project}/subscribers/{subscriber} — soft-delete
// ─────────────────────────────────────────────────────────────────────────────

it('soft-deletes a subscriber and returns 204', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForSubscriberTest($org);
    $subscriber = makeSubscriber($org, $project);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}");

    $response->assertStatus(204);

    // Record should be soft-deleted
    expect(Subscriber::withTrashed()->find($subscriber->id))->not->toBeNull();
    expect(Subscriber::withoutGlobalScopes()->whereNull('deleted_at')->find($subscriber->id))->toBeNull();
});

it('returns 404 when deleting a non-existent subscriber', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForSubscriberTest($org);

    $response = $this->withToken($org->api_token)
        ->deleteJson("/api/projects/{$project->uuid}/subscribers/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});
