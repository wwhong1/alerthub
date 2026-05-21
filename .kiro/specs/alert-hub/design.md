# Design Document: AlertHub

## Overview

AlertHub is a production-grade multi-tenant alert management SaaS platform built on Laravel 13. It ingests webhook payloads from external systems, evaluates them against configurable alert rules, matches affected subscribers, and dispatches notifications — all through a queue-driven, pipeline-based architecture with strict per-tenant data isolation.

The system is a pure API backend (no UI). All interaction happens through a RESTful JSON API secured by Bearer token authentication, with one public webhook ingestion endpoint. Processing is fully asynchronous: the ingestion endpoint immediately enqueues a job and returns `202 Accepted`, while the actual pipeline execution, notification creation, and delivery happen in background workers.

### Key Design Decisions

- **Tenant isolation via global Eloquent scope**: Every model query is automatically scoped to the resolved Organization, making cross-tenant leakage structurally impossible at the ORM layer.
- **Chain-of-Responsibility pipeline**: The webhook processing pipeline is composed of discrete, independently testable handlers. Each handler returns a typed `HandlerResult` enum value to control flow, avoiding implicit coupling between steps.
- **Immutable DTOs for pipeline state**: A `WebhookContext` DTO carries all state between pipeline handlers, eliminating shared mutable state and making the pipeline safe for concurrent execution.
- **UUID-based public identifiers**: All resources expose UUIDs in API responses and route parameters; internal auto-increment IDs are never exposed.
- **Event-driven side effects**: Post-notification side effects (stats update, escalation check) are handled through Laravel's event/listener system, keeping the pipeline handler focused on its single responsibility.
- **Legacy module isolation**: The AlertMetrics module is integrated via a dedicated `MetricsServiceProvider` and registered as singletons, preventing stale state across requests.

---

## Architecture

The system follows a layered architecture with clear boundaries between the HTTP layer, domain logic, and infrastructure concerns.

```mermaid
graph TD
    subgraph HTTP Layer
        A[API Routes - auth middleware] --> B[Resource Controllers]
        C[Webhook Route - no auth] --> D[WebhookController]
    end

    subgraph Middleware
        E[TenantMiddleware] --> F[Resolves Organization from Bearer token]
        F --> G[Binds Organization to container]
        G --> H[TenantScope applied globally]
    end

    subgraph Domain
        B --> I[Form Requests - validation]
        I --> J[Eloquent Models + TenantScope]
        D --> K[ProcessWebhookJob dispatch]
    end

    subgraph Queue Workers
        K --> L[ProcessWebhookJob]
        L --> M[Pipeline]
        M --> N[DeduplicationHandler]
        N --> O[ValidationHandler]
        O --> P[SubscriberMatchHandler]
        P --> Q[RuleEvaluationHandler]
        Q --> R[NotificationDispatchHandler]
        R --> S[NotificationCreated Event]
        S --> T[UpdateSubscriberStats Listener]
        T --> U[CheckEscalation Listener]
        R --> V[SendNotificationJob dispatch]
    end

    subgraph AlertMetrics Module
        W[MetricsServiceProvider]
        W --> X[SubscriberResolver]
        W --> Y[MetricsAggregator]
        W --> Z[DigestScheduler]
        W --> AA[EngagementScorer]
    end
```

### Request Lifecycle

1. **Authenticated API request**: `TenantMiddleware` resolves the Organization from the Bearer token, binds it as a request-scoped singleton, and the global `TenantScope` automatically filters all subsequent Eloquent queries.
2. **Webhook ingestion**: The public `POST /api/webhooks/{project_uuid}/{source_key}` endpoint validates the source, optionally verifies the HMAC-SHA256 signature, then dispatches `ProcessWebhookJob` to the `webhooks` queue and returns `202 Accepted`.
3. **Pipeline execution**: `ProcessWebhookJob` constructs a `WebhookContext` DTO and passes it through the five-handler pipeline. Each handler inspects the context, performs its work, and returns a `HandlerResult` to control whether the pipeline continues, quits, or skips to dispatch.
4. **Notification delivery**: `NotificationDispatchHandler` creates the `Notification` record, fires `NotificationCreated`, and dispatches `SendNotificationJob` to the `notifications` queue.
5. **Side effects**: `UpdateSubscriberStats` and `CheckEscalation` listeners execute in declared order in response to `NotificationCreated`.

