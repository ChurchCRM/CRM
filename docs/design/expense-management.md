# Expense management: design

How [RFC 0014](../decisions/0014-expense-management.md) is built. The RFC holds the use cases and decisions. The [epic #14587](https://github.com/ChurchCRM/CRM/issues/14587) holds the work.

**Status:** Proposed; accepted when the pull request that adds it merges
**Date:** 2026-12-27
**Owner:** @dawoudio

## 1. The model on one page

- There is one record: an **expense**. It is a *bill* the church paid, or a *request* from a person who paid for the church.
- A bill is recorded after it is paid, so it starts as **Paid**.
- A request goes: *area approver (if the category has one)* → *Finance* → *paid*, or *donated*.
- Members work in `/portal/expenses`. Finance works in `/finance/expenses`. ChurchCRM has no `/staff` path: staff sign in at `/admin/`, and the finance module is their side.

| Person | Where | Can |
|---|---|---|
| Member | Portal → My Expenses | Send a request, follow it, change it when sent back, cancel it before it is paid |
| Area approver | Portal → My Expenses → To approve | Approve, send back or decline requests in their categories |
| Finance | Finance → Expenses | Record bills, decide requests, record payments, cancel with a reason, export, report |
| Administrator | Admin → Finance Settings → Expenses | Turn the portal page on, choose who is emailed, allow approving your own request |

An area approver who also has a staff account uses the same portal page, through **Member Portal** in the user menu. There is one place to approve for an area.

## 2. States

| Status (`exp_Status`) | Members read | Next |
|---|---|---|
| `area_review` | Waiting for {category} approval | `finance_review`, `returned`, `declined`, `cancelled` |
| `finance_review` | Waiting for Finance | `approved`, `donated`, `returned`, `declined`, `cancelled` |
| `returned` | Needs your changes | `area_review` or `finance_review`, `cancelled` |
| `approved` | Approved, payment on its way | `paid`, `returned`, `cancelled` |
| `paid` | Paid | `approved` (undo a payment on a request), `cancelled` |
| `donated` | Donated | `cancelled` |
| `declined` | Declined | none |
| `cancelled` | Cancelled | none |

Rules:

1. **Submit** goes to `area_review` when the category has an active approver who is not the requester; otherwise to `finance_review`.
2. **Approve** needs a fund. The category's default fund is filled in and Finance may change it.
3. **Finance approval of a donated request** ends it as `donated`. No payment step follows.
4. **Send back, Decline, Undo payment** and a Finance **Cancel** need a reason, and the requester sees it.
5. **Own request:** nobody decides their own. An area approver's own request goes straight to Finance. A Finance user cannot approve theirs unless `bExpenseAllowSelfApproval` is on; the history then says "approved their own request".
6. **Changes** are allowed only while a request is `returned`. Sending it again starts from rule 1, so every approval covers the amount and receipt it was given for.
7. The requester may cancel until the request is `paid` or `donated`. Finance may cancel at any time. Nothing is deleted.
8. **The approver is looked up, not copied.** When a category's approver changes, open requests move to the new one. When the approver is removed, inactive or deceased, Finance may decide an `area_review` request. Finance may also do so when an approver does not answer; the history records who decided.
9. **Every action sends the `version` it read.** A mismatch answers 409 "This request changed. Reload it and try again." Each change adds one.

`ExpenseStatus` is a PHP enum that owns this table. The database stores a `varchar`, so a new status needs no migration.

## 3. Data

New tables, InnoDB, in `orm/schema.xml`, `Install.sql` and an upgrade script. "Added by" is the issue that creates the column, so no column waits for its feature.

### `expense_category_ecat`

| Column | Type | Added by | Notes |
|---|---|---|---|
| `ecat_ID` | int unsigned PK | #14588 | |
| `ecat_Name` | varchar(50), unique | #14588 | |
| `ecat_Active` | tinyint(1) | #14588 | Deactivate a category that has expenses |
| `ecat_Order` | int | #14588 | |
| `ecat_fun_ID` | tinyint(3) NULL | #14588 | Default fund |
| `ecat_Approver_per_ID` | mediumint(9) unsigned NULL | #14593 | Area approver |

An install and an upgrade both start with: Ministry Supplies, Food and Hospitality, Building and Utilities, Office, Events, Missions and Outreach, Other.

### `expense_exp`

| Column | Type | Added by | Notes |
|---|---|---|---|
| `exp_ID` | int unsigned PK | #14588 | The number people quote |
| `exp_Status` | varchar(20), indexed | #14588 | Section 2 |
| `exp_Date` | date, indexed | #14588 | The date on the receipt. Reports, budgets and statements use it |
| `exp_Payee` | varchar(100) | #14588 | Business or person paid. On a request, the requester's name when it was sent |
| `exp_ecat_ID` | int unsigned, FK restrict | #14588 | |
| `exp_fun_ID` | tinyint(3) NULL, indexed | #14588 | Required on a bill, and on approval |
| `exp_Amount` | decimal(10,2) | #14588 | Church currency, 0.01 to 99,999,999.99 |
| `exp_Description` | varchar(255) | #14588 | |
| `exp_Method` | varchar(20) NULL | #14588 | `CHECK`, `CASH`, `TRANSFER`, `CREDITCARD`, `OTHER` |
| `exp_Reference` | varchar(100) NULL | #14588 | Check number or transfer reference |
| `exp_PaidDate` | date NULL | #14588 | |
| `exp_Version` | int unsigned | #14588 | Rule 9 |
| `exp_CreatedDate`, `exp_EnteredBy` | datetime, mediumint(9) unsigned | #14588 | |
| `exp_per_ID` | mediumint(9) unsigned NULL, indexed | #14590 | The requester. NULL means a bill |
| `exp_fam_ID` | mediumint(9) unsigned NULL, indexed | #14590 | The requester's family when it was sent, as gifts do |
| `exp_PayTo` | varchar(255) NULL | #14590 | "How should we pay you?" Requester and Finance only |
| `exp_Donate` | tinyint(1) | #14594 | |

### `expense_receipt_ercp` (#14589)

`ercp_ID`, `ercp_exp_ID` (FK cascade), `ercp_Name` varchar(180), `ercp_Type` varchar(50), `ercp_Size` int, `ercp_Content` mediumblob.

### `expense_budget_ebud` (#14596)

`ebud_ecat_ID` (FK cascade) and `ebud_FYID` as the primary key, `ebud_Amount` decimal(10,2).

### History

`finance_audit_faud` holds it: `FinanceAuditService::record()` with a new `ENTITY_EXPENSE`, inside the transaction that makes the change. Actions are `expense.create`, `.update`, `.submit`, `.approve`, `.return`, `.decline`, `.pay`, `.unpay`, `.donate`, `.cancel`. The reason travels in the after-state. The latest reason shown to a member is read from the last entry. `exp_PayTo` is left out of snapshots.

### Records that point here

- **Fund:** `DonationFundService::deleteFund()` refuses a fund that an expense or a category uses.
- **Person merge:** requester, approver and entered-by move to the kept record.
- **Person delete:** keep expense requesters and people who recorded expense changes for financial history. The person deletion guard refuses deletion. Set the person inactive to preserve their history.
- **Family:** a merge moves `exp_fam_ID`, as it does for gifts.

## 4. Receipts

- **Stored in the database**, in their own table, so a list never loads one. The normal backup and restore cover them, no folder has to be configured, and no web server rule can expose them. `CanadianReceiptArchiveService` shows what a folder costs: an absolute path outside the web root, integrity checks, and its own export and restore.
- **The cost is size.** A shrunk photo is about 300 KB, so 300 receipts a year add roughly 90 MB. `ExpenseReceiptService` is the only code that reads or writes the bytes, so a church that outgrows this needs one class changed.
- **Shrunk on the phone.** The page reduces a photo to 1600 px and saves it as JPEG before sending (`shrinkToBox()` in `webpack/photo-uploader.js` already does the resize; move it to `photo-utils.ts`). This matters: stock PHP accepts only 2 MB per file, and phone photos are larger. Re-encoding also drops the photo's location data.
- **Limits:** 5 files per expense. Each file up to 5 MB or the server's own limit (`SystemService::getMaxUploadFileSize()`), whichever is lower; the page shows the number. 5 MB stays under a 16 MB `max_allowed_packet` after the backup's hex encoding doubles it.
- **Types:** JPEG, PNG, WebP and PDF, decided by `finfo` on the bytes, never by the name or the browser's claim.
- **Served** through PHP after the same check as the expense, with the stored type, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store` and `Content-Security-Policy: sandbox`. A PDF is sent as a download, because browsers do not run their PDF viewer in a sandboxed response. Somebody else's receipt is a 404.
- **Required** on a member's request. Optional for Finance, who may have only paper.
- A receipt cannot be changed after the request is sent, except while it is `returned`.

## 5. Services

| Class | Holds |
|---|---|
| `ExpenseService` | Create, update, every action in section 2, list and filters, possible duplicates. The only writer of `expense_exp`. Takes the acting person; reads no session |
| `ExpenseStatus` | States, allowed next states, labels |
| `ExpenseReceiptService` | Validate, store, read |
| `ExpenseCategoryService` | The category list, defaults and approver |
| `ExpenseReportService` | Totals by category and fund, money in and out, budgets |

An action locks the acting person, then the expense row (the order `FinanceAuditService::lockActor()` documents), checks the version, the state and who is acting, writes the row and the history, commits, and then sends email. A failed email never undoes a decision.

**Possible duplicate:** the review page warns when another expense that is not cancelled or declined has the same amount and date. It warns; it does not block.

## 6. Staff side

Finance → **Expenses** (`/finance/expenses`), behind the existing `FinanceRoleAuthMiddleware`. The menu shows how many requests wait, through `HeaderBadgeService`.

| Page | Route | Contents |
|---|---|---|
| Expenses | `/finance/expenses` | Tabs: **To review**, **To pay**, **All expenses**. "All" filters by date, category, fund, status and text, and exports CSV |
| Record Expense | `/finance/expenses/new` | Payee, date, amount, category, fund, what for, method, reference, receipt. A switch, "This pays someone back", picks a person and starts a request instead |
| One expense | `/finance/expenses/{id}` | Receipt beside the facts and the buttons that apply now, then the history |
| Expense Categories | `/finance/expenses/categories` | Name, default fund, approver, active, order |

- Before stage 2 the list has no tabs, only the table.
- On a phone the review and pay tabs keep date, what for, amount and the button. Category and status are hidden, because with them the button falls off the screen.
- **Record payment** asks for date, method and reference, with today filled in.
- **Settings** (`/admin/finance/expenses`, administrators): `bPortalShowExpenses` (off), `sExpenseNotificationRecipientIDs` (people emailed when a request reaches Finance, none), `bExpenseAllowSelfApproval` (off).

API, `src/api/routes/finance/finance-expenses.php`, Finance role:

| Route | Does |
|---|---|
| `GET /api/expenses`, `GET /api/expenses/{id}` | List with filters; one with history |
| `POST /api/expenses`, `PUT /api/expenses/{id}` | Record; correct a bill, or the fund and category of a request in Finance review |
| `POST /api/expenses/{id}/actions` | `{action, version, reason?, fundId?, payment?}` with `approve`, `return`, `decline`, `pay`, `unpay`, `cancel` |
| `POST /api/expenses/{id}/receipts`, `GET`/`DELETE /api/expenses/{id}/receipts/{receiptId}` | Receipts |

## 7. Member Portal

**My Expenses** (`/portal/expenses`) is its own menu entry after My Giving. It is not a My Giving tab: being paid back is not giving, and the My Giving tabs follow the pledges permission.

| Page | Route | Contents |
|---|---|---|
| My Expenses | `/portal/expenses` | The member's requests, newest first, with status and the reason when one was sent back. **New request** |
| New request, Change request | `/portal/expenses/new`, `/portal/expenses/{id}/edit` | Receipt, amount, date on the receipt, area, what it was for, pay me back or donate, how to pay |
| One request | `/portal/expenses/{id}` | Facts, receipts, history, and Change or Cancel when allowed |
| To approve | `/portal/expenses/approvals` | A tab for area approvers only: their waiting requests, with the receipt and Approve, Send back, Decline |

- The receipt comes first on the form: that is what is in the member's hand. There is no draft; the form and its files are sent together, so a request without a receipt never exists.
- "How should we pay you?" starts with what the member wrote last time.
- Templates are in `src/Include/themes/default/templates/expenses/`, use the existing portal classes, and can be overridden by a theme. The bundle is `webpack/portal/portal-expenses.ts`.

Permissions (`CorePortalCapabilities`), both behind `bPortalShowExpenses` and `bEnabledFinance`:

| Capability | Given by |
|---|---|
| `portal.expenses.submit` "Ask to be paid back" | Everyone rule |
| `portal.expenses.approve` "Approve expenses" | New `ExpenseApproverRule`: the person is the approver of an active category |

API, `src/api/routes/portal/portal-expenses.php`, with the rules of `portal-giving.php` (the actor is the session's person, no person id is accepted, API keys are refused, CSRF on writes):

| Route | Does |
|---|---|
| `GET /api/portal/expenses`, `GET /api/portal/expenses/{id}` | Own requests |
| `POST /api/portal/expenses`, `POST /api/portal/expenses/{id}/resubmit` | Send, or change and send again; multipart, receipts included |
| `POST /api/portal/expenses/{id}/cancel` | Cancel |
| `GET /api/portal/expenses/{id}/receipts/{receiptId}` | Own receipt, or one waiting for this approver |
| `GET /api/portal/expenses/approvals`, `POST /api/portal/expenses/{id}/decision` | Area approver: `approve`, `return`, `decline` |

- An id outside the actor's view is a 404.
- A spouse or head of household does not see another person's requests.
- An approver sees the requester's name, amount, date, area, description and receipt. They never see `exp_PayTo`, and they lose sight of a request when it leaves their area review.
- **Login as Person:** follows giving. The page shows only to an administrator with Finance, and every change answers 409.

## 8. Donated expenses

- A donated expense stays in `expense_exp`. **No `pledge_plg` row is written**, so deposits, gift totals, pledge progress, QuickBooks export and Canadian receipts cannot change.
- **My Giving** shows a card, "Expenses you donated", for the chosen year when there are any. It follows `GivingScope`: a member sees their own, and the household grant shows the family's.
- **The giving statement** gets a section after the totals: date, "{category}: {description}", amount, and "These were paid by you and not repaid. They are not included in the totals above." With US terms it adds "The church provided no goods or services in return for these expenses."
- **Which statement:** the same rule as a gift credited to that person, under `sGivingStatementMode`. The year comes from `exp_Date`.
- **Someone with only donated expenses** gets a statement when the run has no minimum. The minimum counts gifts only. A run filtered by fund or deposit leaves the section out.
- **Canadian official receipts** never include them.
- **Outside US terms** the form says under the choice: "Need a tax receipt? Ask to be paid back, then make a gift."
- **Reports** show donated expenses in their own column and leave them out of money out, because no church money was spent.

## 9. Emails

Built on `NotificationEmail`, sent after commit, logged in Email History, in the reader's language (`MemberLanguage::inLanguageOf()`).

| When | To | Says |
|---|---|---|
| Request reaches an area | The category's approver | Who, how much, what for, link to the portal |
| Request reaches Finance | `sExpenseNotificationRecipientIDs` | The same, link to the staff page |
| Sent back, declined, approved, paid, donated | The requester | What happened, the reason, link to the request |

No email carries a receipt or `exp_PayTo`. Nobody is emailed about their own action. A person with no address sees the status in the portal.

## 10. Reports

- **Money In and Out** (`/finance/reports/money-in-out`): for a fiscal year or dates, by fund: gifts received, spent, difference; and by category: spent, donated. It says "This is not a bank balance." Gifts are payment rows by `plg_date`, without payments flagged as a problem (as on giving statements) or gifts in kind, and the page says so. Spent is `paid` rows by `exp_Date`.
- **Budget** adds budget, spent and left per category for a fiscal year, with **Copy last year**.
- Both export CSV through `CsvExporter`, which guards against spreadsheet formulas.

## 11. Security

| Risk | Control |
|---|---|
| Reading another person's request or receipt | Every query is scoped to the actor; 404 outside it |
| Approving your own money | Rule 5, checked in `ExpenseService`, not in the page |
| Amount changed after approval | Rule 6 and the version |
| Two approvals or two payments | Row lock, state check and version |
| A harmful upload | Type from bytes, size limits, no web-served file, sandboxed response |
| Giving data reaching area approvers | They hold a portal capability only, never the Finance role |
| Payment details leaking | Shown to the requester and Finance; not in emails, history, export or the approver page |

## 12. Left out on purpose

Each was in the working model, the community requests or an earlier pass of this design.

| Left out | Because | Add it when |
|---|---|---|
| Drafts | The form takes two minutes | Members ask to save one |
| Reassign a request | The category's current approver decides | A church needs one-off approvers |
| Two or more approvers per category, amount limits | No request for them | A church shows its written policy |
| Paying part of a request | Send it back, or record two | Finance reports needing it |
| Split across categories or funds | Record two expenses | Bills are often split |
| Opening balances | Reports are for a period | A church asks for running fund balances |
| Event on an expense | One community plugin has it; the description covers it | Events need cost reports |
| A new finance permission | `isFinanceEnabled()` covers it | The role editor (#13864) ships |

## 13. Tests

- **PHP unit** (`tests/php/unit/Service`): every state against every action and role, as one table; self-approval; receipt type detection.
- **PHP integration:** a stale version, two payments at once, and a backup and restore that returns a receipt byte for byte.
- **API:** `finance-expenses.spec.js`, `private.portal.expenses.spec.js`: other people's ids, a user without Finance, an API key on the portal.
- **UI:** `finance.expenses.spec.js`, `member.portal-expenses.spec.js`, plus the existing statement specs with one donated expense, which must leave every gift total as it was.
