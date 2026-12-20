# RFC: One ChurchCRM for many churches — campuses, parishes and dioceses

> **BLUF**
> ChurchCRM today serves one congregation in one install. Two kinds of church do not fit that shape: one church worshipping in several places (campuses), and one body overseeing several churches (a parish with missions, or a diocese with parishes). The campus half already has a proposal, [RFC 0020: Multi-campus support](https://github.com/ChurchCRM/CRM/blob/master/docs/decisions/0020-multi-campus.md). The oversight half has been asked for since 2017 and has never had a proposal: it lives in issue [#3425](https://github.com/ChurchCRM/CRM/issues/3425), which collects the parish and diocese requirements. This RFC states the whole problem in one place, describes what each kind of church needs to see and do, and puts the questions a maintainer decision must settle before any design work starts. It proposes no architecture and no schedule.

**Status:** Draft for maintainer review (no decision yet); no release commitment
**Audience:** Church staff and volunteers who run more than one location or more than one church, and the maintainers deciding scope.
**Date:** 2026-12-20
**Owner:** @dawoudio
**Requirements home:** [#3425](https://github.com/ChurchCRM/CRM/issues/3425) (Project: Church Parish/Diocese Support)
**Related:** RFC 0020 (multi-campus), tracking issue [#8694](https://github.com/ChurchCRM/CRM/issues/8694), Discussions [#11660](https://github.com/ChurchCRM/CRM/discussions/11660), [#6681](https://github.com/ChurchCRM/CRM/discussions/6681), [#7976](https://github.com/ChurchCRM/CRM/discussions/7976)
**Numbering:** Filed as RFC 0025, the next number after master's merged RFCs (which run to 0024).

## Problem

- **ChurchCRM's data model is one congregation.** There is no place in the system for "this family belongs to the Riverside church" or "this parish sits inside that diocese." Churches that work across places or across congregations bend the system to fit, or leave.
- **The workaround is separate installs, and it costs exactly the things these churches value most.** One church told us it runs about twenty separate databases purely to keep locations apart. People get entered twice when they show up in two places. There is no combined report. Every install is another upgrade, another backup, another login.
- **The oversight ask is old and unanswered.** Churches asked for branches in 2017 (#2335, #2971), for headquarters to see parish giving and data from one place (#1993, #3383), and for several churches in one database (#7976). Issue #3425 gathered the parish and diocese version of the ask, then sat closed as not planned for years. It reopened in December 2026 as the requirements home for this RFC.
- **The two shapes are not the same problem.** A campus is part of one church: one membership, one leadership, one set of books. A parish inside a diocese is its own church: its own people, its own money, its own priest or pastor, with a body above it that needs to see across all of them. A design that treats a diocese like a big campus, or a campus like a separate church, will serve neither.

## The two shapes

### Shape 1: One church, several campuses

One congregation meets in two or more places. There is one membership roll, one leadership team, one budget. People usually belong to a home campus but visit, serve and give at others. Campus staff plan their own services, groups and events; central staff see everything.

RFC 0020 already describes this shape in detail, including home campus, campus groups and events, per-campus giving with church-wide books, and campus-scoped staff access. This RFC does not restate it. What matters here is that anything decided for Shape 2 must not break Shape 1, and the two should feel like one feature to the church using them, not two systems glued together.

### Shape 2: A parish or diocese overseeing several churches

A diocese, district or mother church oversees a family of churches. Each church is a real congregation with its own members, families, giving and events, and its own local staff who run their own ChurchCRM day to day. The overseeing body does not run those churches; it supports them, and it needs honest numbers from all of them: how many members, how attendance is trending, what giving looks like across the whole family.

Issue #3425 sketches the shape: an installation declares itself stand-alone, a parish, or a diocese; a Church Divisions section lists the churches, each with its name, type, address, phone and clergy; a person can have a primary church and a secondary one; reports can be run per church or across all of them.

The requests behind it add two needs worth naming plainly:

- **Money stays local, visibility goes up.** In #1993, each church records its own tithes and offerings and sees only its own; headquarters alone sees the movement of all its churches in one place.
- **People move between churches.** Families relocate, students attend near school, a member serves at a mission church on Sundays. In #3383 the ask was for headquarters to pull a person's or family's record across locations instead of re-typing it.

## What people need to see and do

### A campus pastor or campus administrator (Shape 1)

- See her own campus's people, groups, events and giving without wading through every other campus.
- Check people in, plan events and record deposits for her campus.
- Trust that a family who shows up at her campus is the same family in the system, not a duplicate.

### Central staff of a multi-campus church (Shape 1)

- See the whole church in one membership list and one set of reports.
- Move a family's home campus when they move, without losing their history.
- Report per campus for campus budgets and church-wide for the annual report, from the same records.

### A local church secretary inside a diocese (Shape 2)

- Run her church exactly as she does today: her people, her giving, her events. Nothing about the diocese should make her daily work harder.
- See only her own church's people and money. Another parish's records are not hers to browse.
- Know that the numbers her diocese office sees are the numbers she entered, with no second reporting chore at month end.

### A diocese or parish office (Shape 2)

- Keep a simple directory of its churches: name, type, address, phone, and who leads each one.
- See combined and per-church reports: membership, attendance and giving across the whole family, and for any one church.
- Find a person or family who has moved from one of its churches to another, and hand the record over cleanly instead of starting a new one.
- Never reach into a local church's records and change them. Oversight is seeing, not editing.

### A person or family in either shape

- Belong to one home church or campus, and be welcomed at a second one without being entered twice.
- Give at either place and have it count as their giving.
- Move home, and have their record move with them.

## What stays separate, what is shared

| | One church, several campuses | Parish or diocese over several churches |
| --- | --- | --- |
| People and families | Shared. One record, one home campus. | Belong to their local church. Visible above only as reports and totals, unless a move is in progress. |
| Giving and money | Recorded per campus, books are church-wide. | Each church's money is its own. The office sees totals and trends, not another church's ledger. |
| Events and groups | Per campus, with church-wide events shared. | Each church's own. No shared calendar by default. |
| Reports | Per campus and rolled up, same data. | Per church and rolled up across the family. |
| Staff access | Campus staff scoped to their campus; central staff see all. | Local staff see only their church. Office staff see reports across churches, and edit none of them. |
| Settings and setup | One church, one setup. | Each church keeps its own setup. The office does not configure local churches. |

The stand-alone church, which is most ChurchCRM churches, sees none of this. Turning the feature on is a choice made by churches that need it; a single-site church's screens, reports and daily work stay exactly as they are.

## What success looks like

- A two-campus church closes its second install. One membership list, one upgrade, giving reported per campus on Sunday and church-wide at year end.
- A diocese office opens one screen and sees every parish's membership and giving for the quarter, without asking twenty secretaries for spreadsheets.
- A family moves across town, or across the diocese, and their record follows them. No duplicate, no lost giving history.
- A church that will never have a second location notices nothing changed.

## Open questions for a maintainer decision

1. **One feature or two?** Do campuses and oversight churches share one "place" concept in the product, or are they separate features that happen to look alike? RFC 0020 assumed campuses; #3425 assumed divisions. The answer decides whether this RFC extends 0020 or stands beside it.
2. **How deep does oversight go?** Does the diocese office see only totals and trends per church, or named people and families when there is a reason (a move, a shared event)? #1993 asked for giving visibility at headquarters; #3383 asked for person-level lookup. The line between the two is a trust decision, not a technical one.
3. **One install, or installs that talk to each other?** #3425 assumes several churches inside one ChurchCRM. #3383 asked for separate installs a headquarters can query. These are very different promises. Which one are we making, if either?
4. **What is a "church" in the system?** A campus, a mission, a parish and a preaching point are not the same thing, and churches name them differently. What types do we offer, and can a church name its own?
5. **Who belongs where?** #3425 gives a person a primary and a secondary church. Is two the right number? Can a family belong to one church while a member belongs to another?
6. **What happens on a move?** When a family moves from one church to another, what travels with them: giving history, group memberships, notes, attendance? Who approves the handover, the sending church, the receiving church, or the office?
7. **Money boundaries.** Can giving ever be recorded for another church (a member gives to the mission church through her home parish)? Can the office record anything at all, or is it strictly read-only?
8. **How does a church join or leave?** A parish joins a diocese, a campus becomes its own church, a church closes. What happens to its records in each case, and who can still see them afterwards?
9. **Is this worth building now?** Demand is real but scattered: the requests span 2017 to today, in two shapes, and #8694's demand gauge drew modest numbers. Does the maintainer take this on, take on only the campus shape (RFC 0020) and defer oversight, or keep collecting demand?

## What we want to hear

- If you run more than one campus: does RFC 0020 cover you, or is something in this document closer to your life?
- If you are part of a parish, diocese, district or church network: who needs to see what, and what must they never see?
- If your church moved from paper, spreadsheets or another system because of this problem: what did you do instead?
- If you are a single-site church: is there anything here that would get in your way?

Feedback on these questions shapes whether this moves from a statement of the problem to a design.

---

*Draft prepared Dec 20, 2026 at the maintainer's direction. Not yet posted. Sources: issue #3425 and the requests it collects (#1993, #2335, #2971, #3383), issue #8694, Discussions #11660, #6681 and #7976, and RFC 0020 (docs/decisions/0020-multi-campus.md).*
