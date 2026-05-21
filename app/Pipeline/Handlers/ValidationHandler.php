<?php

namespace App\Pipeline\Handlers;

use App\Pipeline\HandlerInterface;
use App\Pipeline\HandlerResult;
use App\Pipeline\WebhookContext;

class ValidationHandler implements HandlerInterface
{
    /**
     * Handle the incoming webhook context.
     *
     * Validates the payload against the schema defined on the WebhookSource.
     * If no schema is defined, returns CONTINUE immediately.
     * If the payload fails validation, returns QUIT.
     * If the payload passes validation, returns CONTINUE.
     *
     * Schema format: an array of required field names, e.g.:
     *   ['required' => ['email', 'event']]
     * or a flat list of required keys:
     *   ['email', 'event']
     */
    public function handle(WebhookContext $context): HandlerResult
    {
        $schema = $context->webhookSource->payload_schema;

        // No schema defined — always pass
        if (empty($schema)) {
            return HandlerResult::CONTINUE;
        }

        if (!$this->validatePayload($context->payload, $schema)) {
            return HandlerResult::QUIT;
        }

        return HandlerResult::CONTINUE;
    }

    /**
     * Validate the payload against the schema.
     *
     * Supports a simple key-based validation:
     *   - If schema has a 'required' key (array), all listed fields must be present in payload.
     *   - If schema is a flat array of strings, all listed fields must be present in payload.
     */
    private function validatePayload(array $payload, array $schema): bool
    {
        // Support JSON Schema-style: {'required': ['field1', 'field2']}
        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $field) {
                if (!array_key_exists($field, $payload)) {
                    return false;
                }
            }
            return true;
        }

        // Support flat list of required keys: ['field1', 'field2']
        foreach ($schema as $key => $value) {
            if (is_int($key) && is_string($value)) {
                // Flat list of required field names
                if (!array_key_exists($value, $payload)) {
                    return false;
                }
            }
        }

        return true;
    }
}
