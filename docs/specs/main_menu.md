# Family Expenses MVP — Main Menu UI Specification

**Scenario:** Navigate the bot and select the active family in a private Telegram chat

**UI source language:** English; localize per user (Business Requirements §12).

**Scope:** Main reply keyboard, active-family indicator, and navigation to MVP sections.

**Business requirements:** [business_requirements.md](../business_requirements.md) §§4–5, 12

**NFRs:** [nfr_requirements.md](../nfr_requirements.md) §1

## 1. Interaction model

- Use a Telegram reply keyboard for the main menu. Show the active family in the menu message and in family-scoped sections.
- Revalidate active-family membership on every section entry and action. Family selection and switching follow [Family Management UI](family_management.md).
- The compact reply keyboard shows `Add expense` or the short `Continue` label according to whether a draft is active; either button starts or resumes the expense flow. The full inline menu's top action shows `Add expense` or `Continue creating expense` according to Business Requirements §5. Creating or resuming a draft refreshes the reply keyboard silently. Keep the service message carrying the keyboard; deleting it can make Telegram clients hide the keyboard. Starting a new draft from `Add expense` when an expired unsaved draft exists, or choosing Restart on an expired card, may show the draft-started notice.
- Keep UI strings in localization resources under `main_menu.*`; English is the source language.

## 2. Flow map

| State | Action | Result |
|---|---|---|
| MN-01 Main menu | Add expense / Continue creating expense | [Add expense UI](add_expense.md) AE-01 |
| MN-01 Main menu | Reports | [Reports UI](expense_reports.md) RP-01 |
| MN-01 Main menu | History / Search | [Expense History UI](expense_history.md) HS-01 |
| MN-01 Main menu | Stores | [Stores UI](stores.md) ST-01 |
| MN-01 Main menu | Categories | [Categories UI](categories.md) CT-01 |
| MN-01 Main menu | Members | [Family Management UI](family_management.md) FM-04 |
| MN-01 Main menu | Recurring expenses | [Recurring Expenses UI](recurring_expenses.md) RE-01 |
| MN-01 Main menu | Settings | [Settings UI](settings.md) SE-01 |
| MN-01 Main menu | Switch family | [Family Management UI](family_management.md) FM-02 |
| Settings SE-01 | Create family | [Family Management UI](family_management.md) FM-03 |
| First interaction without a family | Start | [Family Management UI](family_management.md) FM-01 |
| Any section | Main menu | MN-01 for the active family |

## 3. MN-01 — Main menu

Show `👪 {family_name}` and a compact reply keyboard with:

- `Main menu` to open the full inline menu.
- `Add expense` or `Continue`, according to whether an expense draft is active.

The full inline menu provides Reports, History / Search, Stores, Categories, Members, Recurring expenses, Settings, and Switch family when the user belongs to more than one family.

When the user opens the full inline menu, its top action is `Add expense` or `Continue creating expense` according to the active draft.

Family creation is available from Settings SE-01 and the family selector FM-02; selection and switching follow [Family Management UI](family_management.md). If the user has no family membership, open FM-01 instead of showing family-scoped actions. If the user follows an invitation deep link, open its join flow before the menu.

On every return, show the currently active family. A family switch opens that family's menu and refreshes the expense action label. Do not carry a callback or family-scoped screen from the previous family into the new one.

## 4. Coverage

- Cover menu routes, the full-menu draft-dependent expense action, active-family display and switching, no-family onboarding, and return from each section.
