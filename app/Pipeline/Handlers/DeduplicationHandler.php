<?php

namespace App\Pipeline\Handlers;

use App\Pipeline\HandlerInterface;
use App\Pipeline\HandlerResult;
use App\Pipeline\WebhookContext;
use Illuminate\Support\Facades\Cache;

class DeduplicationHandler implements HandlerInterface
{
    /**
     * TTL for deduplication cache keys (5 minutes).
     */
    private const TTL_SECONDS = 300;

    /**
     * Handle the incoming webhook context.
     *
     * Computes a cache key from the project UUID, source key, and serialized payload.
     * Returns QUIT if the key already exists (duplicate within TTL window).
     * Stores the key and returns CONTINUE on a cache miss.
     */
    public function handle(WebhookContext $context): HandlerResult
    {
        $cacheKey = $this->buildCacheKey($context);

        if (Cache::has($cacheKey)) {
            return HandlerResult::QUIT;
        }

        Cache::put($cacheKey, true, self::TTL_SECONDS);

        return HandlerResult::CONTINUE;
    }

    /**
     * Build the deduplication cache key.
     *
     * Key: md5(project_uuid . source_key . serialize(payload))
     */
    public function buildCacheKey(WebhookContext $context): string
    {
        return md5(
            $context->project->uuid
            . $context->webhookSource->source_key
            . serialize($context->payload)
        );
    }
}
