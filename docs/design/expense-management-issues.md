# Expense management: issue plan

Ready-to-file issues for [RFC 0014](../decisions/0014-expense-management.md) and its [design](expense-management.md). One pull request per issue, and each one gives a church something it can use. Delete this file when the issues are filed; GitHub is then the source.

**Status:** Proposed, not filed
**Date:** 2026-12-27
**Owner:** @dawoudio

## Order and milestones

| Stage | Issue | What a church gets when it merges | Needs | Tier |
|---|---|---|---|---|
| 1. Record spending | EXP-01 | Finance keeps the expense list in ChurchCRM and exports it | — | heavy |
| | EXP-02 | Every expense has its receipt; the audit folder goes away | 01 | standard |
| 2. Pay people back | EXP-03 | Paper requests become tracked: who approved, who is still owed | 01 | heavy |
| | EXP-04 | Members send and follow requests from their phone | 02, 03 | heavy |
| | EXP-05 | Nobody has to ask "did you see my request?" | 04 | standard |
| | EXP-06 | The ministry lead approves first, without a staff account | 04 | standard |
| 3. Donated expenses | EXP-07 | A member donates an expense and sees it on their giving statement | 04 | heavy |
| 4. Board reports | EXP-08 | Spending by category, and money in and out by fund | 01 | standard |
| | EXP-09 | Budget against actual | 08 | standard |

- **Milestones:** file everything under `vNext`. When a stage is chosen for a release, move that stage's issues to the release milestone together. A release can stop after any stage. Merge automation stamps the version that shipped.
- **Parallel work:** after EXP-01, EXP-02, EXP-03 and EXP-08 can be built at the same time. After EXP-04, so can EXP-05, EXP-06 and EXP-07.
- **The portal page is off by default** (`bPortalShowExpenses`), so EXP-04 can ship before EXP-05 to EXP-07.

**In every issue** (not repeated below): labels `enhancement` and `Feature: Financial` plus those listed; PHP and Cypress tests in the same pull request; a browser check in light and dark at desktop, tablet and phone width; wrapped strings; OpenAPI notes on new routes; a docs issue in `ChurchCRM/docs.churchcrm.io`. An issue that changes the schema carries `Install.sql`, `orm/schema.xml`, an upgrade script and the upgrade timing.

---

## Epic: Track what the church spends and pay people back

**Type:** Epic · **Labels:** `Feature: Financial`, `Feature: Non-Admin Member Access`

