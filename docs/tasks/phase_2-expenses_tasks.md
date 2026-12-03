# Phase 2 - Expenses Tasks

### Done

- **Expense Domain Model** — ✓ Done. Created Expense bounded context with:
  - `Expense` aggregate root (`src/Expense/Domain/Entity/Expense.php`) — factory method `create()`, `edit()`, `softDelete()`, allocation reconciliation via bcmath, domain event recording
  - `ExpenseAllocation` child entity (`src/Expense/Domain/Entity/ExpenseAllocation.php`) — category_id, amount in original currency
  - `MoneyAmount` VO (`src/Core/Domain/ValueObject/MoneyAmount.php`) — wrapper around `moneyphp/money` with `fromDecimal()`/`fromInt()` factory methods, arithmetic operations, comparison methods; converts decimal strings to minor units per currency subunit exponent
  - `ExpenseId`, `AllocationId` identifier VOs in `src/Core/Domain/ValueObject/`
  - Domain events: abstract `BaseExpenseEvent` + concrete `ExpenseCreated`, `ExpenseEdited`, `ExpenseDeleted` implementing `AuditableEventInterface`
  - Typed exceptions: `ExpenseNotFoundException`, `AllocationReconciliationException`
  - `ExpenseRepositoryInterface` with family-scoped CRUD operations
  - Unit tests: `ExpenseTest` (15 tests), `MoneyAmountTest` (12 tests), `ExpenseAllocationTest` (3 tests)
  - `ExpenseConversion` and conversion rules are Phase 3.

- **ExpenseStore/ExpenseCategory entities** — ✓ Done. Created read-only entities for display in the Expense bounded context:
  - `ExpenseStore` entity (`src/Expense/Domain/Entity/ExpenseStore.php`) — read-only entity with private properties and getters: `getId()`, `getName()`, `getFamilyId()`
  - `ExpenseCategory` entity (`src/Expense/Domain/Entity/ExpenseCategory.php`) — read-only entity with private properties and getters: `getId()`, `getName()`, `getFamilyId()`
  - Repository interfaces: `StoreRepositoryInterface` (`findById(StoreId, FamilyId): ?ExpenseStore`) and `CategoryRepositoryInterface` (`findById(CategoryId, FamilyId): ?ExpenseCategory`) in `Expense/Domain/Repository/`
  - `Expense::create()` and `Expense::edit()` accept `ExpenseStore` instead of `StoreId`; `$expense->getStore()->getName()` returns the store name
  - `ExpenseAllocation` constructor accepts `ExpenseCategory` instead of `CategoryId`; `$allocation->getCategory()->getName()` returns the category name
  - `Expense::snapshot()` includes `store_name` from the store entity and `category_name` from each allocation's category entity
  - Unit tests updated: `ExpenseTest` (15 tests), `ExpenseAllocationTest` (3 tests)

- **Expense Repository and Persistence** — ✓ Done. Implemented Doctrine persistence layer for Expense bounded context:
  - Custom Doctrine Types: `ExpenseIdType`, `AllocationIdType` (extend `UuidValueObjectType`)
  - Doctrine XML mappings: `Expense.orm.xml` (expenses table with store many-to-one, allocations one-to-many with cascade-persist and orphan-removal), `ExpenseAllocation.orm.xml` (expense_allocations table with category and expense many-to-one), `ExpenseStore.orm.xml` (read-only mapping to stores table), `ExpenseCategory.orm.xml` (read-only mapping to categories table)
  - Both `Expense` and `ExpenseAllocation` store `amount` and `currency` as 2 separate string columns (minor units + ISO 4217 code), consistent with each other; `MoneyAmount` is reconstructed in getters via `MoneyAmount::fromInt()`
  - Repository implementations: `DoctrineExpenseRepository` (save, findById, findByFamilyId — excludes soft-deleted expenses), `DoctrineStoreRepository` (findById with FamilyId scope), `DoctrineCategoryRepository` (findById with FamilyId scope)
  - `softDelete()` is a domain method on `Expense` aggregate, called directly from the command handler with the correct `actorUserId`
  - `ExpenseAllocation` entity has public constructor (child entity, not aggregate root) with `expense` back-reference property for Doctrine many-to-one mapping
  - `Expense::addAllocation()` sets the back-reference automatically
  - Migration `Version20261122120000` creates `expenses` and `expense_allocations` tables with proper foreign keys and indexes
  - Registered new types and Expense mapping in `config/packages/doctrine.yaml`
  - `expense_save_attempts` table and `expense_conversions` table are for later tasks (Draft Infrastructure and Phase 3 respectively)

