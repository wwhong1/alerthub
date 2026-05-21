<?php

/**
 * Feature: alert-hub — Tenant isolation via HTTP API
 *
 * Verifies that Organization A's Bearer token cannot list, show, update, or
 * delete Organization B's Projects, Subscribers, AlertRules, WebhookSources,
 * or Notifications — all such requests must return 404.
 *
 * Validates: Requirements 1.4, 1.5, 15.3
 */

use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a full set of resources for an organization, bypassing TenantScope.
 */
function makeTenantResources(Organization $org): array
{
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $subscriber    = Subscriber::factory()->forProject($project)->create();
    $alertRule     = AlertRule::factory()->forProject($project)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();
    $notification  = Notification::factory()
        ->forProject($project)
        ->forSubscriber($subscriber)
        ->forAlertRule($alertRule)
        ->create();

    app()->forgetInstance(Organization::class);

    return compact('project', 'subscriber', 'alertRule', 'webhookSource', 'notification');
}

// ─────────────────────────────────────────────────────────────────────────────
// Projects
// ─────────────────────────────────────────────────────────────────────────────

it('cannot list projects belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    makeTenantResources($orgB);

    $response = $this->withToken($orgA->api_token)->getJson('/api/projects');

    $response->assertStatus(200);
    expect($response->json('meta.total'))->toBe(0);
});

it('cannot show a project belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot update a project belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->putJson("/api/projects/{$projectB->uuid}", ['name' => 'Hacked'])
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot delete a project belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->deleteJson("/api/projects/{$projectB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Subscribers
// ─────────────────────────────────────────────────────────────────────────────

it('cannot list subscribers belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/subscribers")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot show a subscriber belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'subscriber' => $subscriberB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/subscribers/{$subscriberB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot update a subscriber belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'subscriber' => $subscriberB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->putJson("/api/projects/{$projectB->uuid}/subscribers/{$subscriberB->uuid}", [
            'email' => 'hacked@example.com',
        ])
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot delete a subscriber belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'subscriber' => $subscriberB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->deleteJson("/api/projects/{$projectB->uuid}/subscribers/{$subscriberB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// AlertRules
// ─────────────────────────────────────────────────────────────────────────────

it('cannot list alert rules belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/alert-rules")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot show an alert rule belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'alertRule' => $alertRuleB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/alert-rules/{$alertRuleB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot update an alert rule belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'alertRule' => $alertRuleB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->putJson("/api/projects/{$projectB->uuid}/alert-rules/{$alertRuleB->uuid}", [
            'name'       => 'Hacked',
            'conditions' => [],
            'is_active'  => false,
        ])
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot delete an alert rule belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'alertRule' => $alertRuleB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->deleteJson("/api/projects/{$projectB->uuid}/alert-rules/{$alertRuleB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// WebhookSources
// ─────────────────────────────────────────────────────────────────────────────

it('cannot list webhook sources belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/webhook-sources")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot show a webhook source belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'webhookSource' => $webhookSourceB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/webhook-sources/{$webhookSourceB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Notifications
// ─────────────────────────────────────────────────────────────────────────────

it('cannot list notifications belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/notifications")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('cannot show a notification belonging to a different organization', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    ['project' => $projectB, 'notification' => $notificationB] = makeTenantResources($orgB);

    $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/notifications/{$notificationB->uuid}")
        ->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});
