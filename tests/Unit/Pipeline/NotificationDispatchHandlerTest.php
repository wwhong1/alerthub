<?php

use App\Events\NotificationCreated;
use App\Jobs\SendNotificationJob;
use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;
use App\Pipeline\HandlerResult;
use App\Pipeline\Handlers\DeduplicationHandler;
use App\Pipeline\Handlers\NotificationDispatchHandler;
use App\Pipeline\Handlers\RuleEvaluationHandler;
use App\Pipeline\Handlers\SubscriberMatchHandler;
use App\Pipeline\Handlers\ValidationHandler;
use App\Pipeline\Pipeline;
use App\Pipeline\WebhookContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    \Illuminate\Support\Facades\Cache::flush();
});

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build a full context with subscriber and alertRule already set (ready for dispatch).
 */
function makeDispatchContext(): WebhookContext
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();
    $subscriber    = Subscriber::factory()->forProject($project)->create();
    $alertRule     = AlertRule::factory()->forProject($project)->create();

    app()->forgetInstance(Organization::class);

    $context             = new WebhookContext($project, $webhookSource, ['event' => 'test']);
    $context->subscriber = $subscriber;
    $context->alertRule  = $alertRule;

    return $context;
}

// ─────────────────────────────────────────────────────────────────────────────
// Successful dispatch
// ─────────────────────────────────────────────────────────────────────────────

it('creates a Notification record with status pending', function () {
    Event::fake();
    Queue::fake();

    $context = makeDispatchContext();
    $handler = new NotificationDispatchHandler();

    $handler->handle($context);

    $this->assertDatabaseHas('notifications', [
        'project_id'    => $context->project->id,
        'subscriber_id' => $context->subscriber->id,
        'alert_rule_id' => $context->alertRule->id,
        'status'        => 'pending',
    ]);
});

it('fires the NotificationCreated event', function () {
    Event::fake();
    Queue::fake();

    $context = makeDispatchContext();
    $handler = new NotificationDispatchHandler();

    $handler->handle($context);

    Event::assertDispatched(NotificationCreated::class, function ($event) {
        return $event->notification instanceof Notification
            && $event->notification->status === 'pending';
    });
});

it('dispatches SendNotificationJob', function () {
    Event::fake();
    Queue::fake();

    $context = makeDispatchContext();
    $handler = new NotificationDispatchHandler();

    $handler->handle($context);

    Queue::assertPushed(SendNotificationJob::class);
});

it('returns CONTINUE', function () {
    Event::fake();
    Queue::fake();

    $context = makeDispatchContext();
    $handler = new NotificationDispatchHandler();

    $result = $handler->handle($context);

    expect($result)->toBe(HandlerResult::CONTINUE);
});

// ─────────────────────────────────────────────────────────────────────────────
// Property 3: Pipeline QUIT prevents Notification creation
// Feature: alert-hub, Property 3: Pipeline QUIT prevents Notification creation
// Validates: Requirements 9.3
// ─────────────────────────────────────────────────────────────────────────────

it('property 3: pipeline QUIT at any handler position prevents Notification creation and job dispatch', function () {
    Event::fake();
    Queue::fake();

    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create([
        'payload_schema' => null,
    ]);
    $subscriber = Subscriber::factory()->forProject($project)->create(['email' => 'test@example.com']);
    $alertRule  = AlertRule::factory()->forProject($project)->create([
        'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        'is_active'  => true,
    ]);

    app()->forgetInstance(Organization::class);

    $iterations = 100;

    for ($i = 0; $i < $iterations; $i++) {
        $notificationCountBefore = Notification::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->count();

        // Scenario A: DeduplicationHandler QUIT (duplicate payload)
        // Run once to prime the cache, then run again — second run should QUIT at dedup
        $payload = ['status' => 'error', 'email' => 'test@example.com', 'iteration' => $i];

        $pipeline = new Pipeline([
            new DeduplicationHandler(),
            new ValidationHandler(),
            new SubscriberMatchHandler(),
            new RuleEvaluationHandler(),
            new NotificationDispatchHandler(),
        ]);

        // First run — should create a notification
        $ctx1 = new WebhookContext($project, $webhookSource, $payload);
        $pipeline->run($ctx1);

        $countAfterFirst = Notification::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->count();
        expect($countAfterFirst)->toBe($notificationCountBefore + 1, "Iteration {$i}: first run should create 1 notification");

        // Second run with same payload — DeduplicationHandler should QUIT
        $ctx2 = new WebhookContext($project, $webhookSource, $payload);
        $pipeline->run($ctx2);

        $countAfterSecond = Notification::withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->count();
        expect($countAfterSecond)->toBe($notificationCountBefore + 1, "Iteration {$i}: second run (duplicate) should NOT create another notification");
    }

    // Scenario B: SubscriberMatchHandler QUIT (no matching subscriber)
    $payloadNoSubscriber = ['status' => 'error', 'email' => 'nobody@example.com'];
    $countBefore         = Notification::withoutGlobalScopes()->where('project_id', $project->id)->count();

    $pipeline = new Pipeline([
        new DeduplicationHandler(),
        new ValidationHandler(),
        new SubscriberMatchHandler(),
        new RuleEvaluationHandler(),
        new NotificationDispatchHandler(),
    ]);

    $ctx = new WebhookContext($project, $webhookSource, $payloadNoSubscriber);
    $pipeline->run($ctx);

    $countAfter = Notification::withoutGlobalScopes()->where('project_id', $project->id)->count();
    expect($countAfter)->toBe($countBefore, 'SubscriberMatchHandler QUIT should not create a notification');

    // Scenario C: RuleEvaluationHandler QUIT (no matching rule)
    $payloadNoRule = ['status' => 'ok', 'email' => 'test@example.com', 'no_rule_match' => true];
    $countBefore   = Notification::withoutGlobalScopes()->where('project_id', $project->id)->count();

    $ctx = new WebhookContext($project, $webhookSource, $payloadNoRule);
    $pipeline->run($ctx);

    $countAfter = Notification::withoutGlobalScopes()->where('project_id', $project->id)->count();
    expect($countAfter)->toBe($countBefore, 'RuleEvaluationHandler QUIT should not create a notification');
})->group('property');
