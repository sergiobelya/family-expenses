# Phase 3 — Currency, Reporting, and Search Tasks

This backlog implements [System Design §8](../system_design.md#8-phase-3--currency-reporting-and-search) against the policies in [Business Requirements §§7–9](../business_requirements.md#7-currency-settings-and-conversion), [NFRs §§1–3](../nfr_requirements.md#3-reliability-and-technical-constraints), and the [Add Expense](../specs/add_expense.md), [History and Search](../specs/expense_history.md), and [Reports](../specs/expense_reports.md) UI specifications.

Phase 3 covers currency-rate retrieval and caching, expense conversions, reports and CSV/XLSX exports, and cross-currency amount search. Recurring expenses are a separate Phase 4 workstream in System Design; their requirements remain in Business Requirements §11 and are not decomposed here. Reporting-currency changes do not trigger automatic historical recalculation.

Estimates are initial ranges for changed application and test code; they exclude generated files and dependencies. Keep each task below roughly 1,000 changed lines. If implementation reveals a larger scope, split the task before extending it with unrelated work. Update task status as work is completed.

## Shared asynchronous foundation

- [x] **P3-00 — Complete RabbitMQ async execution foundation** · Estimate: 600–900 lines
  - Add the RabbitMQ Messenger transport dependency and runtime configuration; run the outbox publisher and lane-specific queue consumers as separate supervised services instead of leaving the application on the Doctrine transport default.
  - Complete the versioned generalized `OutboxEnvelope` path for domain events and application commands; use stable language-neutral message type identifiers and payload contracts, atomically persist `CommandExecution` plus outbox work, and route by the persisted destination lane. Configure consumer retries and failure transports; consumers must tolerate at-least-once delivery using stable message IDs and command idempotency keys.
  - Add durable `CommandExecution` tracking for pending and final outcomes, including idempotency and retrieval of undelivered results; keep use-case-specific authorization and user messaging in the dependent tasks.
  - Test prompt acknowledgement, worker restarts, broker outages/recovery, duplicate delivery, consumer failures, and retaining outcomes when Telegram delivery fails.
  - Implemented: AMQP Messenger transport with supervised `domain-events`, `interactive`, and `reporting` consumers, lane-specific failure transports, a generalized transactional outbox for commands and events, inbox deduplication, and durable idempotent command outcomes with failed-command retry recovery.
  - Depends on: none.

## Currency rates

- [x] **P3-01 — Rate persistence and schema** · Estimate: 400–700 lines
  - Add the PostgreSQL models, mappings, repositories, types, indexes, and migration for `ExchangeRate` and `ExchangeRateLookupMiss`, following NFR §2.
  - Cover exact lookup keys, provider/blended scopes, decimal preservation, expiry fields, and replacing a negative entry after a successful rate is stored.
  - Implemented exact-key DBAL upserts with partial unique indexes, custom UUID/currency/decimal types, and atomic removal of a matching miss after a successful rate write.
  - Depends on: none.

- [x] **P3-02 — Frankfurter adapter** · Estimate: 250–500 lines
  - Add the Currency-owned provider port and Frankfurter v2 HTTP adapter, including provider-specific and blended-feed requests, response validation, and normalized rate metadata.
  - Map the provider identifiers accepted by family settings; cover malformed/no-rate responses and the adapter's configured timeout/error behavior with focused tests.
  - Implemented: typed Currency provider port and quote, Frankfurter provider/blended routes, strict response parsing with exact decimal preservation, a five-second request limit, and distinct confirmed-miss/technical-error outcomes.
  - Depends on: none; may proceed in parallel with P3-01.

- [x] **P3-02a — Expand supported rate providers** · Estimate: 200–400 lines
  - Add a Currency value object as the single source of truth for the statically supported Frankfurter provider IDs and display names; include all providers that cover currencies from `CurrencyCode::SUPPORTED`.
  - Validate provider IDs against that list and use it in family creation/settings and the Frankfurter adapter; do not discover providers at runtime.
  - Test the supported provider list, ID validation, and fallback when a selected provider has no rate for a requested pair.
  - Implemented: statically curated provider IDs/names for all 111 Frankfurter sources overlapping supported currencies, with shared ID validation, paginated family selectors, and adapter/resolver fallback coverage.
  - Depends on: P3-02.

- [x] **P3-02b — Expand family currency selection** · Estimate: 400–800 lines
  - Offer all currencies in `CurrencyCode::SUPPORTED` for both expense-entry and reporting currency during family creation and in family settings, instead of limiting the choices to four currencies.
  - Reuse the expense currency selector's quick choices, localized currency names, search, and pagination; include recently used family currencies in settings when available, without duplicates. Keep expense-entry and reporting currency as independent choices.
  - Test available options, search/pagination, current-value handling, and persistence in both setup and settings flows.
  - Implemented: family setup and settings now offer supported currencies through quick/recent choices and a localized, searchable, paginated catalog; each setting is saved independently.
  - Depends on: none; may proceed in parallel with P3-02a.

- [x] **P3-03 — Rate-cache lifecycle** · Estimate: 350–700 lines
  - Implement current-date Redis caching and historical PostgreSQL positive/negative caching, applying the TTL and requested-date rules in System Design §8.
  - Test cache hits, expiry, provider-scope isolation, confirmed misses, and previous-day lookups as separate keys; technical failures must not become negative-cache entries.
  - Implemented: exact-scope Redis entries for current-date rates/misses with configurable one-hour TTL, historical PostgreSQL freshness/negative-cache TTL policy, and cache lifecycle tests for expiry and date/provider isolation.
  - Depends on: P3-01.

- [x] **P3-04 — Rate resolution and source/date fallback** · Estimate: 700–900 lines
  - Implement the cache-first resolver for configured-provider then broader-source lookups, exact requested dates, and the allowed previous-day fallback.
  - Cover cache hits, current-date lookups, fallback provenance, confirmed misses, and technical provider failures without creating false negative-cache entries.
  - Implemented: cache-first exact-date resolution with configured-provider and blended-source fallback, separate previous-day lookup keys, current-date latest requests, and technical quote validation.
  - Depends on: P3-02, P3-03.

- [x] **P3-04a — Queued rate lookup and outcome handling** · Estimate: 500–800 lines
  - Add the application request and `interactive` command path for cache misses/refreshes; persist idempotent work and completed outcomes through the generalized outbox.
  - Revalidate family membership, provider, timezone, and reporting currency in the worker; distinguish confirmed absence from retryable technical failures.
  - Verify that cache hits return without queueing and misses are acknowledged without performing provider HTTP work in the update path or holding expense write transactions open.
  - Implemented: typed rate-lookup messages, durable outcome serialization, idempotent enqueue, and worker-side authorization/settings checks before committing results.
  - Depends on: P3-00, P3-04.

## Expense conversions

- [x] **P3-05 — ExpenseConversion model and persistence** · Estimate: 400–800 lines
  - Implement the versioned conversion entity, repository, mapping, and migration using NFR §2; preserve rate type, source/provider provenance, effective date, and supersession history.
  - Add application/domain tests for manual and automatic conversions, reporting-currency applicability, and version replacement without changing original expense values.
  - Implemented: versioned conversion entity with exact rate/amount snapshots and provider provenance, family-scoped DBAL persistence with atomic replacement/supersession, XML mapping, and PostgreSQL constraints.
  - Depends on: P3-01.

- [x] **P3-06 — Add Expense conversion flow** · Estimate: 500–900 lines
  - Complete AE-10/AE-12 conversion review: use an immediate rate-cache hit, queue a lookup on a miss, allow manual rate or save without conversion, and skip conversion when source and reporting currencies match.
  - Persist an accepted conversion atomically with the expense and allocations; revalidate draft revision and the reporting-currency snapshot before save.
  - Cover automatic, manual, unavailable, technical-failure, stale-result, and same-currency paths.
  - Implemented: AE-10/AE-12 review with cache-first queued rate resolution, manual-rate and explicit save-without-conversion choices, exact-decimal rounding, revision/settings revalidation, and atomic expense/conversion persistence; review outcomes refresh on the next draft interaction.
  - Depends on: P3-04a, P3-05.

- [x] **P3-07 — Saved conversion on expense details** · Estimate: 200–400 lines
  - Show the latest applicable saved conversion on HS-03 and keep the details view read-only: opening it must not request rates or create/update conversions.
  - Test same-currency display, applicable and superseded conversions, no conversion, and family scoping.
  - Implemented: family-scoped details queries load only the active conversion for a different reporting currency; HS-03 shows the saved amount, rate type, source/date, and fallback provenance without rate lookups or writes.
  - Depends on: P3-05.

- [x] **P3-08 — Edit Expense conversion flow** · Estimate: 500–900 lines
  - Add conversion review to HS-04, following the reuse and rate-selection rules in Business Requirements §6.6 and the History UI specification.
  - Keep the existing expense unchanged until confirmation; save the edited expense, allocations, and selected conversion atomically, and reject stale revisions or changed family settings.
  - Cover same-currency edits, reusable prior rates, currency/date changes, manual rates, unavailable rates, and technical lookup failures.
  - Implemented: HS-04 reuses a saved exact-pair/date rate for amount-only edits, performs cache-first queued resolution after currency/date changes, supports manual/retry/save-without choices, and atomically versions the edited expense and conversion with optimistic revision/settings checks.
  - Depends on: P3-04a, P3-05.

## Reports and exports

- [x] **P3-09 — Report query and aggregation** · Estimate: 500–900 lines
  - Implement family-scoped report queries and exact-decimal aggregation for periods, time buckets, optional store/category breakdowns, saved conversions, and incomplete totals.
  - Apply category allocation rounding as defined by Business Requirements; exclude soft-deleted expenses and do not write expenses or `ExpenseConversion` records.
  - Test period boundaries, grouping combinations, conversion selection, partial totals, and allocation rounding.
  - Implemented: membership-authorized family-scoped read queries, exact minor-unit totals, daily/weekly/monthly/whole-period buckets, optional store/category breakdowns, deterministic largest-remainder allocations, applied-rate provenance, and partial totals without writes.
  - Depends on: P3-05.

- [x] **P3-10 — Asynchronous report generation and outcomes** · Estimate: 500–900 lines
  - Add the `reportId`-based reporting command through the reporting outbox and persist pending/final command outcomes via `CommandExecution`.
  - Revalidate membership and frozen family settings in the worker; resolve required rates, calculate the result, and preserve distinct unavailable/technical-failure outcomes.
  - Verify repeated taps do not duplicate work and that generation remains asynchronous even when every rate is cached.
  - Implemented: reporting command and worker operate on a frozen report snapshot; result/status are saved on the durable report and delivery uses the application outcome contract.
  - Depends on: P3-00, P3-04a, P3-09, P3-17.

- [x] **P3-11 — Report settings and rate-choice UI** · Estimate: 600–900 lines
  - Implement RP-01–RP-03: period/grouping settings, pair-specific choices, report-only manual rates, automatic-rate selection, and explicit final `Generate report` confirmation.
  - Persist draft settings and choices on each change; preserve manual choices across provider changes and rate failures. Localize new strings in supported languages.
  - Changing settings from a generated report creates a new draft with the same period/grouping and current family settings; start it with automatic choices and do not copy manual rates.
  - Test that manual rates survive provider changes and that reviewing or changing choices alone never starts report generation.
  - Implemented: family-scoped PostgreSQL drafts, timezone-aware month/date selection, grouping controls, durable pair-specific choices, manual-rate confirmation, and explicit generation dispatch; localized for `en`, `uk`, `pl`, and `ru`.
  - Covered picker parsing/navigation, pair authorization, durable manual-choice preservation, callback bounds, final-action ordering, and separation between review and generation.
  - Depends on: P3-10, P3-17, P3-18.

- [x] **P3-12 — Report result and pagination UI** · Estimate: 400–800 lines
  - Implement RP-04/RP-06 report presentation, progress/result delivery, stable pagination, rate details, incomplete-total notices, and new-report navigation.
  - Verify that displayed pages and metadata use the same persisted report result and that Telegram delivery failures retain the outcome for a later interaction.
  - Implemented: localized result summaries, byte-bounded pagination, rate/source details, incomplete totals, and export-format entry point. Success/failure outcomes are recovered from `CommandExecution` and the report; if a Telegram pointer expires, the next `/reports` interaction can rebind a still-current outcome using the matching user and active family. Redis holds only Telegram delivery pointers.
  - Added explicit `Continue without conversion` for confirmed unavailable pairs and localized progress/result/export states. CSV and XLSX generation use persisted report results and are covered by P3-13/P3-14.
  - Covered page boundaries/order, callback page values, result rendering/escaping, progress text, unconverted choice, outcome delivery, and Telegram pointer serialization.
  - Depends on: P3-10, P3-11, P3-17, P3-18.

- [x] **P3-17 — Durable report Domain model and persistence** · Estimate: 700–950 lines
  - Add the `ExpenseReport` lifecycle, settings, rate-choice invariants, calculation inputs/results, exact aggregation, time buckets, and category allocation in `Reporting\Domain`.
  - Persist reports, rate choices, result rows, and rate details in normalized PostgreSQL tables with family/owner scoping, optimistic revision, exact values, and cascade deletion.
  - Cover Domain lifecycle/calculation rules and PostgreSQL migration, constraints, round-trip, concurrency, and cascade behavior.
  - Implemented: Domain aggregate and stateless calculation services plus DBAL repository/migration for the four normalized report tables.
  - Depends on: P3-09.

- [x] **P3-18 — Durable report application and Telegram delivery** · Estimate: 700–950 lines
  - Replace Redis report-settings/result source of truth with the report repository and Application ports; persist each draft edit and freeze report inputs before enqueue.
  - Enqueue `reportId`/family/user/revision commands transactionally; keep chat, locale, and progress-message routing in short-lived Telegram Redis state only.
  - Revalidate access/settings, persist terminal outcomes/results, and recover Telegram delivery without embedding report data or Telegram IDs in commands.
  - Implemented: report services and workers use durable reports; repeats use new report IDs; Telegram delivery maps persisted outcomes to temporary report/user chat pointers.
  - Depends on: P3-00, P3-10, P3-17.

- [x] **P3-13 — CSV export** · Estimate: 700–950 lines
  - Generate CSV from the report aggregate, including required period, currency, totals, rows, conversion metadata, and incomplete-result disclosure; do not export individual expenses or per-person totals.
  - Cover escaping, decimal formatting, supported metadata, and export failure/retry behavior.
  - Implemented: exact-decimal aggregate CSV generation, formula-safe cells and RFC-4180 records, asynchronous reporting-outbox processing, Telegram document delivery/recovery, and localized progress/failure/retry UI. The durable execution outcome stores status only; CSV bytes are regenerated from the persisted report result for delivery/recovery. CSV includes period, reporting currency, selected grouping, subtotal/counts, aggregate rows, applied-rate provenance, and explicit incomplete-total disclosure; it never includes individual expenses or per-person totals.
  - Depends on: P3-12, P3-17, P3-18.

- [x] **P3-14 — XLSX export** · Estimate: 600–900 lines
  - Generate XLSX from the same report result and export contract used by CSV, preserving aggregate-only content and required conversion metadata.
  - Test workbook contents, numeric decimal handling, formatting, and failure/retry behavior.
  - Implemented: a streamed OpenSpout workbook with `Summary`, `Breakdown`, and `Rate details` sheets; numeric cells are used only when exact decimal values round-trip safely, with exact text fallback otherwise. CSV and XLSX share one format-aware application service, message, and worker handler while retaining stable per-format command IDs, MIME types, and separate writer implementations; old CSV payloads remain readable.
  - Depends on: P3-12, P3-17, P3-18.

## Cross-currency search and completion

- [ ] **P3-15 — Cross-currency amount search** · Estimate: 400–800 lines
  - Extend HS-02 amount matching to use current-rate lookups for distinct required currency pairs and the latest applicable saved conversions, without creating or changing `ExpenseConversion`.
  - Preserve original amounts in result rows; disclose broader-source fallback and mark results potentially incomplete only for confirmed unavailable rates. Keep technical failures distinct and return results asynchronously when a cache miss requires queued work.
  - Test same-currency matching, duplicate prevention, rate fallbacks, incomplete results, and family isolation.
  - Depends on: P3-00, P3-04a, P3-05.

- [ ] **P3-16 — Phase 3 integration coverage** · Estimate: 400–800 lines
  - Add end-to-end coverage across Telegram, queues, Redis, and PostgreSQL for add/edit conversions, reports, exports, and cross-currency search.
  - Verify authorization revalidation, idempotency, stale work, provider/cache fallback behavior, read-only report/search guarantees, and localized user-visible outcomes.
  - Run the project test and static-analysis commands in the configured `php-app` container; update this backlog and linked coverage indexes to reflect what is actually complete.
  - Depends on: P3-06–P3-18.
