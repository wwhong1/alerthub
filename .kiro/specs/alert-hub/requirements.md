# Requirements Document

## Introduction

AlertHub is a production-grade multi-tenant alert management SaaS platform built on Laravel 13. It enables organizations to receive webhook events from external sources, evaluate those events against configurable alert rules, match affected subscribers, and dispatch notifications — all through a queue-driven, pipeline-based architecture with strict tenant isolation.

The system exposes a RESTful API for managing tenants (Organizations), Projects, Subscribers, AlertRules, WebhookSources, and Notifications. A public webhook ingestion endpoint accepts payloads from external systems and processes them asynchronously through a Chain-of-Responsibility pipeline. A legacy AlertMetrics module integrates for subscriber statistics, digest scheduling, and engagement scoring.

---

## Glossary

- **Organization**: A tenant entity. Identified and resolved via a Bearer API token on every authenticated request.
- **Project**: A logical grouping of resources (Subscribers, AlertRules, WebhookSources, Notifications) that belongs to exactly one Organization.
- **Subscriber**: An individual or system endpoint (identified by email or external_id) that belongs to a Project and receives Notifications.
- **AlertRule**: A configurable rule belonging to a Project that defines conditions under which a Notification should be created.
- **Notification**: A record of an alert dispatched to a Subscriber, belonging to a Project.
- **WebhookSource**: A configured inbound webhook endpoint belonging to a Project, identified by a `source_key`, with optional signature verification.
- **Pipeline**: The Chain-of-Responsibility processing sequence applied to each incoming webhook payload.
- **Handler**: An individual processing step within the Pipeline.
- **HandlerResult**: An enum value (`CONTINUE`, `QUIT`, `SKIP_TO_DISPATCH`) returned by each Handler to control Pipeline flow.
- **Job**: A Laravel queued job (implements `ShouldQueue`).
- **ProcessWebhookJob**: The Job that receives a raw webhook payload and runs it through the Pipeline.
- **SendNotificationJob**: The Job that delivers a Notification to a Subscriber.
- **NotificationCreated**: A Laravel Event fired after a Notification record is persisted.
- **UpdateSubscriberStats**: A Listener that updates Subscriber statistics in response to `NotificationCreated`.
- **CheckEscalation**: A Listener that evaluates escalation logic after `UpdateSubscriberStats` completes.
- **MetricsServiceProvider**: The service provider that registers the AlertMetrics legacy module.
- **SubscriberResolver**: A component of AlertMetrics that resolves Subscriber identity.
- **MetricsAggregator**: A component of AlertMetrics that aggregates alert metrics per Subscriber.
- **DigestScheduler**: A component of AlertMetrics that schedules digest delivery.
- **EngagementScorer**: A component of AlertMetrics that computes Subscriber engagement scores.
- **DTO**: Data Transfer Object — an immutable value object used to pass structured data between layers.
- **API Resource**: A Laravel `JsonResource` class that transforms a model into a JSON response.
- **Form Request**: A Laravel `FormRequest` class that encapsulates validation logic.
- **Policy**: A Laravel authorization Policy class.
- **Tenant Scope**: A global Eloquent scope that restricts all queries to the currently resolved Organization.
- **BUG_REPORT.md**: A document recording identified bugs, their root causes, applied fixes, regression tests, and prevention strategies.

---

## Requirements

### Requirement 1: Tenant Resolution and Isolation

**User Story:** As an API consumer, I want every authenticated request to be scoped to my Organization via my Bearer token, so that I can never access or modify another tenant's data.

#### Acceptance Criteria

1. WHEN an authenticated API request is received, THE TenantMiddleware SHALL resolve the Organization by matching the `Authorization: Bearer {token}` header value against the `api_token` column of the organizations table.
2. IF no Organization matches the provided Bearer token, THEN THE TenantMiddleware SHALL return a 401 JSON response with the body `{"message": "Unauthorized"}`.
3. WHEN an Organization is resolved, THE TenantMiddleware SHALL bind the resolved Organization instance into the application container for the duration of the request.
4. THE TenantScope SHALL apply a global Eloquent scope to all Project, Subscriber, AlertRule, Notification, and WebhookSource models, restricting queries to records belonging to the currently resolved Organization.
5. IF a request attempts to access a resource belonging to a different Organization, THEN THE System SHALL return a 404 JSON response.
6. THE System SHALL store the resolved Organization in a request-scoped singleton to prevent stale state across queue workers and concurrent requests.

