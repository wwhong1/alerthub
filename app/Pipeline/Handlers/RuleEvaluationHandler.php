<?php

namespace App\Pipeline\Handlers;

use App\Models\AlertRule;
use App\Pipeline\HandlerInterface;
use App\Pipeline\HandlerResult;
use App\Pipeline\WebhookContext;

class RuleEvaluationHandler implements HandlerInterface
{
    /**
     * Handle the incoming webhook context.
     *
     * Evaluates all active AlertRules for the Project against the payload conditions.
     * A rule matches if ALL of its conditions are satisfied.
     *
     * Returns QUIT if no rule matches.
     * Sets $context->alertRule and returns CONTINUE when a rule matches.
     */
    public function handle(WebhookContext $context): HandlerResult
    {
        $matchedRule = $this->findMatchingRule($context);

        if ($matchedRule === null) {
            return HandlerResult::QUIT;
        }

        $context->alertRule = $matchedRule;

        return HandlerResult::CONTINUE;
    }

    /**
     * Find the first active AlertRule for the Project whose conditions all match the payload.
     */
    private function findMatchingRule(WebhookContext $context): ?AlertRule
    {
        $rules = AlertRule::withoutGlobalScopes()
            ->where('project_id', $context->project->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get();

        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $context->payload)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Check whether all conditions of a rule are satisfied by the payload.
     *
     * Each condition is: ['field' => string, 'operator' => string, 'value' => mixed]
     * Supported operators: =, !=, >, <, >=, <=, contains
     */
    private function ruleMatches(AlertRule $rule, array $payload): bool
    {
        $conditions = $rule->conditions ?? [];

        if (empty($conditions)) {
            return false;
        }

        foreach ($conditions as $condition) {
            if (!$this->conditionMatches($condition, $payload)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate a single condition against the payload.
     */
    private function conditionMatches(array $condition, array $payload): bool
    {
        $field    = $condition['field']    ?? null;
        $operator = $condition['operator'] ?? '=';
        $expected = $condition['value']    ?? null;

        if ($field === null) {
            return false;
        }

        // Support dot-notation for nested fields
        $actual = data_get($payload, $field);

        return match ($operator) {
            '='        => $actual == $expected,
            '!='       => $actual != $expected,
            '>'        => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            '<'        => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            '>='       => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            '<='       => is_numeric($actual) && is_numeric($expected) && $actual <= $expected,
            'contains' => is_string($actual) && str_contains($actual, (string) $expected),
            default    => false,
        };
    }
}
