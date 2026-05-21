<?php

use App\Models\Organization;
use App\Models\Project;
use App\Models\WebhookSource;
use App\Pipeline\HandlerResult;
use App\Pipeline\Handlers\DeduplicationHandler;
use App\Pipeline\WebhookContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    // Clear the array cache between tests to prevent cross-test contamination
    \Illuminate\Support\Facades\Cache::flush();
});

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build a WebhookContext with a real Project and WebhookSource for deduplication tests.
 */
function makeDeduplicationContext(array $payload = ['event' => 'test']): WebhookContext
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    app()->forgetInstance(Organization::class);

    return new WebhookContext($project, $webhookSource, $payload);
}

// ─────────────────────────────────────────────────────────────────────────────
// Cache miss → CONTINUE + key stored
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE and stores cache key on a cache miss', function () {
    $context = makeDeduplicationContext();
    $handler = new DeduplicationHandler();

    $result = $handler->handle($context);

    expect($result)->toBe(HandlerResult::CONTINUE);

    $cacheKey = $handler->buildCacheKey($context);
    expect(Cache::has($cacheKey))->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// Cache hit → QUIT
// ─────────────────────────────────────────────────────────────────────────────

it('returns QUIT on a cache hit (duplicate payload)', function () {
    $context = makeDeduplicationContext();
    $handler = new DeduplicationHandler();

    // First call — stores the key
    $firstResult = $handler->handle($context);
    expect($firstResult)->toBe(HandlerResult::CONTINUE);

    // Second call — cache hit
    $secondResult = $handler->handle($context);
    expect($secondResult)->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Different payloads produce different cache keys
// ─────────────────────────────────────────────────────────────────────────────

it('treats different payloads as distinct (no false deduplication)', function () {
    $context1 = makeDeduplicationContext(['event' => 'alpha']);
    $context2 = makeDeduplicationContext(['event' => 'beta']);
    $handler  = new DeduplicationHandler();

    $result1 = $handler->handle($context1);
    $result2 = $handler->handle($context2);

    expect($result1)->toBe(HandlerResult::CONTINUE);
    expect($result2)->toBe(HandlerResult::CONTINUE);
});

// ─────────────────────────────────────────────────────────────────────────────
// Property 2: Deduplication is idempotent within the TTL window
// Feature: alert-hub, Property 2: Deduplication is idempotent within the TTL window
// Validates: Requirements 9.5, 9.6
// ─────────────────────────────────────────────────────────────────────────────

it('property 2: running the handler twice with the same payload only stores one cache entry', function () {
    $iterations = 100;

    for ($i = 0; $i < $iterations; $i++) {
        $payload = [
            'event'     => 'event_' . bin2hex(random_bytes(4)),
            'iteration' => $i,
            'value'     => random_int(1, 100000),
        ];

        $context = makeDeduplicationContext($payload);
        $handler = new DeduplicationHandler();

        // First run — should CONTINUE and store key
        $firstResult = $handler->handle($context);
        expect($firstResult)->toBe(HandlerResult::CONTINUE, "Iteration {$i}: first run should CONTINUE");

        // Second run — should QUIT (duplicate)
        $secondResult = $handler->handle($context);
        expect($secondResult)->toBe(HandlerResult::QUIT, "Iteration {$i}: second run should QUIT");

        // Third run — still QUIT
        $thirdResult = $handler->handle($context);
        expect($thirdResult)->toBe(HandlerResult::QUIT, "Iteration {$i}: third run should still QUIT");
    }
})->group('property');
