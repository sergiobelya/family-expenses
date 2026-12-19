# Family Expenses MVP — Reports UI Specification

**Scenario:** Generate and export family expense reports in a private Telegram chat

**UI source language:** English; localize per user (Business Requirements §12).

**Scope:** Configure report filters and grouping, review totals and breakdowns, resolve currency rates, and export CSV/XLSX.

**Business requirements:** [business_requirements.md](../business_requirements.md) §§4, 5, 7.1–7.6, 8, 12

**NFRs:** [nfr_requirements.md](../nfr_requirements.md) §§1–3

**System design:** [system_design.md](../system_design.md) §8

Report content, currency conversion, and export rules are defined in the linked requirements. This document specifies their Telegram interface.

## 1. Interaction model

- Use one editable report card for report settings, rate choices, and the current report page. Show the active family and reporting currency.
- Scope report data to the selected family and period; verify membership when opening and acting on a report (NFR §1).
- Use inline buttons for period selection, rate choices, pagination, and export. Answer every callback query.
- Keep UI strings in localization resources under `expense.report.*`; English is the source language. Escape user-provided family, store, and category names in Telegram HTML.
- Report generation follows the read-only and rate-cache rules in Business Requirements §§7.4–7.6.

## 2. Flow map

| State | Action | Result |
|---|---|---|
| RP-01 Report settings | Review rate choices, when needed | RP-02 Rate choices |
| RP-01 Report settings | Generate report, when no rate choices are needed | RP-06 Processing |
| RP-02 Rate choices | Enter manual rate | RP-03 Manual rate |
| RP-03 Manual rate | Confirm rate | RP-02 Rate choices |
| RP-02 Rate choices | Generate report | RP-06 Processing using selected pair choices |
| RP-02 Rate choices | Use automatic rates for all pairs | RP-02 with automatic rates selected |
| RP-04 Report | Change report settings | RP-01 prefilled with current settings |
| RP-04 Report | Export | RP-05 Export format choice |
| RP-05 Export format choice | CSV / XLSX | RP-06 Processing, then deliver the file and return to RP-04 |
| RP-04 Report | New report | RP-01 with default settings; new session |
| RP-06 Processing | Report generated | RP-04 Report |
| RP-06 Processing | Confirmed rate unavailable | Return to RP-02 with selected choices preserved and unavailable pairs marked; offer manual rate, provider change, or continue unconverted |
| RP-06 Processing | Technical rate-lookup failure | Return to RP-02 with selected choices preserved; show a distinct error and offer retry |
| RP-06 Processing | Report generation failed | Return to RP-02 with selected choices preserved, or RP-01 with settings preserved if rate choices were skipped; offer retry |
| RP-06 Processing | Export failed | Return to RP-04 and offer retry |
| Any state | Back | Previous state or main menu |

## 3. UI states

### RP-01 — Configure report

Show `📊 Reports · 👪 {family_name}` and the family's current reporting currency. The default period is the current calendar month in the family's time zone.

**Report settings:** `This month` · `Month` · `Month range` · `Exact dates` · `Time grouping` · `Group by category` · `Group by store` · `📈 Review rate choices` when conversion choices are needed, otherwise `📊 Generate report` · `⬅️ Main menu`.

- Mark `This month` as selected when the configured period is exactly the current calendar month in the family's time zone.
- `Month` opens an inline month/year picker. `Month range` uses the picker to select inclusive start and end months in sequence; Back returns from the end-month picker to start-month selection. `Exact dates` accepts an inclusive typed range in `YYYY-MM-DD` or `DD.MM.YYYY` format (or `DD.MM` in the current year). Dates use the family's time zone; expense purchase-date limits do not restrict report periods.
- `Time grouping` offers `Entire selected period`, `By month`, `By week`, and `By day`. Default to `By day` for periods up to one calendar month and `By month` for longer periods. Weeks run Monday through Sunday; first and last buckets may be partial at the selected-period boundaries. Aggregation follows Business Requirements §8.1.
- `Group by category` and `Group by store` are independent optional toggles, both off by default. Row aggregation follows Business Requirements §8.1.
- Reject a start date or month after its end. Do not change the family's reporting currency from this flow; its value is configured in Settings.
- Use the selected family, period, time grouping, breakdowns, and reporting currency for the report; exclude soft-deleted expenses. Start report generation only when the user presses `Generate report`.
- If there are no expenses in the period, show `No expenses found for this period.` and offer to change the period.

### RP-02 — Resolve report rates

Show only currency pairs that need a report-time conversion because at least one included expense has no applicable saved conversion. Do not ask about pairs where all expenses already have an applicable conversion or use the reporting currency as their original currency.

For each pair, show `{source} → {target}`, the number of expenses requiring a rate, and pair-specific actions: `🔄 Use automatic historical rates` (selected by default) or `✍️ Enter manual rate`. A manual rate applies to all expenses in that pair without an applicable saved conversion, including those with an available historical provider rate.

**Controls:** `✅ Use automatic rates for all pairs` · `📊 Generate report`.

- `Generate report` is the final action after rate choices and uses the selected rate choice for each pair.
- `Use automatic rates for all pairs` selects automatic rates for every pair, regardless of manual choices, and stays on RP-02; it does not start generation.
- After a confirmed unavailable rate, mark each affected pair and offer `Continue without conversion` for that pair; selecting it only changes the session choice. The user must press `Generate report` again to start processing.
- After `Generate report` is pressed, show `Checking rates…` while automatic rates are being retrieved; present technical lookup failures separately from confirmed rate unavailability (NFR §3). After the required rates are resolved, show `Generating report…` while the report worker builds the result.
- Explain the manual rate's override scope before the user enters it. After confirming a rate, return to the pair list; the user can review or change each pair's choice before generating the report.
- Resolve automatic rates under Business Requirements §§7.2, 7.6. If the provider is changed in Settings after a confirmed unavailable rate, retain all report-only manual rates and choices; retry automatic lookups with the new provider only for pairs still set to automatic, after the user presses `Generate report`.