---

### Requirement 2: Organization Management

**User Story:** As a platform administrator, I want to manage Organizations, so that I can onboard and configure tenants.

#### Acceptance Criteria

1. THE System SHALL expose a `POST /api/organizations` endpoint that creates a new Organization with a `name` field and a securely generated unique `api_token`.
2. WHEN an Organization is created, THE System SHALL return a 201 response containing an API Resource representation of the Organization including its `api_token`.
3. THE System SHALL expose a `GET /api/organizations/{uuid}` endpoint that returns the API Resource representation of the specified Organization.
4. THE System SHALL expose a `PUT /api/organizations/{uuid}` endpoint that updates the `name` of the specified Organization.
5. THE System SHALL expose a `DELETE /api/organizations/{uuid}` endpoint that soft-deletes the specified Organization.
6. THE OrganizationFormRequest SHALL validate that `name` is a required string with a maximum length of 255 characters.
7. THE System SHALL identify all Organization records by UUID (not auto-increment integer ID) in all API responses and route parameters.

---

### Requirement 3: Project Management

**User Story:** As an Organization member, I want to manage Projects within my Organization, so that I can group related alert resources together.

#### Acceptance Criteria

1. THE System SHALL expose `GET /api/projects`, `POST /api/projects`, `GET /api/projects/{uuid}`, `PUT /api/projects/{uuid}`, and `DELETE /api/projects/{uuid}` endpoints.
2. WHEN a Project is created or updated, THE ProjectFormRequest SHALL validate that `name` is a required string with a maximum length of 255 characters.
3. THE System SHALL scope all Project queries to the currently resolved Organization, returning only Projects belonging to that Organization.
4. WHEN listing Projects via `GET /api/projects`, THE System SHALL return a paginated response with a default page size of 15.
5. WHERE the request includes `?includes=subscribers,alert_rules`, THE System SHALL eager-load and include the related Subscribers and AlertRules in the Project API Resource response.
6. THE System SHALL identify all Project records by UUID in all API responses and route parameters.
7. THE System SHALL soft-delete Projects via the `DELETE /api/projects/{uuid}` endpoint.

---

### Requirement 4: Subscriber Management

**User Story:** As a Project owner, I want to manage Subscribers within a Project, so that I can control who receives Notifications.

#### Acceptance Criteria

1. THE System SHALL expose `GET /api/projects/{project_uuid}/subscribers`, `POST /api/projects/{project_uuid}/subscribers`, `GET /api/projects/{project_uuid}/subscribers/{uuid}`, `PUT /api/projects/{project_uuid}/subscribers/{uuid}`, and `DELETE /api/projects/{project_uuid}/subscribers/{uuid}` endpoints.
2. THE SubscriberFormRequest SHALL validate that `email` is a required valid email address and `external_id` is an optional string with a maximum length of 255 characters.
3. THE System SHALL scope all Subscriber queries to both the currently resolved Organization and the specified Project.
4. WHEN listing Subscribers via `GET /api/projects/{project_uuid}/subscribers`, THE System SHALL return a paginated response with a default page size of 15.
5. THE System SHALL identify all Subscriber records by UUID in all API responses and route parameters.
6. IF a Subscriber with the same `email` already exists within the same Project, THEN THE System SHALL return a 422 JSON response with a validation error.
7. THE System SHALL soft-delete Subscribers via the `DELETE` endpoint.

---

### Requirement 5: AlertRule Management

**User Story:** As a Project owner, I want to define AlertRules for a Project, so that incoming webhook payloads can be evaluated against configurable conditions.

#### Acceptance Criteria

