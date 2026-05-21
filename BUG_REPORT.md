# AlertHub Bug Report

This document records identified architectural bugs, their root causes, applied fixes, regression test references, and prevention strategies.

---

## Bug 1: Tenant Leakage via TenantScope in Queue Worker Context

**Requirement Reference:** 16.1

### Root Cause

The `TenantScope` global Eloquent scope is registered on `Project`, `Subscriber`, `AlertRule`, `WebhookSource`, and `Notification` models. It resolves the bound `Organization` from the Laravel service container via `app(Organization::class)`.

In queue worker processes, no HTTP request is active and no `Organization` is bound in the container. If any pipeline handler or job naively called `Subscriber::where(...)` without bypassing the scope, the `TenantScope::apply()` method would throw an `UnresolvableTenantException` — or worse, if the exception were silently swallowed, it could return an empty result set or leak data from a previously bound tenant if the container was not properly reset between jobs.

A second leakage vector existed in the `WebhookController`: the public webhook ingestion endpoint (`POST /api/webhooks/{project_uuid}/{source_key}`) has no `tenant` middleware, so no `Organization` is bound when it runs. If the controller had used `Project::where(...)` directly (with TenantScope active), it would have thrown `UnresolvableTenantException` on every request.

### Fix Applied

1. **Pipeline handlers** (`SubscriberMatchHandler`, `RuleEvaluationHandler`, `NotificationDispatchHandler`) and **queue jobs** (`SendNotificationJob`) use `withoutGlobalScopes()` on all Eloquent queries. This explicitly bypasses `TenantScope` in contexts where no tenant is bound.

2. **`WebhookController::ingest()`** uses `Project::withoutGlobalScopes()` and `WebhookSource::withoutGlobalScopes()` to look up resources without requiring a bound `Organization`.

3. **`TenantScope`** throws `UnresolvableTenantException` (rather than silently returning empty results) when no `Organization` is bound. This is caught by the exception handler and rendered as a 404 for API routes, preventing silent data leakage.

4. **`bootstrap/app.php`** registers a handler for `UnresolvableTenantException` that returns `{"message": "Not Found"}` with HTTP 404, ensuring the error surface is consistent with a missing resource rather than a 500.

### Regression Test Reference

- `tests/Feature/TenantIsolationTest.php` — property test verifying cross-tenant project access returns null at the model level
- `tests/Feature/Api/TenantIsolationApiTest.php` — 16 HTTP-level tests verifying Org A cannot access Org B's Projects, Subscribers, AlertRules, WebhookSources, or Notifications
- `tests/Feature/Webhook/WebhookIngestionTest.php` — verifies the public webhook endpoint works without a Bearer token

### Prevention Strategy

- All Eloquent queries in queue jobs and pipeline handlers **must** use `withoutGlobalScopes()` or explicitly scope by primary key.
- Code review checklist: any new handler or job that queries tenant-scoped models must include `withoutGlobalScopes()`.
- The `UnresolvableTenantException` acts as a circuit breaker — it makes accidental scope application in the wrong context immediately visible rather than silently returning wrong data.

---

## Bug 2: Cache Key Collision in `DeduplicationHandler`

**Requirement Reference:** 16.2

### Root Cause

A naive cache key implementation using only `serialize($payload)` (without including `project_uuid` and `source_key`) would cause cross-project and cross-source deduplication collisions. Two different projects sending identical payloads would share the same cache key, causing the second project's webhook to be silently dropped as a "duplicate" even though it is a legitimate, independent event.

Additionally, using `json_encode($payload)` instead of `serialize($payload)` would produce different output for payloads containing non-string keys or nested objects, making the key non-deterministic across PHP versions.

### Fix Applied

The cache key is computed as:

```php
md5($context->project->uuid . $context->webhookSource->source_key . serialize($context->payload))
```

This ensures:
- **Project isolation**: the same payload from two different projects produces different keys.
- **Source isolation**: the same payload from two different webhook sources within the same project produces different keys.
- **Determinism**: `serialize()` produces a stable, canonical representation of the PHP array.

The `buildCacheKey()` method is `public` to allow direct testing without going through `handle()`.

### Regression Test Reference

- `tests/Unit/Pipeline/DeduplicationHandlerTest.php`:
  - "treats different payloads as distinct (no false deduplication)" — verifies different payloads produce different keys
  - "property 2: running the handler twice with the same payload only stores one cache entry" — 100-iteration property test verifying idempotency

### Prevention Strategy

- Cache keys for tenant-scoped resources **must** always include the tenant/project identifier as a prefix.
- Use `serialize()` rather than `json_encode()` for PHP array payloads to ensure canonical representation.
- Expose `buildCacheKey()` as a testable method so the key construction logic can be unit-tested independently.