### RP-03 — Enter report-only manual rate

Prompt: `💱 Send the rate: how many {target} for 1 {source}?` Show the pair and override-all scope above the prompt. After entering a value, show a confirmation before applying it to the report session.

**Controls:** `✅ Use this rate` · `✏️ Edit rate` · `⬅️ Back to rate choices` · `✖️ Cancel` (returns to the main menu without changing the saved choice).

- Validate the positive decimal using [Add expense manual-rate rules](add_expense.md#65-manual-exchange-rate).
- After confirmation, return to RP-02 with the pair marked `Report-only manual rate` and the entered value. The user may edit it before generating the report.
- Keep this value only in the report session. Do not save it as an expense conversion or family setting.

### RP-04 — Report

Show the selected period, reporting currency, total, and one table grouped by the selected time bucket and dimensions (Business Requirements §8.1). If no dimensions are selected with `Entire selected period`, show only the total. Exclude per-person totals.

- If all expenses are converted, label the value `Total`. If any are unconverted, label the value `Converted subtotal`, show the number of unconverted expenses, and state `Report total is incomplete.` Keep this notice visible on every table page; never present partial figures as complete totals.
- Show historical, current-rate fallback, broader-source fallback, saved, and report-only manual rate bases clearly. `Rate details` lists the applied rates with their currency pair, value, basis, date, configured provider, effective source, and fallback status (Business Requirements §§7.2, 7.6). This is rate metadata, not a report grouping dimension.
- Show row amounts in the reporting currency. Order rows by time bucket, then store and category name when those dimensions are selected. Allocate converted expense totals by category as defined in Business Requirements §6.4.1. Display time buckets using the user's locale.
- Paginate the table or rate-details list when it does not fit in one Telegram message; preserve row order and repeat the column headings on each page.
- Include an `Export` action that opens CSV/XLSX format choices. Until P3-13/P3-14 implement file generation, choosing a format explains that export is not yet available and returns to the report without changing it.
- Show active manual overrides and their currency pairs in the report summary. A report-only manual rate remains active throughout the 24-hour session, including when the user changes the period, paginates, or exports.
- **Controls:** `◀️ Previous` · `Next ▶️` · `ℹ️ Rate details` · `⚙️ Change report settings` · `📤 Export` · `🆕 New report` · `⬅️ Main menu`.
- Changing the period or grouping preserves report-only manual overrides. On regeneration, resolve any newly needed currency pairs before showing the report. `New report` starts a new session with default settings.

### RP-05 — Choose export format

**Controls:** `📄 CSV` · `📊 XLSX` · `⬅️ Back to report`.

- Export the selected period, reporting currency, total, time grouping, and the same aggregate rows and columns as the displayed report. Do not include individual expense rows; users view them in History (Business Requirements §9).
- Include applied-rate metadata in the export as in `Rate details`, including configured provider, effective source, fallback status, basis, date, and rate; include the pair and override-all scope for report-only manual rates. Disclose unconverted expenses.
- Exports use the same rate choices as the displayed report. Generating an export creates no domain records and always runs in a worker, including when every rate is cached.

### RP-06 — Processing report or export

Show a visible progress message as soon as the user presses the final `Generate report` action or requests an export. `Review rate choices` only opens RP-02 and does not start generation. The progress card offers `Check report status`; its state distinguishes rate lookup from report generation and safely replays a retained final outcome. The progress state is required even when all required rates are already cached: report aggregation and file generation still run asynchronously.

| Operation | Progress text | Success delivery |
|---|---|---|
| Generate report | `Generating report…` | Update the progress card to RP-04; if Telegram cannot edit it, send the report as a new card. |
| Generate CSV/XLSX | `Preparing {format} export…` | Send the completed file in the private chat, then return to the existing RP-04 report card. |

- If automatic rates are still being resolved, show `Checking rates…`; once rate resolution finishes, show the operation's generation progress. Do not skip the progress state on cache hits.
- On a technical rate-lookup failure, show a distinct error and return to RP-02 with the selected choices preserved; do not treat it as confirmed unavailability or silently continue with an incomplete total (NFR §3).
- When rate resolution confirms that no applicable rate is available, return to RP-02 with the selected choices preserved and affected pairs marked unavailable. Offer `Enter manual rate`, `Change provider in Settings`, or `Continue with these expenses unconverted`; the last option updates the choices only, and the user must press `Generate report` again to start processing.
- On report-generation failure, explain that the report was not produced, preserve the report settings/session, and offer a retry. Return to RP-02 when rate choices were active; if rate choices were skipped, return to RP-01 with the same settings and `Generate report` available. On export failure, keep the report card available and offer a retry.
- Repeated taps while the same operation is pending must not start duplicate work; retain and display that operation's pending or final outcome. If Telegram cannot deliver the result, retain it for the user's next interaction (NFR §3).

## 4. Report session expiry

- Keep report-only manual rates for 24 hours from the last report-session change, following Business Requirements §7.6.
- After expiry, do not imply the previous manual rate is recoverable. Ask the user to start a new report session and explain that fallback rates and totals may differ.

## 5. Coverage

- Cover each period type and time grouping, category/store grouping choices, family scoping, saved and automatic rates, provider and current-rate fallbacks, technical lookup failures, report-only manual overrides, incomplete totals, pagination, report-setting changes within a session, expiry, and CSV/XLSX export.
