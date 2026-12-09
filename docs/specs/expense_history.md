# Family Expenses MVP — History and Search UI Specification

**Scenario:** Browse, search, view, edit, and delete saved family expenses in a private Telegram chat  
**UI source language:** English; localize per user (Business Requirements §12).  
**Business requirements:** [business_requirements.md](../business_requirements.md) §§4, 5, 6.5–6.7, 7.1–7.6, 9, 12\
**NFRs:** [nfr_requirements.md](../nfr_requirements.md) §§1–3

**System design:** [system_design.md](../system_design.md) §8

This document specifies how users browse and change saved expenses. Report creation and export have separate scenarios.

## 1. Interaction model

- Use one editable card for the current history page, search/filter form, or expense details. Text prompts and errors appear on that card; keep the user's messages in chat.
- Show the active family in the card header. Scope all reads and mutations to it and revalidate membership on every action (NFR §1).
- Show edit and delete actions only to the expense author. Enforce authorship on the server for each mutation (Business Requirements §6.6).
- Treat indexed search results as candidates; re-fetch each expense from the database within the active family before showing or editing it (NFR §2).
- Use inline buttons for filters, pagination, editing, and confirmation. Answer every callback query.
- Keep UI strings in localization resources under `expense.history.*`; English is the source language. Escape all user-provided names in Telegram HTML.

## 2. Flow map

| State | Action | Result |
|---|---|---|
| HS-01 History | Search | HS-02 Filters |
| HS-01 History | Select expense | HS-03 Expense details |
| HS-02 Filters | Apply | HS-01 Filtered results |
| HS-03 Expense details | Edit | HS-04 Edit expense |
| HS-03 Expense details | Delete | HS-05 Delete confirmation |
| HS-04 Edit expense | Review changes | HS-04 Review |
| HS-04 Review | Save changes | HS-03 Updated details |
| HS-05 Delete confirmation | Confirm | HS-01 Updated history |
| Any state | Back | Previous state or main menu |

## 3. UI states

### HS-01 — History and results

Show non-deleted expenses for the active family, most recent purchase date first. Each result shows date, store, original amount/currency, and category (or the number of categories when split). Do not show converted match values in the result row.

**Controls:** Start with `🔎 Search / Filter` (or `✏️ Change filters`, with `🧹 Clear filters` when active), then show one row per expense with date, store, and amount buttons; all three buttons open that expense. Add pagination when needed and `⬅️ Main menu` last.

- Paginate with Previous/Next using the shared cursor/keyset mechanism, not SQL offset. Order by purchase date descending, then expense ID descending as a stable tie-breaker. The displayed page number is an emulated counter; bind cursor state to the active family, filters, and sort order.
- Empty history: `No expenses yet.`
- Empty filtered results: `No expenses match these filters.` Offer `✏️ Change filters` and `🧹 Clear filters`.
- Selecting an expense opens HS-03.

### HS-02 — Search and filters

Allow users to combine family-scoped filters for store, category, purchase date, and amount.

**Controls:** `🏪 Store` · `🏷 Category` · `📅 Date` · `💰 Amount` · `📊 Currency` (when Amount is active) · `🔎 Apply filters` · `🧹 Clear all` · `⬅️ Back`.

