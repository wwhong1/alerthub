<?php

use App\Jobs\ProcessWebhookJob;
use App\Jobs\SendNotificationJob;
use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a fully wired project with subscriber, alert rule, and webhook source
 * so the pipeline can run end-to-end and reach NotificationDispatchHandler.
 */
function makeProcessWebhookJobFixtures(): array
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create([
        'source_key'     => 'test-source',
        'is_active'      => true,
        'payload_schema' => null,
    ]);
    $subscriber = Subscriber::factory()->forProject($project)->create([
        'email' => 'user@example.com',
    ]);
    $alertRule = AlertRule::factory()->forProject($project)->create([
        'conditions' => [['field' => 'event', 'operator' => '=', 'value' => 'alert']],
        'is_active'  => true,
    ]);

    app()->forgetInstance(Organization::class);

    return compact('project', 'webhookSource', 'subscriber', 'alertRule');
}

// ─────────────────────────────────────────────────────────────────────────────
// Job configuration
// ─────────────────────────────────────────────────────────────────────────────

it('is configured with 3 max attempts', function () {
    $org           = Organization::factory()->create();
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    $job = new ProcessWebhookJob($project, $webhookSource, ['event' => 'test']);

    expect($job->tries)->toBe(3);
});

it('is configured with backoff [10, 30, 60]', function () {
    $org           = Organization::factory()->create();
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    $job = new ProcessWebhookJob($project, $webhookSource, ['event' => 'test']);

    expect($job->backoff())->toBe([10, 30, 60]);
});

it('is dispatched to the webhooks queue', function () {
    Queue::fake();

    $org           = Organization::factory()->create();
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    ProcessWebhookJob::dispatch($project, $webhookSource, ['event' => 'test']);

    Queue::assertPushedOn('webhooks', ProcessWebhookJob::class);
});

it('generates a unique ID from project uuid and payload hash', function () {
    $org           = Organization::factory()->create();
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    $payload = ['event' => 'test'];
    $job     = new ProcessWebhookJob($project, $webhookSource, $payload);

    $expectedId = md5($project->uuid . serialize($payload));
    expect($job->uniqueId())->toBe($expectedId);
});

// ─────────────────────────────────────────────────────────────────────────────
// Successful execution — pipeline runs and dispatches SendNotificationJob
// ─────────────────────────────────────────────────────────────────────────────

it('dispatches SendNotificationJob when pipeline completes successfully', function () {
    Queue::fake();

    ['project' => $project, 'webhookSource' => $webhookSource] = makeProcessWebhookJobFixtures();

    $payload = ['event' => 'alert', 'email' => 'user@example.com'];
    $job     = new ProcessWebhookJob($project, $webhookSource, $payload);
    $job->handle();

    Queue::assertPushed(SendNotificationJob::class);
});

it('creates a Notification record when pipeline completes successfully', function () {
    Queue::fake();

    ['project' => $project, 'webhookSource' => $webhookSource] = makeProcessWebhookJobFixtures();

    $payload = ['event' => 'alert', 'email' => 'user@example.com'];
    $job     = new ProcessWebhookJob($project, $webhookSource, $payload);
    $job->handle();

    $this->assertDatabaseHas('notifications', [
        'project_id' => $project->id,
        'status'     => 'pending',
    ]);
});

it('does not dispatch SendNotificationJob when pipeline QUITs (no matching subscriber)', function () {
    Queue::fake();

    ['project' => $project, 'webhookSource' => $webhookSource] = makeProcessWebhookJobFixtures();

    // Payload with an email that doesn't match any subscriber
    $payload = ['event' => 'alert', 'email' => 'nobody@example.com'];
    $job     = new ProcessWebhookJob($project, $webhookSource, $payload);
    $job->handle();

    Queue::assertNotPushed(SendNotificationJob::class);
});

// ─────────────────────────────────────────────────────────────────────────────
// failed() — logs correctly
// ─────────────────────────────────────────────────────────────────────────────

it('failed() logs the project uuid, source key, and error message', function () {
    Log::spy();

    $org           = Organization::factory()->create();
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create([
        'source_key' => 'my-source',
    ]);

    $job       = new ProcessWebhookJob($project, $webhookSource, ['event' => 'test']);
    $exception = new \RuntimeException('Something went wrong');

    $job->failed($exception);

    Log::shouldHaveReceived('error')
        ->once()
        ->with('ProcessWebhookJob failed', \Mockery::on(function (array $context) use ($project, $webhookSource, $exception) {
            return $context['project_uuid'] === $project->uuid
                && $context['source_key'] === $webhookSource->source_key
                && $context['error'] === $exception->getMessage();
        }));
});
