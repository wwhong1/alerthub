<?php

use App\Models\Organization;
use App\Models\Project;
use App\Models\WebhookSource;
use App\Pipeline\HandlerResult;
use App\Pipeline\Handlers\ValidationHandler;
use App\Pipeline\WebhookContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build a WebhookContext with a given payload_schema and payload.
 */
function makeValidationContext(array $payload, ?array $schema = null): WebhookContext
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create([
        'payload_schema' => $schema,
    ]);

    app()->forgetInstance(Organization::class);

    return new WebhookContext($project, $webhookSource, $payload);
}

// ─────────────────────────────────────────────────────────────────────────────
// No schema → CONTINUE
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE when no schema is defined', function () {
    $context = makeValidationContext(['event' => 'test'], null);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::CONTINUE);
});

it('returns CONTINUE when schema is an empty array', function () {
    $context = makeValidationContext(['event' => 'test'], []);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::CONTINUE);
});

// ─────────────────────────────────────────────────────────────────────────────
// Valid payload → CONTINUE
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE when payload satisfies required fields (JSON Schema style)', function () {
    $schema  = ['required' => ['email', 'event']];
    $payload = ['email' => 'user@example.com', 'event' => 'signup'];
    $context = makeValidationContext($payload, $schema);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::CONTINUE);
});

it('returns CONTINUE when payload satisfies flat required field list', function () {
    $schema  = ['email', 'event'];
    $payload = ['email' => 'user@example.com', 'event' => 'signup', 'extra' => 'ok'];
    $context = makeValidationContext($payload, $schema);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::CONTINUE);
});

// ─────────────────────────────────────────────────────────────────────────────
// Invalid payload → QUIT
// ─────────────────────────────────────────────────────────────────────────────

it('returns QUIT when payload is missing a required field (JSON Schema style)', function () {
    $schema  = ['required' => ['email', 'event']];
    $payload = ['email' => 'user@example.com']; // missing 'event'
    $context = makeValidationContext($payload, $schema);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::QUIT);
});

it('returns QUIT when payload is missing a required field (flat list style)', function () {
    $schema  = ['email', 'event'];
    $payload = ['event' => 'signup']; // missing 'email'
    $context = makeValidationContext($payload, $schema);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::QUIT);
});

it('returns QUIT when payload is completely empty but schema requires fields', function () {
    $schema  = ['required' => ['email']];
    $payload = [];
    $context = makeValidationContext($payload, $schema);
    $handler = new ValidationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::QUIT);
});
