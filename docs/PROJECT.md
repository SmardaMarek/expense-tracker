# Household Expense Tracker — Project Description

Status: draft v1 (scope and technology agreed in discussion; details to be refined per feature).

## Purpose

A shared household finance app for two people. It ingests bank account statements,
categorizes every transaction with AI, and shows where money comes from, where it goes and
what is left, month by month.

## Users and accounts

- One profile shared by both people. It sees all three accounts.
- **No login.** The app only accepts connections from the same computer, so the Windows account is
  the protection. Removed on purpose; do not add it back unless asked.
- Three separate bank accounts: one per person plus one **shared** account, all in that profile.
- Every account has an **owner**: one of the two household members, or shared. The members'
  names are set on the Settings page, so nothing personal is hard-coded.
- An account that has transactions can be archived but not deleted, so history is kept.
- Each account is registered with its account number, so the app can recognize its own accounts. An
  account without a Czech number (e.g. Revolut) is registered with its IBAN.
- Dashboards can be filtered by account or by owner, or show everything combined.

## Money model

Every transaction is exactly one of:

| Type | Meaning | Counted in income/expense totals |
|------|---------|----------------------------------|
| **Income** | Money entering the household from outside (salary, refunds, …) | Yes |
| **Expense** | Money leaving the household to outside | Yes |
| **Transfer** | Money moving between the household's own accounts | **No** |

### Transfers