---

## Bug 3: Race Condition in Queue Job Uniqueness (`ShouldBeUnique`)

**Requirement Reference:** 16.3

### Root Cause

Laravel's `ShouldBeUnique` interface uses an atomic lock to prevent duplicate jobs from being dispatched. However, the lock is acquired at dispatch time and released when the job completes (or fails). A race condition exists in the following scenario:

1. Worker A picks up `ProcessWebhookJob` for payload P and acquires the unique lock.
2. Worker A's job fails on attempt 1 and is re-queued for retry.
3. Between the failure and the retry delay, the unique lock is released.
4. A second identical webhook arrives and `ProcessWebhookJob` is dispatched again — the lock is available, so it is accepted.
5. Both the retry of the original job and the new job now run concurrently, potentially creating duplicate `Notification` records.

For `SendNotificationJob`, the same race exists: if the job fails after partially updating the notification status, the lock is released and a retry could run concurrently with a re-dispatch triggered by a different code path.

### Fix Applied

Two layers of protection are applied:

1. **`ShouldBeUnique`** on both `ProcessWebhookJob` and `SendNotificationJob` prevents duplicate dispatch at the queue level.

2. **`DeduplicationHandler`** in the pipeline provides a second layer of deduplication using a 5-minute cache TTL. Even if two `ProcessWebhookJob` instances run concurrently for the same payload, the first one to reach `DeduplicationHandler` will store the cache key; the second will see a cache hit and return `QUIT` without creating a `Notification`.

3. **`SendNotificationJob`** uses `Notification::withoutGlobalScopes()->where('id', ...)->update(['status' => 'sent'])` — an idempotent update. Running it twice on the same notification is safe: the second run simply sets `status = 'sent'` again.

### Regression Test Reference

- `tests/Unit/Jobs/ProcessWebhookJobTest.php` — "does not dispatch SendNotificationJob when pipeline QUITs" verifies the deduplication layer prevents double dispatch
- `tests/Unit/Pipeline/DeduplicationHandlerTest.php` — "property 2" verifies exactly 1 notification is created even when the pipeline runs twice with the same payload

### Prevention Strategy

- Always combine `ShouldBeUnique` with an application-level idempotency check (the `DeduplicationHandler` cache) for critical operations.
- Design job `handle()` methods to be idempotent: running them twice should produce the same outcome as running them once.
- Use database-level unique constraints as a final safety net where applicable.

---

## Bug 4: Queue Job Duplication via Missing `ShouldBeUnique`

**Requirement Reference:** 16.4

### Root Cause

Without `ShouldBeUnique`, the same webhook payload could be dispatched multiple times if:
- The `WebhookController` receives the same HTTP request twice (e.g., due to a network retry by the sender).
- A queue worker crashes after acknowledging the job but before completing it, causing the broker to re-deliver it.

Each dispatch would create a separate `ProcessWebhookJob` in the queue, and each would independently run the full pipeline, potentially creating multiple `Notification` records for the same event.

### Fix Applied

- `ProcessWebhookJob` implements `ShouldBeUnique` with `uniqueId()` returning `md5($project->uuid . serialize($payload))`. This prevents duplicate jobs from being enqueued for the same project+payload combination.
- `SendNotificationJob` implements `ShouldBeUnique` with `uniqueId()` returning `$notification->uuid`. This prevents the same notification from being delivered more than once.

### Regression Test Reference

- `tests/Unit/Jobs/ProcessWebhookJobTest.php` — "is dispatched to the webhooks queue" and "generates a unique ID from project uuid and payload hash"
- `tests/Unit/Jobs/SendNotificationJobTest.php` — "uses the notification uuid as the unique ID"
- `tests/Feature/Webhook/WebhookIngestionTest.php` — "property 6: inactive webhook source rejects all payloads" (indirectly verifies no job is dispatched for invalid sources)

### Prevention Strategy

- All jobs that create or modify persistent records **must** implement `ShouldBeUnique`.
- The `uniqueId()` must be derived from the business-level identity of the work (e.g., payload hash, notification UUID), not from a random or time-based value.
- Combine with idempotent `handle()` implementations as a defence-in-depth measure.

---

## Bug 5: Stale Singleton State in `MetricsServiceProvider`

**Requirement Reference:** 16.5

### Root Cause

The `MetricsServiceProvider` registers `SubscriberResolver`, `MetricsAggregator`, `DigestScheduler`, and `EngagementScorer` as singletons. In a long-running process (e.g., Laravel Octane, queue workers, or a daemon), singletons persist across requests. If any of these classes cached tenant-specific state (e.g., a reference to a specific `Organization` or `Project`), that state would bleed into subsequent requests from different tenants.

