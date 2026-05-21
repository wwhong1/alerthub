<?php

use Illuminate\Support\Facades\Route;

// Webhook ingestion — no auth middleware
Route::post('/webhooks/{project_uuid}/{source_key}', [\App\Http\Controllers\WebhookController::class, 'ingest']);

// Organization registration — no auth required (bootstrapping: creates the first tenant)
Route::post('/organizations', [\App\Http\Controllers\OrganizationController::class, 'store']);

// Authenticated API routes — require tenant middleware
Route::middleware('tenant')->group(function () {
    // Organizations (read/update/delete require an existing token)
    Route::apiResource('organizations', \App\Http\Controllers\OrganizationController::class)->except(['store']);

    // Projects
    Route::apiResource('projects', \App\Http\Controllers\ProjectController::class);

    // Nested resources under projects
    Route::apiResource('projects.subscribers', \App\Http\Controllers\SubscriberController::class);
    Route::apiResource('projects.alert-rules', \App\Http\Controllers\AlertRuleController::class);
    Route::apiResource('projects.webhook-sources', \App\Http\Controllers\WebhookSourceController::class);
    Route::apiResource('projects.notifications', \App\Http\Controllers\NotificationController::class)->only(['index', 'show']);
});
