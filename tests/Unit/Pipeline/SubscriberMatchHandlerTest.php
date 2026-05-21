<?php

use App\Models\Organization;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;
use App\Pipeline\HandlerResult;
use App\Pipeline\Handlers\SubscriberMatchHandler;
use App\Pipeline\WebhookContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build a full setup: org, project, webhookSource, and optionally a subscriber.
 *
 * @return array{project: Project, webhookSource: WebhookSource, subscriber: ?Subscriber}
 */
function makeSubscriberMatchSetup(?array $subscriberAttributes = null): array
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    $subscriber = null;
    if ($subscriberAttributes !== null) {
        $subscriber = Subscriber::factory()->forProject($project)->create($subscriberAttributes);
    }

    app()->forgetInstance(Organization::class);

    return compact('project', 'webhookSource', 'subscriber');
}

// ─────────────────────────────────────────────────────────────────────────────
// Matching by email → CONTINUE with subscriber set
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE and sets subscriber when email matches', function () {
    $setup = makeSubscriberMatchSetup(['email' => 'alice@example.com']);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['email' => 'alice@example.com'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::CONTINUE);
    expect($context->subscriber)->not->toBeNull();
    expect($context->subscriber->email)->toBe('alice@example.com');
});

// ─────────────────────────────────────────────────────────────────────────────
// Matching by external_id → CONTINUE with subscriber set
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE and sets subscriber when external_id matches', function () {
    $setup = makeSubscriberMatchSetup([
        'email'       => 'bob@example.com',
        'external_id' => 'ext-123',
    ]);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['external_id' => 'ext-123'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::CONTINUE);
    expect($context->subscriber)->not->toBeNull();
    expect($context->subscriber->external_id)->toBe('ext-123');
});

// ─────────────────────────────────────────────────────────────────────────────
// No match → QUIT
// ─────────────────────────────────────────────────────────────────────────────

it('returns QUIT when no subscriber matches the payload', function () {
    $setup = makeSubscriberMatchSetup(['email' => 'existing@example.com']);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['email' => 'nonexistent@example.com'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
    expect($context->subscriber)->toBeNull();
});

it('returns QUIT when payload has no email or external_id', function () {
    $setup = makeSubscriberMatchSetup(['email' => 'existing@example.com']);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['event' => 'something_else'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
});

it('returns QUIT when no subscribers exist in the project', function () {
    $setup = makeSubscriberMatchSetup(); // no subscriber created

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['email' => 'anyone@example.com'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Cross-project isolation: subscriber in different project is not matched
// ─────────────────────────────────────────────────────────────────────────────

it('does not match a subscriber belonging to a different project', function () {
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project1 = Project::factory()->forOrganization($org)->create();
    $project2 = Project::factory()->forOrganization($org)->create();

    $webhookSource = WebhookSource::factory()->forProject($project1)->create();

    // Subscriber belongs to project2
    Subscriber::factory()->forProject($project2)->create(['email' => 'shared@example.com']);

    app()->forgetInstance(Organization::class);

    $context = new WebhookContext(
        $project1,
        $webhookSource,
        ['email' => 'shared@example.com'],
    );

    $handler = new SubscriberMatchHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Property 7: SubscriberMatchHandler resolves by email or external_id
// Feature: alert-hub, Property 7: SubscriberMatchHandler resolves by email or external_id
// Validates: Requirements 9.8
// ─────────────────────────────────────────────────────────────────────────────

it('property 7: resolves matching subscribers and rejects non-matching across many random inputs', function () {
    $iterations = 100;

    for ($i = 0; $i < $iterations; $i++) {
        $org = Organization::factory()->create();
        app()->instance(Organization::class, $org);

        $project       = Project::factory()->forOrganization($org)->create();
        $webhookSource = WebhookSource::factory()->forProject($project)->create();

        $email      = 'user_' . bin2hex(random_bytes(6)) . '@example.com';
        $externalId = 'ext_' . bin2hex(random_bytes(6));

        $subscriber = Subscriber::factory()->forProject($project)->create([
            'email'       => $email,
            'external_id' => $externalId,
        ]);

        app()->forgetInstance(Organization::class);

        $handler = new SubscriberMatchHandler();

        // --- Match by email ---
        $ctxEmail  = new WebhookContext($project, $webhookSource, ['email' => $email]);
        $resultEmail = $handler->handle($ctxEmail);
        expect($resultEmail)->toBe(HandlerResult::CONTINUE, "Iteration {$i}: email match should CONTINUE");
        expect($ctxEmail->subscriber?->id)->toBe($subscriber->id, "Iteration {$i}: wrong subscriber resolved by email");

        // --- Match by external_id ---
        $ctxExtId  = new WebhookContext($project, $webhookSource, ['external_id' => $externalId]);
        $resultExtId = $handler->handle($ctxExtId);
        expect($resultExtId)->toBe(HandlerResult::CONTINUE, "Iteration {$i}: external_id match should CONTINUE");
        expect($ctxExtId->subscriber?->id)->toBe($subscriber->id, "Iteration {$i}: wrong subscriber resolved by external_id");

        // --- No match ---
        $ctxNoMatch = new WebhookContext($project, $webhookSource, ['email' => 'nomatch_' . $i . '@example.com']);
        $resultNoMatch = $handler->handle($ctxNoMatch);
        expect($resultNoMatch)->toBe(HandlerResult::QUIT, "Iteration {$i}: non-matching email should QUIT");
    }
})->group('property');
