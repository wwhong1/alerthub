<?php

use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a pending Notification for testing.
 */
function makePendingNotification(): Notification
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project      = Project::factory()->forOrganization($org)->create();
    $notification = Notification::factory()->forProject($project)->create([
        'status' => 'pending',
    ]);

    app()->forgetInstance(Organization::class);

    return $notification;
}

// ─────────────────────────────────────────────────────────────────────────────
// Job configuration
// ─────────────────────────────────────────────────────────────────────────────

it('is configured with 5 max attempts', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);

    expect($job->tries)->toBe(5);
});

it('is configured with backoff [5, 15, 30, 60, 120]', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);

    expect($job->backoff())->toBe([5, 15, 30, 60, 120]);
});

it('is dispatched to the notifications queue', function () {
    Queue::fake();

    $notification = makePendingNotification();

    SendNotificationJob::dispatch($notification);

    Queue::assertPushedOn('notifications', SendNotificationJob::class);
});

it('uses the notification uuid as the unique ID', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);

    expect($job->uniqueId())->toBe($notification->uuid);
});

// ─────────────────────────────────────────────────────────────────────────────
// Successful execution — updates status to sent
// ─────────────────────────────────────────────────────────────────────────────

it('updates notification status to sent on successful execution', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);

    $job->handle();

    $this->assertDatabaseHas('notifications', [
        'id'     => $notification->id,
        'status' => 'sent',
    ]);
});

it('does not change other notification fields on successful execution', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);

    $job->handle();

    $refreshed = Notification::withoutGlobalScopes()->find($notification->id);
    expect($refreshed->uuid)->toBe($notification->uuid);
    expect($refreshed->project_id)->toBe($notification->project_id);
});

// ─────────────────────────────────────────────────────────────────────────────
// failed() — updates status to failed and logs
// ─────────────────────────────────────────────────────────────────────────────

it('failed() updates notification status to failed', function () {
    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);
    $exception    = new \RuntimeException('Delivery failed');

    $job->failed($exception);

    $this->assertDatabaseHas('notifications', [
        'id'     => $notification->id,
        'status' => 'failed',
    ]);
});

it('failed() logs the notification uuid and error message', function () {
    Log::spy();

    $notification = makePendingNotification();
    $job          = new SendNotificationJob($notification);
    $exception    = new \RuntimeException('Delivery failed');

    $job->failed($exception);

    Log::shouldHaveReceived('error')
        ->once()
        ->with('SendNotificationJob failed', \Mockery::on(function (array $context) use ($notification, $exception) {
            return $context['notification_uuid'] === $notification->uuid
                && $context['error'] === $exception->getMessage();
        }));
});

it('failed() updates status to failed even when notification was previously sent', function () {
    $notification = makePendingNotification();

    // Simulate a partial success scenario
    Notification::withoutGlobalScopes()
        ->where('id', $notification->id)
        ->update(['status' => 'sent']);

    $job       = new SendNotificationJob($notification);
    $exception = new \RuntimeException('Unexpected failure');

    $job->failed($exception);

    $this->assertDatabaseHas('notifications', [
        'id'     => $notification->id,
        'status' => 'failed',
    ]);
});