- **Add Expense Command and Handler** — ✓ Done. Implemented `AddExpenseCommand` and `AddExpenseHandler` in Application layer:
  - `AddExpenseCommand` DTO (`src/Expense/Application/Command/AddExpenseCommand.php`) — carries `FamilyId`, `UserId`, `StoreId`, amount (decimal string), currency, `AllocationItem[]` with category allocations, and `DateTimeImmutable` purchase date
  - `AllocationItem` DTO — carries `CategoryId` and allocation amount (decimal string)
  - `AddExpenseHandler` (`src/Expense/Application/Command/AddExpenseHandler.php`) — validates membership via `FamilyMembershipInterface`, validates currency (throws `InvalidValueException` with `ErrorType::CURRENCY_CODE_UNSUPPORTED`), validates amount is positive, validates purchase date is not in future, validates allocation sum equals total using bcmath, rejects empty/non-positive/mismatched allocations. Looks up `ExpenseStore` via `StoreRepositoryInterface` and `ExpenseCategory` via `CategoryRepositoryInterface`, validates family ownership. Passes `ExpenseStore` and `ExpenseCategory` entities to `Expense::create()`, not raw IDs. Saves `Expense` aggregate atomically with audit snapshot in the same transaction via `DoctrineTransactionMiddleware`
  - Typed exceptions: `StoreNotFoundException`, `CategoryNotFoundException` in `Expense/Domain/Exception/`
  - Unit tests: `AddExpenseHandlerTest` (12 tests) covering successful creation, multiple allocations, non-member rejection, store/category not found, unsupported currency, zero amount, future date, empty allocations, mismatched/excess/non-positive allocation sums
  - Draft infrastructure, `ExpenseSaveAttempt`, and idempotency key handling are deferred to the "Expense Draft Infrastructure" task

- **Edit and Delete Expense Handlers** — ✓ Done. Implemented `EditExpenseCommand`/`EditExpenseHandler` and `DeleteExpenseCommand`/`DeleteExpenseHandler`:
  - `EditExpenseCommand` DTO (`src/Expense/Application/Command/EditExpenseCommand.php`) — carries `ExpenseId`, `FamilyId`, `UserId`, `StoreId`, amount (decimal string), currency, `AllocationItem[]`, and `DateTimeImmutable` purchase date
  - `EditExpenseHandler` (`src/Expense/Application/Command/EditExpenseHandler.php`) — validates membership via `FamilyMembershipInterface`, validates expense exists, validates author-only authorization (throws `ExpenseNotAuthorException`), validates currency, looks up `ExpenseStore` and `ExpenseCategory` entities, passes them to `Expense::edit()` with full revalidation of all fields via domain layer
  - `DeleteExpenseCommand` DTO (`src/Expense/Application/Command/DeleteExpenseCommand.php`) — carries `ExpenseId`, `FamilyId`, `UserId`
  - `DeleteExpenseHandler` (`src/Expense/Application/Command/DeleteExpenseHandler.php`) — validates membership, validates expense exists, validates author-only authorization, calls `Expense::softDelete()` with correct `actorUserId`
  - Typed exception: `ExpenseNotAuthorException` in `Expense/Domain/Exception/`
  - Unit tests: `EditExpenseHandlerTest` (11 tests), `DeleteExpenseHandlerTest` (4 tests) covering successful operations, non-member rejection, expense not found, non-author rejection, store/category not found, unsupported currency, zero amount, future date, mismatched allocations
  - Conversion recalculation rules are Phase 3; Phase 2 edit/delete operates without currency conversion

