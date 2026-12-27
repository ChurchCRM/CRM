# RFC: Expense management as a core finance feature

> **BLUF**
> ChurchCRM records money in and gains a record of money out. Finance keeps one list of what the church spends, each entry with its receipt. A member who spends for the church asks to be paid back in the Member Portal, or donates the expense, and follows the request there. Finance approves and records the payment on the staff side. A donated expense shows on the member's My Giving page and giving statement, listed apart from cash gifts. Boards see spending by category against a yearly budget. No money moves through ChurchCRM.

**Status:** Accepted with changes (maintainer direction, 2026-12-27; takes effect when the pull request that records it merges). Scheduled for 7.10.0: [epic #14587](https://github.com/ChurchCRM/CRM/issues/14587).
**Audience:** Workflow feature — community feedback via its [Feature Proposal discussion](https://github.com/ChurchCRM/CRM/discussions/11656).
**Date:** 2026-11-05 · **Decided:** 2026-12-27
**Owner:** @dawoudio
**Design:** [`docs/design/expense-management.md`](../design/expense-management.md) · **Work:** [epic #14587](https://github.com/ChurchCRM/CRM/issues/14587)
**Proposal issue:** [#4658](https://github.com/ChurchCRM/CRM/issues/4658) · **Related:** [#11869](https://github.com/ChurchCRM/CRM/issues/11869), [#62](https://github.com/ChurchCRM/CRM/issues/62), [RFC 0004](0004-portal-giving-pledges.md) (portal giving), [RFC 0013](0013-external-resource-links.md) (external links), [RFC 0022](0022-recurring-commitments.md) (recurring commitments)
**Numbering:** `0014` is provisional. A maintainer assigns the final number on merge.

## Why

- Funds receive gifts and pledges, and nothing records what a fund spent.
- A treasurer's first question about an expense is "where is the receipt?" Today the answer is in email and shoeboxes.
- Volunteers buy supplies and hand in paper forms. They cannot see where their request stands.
- Boards ask for spending against budget, and churches build that in spreadsheets.

## Use cases

1. **Monthly close.** The treasurer records the utility bill, the curriculum order and the plumber, each with a category, a fund and a receipt.
2. **Pay me back.** A youth leader photographs a receipt on their phone, sends a request, and sees when it is approved and paid.
3. **Keep it as my donation.** A member buys altar flowers and does not want the money back. The church records the expense, and the member's giving statement lists it.
4. **The ministry lead says yes first.** The person responsible for Youth confirms the purchase before Finance sees it.
5. **Board report.** The finance chair shows spending by category against the year's budget.
6. **Audit.** The auditor opens ten expenses. Each shows payee, amount, category, fund, receipt, who approved it and how it was paid.

## Decisions

The open questions are answered from a working model: an expense system one church runs today, which replaced online forms with an approval add-on. Community input on the discussion and in #11869, #8689 and #62 is included.

| # | Question | Decision |
|---|---|---|
| 1 | Category model | **One flat list the church defines.** An expense has one category (what it was for) and one fund (what paid for it). A category may name a default fund, so a member picks only the category. |
| 2 | Budget grain | **Per category, per fiscal year.** No monthly phasing and no budget per fund. |
| 3 | Approval depth | **Finance always approves. A category may also name one approver, who goes first.** No amount thresholds. |
| 3b | Own requests | **Someone else approves your request.** One setting, off by default, lets a church with a single treasurer allow it; the history then says so. |
| 4 | Receipts | **Uploaded, and required on a member's request.** A volunteer at a shop has a phone photo, not a link. |
| 5 | Starting balances | **None.** Reports show money in and out for a period and never call the result a balance. |
| 6 | Donated expenses | **Listed apart from gifts.** A donated expense is never a gift row and never part of a gift total or an official receipt. |

### Receipts are an exception to "links, not uploads"

The direction recorded in RFC 0013 (from #350) keeps ChurchCRM from hosting files, and it stands for events, groups and people. Receipts are different: they are finance records, small, private to a few people, and useless when a link breaks before the audit. The exception covers expense receipts only.

### Why a donated expense is not a gift

Tax authorities treat a waived repayment differently from money given:

- **United States:** for an unreimbursed expense of $250 or more, the volunteer needs a written acknowledgment that describes the services and says whether the church gave anything in return ([IRS Publication 526](https://www.irs.gov/pub/irs-pdf/p526.pdf)). It is not a cash contribution.
- **Canada:** a charity may not issue a receipt simply in place of paying the expense back. It pays and accepts a gift in return, or holds a written direction from the volunteer ([CRA CPC-012](https://www.canada.ca/en/revenue-agency/services/charities-giving/charities/policies-guidance/policy-commentary-012-pocket-expenses.html)).
- **United Kingdom:** Gift Aid needs an actual payment. The charity pays the expense and the volunteer then gives ([HMRC, chapter 3](https://www.gov.uk/government/publications/charities-detailed-guidance-notes/chapter-3-gift-aid)).

A separate list is right in all three. A member who wants a receipt for a cash gift asks to be paid back and then gives, which ChurchCRM already records. This is product design, not tax advice.

## What the working model taught us

| Lesson | What ChurchCRM does |
|---|---|
| Areas that spend are a mix of ministries and chores (Kitchen, Cleaning, Facilities) | Categories are a plain list, not tied to volunteer ministries |
| Area approvers are often volunteers | They approve in the Member Portal; no staff account and no access to giving |
| Approval by email alone fails quietly when the email stops | A waiting request is on a page with a count; email is only a nudge |
| Yes and no are not enough | A request can be sent back with a reason, changed and sent again |
| A change after approval must be approved again | Changing a returned request restarts approval |
| Two people act on one request at once | Every action names the version it saw; a stale one is refused |
| Fixed approvers go stale when people change roles | The category's current approver decides; the history keeps who did |
| Drafts, a reassignment tool, separate sign-in, roles and an email queue were most of the code | Left out: one form sends the request, and ChurchCRM already has the rest |

## Goals

- Finance records an expense in under a minute.
- A member sends a request from a phone in under two minutes and never has to ask where it stands.
- Every expense answers who, what, how much, which fund, who approved it and how it was paid.
- One set of numbers feeds the list, the export, the reports and the budget.
- Donated expenses reach the member's giving statement without changing any gift total.

## Non-goals

- Accounting: no general ledger, bank reconciliation, bank feeds, payroll or tax forms.
- Moving money: ChurchCRM records that a payment was made.
- Permission to spend before buying (#8689), cash advances and mileage rates.
- Several categories or funds on one expense. Record two expenses.
- Unpaid bills and monthly support owed: [RFC 0022](0022-recurring-commitments.md) builds on this list.
- General file hosting (above).

## Stages

Each stage is useful by itself, and a church can stop at any of them.

1. **Record spending:** the expense list, categories, export, receipts.
2. **Pay people back:** Finance approval and payment, requests in the Member Portal, emails, area approvers.
3. **Donated expenses:** the choice on the request, My Giving and the giving statement.
4. **Board reports:** money in and out by category and fund, then budgets.
