# Roadmap

How the app gets built, in order. Each phase is a complete slice: code, tests, Czech UI
strings and doc updates. A phase is done when its "Done when" list holds and `php artisan test`
passes. Product rules live in [PROJECT.md](PROJECT.md); this file only orders the work.

The milestones are arranged so the app becomes **useful early**: after Milestone 1 you can
already track money by hand, before import or AI exist.

Status legend: ✅ done · 🔜 next · ⏳ planned

## What remains

Everything planned for v1 is built. Next: use the app for a month or two and collect what is missing.

---

## Milestone 0 — Foundation ✅

- Laravel 13, Livewire 4, Tailwind 4, SQLite; no Docker.
- No login (built at first, removed later because the app is reachable only from the same computer).
- Czech UI through translation keys; timezone Europe/Prague.
- Served locally at `http://expense-tracker.local` (WAMP Apache vhost).
- Agent guide (`AGENTS.md`) and project docs.

---

## Milestone 1 — Manual tracking

Goal: record money by hand and see a basic monthly total.

### 1.1 Accounts ✅
- Bank accounts page: create, edit, archive, restore and delete. Each account has a name, an
  owner and a Czech account number (`prefix-number/bank code`) or an IBAN.
- Account numbers are checked with the official checksum and stored normalized
  (`App\Banking\AccountNumber`), so statement counterparties can be matched later. A Czech IBAN is
  stored as the Czech number.
- Household members (two people) are named on the Settings page; an account belongs to one of
  them or is shared.
- Decided: an account with transactions is archived, not deleted. The delete guard is added in
  1.3, when transactions exist.

### 1.2 Categories ✅
- Categories page with three groups: expenses, income and transfers; flat list, no
  subcategories. One "add category" button by the title; the group is chosen in the form.
- A group with no categories offers a default Czech set (`DefaultCategories`); groups that
  already have categories are never touched.
- Add, rename, archive, restore and delete. Names are unique per type, ignoring letter case.
  The type is fixed once created.

### 1.3 Transactions ✅
- Data model: account, date, amount (haléře, signed: negative = money out), type
  (income / expense / transfer), category, counterparty name and account, variable symbol,
  message, note, source (manual / import).
- The form uses a "kind" (expense, income, outgoing transfer, incoming transfer) that sets type
  and sign. Amounts are entered Czech-style (`1 234,50`) and parsed by `App\Money\Amount`.
- A category must match the kind: expense, income or transfer category; for transfers it is
  optional. Changing the kind clears the chosen category. Archived accounts and categories
  cannot be used for new transactions but stay valid on existing ones.
- Month view with previous / next month and filters (account, owner, kind, category,
  uncategorized), kept in the URL.
- Accounts and categories that have transactions can only be archived, not deleted.

### 1.4 Monthly summary dashboard ✅
- Přehled page with month switcher and owner / account filters.
- Tiles: income, expenses, balance, saved, invested, account movement, each compared with the
  previous month (`App\Reports\MonthlySummary`, `Totals`).
- Saved = transfers to savings minus transfers from savings; invested = outgoing transfers to
  investments. Both rely on the transfer category's purpose, not its name, and count each
  movement once (deposits by their outgoing side, withdrawals by their incoming side).
- Charts with Apache ECharts: expenses by category (donut), last 12 months (bars + lines),
  where the money went (sankey). Category lists and chart slices link to filtered transactions.
- Per-owner table when no filter is active.
- Verified in a real browser (headless Edge) on desktop and phone widths.

---

## Milestone 2 — Statement import

Goal: transactions come from bank statements instead of typing.

Banks in priority order: **ČSOB** (personal accounts) and **Air Bank** (shared account). PDF only.

### 2.0 PDF spike ✅
- `smalot/pdfparser` reading the plain text in reading order works for ČSOB (positional reading
  jumbles page 1). Layout inspected with a masking script, so no real data left the computer.

### 2.1 ČSOB PDF import ✅
- "Import výpisu" page: upload, preview, confirm; the uploaded file is deleted afterwards.
- `CsobStatementParser`: header (period, account, opening / closing balance) and rows spanning
  several lines (type, counterparty, account, VS, message, card merchant, original currency).
- Every row is checked against the running balance plus opening / closing balance
  (`BalanceCheck`); a mismatch rejects the whole statement.
- Card payments are dated by purchase; the bank posting date is kept as `posted_on`.
- The statement is matched to a registered account by its number.
- Verified on a real statement (63 rows, balances match) and in a real browser.
- An import can be deleted from the history; it removes only the transactions that import
  created, so the statement can be imported again.

### 2.2 Duplicate protection ✅
- Each imported row gets an import key (bank, account, posting date, bank reference, amount,
  balance); rows already imported are skipped and shown as such in the preview.

### Hidden payments ✅
- Eye icon in the import preview and the transaction list, checkbox in the form; hidden details
  never reach the page and are kept when editing. Optional PIN to reveal: later, if wanted.

### 2.3 Air Bank PDF import ✅
- `AirBankStatementParser` behind the same interface; the bank is detected automatically. The bank's
  transaction code is the reference. There is no running balance, so opening + rows = closing is checked.
- The cardholder's name and card number are dropped; the merchant comes from the details column and
  includes the street. A non-zero fee becomes its own row (seen on invented data only so far).
