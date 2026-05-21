<?php

use App\Providers\AppServiceProvider;
use App\Providers\EventServiceProvider;

return [
    AppServiceProvider::class,
    EventServiceProvider::class,
    \App\Providers\MetricsServiceProvider::class,
];