---

## Components and Interfaces

### Middleware

**`TenantMiddleware`**
- Extracts the Bearer token from the `Authorization` header.
- Queries `organizations` table for a matching `api_token`.
- On miss: returns `401 {"message": "Unauthorized"}`.
- On hit: binds the `Organization` instance as a request-scoped singleton (`app()->instance(Organization::class, $org)`).
- Registers the `TenantScope` boot for the duration of the request.

### Models and Scopes

**`TenantScope`** (implements `Illuminate\Database\Eloquent\Scope`)
- Applied as a global scope on `Project`, `Subscriber`, `AlertRule`, `Notification`, and `WebhookSource`.
- Adds a `WHERE organization_id = ?` constraint (or `WHERE project_id IN (SELECT id FROM projects WHERE organization_id = ?)` for nested resources).
- Resolved from the container; throws if no Organization is bound (guards against accidental use outside request context).

**Models**: `Organization`, `Project`, `Subscriber`, `AlertRule`, `WebhookSource`, `Notification`
- All use `HasUuids` trait (Laravel built-in) for UUID generation.
- All except `Organization` and `Notification` use `SoftDeletes`.
- All expose `$hidden = ['id']` to prevent internal ID leakage.

### Controllers

All resource controllers follow the standard Laravel resource pattern:

| Controller | Routes |
|---|---|
| `OrganizationController` | `POST`, `GET`, `PUT`, `DELETE /api/organizations/{uuid}` |
| `ProjectController` | Full CRUD on `/api/projects` |
| `SubscriberController` | Full CRUD on `/api/projects/{project_uuid}/subscribers` |
| `AlertRuleController` | Full CRUD on `/api/projects/{project_uuid}/alert-rules` |
| `WebhookSourceController` | Full CRUD on `/api/projects/{project_uuid}/webhook-sources` |
| `NotificationController` | `GET` (index + show) on `/api/projects/{project_uuid}/notifications` |
| `WebhookController` | `POST /api/webhooks/{project_uuid}/{source_key}` (unauthenticated) |

### Form Requests

| Form Request | Validated Fields |
|---|---|
| `OrganizationFormRequest` | `name`: required, string, max:255 |
| `ProjectFormRequest` | `name`: required, string, max:255 |
| `SubscriberFormRequest` | `email`: required, email; `external_id`: optional, string, max:255; unique per project |
| `AlertRuleFormRequest` | `name`: required, string; `conditions`: required, array; `is_active`: required, boolean |
| `WebhookSourceFormRequest` | `name`: required, string; `source_key`: required, string, unique per project; `is_active`: required, boolean; `signing_secret`: optional, string |

### API Resources

| Resource | Key Fields |
|---|---|
| `OrganizationResource` | `uuid`, `name`, `api_token`, timestamps (ISO 8601) |
| `ProjectResource` | `uuid`, `name`, `organization_uuid`, timestamps; optional: `subscribers`, `alert_rules` |
| `SubscriberResource` | `uuid`, `email`, `external_id`, `notification_count`, `last_notified_at`, timestamps |
| `AlertRuleResource` | `uuid`, `name`, `conditions`, `is_active`, `escalation_threshold`, timestamps |
| `WebhookSourceResource` | `uuid`, `name`, `source_key`, `is_active`, timestamps (no `signing_secret` in responses) |
| `NotificationResource` | `uuid`, `status`, `payload`, timestamps; optional: `subscriber`, `alert_rule` |

All list endpoints return `ResourceCollection` with `data`, `links`, and `meta` (Laravel pagination default).

### Pipeline

**`WebhookContext` DTO** (readonly class)
```php
readonly class WebhookContext {
    public function __construct(
        public Project $project,
        public WebhookSource $webhookSource,
        public array $payload,
        public ?Subscriber $subscriber = null,
        public ?AlertRule $alertRule = null,
    ) {}

    public function withSubscriber(Subscriber $subscriber): self { ... }
    public function withAlertRule(AlertRule $alertRule): self { ... }
}
```

**`HandlerResult` Enum**
```php
enum HandlerResult {
    case CONTINUE;
    case QUIT;
    case SKIP_TO_DISPATCH;
}
```

**`HandlerInterface`**
```php
interface HandlerInterface {
    public function handle(WebhookContext $context): HandlerResult;
}
```

