<?php

use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// POST /api/organizations
// ─────────────────────────────────────────────────────────────────────────────

it('creates an organization and returns 201 with uuid, name, and api_token', function () {
    $authOrg = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->postJson('/api/organizations', ['name' => 'Acme Corp']);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'api_token', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.name', 'Acme Corp');

    // api_token must be present and non-empty
    expect($response->json('data.api_token'))->not->toBeEmpty();
    expect($response->json('data.uuid'))->not->toBeEmpty();
});

it('returns 422 with errors.name when name is missing on create', function () {
    $authOrg = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->postJson('/api/organizations', []);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['name']]);
});

it('returns 401 when no bearer token is provided on create', function () {
    $response = $this->postJson('/api/organizations', ['name' => 'No Auth Org']);

    $response->assertStatus(401)
        ->assertJson(['message' => 'Unauthorized']);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/organizations/{uuid}
// ─────────────────────────────────────────────────────────────────────────────

it('returns 200 with organization data on show', function () {
    $authOrg = Organization::factory()->create();
    $target  = Organization::factory()->create(['name' => 'Target Org']);

    $response = $this->withToken($authOrg->api_token)
        ->getJson("/api/organizations/{$target->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'name', 'api_token', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $target->uuid)
        ->assertJsonPath('data.name', 'Target Org');
});

it('returns 404 when organization is not found on show', function () {
    $authOrg = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->getJson('/api/organizations/non-existent-uuid');

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// PUT /api/organizations/{uuid}
// ─────────────────────────────────────────────────────────────────────────────

it('updates organization name and returns 200', function () {
    $authOrg = Organization::factory()->create();
    $target  = Organization::factory()->create(['name' => 'Old Name']);

    $response = $this->withToken($authOrg->api_token)
        ->putJson("/api/organizations/{$target->uuid}", ['name' => 'New Name']);

    $response->assertStatus(200)
        ->assertJsonPath('data.uuid', $target->uuid)
        ->assertJsonPath('data.name', 'New Name');

    // Verify persisted in DB
    expect($target->fresh()->name)->toBe('New Name');
});

it('returns 422 with errors.name when name is missing on update', function () {
    $authOrg = Organization::factory()->create();
    $target  = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->putJson("/api/organizations/{$target->uuid}", []);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['name']]);
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE /api/organizations/{uuid}
// ─────────────────────────────────────────────────────────────────────────────

it('soft-deletes an organization and returns 204', function () {
    $authOrg = Organization::factory()->create();
    $target  = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->deleteJson("/api/organizations/{$target->uuid}");

    $response->assertStatus(204);

    // Record should be soft-deleted (exists with trashed scope, gone without)
    expect(Organization::withTrashed()->find($target->id))->not->toBeNull();
    expect(Organization::find($target->id))->toBeNull();
});

it('returns 404 when organization is not found on delete', function () {
    $authOrg = Organization::factory()->create();

    $response = $this->withToken($authOrg->api_token)
        ->deleteJson('/api/organizations/non-existent-uuid');

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});