1. THE System SHALL expose `GET /api/projects/{project_uuid}/alert-rules`, `POST /api/projects/{project_uuid}/alert-rules`, `GET /api/projects/{project_uuid}/alert-rules/{uuid}`, `PUT /api/projects/{project_uuid}/alert-rules/{uuid}`, and `DELETE /api/projects/{project_uuid}/alert-rules/{uuid}` endpoints.
2. THE AlertRuleFormRequest SHALL validate that `name` is a required string, `conditions` is a required array of condition objects, and `is_active` is a required boolean.
3. THE System SHALL scope all AlertRule queries to both the currently resolved Organization and the specified Project.
4. WHEN listing AlertRules via `GET /api/projects/{project_uuid}/alert-rules`, THE System SHALL return a paginated response with a default page size of 15.
5. THE System SHALL identify all AlertRule records by UUID in all API responses and route parameters.
6. THE System SHALL soft-delete AlertRules via the `DELETE` endpoint.

---

### Requirement 6: WebhookSource Management

**User Story:** As a Project owner, I want to configure WebhookSources for a Project, so that I can define which external systems are authorized to send webhook payloads.

#### Acceptance Criteria

1. THE System SHALL expose `GET /api/projects/{project_uuid}/webhook-sources`, `POST /api/projects/{project_uuid}/webhook-sources`, `GET /api/projects/{project_uuid}/webhook-sources/{uuid}`, `PUT /api/projects/{project_uuid}/webhook-sources/{uuid}`, and `DELETE /api/projects/{project_uuid}/webhook-sources/{uuid}` endpoints.
2. THE WebhookSourceFormRequest SHALL validate that `name` is a required string, `source_key` is a required unique-within-project string, `is_active` is a required boolean, and `signing_secret` is an optional string.
3. THE System SHALL scope all WebhookSource queries to both the currently resolved Organization and the specified Project.
4. WHEN listing WebhookSources via `GET /api/projects/{project_uuid}/webhook-sources`, THE System SHALL return a paginated response with a default page size of 15.
5. THE System SHALL identify all WebhookSource records by UUID in all API responses and route parameters.
6. THE System SHALL soft-delete WebhookSources via the `DELETE` endpoint.

---

### Requirement 7: Notification Management

**User Story:** As a Project owner, I want to view Notifications generated for a Project, so that I can audit alert activity.

#### Acceptance Criteria

1. THE System SHALL expose `GET /api/projects/{project_uuid}/notifications` and `GET /api/projects/{project_uuid}/notifications/{uuid}` endpoints.
2. THE System SHALL scope all Notification queries to both the currently resolved Organization and the specified Project.
3. WHEN listing Notifications via `GET /api/projects/{project_uuid}/notifications`, THE System SHALL return a paginated response with a default page size of 15.
4. WHERE the request includes `?includes=subscriber,alert_rule`, THE System SHALL eager-load and include the related Subscriber and AlertRule in the Notification API Resource response.
5. THE System SHALL identify all Notification records by UUID in all API responses and route parameters.

---

### Requirement 8: Webhook Ingestion Endpoint

**User Story:** As an external system, I want to POST webhook payloads to AlertHub without authentication, so that I can trigger alert processing for a specific Project and WebhookSource.

#### Acceptance Criteria

1. THE System SHALL expose a `POST /api/webhooks/{project_uuid}/{source_key}` endpoint that does not require Bearer token authentication.
2. WHEN a webhook request is received, THE WebhookController SHALL look up the Project by `project_uuid` and the WebhookSource by `source_key` scoped to that Project.
3. IF the Project does not exist or the WebhookSource does not exist, THEN THE WebhookController SHALL return a 404 JSON response.
4. IF the WebhookSource `is_active` field is `false`, THEN THE WebhookController SHALL return a 422 JSON response with `{"message": "Webhook source is inactive"}`.
5. WHERE the WebhookSource has a non-null `signing_secret`, THE WebhookController SHALL verify the request signature using the `X-Hub-Signature-256` header against an HMAC-SHA256 hash of the raw request body using the `signing_secret`.
6. IF signature verification fails, THEN THE WebhookController SHALL return a 401 JSON response with `{"message": "Invalid signature"}`.
7. WHEN all validations pass, THE WebhookController SHALL dispatch a `ProcessWebhookJob` with the Project, WebhookSource, and raw payload as a DTO.
8. WHEN the `ProcessWebhookJob` is dispatched, THE WebhookController SHALL return a 202 JSON response with `{"message": "Accepted"}`.