**`Pipeline`**
- Accepts an ordered array of `HandlerInterface` instances.
- Iterates handlers, passing the current `WebhookContext`.
- On `CONTINUE`: advances to next handler with the (potentially updated) context.
- On `QUIT`: stops immediately, returns without creating a notification.
- On `SKIP_TO_DISPATCH`: jumps directly to `NotificationDispatchHandler`.

**Handlers** (in execution order):

1. **`DeduplicationHandler`**: Computes `md5(project_uuid . source_key . serialize(payload))` as cache key. Returns `QUIT` on cache hit (5-min TTL). On miss, stores key and returns `CONTINUE`.
2. **`ValidationHandler`**: Validates payload against `webhook_sources.payload_schema` (JSON Schema). Returns `QUIT` on failure, `CONTINUE` on pass or when no schema is defined.
3. **`SubscriberMatchHandler`**: Resolves a `Subscriber` from `payload['email']` or `payload['external_id']` within the Project. Returns `QUIT` if no match. Returns `CONTINUE` with updated context containing the resolved subscriber.
4. **`RuleEvaluationHandler`**: Evaluates all active `AlertRule` records for the Project against the payload conditions. Returns `QUIT` if no rule matches. Returns `CONTINUE` with updated context containing the matched rule.
5. **`NotificationDispatchHandler`**: Creates a `Notification` record (status: `pending`), fires `NotificationCreated` event, dispatches `SendNotificationJob`, returns `CONTINUE`.

### Queue Jobs

**`ProcessWebhookJob`** (implements `ShouldQueue`, `ShouldBeUnique`)
- Unique key: `md5(project_uuid . serialize(payload))`
- Queue: `webhooks`
- Max attempts: 3
- Backoff: `[10, 30, 60]` seconds
- `failed()`: logs project UUID, source key, exception message

**`SendNotificationJob`** (implements `ShouldQueue`, `ShouldBeUnique`)
- Unique key: `notification_uuid`
- Queue: `notifications`
- Max attempts: 5
- Backoff: `[5, 15, 30, 60, 120]` seconds
- `failed()`: updates `Notification.status` to `failed`, logs failure

### Events and Listeners

**`NotificationCreated`** event: carries the `Notification` instance.

**`UpdateSubscriberStats`** listener:
- Increments `subscriber.notification_count` by 1.
- Sets `subscriber.last_notified_at` to `now()`.

**`CheckEscalation`** listener (runs after `UpdateSubscriberStats`):
- Reads the updated `notification_count` from the subscriber.
- Compares against `alert_rule.escalation_threshold` (if set).
- Logs a warning if threshold is exceeded.

Listener registration order in `EventServiceProvider`:
```php
NotificationCreated::class => [
    UpdateSubscriberStats::class,
    CheckEscalation::class,
],
```

### AlertMetrics Module

**`MetricsServiceProvider`** (registered in `bootstrap/providers.php`):
```php
$this->app->singleton(SubscriberResolver::class, fn() => new SubscriberResolver());
$this->app->singleton(MetricsAggregator::class, fn() => new MetricsAggregator());
$this->app->singleton(DigestScheduler::class, fn() => new DigestScheduler());
$this->app->singleton(EngagementScorer::class, fn() => new EngagementScorer());
```

- **`SubscriberResolver`**: Resolves subscriber by `email` or `external_id` within a given Project. Accepts Project as a parameter (no global state).
- **`MetricsAggregator`**: Aggregates `notification_count` and `last_notified_at` from the `notifications` table for a given subscriber and time window.
- **`DigestScheduler`**: Schedules digest delivery jobs for active subscribers based on their configured digest frequency.
- **`EngagementScorer`**: Computes `acknowledged_count / total_count` within a configurable rolling window per subscriber.

---

## Data Models

### Entity Relationship Diagram