> Finance records what the church spends, with receipts. Members ask to be paid back, or donate the expense, in the Member Portal and follow it there. Finance approves on the staff side. Donated expenses show on giving statements, apart from gifts. Boards see spending against budget.
>
> **Decisions:** RFC 0014. **Design:** `docs/design/expense-management.md`. **From:** #4658.
>
> **Done when**
> - [ ] A treasurer closes a month in ChurchCRM without a separate spreadsheet
> - [ ] A member goes from receipt photo to "Paid" without asking anyone for the status
> - [ ] A year of donated expenses leaves every gift total unchanged
> - [ ] An auditor can trace any expense to its receipt, approver and payment
>
> **Not included:** accounting, moving money, permission to spend before buying, unpaid bills and monthly support (#11869).

---

## EXP-01: Finance records and finds what the church spends

**Type:** Feature · **Labels:** `UI`, `API`, `Platform: Database` · **Tier:** heavy · **Design:** 2, 3, 5, 6

**Goal.** A treasurer records a paid bill in under a minute and can find it again.

**Scope**
- Tables `expense_category_ecat` and `expense_exp` with the columns marked EXP-01, and the starting categories
- `ExpenseService`, `ExpenseCategoryService`, `ExpenseStatus` with `paid` and `cancelled`
- Pages: the list with filters and CSV, Record Expense, one expense with its history, Expense Categories
- `GET`/`POST /api/expenses`, `GET`/`PUT /api/expenses/{id}`, and the `cancel` action
- `ENTITY_EXPENSE` in `FinanceAuditService`; a used fund cannot be deleted
- **Expenses** in the Finance menu

**Acceptance**
- [ ] Finance records payee, date, amount, category, fund, description, method and reference, and lands on the saved expense
- [ ] Choosing a category fills in its default fund, which can be changed
- [ ] A zero or negative amount, a missing fund, or an inactive category is refused with a message at the field
- [ ] The list filters by date, category, fund, status and text; the total shown matches the filter and leaves out cancelled
- [ ] CSV has the same rows as the filtered list, and a payee starting with `=` stays text
- [ ] An edit shows who changed what in the history; Cancel needs a reason and keeps the record
- [ ] Two people editing at once: the second gets "This expense changed. Reload it and try again."
- [ ] A category in use can be deactivated, not deleted; a fund in use cannot be deleted
- [ ] A user without Finance gets no menu entry, and no page or API access
- [ ] A new install and an upgraded one have the same tables and categories

**How to check.** Sign in as `admin` / `changeme`, open `/finance/expenses`, choose **Record Expense**.
**Specs.** `cypress/e2e/ui/finance/finance.expenses.spec.js`, `cypress/e2e/api/private/finance/finance-expenses.spec.js`, `tests/php/unit/Service/ExpenseServiceTest.php`
**Not here.** Receipts, requests, reports.

---

## EXP-02: Keep the receipt with the expense

**Type:** Feature · **Labels:** `UI`, `API`, `Security`, `Platform: Database` · **Tier:** standard · **Needs:** EXP-01 · **Design:** 4

**Goal.** "Where is the receipt?" is answered on the expense itself.

**Scope**
- Table `expense_receipt_ercp` and `ExpenseReceiptService`
- Add, view and remove receipts on the staff page and API
- Move `shrinkToBox()` to `webpack/photo-utils.ts` and use it before upload
- A "No receipt" filter on the list

**Acceptance**
- [ ] Finance adds up to 5 JPEG, PNG, WebP or PDF files; a photo and a PDF both open from the expense
- [ ] A 6 MB phone photo uploads on a server with PHP's 2 MB limit, and has no location data afterwards
- [ ] A file that is too large, or whose bytes are another type, is refused with the reason and the limit; the rest of the form is kept
- [ ] Each add and remove is in the history
- [ ] A receipt request without Finance access is refused, and the response cannot be cached
- [ ] A backup restored on a clean install returns the same bytes
- [ ] The list loads no receipt content

**How to check.** On a phone-width window, record an expense, choose a photo, save, open it.
**Specs.** `finance.expenses.spec.js`, `finance-expenses.spec.js`, `tests/php/integration/Backup` round trip, `ExpenseReceiptServiceTest.php`

---

## EXP-03: Finance approves a request and records the payment

**Type:** Feature · **Labels:** `UI`, `API`, `Platform: Database` · **Tier:** heavy · **Needs:** EXP-01 · **Design:** 2, 6

**Goal.** A paper request handed to the office becomes a tracked one: approved by a named person, then paid, and nothing owed is forgotten.

**Scope**
- Columns `exp_per_ID`, `exp_fam_ID`, `exp_PayTo`; statuses `finance_review`, `returned`, `approved`, `declined`
- "This pays someone back" on Record Expense
- Actions `approve`, `return`, `decline`, `pay`, `unpay`; the **To review** and **To pay** tabs; the menu count
- Expenses panel in Finance Settings with `bExpenseAllowSelfApproval`
- Person merge, person delete and family merge rules

**Acceptance**
- [ ] A request entered for a person appears under **To review**, then **To pay** once approved, then leaves both when paid
- [ ] Send back, Decline and Undo payment need a reason. Finance can correct and send again a request it entered
- [ ] Record payment asks for date, method and reference; each is on the expense afterwards
- [ ] A Finance user cannot approve their own request; with the setting on they can, and the history says so
- [ ] Approving a request that changed or was already decided is refused; two payments at once record one
- [ ] The review page warns about another expense with the same amount and date
- [ ] The count in the Finance menu matches the two tabs
- [ ] Merging people moves their requests; a person with an open request cannot be deleted
- [ ] Every status, action and role pair is covered by one table-driven unit test

**How to check.** As `admin`, record a request for another person, approve it, record a check. Then record one for yourself and try to approve it.
**Specs.** `finance.expenses.spec.js`, `finance-expenses.spec.js`, `ExpenseStatusTest.php`, `finance.admin-settings.spec.js`

---

## EXP-04: Members ask to be paid back in the Member Portal

**Type:** Feature · **Labels:** `Feature: Non-Admin Member Access`, `UI`, `API`, `Security` · **Tier:** heavy · **Needs:** EXP-02, EXP-03 · **Design:** 7

**Goal.** A volunteer sends a request from their phone in under two minutes and can always see where it stands.

**Scope**
- `bPortalShowExpenses` (off) and the `portal.expenses.submit` capability
- My Expenses, New request, Change request, One request; the portal API for own requests
- `webpack/portal/portal-expenses.ts` and theme templates

**Acceptance**
- [ ] With the setting off, or Finance off, there is no menu entry and the pages and API answer 404
- [ ] A member sends receipt, amount, date, area and description; a request without a receipt is refused and keeps what was typed
- [ ] The request appears in Finance's **To review** at once
- [ ] The member sees each status in plain words, the reason when sent back or declined, and the date and method when paid
- [ ] A returned request can be changed and sent again; any other cannot be changed. It can be cancelled until paid
- [ ] "How should we pay you?" is optional, starts with the last answer, and is seen only by the member and Finance
- [ ] Another person's request or receipt is a 404, including a spouse's
- [ ] Login as Person: visible only to an administrator with Finance, and every change is refused
- [ ] The form works by keyboard and screen reader, and has no sideways scroll on a phone

**How to check.** Turn on **Show My Expenses in the Member Portal** in Finance Settings, sign in to the portal as person 100, send a request with a photo. Approve it as `admin` and look again.
**Specs.** `cypress/e2e/ui/portal/member.portal-expenses.spec.js`, `cypress/e2e/api/private/standard/private.portal.expenses.spec.js`

---

## EXP-05: Email people when a request needs them or is decided

**Type:** Feature · **Labels:** `Feature: Emails` · **Tier:** standard · **Needs:** EXP-04 · **Design:** 9

**Goal.** Requests move without anyone checking a page.

**Scope.** `sExpenseNotificationRecipientIDs` in the Expenses settings panel; an email to Finance when a request arrives; an email to the requester when it is sent back, declined, approved or paid.

**Acceptance**
- [ ] The chosen people get one email per new or resent request, with a link to it
- [ ] The requester gets one email per decision, with the reason, in their language
- [ ] No email has a receipt or payment details
- [ ] Nobody is emailed about their own action; a person without an email address causes no error
- [ ] With email off or failing, the decision is still saved
- [ ] Each email is in Email History

**How to check.** Choose yourself under Expenses settings, send a request from the portal, read the mail in Mailpit (`http://localhost:8025`).
**Specs.** `cypress/e2e/ui/email/` (new expense spec), `tests/php/unit/Emails`

---

## EXP-06: The person responsible for an area approves first

**Type:** Feature · **Labels:** `Feature: Non-Admin Member Access`, `UI`, `API`, `Security`, `Platform: Database` · **Tier:** standard · **Needs:** EXP-04 · **Design:** 2, 7

**Goal.** The Youth lead confirms Youth spending before Finance sees it, from the portal and without seeing any giving.

**Scope.** `ecat_Approver_per_ID` on Expense Categories; status `area_review`; `ExpenseApproverRule` and `portal.expenses.approve`; the **To approve** tab and its API. If EXP-05 has merged, the approver's email; otherwise EXP-05 adds it.

**Acceptance**
- [ ] A request in a category with an approver waits for them, then goes to Finance. Without one it goes straight to Finance
- [ ] The approver sees requester, amount, date, area, description and receipt, never the payment details
- [ ] Approve, Send back and Decline work on a phone; the last two need a reason
- [ ] An approver's own request goes straight to Finance
- [ ] Changing the approver moves waiting requests to the new one, and the old one gets a 404
- [ ] Finance can decide a waiting request when the approver is away, and the history says who did
- [ ] An approver without a Finance role still cannot open `/finance` or any giving page but their own

**How to check.** Set person 3 as approver of Food and Hospitality, send a request as person 100, approve it as person 3.
**Specs.** `member.portal-expenses.spec.js`, `private.portal.expenses.spec.js`, `ExpenseStatusTest.php`

---

## EXP-07: Donate an expense and see it on the giving statement

**Type:** Feature · **Labels:** `Feature: Non-Admin Member Access`, `Feature: Reports`, `Platform: Database` · **Tier:** heavy · **Needs:** EXP-04 · **Design:** 8

**Goal.** A member who does not want the money back has it recorded and acknowledged, and no gift total changes.

**Scope.** `exp_Donate` and status `donated`; the choice on the portal form and Record Expense; the card on My Giving; the section on giving statements (staff PDF, email and portal download).

**Acceptance**
- [ ] The form offers **Pay me back** or **Keep it as my donation**; the second hides the payment question
- [ ] Finance approval records a donated request as Donated, and it never appears under **To pay**
- [ ] My Giving shows it under "Expenses you donated" for the year of the receipt
- [ ] The giving statement lists it after the totals. "Total contributions" and the deductible amount equal those of the same statement without it
- [ ] No pledge row or deposit is created; pledge progress and the QuickBooks export are unchanged
- [ ] It never appears on a Canadian official receipt
- [ ] A person with only donated expenses gets a statement when the run has no minimum
- [ ] Statements follow the family or person setting, as gifts do
- [ ] Outside US terms the form explains how to get a tax receipt instead
- [ ] A person with a donated expense cannot be deleted

**How to check.** Donate an expense as person 100, approve it as `admin`, open My Giving and the statement for the year.
**Specs.** `member.portal-expenses.spec.js`, the existing giving statement specs with one donated expense, `GivingStatementService` unit tests

---

## EXP-08: Report spending by category and money in and out by fund

**Type:** Feature · **Labels:** `Feature: Reports`, `UI` · **Tier:** standard · **Needs:** EXP-01 · **Design:** 10

**Goal.** The finance chair answers "what did we spend, and on what?" from one page.

**Scope.** `ExpenseReportService`; `/finance/reports/money-in-out` for a fiscal year or dates; a card on Financial Reports; CSV and print.

**Acceptance**
- [ ] By fund: gifts received, spent, difference. By category: spent. Totals agree with the expense list for the same dates
- [ ] Pledges, requests not yet paid, and cancelled expenses are left out
- [ ] Each amount opens the expense list with that filter
- [ ] The page says it is not a bank balance
- [ ] A fiscal year that does not start in January has the right dates
- [ ] After EXP-07, donated expenses have their own column. The later of the two issues adds it

**How to check.** Record three expenses in two categories, then open **Finance → Financial Reports → Money In and Out**.
**Specs.** `cypress/e2e/ui/finance/finance.money-in-out.spec.js`, `ExpenseReportServiceTest.php`

---

## EXP-09: Set a yearly budget and see what is left

**Type:** Feature · **Labels:** `Feature: Reports`, `UI`, `Platform: Database` · **Tier:** standard · **Needs:** EXP-08 · **Design:** 10

**Goal.** The board sees budget, spent and left for each category.

**Scope.** Table `expense_budget_ebud`; a budget column on Expense Categories for a chosen fiscal year; **Copy last year**; budget, spent and left on Money In and Out for a fiscal year.

**Acceptance**
- [ ] Finance sets a yearly amount per category; empty means no budget, not zero
- [ ] The report shows budget, spent and left; over budget is marked with words as well as color
- [ ] Copy last year fills only categories with no amount for the new year
- [ ] The budget columns are hidden for a date range that is not a fiscal year
- [ ] Budget changes are in the finance history
- [ ] CSV includes the budget columns

**How to check.** Set 500 for Food and Hospitality, record 600, open the report.
**Specs.** `finance.money-in-out.spec.js`, `ExpenseReportServiceTest.php`
