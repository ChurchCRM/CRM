# RFC: Listmonk as a self-hosted newsletter provider

> **BLUF**
> Churches that can't justify Mailchimp's pricing, or don't want their member list held by a SaaS vendor, should be able to run their newsletters on [Listmonk](https://listmonk.app) (open source, AGPLv3, self-hosted). This RFC proposes a Listmonk plugin that is a **provider under [RFC 0008](0008-email-newsletters.md)**, not a second copy of today's Mailchimp plugin.

**Status:** Proposed
**Target release:** 7.10.0, with the RFC 0008 core it needs (NL-01, NL-03, NL-04, NL-05, NL-07)
**Audience:** Workflow feature — community feedback via Discussions.
**Date:** 2026-12-25
**Owner:** @DawoudIO
**Depends on:** [RFC 0008](0008-email-newsletters.md) (accepted with changes) · **Related:** [#10884](https://github.com/ChurchCRM/CRM/issues/10884), [Discussion #11652](https://github.com/ChurchCRM/CRM/discussions/11652)
**Numbering:** `0027` is provisional.

## Use case

A church that is budget-conscious or privacy-focused hosts Listmonk itself. Staff manage who receives each newsletter in ChurchCRM, as RFC 0008 describes, and write and send campaigns in Listmonk.

## Why this builds on RFC 0008

RFC 0008 already puts the newsletter contract, subscriptions, consent record, outbox, Sync and member portal pages in core, with providers as plugins. A standalone plugin that maps groups and classifications to lists and pushes changes from hooks would duplicate that work, and RFC 0008 would then replace it. Today's Mailchimp plugin is also not a full parity target: its group-to-list sync is a stub.

## Goals

1. A church can connect a Listmonk instance (URL, API user, API token) as a newsletter account and test the connection.
2. A ChurchCRM newsletter maps to one Listmonk list.
3. Subscribe, leave, email change and person delete reach Listmonk without slowing the page that made the change.
4. Unsubscribes and blocklisting done in Listmonk come back to ChurchCRM, and are never overridden by ChurchCRM.
5. ChurchCRM stays the source of truth for contact details. Listmonk stays the source of truth for unsubscribe and blocklist status.
6. An admin can set up a least-privilege Listmonk API user by following the plugin's help page.
7. No CSP violations, and the plugin passes the plugin security scan.

## Non-goals

- Campaign or template editing in ChurchCRM.
- Access to Listmonk's PostgreSQL database. The REST API only.
- Two-way profile sync.
- A separate Listmonk dashboard, or its own group and classification mapping.
- Hosting or installing Listmonk for the church.

## Where Listmonk differs from what RFC 0008 assumes

| Topic | Difference |
|---|---|
| Interests | RFC 0008 ties a newsletter to account, audience and interest. Listmonk has lists and no interest groups inside them. |
| Host | RFC 0008 (A14) fixes each provider's outbound host. A Listmonk URL is entered by the church. |
| Opt-in | Single or double opt-in is a setting on each Listmonk list. |
| Sync | RFC 0008 (A6) needs "changes since". The documented subscriber API has no since parameter. Filtering by a query needs the broad `subscribers:sql_query` permission. |
| Scope of unsubscribe | Listmonk separates leaving a list from blocklisting a subscriber everywhere. |
| Contacts | Listmonk has one subscriber per email address, shared across lists. |

## Open questions

| # | Question | Proposed default |
|---|---|---|
| Q1 | Should the contract allow a newsletter with no interest, or does Listmonk need a different mapping? | Allow no interest, decided before RFC 0008's provider contract is built. |
| Q2 | Which URLs may an admin enter? HTTP and private network addresses are normal for self-hosting but carry risk. | HTTPS required, private addresses allowed, redirects not followed. |
| Q3 | How does Sync find changes without `subscribers:sql_query`? | Read each mapped list in full. Measure at a few thousand subscribers. |
| Q4 | Must a mapped list be double opt-in for staff adds (RFC 0008 D7)? | Yes, unless staff tick "They asked to join". |
| Q5 | Should `person_id`, `family_id` or classification be written to subscriber `attribs`? Shared addresses make this ambiguous, and it sends more personal data. | No in v1. |
| Q6 | Core or community plugin? A community plugin needs RFC 0008's `newsletter.provider` permission. | Community, listed in `approved-plugins.json` after the security scan. |
| Q7 | Do churches need Listmonk before RFC 0008 ships? | No interim plugin. |
