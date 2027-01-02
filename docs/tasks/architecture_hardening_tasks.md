# Architecture Hardening Tasks

This backlog decomposes selected findings from the static architecture review into implementation-sized tasks. It follows the project architecture in [System Design](../system_design.md), the [source-code guidelines](../../src/Agents.md), and these [documentation guidelines](../Agents.md).

## Scope and estimates

The backlog covers architectural boundaries and guardrails, two cheap safety fixes, and deferred hardening of Telegram update processing. It is split into two phases. Phase 1 is the current phase, to be done now: it keeps the code organized and stops technical debt from growing. Phase 2 (concurrency, redelivery, and recovery hardening) is deliberately deferred for a single-poller deployment and starts when a trigger from its section occurs. Other review recommendations are intentionally out of scope.

Priorities indicate risk if the work remains incomplete: P1 is a security boundary, P2 is reliability or architectural-boundary work, and P3 is lower-risk boundary cleanup. Estimates are initial ranges of changed application and test lines combined; they exclude documentation, generated files, and dependencies. Keep each task below roughly 1,000 changed lines. If implementation reveals a larger scope, split the task before adding unrelated work. Update task status as work is completed.

Task IDs are stable. A letter suffix (`AH-02a`) marks a split of one original task. All changes must preserve [System Design §§4–5](../system_design.md) and [src/Agents.md](../../src/Agents.md); update the affected design when a task changes an agreed contract.

## Operational defaults

Operational defaults; implemented values are configurable, while values for pending tasks remain subject to confirmation.

- Completed inbox records: 7 days. Telegram keeps undelivered updates for at most 24 hours (Bot API), so deduplication needs a window above that, not an archive.
- Inbox claim lease: 300 seconds; the session advisory lock keeps a live handler from being reclaimed while it runs.
- Quarantine metadata (AH-04a): 30 days. Quarantined payload (AH-04b only): 7 days, purged earlier than the metadata and cleared after successful replay or discard; deferred replay attempts keep it quarantined until retry or expiry.
- Polling quiet-period threshold: 5 days without a received update. AH-02b implements it. Telegram may pick a random next `update_id` after at least 7 days of silence; the threshold leaves the 24-hour update-retention window and a safety margin.
- One idempotent cleanup console command, run periodically by cron or the project's scheduler, purges completed inbox/receipt data and logs only counts; AH-04a extends it for quarantine metadata.

## Phase 1 — Do now

### Guardrails

Tasks that make the boundary work verifiable and keep it from regressing.

