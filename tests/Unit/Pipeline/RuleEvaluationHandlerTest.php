<?php

use App\Models\AlertRule;
use App\Models\Organization;
use App\Models\Project;
use App\Models\WebhookSource;
use App\Pipeline\HandlerResult;
use App\Pipeline\Handlers\RuleEvaluationHandler;
use App\Pipeline\WebhookContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build a project + webhookSource, optionally creating alert rules.
 *
 * @return array{project: Project, webhookSource: WebhookSource}
 */
function makeRuleEvaluationSetup(): array
{
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project       = Project::factory()->forOrganization($org)->create();
    $webhookSource = WebhookSource::factory()->forProject($project)->create();

    app()->forgetInstance(Organization::class);

    return compact('project', 'webhookSource');
}

// ─────────────────────────────────────────────────────────────────────────────
// Matching rule → CONTINUE with alertRule set
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE and sets alertRule when a rule matches', function () {
    $setup = makeRuleEvaluationSetup();

    $rule = AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        'is_active'  => true,
    ]);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'error'],
    );

    $handler = new RuleEvaluationHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::CONTINUE);
    expect($context->alertRule)->not->toBeNull();
    expect($context->alertRule->id)->toBe($rule->id);
});

// ─────────────────────────────────────────────────────────────────────────────
// No matching rule → QUIT
// ─────────────────────────────────────────────────────────────────────────────

it('returns QUIT when no active rule matches the payload', function () {
    $setup = makeRuleEvaluationSetup();

    AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        'is_active'  => true,
    ]);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'ok'], // does not match 'error'
    );

    $handler = new RuleEvaluationHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
    expect($context->alertRule)->toBeNull();
});

it('returns QUIT when there are no alert rules for the project', function () {
    $setup = makeRuleEvaluationSetup();

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'error'],
    );

    $handler = new RuleEvaluationHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
});

it('returns QUIT when the only matching rule is inactive', function () {
    $setup = makeRuleEvaluationSetup();

    AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        'is_active'  => false,
    ]);

    $context = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'error'],
    );

    $handler = new RuleEvaluationHandler();
    $result  = $handler->handle($context);

    expect($result)->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Multiple conditions — ALL must match
// ─────────────────────────────────────────────────────────────────────────────

it('returns CONTINUE only when ALL conditions in a rule are satisfied', function () {
    $setup = makeRuleEvaluationSetup();

    AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [
            ['field' => 'status', 'operator' => '=', 'value' => 'error'],
            ['field' => 'severity', 'operator' => '>=', 'value' => 5],
        ],
        'is_active' => true,
    ]);

    // Both conditions satisfied
    $ctxMatch = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'error', 'severity' => 7],
    );
    expect((new RuleEvaluationHandler())->handle($ctxMatch))->toBe(HandlerResult::CONTINUE);

    // Only first condition satisfied
    $ctxPartial = new WebhookContext(
        $setup['project'],
        $setup['webhookSource'],
        ['status' => 'error', 'severity' => 3],
    );
    expect((new RuleEvaluationHandler())->handle($ctxPartial))->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Operator coverage
// ─────────────────────────────────────────────────────────────────────────────

it('evaluates != operator correctly', function () {
    $setup = makeRuleEvaluationSetup();

    AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [['field' => 'status', 'operator' => '!=', 'value' => 'ok']],
        'is_active'  => true,
    ]);

    $ctxMatch = new WebhookContext($setup['project'], $setup['webhookSource'], ['status' => 'error']);
    expect((new RuleEvaluationHandler())->handle($ctxMatch))->toBe(HandlerResult::CONTINUE);

    $ctxNoMatch = new WebhookContext($setup['project'], $setup['webhookSource'], ['status' => 'ok']);
    expect((new RuleEvaluationHandler())->handle($ctxNoMatch))->toBe(HandlerResult::QUIT);
});

it('evaluates contains operator correctly', function () {
    $setup = makeRuleEvaluationSetup();

    AlertRule::factory()->forProject($setup['project'])->create([
        'conditions' => [['field' => 'message', 'operator' => 'contains', 'value' => 'critical']],
        'is_active'  => true,
    ]);

    $ctxMatch = new WebhookContext($setup['project'], $setup['webhookSource'], ['message' => 'This is a critical error']);
    expect((new RuleEvaluationHandler())->handle($ctxMatch))->toBe(HandlerResult::CONTINUE);

    $ctxNoMatch = new WebhookContext($setup['project'], $setup['webhookSource'], ['message' => 'Everything is fine']);
    expect((new RuleEvaluationHandler())->handle($ctxNoMatch))->toBe(HandlerResult::QUIT);
});

// ─────────────────────────────────────────────────────────────────────────────
// Cross-project isolation
// ─────────────────────────────────────────────────────────────────────────────

it('does not match alert rules belonging to a different project', function () {
    $org = Organization::factory()->create();
    app()->instance(Organization::class, $org);

    $project1 = Project::factory()->forOrganization($org)->create();
    $project2 = Project::factory()->forOrganization($org)->create();

    $webhookSource = WebhookSource::factory()->forProject($project1)->create();

    // Rule belongs to project2
    AlertRule::factory()->forProject($project2)->create([
        'conditions' => [['field' => 'status', 'operator' => '=', 'value' => 'error']],
        'is_active'  => true,
    ]);

    app()->forgetInstance(Organization::class);

    $context = new WebhookContext($project1, $webhookSource, ['status' => 'error']);
    $handler = new RuleEvaluationHandler();

    expect($handler->handle($context))->toBe(HandlerResult::QUIT);
});
