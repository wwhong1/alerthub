<?php

// Feature: alert-hub, Property 4: Subscriber stats accurately reflect Notification history

use App\Events\NotificationCreated;
use App\Listeners\CheckEscalation;
use App\Listeners\UpdateSubscriberStats;
use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a full set of fixtures (org, project, subscriber, alertRule, notification)
 * bypassing TenantScope during factory creation.
 */
function makeEventFixtures(array $alertRuleAttributes = [], array $subscriberAttributes = []): array
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project    = Project::factory()->forOrganization($org)->create();
    $subscriber = Subscriber::factory()->forProject($project)->create($subscriberAttributes);
    $alertRule  = AlertRule::factory()->forProject($project)->create(array_merge([
        'conditions'           => [['field' => 'event', 'operator' => '=', 'value' => 'test']],
        'is_active'            => true,
        'escalation_threshold' => null,
    ], $alertRuleAttributes));

    $notification = Notification::factory()
        ->forProject($project)
        ->forSubscriber($subscriber)
        ->forAlertRule($alertRule)
        ->create(['status' => 'pending']);

    app()->forgetInstance(Organization::class);

    return compact('org', 'project', 'subscriber', 'alertRule', 'notification');
}

// ─────────────────────────────────────────────────────────────────────────────
// UpdateSubscriberStats listener
// ─────────────────────────────────────────────────────────────────────────────

it('UpdateSubscriberStats increments notification_count by 1', function () {
    ['subscriber' => $subscriber, 'notification' => $notification] = makeEventFixtures(
        subscriberAttributes: ['notification_count' => 0],
    );

    expect($subscriber->notification_count)->toBe(0);

    $listener = new UpdateSubscriberStats();
    $listener->handle(new NotificationCreated($notification));

    $subscriber->refresh();
    expect($subscriber->notification_count)->toBe(1);
});

it('UpdateSubscriberStats sets last_notified_at to now', function () {
    ['subscriber' => $subscriber, 'notification' => $notification] = makeEventFixtures();

    expect($subscriber->last_notified_at)->toBeNull();

    $listener = new UpdateSubscriberStats();
    $listener->handle(new NotificationCreated($notification));

    $subscriber->refresh();
    expect($subscriber->last_notified_at)->not->toBeNull();
});

it('UpdateSubscriberStats increments count correctly across multiple calls', function () {
    ['subscriber' => $subscriber, 'notification' => $notification] = makeEventFixtures();

    $listener = new UpdateSubscriberStats();

    $listener->handle(new NotificationCreated($notification));
    $listener->handle(new NotificationCreated($notification));
    $listener->handle(new NotificationCreated($notification));

    $subscriber->refresh();
    expect($subscriber->notification_count)->toBe(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// CheckEscalation listener
// ─────────────────────────────────────────────────────────────────────────────

it('CheckEscalation logs a warning when notification_count exceeds escalation_threshold', function () {
    Log::spy();

    // Set subscriber count to 5, threshold to 3 → should log
    ['subscriber' => $subscriber, 'notification' => $notification] = makeEventFixtures(
        alertRuleAttributes: ['escalation_threshold' => 3],
        subscriberAttributes: ['notification_count' => 5],
    );

    $listener = new CheckEscalation();
    $listener->handle(new NotificationCreated($notification));

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Escalation threshold exceeded', \Mockery::on(function (array $context) use ($subscriber) {
            return $context['subscriber_uuid'] === $subscriber->uuid
                && $context['notification_count'] === 5
                && $context['escalation_threshold'] === 3;
        }));
});

it('CheckEscalation does NOT log when notification_count equals escalation_threshold', function () {
    Log::spy();

    // Count = threshold → should NOT log (must be strictly greater)
    ['notification' => $notification] = makeEventFixtures(
        alertRuleAttributes: ['escalation_threshold' => 5],
        subscriberAttributes: ['notification_count' => 5],
    );

    $listener = new CheckEscalation();
    $listener->handle(new NotificationCreated($notification));

    Log::shouldNotHaveReceived('warning');
});

it('CheckEscalation does NOT log when notification_count is below escalation_threshold', function () {
    Log::spy();

    ['notification' => $notification] = makeEventFixtures(
        alertRuleAttributes: ['escalation_threshold' => 10],
        subscriberAttributes: ['notification_count' => 3],
    );

    $listener = new CheckEscalation();
    $listener->handle(new NotificationCreated($notification));

    Log::shouldNotHaveReceived('warning');
});