```mermaid
erDiagram
    organizations {
        bigint id PK
        char(36) uuid UK
        varchar(255) name
        varchar(64) api_token UK
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at
    }

    projects {
        bigint id PK
        char(36) uuid UK
        bigint organization_id FK
        varchar(255) name
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at
    }

    subscribers {
        bigint id PK
        char(36) uuid UK
        bigint project_id FK
        varchar(255) email
        varchar(255) external_id
        uint notification_count
        timestamp last_notified_at
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at
    }

    alert_rules {
        bigint id PK
        char(36) uuid UK
        bigint project_id FK
        varchar(255) name
        json conditions
        boolean is_active
        uint escalation_threshold
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at
    }

    webhook_sources {
        bigint id PK
        char(36) uuid UK
        bigint project_id FK
        varchar(255) name
        varchar(255) source_key
        boolean is_active
        varchar(255) signing_secret
        json payload_schema
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at
    }

    notifications {
        bigint id PK
        char(36) uuid UK
        bigint project_id FK
        bigint subscriber_id FK
        bigint alert_rule_id FK
        json payload
        enum status
        timestamp created_at
        timestamp updated_at
    }

    organizations ||--o{ projects : "has many"
    projects ||--o{ subscribers : "has many"
    projects ||--o{ alert_rules : "has many"
    projects ||--o{ webhook_sources : "has many"
    projects ||--o{ notifications : "has many"
    subscribers ||--o{ notifications : "receives"
    alert_rules ||--o{ notifications : "triggers"
```

### Indexes

| Table | Index |
|---|---|
| `organizations` | `UNIQUE (uuid)`, `UNIQUE (api_token)` |
| `projects` | `UNIQUE (uuid)`, `INDEX (organization_id)` |
| `subscribers` | `UNIQUE (uuid)`, `UNIQUE (project_id, email)`, `INDEX (project_id)` |
| `alert_rules` | `UNIQUE (uuid)`, `INDEX (project_id)` |
| `webhook_sources` | `UNIQUE (uuid)`, `UNIQUE (project_id, source_key)`, `INDEX (project_id)` |
| `notifications` | `UNIQUE (uuid)`, `INDEX (project_id)`, `INDEX (subscriber_id)`, `INDEX (alert_rule_id)` |

### Migration Strategy

Migrations are created in dependency order:
1. `create_organizations_table`
2. `create_projects_table`
3. `create_subscribers_table`
4. `create_alert_rules_table`
5. `create_webhook_sources_table`
6. `create_notifications_table`

All foreign keys use `constrained()->cascadeOnDelete()` to maintain referential integrity.

---

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Tenant isolation — no cross-tenant resource access

*For any* two distinct Organizations (A and B), any resource (Project, Subscriber, AlertRule, WebhookSource, Notification) belonging to Organization A SHALL NOT be returned in any query or API response made in the context of Organization B — the system SHALL return a 404 response for any cross-tenant resource access attempt.

**Validates: Requirements 1.4, 1.5, 3.3**

---

### Property 2: Deduplication is idempotent within the TTL window

*For any* webhook payload, if the `ProcessWebhookJob` pipeline is executed once and a Notification is created, then executing the same pipeline again with the same project, source key, and payload within the 5-minute TTL window SHALL NOT create an additional Notification — the total Notification count for that payload SHALL remain exactly 1.

**Validates: Requirements 9.5, 9.6**

---

### Property 3: Pipeline QUIT prevents Notification creation

*For any* webhook payload that causes any handler at any position in the pipeline to return `HandlerResult::QUIT`, the pipeline SHALL NOT create a Notification record and SHALL NOT dispatch a `SendNotificationJob` — this holds regardless of which handler position triggers the QUIT.

**Validates: Requirements 9.3**

---

### Property 4: Subscriber stats accurately reflect Notification history

*For any* Subscriber, after N Notifications are created for that Subscriber (in any order), the `notification_count` SHALL equal exactly N, and `last_notified_at` SHALL equal the `created_at` timestamp of the most recently created Notification. Additionally, for any Subscriber whose `notification_count` exceeds the `escalation_threshold` defined on the matched AlertRule, the `CheckEscalation` listener SHALL log an escalation warning.

**Validates: Requirements 11.4, 11.5**

---

### Property 5: Webhook signature verification rejects tampered payloads

*For any* WebhookSource with a non-null `signing_secret`, a request whose `X-Hub-Signature-256` header does not match `HMAC-SHA256(signing_secret, raw_body)` SHALL be rejected with a 401 response and SHALL NOT dispatch a `ProcessWebhookJob`. Conversely, a request with a correctly computed signature SHALL be accepted.

**Validates: Requirements 8.5, 8.6**

---

### Property 6: Inactive WebhookSource rejects all payloads

