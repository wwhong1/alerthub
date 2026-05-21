<?php

use App\Models\AlertRule;
use App\Models\Notification;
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
function makeProjectForNotificationTest(Organization $org, array $attributes = []): Project
{
    app()->instance(Organization::class, $org);
    $project = Project::factory()->forOrganization($org)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $project;
}

/**
 * Create a Subscriber for a given Project, bypassing TenantScope.
 */
function makeSubscriberForNotificationTest(Organization $org, Project $project, array $attributes = []): Subscriber
{
    app()->instance(Organization::class, $org);
    $subscriber = Subscriber::factory()->forProject($project)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $subscriber;
}

/**
 * Create an AlertRule for a given Project, bypassing TenantScope.
 */
function makeAlertRuleForNotificationTest(Organization $org, Project $project, array $attributes = []): AlertRule
{
    app()->instance(Organization::class, $org);
    $alertRule = AlertRule::factory()->forProject($project)->create($attributes);
    app()->forgetInstance(Organization::class);

    return $alertRule;
}

/**
 * Create a Notification for a given Project/Subscriber/AlertRule, bypassing TenantScope.
 */
function makeNotification(
    Organization $org,
    Project $project,
    Subscriber $subscriber,
    AlertRule $alertRule,
    array $attributes = []
): Notification {
    app()->instance(Organization::class, $org);
    $notification = Notification::factory()
        ->forProject($project)
        ->forSubscriber($subscriber)
        ->forAlertRule($alertRule)
        ->create($attributes);
    app()->forgetInstance(Organization::class);

    return $notification;
}

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/notifications — paginated list
// ─────────────────────────────────────────────────────────────────────────────

it('returns paginated list of notifications with data, links, and meta keys', function () {
    $org        = Organization::factory()->create();
    $project    = makeProjectForNotificationTest($org);
    $subscriber = makeSubscriberForNotificationTest($org, $project);
    $alertRule  = makeAlertRuleForNotificationTest($org, $project);

    makeNotification($org, $project, $subscriber, $alertRule);
    makeNotification($org, $project, $subscriber, $alertRule);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/notifications");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data'  => [['uuid', 'status', 'payload', 'created_at', 'updated_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta'  => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('meta.total'))->toBe(2);
});

it('returns only notifications belonging to the specified project', function () {
    $org      = Organization::factory()->create();
    $project1 = makeProjectForNotificationTest($org);
    $project2 = makeProjectForNotificationTest($org);

    $subscriber1 = makeSubscriberForNotificationTest($org, $project1);
    $alertRule1  = makeAlertRuleForNotificationTest($org, $project1);
    $subscriber2 = makeSubscriberForNotificationTest($org, $project2);
    $alertRule2  = makeAlertRuleForNotificationTest($org, $project2);

    makeNotification($org, $project1, $subscriber1, $alertRule1);
    makeNotification($org, $project2, $subscriber2, $alertRule2);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project1->uuid}/notifications");

    $response->assertStatus(200);
    expect($response->json('meta.total'))->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /api/projects/{project}/notifications/{uuid} — show
// ─────────────────────────────────────────────────────────────────────────────

it('returns notification data on show', function () {
    $org          = Organization::factory()->create();
    $project      = makeProjectForNotificationTest($org);
    $subscriber   = makeSubscriberForNotificationTest($org, $project);
    $alertRule    = makeAlertRuleForNotificationTest($org, $project);
    $notification = makeNotification($org, $project, $subscriber, $alertRule, ['status' => 'sent']);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/notifications/{$notification->uuid}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => ['uuid', 'status', 'payload', 'created_at', 'updated_at'],
        ])
        ->assertJsonPath('data.uuid', $notification->uuid)
        ->assertJsonPath('data.status', 'sent');
});

it('returns 404 when notification is not found', function () {
    $org     = Organization::factory()->create();
    $project = makeProjectForNotificationTest($org);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/notifications/non-existent-uuid");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

it('returns 404 when accessing a notification belonging to a different organization (tenant scoping)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $projectB    = makeProjectForNotificationTest($orgB);
    $subscriberB = makeSubscriberForNotificationTest($orgB, $projectB);
    $alertRuleB  = makeAlertRuleForNotificationTest($orgB, $projectB);
    $notifB      = makeNotification($orgB, $projectB, $subscriberB, $alertRuleB);

    $response = $this->withToken($orgA->api_token)
        ->getJson("/api/projects/{$projectB->uuid}/notifications/{$notifB->uuid}");

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET ?includes=subscriber,alert_rule — eager-loading
// ─────────────────────────────────────────────────────────────────────────────

it('eager-loads subscriber and alert_rule when ?includes=subscriber,alert_rule is present', function () {
    $org          = Organization::factory()->create();
    $project      = makeProjectForNotificationTest($org);
    $subscriber   = makeSubscriberForNotificationTest($org, $project, ['email' => 'sub@example.com']);
    $alertRule    = makeAlertRuleForNotificationTest($org, $project, ['name' => 'Test Rule']);
    $notification = makeNotification($org, $project, $subscriber, $alertRule);

    $response = $this->withToken($org->api_token)
        ->getJson("/api/projects/{$project->uuid}/notifications?includes=subscriber,alert_rule");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                [
                    'uuid',
                    'status',
                    'payload',
                    'created_at',
                    'updated_at',
                    'subscriber' => ['uuid', 'email'],
                    'alert_rule' => ['uuid', 'name'],
                ],
            ],
        ]);

    expect($response->json('data.0.subscriber.email'))->toBe('sub@example.com');
    expect($response->json('data.0.alert_rule.name'))->toBe('Test Rule');
});