- **Expense Draft Infrastructure** — ✓ Done. Implemented expense draft storage and lifecycle management:
  - `ExpenseDraftStatus` backed enum (`src/Expense/Domain/ExpenseDraftStatus.php`) — states: Active, Paused, Saving, SaveUnknown, Saved, Discarded with `isTerminal()`, `isTemporary()`, `isDurable()` helpers
  - `ExpenseDraft` DTO (`src/Expense/Domain/ExpenseDraft.php`) — immutable draft data with `createNew()` factory, `with*` mutation methods, `toArray()`/`fromArray()` for JSON serialization, `isExpired()`, `refreshExpiry()`
  - `ExpenseDraftRepositoryInterface` (`src/Expense/Domain/Repository/ExpenseDraftRepositoryInterface.php`) — `find()`, `save()`, `remove()` scoped to (user_id, family_id)
  - `ExpenseDraftRepository` Redis implementation (`src/Expense/Infrastructure/Persistence/Redis/ExpenseDraftRepository.php`) — JSON serialization with TTL, key format `expense:draft:{user_id}:{family_id}`
  - `ExpenseSaveAttemptId` VO (`src/Expense/Domain/ValueObject/ExpenseSaveAttemptId.php`) — distinct immutable identifier
  - `ExpenseSaveAttempt` entity (`src/Expense/Domain/Entity/ExpenseSaveAttempt.php`) — tracks save attempts with `pending()` factory, `markCompleted()`, `markFailed()`, status checks
  - `ExpenseSaveAttemptRepositoryInterface` (`src/Expense/Domain/Repository/ExpenseSaveAttemptRepositoryInterface.php`) — `save()`, `findById()`, `findByIdempotencyKey()`, `findByUserAndFamily()`
  - `ExpenseSaveAttemptIdType` Doctrine custom type (`src/Expense/Infrastructure/Persistence/Doctrine/Type/ExpenseSaveAttemptIdType.php`)
  - `ExpenseSaveAttempt.orm.xml` Doctrine mapping with unique index on `idempotency_key`
  - `DoctrineExpenseSaveAttemptRepository` implementation with family-scoped queries
  - Migration `Version20261122130000` creates `expense_save_attempts` table with foreign keys and indexes
  - Unit tests: `ExpenseDraftTest` (11 tests), `ExpenseSaveAttemptTest` (3 tests)

- **Add Expense Telegram Flow — Subtask 1: Infrastructure** — Create the foundation for the expense flow: `AddExpenseFlowHandler` (implements `FamilyContextFlowHandlerInterface`), `AddExpenseStepInterface`, callback action constants in `CallbackActions`, shared utilities (`ExpenseCardRenderer` for card text/keyboard rendering, `AmountParser` for amount validation per §6.1, `DateParser` for date validation per §6.3), and `ExpenseFlowUtils` for draft management (create/resume/pause/restore). Register the handler in `TelegramUpdateRouter`. Add English translations for all `expense.add.*` keys from the spec.
- **Add Expense Telegram Flow — Subtask 2: Entry & Draft (AE-00, AE-01, AE-02, AE-17, AE-18)** — Implement entry point from menu and `/add`, family context check (AE-01), draft resume (AE-02), expired draft handling (AE-17), and stale callback/unexpected input handling (AE-18). Integrate with `ExpenseDraftRepository` for draft lifecycle. Handle the one-card model: send initial card or re-anchor existing card.
- **Add Expense Telegram Flow — Subtask 3: Store Selection (AE-03, AE-04, AE-05)** — ✓ Done. Added an 8-store paginated picker ordered by latest purchase across the full expense history, with a non-interactive in-card page indicator, family-scoped store search with a limited fallback, default-category preselection, and a paused-draft detour to Catalog store creation that resumes at amount entry.
- **Add Expense Telegram Flow — Subtask 4: Amount & Currency (AE-06, AE-07)** — ✓ Done. Added exact decimal amount parsing and formatting, default/quick currency chips, currency-change preservation with precision-conflict validation, and a paginated searchable currency list.
- **Add Expense Telegram Flow — Subtask 5: Category & Split (AE-08, AE-09)** — ✓ Done. Added the family-scoped category picker with default preselection, search, pagination, and a paused category-creation return; added category allocations and a split editor with add/edit/remove, exact remaining allocation, total validation, and state-preserving amount changes. Successful single-category or split selection advances to the review-step handoff; review UI and saving remain in Subtask 6.
- **Add Expense Telegram Flow — Subtask 6: Review & Save (AE-10, AE-11, AE-14, AE-15)** — ✓ Done. Review/save flow and durable idempotency are implemented. The success card's Open expense button remains a coming-soon placeholder until Expense History implements HS-03.
- **Add Expense Telegram Flow — Subtask 7: Cancel (AE-16) & Integration** — ✓ Done. Added AE-16 cancellation with immediate discard before a store is selected, save-state reconciliation before discard, confirmation and exact keep-editing restoration of the previous step/pending input, draft removal/discarded status, cancel controls across active expense cards, Redis persistence for cancel restoration state, and unit coverage for cancel state/serialization.

