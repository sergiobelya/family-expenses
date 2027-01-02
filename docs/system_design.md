# Family Expenses MVP — System Design

**Status:** Phase 1–3 design; Phase 4 design deferred

**Scope:** Phase 1–3 system design. Phase 2 covers the boundaries specified in [Business Requirements §14](business_requirements.md#14-implementation-phases): stores, aliases, categories, expense create/edit/delete, category allocations, expense cards, and history. Phase 3 covers currency conversion, reports, cross-currency amount search, and CSV/XLSX export. Recurring expenses are Phase 4; their design is deferred. All remain in MVP scope.

**Requirements:** [Business Requirements](business_requirements.md) §§3–10, 12, 14; [NFRs](nfr_requirements.md) §§1–3.

**UI:** [Add Expense](specs/add_expense.md), [Expense History](specs/expense_history.md), [Expense Reports](specs/expense_reports.md), [Stores](specs/stores.md), [Categories](specs/categories.md), [Family Management](specs/family_management.md), [Settings](specs/settings.md), and [Main Menu](specs/main_menu.md). Currency/conversion controls and report features are specified for Phase 3; recurring flows are Phase 4.

## 1. Architecture

Build a modular monolith with layered architecture, following [NFR §3](nfr_requirements.md#3-reliability-and-technical-constraints).

```mermaid
flowchart LR
    TG[Telegram Bot API] --> TA[Telegram adapter]
    TA --> APP[Application: Commands and Queries]
    APP --> DOM[Domain: Identity, Family, Expense, Catalog, Currency, and Reporting]
    APP --> PORTS[Ports: persistence, temporary state, queue]
    APP --> MSG[Port: Telegram messaging]
    INFRA[PostgreSQL, Redis, and queue adapters] -. implements .-> PORTS
    TA -. implements .-> MSG
    INFRA --> DB[(PostgreSQL)]
    INFRA --> REDIS[(Temporary state store)]
    INFRA --> Q[Durable queue]
    Q --> WORKER[Background workers]
    WORKER --> APP
```

Ports are defined by the inner layer that needs them; infrastructure implements them. Keep Telegram types, database models, and queue messages out of domain objects.

## 2. Bounded contexts

### Identity and Preferences

Own the user identified by `telegram_user_id` and the user's selected language. Telegram display name and username are optional profile data, never identity keys.

### Family Management

Own families, family settings, memberships, invitations, and invitation uses. Family settings belong to this context; user language does not.

This context enforces the family and invitation rules in Business Requirements §4.

Keep auditing as a cross-cutting application capability, not part of any aggregate. Write audit snapshots in the same transaction as the business mutation. Use the outbox only for domain events that have an asynchronous consumer; keep those integration payloads limited to the consumer's needs. Never include a plaintext invitation token in logs or audit messages.

### Phase 2: Expenses and Catalog

Expense Management owns expenses and category allocations. An `Expense` is the aggregate root; its allocations are children because their amounts must reconcile exactly to the expense total.

The family-scoped Catalog owns stores, store aliases, and categories. They are separate aggregates from expenses. Expense records refer to Catalog entities by IDs. When a bounded context needs display names or other fields from an upstream context, create a lightweight read-only entity in the current context with the required fields, rather than referencing entities from another context directly. Use this approach only when genuinely needed (e.g., for display in expense cards, domain events). Catalog search is a query capability; it must not become an alternate source of truth for names or family ownership.

Paginated history, expense details, and search are Expense Management queries. Phase 3 currency and reporting responsibilities are defined in §8; recurring-expense scheduling is deferred to Phase 4.

### Phase 3: Currency and Reporting

Currency is a shared generic subdomain used by Expense Management and Reporting. It owns automatic rate retrieval, the provider abstraction, and the reusable public-rate cache. Shared exchange-rate identifiers and values belong in Core. Currency Domain and Application depend only on Core; Currency Application uses its own family-rate-settings port, implemented at the module edge by an adapter that calls Family Management's narrow Application API for membership, reporting currency, timezone, and provider. Provider selection remains a family setting and does not make Family Management depend on a rate service.

Expense Management owns saved `ExpenseConversion` records and applies them to expenses. Reporting owns durable per-run reports, report calculation, and currency-aware search orchestration; it reads expenses and saved conversions but does not mutate them during reports or exports. Telegram-specific report pointers and progress-message IDs remain short-lived adapter state.

## 3. Domain and persistence model

Use PostgreSQL as the source of truth for transactional business data and the transactional outbox.

Use the logical entities in [NFR §2](nfr_requirements.md#2-suggested-data-model), with these ownership boundaries:

- Identity and Preferences owns `User`.
- Family Management owns `Family`, `FamilyMember`, `Invitation`, and `InvitationUse`.
- Expense Management owns `Expense` and `ExpenseCategory`.
- The family-scoped Catalog owns `Store`, `StoreAlias`, and `Category`.
- Currency owns the current-day Redis rate cache, historical `ExchangeRate` cache, and temporary `ExchangeRateLookupMiss` cache; Expense Management owns `ExpenseConversion`.
- Reporting owns report execution and temporary report-session state; it does not own or rewrite expense records.
- Store active-family selection with durable user preferences in PostgreSQL.
- `AuditLog` records the changes required by NFR §§1–2 transactionally; it does not depend on an asynchronous consumer.
- Infrastructure uses `TelegramUpdateInbox`, `OutboxMessage`, and `CommandExecution` records for reliable update and queued-command processing. Expense Management uses a durable `ExpenseSaveAttempt` for save idempotency and recovery.

Use a distinct immutable identifier value object for each entity ID in domain APIs. Convert UUID strings at the transport/application boundary and map identifier objects to PostgreSQL UUID columns through explicit Doctrine types. Keep persistence conversion out of entities.

Active-family selection is a navigation preference, not authorization. Resolve it against current membership on every family-scoped operation. Store only the update data needed for processing and replay; apply a retention policy to processed inbox records.

### Expense persistence and consistency

- Keep the original amount, currency, purchase date, creator, family, and store on `Expense`. Persist category allocations separately, with the expense ID, category ID, and allocation amount. Store money as exact decimals, enforce currency precision, and never use binary floating point. Use the `moneyphp/money` library for all monetary calculations, wrapped in a domain `MoneyAmount` value object that integrates with the project's `CurrencyCode` value object.
- `ExpenseStore` and `ExpenseCategory` are read-only entities in the Expense context, containing `id`, `name`, and `family_id`. They are populated from the Catalog repository when creating or editing an expense. The name in the entity reflects the current database value; the historical name is preserved in domain event snapshots.
- Keep the database authoritative. Enforce family ownership of expense, store, category, and default-category references using composite foreign keys where practical; also validate the active member and referenced records in the application transaction. Index family-scoped history by purchase date and exclude soft-deleted expenses from normal queries.
- Save an expense, all allocations, its audit snapshot, and the completion result for its save attempt atomically. Validate allocation reconciliation in the domain/application layer; reject incomplete or non-positive rows before persistence.
- Persist an `ExpenseSaveAttempt` and immutable snapshot before the first save transaction, with a unique idempotency key. Use the key to return the same committed expense after retries or an ambiguous result. Do not expire unresolved attempts; an unresolved attempt is reconciled before the draft can be replaced.
- Keep original expense amount and currency authoritative. The `MoneyAmount` value object uses `moneyphp/money` internally and provides `allocate()` with the largest-remainder rule for proportional allocation rounding (§6.4.1). Phase 2 writes do not depend on an exchange-rate service; Phase 3 conversion boundaries are described in §8.

### Phase 3 currency data and consistency

- Treat `ExchangeRate` as a reusable cache of public reference rates, not business history; never put manual rates in it. Treat `ExpenseConversion` as versioned business data linked to an expense, with enough provenance to explain the configured provider, effective source, rate date, and any availability fallback (NFR §2).
- Preserve original expense amounts and currencies as authoritative. Parse, calculate, and persist amounts and rates as exact decimals; never use binary floating point.
- Retrieve any external rate before opening the expense write transaction. When saving a selected conversion, persist it atomically with the expense, allocations, audit snapshot, and save-attempt result. Revalidate family membership, the reporting-currency snapshot, and draft/expense revision before commit; a setting or draft change must not silently apply a stale result.
- A report or search may populate the public-rate cache but must not create or supersede `ExpenseConversion`. Changing the family's reporting currency or configured provider does not implicitly rewrite historical conversions.

### Draft and save lifecycle

Keep Active/Paused expense drafts in the durable temporary-state store keyed by `(user_id, family_id)`, with the 24-hour inactivity expiry defined in Business Requirements §6.2.1. Enforce at most one nonterminal draft per tuple and serialize changes with a lock or revision check. A family switch changes which draft is accessible; it does not move or rewrite a draft.

Keep the Application `ExpenseDraft` transport-neutral: it contains expense inputs, owner/family identity, and workflow lifecycle, but no Telegram chat/message references or UI navigation state. `ExpenseDraftService` owns authorization and depends on the Application-owned draft persistence port. The Telegram adapter owns `ExpenseDraftInteractionState` for chat/card references, callback revision, current step, and search/navigation state. The Redis adapter serializes both typed components together and reads the legacy flat payload until its existing expiry. If interaction state is missing, unknown, or out of sync with application draft content, recover only a safe step from stored expense content; do not infer lost search/navigation details.

Before saving, move the draft to `Saving` and persist its idempotency key and immutable snapshot in PostgreSQL. On commit, mark the save attempt complete and the draft saved. On an ambiguous outcome, retain `SaveUnknown` and reconcile by the same key; neither the attempt nor its snapshot may expire. See [Add Expense UI §8](specs/add_expense.md#8-draft-storage-and-lifecycle) for the user-visible lifecycle. Add conversion state to the draft only in Phase 3.

### Catalog and search

Keep family-scoped uniqueness in PostgreSQL using the canonical `dedupe_key` and unique constraints described in Business Requirements §6.3. Search matching may be broader than hard-key uniqueness, but fuzzy/transliterated results are suggestions only. Re-fetch selected candidates from the database, scoped to the current family. Keep the search engine behind a port; evaluate PostgreSQL `pg_trgm` against the required transliteration and edit-distance behavior before choosing an index or external service. Database constraints remain authoritative when search is unavailable.

Serialize family-scoped Catalog mutations by locking the owning family row inside the command transaction with `FOR NO KEY UPDATE`. PostgreSQL releases this lock when that transaction commits or rolls back; do not rely on the lock after the command handler returns. `StoreAlias` is a child entity of `Store` in the domain model, persisted with a `one-to-many` mapping, `cascade-persist`, and `orphan-removal`. Family-wide alias/name uniqueness remains enforced by database unique constraints. Domain events `StoreAliasCreated`, `StoreAliasRenamed`, and `StoreAliasDeleted` are registered through the `Store` aggregate root.

### Temporary state

Use Redis or a compatible managed key-value store for temporary workflow state. These values are the source of truth for the workflows they hold until those workflows expire or complete; this does not apply to disposable caches such as the current-day rate cache in §8. Keep workflow state separate from PostgreSQL business records, and configure its storage so application restarts do not erase unexpired state or evict it under memory pressure.

Use it for short-lived Telegram conversation state and Active/Paused expense drafts. Expense draft keys are scoped to `(user_id, family_id)` and their TTL follows Business Requirements §6.2.1. The storage choice satisfies the draft restart requirement in [Add Expense UI §8.3](specs/add_expense.md#83-draft-guarantees). `Saving` and `SaveUnknown` recovery is durable in PostgreSQL as described above.

Treat `Family` as the aggregate for its settings. Treat each membership and invitation as separate aggregate roots; do not load all members or invitations into a Family aggregate. The aggregate defines the domain consistency boundary; a database transaction may also write technical outbox records without making them part of the aggregate. Use cross-aggregate transactions only where MVP behavior requires atomicity: family creation with its creator membership, and invitation use with membership creation. Serialize membership join/reactivation and deactivation by locking the family row with `FOR NO KEY UPDATE` inside the command transaction; this protects the last-active-member invariant from concurrent membership changes.

## 4. Application boundaries

Organize application use cases by bounded context. Each state-changing use case has a Command handler; reads have Query handlers. Keep validation and authorization in application/domain services, not Telegram handlers.

Presentation adapters delegate business operations through Application commands, queries, or services; they do not call business repositories directly. Telegram-specific interaction-state and update-inbox contracts and their persistence adapters are owned by `Presentation\Telegram`, not `Core\Infrastructure`. Other adapters may use narrowly scoped ports for technical state they own, but this is not a general exception for business data or workflow drafts. Application-facing ports such as the message-bus dispatcher belong in `Core\Application`; technology-specific implementations remain in Infrastructure.

Domain value objects validate their invariants in factory methods (e.g., `FamilyName::fromString()`, `CatalogName::fromString()`). When validation fails, throw a typed domain exception (e.g., `InvalidValueException`) with an `ErrorType` enum that identifies the error. The presentation layer maps the exception to a translation key via a centralized mapper (`MapExceptionToTranslatableMessage`), keeping the domain layer independent of presentation concerns.

Phase 1 commands include creating a family, changing family settings, creating/revoking invitations, and joining a family. Queries include listing the user's families, viewing members/invitations, and reading settings.

Phase 2 commands include creating, editing, and soft-deleting expenses; creating and managing family stores/categories; and updating store aliases or default categories. Queries include family-scoped catalog selection/search and paginated history/detail reads. The UI routes and fields remain defined in the linked UI specifications.

Declare each synchronous domain-event handler's phase by its Messenger bus. Handlers on `event.transactional.bus` run from Doctrine `postFlush()` before commit; their database changes are flushed again, repeating until no new transactional events remain, with a configured depth limit whose failure rolls back the command. Handlers on `event.bus` run only after the outermost transaction commits. Buffer their events while a transaction is active, discard them on rollback, and clear the buffer when a worker resets. A post-commit handler failure is logged and does not turn committed work into a command failure. The `MemberJoined` active-family switch is a best-effort after-commit action, dispatched as a separate command; its failure must not roll back the completed join, and the user can select the family later. ORM-backed transaction owners, including asynchronous command enqueue and consumer finalization, use the shared Doctrine transaction coordinator so nested commits, rollback, and domain-event handling follow this contract. The `TransactionRunnerInterface` contract covers DBAL-backed writes only; it does not flush or coordinate ORM UnitOfWork changes or domain-event handling. Use it only when transactional writes are DBAL-backed and do not mix pending ORM writes or domain events into the operation.

Large Telegram flow handlers are decomposed into step classes. Each step is a `final readonly` class focused on one wizard phase or settings screen. The handler acts as an orchestrator, delegating to step classes via dependency injection. Shared utilities (e.g., `CatalogFlowUtils`, `ListInvitationScreen`) are extracted as separate DI-injected classes. This follows the SOLID principle of single responsibility and open/closed design.

For every request, resolve the Telegram user, active family, and relevant entity, then revalidate membership and authorization. A queued command must repeat authorization checks when the worker executes it; captured family context alone is not authority.

Expense writes remain synchronous database transactions; do not send ordinary expense saves through RabbitMQ. In Phase 3, resolve automatic rates before the write transaction: use a cache hit immediately, and use queued work for a cache miss. Revalidate the reporting-currency snapshot and draft/expense revision before saving a conversion with the expense. Keep provider access behind a Currency-owned port and follow the async behavior in §8.

## 5. Telegram updates and interaction state

Support Telegram webhooks and long polling as delivery adapters into the same update processor, but use only one delivery mode at a time for a bot. Keep one sequential long-polling consumer; do not enable webhook delivery or parallel processing until per-chat fencing, AH-15 effect idempotency, and the AH-03b gate below are complete. Per-chat fencing serializes updates but does not guarantee FIFO; the sequential poller remains the ordered path. Clear the webhook before starting polling, and stop polling before registering a webhook. Verify the webhook secret token. The Telegram-owned inbox port returns a Telegram update entry, not a Doctrine entity. Atomically claim each incoming `update_id` with an owner token and a configurable lease (initially 300 seconds). A PostgreSQL session advisory lock for that update remains held through routing and completion, so an active handler cannot be reclaimed even if its lease expires. Only its current owner may mark it processed; release the lock after processing, and let PostgreSQL release it when the database session ends. A crashed process leaves the row unprocessed; after its lock is released and lease expires, a later delivery may claim it. Completed duplicates are acknowledged without routing; a delivery that encounters an active claim is retried rather than acknowledged. The poller does not advance its offset for an active claim, and the webhook returns a retryable response. Record completion only after routing returns without an unhandled failure.

Inbox processing is at-least-once, not exactly-once: a process can fail after an effect but before recording completion, so the update may be routed again after lease expiry. The inbox claim prevents duplicate concurrent routing for the same `update_id`; the per-chat fence serializes different updates from one private chat, but neither mechanism guarantees FIFO. Durable effects must be idempotent independently of the inbox. Ordinary inbox rows do not retain update payloads, so polling cannot recover updates Telegram has already discarded after its 24-hour delivery window.

Long polling uses a durable singleton checkpoint separate from inbox rows. It stores the checkpoint update ID, the highest covered receipt sequence, the last receipt time, an epoch, and a `normal`/`recovering` mode. In the same PostgreSQL transaction, each polling delivery ensures its inbox row exists and adds one receipt unique to `(epoch, update_id)`; a receipt is done when its inbox row is processed or quarantined. Advance only through the contiguous done prefix ordered by receipt sequence, not by numeric adjacency of Telegram update IDs. Send `checkpoint_update_id + 1` only after the checkpoint update commits.

Start in offsetless recovery when the checkpoint is absent or invalid. Enter the same mode after five quiet days, incrementing the epoch and clearing the offset in a committed transaction before the next `getUpdates` call; log the prior checkpoint value. While recovering, omit the offset after empty batches and API failures. Recovery ends only after the done receipt prefix includes a receipt from the current epoch; commit its update ID and `normal` mode together before sending a new offset. A redelivery of an already terminal inbox row gets a done receipt for the current epoch without rerouting it. Update `last_received_at` only with the durable receipt transaction; processing and empty polls do not change it.

If checkpoint or receipt storage is temporarily unavailable, back off without polling or processing an update lacking a durable receipt. A failed recovery transition must not trigger an offsetless poll; a failed checkpoint write must not send a new offset. Persist a bounded failure class, sanitized error, attempt count, and first/last failure times for failed updates. After five processing attempts, atomically quarantine the update before acknowledging a webhook or advancing a polling checkpoint; quarantine is a terminal receipt state, so later updates can proceed. Log only the update ID, failure class, and attempt count. Use `app:telegram:quarantine:list` to inspect metadata; the minimal replay payload is never included in the listing or logs. `app:telegram:quarantine:replay` and `app:telegram:quarantine:discard` are console-only. Successful replay and discard clear the payload; an in-progress or deferred replay stays quarantined until it can be retried or expires. Replay uses the normal claim and processing path. Replay payloads expire after seven days, independently of the 30-day quarantine metadata retention. Run `app:telegram:retention:cleanup` periodically; it clears expired replay payloads, purges processed inbox rows and covered receipts after seven days, and purges quarantined rows and covered receipts after 30 days. It never deletes receipts above the checkpoint or rewrites checkpoint state.

A receipt that is still retryable blocks checkpoint advancement and is retried with backoff; once quarantine is durable it is terminal and does not block the contiguous receipt prefix. Retained quarantine payloads support operator replay only until their seven-day expiry; after expiry or discard, the action must be repeated by the user if needed.

The Telegram adapter maps messages and callback queries to application requests. It handles Telegram-specific formatting, keyboards, callback answers, and message delivery. Callback data carries relevant IDs when they fit; otherwise it carries a short opaque reference to server-side interaction state plus an action/revision. Resolve references and recheck authorization on the server; never treat callback data as authorization.

Before user creation, interaction-state access, or flow dispatch, require `chat.type = private` for messages and callback-query messages. Record and mark other or missing chat types as processed without routing them; answer a rejected callback query without sending a chat message.

Keep temporary Telegram interaction state in the Telegram-owned `UserInteractionState` and repository port, backed by the Redis adapter. Store the relevant family ID and revision when a flow is family-scoped. Reject stale actions and revalidate membership before applying them. The state is resumable across process restarts but is not a substitute for the business records it references. Expense draft ownership, storage, and save recovery follow §3.

Serialize concurrently delivered updates for one private chat so interaction state is not mutated in parallel. This guarantees mutual exclusion, not FIFO; flows that require strict delivery order must use a sequential delivery path. Do not block webhook acknowledgment on a slow external service or background command.

Acquire the per-chat PostgreSQL session advisory lock with a non-blocking try, increment the durable `telegram_chat_fence(chat_id, token)` row, and publish it to the Redis interaction-state metadata before reading state. The Redis adapter checks the fence and an independent monotonically increasing state version atomically for every write/delete; expense drafts additionally retain their draft and interaction revision checks. Synchronous commands carry the fence as a Messenger stamp; middleware validates it with `SELECT ... FOR SHARE` inside the command transaction. The lock is released in `finally` and automatically on database-session termination. Use a 240-second handler deadline and a 600-second Redis metadata TTL, which exceeds the 300-second inbox lease plus the handler deadline; state writes refresh metadata TTL. If chat-lock acquisition fails before routing starts, clear that update's claim and retry without advancing the checkpoint. If a stale fence is rejected after routing begins, retain its claim lease, do not mark the update processed, and retry after lease expiry to avoid immediate duplicate effects. Telegram network calls cannot be fenced and remain at-least-once effects.

Use effect-level idempotency in addition to inbox claims and chat fencing. Non-idempotent synchronous commands use a stable `telegram-update:<update_id>:<purpose>` command-execution key and persist that outcome with their business write; this key deduplicates only the same update. Family creation, invitation creation, family-settings updates, language/active-family changes, expense saves, and report-draft creation use these keys. Other commands rely on their domain guard: unique membership and atomic invitation-use limits, family-scoped catalog uniqueness, revocation/deactivation/deletion state checks, or expected revisions for expense/report edits. Redis interaction-state writes are protected by the independent fence and version CAS and are not business data. Asynchronous work is written as an application-command outbox row in the command transaction with a stable message ID and idempotency key. The `MemberJoined` event is handled synchronously in its publishing transaction and queues one notification command per recipient using an event-derived key; no asynchronous domain-event consumers are currently defined. Rate resolution upserts the shared public cache by its natural lookup key, report generation commits against its captured generation revision, exports do not mutate shared business data, and joined-member notifications are separate per-recipient commands. Telegram API delivery is not exactly-once: prefer editing in place, treat “message is not modified” as success, and accept a repeated plain send after a crash between Telegram accepting it and update completion.

AH-03b routes currency rate resolution, report generation, and exports from update flows through `command.bus` before enqueueing. `DoctrineAsyncCommandQueue` uses its EntityManager connection, requires an active transaction, and leaves commit and rollback to command middleware; stale fenced commands therefore cannot persist outbox rows. The relay publishes committed rows after the command transaction completes; see §6 for the transactional outbox contract.

## 6. Queued commands and results

Use RabbitMQ for work that is asynchronous or background-driven; do not enqueue every short command by default. Keep it behind a queue port so transport details do not enter application or domain code. Queue messages use versioned, language-independent JSON contracts, not serialized framework or domain objects. `message_type` and event names are stable protocol identifiers such as `rates.resolve`, never PHP class names; payload field names and meanings are part of the contract. The AMQP `type` header uses the stable `outbox.envelope` identifier rather than an implementation class name.

Use a generalized transactional outbox for asynchronous domain events and application commands. Commit each business mutation and its outgoing event together. For a queued command, persist its pending `CommandExecution` and outbox record in the same database transaction; the record carries the command type, JSON payload, idempotency key, message kind, and destination lane. The outbox publisher routes using the persisted lane, not the current deployment's routing defaults. Do not write an outbox record solely to create an audit entry; audit snapshots are written transactionally as described in §3. Use a versioned JSON envelope and stable message ID so consumers can tolerate duplicate delivery. Continue reading legacy event envelopes before publishing the expanded envelope version. Require a broker publisher confirmation before marking an outbox record published. Keep delivery failures pending and retry up to ten total publishing attempts, with exponential delays totaling about one hour; then mark the outbox record failed. After restoring broker availability, `app:outbox:retry-failed` makes one publishing attempt per selected failed record; failed attempts remain failed until the command is run again. Consumer processing retries and dead-letter handling are separate from outbox delivery and should use the queue's failure transport. Persist the final command outcome in `CommandExecution` in the same transaction as successful command side effects. After consumer retries are exhausted, persist a failed outcome; retrying a failed-transport command reopens that execution with the same idempotency key only when retry is selected. Keep only the minimum request and result data needed to process the command and show its outcome.

Persist each outbox envelope version with its payload when the domain mutation commits; the publisher must not relabel pending messages using a newer deployment's version. Maintain backward-compatible readers before emitting a new supported version. The outbox consumer deduplicates by stable message ID and message kind using the PostgreSQL inbox record in the same transaction as its handlers; a failed handler rolls back both the side effects and marker. For application commands, perform external lookups and expensive calculations in a repeatable preparation phase outside a database transaction; it must not make durable business changes. Revalidate mutable assumptions, then commit the command's durable changes, inbox marker, and final outcome in one short transaction. Register domain-event consumers by event type and async-command handlers by command type. Command outcome persistence and delivery tracking follow NFR §2.

Serialize application-command processing by `CommandExecution` idempotency key with a PostgreSQL session-level advisory lock, acquired before preparation and held through finalization. A duplicate delivery that cannot acquire the lock is acknowledged without running preparation; the active delivery remains responsible for completion or retry. Acquire the same lock before recording terminal failure, and rely on PostgreSQL to release it when the worker's database session ends.

For a queued command, acknowledge a callback promptly and tell the user that processing started. After commit, send the result in the private chat or update the bot's progress message. If Telegram cannot deliver the result, retain it and show it on the user's next interaction. Never report success before commit.

Partition background work into three workload lanes, each with its own RabbitMQ queue, consumer service, retry policy, and failure transport: `domain-events` for lightweight post-commit consumers, `interactive` for rate resolution, currency-aware search, and short per-recipient Telegram notifications, and `reporting` for report generation and exports. Application messages implement the corresponding `InteractiveMessageInterface` or `ReportingMessageInterface` and are submitted through the application queue port; the outbox records and publishes them to the selected lane. Domain events use the `domain-events` lane. Do not create a queue per event type. Scale and recover each lane independently. RabbitMQ and PostgreSQL remain shared failure domains.

The database remains authoritative if RabbitMQ is unavailable. Pending outbox records retry automatically; after ten unsuccessful publishing attempts, failed records can be retried manually after broker recovery. Consumers within one lane share its queue and failure policy; if a future consumer requires independent failure isolation, give it a distinct work message and lane rather than blocking unrelated workloads.

## 7. Transactions and audit

For each mutation below, write the required audit record in the same transaction:

- Create a family, its creator membership, and the user's active-family selection atomically.
- Update a family setting.
- Create or revoke an invitation.
- Join under a transaction that validates invitation state and use limit and creates membership and `InvitationUse`.
- Create, edit, or soft-delete an expense together with its allocations.
- Create or change a store/category and their aliases or default-category references.

If the user is already a member, do not consume an invitation use. Enforce the join checks in the transaction; if a concurrent join wins the unique membership constraint, treat the retry as already joined without recording another use.

For a successful join, enqueue one idempotent notification command per other active member from the existing `MemberJoined` event in the join transaction. Snapshot recipients at commit time, exclude the joining user, and deliver only to their private Telegram user IDs. Before delivery, revalidate that both the joined member and recipient remain active in the family; otherwise complete the command without sending. The notification command uses the `interactive` lane; Telegram delivery retries are isolated per recipient and cannot roll back the committed membership. Because Telegram does not accept an idempotency key, an ambiguous transport failure after Telegram accepts a message can still result in a duplicate on retry.

## 8. Phase 3 — Currency, Reporting, and Search

### Provider adapter and rate cache

Keep provider APIs behind a Currency application port. Maintain a static catalog of stable Frankfurter provider IDs and display names in `App\Currency\Domain\ValueObject\ExchangeRateProvider`; the catalog is the snapshot checked on 2026-12-09 of providers whose published currencies overlap the codes returned by `CurrencyCode::supportedCodes()`. The snapshot is based on Frankfurter's [`/v2/providers` endpoint](https://api.frankfurter.dev/v2/providers). Refresh it when the provider catalog or supported currency set changes; do not discover providers at runtime. Validate configured IDs against this catalog before making provider-specific requests. Provider-specific lookups use `/providers/{provider}/rate/{base}/{quote}` or `/providers/{provider}/rates`; the default blended feed uses `/rate/{base}/{quote}` or `/rates`. A null family preference maps directly to the blended-feed route; only a configured-provider miss proceeds to the blended route as a fallback (Business Requirements §7.2). Parse the response's `date`, `base`, `quote`, and `rate` into a typed quote, preserving the JSON decimal token exactly and using the response date as `rate_date`. Record the selected provider ID for provider-specific responses and `frankfurter` for blended responses; leave `published_at` and `method` null because the response does not provide them. For interactive retries, wait at least a valid provider `Retry-After` value (delta-seconds or HTTP-date) while preserving the configured exponential backoff; if the requested delay exceeds five minutes, skip automatic retries and route the message to `failed_interactive`. Technical lookup failures follow NFR §3.

Rate data is shared public reference data, so do not scope caches to a family. Measure historical-date age against the current calendar date in the family's time zone.

For a request dated today, cache the final resolution in Redis for approximately one hour: either the rate or confirmed unavailability after applying the configured preference (or direct blended lookup when unset) and, when needed, the previous-calendar-day fallback. A rate returned for today's request may have an earlier effective `rate_date`. Do not persist today's requested-date result or miss in `ExchangeRate` or `ExchangeRateLookupMiss`. If a today request falls back to a separate lookup for yesterday, that historical lookup follows the historical cache policy below; the final result for today's request remains in Redis.

For historical lookups, classify freshness by the requested date, not the provider-reported effective date. Store successful rates in PostgreSQL `ExchangeRate`, keyed by requested provider scope (null for the blended feed), currency pair, and requested calendar date as defined in NFR §2. Apply these freshness TTLs:

- Requested date one to seven calendar days ago: one day after `retrieved_at`.
- Requested date eight days to one calendar month ago: one week after `retrieved_at`.
- Requested date more than one calendar month ago: no expiry, invalidation, or automatic refresh.

An expired row may remain in `ExchangeRate`, but it is not a cache hit; queue a refresh and replace the row on success. `requested_provider` records the lookup scope, while `provider` records the effective source: the selected provider for a provider-specific response, or `frankfurter` for a blended-feed response. Keep these scopes distinct so a blended-feed rate is not attributed to a provider-specific lookup. The `rate_date` is the effective publication date returned by the provider, not the requested date; applicability of an earlier effective date follows Business Requirements §7.5. Issue a separate lookup for every requested calendar date, including weekends. A previous-calendar-day fallback is a separate lookup with its own cache key, not a cache hit for the requested date. Normalize provider amounts and dates before caching and preserve decimals without floating-point conversion.

Use the PostgreSQL `ExchangeRateLookupMiss` table as a separate negative cache for historical requested dates; its fields and uniqueness are defined in NFR §2. Set `expires_at` as follows:

- Requested date one day to one calendar month ago: one day after `checked_at`.
- Requested date more than one calendar month ago: one calendar month after `checked_at`.

Current-date confirmed misses use the one-hour Redis cache described above, not this table. Populate negative entries only for confirmed absence as defined in Business Requirements §7.2 and NFR §3. An unexpired entry suppresses a request only for its own provider scope and requested date: a configured-provider miss still requires an independent blended-feed lookup. Apply the previous-calendar-day fallback under Business Requirements §7.5 using a separate lookup and cache key; report the rate unavailable only if that lookup also confirms absence. After negative-entry expiry, queue a fresh lookup. Remove a matching historical miss entry when a successful rate is stored.

### Durable report model

`Reporting\Domain` owns the `ExpenseReport` lifecycle (`draft` → `generating` → `generated` or terminal `failed`), report settings, pair-specific rate-choice invariants, and pure calculation rules. Exact aggregation, time buckets, category allocation, and result validation use Domain types and have no Application projection, Telegram, Messenger, Redis, or Doctrine dependencies. Application performs membership authorization, loads the family-scoped expense projection, resolves rates through Currency, and maps the calculation result to its outward result contract.

One `ExpenseReport` is one report run; repeating a report creates a new entity. Persist the normalized parent, rate choices, result rows, and rate details using the logical schema in NFR §2. `CommandExecution` tracks queue idempotency/retries, while `ExpenseReport` owns report status and its durable result. Updating a draft uses optimistic `revision`; starting generation freezes its parameters and choices. Saving a generated result, its child rows/details, and terminal report status is one transaction. Parent/child foreign keys enforce family scope and cascade on report or family deletion.

The reporting command contains only `reportId`, `familyId`, `UserId`, and generation revision; it has no chat/message ID or locale. Redis is only an adapter-side `reportId/UserId → chatId/progressMessageId` pointer with a short interaction lifetime. The worker loads the report and result from PostgreSQL; Telegram delivery resolves the pointer in the Telegram adapter. If a still-current outcome has no usable pointer, leave its execution undelivered; the user's next `/reports` interaction may rebind it to the current chat only when the report owner and active family match. Query undelivered outcomes by command type, user, and family before applying a result limit; the partial index supporting this filter and ordering is defined in NFR §2. A missing/expired pointer must not delete the durable report or outcome.

### Asynchronous workflows

Use a hybrid model: a fresh positive hit or confirmed miss in the current-day Redis cache, or a fresh historical `ExchangeRate` hit / unexpired `ExchangeRateLookupMiss`, is available to the use case immediately; a negative entry avoids repeating only that lookup scope. If the fallback scope has no cached result, queue its lookup; queue other cache misses and refreshes as idempotent background work. Rate calls never hold an expense write transaction open and never delay Telegram webhook acknowledgement. Use the established queue, `CommandExecution`, and outbox patterns where durable publication is required; workers revalidate family membership and current settings before applying business results.

```mermaid
flowchart LR
    TG[Telegram adapter] --> APP[Application use cases]
    APP --> TODAY[Redis current-day rate cache ~1h]
    TODAY -->|fresh rate or confirmed miss| APP
    APP --> HIST[PostgreSQL ExchangeRate historical cache]
    HIST -->|fresh rate| APP
    APP --> MISS[PostgreSQL ExchangeRateLookupMiss]
    MISS -->|unexpired miss| APP
    APP -->|cache miss| Q[RabbitMQ / durable work]
    Q --> W[Currency and Reporting workers]
    W --> PORT[Currency provider port]
    PORT --> FA[Frankfurter v2 adapter]
    FA --> W
    W --> TODAY
    W --> HIST
    W --> MISS
    APP --> DB[(Expenses and conversions)]
    W -->|read only| DB
    APP --> REPORTS[(PostgreSQL expense reports and results)]
    W --> REPORTS
    W --> EXEC[(CommandExecution outcome)]
    APP --> REDIS[(Telegram report pointer)]
    EXEC --> DEL[Telegram outcome adapter]
    DEL --> REDIS
    REDIS --> MSG[Telegram result delivery]
```

### Expense conversion

Create or update `ExpenseConversion` records only in the explicit add/edit conversion flow. Opening or viewing an expense detail card must not request or queue a rate lookup or create/update a conversion. For add/edit review, check the rate cache for the purchase-date rate and show it immediately when present. On a miss, keep the review responsive and resolve the rate in a worker; persist the outcome for the edit flow to reconcile and display on the next user interaction, distinguishing unavailable from technical failure. Currency publishes an `ExchangeRateReadModel` from its Application API for consumers such as Expense; do not pass its `ExchangeRate` Domain entity across that boundary. The read model carries the identifier, currency pair, exact value, requested and effective rate dates, method, and provider. A manual rate or an explicit save-without-conversion choice remains a user decision. Before a returned rate can be saved, revalidate membership, the family reporting currency/provider/timezone, and the draft/expense revision. Compare the family settings snapshot captured at edit start with current settings; if changed, refresh and present the review again before any mutation. Read the family conversion settings directly from PostgreSQL under `SELECT ... FOR SHARE` in the expense-write transaction so a concurrent settings update cannot race the conversion save; retain the lock through commit. Use `Expense.version` for optimistic locking so a concurrent expense edit between the initial read and flush is rejected. Save the selected conversion with the expense and allocations in their existing atomic write transaction, superseding stale active conversions for the edited expense; never fetch a provider rate inside that transaction.

### Reports and exports

Run report calculation and CSV/XLSX generation in background workers, even when some or all rates are cached. Load the family-scoped expense set and applicable saved conversions, deduplicate identical currency-pair/date lookups, and issue a separate provider lookup for each distinct requested calendar date, including weekends; do not combine multiple dates into one range request. Resolve rates under Business Requirements §7.6. Use the report's persisted rate choices, including report-scoped manual choices; do not persist those rates as `ExchangeRate` or `ExpenseConversion`. The worker may write public rates to the cache and technical execution state, but it does not mutate expenses or saved conversions. Use exact decimal arithmetic and the largest-remainder allocation rule for category totals. The Telegram adapter acknowledges each generation/export request promptly and reports progress and the final result or error as specified in the Reports UI contract, regardless of rate-cache hits.

Use one format-aware application request, service, and worker handler for CSV and XLSX exports. Each request is scoped to the generated `reportId`, owner/family, report revision, and unique export request ID; stable command types remain `reports.export.csv` and `reports.export.xlsx` for format-specific execution tracking. Store only the compact export status in `CommandExecution`; derive the filename and regenerate file bytes from the immutable persisted report result when delivering or recovering the file. Keep the CSV and XLSX writer implementations separate; XLSX uses `Summary`, `Breakdown`, and `Rate details` sheets, with exact decimal text whenever a value cannot round-trip safely as an Excel numeric cell. This keeps command outcomes small and makes delivery retryable without a separate artifact store or duplicate report data. The Telegram adapter uploads the file with its format-specific MIME type and marks the outcome delivered only after Telegram accepts it.

When a user confirms `Generate report`, update the durable report from `draft` to `generating` and enqueue a command containing `reportId`, `familyId`, `UserId`, and generation revision in the same PostgreSQL transaction. Derive the idempotency key from the report ID and generation revision; retrying the same pending generation uses that key. The Telegram adapter stores only the report/user-to-chat/progress-message pointer in Redis before enqueueing, so the worker can deliver a result that completes quickly without the UI state being part of the command or Domain model.

Reporting's application read port may use a read-only DBAL projection across Expense, Catalog, and saved-conversion tables to assemble report input. Scope expenses by family and selected period, match Catalog rows by family, and attach only active conversions matching the expense's source currency and requested reporting currency. Exclude soft-deleted expenses. This projection reads owner data without hydrating or mutating those contexts' aggregates.

Persist each report's editable settings and pair-specific rate choices, then freeze them when generation starts. Store generated summary, aggregate rows, and rate details in normalized PostgreSQL tables as specified in NFR §2; report data has no automatic expiry and is deleted only with the report or family. Revalidate membership and family settings before worker commit and membership before Telegram delivery. Redis retains only the short-lived Telegram interaction pointer and progress-message ID; it is not the source of report settings or results. Paginate and export from the same persisted report result; exports contain aggregate rows, not individual expenses.

### Cross-currency amount search

Resolve one current rate per distinct required currency pair, preferring valid cache hits and queuing missing rates. Apply the match policy in Business Requirements §9, disclose when results depend on the broader-source fallback, and mark results potentially incomplete when no rate is available. Search is read-only with respect to expenses and `ExpenseConversion`; provider rates may be cached. Return the final results asynchronously if a required cache miss prevents an immediate answer.

### Later design

- **Phase 4 — Recurring expenses and hardening:** schedule processing, occurrence lifecycle, grouped notification delivery, and complete audit/idempotency/security coverage.
- Database and RabbitMQ deployment/operations details.
- Any columnar/reporting read model or selective event sourcing, only if later scale or requirements justify it.