A transfer is money moved between the household's own accounts, for example:
- from a personal account to the shared account (each person's contribution),
- from a current account to a savings account,
- from a savings account back to a current account.

This is not an expense: counting the contribution to the shared account would double the
spending (once when it leaves a personal account, once when the shared account pays the rent).
Transfers are excluded from income and expense totals, and shown in their own section.

Transfers have their own category group (e.g. contribution to the shared account, to savings,
from savings), so they can be told apart. The category is optional. The transaction form
explains what a transfer is when a transfer is chosen.

Detection, in order:
1. The counterparty account number matches a registered account → transfer.
2. No counterparty number, but exactly one opposite-sign transaction with the same amount exists on
   another registered account within 3 days → transfer.
3. Otherwise the transaction is categorized as income or expense.

The user can always correct the type manually.

Because contributions land on the shared account, shared costs such as rent are not split per
transaction. Per-person totals come from each person's own accounts, and the shared account
is reported on its own.

## Core features (v1)

1. **Statement import.** Upload a statement file for an account; parse it into transactions;
   skip duplicates when statements overlap.
2. **AI categorization.** Each transaction gets a type and a category. Incomes have
   categories too (salary, refunds, …).
3. **Fixed items list.** The user defines recurring payments the app should expect (see below).
4. **Manual transactions.** Add, edit and delete transactions. A payment entered by hand is merged
   with its bank row when the statement is imported, so it is never counted twice. A manual category change
   overrides the AI and is reused for later payments to the same recipient.
5. **Monthly dashboard.** Total income, total expenses, balance, income by source, top spending
   categories and merchants, fixed vs variable spending, money left after fixed costs, and
   transfers between accounts.
   A **month / year switch** on the same page shows the year, which has its own calculation: totals for the year, averages over finished
   months with transactions only (an unfinished or missing month would distort them), the cost of each
   category and recurring payment a year, and the largest one-off expenses. Hidden payments count in the
   totals but are never named.
6. **Excel export.** A monthly `.xlsx` report with fixed and variable costs in separate sections.

## Hidden payments

Both people share one profile, so a payment can be marked hidden (e.g. a present). A hidden
payment shows as "Skrytá platba": its recipient, account, variable symbol, message and note are
not displayed or sent to the page; amount, date, account and category stay visible and count in
all totals. It can be hidden in the import preview (eye icon per row) or at any time in the
transaction list and form. This is privacy by courtesy, not security: anyone using the app can
reveal it, unless the optional PIN is set in Settings. With a PIN, revealing asks for it every time;
hiding never does. The database backup contains hidden payments in full.

## Savings and investments

Transfer categories can carry a purpose: savings deposit, savings withdrawal or investment.
The dashboard uses it (never the category name) to show two separate figures:

- **Saved** = money moved to savings minus money taken out of savings in the month.
- **Invested** = outgoing transfers to investments.

Each movement counts once even when both accounts are in the app: deposits and investments by
their outgoing side, withdrawals by their incoming side.

**Account movement** ("Pohyb na účtech") is the total change of money on the selected accounts,
transfers included.

## Fixed items (rent, subscriptions, utilities, standing orders)

The user maintains a list of recurring payments ("Pravidelné platby"). Each item has:

- a name (Rent, Netflix, Electricity, Savings)
- a kind: expense, or outgoing transfer (e.g. a standing order to savings)
- an expected amount
- a frequency (weekly, monthly, quarterly, half-yearly, yearly); quarterly and rarer payments also
  have the month they are paid in; an optional end month
- an optional due day, used to assign a payment made around the end of a month to the right month.
  A weekly payment has a required day of the week
  instead and is expected on every such day of the month
- the account it is paid from, a category, an optional recipient account number (e.g. the
  landlord's) and optional match text (payee, variable symbol)

Adding an item also links earlier payments that fit it, and the item then starts with the first of
them; importing an older statement moves the start the same way. A category chosen by the user is
never replaced. The app suggests items it finds in the transactions (regular interval, similar
amount); a suggestion can be accepted or dismissed for good. Hidden payments are never suggested.

Only **outgoing** payments are recurring payments. Incoming money is categorized normally.

The list does not track progress during the month, because statements are imported after the month
ends. The dashboard only marks the paid ones and shows the amount actually paid. A payment counts for the right month even when it is up
to a week early (rent for the 1st paid on the 29th) or late. A weekly payment counts for the week
whose due day is at most 2 days ahead or 4 days back. The statement import links
payments automatically; they can also be linked by hand ("record payment" or the recurring payment
field on a transaction).

The list is the source of truth. It drives:
- cheaper and more consistent categorization (see below)
- the fixed vs variable split and the "left after fixed costs" figure

## Categorization pipeline

1. **Transfer detection** (deterministic, see above).
2. **Recurring payment match** (deterministic): recipient account, text, amount and date against
   the list. A clear match is linked and gets the item's kind and category.
3. **Earlier payments**: the latest category used for the same card merchant or counterparty
   account is reused, so correcting a payment also teaches the app.
4. **AI**: the remaining card merchants are sent in one prompt after the import is confirmed. Only
   merchant and category names are sent: no amounts, account numbers, bank transfers or hidden
   payments.
5. **The user** picks a category for whatever is left; those payments stay uncategorized until then.

AI choices are marked "AI" until the user saves the transaction. An existing category is never
overwritten.

## Out of scope for v1

- **Forecasting** ("next month you will have X left"). Planned for the future; the data model
  must keep recurring items and history in a form that makes it possible.
- Bank API synchronisation (open banking).
- Budgets and goals.
- Multi-currency.
- Native mobile app.

## Technology

| Area | Choice | Notes |
|------|--------|-------|
| Backend / frontend | **Laravel 13 + Livewire 4** (PHP 8.3+) | Standalone project, no Docker. Tailwind CSS 4 built with Vite; the built assets are committed, so running the app needs no Node. |
| Database | **SQLite** | Decided. One file, no server, trivial backup. Amounts stored as integers (haléře). Can move to MySQL/PostgreSQL if the app is ever hosted. |
| App type | Responsive web app | One codebase for phone and desktop. |
| AI | **Gemini API**, free tier | One prompt per import with a JSON answer, in one class (`App\Categorization\Gemini`) that is easy to replace. Key in `.env`, no billing enabled. The app works without it. |
| Background work | No separate worker process | Import and AI categorization run in batches while the import page is open, with progress shown, so nothing extra has to be started. |
| Excel export | **`openspout/openspout`** (MIT) | Streams `.xlsx`; no Excel needed. |
| Charts | **Apache ECharts** (Apache-2.0), bundled through Vite | Interactive donut, trend and sankey charts; only the used modules are imported. No CDN. ApexCharts was rejected because of its 2025 licence change. |
| Statement parsing | **PDF: ČSOB and Air Bank** | Deterministic parsing of the PDF text with `smalot/pdfparser` (LGPL-3.0). Rows are checked against the opening / closing balance, and the running balance where the bank prints one. One parser per bank behind `StatementParser`. |

## Decisions

- **Currency and language:** CZK only, Czech UI.
- **Profiles:** one profile without a login, all three accounts visible.
- **Network exposure:** the app accepts requests from the same computer only, so other devices
  on the network cannot reach it. This is what replaces a login, so it must stay
  in place. The SQLite file is not encrypted.
- **Hosting:** local only. The app runs on the user's own computer and is opened in the
  browser at a local address, via a bookmark or installed web app. On the maintainer's machine
  WAMP's Apache serves it at `http://expense-tracker.local` and starts with Windows. The app
  is for the maintainer's household only; it will not be released to others. No phone or remote access for now.
- **Simple usage is a priority:** starting the app must be one click or automatic. No Docker
  containers to start manually.