- [x] **AH-10 — Architecture tests with a shrinking baseline** · Priority: P2 · Estimate: 150–350 lines
  - Use Deptrac for dependency-graph rules and the custom analyzer for Doctrine Collection semantics. Rules: Domain depends only on Core and an explicit documented allowlist: `Doctrine\Common\Collections\{Collection, ArrayCollection}`, used only for private ORM-mapped properties of entities and aggregates, and Symfony Uid. No public or protected signature in Domain may expose a Collection type; public contracts use arrays or domain types; Application never imports Infrastructure or Presentation; Presentation never imports business `Domain\Repository` interfaces; contexts depend only on Core, except consumers of the Currency module's published API (see AH-11). Presentation imports of Domain entities are not enforced yet; reconsider after AH-06c.
  - The Collection rule must inspect class members and ORM mapping, not only imports or dependency edges; an import-graph-only tool such as deptrac is insufficient by itself. Public contracts include public and protected method signatures and public and protected properties.
  - AH-11 introduces the Currency read-contract namespace `App\Currency\Application\ReadModel\`; the cross-context Currency exception is limited to published read contracts under that namespace.
  - Test both sides of the Collection rule with fixtures: a private `Collection` or `ArrayCollection` property mapped by the ORM is allowed; an unmapped property using either type is rejected; and a public or protected method signature or property exposing either type is rejected. The mapping check must use the project's actual ORM metadata or mapping declarations.
  - Baseline format: one committed file with a sorted list of entries without line numbers, so entries survive unrelated edits. Fields: `rule`, `source` (FQCN), `target` (FQCN), `owner`, and for deferred entries `reason` and `revisit`.
  - Owner values: either a task ID matching `AH-<number>[letter]` that exists in this backlog, or the literal `deferred`. A `deferred` entry requires a non-empty `reason` (one sentence on why no task owns it) and a `revisit` value (a task ID or a named review such as `AH-14 readiness review`); non-deferred entries must not carry `reason`.
  - CI fails on an invalid or unknown owner, a deferred entry missing `reason` or `revisit`, a new violation absent from the baseline, a Deptrac skip-baseline dependency without a matching owner entry, and a stale entry that no longer occurs, so additions and removals are enforced by the tool rather than trusted. A script prints open entries per owner and lists every deferred entry with its reason.
  - Initial owners, assigned when the baseline is generated:
    - Presentation → Catalog `Domain\Repository`: AH-05.
    - Presentation → Family/Identity repositories: `ResolveActiveFamilyForUser` → AH-06a; `JoinFamilyFlowHandler` → AH-06b; all other files → AH-06c.
    - Family Application → `Family\Infrastructure\Security\InvitationTokenGenerator`: AH-08.
    - Expense → `Currency\Domain\ValueObject\{ExchangeRateId, ExchangeRateValue}`: AH-07.
    - `ExpenseConversionSnapshot` → `Currency\Domain\Entity\ExchangeRate`: AH-11.
    - Currency → Family: AH-12.
  - A violation matching none of these gets a backlog owner or a `deferred` entry. A task is complete when no baseline entry names its ID; deferred entries never count as owned.
  - Test the rules against deliberately violating fixtures, including the Collection allow/deny cases above, and test the owner validation and stale-entry failure.
  - Run the Deptrac and custom architecture checks in a dedicated CI job. Deptrac enforces dependency-graph rules and its skip-baseline. `bin/check-architecture.php` uses `nikic/php-parser` for Collection semantics and verifies that every Deptrac skip-baseline edge has an owner entry, and every owner entry still exists; run via `composer architecture:deptrac` and `composer architecture:check`. Configurations and baselines are in `config/architecture/`.
  - Depends on: none.

- [x] **AH-09 — Integration test harness (PostgreSQL)** · Priority: P2 · Estimate: 250–500 lines
  - Confirm what already exists, then add only what is missing: a PostgreSQL service in CI, a base test case with per-test database reset, and a few example tests proving the harness works. Keep it separate from the unit suite so unit runs stay fast.
  - PostgreSQL is required as a safety net for the Application-boundary refactors and for AH-06b, which asserts concurrent-join behavior that in-memory doubles cannot prove. Provide helpers to run two operations concurrently on separate connections and to pause an operation at a named point (a barrier or hook), so tests can force exact interleavings.
  - Redis is not added here. The first Phase 2 task that needs it (AH-03) extends the harness with the Compose Redis major version, noeviction policy, and isolated test database.
  - Test that the harness starts clean, isolates tests, and fails visibly when the database is unavailable.
  - Depends on: none.

### Cheap safety fixes

Small changes that remove a security gap and a real silent-outage risk without concurrency machinery.

- [x] **AH-01 — Fail-closed webhook authentication** · Priority: P1 · Estimate: 100–250 lines
  - The webhook controller rejects every request while the configured secret is empty, regardless of delivery mode. Long-polling does not use the controller and stays usable without the secret.
  - Keep the committed `.env` value empty (move the example to documentation), so a missing deployment value can never fall back to a publicly known secret. Real values come from `.env.local` now and from container environment variables once deployment is set up; note this in the setup docs.
  - Reject missing, empty, or mismatched request tokens with a constant-time comparison. Never log the configured secret or the received token.
  - Test empty configuration, missing/empty/mismatched tokens, valid-token acceptance, and polling operation without a webhook secret.
  - Depends on: none.

- [x] **AH-16 — Safe polling offset after quiet periods** · Priority: P2 · Superseded by AH-02b
  - The initial latest-inbox-row offset guard was replaced by the durable checkpoint, epoch, and receipt design in AH-02b; its implementation and obsolete tests were removed.
### Application boundaries and shared contracts

Tasks for replacing direct business-repository access in Presentation and for settling shared types and module boundaries.

- [x] **AH-05 — Move Catalog flows behind Application use cases** · Priority: P2 · Estimate: 500–900 lines
  - Replace direct Catalog business-repository access in Telegram Presentation with Application queries and commands: store/category listing and updates, aliases, default categories, and name-input flows (including `StoreEntryScreen`, `CategoryEntryScreen`, and related handlers).
  - Keep authorization, family scoping, and mutation rules in Application; reuse existing queries and commands where suitable and add missing use cases rather than moving logic into Presentation.
  - Test the affected flows and use cases, including cross-family access rejection. Remove the corresponding AH-10 baseline entries.
  - Depends on: AH-10.

- [x] **AH-06a — Active family and Identity behind Application** · Priority: P2 · Estimate: 250–350 lines
  - Replace repository use in `ResolveActiveFamilyForUser`, including the active-family write, with an Application command and query. Keep Presentation responsible only for Telegram context and rendering.
  - Test family selection, active-family persistence, and unauthorized selection. Remove the corresponding baseline entries.
  - Depends on: AH-10.

- [x] **AH-06b — Invitation and join flows behind Application** · Priority: P2 · Estimate: 300–450 lines
  - Move invitation lookup, use-limit counting, and membership logic out of `JoinFamilyFlowHandler` into the existing join use case; keep transactional validation and use limits in the owning Application context.
  - Test already-member and concurrent-join behavior against real PostgreSQL, expired and exhausted invitations, and the Telegram flow. Remove the corresponding baseline entries.
  - Depends on: AH-10, AH-09.

- [x] **AH-06c — Family creation, settings, and members behind Application** · Priority: P2 · Estimate: 250–400 lines
  - Replace remaining Family/Identity repository access in family creation, settings, invitation management, and member screens with Application queries and commands; read-side data returned as view DTOs.
  - Test authorization and the affected flows; remove the remaining Family/Identity baseline entries.
  - Depends on: AH-06a.

- [x] **AH-07 — Move shared exchange-rate types to Core** · Priority: P3 · Estimate: 250–500 lines
  - Move `ExchangeRateValue` and `ExchangeRateId` to `Core`, alongside every other aggregate identifier and `MoneyAmount`/`CurrencyCode`; move their Doctrine types and update `doctrine.yaml`, the Expense and Currency references, mappings, and tests. `ExchangeRateLookupMissId` and all other Currency types stay in `Currency`.
  - Record in [System Design](../system_design.md) that Currency is a shared module (generic subdomain) used by Expense and Reporting, depending only on Core, instead of a standalone feature context.
  - Test value-object invariants and conversion persistence/serialization. Remove the Expense Domain/Infrastructure baseline entries.
  - Depends on: AH-10.

- [x] **AH-08 — Add an Application-owned invitation token port** · Priority: P3 · Estimate: 100–250 lines
  - Define the token-generation contract in `Family/Application`; the Infrastructure generator implements it and Application handlers receive the port instead of the concrete class. Hashing is pure and deterministic, so keep it outside the random-generation port.
  - Update wiring and tests; preserve token hashing and validation behavior. `JoinFamilyFlowHandler` stops using the generator when AH-06b lands.
  - Remove the corresponding baseline entries.
  - Done: Added the Application port, Infrastructure implementation, and separate deterministic hasher; existing token and hash behavior is preserved.
  - Depends on: AH-10.

- [x] **AH-11 — Currency-owned read contract for Expense** · Priority: P3 · Estimate: 100–250 lines
  - Introduce the `Currency\Application\Api\` namespace and replace `ExpenseConversionSnapshot`'s use of the `Currency\Domain\Entity\ExchangeRate` entity with a Currency-owned rate DTO (identifier, value, rate date, method, provider) published from it.
  - Test snapshot creation from the DTO and unchanged conversion behavior. Remove the baseline entry.
  - Done: Added `ExchangeRateReadModel` to `Currency\Application\Api`; Expense conversion snapshots, Telegram flows, and other bounded contexts use the published DTO, while Currency keeps its entity for internal caching and outcomes.
  - Depends on: AH-07.

- [x] **AH-12 — Make Currency independent of Family** · Priority: P3 · Estimate: 300–600 lines
  - Currency Application currently imports `Family\Domain` entities and repositories for membership authorization and the family's configured provider, and revalidates them before commit (`ExchangeRateResolutionService`, `ResolveExchangeRateHandler`). Keep that behavior, but define a Currency-owned port for "membership and rate settings of a family" and implement it in an adapter at the module edge that calls Family's Application API.
  - Currency Domain and Application then depend only on Core, so Expense and Reporting can both use the module.
  - Test authorization, settings revalidation before commit, and unchanged resolution behavior with a port test double; remove the Currency baseline entries.
  - Done: Added a Currency-owned family-settings port and DTO, backed by a narrow Family Application API adapter; initial authorization and worker revalidation are preserved without Family imports in Currency Domain/Application.
  - Depends on: AH-07, AH-10.

- [x] **AH-13a — Extract reusable expense-save rules from Telegram flows** · Priority: P3 · Estimate: 300–600 lines
  - The multi-step wizard, interaction state, callback data, keyboards, and texts stay in Presentation. Inventory the rules a web form or API would also need and move them to Application: idempotency-key derivation (`ExpenseConversionReviewAction`, `ExpenseEditConversionAction`, `ExpenseDraftSaveAction`), conversion-required decisions, and allocation rules. Short callback tokens may remain in Presentation.
  - For Presentation helpers and rules that read only `$session->draft`, pass `\App\Expense\Application\Draft\ExpenseDraft` directly instead of `ExpenseDraftSession`. Move reusable business rules to Application where appropriate; keep helpers that read or mutate Telegram interaction state, persist the session, or coordinate the wizard in Presentation.
  - Test the extracted rules without Telegram stubs; existing flow behavior must not change.
  - Done: Added Application-owned lookup-key generation, save decisions, and allocation validation; draft-only helpers now accept `ExpenseDraft`, while Telegram interaction state remains in Presentation.
  - Depends on: AH-10, AH-11.

- [x] **AH-13b — Whole-input expense validation and command preparation** · Priority: P3 · Estimate: 300–600 lines
  - Add a stateless Application service that validates a complete expense input at once, returns all problems, and prepares the command. Telegram uses it for final validation; a future web or API delivery can call it directly. Reuse the existing value-object rules instead of duplicating them.
  - Relation to existing work: this implements the Expense part of the **API collecting validator** item in the Pending list of [`refactoring_tasks.md`](refactoring_tasks.md). That item stays external and unscheduled for other forms; on completion, update its entry to say Expense input is done.
  - Test full-input validation, collected errors, and command preparation; Domain and command handlers stay unchanged.
  - Done: Added a stateless Application validator that collects currency, amount, allocation-count, and allocation problems and prepares `AddExpenseCommand`; Telegram validates before saving and dispatches that prepared command.
  - Depends on: AH-13a.

- [x] **AH-17 — Dispatch domain events after the outermost commit** · Priority: P2 · Estimate: 300–600 lines
  - First confirm the current behavior with PostgreSQL integration tests: (a) `postFlush()` runs while the join command's transaction is active; (b) after the join command completes and the EntityManager is cleared, reloading the user shows the new active family. If (b) fails, fix that persistence defect before continuing.
  - Commands use transactions opened by `SelectiveDoctrineTransactionMiddleware`; `OutboxEnvelopeHandler` and `DoctrineAsyncCommandQueue` open their own. Cover every outermost commit and rollback site in the implementation.
  - Declare the dispatch phase for each event handler and apply it to the existing `SwitchActiveFamilyOnMemberJoinedHandler`:
    - Use `event.transactional.bus` only for handlers whose changes must be atomic with the originating command. They dispatch after a flush and before commit, then flush again until no events remain. Enforce a configured follow-up-flush depth limit; exceeding it fails and rolls back the command.
    - The `MemberJoined` active-family switch is best-effort after commit: dispatch it on `event.bus` and execute the existing active-family command in its own transaction. If it fails, log the failure without rolling back the completed join; the user can select the family later.
    - `postFlush()` dispatches after-commit events immediately only when no transaction is active; otherwise, buffer them and dispatch only after the outermost commit (nesting level zero). Add `dispatchPending()` and `discardPending()`, called after every outermost commit and on every rollback respectively. Implement `ResetInterface` and clear the buffer on worker reset so failed flushes cannot leak events to later work. A listener failure after commit is logged and never reported as a command failure.
  - Test that an in-transaction handler's change commits with its command and rolls back with it; post-commit events are not dispatched before commit, after rollback, or after a failed flush; nested commands dispatch once after the outermost commit; listener failure leaves committed data intact; reset clears the buffer; and the follow-up-flush depth limit is enforced.
  - Depends on: AH-09. Schedule after AH-11, AH-12, AH-13a, and AH-13b; independent of AH-18.

- [ ] **AH-18 — Make command handlers return `void`** · Priority: P2 · Estimate: 600–900 lines
  - Inventory command handlers and callers before migration, then make command handlers return `void`; query handlers remain result-bearing in line with logical CQRS. Create commands accept aggregate identifiers from callers, which read any needed result through an Application query returning a DTO for that known identifier. Commands and handlers must not import Telegram or Presentation types.
  - Allow only this explicitly approved one-time-secret exception: `CreateInvitationHandler` / `CreateInvitationResult`. A result is permitted only when the handler creates a secret that cannot be recomputed or read by a query and the user must receive it; any additional exception requires an explicit decision. The exception contract is:
    - Keep the regular `dispatchCommand()` resultless. Add a separate synchronous result-returning path that only `CreateInvitationStep` uses.
    - Keep `rawToken` private behind a controlled accessor; redact it from `__debugInfo()` and `__serialize()`, expose no public property, and do not implement `JsonSerializable`, so `json_encode()` cannot reveal it. Generation and hashing stay in the Application use case; persist only the token hash.
    - Route the `CreateInvitation` command synchronously only. Exclude it from asynchronous delivery with an architecture rule and a route test: the async path stores handler outcomes in `command_executions`, while synchronous middleware must not persist the result.
    - Ensure the raw token never appears in logs, audit records, outbox rows, queue messages, `command_executions`, or exception messages.
  - Accept the bounded failure risk that a process can fail after commit but before displaying the link: the invitation remains active until its expiry (48 hours in the Telegram flow), appears in the invitation list, and can be revoked.
  - Make `JoinFamilyByInvitation` resultless; expected failures remain domain exceptions. Capture the family identifier and preview data before dispatch, then query current membership and family data after it. Do not rely on `GetJoinInvitationPreviewQuery` after the command, because consuming the last use may exhaust the invitation and make the preview unavailable.
  - Add architecture checks and shrinking-baseline entries owned by AH-18, plus unit tests for each migrated handler and tests for the invitation exception (accessor and redaction, `json_encode()`, synchronous-only routing, and absence of the token from persisted outcomes, logs, audit records, outbox rows, queue messages, and exception messages).
  - Migrate one context at a time, inventorying each context's handlers and callers first: Catalog, then Family and Identity, then Expense last because AH-13a and AH-13b reshape its save rules and command preparation.
  - Depends on: AH-10, AH-11, AH-12, AH-13a, and AH-13b. Independent of AH-17.

- [x] **AH-19 — Replace Expense's direct Family repository dependencies** · Priority: P2 · Estimate: 250–450 lines
  - Add a Family-owned published Application query/API for the settings snapshot needed by Expense add/edit. Keep family authorization and ownership checks in Family, return a typed contract, and avoid exposing Family repositories or exceptions to Expense.
  - Update `AddExpenseHandler` and `EditExpenseHandler` to call the API within the same transaction and under the same Family row lock as final-save revalidation. After acquiring that lock, re-check active family membership, then read fresh settings in the same transaction; do not use a cached, detached, or earlier snapshot. Keep the lock through final persistence so a deactivation or settings change cannot race past authorization or save a conversion against stale currency, provider, or timezone.
  - Add unit coverage for the published contract and PostgreSQL concurrency regression coverage for save/deactivation and final-save settings revalidation. Verify that a save serialized after a committed deactivation is rejected, while a save that acquires the lock first completes before deactivation. Assign these four AH-10 baseline edges to AH-19, then remove them when resolved: `AddExpenseHandler` and `EditExpenseHandler` to `FamilyRepositoryInterface` and `FamilyNotFoundException`. Do not remove unrelated Currency-provider entries.
  - Done: Added a Family-owned locked settings query with final membership revalidation, routed Add/Edit through its typed view while retaining the family lock through persistence, included add settings in the idempotency snapshot, and added PostgreSQL concurrency coverage for deactivation ordering and stale settings. Removed the four resolved Family dependency baseline entries; retained unrelated Currency-provider entries.
  - Depends on: AH-10, AH-09.

- [ ] **AH-20 — Separate Expense draft storage from Telegram interaction state** · Priority: P2 · Estimate: 350–750 lines
  - Give the transport-neutral Application `ExpenseDraft` and Telegram-owned `ExpenseDraftInteractionState` separate persistence contracts and stores. Keep Telegram UI steps, category-selection state, and callbacks out of Expense Infrastructure serializers; do not replace this ownership split with a neutral composite DTO.
  - Preserve Redis TTL, revision/fencing guarantees, and safe recovery when either store is missing or out of sync. Define how cross-store changes remain consistent: use one atomic Lua operation over both keys, or specify and test an explicit revision/CAS reconciliation protocol that cannot silently lose an in-progress draft.
  - New code must read legacy composite payloads until their original TTL expires without extending that TTL. On the first successful migration/write, carry the legacy key's remaining TTL to the new records and remove the legacy payload only after the split state is consistent; a partial migration must not let a later read resurrect stale legacy state. Test remaining-TTL preservation, legacy cleanup, partial-failure recovery, and no resurrection. Old and new application versions are not supported concurrently unless the task adds and tests an explicit compatibility protocol (such as dual-read/dual-write); document the required rollout order.
  - Draft cancellation/deletion must atomically remove both split records and any legacy payload; deleting only the new keys must not allow an unmigrated legacy draft to reappear. Add a regression test that cancels an unmigrated legacy draft and confirms it cannot be restored.
  - Update System Design §3 to describe the separate stores. Assign these five AH-10 baseline edges to AH-20, then remove them when resolved: `ExpenseDraftRepository` to `ExpenseDraftInteractionState` and `ExpenseDraftInteractionStateRepositoryInterface`; `ExpenseDraftSerializer` to `ExpenseDraftCategoryState`, `ExpenseDraftInteractionState`, and `ExpenseDraftStep`.
  - Test each store's round-trip and TTL, fencing/revision conflicts, missing/out-of-sync state recovery, and legacy composite payload compatibility. Keep Expense Infrastructure free of Presentation imports.
  - Depends on: AH-03, AH-09, AH-10.

- [ ] **AH-22 — Decompose oversized report outcome delivery coordinators** · Priority: P3 · Estimate: 250–450 lines
  - First map the actual responsibilities and collaboration boundaries in `ExpenseReportOutcomeDelivery` and `ExpenseReportExportOutcomeDelivery`. Extract a responsibility only when it has a distinct contract, lifecycle, or independently testable behavior; the named concerns below are review prompts, not a requirement to create one component per concern.
  - Candidate boundaries include outcome validation/reconciliation, stale-generation or recovery-context decisions, fenced target resolution, report-card delivery, export generation/upload, and delivery-failure retry handling. Share components only where report-result and export contracts genuinely match.
  - Keep each coordinator within the 350-line `src/Agents.md` limit where responsibility boundaries make that practical. Do not split or add indirection solely to meet the line limit; if a cohesive coordinator remains oversized, document why it is not safely divisible and propose a focused exception. Preserve authorization and recipient scope, stale-outcome rejection, durable undelivered outcomes, retry behavior, fencing, and at-least-once Telegram delivery.
  - Add focused unit coverage for each genuinely extracted component and retain flow-level regression coverage for success, failure, and recovery paths. Do not expand this task to other oversized files without a separate inventory and task.
  - Depends on: none.

## Phase 2 — Deferred until a trigger

Start these tasks when any of the following occurs:

- Webhook delivery is enabled.
- Updates are processed in parallel, or more than one bot instance runs.
- More than one outbox publisher is planned or enabled.
- More than two active families use the bot (an active family has saved at least one expense in the previous 30 days), or family creation is opened to people the owner has not invited (open registration).
- A production deployment is prepared (AH-14).
- An incident occurs: duplicated side effects, a stuck poller, or lost updates.

Risks accepted until then, with a single sequential poller:

- A crash between an effect and completion can repeat a user-visible message; saving an expense is already protected by `ExpenseSaveAttempt`.
- An update recorded but not processed before a crash is re-requested only while Telegram still holds it (at most 24 hours); AH-02b preserves offsetless recovery but ordinary inbox rows do not retain delivery payloads, so a longer outage can still lose an unprocessed update. AH-04b retains only quarantined payloads for seven days.
- Concurrent updates for one chat need parallel processing, which a single sequential poller does not do.
- An exception raised outside the handler-level catching (inbox, context resolution, database) stops the poller on the same update until it is fixed; AH-04a addresses this.

AH-02a makes inbox claims and crash recovery durable; AH-02b adds durable polling checkpoints and quiet-period recovery. Do not enable webhook delivery or parallel processing until AH-03 and AH-15 are complete.

### Update reliability

Tasks for durable inbox processing, chat-level serialization, idempotent effects, and poison-update recovery.

- [x] **AH-02a — Atomic inbox claim, lease, and delivery model** · Priority: P2 · Estimate: 250–450 lines
  - Replace read-then-insert with an atomic claim keyed by Telegram `update_id` (for example `INSERT … ON CONFLICT`). Duplicate or concurrent deliveries must not route concurrently. Track claim ownership and a lease, and recover claims abandoned by a crashed process once the lease expires.
  - Delivery model, stated in [System Design §5](../system_design.md#5-telegram-updates-and-interaction-state): processing is at-least-once. A process can crash after an effect and before completion is recorded, so the update is processed again after the lease expires; exactly-once is not claimed. Repeated durable effects are prevented by effect-level idempotency (AH-15), not by the inbox. Record completion only after routing finishes without an unhandled failure.
  - Test against real PostgreSQL: duplicate and concurrent claims, abandoned-claim recovery, and a failure injected after an effect but before completion marking, asserting the update is redelivered and processed again as the model expects.
  - Done: Replaced the read-then-insert path with an atomic owner-token/lease claim, held a PostgreSQL session advisory lock through routing, and made polling/webhook delivery retry active claims without advancing or acknowledging them. Added PostgreSQL coverage for concurrent claim ownership, expired-lease recovery, stale-owner rejection, and at-least-once redelivery after an effect failure.
  - Depends on: AH-09.

- [x] **AH-02b — Durable checkpoint, receipts, and quiet-period recovery (full)** · Priority: P2 · Estimate: 400–650 lines
  - Replaced the minimal AH-16 guard with the durable design below; AH-16 is retained only as a superseded history entry.
  - Keep a durable checkpoint record, separate from inbox rows, with `checkpoint_update_id` (nullable), its receipt sequence, `last_received_at`, `epoch`, and `mode` (`normal` or `recovering`). First check whether the polling offset is already stored independently of inbox rows. The checkpoint applies to polling only; webhook delivery has no offset.
  - Receipts: the inbox row stays unique by `update_id` and remains the processing and claim record (AH-02a). Add a delivery receipt, unique on `(epoch, update_id)`, with a monotonic receipt sequence and a reference to the inbox row. A delivery is recorded in one transaction that finds or creates the inbox row and creates the receipt for the current epoch if it does not exist yet. A receipt is done when its inbox row is durably processed or quarantined, so a redelivery of an update that already completed in an earlier epoch yields a current-epoch receipt that is immediately done and does not process the update again; a redelivery of an update still being processed waits for that single processing. Repeated deliveries within one epoch reuse the existing receipt.
  - Normal rule (`mode = normal`): "contiguous prefix" is taken over receipts in receipt-sequence order, which is Telegram's delivery order, not arithmetically consecutive `update_id` values. The checkpoint is the `update_id` of the highest-sequence receipt whose predecessors are all done, and the next `getUpdates` offset is that value plus one. Never compute it as `update_id - 1`. The checkpoint is written only after the receipts it covers are done, and a new offset is used only after that write succeeds.
  - Why recovery exists: after at least a week without updates Telegram may choose a random next `update_id`, possibly lower than the stored checkpoint, and an offset above it confirms and silently discards the new update on Telegram's side. The receipt sequence cannot prevent that.
  - Entering recovery: when `mode = normal` and `now - last_received_at` reaches the quiet-period threshold in [Operational defaults](#operational-defaults), or the record is missing or corrupt (fails validation), one transaction sets `mode = recovering`, increments `epoch`, and clears `checkpoint_update_id` (the previous value is logged). Only after that transaction commits may the first poll without an offset happen.
  - While recovering: every `getUpdates` call omits the offset, including after empty batches, and recovery stays active until a checkpoint of the current epoch exists. Every delivered update gets a current-epoch receipt as described above, even when its inbox row comes from an earlier epoch. `last_received_at` changes only in the same transaction that records receipts; empty batches, processing, and crashes change neither it nor `epoch`. The checkpoint is never taken from the batch. It advances only through the contiguous prefix of done receipts, across epochs. When that prefix first includes a receipt of the current epoch, one transaction writes `checkpoint_update_id` and sets `mode = normal`; only then is an offset sent. Because the mode and epoch are persisted before any poll without an offset, a crash or restart at any step resumes in `recovering` and never returns to the stale offset.
  - Failure classification: a missing or corrupt record enters recovery as above. Storage that is temporarily unavailable (connection error, timeout, failed read or write) is neither recovery nor permission to continue: the repository must distinguish "not found" from "error", and on error polling pauses with backoff, with no `getUpdates` call, no mode, epoch, or checkpoint change, and no processing without a durable claim. A failed write when entering recovery means no poll without an offset; a failed write when advancing the checkpoint means no new offset.
  - Purge completed inbox rows and receipts after the retention in [Operational defaults](#operational-defaults) using the shared cleanup command, but never a receipt above the checkpoint. Purging must never move the checkpoint backwards, lose `last_received_at`, `epoch`, or `mode`, or cause replay of acknowledged updates.
  - Test against a fake Telegram client that implements the documented confirm-on-offset behavior (updates with an identifier below the offset are dropped):
    - A lower random identifier after the quiet period is delivered, and an interval just under the threshold keeps the normal offset.
    - A missing record and a corrupt record both enter recovery.
    - Recovery after a missing or corrupt record receives only an update that already completed in an earlier epoch: it gets a current-epoch receipt, recovery exits with the correct checkpoint, and the handler is not invoked again. A variant where that earlier row is still unprocessed exits only after it completes once.
    - A read failure makes no `getUpdates` call and no transition, and a failed write when entering recovery makes no poll without an offset.
    - An empty batch keeps recovery active. A crash after entering recovery, and a crash after a batch is recorded but before it is processed, both resume in recovery and re-receive unprocessed updates.
    - The checkpoint does not advance until the prefix is complete, and recovery exits only on a current-epoch receipt.
    - Gaps in `update_id`, out-of-order completion, restart, and cleanup that retains receipts above the checkpoint.
  - Done: Added a singleton PostgreSQL polling checkpoint, epoch-scoped idempotent delivery receipts, contiguous-prefix advancement, and offsetless recovery for missing/corrupt state or five quiet days. The poller pauses with exponential backoff on persistence failures, and `app:telegram:retention:cleanup` prunes only completed rows covered by the checkpoint. Added PostgreSQL coverage for lower IDs, current-epoch duplicates, out-of-order completion, corruption recovery, and cleanup preservation. AH-04a makes durable quarantine terminal for checkpoint progress; AH-04b adds replay of minimal quarantined payloads for seven days. Ordinary delivery payloads are still not retained, so a long outage can lose an unprocessed update after Telegram's 24-hour delivery window.
  - Depends on: AH-02a.

- [x] **AH-03 — Serialize updates per private chat with fencing** · Priority: P2 · Estimate: 500–900 lines
  - Guarantee model: the per-chat lock is a best-effort serializer that reduces conflicts and keeps per-chat ordering in the normal case. It is not what makes effects correct, because no lock can guarantee validity after a dropped connection or a stall, and a check before a write leaves a gap. A version compare-and-set alone is not fencing either: a stale handler holding the old version can still win it before a newer holder writes. Correctness comes from one fence token enforced at each resource:
    - Fence token in PostgreSQL: a `telegram_chat_fence(chat_id, token)` table. Taking a chat takes the advisory session lock (non-blocking try) and atomically increments the token, which the handler keeps in its processing context. Rows are never deleted or reset.
    - Redis state fence: acquisition ends by publishing the token to the chat's Redis meta key (a Lua script sets `fence = max(fence, token)`), before the handler reads state. Every state write is one Lua script on that key and succeeds only if `token >= fence` and the version counter equals the expected value; it then increments the counter and sets `fence = token`. A stale write therefore either lands before the newer holder published, so the newer holder's read already includes it (a valid serial order, no lost update), or fails after publication.
    - Database effects: synchronous commands executed during an update carry the token (for example as a Messenger stamp). A middleware ordered inside the command's transaction reads the fence row with `FOR SHARE` and aborts the transaction if the token differs. A newer holder's increment waits for an in-flight command transaction, so a stale action either commits before the newer holder starts or is rejected, never after.
    - Asynchronous work: a fence check at execution time is the wrong tool, because the token advances with every update and would reject legitimate queued work. Instead, enqueueing must be atomic with the fenced command: every asynchronous message an update produces is an outbox row written inside the command's own transaction and published afterwards by the relay, so a stale handler cannot enqueue. Preflight, the first step of this task: verify this in the code for every asynchronous message an update can produce (domain events, and messages dispatched directly from Presentation or handlers) and record the result in System Design. If any path enqueues outside a fenced command transaction, AH-03b is mandatory. Safety of queued work against other writers is domain-level and is classified in AH-15.
    - External calls: Telegram cannot be fenced; the at-least-once model of AH-02a applies.
  - State meta contract: the Redis meta key holds the counter and the fence. Every transition, including create, update, delete, and expiry-driven recreation, increments the counter; deletion writes through the counter instead of resetting it. The expected value for absent state is the counter observed at read (0 when absent). The meta TTL must exceed the handler deadline plus the inbox lease and is refreshed on each write, so a stale holder never sees a reused version (ABA). Loss of Redis data loses the state itself; the handler then starts from the default state, which is accepted.
  - Residual guarantee, stated in [System Design §5](../system_design.md#5-telegram-updates-and-interaction-state): durable business data is never changed by a stale action. Interaction (wizard) state can briefly diverge from committed data when a stale handler commits a command before a newer holder takes the chat and then fails its state write; that update is re-run against current state under the AH-02a lease, and the flow converges when the user continues.
  - Backend decision: a PostgreSQL session-level advisory lock following the `PostgresCommandExecutionLock` pattern, released in `finally` and automatically when the session ends, with a handler deadline derived from the Telegram client timeouts and retries. It adds no dependency and needs no TTL. Because fencing carries correctness, a Redis lock (`symfony/lock`, a new dependency, TTL above the deadline, refresh at step boundaries) would differ only operationally; the fence stays in PostgreSQL either way. Switch only if holding one database connection per in-flight update becomes a measured problem.
  - Applicability: required for webhook delivery and any parallel processing. A single sequential poller already serializes updates (Telegram rejects concurrent `getUpdates`), but the processor must not depend on that. Document that FIFO ordering is not guaranteed.
  - Extend the AH-09 harness with a real Redis service (same major version and `noeviction` policy as `compose.yaml`, isolated per test), which the Lua compare-and-set and fencing assertions need.
  - Test with two different updates of one chat, on real PostgreSQL and Redis:
    - Stale handler A read state version `v` and lost its session; B incremented the PostgreSQL token and published it but has not written state: A's compare-and-set from `v` fails.
    - A's write lands in the window after B's PostgreSQL increment and before B's publication: it succeeds and B's subsequent read includes it.
    - A stale handler dispatches a command and it is rejected with no durable effect; a command that commits before the newer holder acquires leaves the newer holder waiting and ordered after it.
    - Delete then create and expiry then recreate never reuse a version.
    - Same-chat non-overlap, cross-chat concurrency, release after exceptions and on session termination, the handler deadline, and retry when the lock is unavailable.
  - Depends on: AH-02a, AH-09. Enablement gate: do not enable webhook delivery or parallel processing until AH-15 is also complete, and AH-03b too if the preflight triggers it, because rejected or failed updates are retried and rely on AH-15 for repeat safety. Otherwise AH-03 and AH-15 are independent and can proceed in parallel.
  - Done: Added a PostgreSQL session-level per-chat lock and durable monotonic fence row, Redis Lua fence/version CAS for interaction-state reads and writes, and fence-stamped synchronous command validation under `FOR SHARE`. A lock-busy update releases its claim before routing; failures after routing retain the lease to avoid immediate duplicate effects. AH-03b subsequently moved update-triggered asynchronous enqueueing into the originating `command.bus` transaction and added a guard against enqueueing without one. Added real PostgreSQL/Redis tests for stale writes, row-lock ordering, same-chat exclusion, cross-chat concurrency, deadline, and session-loss release; updated the system design gate.

- [x] **AH-03b — Atomic enqueue with fenced commands (conditional)** · Priority: P2 · Estimate: 200–500 lines
  - Start only if the AH-03 preflight finds an asynchronous message that an update can enqueue outside a fenced command transaction. Otherwise leave it unscheduled and keep the preflight result in System Design.
  - Route every such message through the transactional outbox: write the outbox row on the command's own connection inside the fenced transaction and let the relay publish it after commit. Forbid direct asynchronous dispatch from Presentation and handlers outside a command transaction, enforced by an AH-10 rule whose baseline entries are owned by this task. A message that genuinely cannot be written transactionally must carry an idempotency key and be classified in AH-15.
  - Test that a stale handler's rejected command leaves no outbox row and no published message, that a committed command's outbox row survives a crash before publication and is published later, and that the architecture rule fails on a direct-dispatch fixture.
  - Depends on: AH-03, AH-09, AH-10.
  - Enablement gate: see AH-03. From AH-10 the rule framework, baseline file, and owner validation must already be merged; this task adds one rule and its baseline entries with owner AH-03b.
  - Done: Routed update-triggered rate resolution and report generation/export through transactional command handlers; the outbox adapter now requires an active transaction on the EntityManager connection and leaves transaction ownership to middleware. Added the async-dispatch architecture rule and PostgreSQL coverage for stale-fence rollback and relay publication after a committed row survives process loss. No current source violations remain, so no stale AH-03b exception entries are retained in the baseline.

- [x] **AH-15 — Idempotent effects of Telegram-triggered processing** · Priority: P2 · Estimate: 400–700 lines
  - Inventory every durable effect a routed update can produce: commands dispatched from Presentation, interaction-state writes, outbox messages, asynchronous handlers they trigger, and Telegram API calls. Classify each as naturally idempotent, idempotent through an existing key, or not yet idempotent.
  - Give each non-idempotent command a key derived deterministically from `update_id` and the command purpose (never random), using the existing command-execution idempotency mechanism. The key deduplicates repeats of the same update only; protection against a stale handler from a different update is the AH-03 fence, not the key.
  - Asynchronous handlers: for each one that changes shared business data, require an in-transaction precondition (an aggregate revision or expected state carried in the message, or a uniqueness constraint) or record why none is needed, for example because the write is append-only, commutative, or an upsert on a natural key. A handler with neither is a defect to fix in this task. Also classify any asynchronous message that is not an outbox row written in a command transaction; each must be keyed and classified here, or moved by AH-03b.
  - Telegram sends are not exactly-once: prefer editing in place, treat "message is not modified" as success, and accept a repeated plain send after a crash. Document this contract in [System Design §5](../system_design.md#5-telegram-updates-and-interaction-state).
  - Test, against real PostgreSQL, a failure between each classified command's commit and update completion followed by redelivery (durable state changes once, only user-visible sends may repeat), and a conflicting concurrent write against each classified asynchronous handler.
  - Depends on: AH-02a, AH-09.
  - Enablement gate shared with AH-03: webhook delivery and parallel processing require both, plus AH-03b if triggered.
  - Done: Added deterministic update-purpose execution keys for non-idempotent family, invitation, settings, identity, expense-save, report-draft, rate-resolution, and export effects. Documented natural-key/revision protections for other commands, transactional outbox/inbox behavior, asynchronous write preconditions, and at-least-once Telegram delivery. Added PostgreSQL redelivery tests for synchronous writes, a concurrent report-generation conflict test, and a concurrent exchange-rate natural-key upsert test.

- [x] **AH-04a — Minimal quarantine, operator visibility, and cleanup** · Priority: P3 · Estimate: 300–500 lines
  - After a bounded number of attempts, atomically persist `update_id`, failure class, sanitized error, attempt count, and first/last failure times before advancing the checkpoint or acknowledging a webhook. Do not store the Telegram payload. If persistence fails, do not advance or acknowledge; once quarantine is durable, later updates must not be blocked.
  - Operational process: log each quarantine at error level with `update_id`, failure class, and attempt count only, and provide a console command that lists quarantined updates. Purge records after the quarantine retention in [Operational defaults](#operational-defaults) using the shared cleanup command. Without payload the user recovers by repeating the action.
  - Test attempt limits, durable-before-advance ordering for polling and webhook delivery, continuation, persistence failure, listing, retention cleanup, and payload-free logs.
  - Done: Added bounded failure metadata and atomic quarantine after five processing attempts; webhook retries transient failures and acknowledges durable quarantine, while polling advances only after processed/duplicate/quarantined outcomes and backs off on no checkpoint progress. Added the quarantine listing command and separate seven-day processed/30-day quarantined cleanup, with PostgreSQL and unit coverage. AH-04b adds an opt-in replay payload for the quarantine flow.
  - Depends on: AH-02a, AH-02b.

- [x] **AH-04b — Quarantine replay and discard (conditional)** · Priority: P3 · Estimate: 250–450 lines
  - Start only when one of these occurs: a quarantined update represents an action the user cannot simply repeat, or the same failure class quarantines updates in three or more incidents within 30 days and recovery after a fix is wanted. Otherwise leave it unscheduled and revisit it during the AH-14 readiness review.
  - Store a minimal replay payload with the shorter payload retention from [Operational defaults](#operational-defaults), restrict access to it, and never log update content. Provide console commands (no web surface) to replay and discard; both clear the payload.
  - Test replay, discard, payload retention cleanup, and access restrictions.
  - Done: Added a minimal JSONB replay payload with seven-day expiry, console-only replay and discard commands, and cleanup that removes expired payloads without depending on checkpoint availability. Replay acquires the inbox advisory lock and routes through the normal processor; successful replay clears the payload, failed replay does not renew its expiry, and malformed scalar fields are omitted. Payload contents are omitted from metadata listings, output, and logs.
  - Depends on: AH-04a.

- [ ] **AH-21 — Make the outbox relay safe for multiple publishers** · Priority: P2 before relay scale-out · Estimate: 300–550 lines
  - Before running more than one outbox publisher, atomically claim durable, disjoint batches with an owner and expiring lease. Publish to the broker outside the short claim transaction; only the current claim owner may mark rows published or release/renew its claim.
  - No currently registered async message stream requires FIFO ordering. Do not add ordering keys or per-key claim/publish machinery in this task; a `FAILED` row after the bounded publication attempts does not block other rows. If a future stream requires ordering, create a separate task that defines both publication ordering and consumer-side serialization, because ordered publishing alone does not guarantee ordered processing by parallel consumers.
  - Renew a claim before its lease expires while a batch is being published. If renewal fails or ownership is lost, the publisher must stop starting further publishes and must not update or release rows owned by another publisher. An already in-flight publish may still be confirmed after lease loss and be published again by the new owner; preserve at-least-once delivery and rely on consumer inbox deduplication, not exactly-once claims.
  - Manual retry of a `FAILED` row must re-enter the same atomic claim/lease and ownership-checked publish/status path; it must not dispatch directly around the relay. Define the operator retry transition, and verify a failed row remains available for manual retry without blocking later pending rows.
  - Add PostgreSQL concurrency tests proving two publishers claim disjoint rows, expired claims are recovered, stale owners cannot update status, lease renewal/loss is safe for long-running batches, manual retry follows the claim path without blocking other rows, and crash-after-confirm preserves the documented at-least-once behavior. Do not add ordering-key tests unless a concrete ordering requirement is discovered and separately approved.
  - Depends on: AH-09.

### Deployment readiness

- [ ] **AH-14 — Production runtime image** · Priority: P3 (raise to P2 before webhook mode or deployment) · Estimate: 150–400 lines
  - The `prod` stage must install dependencies (`composer install --no-dev --optimize-autoloader`), enable opcache, and provide an HTTP runtime for the webhook; add health checks for the long-running workers and move secrets to container environment variables.
  - Until this lands, long polling remains the supported runtime. AH-01 applies to webhook delivery only. AH-02a, AH-02b, and AH-15 apply to every delivery mode, because a crashed or restarted poller redelivers updates. AH-03 applies wherever updates can be processed in parallel, and the processor must not assume a single sequential poller. Production webhook delivery requires all of them, including AH-03b if its preflight triggers it.
  - Test that the image builds, boots, and serves the webhook endpoint.
  - Depends on: AH-01.

## Suggested order

Phase 1:

1. AH-10 and AH-09, together with AH-01 (required before webhook delivery is enabled).
2. AH-08 and AH-07 in parallel; AH-11 and AH-12 after AH-07.
3. AH-05, then AH-06a–c (parallel where possible).
4. AH-13a, then AH-13b.
5. AH-17 and AH-18 in parallel after AH-11, AH-12, AH-13a, and AH-13b.
6. AH-19 after AH-09 and AH-10; AH-20 after AH-03, AH-09, and AH-10.
7. AH-22 once report generation and export delivery behavior is stable; it is independent of AH-19 and AH-20.

Phase 2, when a trigger occurs:

1. AH-02a, then AH-02b (full), whose durable checkpoint supersedes AH-16's offset guard.
2. AH-03 and AH-15 in parallel; AH-03b only if the AH-03 preflight requires it; enable webhook delivery or parallel processing only after all of them.
3. AH-04a/b only if poison updates occur in practice; AH-14 before deployment.
4. AH-21 before running more than one outbox publisher.