*For any* WebhookSource where `is_active = false`, any POST to the webhook ingestion endpoint for that source SHALL return a 422 response and SHALL NOT dispatch a `ProcessWebhookJob`, regardless of payload content, signature validity, or any other request attribute.

**Validates: Requirements 8.4**

---

### Property 7: SubscriberMatchHandler resolves by email or external_id

*For any* webhook payload containing either an `email` or `external_id` field that matches an existing Subscriber within the Project, the `SubscriberMatchHandler` SHALL resolve that Subscriber and return `HandlerResult::CONTINUE` with the subscriber bound to the context. *For any* payload where neither field matches any Subscriber in the Project, it SHALL return `HandlerResult::QUIT`.

**Validates: Requirements 9.8**

---

### Property 8: API responses always include required structural keys and ISO 8601 timestamps

*For any* resource returned by a single-resource endpoint, the response SHALL include a `data` key. *For any* resource returned by a list endpoint, the response SHALL include `data`, `links`, and `meta` keys. *For any* resource containing timestamp fields (`created_at`, `updated_at`, `deleted_at`, `last_notified_at`), all timestamp values SHALL conform to ISO 8601 format (e.g., `2025-01-15T10:30:00Z`).

**Validates: Requirements 13.1, 13.2, 13.7**

---

### Property 9: Uniqueness constraints are enforced within project scope

*For any* Project, attempting to create a second Subscriber with the same `email` as an existing Subscriber in that Project SHALL return a 422 response. *For any* Project, attempting to create a second WebhookSource with the same `source_key` as an existing WebhookSource in that Project SHALL return a 422 response. These constraints SHALL NOT apply across different Projects.

**Validates: Requirements 4.6, 6.2, 14.7, 14.8**

---

## Error Handling

### HTTP Error Responses

All error responses follow a consistent JSON structure:

| Scenario | Status | Body |
|---|---|---|
| Invalid Bearer token | 401 | `{"message": "Unauthorized"}` |
| Invalid webhook signature | 401 | `{"message": "Invalid signature"}` |
| Authorization failure | 403 | `{"message": "Forbidden"}` |
| Resource not found | 404 | `{"message": "Not Found"}` |
| Inactive webhook source | 422 | `{"message": "Webhook source is inactive"}` |
| Validation failure | 422 | `{"message": "The given data was invalid.", "errors": {...}}` |
| Unhandled server error | 500 | `{"message": "Internal Server Error"}` |

Laravel's exception handler (`bootstrap/app.php`) is configured to render all exceptions as JSON for API routes.

### Queue Job Failure Handling

**`ProcessWebhookJob::failed()`**:
```php
public function failed(Throwable $exception): void
{
    Log::error('ProcessWebhookJob failed', [
        'project_uuid' => $this->dto->projectUuid,
        'source_key'   => $this->dto->sourceKey,
        'error'        => $exception->getMessage(),
    ]);
}
```

**`SendNotificationJob::failed()`**:
```php
public function failed(Throwable $exception): void
{
    $this->notification->update(['status' => 'failed']);
    Log::error('SendNotificationJob failed', [
        'notification_uuid' => $this->notification->uuid,
        'error'             => $exception->getMessage(),
    ]);
}
```

### Pipeline Error Handling

- Each handler is wrapped in a try/catch within the pipeline executor.
- Unhandled exceptions within a handler cause the `ProcessWebhookJob` to fail and retry per its backoff schedule.
- The `WebhookContext` DTO is immutable; handlers return new instances via `with*()` methods, preventing partial-state corruption on failure.

### Tenant Scope Guard

If `TenantScope` is applied but no `Organization` is bound in the container (e.g., in a queue worker context where the scope is incorrectly applied), it throws an `UnresolvableTenantException` rather than silently returning empty results or leaking data.

---

## Testing Strategy

The project uses **Pest PHP** (already in `composer.json`) as the test runner, which provides an expressive API over PHPUnit.

### Test Structure

