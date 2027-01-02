# Family Expenses Telegram Bot — Non-Functional Requirements

**Document status:** Consolidated NFRs and current technical constraints for MVP
**Scope:** System qualities and technical constraints that support the business requirements.
Phase 1–3 design is in [system_design.md](system_design.md); Phase 4 design is deferred.

## 1. Authorization and Auditability

- Verify family membership for all family-scoped reads and writes.
- Include the relevant family and entity identifiers in callback payloads where needed; on every action, validate that the acting user is still a member of that specific family and authorized for that entity. Do not rely only on a mutable “active family” value or on hidden buttons.
- Centralize permission decisions in an authorization/service layer.
- Keep a change history for important mutations, including expense edits/deletions, store and category creation/renaming/physical deletion, store-alias creation/changes/deletion, family-member deactivation/reactivation, manual exchange-rate changes, reporting-currency changes, and relevant settings changes.
- Never rely on hidden buttons alone for security; validate authorization on the server for every mutation.

## 2. Suggested Data Model

This is a logical model; names and normalization can be adjusted during implementation.

### Core entities

**User**
- `id`
- `telegram_user_id` (unique)
- `display_name` (optional user-provided profile hint; never an identity key)
- `language` (user-selected supported language)
- `created_at`
- `updated_at`

**Family**
- `id`
- `name`
- `country_code` (optional)
- `timezone`
- `default_expense_currency`
- `reporting_currency`
- `default_exchange_rate_provider` (nullable preferred provider; `NULL` selects the blended source directly)
- `created_at`
- `updated_at`

**FamilyMember**
- `id`
- `family_id`
- `user_id`
- `status` (`active` or `inactive`)
- `joined_at`
- `created_at`

Unique constraint: (`family_id`, `user_id`). Deactivation retains the membership record and historical references; a new valid invitation reactivates that record. Every family-data query and authorization check must exclude inactive membership unless it explicitly handles rejoining.

**Expense**
- `id`
- `version` (positive optimistic-lock revision, incremented on every successful edit)
- `family_id`
- `created_by_user_id`
- `store_id`
- `expense_date`
- `original_amount`
- `original_currency`
- `expense_type` — default `family`; not exposed in MVP UI
- `created_at`
- `updated_at`
- `deleted_at` (nullable)
- `deleted_by_user_id` (nullable)

Edit sessions carry the loaded `Expense.version`; reject a save if the persisted revision changed before the write. Use the ORM optimistic-lock check to reject a concurrent change between the read and transaction commit.

**Category**
- `id`
- `family_id`
- `name`
- `dedupe_key` (deterministic canonical key for hard duplicate prevention)
- Unique constraint: `(family_id, dedupe_key)`
- `created_at`
- `updated_at`

**ExpenseCategory**
- `id`
- `expense_id`
- `category_id`
- `amount`
- `created_at`
- `updated_at`

The sum of `ExpenseCategory.amount` must equal `Expense.original_amount` at the original currency's supported minor-unit precision. Reporting-currency allocation follows Business Requirements §6.4.1.

**Store**
- `id`
- `family_id`
- `name`
- `dedupe_key` (deterministic canonical key for hard duplicate prevention)
- Unique constraint: `(family_id, dedupe_key)`
- `default_category_id` (nullable)
- `created_at`
- `updated_at`
- On rename, recompute `dedupe_key` and reject a family-scoped collision atomically; exclude the record being renamed from collision checks so case-only/normalization-equivalent renames do not conflict with themselves; also check aliases in the same family, excluding aliases belonging to that same store.

**StoreAlias** (optional but recommended for confirmed alternate names)
- `id`
- `family_id`
- `store_id`
- `alias` (user-confirmed alternate spelling/name)
- `normalized_alias` (optional derived search aid; not authoritative for uniqueness)
- `alias_dedupe_key` (deterministic hard-duplicate key)
- Unique constraint: `(family_id, alias_dedupe_key)`; enforce atomically with checks against canonical store keys and other aliases in the same family
- `created_at`

Store and category matching behavior and hard-key generation follow Business Requirements §6.3. The search adapter and engine are recorded in System Design. Do not add `dedupe_key_version` in MVP; a future algorithm change requires a migration to recalculate keys and resolve collisions. A separate category index is not required. Keep explicit `StoreAlias` values optional and family-scoped. Enforce uniqueness of `(family_id, alias_dedupe_key)` and ensure `StoreAlias.family_id` matches its store's family with a composite foreign key or equivalent database constraint. Alias-key writes and checks against canonical store keys and other aliases must be atomic. Canonical-name creation and rename must also check aliases in that family, excluding the same store when appropriate. Every query must filter by `family_id`. If search is unavailable, database constraints remain authoritative for hard collisions; use database lookup for those and disclose when fuzzy suggestions cannot be checked. Treat search results as candidates: re-fetch each within `family_id`, discard missing/deleted records, and use the live database record for selection and persistence.