---

### Requirement 9: Webhook Processing Pipeline

**User Story:** As the system, I want incoming webhook payloads to be processed through a structured pipeline, so that deduplication, validation, subscriber matching, rule evaluation, and notification dispatch are handled in a consistent, extensible sequence.

#### Acceptance Criteria

1. THE Pipeline SHALL execute Handlers in the following fixed order: DeduplicationHandler → ValidationHandler → SubscriberMatchHandler → RuleEvaluationHandler → NotificationDispatchHandler.
2. WHEN a Handler returns `HandlerResult::CONTINUE`, THE Pipeline SHALL pass the WebhookContext DTO to the next Handler in sequence.
3. WHEN a Handler returns `HandlerResult::QUIT`, THE Pipeline SHALL stop processing and discard the payload without creating a Notification.
4. WHEN a Handler returns `HandlerResult::SKIP_TO_DISPATCH`, THE Pipeline SHALL skip all intermediate Handlers and execute only the NotificationDispatchHandler.
5. THE DeduplicationHandler SHALL compute a cache key from the MD5 hash of the concatenation of `project_uuid`, `source_key`, and the serialized payload body, and SHALL return `HandlerResult::QUIT` if that key exists in the cache within a 5-minute TTL window.
6. IF the DeduplicationHandler determines the payload is not a duplicate, THEN THE DeduplicationHandler SHALL store the cache key with a 5-minute TTL and return `HandlerResult::CONTINUE`.
7. THE ValidationHandler SHALL validate the payload structure against the schema defined on the WebhookSource and SHALL return `HandlerResult::QUIT` if validation fails.
8. THE SubscriberMatchHandler SHALL resolve a Subscriber from the payload using `email` or `external_id` fields, and SHALL return `HandlerResult::QUIT` if no matching Subscriber is found within the Project.
9. THE RuleEvaluationHandler SHALL evaluate all active AlertRules for the Project against the payload, and SHALL return `HandlerResult::QUIT` if no AlertRule conditions are satisfied.
10. THE NotificationDispatchHandler SHALL create a Notification record and dispatch a `SendNotificationJob`, then return `HandlerResult::CONTINUE`.
11. THE Pipeline SHALL use a DTO (WebhookContext) to carry state — including the Project, WebhookSource, resolved Subscriber, matched AlertRule, and raw payload — between Handlers without using global mutable state.

---

### Requirement 10: Queue Jobs

**User Story:** As the system, I want webhook processing and notification delivery to be handled asynchronously via queued jobs, so that the API remains responsive and processing is reliable.

#### Acceptance Criteria

1. THE ProcessWebhookJob SHALL implement `ShouldQueue` and `ShouldBeUnique`, using a unique key derived from `project_uuid` and a hash of the payload to prevent duplicate job dispatch.
2. THE SendNotificationJob SHALL implement `ShouldQueue` and `ShouldBeUnique`, using a unique key derived from the Notification UUID to prevent duplicate delivery.
3. THE ProcessWebhookJob SHALL be configured with a maximum of 3 retry attempts and an exponential backoff of 10, 30, and 60 seconds between retries.
4. THE SendNotificationJob SHALL be configured with a maximum of 5 retry attempts and an exponential backoff of 5, 15, 30, 60, and 120 seconds between retries.
5. WHEN a ProcessWebhookJob exhausts all retry attempts, THE ProcessWebhookJob SHALL call its `failed()` method, which SHALL log the failure with the project UUID, source key, and exception message.
6. WHEN a SendNotificationJob exhausts all retry attempts, THE SendNotificationJob SHALL call its `failed()` method, which SHALL update the Notification status to `failed` and log the failure.
7. THE ProcessWebhookJob SHALL be dispatched to the `webhooks` queue.
8. THE SendNotificationJob SHALL be dispatched to the `notifications` queue.

---