it('CheckEscalation does NOT log when escalation_threshold is null', function () {
    Log::spy();

    ['notification' => $notification] = makeEventFixtures(
        alertRuleAttributes: ['escalation_threshold' => null],
        subscriberAttributes: ['notification_count' => 999],
    );

    $listener = new CheckEscalation();
    $listener->handle(new NotificationCreated($notification));

    Log::shouldNotHaveReceived('warning');
});

// ─────────────────────────────────────────────────────────────────────────────
// Listener registration order
// ─────────────────────────────────────────────────────────────────────────────

it('UpdateSubscriberStats fires before CheckEscalation when event is dispatched', function () {
    Log::spy();

    // Set threshold to 0 so CheckEscalation will log after UpdateSubscriberStats increments count
    ['notification' => $notification] = makeEventFixtures(
        alertRuleAttributes: ['escalation_threshold' => 0],
        subscriberAttributes: ['notification_count' => 0],
    );

    // Dispatch the real event — listeners should fire in registered order
    event(new NotificationCreated($notification));

    // If UpdateSubscriberStats ran first, count is now 1 > threshold 0 → warning logged at least once
    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('EventServiceProvider registers UpdateSubscriberStats as first listener for NotificationCreated', function () {
    // Verify the $listen map directly from the provider class definition
    $listenMap = (new \ReflectionClass(\App\Providers\EventServiceProvider::class))
        ->getProperty('listen')
        ->getDefaultValue();

    expect($listenMap)->toHaveKey(\App\Events\NotificationCreated::class);

    $registeredListeners = $listenMap[\App\Events\NotificationCreated::class];

    expect($registeredListeners[0])->toBe(\App\Listeners\UpdateSubscriberStats::class);
    expect($registeredListeners[1])->toBe(\App\Listeners\CheckEscalation::class);
});

// ─────────────────────────────────────────────────────────────────────────────
// Property 4: Subscriber stats accurately reflect Notification history
// Feature: alert-hub, Property 4: Subscriber stats accurately reflect Notification history
// Validates: Requirements 11.4, 11.5
// ─────────────────────────────────────────────────────────────────────────────

it('property 4: notification_count equals N after N notifications and last_notified_at is set', function () {
    $iterations = 5;

    for ($i = 0; $i < $iterations; $i++) {
        $org = Organization::factory()->create();
        app()->instance(Organization::class, $org);

        $project    = Project::factory()->forOrganization($org)->create();
        $subscriber = Subscriber::factory()->forProject($project)->create([
            'notification_count' => 0,
            'last_notified_at'   => null,
        ]);
        $alertRule = AlertRule::factory()->forProject($project)->create([
            'escalation_threshold' => null,
        ]);

        $n = random_int(1, 10);

        $lastNotification = null;
        for ($j = 0; $j < $n; $j++) {
            $notification = Notification::factory()
                ->forProject($project)
                ->forSubscriber($subscriber)
                ->forAlertRule($alertRule)
                ->create(['status' => 'pending']);

            $lastNotification = $notification;

            // Fire the event — UpdateSubscriberStats listener will increment count
            $updateListener = new UpdateSubscriberStats();
            $updateListener->handle(new NotificationCreated($notification));
        }

        app()->forgetInstance(Organization::class);

        $subscriber->refresh();

        // notification_count must equal N
        expect($subscriber->notification_count)->toBe($n,
            "Iteration {$i}: expected notification_count = {$n}, got {$subscriber->notification_count}"
        );

        // last_notified_at must be set
        expect($subscriber->last_notified_at)->not->toBeNull(
            "Iteration {$i}: last_notified_at should be set after {$n} notifications"
        );
    }
})->group('property');

it('property 4: escalation warning fires when notification_count exceeds threshold', function () {
    Log::spy();

    $threshold = 3;

    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project    = Project::factory()->forOrganization($org)->create();
    $subscriber = Subscriber::factory()->forProject($project)->create(['notification_count' => 0]);
    $alertRule  = AlertRule::factory()->forProject($project)->create([
        'escalation_threshold' => $threshold,
    ]);

    app()->forgetInstance(Organization::class);

    $updateListener = new UpdateSubscriberStats();
    $checkListener  = new CheckEscalation();

    // Fire threshold+1 notifications — escalation should trigger on the last one
    for ($j = 0; $j <= $threshold; $j++) {
        $notification = Notification::factory()
            ->forProject($project)
            ->forSubscriber($subscriber)
            ->forAlertRule($alertRule)
            ->create(['status' => 'pending']);

        $event = new NotificationCreated($notification);
        $updateListener->handle($event);
        $checkListener->handle($event);
    }

    // After threshold+1 notifications, count = threshold+1 > threshold → warning logged
    Log::shouldHaveReceived('warning')->atLeast()->once();
})->group('property');