### Currency entities

**ExchangeRate**
- `id`
- `source_currency`
- `target_currency`
- `rate`
- `requested_rate_date` (the calendar date requested from the provider)
- `rate_date`
- `published_at` (nullable)
- `requested_provider` (nullable; the requested provider scope, null for a blended/default lookup)
- `provider` (non-null effective source identifier; use `frankfurter` for a blended-feed response)
- `retrieved_at`
- `method` (direct/cross-rate, if applicable)
- Unique lookup key: `(requested_provider, source_currency, target_currency, requested_rate_date)` for provider-specific lookups; `(source_currency, target_currency, requested_rate_date)` for blended/default lookups

This table stores reusable reference rates retrieved from supported exchange-rate providers for requested dates of yesterday or earlier. Successful results requested for the current calendar date are held in Redis for approximately one hour instead of being persisted here; see System Design §8. `rate_date` is the effective publication date reported by the provider; `requested_rate_date` is the date for which the application requested a rate, and the effective date may be earlier. Reuse a historical rate only for an exact match of lookup scope, currency pair, and requested calendar date, while its `retrieved_at` age is within the historical cache policy in System Design §8. A rate for an adjacent date is not itself a cache hit; the previous-day fallback is allowed only after the exact requested date has been checked, as defined in Business Requirements §7.5. Enforce the two unique-key rules separately (for example, with partial unique indexes) because `requested_provider` is nullable. This table does not store manually entered rates. A manual rate must never be inserted into this shared table. The cache may be populated during read-only report generation; this does not permit writes to expenses, conversions, or family entities.

**ExchangeRateLookupMiss** (temporary negative cache)
- `id`
- `requested_provider` (nullable; the requested provider scope, null for a blended/default lookup)
- `source_currency`
- `target_currency`
- `requested_rate_date`
- `checked_at`
- `expires_at`
- Unique lookup key: `(requested_provider, source_currency, target_currency, requested_rate_date)` for provider-specific lookups; `(source_currency, target_currency, requested_rate_date)` for blended/default lookups

This table stores only confirmed absence for requested dates of yesterday or earlier, not provider or network failures. A confirmed absence for the current calendar date is cached in Redis, not this table; see System Design §8 for TTLs. An expired entry does not suppress a new lookup. The historical negative-cache TTL depends on the requested date's age, as defined in System Design §8. The two unique-key rules must be enforced separately (for example, with partial unique indexes) because `requested_provider` is nullable.

