<?php

// Feature: alert-hub, Property 8: API responses always include required structural keys and ISO 8601 timestamps

use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * ISO 8601 timestamp regex — matches e.g. 2025-01-15T10:30:00+00:00 or 2025-01-15T10:30:00Z
 */
const ISO8601_REGEX = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/';

/**
 * Assert that every non-null timestamp value in a flat data array matches ISO 8601.
 */
function assertTimestampsAreIso8601(array $data, string $context = ''): void
{
    $timestampFields = ['created_at', 'updated_at', 'deleted_at', 'last_notified_at'];

    foreach ($timestampFields as $field) {
        if (array_key_exists($field, $data) && $data[$field] !== null) {
            expect($data[$field])->toMatch(
                ISO8601_REGEX,
                "Field '{$field}' in {$context} is not ISO 8601: {$data[$field]}"
            );
        }
    }
}

/**
 * Helper: create a full set of resources for one org, bypassing TenantScope.
 */
function createResourceSet(): array
{
    $org = Organization::factory()->create();

    app()->instance(Organization::class, $org);

    $project    = Project::factory()->forOrganization($org)->create();
    $subscriber = Subscriber::factory()->forProject($project)->create();
    $alertRule  = AlertRule::factory()->forProject($project)->create();
    $notification = Notification::factory()
        ->forProject($project)
        ->forSubscriber($subscriber)
        ->forAlertRule($alertRule)
        ->create();

    app()->forgetInstance(Organization::class);

    return compact('org', 'project', 'subscriber', 'alertRule', 'notification');
}

/**
 * Property 8: API responses always include required structural keys and ISO 8601 timestamps.
 *
 * For any resource returned by a single-resource endpoint, the response SHALL include a `data` key.
 * For any resource returned by a list endpoint, the response SHALL include `data`, `links`, and `meta` keys.
 * For any resource containing timestamp fields, all timestamp values SHALL conform to ISO 8601 format.
 *
 * Validates: Requirements 13.1, 13.2, 13.7
 */
it('verifies API response structure and ISO 8601 timestamps across random resources', function () {
    $iterations = 5;

    for ($i = 0; $i < $iterations; $i++) {
        ['org' => $org, 'project' => $project, 'subscriber' => $subscriber,
         'alertRule' => $alertRule, 'notification' => $notification] = createResourceSet();

        $token = $org->api_token;

        // ── Single-resource endpoints: must have `data` key ───────────────

        // Organization show
        $orgResponse = $this->withToken($token)
            ->getJson("/api/organizations/{$org->uuid}");
        $orgResponse->assertStatus(200)->assertJsonStructure(['data']);
        assertTimestampsAreIso8601($orgResponse->json('data'), "Organization[{$i}]");

        // Project show
        $projectResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}");
        $projectResponse->assertStatus(200)->assertJsonStructure(['data']);
        assertTimestampsAreIso8601($projectResponse->json('data'), "Project[{$i}]");

        // Subscriber show
        $subscriberResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/subscribers/{$subscriber->uuid}");
        $subscriberResponse->assertStatus(200)->assertJsonStructure(['data']);
        assertTimestampsAreIso8601($subscriberResponse->json('data'), "Subscriber[{$i}]");

        // AlertRule show
        $alertRuleResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/alert-rules/{$alertRule->uuid}");
        $alertRuleResponse->assertStatus(200)->assertJsonStructure(['data']);
        assertTimestampsAreIso8601($alertRuleResponse->json('data'), "AlertRule[{$i}]");

        // Notification show
        $notificationResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/notifications/{$notification->uuid}");
        $notificationResponse->assertStatus(200)->assertJsonStructure(['data']);
        assertTimestampsAreIso8601($notificationResponse->json('data'), "Notification[{$i}]");

        // ── List endpoints: must have `data`, `links`, and `meta` keys ────

        // Projects list
        $projectsListResponse = $this->withToken($token)
            ->getJson('/api/projects');
        $projectsListResponse->assertStatus(200)
            ->assertJsonStructure(['data', 'links', 'meta']);
        foreach ($projectsListResponse->json('data') as $idx => $item) {
            assertTimestampsAreIso8601($item, "Projects list item[{$i}][{$idx}]");
        }

        // Subscribers list
        $subscribersListResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/subscribers");
        $subscribersListResponse->assertStatus(200)
            ->assertJsonStructure(['data', 'links', 'meta']);
        foreach ($subscribersListResponse->json('data') as $idx => $item) {
            assertTimestampsAreIso8601($item, "Subscribers list item[{$i}][{$idx}]");
        }

        // AlertRules list
        $alertRulesListResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/alert-rules");
        $alertRulesListResponse->assertStatus(200)
            ->assertJsonStructure(['data', 'links', 'meta']);
        foreach ($alertRulesListResponse->json('data') as $idx => $item) {
            assertTimestampsAreIso8601($item, "AlertRules list item[{$i}][{$idx}]");
        }

        // Notifications list
        $notificationsListResponse = $this->withToken($token)
            ->getJson("/api/projects/{$project->uuid}/notifications");
        $notificationsListResponse->assertStatus(200)
            ->assertJsonStructure(['data', 'links', 'meta']);
        foreach ($notificationsListResponse->json('data') as $idx => $item) {
            assertTimestampsAreIso8601($item, "Notifications list item[{$i}][{$idx}]");
        }
    }
});