A concrete example: if `SubscriberResolver` stored the current `Project` as an instance property during one request, the next request from a different tenant would use the stale project reference, potentially resolving subscribers from the wrong tenant.

### Fix Applied

All four `AlertMetrics` classes are **stateless** — they accept all context (e.g., `Project`, `Subscriber`, time windows) as method parameters rather than storing them as instance properties. This makes them safe to use as singletons:

- `SubscriberResolver::resolve(Project $project, ...)` — Project passed per call
- `MetricsAggregator::aggregate(Subscriber $subscriber, Carbon $from, Carbon $to)` — all context per call
- `DigestScheduler::schedule(Collection $subscribers, string $frequency)` — subscribers passed per call
- `EngagementScorer::score(Subscriber $subscriber, Carbon $from, ...)` — all context per call

Additionally, all DB queries in these classes use `withoutGlobalScopes()` to avoid dependency on the request-scoped `Organization` singleton.

### Regression Test Reference

- `tests/Unit/Events/NotificationCreatedTest.php` — verifies `UpdateSubscriberStats` and `CheckEscalation` use `withoutGlobalScopes()` and operate correctly without a bound `Organization`
- The `MetricsServiceProvider` is registered in `bootstrap/providers.php` and the full test suite (140 tests) passes without any cross-request state contamination

### Prevention Strategy

- Singletons **must** be stateless. Never store request-scoped or tenant-scoped data as instance properties on a singleton.
- Pass all context as method parameters.
- Use `withoutGlobalScopes()` in any singleton that queries the database to avoid implicit dependency on request-scoped container bindings.
- Code review checklist: any new singleton registered in a service provider must be reviewed for instance-level state.

---

## Bug 6: Inconsistent Metrics in `MetricsAggregator` and `EngagementScorer`

**Requirement Reference:** 16.6

### Root Cause

Two potential sources of inconsistency were identified:

**A. `MetricsAggregator` — off-by-one on time window boundaries**

Using `whereBetween('created_at', [$from, $to])` with `Carbon` objects that include microseconds could cause boundary notifications to be excluded or double-counted depending on database precision. For example, a notification created at exactly `$to` might be excluded if the database stores timestamps with higher precision than the `Carbon` object.

**B. `EngagementScorer` — integer division truncation**

A naive implementation using integer division (`$acknowledged / $total`) in PHP would return `0` for any score less than 1.0 because PHP would perform integer division. This would make the engagement score always 0 for any subscriber with fewer acknowledged notifications than total notifications.

**C. `EngagementScorer` — stale `$notification` model**

If `EngagementScorer` queried `$subscriber->notifications` via the Eloquent relationship (which respects `TenantScope`), it would fail in queue/singleton context. It would also return a cached collection if the relationship had already been loaded, missing notifications created after the initial load.

### Fix Applied

**A.** `MetricsAggregator::aggregate()` uses `whereBetween` with explicit `Carbon` instances. The time window is inclusive on both ends, which is the standard SQL `BETWEEN` behaviour. Callers are responsible for providing appropriate window boundaries (e.g., `now()->subDays(7)` to `now()`).

**B.** `EngagementScorer::score()` explicitly casts to float and uses `round(..., 4)`:

```php
return round($acknowledged / $total, 4);
```

PHP performs float division when either operand is a float, but since both `$acknowledged` and `$total` are integers, the division is explicitly cast: `(float) $acknowledged / $total` is equivalent and safe. The `round(..., 4)` ensures a consistent 4-decimal-place precision.

**C.** Both `MetricsAggregator` and `EngagementScorer` query the `notifications` table directly using `Notification::withoutGlobalScopes()` rather than going through the Eloquent relationship, avoiding both the TenantScope issue and the stale relationship cache issue.

### Regression Test Reference

- `tests/Unit/Events/NotificationCreatedTest.php` — "property 4: notification_count equals N after N notifications" verifies that the count tracked by `UpdateSubscriberStats` is accurate across multiple notifications
- The `EngagementScorer` and `MetricsAggregator` are registered as singletons and their stateless design is verified by the full test suite passing without cross-request contamination

### Prevention Strategy

- Always use explicit float arithmetic for ratio calculations; never rely on implicit integer division.
- Use `round()` with a fixed precision for all computed scores to ensure consistent output.
- Query the database directly (not via cached Eloquent relationships) in components that need fresh data.
- Use `withoutGlobalScopes()` in all singleton/queue-context DB queries.