**ExpenseConversion**
- `id`
- `family_id` (family scope, consistent with the linked expense)
- `expense_id`
- `source_currency`
- `target_currency`
- `exchange_rate_id` (nullable for manual rates and automatically resolved current-date rates held only in Redis)
- `rate_used`
- `rate_date`
- `provider` (effective source as recorded on `ExchangeRate`; nullable for a fully manual rate)
- `requested_provider` (the family's configured provider used for the first lookup; nullable when no provider was requested or for a fully manual rate)
- `provider_fallback_used` (whether the broader-source availability fallback supplied this automatic rate)
- `rate_type` (automatic/manual)
- `converted_amount` (non-negative integer string in target-currency minor units; zero is valid when a positive conversion rounds to zero at the target currency precision)
- `calculated_at`
- `version` (positive, sequential per expense and target currency)
- `supersedes_conversion_id` (nullable self-reference to the previous version)
- `superseded_at` (nullable)

Enforce uniqueness of `(family_id, expense_id, target_currency, version)` and at most one non-superseded version for `(family_id, expense_id, target_currency)`. Scope reads by family and enforce that the family matches the linked expense. Do not store an `is_current` flag for whether the target matches the family's reporting currency; determine that by comparing `target_currency` with the report's reporting currency. A conversion is the latest version when it has not been superseded.

Create a conversion record only when source currency differs from target/reporting currency. Keep historical conversion records traceable. In MVP, changing reporting currency does not automatically recalculate them; the schema must support explicit future recalculation and supersession.

### Reporting entities

One `ExpenseReport` represents one report run. Draft settings and rate choices are editable and persisted; settings are frozen when generation starts. Generated results and their rate provenance are retained with the report until the report or family is explicitly deleted. Report history and repeat-from-history UI are outside the current MVP scope.

**ExpenseReport**
- `id`, `family_id`, `created_by_user_id`
- `status` (`draft`/`generating`/`generated`/`failed`), positive `revision`
- `period_start`, `period_end`, `reporting_currency`, `timezone`, nullable `rate_provider_id`
- `time_grouping`, `group_by_store`, `group_by_category`
- `created_at`, `updated_at`, nullable `generation_started_at`, `completed_at`, and `failure_reason`
- Nullable generated summary: exact `converted_subtotal_minor_units`, `expense_count`, and `unconverted_expense_count`
- Unique `(family_id, id)` for family-scoped child foreign keys; index by `(family_id, created_by_user_id, created_at)`

**ExpenseReportRateChoice**
- `family_id`, `report_id`, `source_currency`, `target_currency`
- `choice_type` (`automatic`/`manual`/`unconverted`), nullable exact-decimal `manual_rate`
- Unique `(report_id, source_currency, target_currency)`; only manual choices have a positive `manual_rate`

**ExpenseReportRow**
- `family_id`, `report_id`, ordered `row_number`
- Nullable `bucket_start`/`bucket_end`, nullable `store_id`/`category_id`, and corresponding name snapshots
- Exact non-negative integer `amount_minor_units` and non-negative `unconverted_expense_count`
- Store/category IDs are snapshots, not catalog foreign keys; names preserve historical results after catalog changes

**ExpenseReportRateDetail**
- `family_id`, `report_id`, ordered `detail_number`, source/target currencies, exact-decimal `rate_used`, nullable `rate_date`
- Nullable `provider`/`requested_provider`, `provider_fallback_used`, `rate_basis`, and `rate_type`
- Manual details have no provider provenance; automatic details retain the actual source and fallback status

All report child tables reference `(family_id, report_id)` and cascade on report deletion; deleting a family cascades through its reports and children. Optimistic revision checks protect concurrent draft edits. Persist monetary minor-unit values as exact integer-valued `NUMERIC` strings and rates as exact `NUMERIC`; do not use floating-point types. Save generated rows, rate details, summary, and terminal status in one transaction.

### Recurring expenses and invitations

**RecurringExpense**
- `id`
- `family_id`
- `created_by_user_id`
- `name` (nullable)
- `store_id`
- `amount`
- `currency`
- `start_date`
- `end_date` (nullable)
- `reminder_time` (local time of day, minute precision; defaults to 09:00 in the family's time zone)
- `schedule_type`
- `schedule_interval` / schedule configuration (interval count/unit and selected weekdays or days of the month)
- `next_due_date` (nullable when no scheduled date remains to be processed)
- `status`
- `created_at`
- `updated_at`

Use a `RecurringExpenseCategory` table to represent template category splits. Use `RecurringOccurrenceCategory` for edited draft allocations when an occurrence is pending confirmation.

**RecurringOccurrence**
- `id`
- `recurring_expense_id`
- `scheduled_date`
- `proposed_expense_date` (nullable; defaults to scheduled date)
- `proposed_amount` (nullable; defaults to template amount)
- `proposed_currency` (nullable; defaults to template currency)
- `status` (`pending_confirmation`/`created`/`skipped`)
- `skipped_reason` (nullable; e.g. `creator_skipped`, `technical_delay`, `template_paused`, `template_cancelled`)
- `created_expense_id` (nullable)
- `resolved_at` (nullable)
- Unique constraint to prevent duplicate processing of the same occurrence. Editing a proposed occurrence updates its persisted draft values until confirmation; the final expense is created only on confirmation. Store proposed category allocations in a separate `RecurringOccurrenceCategory` table or equivalent draft structure.

**Invitation**
- `id`
- `family_id`
- `token_hash`
- `created_by_user_id`
- `expires_at`
- `revoked_at`
- `max_uses` (nullable)
- `created_at`

**InvitationUse**
- `id`
- `invitation_id`
- `joined_user_id`
- `used_at`

A Telegram username is not an invitation identity or membership credential.

**AuditLog**
- `id`
- `family_id`
- `actor_user_id`
- `entity_type`
- `entity_id` (scalar identifier, deliberately not a foreign key to the audited entity)
- `action`
- `before_data` / `after_data` as JSON snapshots containing the fields needed to render the historical state independently of the live entity; include relevant original names/values and identifiers, not just references
- `created_at`

Audit snapshots must not have a hard foreign-key dependency on the audited entity or its mutable fields. Deleting an eligible store/category in MVP must not delete or invalidate existing audit records. A future physical deletion of a previously referenced entity must still leave its audit snapshots readable. The MVP does not need a UI for browsing audit snapshots.

**CommandExecution**
- `id`
- `idempotency_key` (unique)
- `command_type` (stable language-neutral protocol identifier, not an implementation class name)
- `request_payload` (minimum data needed to execute or identify a retry)
- `status` (`pending`/`succeeded`/`failed`)
- `outcome_payload` (nullable until final)
- `created_at`
- `completed_at` (nullable until final)
- `delivered_at` (nullable until the outcome is shown)
- Partial index for undelivered outcome recovery: `(command_type, request_payload ->> 'requested_by_user_id', request_payload ->> 'family_id', completed_at)` where `completed_at IS NOT NULL AND delivered_at IS NULL`

Keep the final outcome durable until delivery is confirmed. Reusing an idempotency key with a different command or request is a conflict.
Report-generation payloads contain the report, family, requesting-user, and generation-revision identifiers; they must not contain Telegram chat/message IDs or presentation language. Keep Telegram delivery pointers in the Telegram adapter's short-lived interaction state.

**OutboxInboxMessage**
- `message_id` (stable outbox message ID, primary key)
- `message_type` (stable language-neutral protocol identifier, not an implementation class name)
- `message_kind` (`domain_event`/`application_command`)
- `version`
- `processed_at`

Insert the inbox marker in the same database transaction as consumer side effects so a redelivery cannot repeat committed work.

**TelegramUpdateInbox**
- `id`, unique `update_id`, `received_at`
- `claim_token` and `lease_expires_at` for AH-02a ownership
- Nullable mutually exclusive `processed_at` and `quarantined_at`
- `failure_attempt_count`, nullable `failure_class` and `sanitized_error`, nullable `first_failure_at` and `last_failure_at`
- Optional minimal replay payload and expiry for AH-04b quarantine recovery

The inbox is the durable deduplication and processing record. After five processing attempts, persist sanitized failure metadata and quarantine the update before acknowledging or advancing past it. The optional minimal replay payload is restricted to console replay/discard, is never logged or listed, and expires after seven days; quarantine metadata remains visible for 30 days and processed rows remain for seven days. A polling delivery receipt references its inbox row, and its done state is derived from the row being processed or quarantined.

**TelegramPollingCheckpoint** (one singleton row)
- `checkpoint_update_id` (nullable), `checkpoint_receipt_sequence`, `last_received_at`
- `epoch` and `mode` (`normal`/`recovering`)

This checkpoint is independent of inbox retention and applies only to long polling; webhook deliveries do not advance it. The receipt sequence is the monotonic delivery order used to advance a contiguous done prefix, while `checkpoint_update_id` is the Telegram offset boundary.

**TelegramChatFence**
- `chat_id` (primary key, private Telegram chat identifier)
- `token` (monotonically increasing fencing token)

Retain one row per private chat so token values are never reused; a session-level PostgreSQL advisory lock serializes token increments, while command transactions hold a shared row lock during fence validation.

**TelegramUpdateDeliveryReceipt**
- `receipt_sequence` (monotonic primary key), `epoch`, `update_id` (FK to inbox), `received_at`
- Unique `(epoch, update_id)`

Keep the checkpoint and last-received timestamp when pruning. The default processed inbox/receipt retention is seven days and quarantine retention is 30 days; delete only terminal inbox records whose receipts are at or below the checkpoint. Never purge receipts above the checkpoint, including completed later receipts blocked by an earlier unfinished update.

**OutboxMessage**
- `id`
- `message_type` (stable language-neutral protocol identifier, not an implementation class name)
- `message_kind` (`domain_event`/`application_command`)
- `transport_name` (durable destination lane: `domain-events`, `interactive`, or `reporting`)
- `idempotency_key` (nullable for domain events; unique for queued application commands)
- `envelope_version`
- `payload`
- `status`, `created_at`, `published_at`, `attempt_count`, `next_attempt_at`, and `last_error`

Use appropriate foreign keys, indexes, decimal precision, and transactional validation. Use decimal types rather than floating-point types for money and exchange rates.

## 3. Reliability and Technical Constraints

Use a modular monolith for the MVP, organized by the bounded contexts defined in System Design. Keep a shared domain glossary and use its terms in code.

Build it as a layered architecture guided by Clean Architecture, DDD, and logical CQRS; the rules below define how these principles apply.

Keep these layers separate:

1. **Domain** — enforce business rules and invariants.
2. **Application** — coordinate use cases through Command and Query handlers. Define the ports (interfaces) these use cases need, such as persistence, queues, and external services.
3. **Adapters and infrastructure** — implement those ports and connect the application to Telegram, databases, queues, exchange-rate providers, and file generation. The Telegram adapter receives updates, maps them to application requests, and renders responses.

Dependencies point inward: adapters and infrastructure may depend on application/domain contracts; inner layers must not depend on Telegram, databases, queues, or provider SDKs. Ports belong to the inner layer that defines them; infrastructure implements them.

Use DDD to define bounded contexts, shared terminology, and domain models. Use entities and value objects where they express identity or business rules. Use aggregates to protect consistency boundaries; do not require every entity or database table to be an aggregate.

Separate application code into **Command** handlers for business-state changes and **Query** handlers for reads. This logical CQRS does not require separate databases or read-model infrastructure globally. Keep store and category search behind a shared search abstraction; System Design records candidate engines. System Design may also choose dedicated read models or a columnar database for reports when justified. Event sourcing is optional and may be applied selectively; it is not a system-wide requirement. A query may update a technical cache but must not change business state.

Important principles:
- Keep authorization outside individual Telegram handlers.
- Use queues for asynchronous commands and background work. Keep queue technology and the choice between synchronous and asynchronous execution for each use case in System Design. Make queued commands idempotent, revalidate authorization when executing them, and retain their outcome until it can be shown to the requesting user.
- For queued commands, acknowledge Telegram callback queries promptly, tell the user when processing has started, and send the success or failure result in a later bot message. Where useful, update a bot message with progress or the final result. Do not report success before the command commits.
- Enforce the family scoping rules in Business Requirements §§4 and 6.2.1 at repository and service boundaries.
- Save each expense, its category allocations, and any required available conversion in one database transaction. If conversion is unavailable and the user chooses `Save without conversion`, do not create a conversion record. Never leave a partially saved expense.
- Use idempotency for Telegram retries and recurring occurrence generation.
- A `technical_delay` occurrence may be explicitly restored to `pending_confirmation`; initialize its store, amount, currency, and category allocations from the current template, retain its original scheduled date, clear `skipped_reason` and `resolved_at`, audit the transition, and do not change the template's `next_due_date`. Make restoration idempotent and disallow it for pause/cancellation skips.
- When a template is paused or cancelled, reclassify its unrestored `technical_delay` occurrences as pause/cancellation skips and audit the change.
- Process recurring schedules in the background, independently of Telegram app activity or user interaction. Persist all due pending occurrences before sending one grouped notification per family and creator; its count follows Business Requirements §11. Retry notification delivery with exponential backoff only when Telegram confirms the message was not sent. The Bot API does not provide a way to fetch this bot's conversation history to resolve an ambiguous send result; do not retry an unknown outcome.
- Encode invitation tokens in Telegram bot `start` deep-link parameters, which allow only letters, digits, `_`, and `-`, up to 64 characters ([Telegram deep-linking documentation](https://core.telegram.org/bots/features#deep-linking)). Keep the opaque token within this limit.
- If an expense save has an unknown outcome, retain the draft as `SaveUnknown` with the original idempotency key. Reconciliation by that key returns the existing expense if committed; retrying with the same key must create at most one expense. Do not expire or replace an unresolved `SaveUnknown` draft with a new one.
- Parse and store money and exchange rates as decimals, never binary floating-point values; enforce each currency's configured minor-unit precision.
- Enforce invitation-use limits atomically with the successful join and `InvitationUse` insert.
- Keep exchange-rate retrieval replaceable behind an interface.
- Do not block the bot's interaction flow indefinitely while calling external rate services.
- Bound external rate-service connection and response times. Retry transient network and server failures with bounded backoff; honor provider retry/rate-limit guidance where available.
- Distinguish a valid response with no applicable rate from invalid requests, timeouts, network/server failures, and malformed responses. Only confirmed rate absence may trigger the availability fallback in Business Requirements §7.2; technical failures must follow the error-class-specific retry/error path and must not be disguised as a missing rate or trigger provider/current-rate fallback.
- Report technical lookup failures distinctly from confirmed unavailability, and never fabricate or silently substitute a rate. External calls and report/export generation must not delay Telegram webhook acknowledgement.
- Log errors without exposing sensitive data.

