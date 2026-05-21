<?php

namespace App\Pipeline;

use App\Models\AlertRule;
use App\Models\Project;
use App\Models\Subscriber;
use App\Models\WebhookSource;

class WebhookContext
{
    public function __construct(
        public readonly Project $project,
        public readonly WebhookSource $webhookSource,
        public readonly array $payload,
        public ?Subscriber $subscriber = null,
        public ?AlertRule $alertRule = null,
    ) {}

    /**
     * Return a new instance with the given subscriber bound.
     */
    public function withSubscriber(Subscriber $subscriber): self
    {
        return new self(
            $this->project,
            $this->webhookSource,
            $this->payload,
            $subscriber,
            $this->alertRule,
        );
    }

    /**
     * Return a new instance with the given alert rule bound.
     */
    public function withAlertRule(AlertRule $alertRule): self
    {
        return new self(
            $this->project,
            $this->webhookSource,
            $this->payload,
            $this->subscriber,
            $alertRule,
        );
    }
}