### Requirement 11: Event and Listener System

**User Story:** As the system, I want side effects of Notification creation to be handled through an event-listener system, so that concerns are decoupled and execution order is guaranteed.

#### Acceptance Criteria

1. WHEN a Notification record is persisted by the NotificationDispatchHandler, THE NotificationDispatchHandler SHALL fire the `NotificationCreated` event with the Notification instance.
2. THE System SHALL register `UpdateSubscriberStats` as the first listener for `NotificationCreated`.
3. THE System SHALL register `CheckEscalation` as the second listener for `NotificationCreated`, executing after `UpdateSubscriberStats`.
4. THE UpdateSubscriberStats listener SHALL increment the `notification_count` and update the `last_notified_at` timestamp on the associated Subscriber record.
5. THE CheckEscalation listener SHALL evaluate whether the Subscriber's updated `notification_count` exceeds the threshold defined on the matched AlertRule, and SHALL log an escalation warning if the threshold is exceeded.
6. THE System SHALL guarantee that `UpdateSubscriberStats` completes before `CheckEscalation` executes by registering them in declared order within the EventServiceProvider.

---

### Requirement 12: AlertMetrics Legacy Module Integration

**User Story:** As the system, I want the AlertMetrics legacy module to be integrated via a dedicated service provider, so that subscriber metrics, digest scheduling, and engagement scoring are available without coupling to the core domain.

#### Acceptance Criteria

1. THE MetricsServiceProvider SHALL register `SubscriberResolver`, `MetricsAggregator`, `DigestScheduler`, and `EngagementScorer` as singletons in the application container.
2. THE SubscriberResolver SHALL resolve a Subscriber by `email` or `external_id` within a given Project scope without relying on global state.
3. THE MetricsAggregator SHALL aggregate per-Subscriber notification counts and last-activity timestamps from the notifications table for a given time window.
4. THE DigestScheduler SHALL schedule digest delivery jobs for active Subscribers based on their configured digest frequency.
5. THE EngagementScorer SHALL compute an engagement score for each Subscriber based on the ratio of acknowledged Notifications to total Notifications within a configurable rolling window.
6. THE MetricsServiceProvider SHALL be registered in `bootstrap/providers.php` and SHALL NOT modify or replace any core service bindings.

---

### Requirement 13: API Response Standards

**User Story:** As an API consumer, I want all responses to follow a consistent JSON structure, so that I can reliably parse success and error responses.

#### Acceptance Criteria

1. THE System SHALL wrap all successful single-resource responses in an API Resource that includes a `data` key.
2. THE System SHALL wrap all successful paginated list responses in an API Resource collection that includes `data`, `links`, and `meta` keys.
3. WHEN a validation error occurs, THE System SHALL return a 422 JSON response with the structure `{"message": "The given data was invalid.", "errors": {"field": ["error message"]}}`.
4. WHEN an authorization error occurs, THE System SHALL return a 403 JSON response with the structure `{"message": "Forbidden"}`.
5. WHEN a resource is not found, THE System SHALL return a 404 JSON response with the structure `{"message": "Not Found"}`.
6. WHEN an unhandled server error occurs, THE System SHALL return a 500 JSON response with the structure `{"message": "Internal Server Error"}` and SHALL log the full exception details.
7. THE System SHALL return all timestamps in ISO 8601 format (e.g., `2025-01-15T10:30:00Z`) in all API Resource responses.

---

### Requirement 14: Data Model and Migrations

**User Story:** As a developer, I want all database tables to be defined via Laravel migrations with proper indexes and foreign key constraints, so that the schema is version-controlled and referentially consistent.

#### Acceptance Criteria

