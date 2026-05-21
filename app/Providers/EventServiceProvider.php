<?php

namespace App\Providers;

use App\Events\NotificationCreated;
use App\Listeners\CheckEscalation;
use App\Listeners\UpdateSubscriberStats;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * UpdateSubscriberStats is registered first to ensure it runs before
     * CheckEscalation, which reads the updated notification_count.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        NotificationCreated::class => [
            UpdateSubscriberStats::class,
            CheckEscalation::class,
        ],
    ];
}
