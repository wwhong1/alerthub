<?php

namespace App\Pipeline;

use App\Pipeline\Handlers\NotificationDispatchHandler;

class Pipeline
{
    public function __construct(private array $handlers) {}

    /**
     * Run the pipeline with the given context.
     *
     * Handlers are executed in order. Each handler may:
     *   - Return CONTINUE  → advance to the next handler
     *   - Return QUIT      → stop immediately, no notification created
     *   - Return SKIP_TO_DISPATCH → skip remaining handlers, run NotificationDispatchHandler only
     *
     * Handlers may mutate $context->subscriber and $context->alertRule in-place.
     * Exceptions are re-thrown to allow the calling job to retry.
     */
    public function run(WebhookContext $context): void
    {
        $dispatchHandler  = null;
        $regularHandlers  = [];

        foreach ($this->handlers as $handler) {
            if ($handler instanceof NotificationDispatchHandler) {
                $dispatchHandler = $handler;
            } else {
                $regularHandlers[] = $handler;
            }
        }

        foreach ($regularHandlers as $handler) {
            $result = $handler->handle($context);

            if ($result === HandlerResult::QUIT) {
                return;
            }

            if ($result === HandlerResult::SKIP_TO_DISPATCH) {
                if ($dispatchHandler !== null) {
                    $dispatchHandler->handle($context);
                }
                return;
            }

            // HandlerResult::CONTINUE — proceed to next handler
        }

        // All regular handlers returned CONTINUE — run dispatch handler
        if ($dispatchHandler !== null) {
            $dispatchHandler->handle($context);
        }
    }
}