- Store and category filters use selectors populated only from the active family. Users can select multiple stores and categories; tapping a selected option removes it, `Done` returns to the filter form, and `Any store` / `Any category` clears that selection set.
- Date accepts a single date or a date range using the [unambiguous date entry rules](add_expense.md#63-purchase-date).
- Amount filter uses inclusive `From` and `To` bounds. Require both; an exact amount can be searched by entering the same value twice. Reject a lower bound greater than the upper bound. Validate them using the [Add expense amount rules](add_expense.md#61-amount).
- Currency defaults to the family's reporting currency. The user may select another supported currency; this changes only the search filter, not family settings.
- In Phase 2, amount filters compare original amounts only when an expense's original currency matches the selected filter currency. Cross-currency matching and incomplete-result notices are deferred to Phase 3 (Business Requirements §9). Show the filter range and currency in the results; result rows continue to show original amounts and currencies. The details card follows Business Requirements §6.5.
- In Phase 3, cross-currency amount search uses the current-rate lookup and availability fallback in Business Requirements §§7.2, 9. If a broader-source fallback rate affects matching, show that in the result summary and identify its effective source; show the potentially-incomplete notice only when the lookup confirms no rate is available. Present technical lookup failures separately (NFR §3).
- Within the store selection, match any selected store; within the category selection, match any selected category. Combine the store set, category set, date, and amount filters with AND. Applying them opens HS-01 with the active filters shown and results paginated. Filters remain active while paging or opening and closing an expense.

### HS-03 — Expense details

Show the fields from Business Requirements §6.5: store, purchase date, original amount/currency, category allocations, and reporting-currency amount.

- If original currency equals reporting currency, show the original amount without a conversion. Otherwise show the latest applicable, non-superseded saved conversion for the active reporting currency, including the converted amount, rate type, source/date, and any broader-source fallback; if none applies, show `Not converted`.
- Displaying HS-03 does not change the expense or its conversions: never request or queue an exchange-rate lookup and never create or update an `ExpenseConversion`. Do not show report-only manual rates here. To obtain or change a conversion, the author must explicitly enter HS-04; follow Business Requirements §§6.6 and 7.2.
- The author sees `✏️ Edit` and `🗑 Delete`. Other family members see the card without these controls.
- `⬅️ History` returns to the prior result page and retains its filters.

### HS-04 — Edit expense

Open an edit card populated with the saved values. The original expense remains unchanged until confirmation.

**Phase 2 controls:** `🏪 Store` · `💰 Amount / currency` · `🏷 Categories` · `📅 Date` · `✅ Review changes` · `✖️ Cancel`. Phase 3 adds conversion review and rate selection before save.

- Reuse input patterns from Add expense states AE-03–AE-12 and its [amount](add_expense.md#61-amount), [date](add_expense.md#63-purchase-date), and [category allocation](add_expense.md#64-category-allocation) validation.
- The initial currency selector lists recent family currencies, then quick currencies, adding the expense currency at the end only if absent; it contains no duplicates and preserves the currency's existing position. `🌐 Other currencies` opens the supported catalog and reuses the search and pagination behavior from [Add expense AE-07](add_expense.md#ae-07--more-currencies).
- Changing the store does not silently replace the expense's existing category allocation. Category changes are explicit; allocations must reconcile before saving (Business Requirements §6.4).
- Editing an amount may keep an existing allocation split open for adjustment. Do not save incomplete or unreconciled allocations.
- Phase 2 edits only the original expense fields and allocations; it does not calculate, create, retain, or supersede `ExpenseConversion` records. Apply the conversion policies in Business Requirements §§6.6, 7.2–7.5 when conversion editing is implemented in Phase 3.
- In Phase 3, add conversion review to HS-04 using the add-expense review and manual-rate entry patterns (Add expense AE-10 and AE-12). Follow Business Requirements §6.6 to determine whether conversion is needed; if the edited expense currency equals the active reporting currency, do not require a rate. When conversion remains necessary, an amount-only edit may reuse the prior rate only for the same currency pair and current reporting currency; a currency/date change or missing applicable conversion requires an explicit automatic lookup or manual rate. Show the selected rate type, value, source/date, fallback status, and converted amount before saving. If no rate is available or lookup fails, distinguish the two outcomes; allow a manual rate in either case, allow retry after a technical failure, and allow saving without conversion only after a confirmed miss or technical failure (NFR §3).
- A cache hit may be shown immediately; on a cache miss, keep the edit review responsive while a worker resolves the rate. Reconcile the durable worker outcome and refresh the card on the next edit-flow interaction; do not block the Telegram update while waiting. Saving applies the chosen expense conversion with the edited expense and allocations atomically; viewing HS-03 alone never initiates this work (System Design §8).
- Review shows the proposed original values and conversion preview. **Review controls:** `✅ Save changes` · `✍️ Enter manual rate` (when conversion is required) · `🔄 Retry rate lookup` after technical failure · `💾 Save without conversion` after a confirmed miss or technical failure · `✏️ Continue editing` · `✖️ Cancel`. When an automatic rate is available alongside a manual selection, allow switching back to it. Save applies the edit; Continue returns to the edit card; Cancel discards the edit session and returns to the unchanged expense card.
- Revalidate membership, authorship, persisted expense revision, fields, current family settings, and store/category family ownership before saving. Persist the expense, allocations, and selected `ExpenseConversion` synchronously and atomically (NFR §3); supersede stale active conversions for the edited expense in the same transaction. If the expense revision or reporting-currency settings changed, reject the save and require a fresh review. If membership or authorship is no longer valid, stop editing and return to history with an access message.
- On success, refresh HS-03 from persisted data and show `Expense updated.` On a validation or save error, keep the edit session and explain what needs attention.

### HS-05 — Delete confirmation

Show the active family, store, purchase date, and original amount/currency before the prompt: `Delete this expense? It will be removed from history and reports.`

**Controls:** `🗑 Delete expense` · `⬅️ Keep expense`.

- Revalidate membership and authorship at confirmation. If either check fails, do not delete; return to history with an access message.
- On confirmation, soft-delete the expense. Remove it from standard history, search results, totals, and reports (Business Requirements §6.6).
- Return to HS-01 with `Expense deleted.` and keep the current filters and page when possible.
- Keep expense returns to HS-03 without changes.

## 4. Shared behavior

- `Open expense` from Add expense success opens HS-03 for the saved expense.
- If the expense is deleted or no longer available, show `This expense is no longer available.` and return to HS-01.
- On family switch, discard the current view context and open History for the newly active family after membership validation. Never show the previous family's results.
- If Telegram cannot edit the current card, send a new card and close the old one without buttons.

## 5. Coverage

- Cover paginated history, combined filters, expense details, author-only editing/deletion, Phase 2 original-currency editing, family switching, and recovery from unavailable expenses. Phase 3 owns conversion display and edit behavior. Business rules and security constraints remain in the linked requirements.