```
tests/
├── Feature/
│   ├── Api/
│   │   ├── OrganizationTest.php
│   │   ├── ProjectTest.php
│   │   ├── SubscriberTest.php
│   │   ├── AlertRuleTest.php
│   │   ├── WebhookSourceTest.php
│   │   └── NotificationTest.php
│   ├── Webhook/
│   │   └── WebhookIngestionTest.php
│   └── TenantIsolationTest.php
├── Unit/
│   ├── Pipeline/
│   │   ├── DeduplicationHandlerTest.php
│   │   ├── ValidationHandlerTest.php
│   │   ├── SubscriberMatchHandlerTest.php
│   │   ├── RuleEvaluationHandlerTest.php
│   │   └── NotificationDispatchHandlerTest.php
│   ├── Jobs/
│   │   ├── ProcessWebhookJobTest.php
│   │   └── SendNotificationJobTest.php
│   └── Events/
│       └── NotificationCreatedTest.php
```

### Unit Tests

**Pipeline Handlers** (all use in-memory fakes — no real DB or cache):
- `DeduplicationHandler`: cache hit → `QUIT`; cache miss → `CONTINUE` + key stored
- `ValidationHandler`: invalid payload → `QUIT`; valid payload → `CONTINUE`; no schema → `CONTINUE`
- `SubscriberMatchHandler`: matching email → `CONTINUE` with subscriber; no match → `QUIT`
- `RuleEvaluationHandler`: matching rule → `CONTINUE` with rule; no match → `QUIT`
- `NotificationDispatchHandler`: creates Notification, fires event, dispatches job → `CONTINUE`

**Queue Jobs**:
- `ProcessWebhookJob`: successful execution runs pipeline; failure triggers retry; `failed()` logs correctly
- `SendNotificationJob`: successful execution updates status to `sent`; `failed()` sets status to `failed`

**Events**:
- `NotificationCreated`: `UpdateSubscriberStats` fires first, increments count; `CheckEscalation` fires second, logs warning when threshold exceeded

### Feature Tests

**CRUD Endpoints** (for each resource type):
- Successful creation returns 201 with correct structure
- Validation errors return 422 with `errors` key
- Not-found returns 404
- Tenant-scoped: cannot access another org's resources (returns 404)

**Webhook Ingestion**:
- Valid payload → 202 + job dispatched
- Inactive source → 422
- Invalid signature → 401
- Missing project/source → 404

**Tenant Isolation**:
- Organization A's token cannot list/show/update/delete Organization B's Projects, Subscribers, AlertRules, WebhookSources, or Notifications

### Property-Based Tests

Property-based testing is applicable to this feature. The test suite uses **[Pest Arch](https://pestphp.com/)** for structural assertions and **[eris/eris](https://github.com/giorgiosironi/eris)** or a custom generator approach for property tests in PHP. Given the Laravel/Pest ecosystem, property tests are implemented using Pest's dataset feature with randomized inputs generated via `Faker`, running a minimum of **100 iterations** per property.

Each property test is tagged with a comment referencing the design property:
```php
// Feature: alert-hub, Property 1: Tenant isolation — no cross-tenant resource access
```

**Property test coverage** (one test per property):

| Property | Test File | Approach |
|---|---|---|
| P1: Tenant isolation | `TenantIsolationTest.php` | Generate N random org pairs, verify no cross-access (404) |
| P2: Deduplication idempotency | `DeduplicationHandlerTest.php` | Generate random payloads, run pipeline twice, assert exactly 1 notification |
| P3: QUIT prevents notification | `PipelineTest.php` | Generate payloads that trigger QUIT at each handler position, verify no notification |
| P4: Subscriber stats + escalation | `NotificationCreatedTest.php` | Generate N notifications for random subscribers, verify count = N and escalation logging |
| P5: Signature verification | `WebhookIngestionTest.php` | Generate random payloads + correct/tampered signatures, verify accept/reject |
| P6: Inactive source rejection | `WebhookIngestionTest.php` | Generate random payloads for inactive sources, verify 422 always returned |
| P7: Subscriber match resolution | `SubscriberMatchHandlerTest.php` | Generate matching/non-matching payloads, verify CONTINUE/QUIT |
| P8: API response structure + timestamps | `ApiResponseTest.php` | Generate random resources, verify data/links/meta keys and ISO 8601 timestamps |
| P9: Uniqueness constraints | `UniquenessConstraintTest.php` | Generate random emails/source_keys, attempt duplicates within/across projects |

### Test Configuration

- All pipeline handler unit tests use `Cache::fake()` and model factories with `RefreshDatabase` or in-memory SQLite.
- Queue jobs use `Queue::fake()` to assert dispatch without executing.
- Events use `Event::fake()` to assert firing order.
- Minimum 100 iterations for all property-based tests.