- **Shared Telegram Pagination — Pagination Core / Infrastructure** — ✓ Done. Added typed cursor/page/request DTOs, scope-bound opaque Redis cursors, family-scoped Doctrine/DBAL keyset queries with Previous/Next navigation, optional family/filter-specific `COUNT(*)` caching, and a reusable Telegram pagination keyboard helper. Existing picker screens remain unchanged.

- **Expense History and Search — Subtask 1: Application Read Foundation** — ✓ Done. Added `GetExpenseHistory`, `GetExpenseDetails`, and `SearchExpenses` query/handler pairs. History/search use the shared keyset paginator through an Application read port, with stable purchase-date/expense-ID ordering, opaque cursors scoped to family, user, filters, and sort, plus optional cached counts. Reads exclude soft-deleted expenses and remain family-scoped. Handlers validate membership; details validate not-found state; search validates date/amount ranges and currency. Unit coverage includes page metadata, cursor/filter scope, history mapping, author-aware details, not-found behavior, and range rejection.
- **Expense History and Search — Subtask 2: HS-01 History Infrastructure** — ✓ Done. Added the family-context Telegram history flow with a resumable Redis interaction state, one-card results, escaped expense rows, shared cursor navigation, empty states, stale-cursor recovery, and active-family reset. Localized `expense.history.*` strings and flow/state/screen tests are included.
- **Expense History and Search — Subtask 3: HS-03 Details & AE-14 Open Expense** — ✓ Done. Added family-scoped expense detail re-fetching and rendering for store, purchase date, original amount/currency, category allocations, and reporting-currency context; only authors see Edit/Delete controls, and those callbacks revalidate membership and authorship. Wired Add Expense's saved-expense callback to details using its completed idempotency record, persisted card-bound interaction state for author actions, and restored prior history page/filter context on Back when opened from history. Currency conversions remain deferred to Phase 3.
- **Expense History and Search — Subtask 4: HS-02 Search & Filters** — ✓ Done. Added family-scoped multi-select store/category filters (OR within each selection, AND between filter types), date and inclusive amount filters with currency selection, validation, apply/clear flows, and filter preservation across pagination/details. History commands exit pending filter text input; filter transitions, stale callbacks, family boundaries, and Redis state compatibility are covered. Cross-currency amount matching remains Phase 3.
- **Expense History and Search — Subtask 5: HS-04 Edit** — ✓ Done. Added an author-only edit session and review/save flow for store, original amount/currency, category allocations, and purchase date. Reuses family-scoped selectors and existing parsers, keeps incomplete/mismatched splits unsaveable, and revalidates current membership, authorship, fields, and family-owned references before synchronous save; cancel leaves persisted data unchanged and success refreshes HS-03. Expense conversion editing remains Phase 3.
- **Expense History and Search — Subtask 6: HS-05 Delete** — ✓ Done. Added author-only delete confirmation and Keep return to details. Confirmation dispatches the existing soft-delete command, which revalidates membership and authorship; success and authorization failures return to history while preserving filters/page when possible. Stale callbacks, Redis confirmation state, unavailable membership, and both confirmation outcomes are covered.
- **Expense History and Search — Subtask 7: Integration & Coverage** — ✓ Done. Added a full Telegram/Redis journey spanning HS-01–HS-05, including date filtering, a persisted date edit, deletion, family-scoped requests, filter/state preservation, author-only controls, and reuse of the same card. Existing regressions cover family switching, stale callbacks, unavailable expenses, and Telegram card replacement. PHPUnit, PHPStan, Psalm, container lint, translation lint, and PHP-CS-Fixer pass.
