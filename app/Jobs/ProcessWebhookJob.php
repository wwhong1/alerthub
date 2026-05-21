<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\WebhookSource;
use App\Pipeline\Pipeline;
use App\Pipeline\WebhookContext;
use App\Pipeline\Handlers\DeduplicationHandler;
use App\Pipeline\Handlers\NotificationDispatchHandler;
use App\Pipeline\Handlers\RuleEvaluationHandler;
use App\Pipeline\Handlers\SubscriberMatchHandler;
use App\Pipeline\Handlers\ValidationHandler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessWebhookJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * The maximum number of attempts.
     *
     * @var int
     */
    public int $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly Project $project,
        public readonly WebhookSource $webhookSource,
        public readonly array $payload,
    ) {
        $this->onQueue('webhooks');
    }

    /**
     * The unique ID for this job (prevents duplicate dispatch).
     */
    public function uniqueId(): string
    {
        return md5($this->project->uuid . serialize($this->payload));
    }

    /**
     * The backoff schedule in seconds.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $context = new WebhookContext($this->project, $this->webhookSource, $this->payload);

        $pipeline = new Pipeline([
            new DeduplicationHandler(),
            new ValidationHandler(),
            new SubscriberMatchHandler(),
            new RuleEvaluationHandler(),
            new NotificationDispatchHandler(),
        ]);

        $pipeline->run($context);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessWebhookJob failed', [
            'project_uuid' => $this->project->uuid,
            'source_key'   => $this->webhookSource->source_key,
            'error'        => $exception->getMessage(),
        ]);
    }
}