- Verified on a real statement (35 rows, balances match).

### 2.4 Transfer detection ✅
- Counterparty account matches an own account → transfer.
- Without a counterparty account: exactly one opposite-sign, same-amount transaction on another own
  account within 3 days → both sides are a transfer (`OwnTransfers`). Card payments, already
  categorized payments and ambiguous cases are left alone.

### 2.5 Payments entered by hand ✅
- A manual payment is merged with its imported row instead of being counted twice (`ManualPayments`):
  same account and amount within 5 days, or the same recurring payment and period.
- The user's category, note, name and hiding are kept; the bank's date and amount win. Deleting the
  import keeps the manual payment.

---

## Milestone 3 — Fixed items and smart categorization

Goal: most transactions are categorized automatically, and the rest take a few clicks.

Approach: each step only sees what the previous ones left uncategorized, and an existing category
is never overwritten.

| Step | Decides by | Phase |
|------|-----------|-------|
| 1. Transfers | counterparty account is an own account | ✅ 2.4 |
| 2. Recurring payments | recipient account / match text / name + amount + date | ✅ 3.2 |
| 3. Earlier payments | the latest category used for the same merchant or account | ✅ 3.3 |
| 4. Gemini | one prompt with the remaining card merchants | ✅ 3.3 |
| 5. The user | picks a category for what is left | ✅ 1.3 |

### 3.1 Recurring payments (fixed items) ✅
- "Pravidelné platby" page: name, kind (expense or outgoing transfer), amount, frequency
  (weekly / monthly / quarterly / half-yearly / yearly), a payment month for quarterly and rarer ones,
  a day of the week for weekly ones (stored in `due_day` as 1–7),
  optional end month, optional due day, account, category, optional
  recipient account and match text.
- The dashboard marks paid payments and shows the actual amount; the list itself has no status
  (`App\Recurring\RecurringOverview`, `DueSchedule`). A payment up to 7 days early or late counts
  for the right month.
- Linked by hand: "record payment" button, or the recurring payment field on a transaction.
- Dashboard: fixed expenses, left after fixed costs, recurring payments of the month.

### 3.2 Recognize recurring payments on import ✅
- `App\Recurring\RecurringMatcher` compares new outgoing payments with the active recurring
  payments of the same account. Recipient account and match text must both fit when filled in;
  with neither, the payment name is searched for in the text. The amount may differ by at most
  20 %.
- One payment per item and period; a period that is already paid is not linked again. The closest
  amount wins; a payment that fits two items equally is left alone.
- A match links the transaction and sets its kind and category, so a standing order to an account
  outside the app can still count as a transfer. Shown in the import preview.

### 3.3 Automatic categorization with Gemini ✅
- Kept simple on purpose: no rules table, starter list or review page.
- `App\Categorization\TransactionCategorizer` first reuses the latest category of the same card
  merchant (`MerchantName`: branch numbers and codes dropped) or counterparty account, then sends
  the remaining card merchants to `Gemini` in one prompt. Unsure or invalid answers are ignored.
- Runs right after an import is confirmed (hidden payments are already marked by then) and from the
  "Kategorizovat automaticky" button on the transactions page, for the payments currently shown.
- Only simplified merchant names and expense category names are sent; never hidden payments or bank
  transfers.
- AI choices carry an "AI" badge until the transaction is saved by the user.
- Without a key, connection or free quota the import still works and the reason is shown.
- `SystemCertificateCurlFactory` makes the connection trust the Windows certificate store, because
  antivirus HTTPS scanning (Avast) re-signs traffic with its own certificate.

---

## Milestone 4 — Reporting

### 4.1 Dashboard additions ✅
- Fixed expenses, left after fixed costs and the top 10 merchants.

### 4.2 Excel export ✅
- "Stáhnout Excel" on the dashboard (`App\Exports\MonthlyExport`, `openspout/openspout`): summary,
  fixed expenses, variable expenses and transactions for the selected month and filter. Figures come
  from `MonthlySummary`. Bank text is written as text cells, never as formulas.

### 4.3 Search and sorting ✅
- Transactions table: search (also across all months) and sortable columns (`TransactionList`).

### 4.4 PIN and backup ✅
- Optional PIN for revealing hidden payments (`PinGuard`), checked on the server.
- "Záloha dat" in Settings downloads a consistent copy of the database (`DatabaseSnapshot`).

### 4.5 Automatic backup ✅
- After every import a copy is saved to the folder in `BACKUP_FOLDER` (`.env`), ideally on another
  disk; the last 24 are kept (`App\Backup\AutomaticBackup`). A failed backup only shows a warning.
  Empty `BACKUP_FOLDER` turns it off.

### 4.6 Year view ✅
- Month / year switch on the dashboard; the filters stay when switching (`App\Reports\YearlySummary`).
- The Excel export covers a month only, so the button is hidden in the year view.

### 4.7 Recurring payments from history ✅
- `App\Recurring\PastPayments` links earlier payments when an item is added or its recognition changes.
- `App\Recurring\RecurringSuggestions` finds weekly to yearly payments that are not on the list yet.

---

## Later (out of scope for v1)

Forecasting, budgets and goals, other banks, multi-currency, bank API sync.
