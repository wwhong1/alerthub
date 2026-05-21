<?php

namespace App\Jobs;

use App\Models\Notification;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendNotificationJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * The maximum number of attempts.
     *
     * @var int
     */
    public int $tries = 5;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly Notification $notification,
    ) {
        $this->onQueue('notifications');
    }

    /**
     * The unique ID for this job (prevents duplicate delivery).
     */
    public function uniqueId(): string
    {
        return $this->notification->uuid;
    }

    /**
     * The backoff schedule in seconds.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [5, 15, 30, 60, 120];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Notification::withoutGlobalScopes()
            ->where('id', $this->notification->id)
            ->update(['status' => 'sent']);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Notification::withoutGlobalScopes()
            ->where('id', $this->notification->id)
            ->update(['status' => 'failed']);

        Log::error('SendNotificationJob failed', [
            'notification_uuid' => $this->notification->uuid,
            'error'             => $exception->getMessage(),
        ]);
    }
}