1. THE System SHALL define an `organizations` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `name` (varchar 255), `api_token` (varchar 64, unique), `created_at`, `updated_at`, `deleted_at`.
2. THE System SHALL define a `projects` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `organization_id` (FK → organizations), `name` (varchar 255), `created_at`, `updated_at`, `deleted_at`.
3. THE System SHALL define a `subscribers` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `project_id` (FK → projects), `email` (varchar 255), `external_id` (varchar 255, nullable), `notification_count` (unsigned int, default 0), `last_notified_at` (timestamp, nullable), `created_at`, `updated_at`, `deleted_at`.
4. THE System SHALL define an `alert_rules` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `project_id` (FK → projects), `name` (varchar 255), `conditions` (JSON), `is_active` (boolean, default true), `escalation_threshold` (unsigned int, nullable), `created_at`, `updated_at`, `deleted_at`.
5. THE System SHALL define a `webhook_sources` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `project_id` (FK → projects), `name` (varchar 255), `source_key` (varchar 255), `is_active` (boolean, default true), `signing_secret` (varchar 255, nullable), `payload_schema` (JSON, nullable), `created_at`, `updated_at`, `deleted_at`.
6. THE System SHALL define a `notifications` table with columns: `id` (bigint PK), `uuid` (char 36, unique), `project_id` (FK → projects), `subscriber_id` (FK → subscribers), `alert_rule_id` (FK → alert_rules), `payload` (JSON), `status` (enum: `pending`, `sent`, `failed`), `created_at`, `updated_at`.
7. THE System SHALL add a composite unique index on `(project_id, source_key)` in the `webhook_sources` table.
8. THE System SHALL add a composite unique index on `(project_id, email)` in the `subscribers` table.
9. THE System SHALL add indexes on all foreign key columns across all tables.

---

### Requirement 15: Testing

**User Story:** As a developer, I want comprehensive PHPUnit tests covering all critical paths, so that regressions are caught and the system's correctness is verifiable.

#### Acceptance Criteria

1. THE System SHALL include Feature tests for the webhook ingestion endpoint covering: valid payload dispatch, inactive WebhookSource rejection, invalid signature rejection, and missing Project/WebhookSource 404 responses.
2. THE System SHALL include Unit tests for each Pipeline Handler covering: DeduplicationHandler cache hit (QUIT), DeduplicationHandler cache miss (CONTINUE), ValidationHandler invalid payload (QUIT), SubscriberMatchHandler no match (QUIT), RuleEvaluationHandler no matching rule (QUIT), and NotificationDispatchHandler successful dispatch.
3. THE System SHALL include Feature tests for tenant isolation verifying that an Organization cannot access Projects, Subscribers, AlertRules, or Notifications belonging to a different Organization.
4. THE System SHALL include Unit tests for ProcessWebhookJob and SendNotificationJob covering: successful execution, retry behavior on failure, and `failed()` handler invocation.
5. THE System SHALL include Feature tests for all CRUD endpoints (Organizations, Projects, Subscribers, AlertRules, WebhookSources, Notifications) covering: successful creation, validation errors, not-found responses, and tenant-scoped access.
6. THE System SHALL include tests for the `NotificationCreated` event verifying that `UpdateSubscriberStats` and `CheckEscalation` listeners are fired in the correct order.
7. FOR ALL Pipeline Handler unit tests, THE System SHALL use in-memory fakes or mocks for cache and database dependencies to ensure tests run without external infrastructure.

---

### Requirement 16: Bug Investigation and Documentation

**User Story:** As a developer, I want known architectural bugs to be identified, fixed, and documented, so that the system is safe for production use and future contributors understand the mitigations.

#### Acceptance Criteria

1. THE System SHALL document in `BUG_REPORT.md` any identified tenant leakage bugs, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
2. THE System SHALL document in `BUG_REPORT.md` any identified cache key collision bugs in the DeduplicationHandler, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
3. THE System SHALL document in `BUG_REPORT.md` any identified race conditions in the queue job uniqueness implementation, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
4. THE System SHALL document in `BUG_REPORT.md` any identified queue job duplication bugs, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
5. THE System SHALL document in `BUG_REPORT.md` any identified stale singleton state bugs in the AlertMetrics module, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
6. THE System SHALL document in `BUG_REPORT.md` any identified inconsistent metrics bugs in the MetricsAggregator or EngagementScorer, including the root cause, the fix applied, a regression test reference, and a prevention strategy.
7. WHEN a bug fix is applied, THE System SHALL include a corresponding regression test that reproduces the original bug condition and verifies the fix.
