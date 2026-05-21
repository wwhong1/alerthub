<?php

namespace App\Providers;

use App\AlertMetrics\DigestScheduler;
use App\AlertMetrics\EngagementScorer;
use App\AlertMetrics\MetricsAggregator;
use App\AlertMetrics\SubscriberResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the AlertMetrics legacy module components as singletons.
 * Does NOT modify or replace any core service bindings.
 */
class MetricsServiceProvider extends ServiceProvider
{
    /**
     * Register AlertMetrics services as singletons.
     */
    public function register(): void
    {
        $this->app->singleton(SubscriberResolver::class, fn () => new SubscriberResolver());
        $this->app->singleton(MetricsAggregator::class, fn () => new MetricsAggregator());
        $this->app->singleton(DigestScheduler::class, fn () => new DigestScheduler());
        $this->app->singleton(EngagementScorer::class, fn () => new EngagementScorer());
    }
}
