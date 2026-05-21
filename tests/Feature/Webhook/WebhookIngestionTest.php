<?php

use App\Jobs\ProcessWebhookJob;
use App\Models\Organization;
use App\Models\Project;
use App\Models\WebhookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Create a full webhook setup (org, project, webhookSource) bypassing TenantScope.
 *
 * @return array{0: Organization, 1: Project, 2: WebhookSource}
 */
function makeWebhookSetup(array $sourceAttributes = []): array
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);
    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create(
        array_merge(['is_active' => true], $sourceAttributes)
    );
    app()->forgetInstance(Organization::class);

    return [$org, $project, $webhookSource];
}

// ─────────────────────────────────────────────────────────────────────────────
// Basic ingestion — 202 + job dispatched
// ─────────────────────────────────────────────────────────────────────────────

it('returns 202 and dispatches ProcessWebhookJob for a valid payload', function () {
    Queue::fake();

    [, $project, $webhookSource] = makeWebhookSetup();

    $response = $this->postJson(
        "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
        ['event' => 'test', 'data' => ['key' => 'value']]
    );

    $response->assertStatus(202)
        ->assertJson(['message' => 'Accepted']);

    Queue::assertPushed(ProcessWebhookJob::class);
});

// ─────────────────────────────────────────────────────────────────────────────
// Inactive source → 422
// ─────────────────────────────────────────────────────────────────────────────

it('returns 422 when the webhook source is inactive', function () {
    Queue::fake();

    [, $project, $webhookSource] = makeWebhookSetup(['is_active' => false]);

    $response = $this->postJson(
        "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
        ['event' => 'test']
    );

    $response->assertStatus(422)
        ->assertJson(['message' => 'Webhook source is inactive']);

    Queue::assertNothingPushed();
});

// ─────────────────────────────────────────────────────────────────────────────
// Signature verification
// ─────────────────────────────────────────────────────────────────────────────

it('returns 401 when the signature is invalid', function () {
    Queue::fake();

    [, $project, $webhookSource] = makeWebhookSetup(['signing_secret' => 'my-secret']);

    $response = $this->withHeaders(['X-Hub-Signature-256' => 'sha256=invalidsignature'])
        ->postJson(
            "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
            ['event' => 'test']
        );

    $response->assertStatus(401)
        ->assertJson(['message' => 'Invalid signature']);

    Queue::assertNothingPushed();
});

it('returns 202 when the signature is valid', function () {
    Queue::fake();

    $secret = 'my-signing-secret';
    [, $project, $webhookSource] = makeWebhookSetup(['signing_secret' => $secret]);

    $body      = json_encode(['event' => 'test', 'data' => ['id' => 42]]);
    $signature = 'sha256=' . hash_hmac('sha256', $body, $secret);

    $response = $this->call(
        'POST',
        "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
        [],
        [],
        [],
        [
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
            'CONTENT_TYPE'             => 'application/json',
        ],
        $body
    );

    $response->assertStatus(202)
        ->assertJson(['message' => 'Accepted']);

    Queue::assertPushed(ProcessWebhookJob::class);
});

it('returns 401 when signature header is missing but signing_secret is set', function () {
    Queue::fake();

    [, $project, $webhookSource] = makeWebhookSetup(['signing_secret' => 'secret']);

    $response = $this->postJson(
        "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
        ['event' => 'test']
    );

    $response->assertStatus(401)
        ->assertJson(['message' => 'Invalid signature']);

    Queue::assertNothingPushed();
});

// ─────────────────────────────────────────────────────────────────────────────
// Not found cases
// ─────────────────────────────────────────────────────────────────────────────

it('returns 404 when the project does not exist', function () {
    Queue::fake();

    $response = $this->postJson(
        '/api/webhooks/non-existent-uuid/some-source-key',
        ['event' => 'test']
    );

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);

    Queue::assertNothingPushed();
});

it('returns 404 when the source_key does not exist for the project', function () {
    Queue::fake();

    [, $project] = makeWebhookSetup();

    $response = $this->postJson(
        "/api/webhooks/{$project->uuid}/non-existent-source-key",
        ['event' => 'test']
    );

    $response->assertStatus(404)
        ->assertJson(['message' => 'Not Found']);

    Queue::assertNothingPushed();
});

// ─────────────────────────────────────────────────────────────────────────────
// Property 5: Webhook signature verification rejects tampered payloads
// Feature: alert-hub, Property 5: Webhook signature verification rejects tampered payloads
// Validates: Requirements 8.5, 8.6
// ─────────────────────────────────────────────────────────────────────────────

it('property 5: rejects tampered payloads and accepts correct signatures across many random inputs', function () {
    Queue::fake();

    $secret = 'property-test-secret-' . bin2hex(random_bytes(8));
    [, $project, $webhookSource] = makeWebhookSetup(['signing_secret' => $secret]);

    $iterations = 100;

    for ($i = 0; $i < $iterations; $i++) {
        // Generate a random payload
        $payload = json_encode([
            'event'     => 'event_' . bin2hex(random_bytes(4)),
            'timestamp' => time() + $i,
            'data'      => ['value' => random_int(1, 100000)],
        ]);

        // --- Correct signature should be accepted ---
        $correctSig = 'sha256=' . hash_hmac('sha256', $payload, $secret);

        $acceptResponse = $this->call(
            'POST',
            "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
            [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $correctSig, 'CONTENT_TYPE' => 'application/json'],
            $payload
        );

        expect($acceptResponse->status())->toBe(202, "Iteration {$i}: correct signature should yield 202");

        // --- Tampered payload (flip one byte) should be rejected ---
        $tamperedPayload = $payload . 'X';
        $rejectResponse  = $this->call(
            'POST',
            "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
            [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $correctSig, 'CONTENT_TYPE' => 'application/json'],
            $tamperedPayload
        );

        expect($rejectResponse->status())->toBe(401, "Iteration {$i}: tampered payload should yield 401");

        // --- Wrong signature should be rejected ---
        $wrongSig         = 'sha256=' . hash_hmac('sha256', $payload, $secret . '_wrong');
        $wrongSigResponse = $this->call(
            'POST',
            "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
            [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $wrongSig, 'CONTENT_TYPE' => 'application/json'],
            $payload
        );

        expect($wrongSigResponse->status())->toBe(401, "Iteration {$i}: wrong signature should yield 401");
    }
})->group('property');

// ─────────────────────────────────────────────────────────────────────────────
// Property 6: Inactive WebhookSource rejects all payloads
// Feature: alert-hub, Property 6: Inactive WebhookSource rejects all payloads
// Validates: Requirements 8.4
// ─────────────────────────────────────────────────────────────────────────────

it('property 6: inactive webhook source rejects all payloads regardless of content', function () {
    Queue::fake();

    [, $project, $webhookSource] = makeWebhookSetup(['is_active' => false]);

    $iterations = 100;

    for ($i = 0; $i < $iterations; $i++) {
        // Random payload content
        $payload = [
            'event'     => 'event_' . bin2hex(random_bytes(4)),
            'iteration' => $i,
            'data'      => array_fill(0, random_int(0, 5), random_int(1, 1000)),
        ];

        $response = $this->postJson(
            "/api/webhooks/{$project->uuid}/{$webhookSource->source_key}",
            $payload
        );

        expect($response->status())->toBe(422, "Iteration {$i}: inactive source should always yield 422");
        expect($response->json('message'))->toBe('Webhook source is inactive', "Iteration {$i}: message mismatch");
    }

    Queue::assertNothingPushed();
})->group('property');
