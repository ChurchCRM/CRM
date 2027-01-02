# RFC: Messaging people by SMS, WhatsApp and other channels

> **BLUF**
> Staff write one message in ChurchCRM, pick who gets it and pick a channel. Core chooses the people, skips anyone who opted out, queues the message and keeps the record. A **provider plugin** only delivers it. No provider ships with ChurchCRM: a church installs the one that fits its country from the approved plugin list, and a church with none sees no send pages. SMS and WhatsApp use the mobile number already on the person. Networks that need a username, such as Telegram, MAX and VK, use a new generic custom field type, so core code names no network.

**Status:** Proposed. Direction set by the maintainer on 2027-01-01 (see Decisions); open for community feedback; no release commitment  
**Discussion:** [#10716](https://github.com/ChurchCRM/CRM/discussions/10716)  
**Audience:** Workflow feature — community feedback via its Feature Proposal discussion.  
**Date:** 2026-11-05, rewritten 2027-01-01  
**Owner:** @dawoudio  
**Proposal issue:** [#11164](https://github.com/ChurchCRM/CRM/issues/11164) (master tracking issue) · **Related:** [#14750](https://github.com/ChurchCRM/CRM/issues/14750), [#8693](https://github.com/ChurchCRM/CRM/issues/8693), [#11837](https://github.com/ChurchCRM/CRM/issues/11837), [#14987](https://github.com/ChurchCRM/CRM/issues/14987), [#8727](https://github.com/ChurchCRM/CRM/issues/8727), [#2544](https://github.com/ChurchCRM/CRM/issues/2544), [#2545](https://github.com/ChurchCRM/CRM/issues/2545) · **Shape shared with:** [RFC 0008](0008-email-newsletters.md), [RFC 0005](0005-online-payments.md) §2.4  
**Numbering:** `0009` is provisional. A maintainer assigns the final number on merge.

## Why

The right channel depends on where the church is. Most US churches text. Others told us WhatsApp, Telegram, VK, MAX or a local SMS company is how members are reached. Building each one into core gives every church fields and settings that most never use.

| Asked for | By | Address it needs |
|---|---|---|
| Write a text and send it to a group | [#10716](https://github.com/ChurchCRM/CRM/discussions/10716), [#9638](https://github.com/ChurchCRM/CRM/issues/9638) | Mobile number |
| Text a classification | [#2544](https://github.com/ChurchCRM/CRM/issues/2544) | Mobile number |
| Thank a donor when a deposit closes | [#2545](https://github.com/ChurchCRM/CRM/issues/2545) | Mobile number |
| WhatsApp greetings and group messages | [#8693](https://github.com/ChurchCRM/CRM/issues/8693), [#7640](https://github.com/ChurchCRM/CRM/discussions/7640), [#7247](https://github.com/ChurchCRM/CRM/discussions/7247) | Mobile number |
| SMS in the Philippines (PhilSMS) | [#11837](https://github.com/ChurchCRM/CRM/issues/11837) | Mobile number |
| Telegram, MAX and VK contacts, then sending | [#14750](https://github.com/ChurchCRM/CRM/issues/14750) | Username or link |
| Signal | [#10716](https://github.com/ChurchCRM/CRM/discussions/10716) | A Signal group, not a person |

## What ChurchCRM does today

- **Phone numbers.** A person has home, work and mobile numbers. A family has one home number. They are stored as typed, often with no country code.
- **Group Text** opens the staff member's own phone app or copies the numbers. ChurchCRM sends nothing and keeps no record.
- **Vonage** ships in core and sends only kiosk check-in alerts. Those alerts do not check Do Not SMS. Its library is in core's `composer.json`.
- **Wrong country.** Vonage reads any 10-digit number as North American (#14987).
- **Community plugins.** WhatsApp (GoWA) and Telegram are on the approved list, and PhilSMS is in review. Each one brings its own sending, with no shared opt-out or history.

## Decisions (maintainer, 2027-01-01)

| # | Decision |
|---|---|
| D1 | **Core composes, a plugin delivers.** Core owns recipients, opt-outs, the queue and the log. |
| D2 | **No provider ships in core.** Vonage moves to the approved plugin list. Twilio is not bundled. |
| D3 | **No network names in core.** Usernames live in a generic custom field type, **Messaging account**. |
| D4 | **Staff pick one channel per message.** The send page shows who it can reach and who is skipped. |
| D5 | **One opt-out covers every messaging channel.** Do Not SMS becomes **Do Not Message**. Do Not Email stays separate. |
| D6 | **Opt-in is a church setting, off by default.** A provider can require it for its own channel. |
| D7 | **The contract must fit every channel in the table above**, except Signal groups. Demand sets the build order. |

D2 and D7 replace the "Vonage and Twilio in core, WhatsApp later" part of the [design recommendation on #11164](https://github.com/ChurchCRM/CRM/issues/11164). The rest of that recommendation is carried into this RFC.

## What people see

**A church with no provider.** Nothing new. Group Text keeps opening the phone app or copying numbers.

**A church that installs a provider.**
1. An admin installs the plugin from the approved list, enters the account details and runs **Test**.
2. **Send message** appears on groups, Sunday School classes and the cart, for staff with the new permission.
3. Staff choose the people, the channel if there is more than one, and write the text.
4. The page shows who will get it, who is skipped and why, and how many message parts it uses.
5. The message is queued and sent. It shows on each person's timeline with its result.

**A church that only wants to record accounts.** An admin adds a custom field of type **Messaging account**, types a name ("Telegram") and, if wanted, a link pattern (`https://t.me/{value}`). Staff fill it in on the person or family, and the page shows a link. No plugin is needed.

## Addresses

A channel declares one of two address types. Core finds the address; the plugin never searches people.

**Mobile number** (SMS, WhatsApp)
- Core reads the person's mobile number only. Home and work numbers are not used.
- A family means the head of household and spouse, each with their own mobile number and opt-out. The family home number is not used.
- Core turns the number into international form. A number with `+` keeps its country code. Any other number uses the church's country and the dialing data from #8727.
- A number that cannot be resolved is skipped and shown as **invalid number**. Core never guesses a country.

**Messaging account** (Telegram, MAX, VK and similar)
- The plugin's settings say which Messaging account field it uses.
- The value is a username or an `https` link. It is checked on save and escaped on output. Link patterns must start with `https://`.
- Field security applies. Staff who may not see the field can send to the person but do not see the account.
- Merges, CSV import and CSV export already work with custom fields. M1 covers the new type in each.

**When a username is not enough.** A Telegram bot cannot start a private chat. The person has to message the bot first, and the bot then uses a chat id, not the username. VK has a similar rule. The plugin keeps that id in its own table and reports **not linked yet** for everyone else, so staff see it before sending. ChurchCRM has no webhooks, so the plugin polls on the timer jobs.

## The provider contract

Names are illustrative; the architecture doc fixes them.

| Part | What it says |
|---|---|
| Channel | Id, label, icon, and address type: mobile number or messaging account |
| Capabilities | Maximum length, whether it counts SMS parts, whether it needs pre-approved templates, whether it requires opt-in, whether it can report price |
| Can reach | Given addresses, which are not linked yet |
| Send | One address and one text in; one result out |
| Result | Accepted, failed (retry), failed (permanent), invalid address, opted out, or not linked |
| Test | Checks the account details without sending a message |

- **Registration** uses the RFC 0005 §2.4 shape: the registry accepts a provider only from a loaded plugin that is approved with the permission tag. The `sms.send` tag becomes `messaging.send`, and `sms.send` still works for plugins already approved.
- **What a plugin is given:** the address and the text. No name, person id or other profile data. Plugins run inside ChurchCRM, so this is a rule checked at review, not a sandbox.
- **Templates.** WhatsApp's official service allows a church-started message only from a template approved in advance. For such a channel the send page offers the plugin's templates instead of a free text box.
- **Existing plugins.** PhilSMS, WhatsApp (GoWA) and Telegram authors are invited to adopt the contract. Their plugins keep working as they do now until then. GoWA uses an unofficial WhatsApp connection that can get a number blocked, and its listing says so.

## Opt-out, opt-in and privacy

1. **Do Not Message** blocks every channel, kiosk alerts included. The upgrade renames the property only if it still has its default name, and keeps every person already marked.
2. **Sending is off** until the Do Not Message property is set.
3. **A provider's opt-out comes back.** When a provider reports that someone replied STOP, core marks the person Do Not Message and records the source.
4. **Opt-in mode** sends only to people marked as having agreed. The preview shows everyone else as **has not agreed**.
5. **Every change is recorded:** who or what changed it, and when.
6. **New permission** `messaging.send`, separate from email because messages cost money. `communication.log.read` controls who reads other people's history.
7. **Setup help** tells the church to check its own rules: US carrier registration (10DLC), and a data agreement with the provider in the UK and EU.

## Limits and cost

- 500 recipients per message, the same as email.
- SMS shows parts × recipients before sending. Non-Latin text uses more parts.
- A price shows only when the provider reports one.
- Each phone number or account gets a message once, even when two people share it.

## Moving Vonage out of core

Churches with Vonage set up must not lose kiosk texts.

1. Vonage is published on the approved list with the same plugin id, so its saved settings still apply.
2. In the release that removes it, the upgrade installs the listed version when Vonage is active.
3. If that install fails, for example with no internet access, the upgrade still finishes. An admin notice says texting is off and links to the plugin page.
4. Core drops the `vonage/client` library and every direct call to the plugin. The kiosk uses the messaging capability.

Vonage stays bundled until steps 1 to 3 are tested on an upgrade.

## Build order

One issue per row, filed after this RFC is accepted.

| # | Work | Needs |
|---|---|---|
| M1 | **Messaging account** custom field type: name, link pattern, display, merge, CSV. Delivers the contact half of #14750 | – |
| M2 | Core phone numbers in international form, building on #14987 and #8727 | – |
| M3 | Provider contract and registry. Vonage uses it. Kiosk alerts respect Do Not Message | M2 |
| M4 | Queue, log and timeline. Provider opt-outs come back | M3 |
| M5 | Send page: recipients, preview, skip reasons, channel choice, opt-in mode | M4 |
| M6 | Move Vonage to the approved list | M3 |
| M7 | WhatsApp provider on the official service, with templates | M5 |
| M8 | Telegram provider, the first to use a messaging account | M1, M5 |
| M9 | Classifications as recipients (#2544), for text and email | M5 |
| M10 | Donor thank-you when a deposit closes (#2545), off by default, no amount in the default text | M4 |

PhilSMS can adopt the contract any time after M3, and MAX and VK after M8. Community authors own those plugins. The contract is called stable once one SMS, one WhatsApp and one messaging-account provider work on it.

## Out of scope

- Reading replies, keyword sign-up (#2547) and webhooks. Webhooks need their own RFC (RFC 0008 §9).
- Sending to a Signal, WhatsApp or Telegram **group chat**. It has no per-person opt-out or record.
- Verification codes by text (#2546), until Member Portal verification settles.
- A preferred channel per person, or automatic fallback between channels.
- Campaigns and newsletters, which are RFC 0008.
- Encrypting provider passwords, which needs the key-safety RFC (RFC 0008 §9).

## Open questions

| # | Question | Proposed answer |
|---|---|---|
| Q1 | May a Messaging account field sit on a family as well as a person? | Yes for recording and links. Sending uses the person's field only. |
| Q2 | Should the existing Facebook, Twitter and LinkedIn person fields become Messaging account fields? | Not in this work. Decide after M1 is in use. |
| Q3 | Who maintains the Vonage plugin once it leaves core? | The ChurchCRM project, in its own repository. |
| Q4 | Do members set Do Not Message themselves in the Member Portal? | Yes, as a follow-up to M5. |
| Q5 | Which phone library resolves numbers: our country data, or `giggsey/libphonenumber-for-php`? | Decide in M2. The library is more accurate and adds size to every install. |

## Feedback wanted

Comment on [#10716](https://github.com/ChurchCRM/CRM/discussions/10716):

1. Which country are you in, and which channel do members answer?
2. Which provider would you pay for or host?
3. Do you need people to agree before you message them?
