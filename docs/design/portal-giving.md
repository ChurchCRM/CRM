# Portal giving and per-person credit: architecture

How [RFC 0004](../decisions/0004-portal-giving-pledges.md) (accepted with changes, 2026-10-30) is built: per-person credit for gifts and pledges (epic #9313), the shared finance fixes, giving statements per household or person, and pledges and giving history in the Member Portal. The RFC keeps the use case, goals and decisions; this page is the architecture the maintainer asked for after the decision. Online payments are [RFC 0005](../decisions/0005-online-payments.md) and build on this page.

**Status:** Accepted. The doc was proposed in #12368 and merged in #12386. The code lands as one PR per GIV item: the sub-issues of epic #12367 and of #9313.

## 1. Data

| Table | Change | Script | Item |
|---|---|---|---|
| `pledge_plg` | An anonymous gift is `plg_FamID` NULL (rows with 0 are rewritten). | `7.9.0-giving-anonymous-normalize.sql` | GIV-02 |
| `pledge_plg` | `plg_PerID mediumint(9) unsigned NULL` + `idx_plg_PerID`: the person a row is credited to. NULL means the family as a whole, or no one when the family is NULL too. A person's row keeps the family they were in when it was recorded. No DB foreign key (stock style); `GivingAttributionService` clears it on person delete. ORM relation `Donor` (`Pledge::getDonor()`, `Person::getDonatedPledges()`); the editor relation keeps its names. | `7.9.0-giving-person-attribution.sql` | GIV-05 |
| new `finance_audit_faud` | Append-only: id, date, actor person (0 = system), action (`pledge.create`, `payment.update`, `pledge.attribution`, …), entity type and id (the group key), the rows before and after as JSON. Nothing updates or deletes a row. | `7.9.0-finance-audit.sql` | GIV-03 |
| `pledge_plg` | No new column for schedules: a recurring pledge uses the installment columns master added in #11330 (`plg_installment_amount`, `plg_first_installment`, `plg_last_installment`). `plg_amount` keeps the fiscal-year total. "End" moves `plg_last_installment`. | (master, 7.8.7) | GIV-82 |

The scripts are rerun-safe and registered in the `current` (7.9.0) bucket of `upgrade.json`; a maintainer moves them if the work lands in another release. RFC 0004's `fun_OnlineGiving` and `plg_EndDate` are not built (maintainer decision, question 2; #11330).

## 2. Writing rows

- **`PledgeWriter`** is the only writer of `pledge_plg` rows for office entry and the portal. It takes the acting person (no session), validates type, date, funds and amounts (0.01 to 999,999.99, `plg_amount` is decimal(8,2)), refuses a deposit on a pledge and a pledge with no giver (no family and no person), sets the fiscal year from the date when none is sent, and writes one audit entry per change in the same transaction. An edit keeps each fund's row and id, adds a row for a new fund and deletes a removed one. Group keys are never reused (a key the audit log has seen is skipped). Hooks fire after the commit: `DONATION_RECEIVED` once per new row, `GIFT_RECORDED` once per new payment group.
- **`PledgeGroupInput`** is the writer's input: shared fields, one entry per fund (with the installment amount), first and last installment, and who gave it. `PersonID` absent on an edit keeps each row's person (F8); a person brings their family, and a person and family that disagree are refused.
- **`FinancialService`** keeps the office rules (check numbers, non-deductible, the installment amount basis through `PledgeCommitmentService::allocations()`) and calls the writer. An edit of a recurring pledge must say its amount basis.
- **`GivingAttributionService`** is the only path that changes who existing rows are credited to: `PATCH /api/payments/{groupKey}/attribution`, the family donation move (`POST /api/family/{id}/donations/move`), the D11 "move this year's gifts" offer on the person view, and person delete (a person with gifts and no family cannot be deleted until Finance credits them elsewhere; `PersonDeletionService::assertCanDelete()`).
- `DemoGivingService` still writes demo rows directly (follow-up).

## 3. Reading and reporting

- **Deposits** count payment rows only (`PledgeQuery::filterByDepositPayments()`, `Deposit::getPayments()`); a deleted deposit clears the deposit on any legacy pledge row instead of deleting it (GIV-81).
- **Statements** (`GivingStatementService`, mPDF, GIV-07): `paymentsByStatement($criteria, $mode)` groups payments as `family-{id}` or `person-{id}` under `sGivingStatementMode` (Statement Settings):
  - `household`: one per family with all its gifts;
  - `individual`: each person their credited gifts; family-level gifts go to the first head of household (or the family when it has none);
  - `both`: a member who is not a head of household gets their own gifts, the rest stays on the household statement.
  A person with no family always gets their own; an anonymous gift is on none; the minimum applies to a statement's total. A household letter shows a Given by column when any of its gifts is credited to a member. The CSV adds `plg_PerID`, `given_by` and `statement`. The family email, the household statement in the portal and Canadian receipts stay per household.
- **Pledge progress** (`PledgeProgressService`, D21): pledged, given and remaining per owner (`person-{id}` or `household-{id}`), fund and fiscal year. A person's pledge counts the payments credited to them; a household pledge counts the family's other payments, leaving out those of members with a pledge of their own. Each payment counts toward one pledge at most. Staff pages and the portal use it.
- **Visibility** (`GivingScope`, D3): a member with the household grant sees the family's rows and their own; everyone else only rows credited to them. `GivingScope::forPortal()` reads the grant from the portal permissions, so the portal and Admin → Member Portal → Permissions agree.

## 4. Member Portal

| Surface | Route | Gate |
|---|---|---|
| My Giving (Giving tab) | `GET /portal/giving?year=` | nav: `portal.family.view` or `portal.giving.pledges`; the tabs, gifts and own statement need `portal.giving.pledges` |
| Pledges tab ("My Pledges") | `GET /portal/giving/pledges` | `portal.giving.pledges`; otherwise 303 to `/portal/giving` |
| Member's statement or giving summary | `GET /portal/giving/{year}/statement` | `portal.giving.pledges` |
| Household statement (master) | `GET /portal/giving/statement?year=` | a head of household who is a household adult; a spouse who is a household adult and holds `portal.giving.household`; anyone else, a head of household under 18 included, gets only the gifts credited to them with `portal.giving.pledges` (an empty statement when there are none), otherwise 303 to `/portal/giving`; during Login as Person also an administrator with Finance and `portal.giving.pledges`, otherwise 404 |
| Pledges API | `/api/portal/giving/pledges` (`GET`, `POST`, `PUT /{id}`, `POST /{id}/end`, `DELETE /{id}`, `GET /{id}/gifts`) | `portal.giving.pledges`, portal session, CSRF |

- Tabs: Giving (`/portal/giving`), then Pledges (`/portal/giving/pledges`, pledges only); My Giving opens on Giving. With `portal.giving.pledges` off there are no tabs ; an eligible head can download the household PDF and other members see the office-contact message. During Login as Person without Finance, Giving shows no years, gifts or statements ("Giving is hidden during Login as Person.").
- Statements, per year on the Giving tab:

  | Member | Household statement (master's, `/portal/giving/statement?year=`) | Own statement (`/portal/giving/{year}/statement`) |
  |---|---|---|
  | Head of household who is a household adult (`PortalSelfService::isAdultOf`) | always, whatever the tabs (owner decision 4), except during Login as Person without the tabs | with the tabs, when they have gifts in scope, as "My gifts"; left out for a head under `household` mode, where it is the same PDF |
  | Spouse who is a household adult | only with `portal.giving.household`, which follows the tabs (owner decision 4) | as for a head with the grant; otherwise as for anyone else |
  | Anyone else | none ("Contribution statements are issued to the head of household…" while the tabs are off) | with the tabs, when they have gifts in scope ("Download statement") |

  The year list includes the family's years since it was entered ("No contributions" marked) only for members who can receive the household statement, plus the years with gifts visible to the member in their giving scope; it opens on the year just ended without the tabs, on this year with them.
- Capabilities (A41): `portal.giving.pledges` "Record my pledges" (Everyone rule) and `portal.giving.household` "Pledge for the household" (family scope, new Head of household rule). Both follow the `bPortalShowGiving` switch (Admin → Member Portal → What members can use, default off) and the Finance module.
- A pledge (`PortalPledgeService`) is one group: one row per fund, one fiscal year, one owner, one schedule (Once, Weekly, Monthly, Quarterly). Every active fund is offered. One pledge per owner, fund and year (409). Delete only while nothing has been given. An office pledge the page cannot count per gift, or one of several office pledges for the same owner, fund and year, is read-only ("Contact the church office").
- A pledge card is full width, one per row: funds, owner and year, then How often, Start Date and End Date (the date the member chose, stored as the last installment, or the year's end; a one-time gift has none, so the card and the form leave it out), the fund lines beside the progress and totals, and the actions (Edit first, Delete outlined in the danger colour). Edit fills the form from the card's data, end date included.
- Access rules for the pledges API (RFC 0004 §2.2, A10, D18, T5):
  - The actor is the session's portal principal. No person or family id is accepted from the request, and an API key is refused.
  - A pledge id outside the actor's scope answers 404, on `GET /{id}/gifts` too. A pledge the actor can see but not change (a spouse's pledge under the household grant, a card of several office rows) answers 403 on a change.
  - A household pledge needs `portal.giving.household`; otherwise 403.
  - A member changes only their own pledges, and household pledges with the household grant.
  - The member's statement route (`/portal/giving/{year}/statement`) builds only from the actor's own scope (`GivingScope::forPortal()`).
- Login as Person (T21): pledges and history show only to an administrator with Finance; every pledge change answers 409, even where Login as Person may change other things. No impersonated write can happen, so the audit log has no impersonator column.

## 5. Staff pages

- Pledge and payment editor: one "Given by" search finds families (name or envelope) and people (`GET /api/payments/givers/search/{q}`). A family is credited as a household; a person is credited with their family following (alone when they have none); no giver makes a payment anonymous, with a note; a pledge needs a giver. Behind `bFinanceShowGivenBy` (Admin → Finance Settings → Deposits & Payments, default on); off, the search finds families only.
- Family view: Given by column. Person view: a Finance menu (View Giving History, Add Pledge, Add Payment credited to the person); Giving History tab: what is credited to the person this year beside the household's total, and the D11 move offer.
- Pledge Dashboard, family summary, fund contributors and person view: person lines and pledge progress; pledge detail: change history from the audit log (GIV-84).
- Financial Reports → Giving by Person, with CSV (GIV-43).

## 6. Where the build departs from the RFC text (owner decisions, 2026-12-02)

1. Recurring pledges use #11330's installment columns, not `plg_EndDate` and a schedule helper.
2. A portal pledge with several funds is edited, ended and deleted as one pledge, not fund line by fund line.
3. The portal statement years are fiscal years, as master's household statement is; the RFC's note that statements run by calendar year does not apply.
4. A head of household keeps master's household statement whatever the tabs. A spouse gets it only with `portal.giving.household` (owner ruling on #13453, 2026-12-28). D3 applies to pledges and the Giving tab, where a spouse sees only their own gifts unless the household grant is widened on the Permissions page.
5. D11's move offer is on the person's Giving card, not after each screen that changes a family.
6. The four #9313 per-person reports are one Giving by Person report with fund and fiscal-year filters.
7. My Giving has two tabs, Giving first: `/portal/giving` is the giving history (RFC 0005's `/portal/giving/history`) and the pledges view is `/portal/giving/pledges`, not `/portal/giving`.
8. `GET /api/portal/giving/pledges/{id}/gifts` answers 200 for a pledge the member can see but not change; only a change answers 403. A spouse's pledge or a card of several office rows shows its gifts, because a read stays inside the member's scope.

## 7. Tests

API: `finance-pledge-deposit-guard`, `finance-audit-history`, `finance-pledge-writer`, `finance-person-attribution`, `private.portal.giving`. UI: `finance.anonymous-gifts`, `finance.given-by`, `finance.statement-modes`, `member.portal-pledges`, `member.portal-giving-history`, plus the GIV-84 and GIV-43 specs. Admin: `admin.login-as-person-giving`. Existing finance, statement, portal permission and Login as Person specs pass on each PR.
