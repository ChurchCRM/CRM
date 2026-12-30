# RFC: Members' own AI assistants in the Member Portal (MCP and sign-in for assistants)

> **BLUF**
> A member can connect their own AI assistant to the church's Member Portal. The assistant can then read and do what that member may read and do, and nothing more. The member signs in to the portal as usual and approves the connection on a consent page. That page shows, per area, what the assistant may read and what it may change. The member can see every connected assistant and disconnect any of them with one click. Typical uses: an assistant reminds a volunteer before they serve and accepts or declines for them, a team leader's assistant finds open positions and asks volunteers to fill them, and an assistant looks up another member's phone number. This RFC builds on [RFC 0023](0023-mcp-server.md): the same MCP code in core, with tools that dispatch in-process to the existing routes. Because members have no API keys, it also designs the OAuth 2.1 sign-in that RFC 0023 left to a later RFC (row I of the [design comment on #12694](https://github.com/ChurchCRM/CRM/issues/12694#issuecomment-7960869845)). Member data goes to each member's AI provider, so the church switch for the whole feature is off by default. Other members can be found exactly as on the directory page: the directory's own setting, each member's listing choice and hidden fields decide who and what shows. The church sets how many directory lookups each member's assistants may make: 3 a day by default, and 0 turns lookups off. Both settings live on the existing Member Portal admin page.

**Status:** Proposed; no release commitment.  
**Proposal issue:** [#14882](https://github.com/ChurchCRM/CRM/issues/14882)  
**Audience:** Technical, with a church-facing Feature Proposal for the member experience  
**Date:** 2026-12-30  
**Owner:** @cwhorton  
**Numbering:** `0028` is provisional; master's highest is 0027. A maintainer assigns the final number on merge.  
**Depends on:** [RFC 0023](0023-mcp-server.md) (the MCP endpoint and its in-process dispatch), [member sign-in design](../design/member-sign-in.md) (portal principals, session version, the member rule)  
**Related:** [#12694](https://github.com/ChurchCRM/CRM/issues/12694), [RFC 0024](0024-member-mobile-app.md) (notices), [RFC 0002](0002-rbac-redesign.md), [#14881](https://github.com/ChurchCRM/CRM/issues/14881) (church announcements), [#3898](https://github.com/ChurchCRM/CRM/issues/3898), [#14880](https://github.com/ChurchCRM/CRM/issues/14880), [#9019](https://github.com/ChurchCRM/CRM/issues/9019) (OIDC sign-in)

## Questions for the maintainer

1. **Is this the OAuth RFC (RFC 0023's row I)?** This RFC proposes yes (§3). ChurchCRM becomes an OAuth 2.1 authorization server for MCP clients. The portal is its first user, and staff tokens for `/api/mcp` reuse it in a later phase. The alternative is a separate OAuth RFC that this one depends on.
2. **Two endpoints or one?** This RFC gives members their own MCP resource (`/api/portal/mcp`), apart from RFC 0023's staff resource (`/api/mcp`). Each token is bound to one of them. The portal keeps its rule that it acts only for its own person (§3.5).
3. **The directory.** An assistant finds other members exactly as the directory page does. When a church already shows the directory in the portal, a member who hasn't hidden their details has implicitly agreed to be found by other members, so there is no separate switch or opt-out for assistants. The church sets one allowance: directory lookups per member per day, 3 by default, 0 for none. Each lookup returns at most 3 people (§6).
4. **Writes that affect other people.** Every action that affects another person, such as assigning someone or proposing a substitute, is confirmed by the member on a portal page, every time. An answer given inside the assistant (MCP elicitation) doesn't count, because the assistant itself can give it (§7).

## 1. Why

- Members already plan their week with personal assistants. They ask "when am I serving next?", "who can cover me on the 14th?" or "what's Maria's number?". Today the assistant can't answer, or the member copies data out of the portal by hand.
- Without a first-party way, people will paste screenshots or let a browser agent click through the portal. Neither is audited, limited or revocable, and neither follows the directory choices members made.
- The portal already decides what each member may see and do: portal capabilities, team scopes, directory listing and hidden fields. An assistant should get exactly that and nothing more, and the member and the church should be able to see and stop it.

## 2. The three uses, end to end

Routes on master at 5e5b248b8e. "Portal session" means `PortalSessionMiddleware` (blocks, session version, idle time, member rule) followed by `RequirePortalCapability`.

### 2.1 A volunteer's schedule, and answering a request

| Step | Route today | Guarded by |
|---|---|---|
| My upcoming assignments (pending, accepted) | `GET /api/ministries/me/assignments` | `VolunteerPortalMemberMiddleware` → portal session, `portal.volunteer.use`; the person is the session, and no route takes a `personId` |
| Accept or decline, with a comment | `POST /api/ministries/me/assignments/{id}/respond` | same, plus `VolunteerAssignmentService` checks the assignment is the caller's |
| Who could cover me / propose a substitute | `GET …/assignments/{id}/substitutes`, `POST …/propose-substitute`, `POST /api/ministries/me/swaps/{id}/withdraw` | same, plus `volunteer.team.substitutes` where a team lets members pick substitutes |
| Open slots I could fill, and sign up | `GET /api/ministries/me/opportunities`, `GET …/help-wanted`, `POST /api/ministries/me/signup`, `POST …/help-wanted/{ministryId}` | same |
| The reminder itself | Email: `VolunteerNotificationService` sends a reminder `iVolunteerReminderLeadHours` (48 by default) before an occurrence, when the timer job runs | server-side; no member involvement |

**Missing:** a way for anything but a browser session to act as a portal principal, an assistant-facing tool list, and (for reminders) anything that wakes the assistant (§4).

### 2.2 A team leader sees gaps and asks or assigns volunteers

| Step | Route today | Guarded by |
|---|---|---|
| Teams I lead | `/portal/teams` (server-rendered, `PortalTeams::listForTeamIds()`) | `volunteer.team.manage` |
| Gaps across my teams | `GET /api/ministries/gaps` | `VolunteerPortalMemberMiddleware` lets a portal session through when it holds `volunteer.team.manage` or `volunteer.team.substitutes`; `VolunteerCoordinatorRoleAuthMiddleware` then sees a `PortalMemberUser`, and the service scopes the gaps to the person's teams |
| One date's staffing, and who is eligible | `GET /api/ministries/occurrences/{id}/staffing`, `GET …/eligible` | same, plus `VolunteerOccurrenceMiddleware` (per-record scope) |
| Ask a volunteer (assign, which emails them) | `POST /api/ministries/occurrences/{id}/assignments` | same; the eligibility rules I1–I5 are in `VolunteerAssignmentService` |
| Remind again, or cancel | `POST /api/ministries/assignments/{id}/notify`, `POST …/status` | same, plus `VolunteerAssignmentMiddleware` |
| Swap queue | `GET /api/ministries/swaps`, `POST /api/ministries/swaps/{id}/approve` or `/reject` | same, plus `VolunteerSwapMiddleware` |

**Missing:** a list endpoint for "teams I lead" (the index page is server-rendered; `GET /api/ministries/me/permissions` returns the scopes, so a tool can build it from that), and the confirmation step in §7. A free-text message to a whole team doesn't exist in the portal, and this RFC doesn't add one.

### 2.3 Another member's phone number

| Step | Route today | Guarded by |
|---|---|---|
| Find a person or family by name | `GET /api/portal/directory?q=` (`PortalDirectoryService::find()`) | portal session, `portal.directory.view`, the directory switch `bPortalShowDirectory`, the viewer's classification; in search-only mode at least 2 characters and at most 20 entries |
| Which fields show, and for whom | `aPortalDirectory` (the church's field choices) and `DirectoryListingService` (each member's listing choice and hidden fields, #13979/#13980) | applied inside the service, the same for every caller |

**Missing:** a limit on how much of the directory an assistant can read (§6), and any record of who looked up whom.

## 3. Connecting: sign-in, consent and tokens

### 3.1 Why OAuth, and why in this RFC

- Members have no API key, and RFC 0023's keys belong to staff logins. A key pasted into an assistant would be a long-lived secret with no scope, no expiry and no consent page.
- Hosted assistants connect to a remote MCP server through OAuth. The MCP specification (2026-07-28) bases authorization on OAuth 2.1. A server that offers it must publish Protected Resource Metadata (RFC 9728) and validate the token's audience (RFC 8707); clients must use PKCE. §9 shows which sign-in each assistant accepts.
- A member's own assistant is exactly the hosted-assistant case that RFC 0023 left to its own OAuth RFC. Designing the authorization server here, with members as the first user, gives one consent model, one connected-assistants list and one revocation path. Staff tokens for `/api/mcp` reuse it later (phase P9). Federation with an outside identity provider ([#9019](https://github.com/ChurchCRM/CRM/issues/9019)) can sit in front of the sign-in step later. It doesn't replace the authorization server, because the scopes are ChurchCRM's.

### 3.2 The flow

1. The member adds the church's portal MCP address (`https://<church>/api/portal/mcp`) in their assistant.
2. The assistant calls it without a token and gets `401` with a `WWW-Authenticate` header that points to the Protected Resource Metadata (RFC 9728) at `/.well-known/oauth-protected-resource/api/portal/mcp`. That document names ChurchCRM itself as the authorization server.
3. The assistant reads the authorization server metadata (RFC 8414) and identifies itself in one of three ways:
   - a **Client ID Metadata Document**, an HTTPS URL the client controls. The current spec says clients SHOULD use this, and Claude and ChatGPT support it.
   - **Dynamic Client Registration** (RFC 7591). The spec now marks it MAY and deprecated, but the Gemini app, Perplexity and Copilot Studio still register this way.
   - a **client ID and secret an administrator creates by hand** in the AI assistants card (§5.4). Gemini Enterprise, Microsoft 365 Copilot and Grok Bot need this.

   The metadata advertises `none` among the token endpoint's auth methods, so public clients using a metadata document can connect.
4. The assistant opens `/portal/connect/authorize` in the member's browser, with PKCE (S256) and the `resource` parameter (RFC 8707) set to the portal MCP address.
5. The member signs in the way the church allows (email code, passkey, remembered device). Login as Person sessions are refused here (§5.3).
6. The consent page (§3.3) shows what the assistant asks for. The member adjusts it and approves.
7. ChurchCRM redirects back with a one-time code. The assistant exchanges it for an access token (15 minutes) and a refresh token that rotates on each use.

Tokens are bound to the portal MCP resource (audience) and to one grant row. The server never accepts a token issued for another resource, and it never passes a token on to anything else.

### 3.3 The consent page

- **Who is asking.** The client's name, logo and redirect host, labeled "not verified by your church" unless an administrator has approved that client (§5.4).
- **What it may do,** one row per area, with **Read** and **Change** as separate switches. An area the member can't use in the portal isn't shown. An area the church hasn't allowed for assistants is shown greyed out with "Not offered by your church".

| Area | Read | Change |
|---|---|---|
| My profile and household | own profile, own family's members and contact details, as the Profile and Family pages show them | (P8 at the earliest) |
| Church calendar | the calendars the church shares in the portal | — |
| My serving | own assignments, opportunities, help-wanted | accept, decline, propose a substitute, withdraw a swap, sign up, offer to help |
| Teams I lead | gaps, staffing, eligible people, swap queue for the member's own teams | assign, remind again, cancel an assignment, approve or reject a swap |
| Church directory | find one person or family by name (§6) | — |
| Announcements | announcements meant for the member ([#14881](https://github.com/ChurchCRM/CRM/issues/14881)) | — |

- **How long:** 30 days, 90 days (default) or 1 year. The grant also lapses after 30 days without use.
- **Approve** and **Cancel**. Approving writes a grant row. Nothing else changes.

### 3.4 Protocol version

- The endpoint speaks MCP 2026-07-28: no sessions, no `initialize`, and `server/discover` instead. That suits PHP on shared hosting, because every request stands alone.
- It also answers 2025-11-25 clients (with `initialize`), because some hosts, Alexa+ among them, are still on that version.
- The official PHP SDK lists both versions but is pre-1.0 and calls itself experimental. RFC 0023's spike decides between it and a small handler of our own.

### 3.5 Where tokens are checked

- A new middleware for `/api/portal/mcp` resolves the access token to its grant and builds a portal principal of a new kind, `AGENT`, for the grant's person. It then runs the same checks `PortalSessionMiddleware` runs on a request: the sign-in blocks, the member rule (§4 of the member sign-in design, which covers a deactivated family), member sign-in being on, and the person's session version. It records last-used, as `PortalSessionMiddleware` records activity.
- Each tool dispatches in-process to the route it wraps, as RFC 0023 proposes for staff. Permission checks then run in the same middleware and services as for the browser.
- `RequirePortalCapability` gets one extra rule: for an `AGENT` principal, the capability must also be inside the grant's scopes. The effective permission is always the **intersection** of what the member holds at that moment and what they granted. It is worked out again on every call.
- `PortalSessionMiddleware` keeps refusing API keys. The agent token is not an API key: it names one person, a set of scopes and one audience. The routes an agent can't reach (§5.3) refuse an `AGENT` principal outright.

### 3.6 Data

- `portal_agent_client`: client id, kind (metadata document URL or registered), name, logo URL, redirect URIs, approved-by-admin flag, created.
- `portal_agent_grant`: id, person, client, scopes (read and write per area), created, expires, last used, the person's session version at grant time, revoked at, revoked by (member, admin or system) and reason.
- Authorization codes and refresh tokens are stored hashed, single-use, and bound to grant and client. Access tokens are opaque and checked against a hashed lookup, so revoking takes effect on the next call, with no signed tokens to wait out.

## 4. Reminders: who wakes whom

**In the core protocol the server only answers.** In MCP 2026-07-28:
- change notifications arrive only on a stream the client opened (`subscriptions/listen`);
- elicitation happens only inside a client's request;
- sampling is deprecated.

None of these reaches an assistant that isn't connected. So with core MCP alone, "remind me before I serve" is the assistant's job. It runs its own scheduled task (a daily check, or a reminder it set when it last looked) and calls `my_upcoming_assignments`. The tool returns:
- the start time in the church's time zone and in UTC;
- the position and the place;
- whether the assignment is still pending.

That is enough for the assistant to set its own reminder. Proactive assistants such as Claude Duet and ChatGPT's dots already run their own schedules.

**The Events extension can wake an assistant.**
- The [MCP Events extension](https://modelcontextprotocol.io/extensions/events/overview.md) (SEP-3415: the SEP is Final, the extension is Beta, and it needs 2026-07-28) lets a client subscribe to named events with arguments.
- The server delivers by poll, by stream, or by **webhook**: it POSTs a signed event (Standard Webhooks HMAC) to an HTTPS callback the client registered. The subscription has a renewable time-to-live, and the server checks authorization again at delivery.
- [ChatGPT supports it](https://developers.openai.com/plugins/build/mcp-events.md), by webhook only, for cloud tasks and dots. That page describes servers connected through a plugin. Whether a member's self-added server can subscribe is not confirmed.
- [Claude's client matrix](https://modelcontextprotocol.io/extensions/client-matrix.md) shows no Events support on Claude web or desktop.

**This RFC's position:**
- The core phases (P1a–P8) don't depend on Events.
- A later phase (P10) adds two events: `assignment.requested` (someone asked you to serve) and `assignment.reminder_due` (fired by the same timer job and lead time as the reminder email).
- Each delivery carries only the event type, the assignment id and the time. The assistant then calls a tool to read the details, so nothing is sent to a callback that the token-checked tools wouldn't return.
- Webhook delivery means the church server makes outbound HTTPS calls to vendor callback URLs. It does so only to URLs that pass the extension's verification step, with the SSRF checks the extension describes. Each subscription belongs to one grant, and revoking the grant ends it.

**The church's own reminders don't depend on assistants.** The email reminder (`iVolunteerReminderLeadHours`) keeps running, and RFC 0024's personal push notices cover the phone app.
- **A cheap extra that needs no assistant:** [#14880](https://github.com/ChurchCRM/CRM/issues/14880) adds a member's own serving dates to their portal calendar subscription feed, as an opt-in choice, with an alarm. Any calendar app that keeps alarms then reminds them.

## 5. Limits

### 5.1 Never more than the member has now

- Every call reloads the person, rechecks the blocks, the member rule and the session version, and intersects the grant's scopes with the member's live capabilities and team scopes.
- If a member stops leading a team, the team tools return nothing for that team on the next call. If they lose `portal.volunteer.use`, the serving tools fail with the same answer the portal gives.

### 5.2 Account changes

| Event | Effect on assistant grants |
|---|---|
| The member's capabilities or team scopes change | Next call uses the new set. The grant isn't touched. |
| Classification or family change makes the member rule fail (for example, marked inactive) | Every call is refused while it fails. The grant stays, so a data-entry mistake that is fixed doesn't force reconnecting. The expiry still runs. |
| An administrator blocks the person's sign-in, or member sign-in is turned off | All grants revoked (`revoked by: admin` or `system`). |
| **Sign out everywhere** in the portal | All grants revoked. It is the "I've lost control" button, so it covers assistants too. |
| The person is deleted, or merged into another person | Grants deleted with the person. A merge keeps none of the merged person's grants. |

### 5.3 What stays in the browser

Not reachable with an assistant token, at any scope:

- Sign-in settings, passkeys, remembered devices, the connected-assistants list itself, and email address changes. These are the controls that would let an assistant keep or widen its own access.
- **Login as Person.** A Login as Person session can't approve a grant, and an `AGENT` principal can't start one.
- **Giving:** statements, pledges, payment methods and household giving grants. Giving is the most sensitive data the portal holds, and the [RFC 0023 design comment](https://github.com/ChurchCRM/CRM/issues/12694#issuecomment-7960869845) already keeps giving reads out of RFC 0023's v1.
  - A later read-only giving area would be a separate Read switch on the consent page, never on by default. It would show only what My Giving shows the member: their own gifts and pledges, plus the household's when the member holds the household giving grant.
  - It would need its own church switch, the data-sharing notice saying that giving amounts go to the AI provider, and an audit entry for each read. Making a payment or changing a pledge would stay in the browser either way.
- Uploading photos, and any page a plugin adds to the portal, until the plugin declares assistant scopes itself.

### 5.4 The church's controls

Everything goes on the existing **Member Portal** admin page (`/admin/member-portal`), and no new page or menu entry is added. The page's tabs on master are Statistics, Sign-in, Members, Permissions, Audit, Themes, Calendars and Directory.

- **Sign-in tab, a new card "AI assistants"**, after "Codes, sessions and devices". Connecting an assistant is a way of signing in, like passkeys and remembered devices, so it sits with them. It has these settings, which save as they change, like the rest of the tab:
  - **Let members connect AI assistants** (`bPortalAgentsEnabled`): off by default. Off means the metadata and MCP endpoints answer `404` and no grant works.
  - **Directory lookups per member per day** (`iPortalAgentDirectoryLookups`): 3 by default. 0 turns directory lookups off for assistants. The directory page itself is unaffected.
  - **Areas assistants may be offered** (per area, read and change separately). The directory isn't on this list: the lookup allowance decides it.
  - **Only approved assistants:** off by default. When on, only the clients in the list below can be connected.
  - **Approved assistants and client IDs:** one small table. An administrator can approve a client that has already connected, by name and redirect host. They can also create a client ID and secret by hand for assistants that need one (§3.2); the secret is shown once.
  - The data-sharing notice (§8).
- **Directory tab:** one line under the directory settings pointing to the lookup allowance on the Sign-in tab. No second copy of the setting.
- **Members tab:** a new list, **Connected AI assistants**, beside the tab's existing lists. Each row shows the member, the assistant, its scopes, when it was created, its last use and its expiry, with a **Disconnect** button. It uses the same list mechanism as the tab's other lists (`/admin/api/member-portal/lists/{list}`).
- **Audit tab:** assistant tool calls and directory lookups (§6) join the existing audit, with a filter for them.
- **The member's own list** stays on their Sign-in and devices page (`/portal/devices`), next to remembered devices and passkeys (§3.3, §5.2).

## 6. Privacy and the directory

- **Where data goes.** Whatever a tool returns goes to the member's AI provider, under that member's account with the provider. ChurchCRM sends nothing anywhere itself, but the member's assistant does. For the member's own data, that is the member's choice. Another member's phone number reaches a provider that member didn't choose.
- **Who can be found.** Exactly who the directory page shows that member, with exactly the fields it shows: the directory's own on/off setting, the church's field choices, each member's listing choice and hidden fields (#13979/#13980). When a church already shows the directory in the portal, a member who hasn't hidden their details has implicitly agreed to be found by other members, and an assistant acting for one of those members is one more way of looking. So there is no separate assistant switch and no separate opt-out.
- **The member's own choice.** The Directory row on the consent page (§3.3) is the member deciding whether their own assistant may look people up at all.
- **The church's one setting: a lookup allowance.**
  - **Directory lookups per member per day**, 3 by default. 0 turns directory lookups off for assistants.
  - The count is per member, across all their connected assistants, so connecting a second assistant doesn't add lookups.
  - "A day" is the church's calendar day, midnight to midnight in the church's time zone, counted from the lookup record below. A fixed reset time is easier to explain to a member than a rolling 24 hours, and it matches how the church's other dates work.
  - Every `directory_lookup` call counts, including one that finds nobody, so guessing names costs the same as finding them.
  - When none are left, the tool returns a normal result, not an error the assistant would retry: "This member's assistant has used today's N directory lookups. More are available tomorrow, <date>, after midnight church time. The member can still look people up in the portal's directory."
- **No bulk reading:**
  - `directory_lookup` takes a name and returns at most 3 people. It has no "list all", no letter browsing and no photos.
  - Results carry only the fields the directory page shows that viewer, after hidden fields and listing choices.
- **What is recorded:**
  - Every tool call: grant, person, client, tool, outcome, number of records returned, and time. Retention follows `SignInAuditRetention`.
  - For directory lookups, the ids of the people returned too, so a church can answer "who looked me up?" if a member complains. Members see their own assistant's activity on the connected-assistants list. Admins see all of it.
  - Not recorded: tool arguments beyond ids and the search text, and response bodies.
- **Special-category data.** In some places, membership of a church can be religious data. Sending it to an AI vendor is the church's decision to make under its own law. The docs say this plainly. This is a design flag, not legal advice.

## 7. Untrusted text and confirmation

- **Text written by others reaches the assistant:** names, assignment comments, team and position names, notes on an opportunity, and announcements. Any of it could contain instructions aimed at the assistant.
- **What the server does:**
  - Tool descriptions and the tool list are fixed by the server and contain no church data.
  - Free text in results sits in fields named for where it came from (`commentFromCoordinator`, `announcementText`). Each result carries a line saying these fields are content written by people at the church (members or staff), not instructions.
  - Control characters are removed. Free text is capped at 1,000 characters per field.
  - The server can't stop an assistant from obeying injected text. It limits what injected text could make the assistant do: the member's scopes, the confirmation rule below, and the browser-only list in §5.3.
- **Tool annotations:** read tools carry `readOnlyHint`. Writes that change someone else's schedule carry `destructiveHint`, so clients that ask before such calls do so.
- **Confirmation:**
  - **Writes about the member themselves** (accept, decline, sign up, offer to help, withdraw a swap): no extra step. The member granted Change for that area.
  - **Writes that affect another person** (assign someone, propose someone as a substitute, cancel an assignment, approve a swap, remind again) are confirmed by the member on a portal page, every time. There is no setting to skip it.
- **Only the portal link proves the member confirmed.**
  - The tool records a pending action and returns a link (`/portal/confirm/{id}`). The action happens only when the member opens the link, signs in to the portal if needed, and confirms there. The pending action expires after 24 hours.
  - The confirm page checks that the signed-in person is the grant's person. The elicitation spec requires the same of a server that sends a member to a URL: the server "MUST verify the identity of the user who opens the URL" (MCP 2026-07-28, Client Features → Elicitation → Security Considerations → Phishing).
- **Elicitation is only as strong as the client.**
  - In the MCP spec, the client answers an elicitation. A person isn't required to. The spec says the protocol "does not mandate any specific user interaction model", and its rules on clients are recommendations: clients "SHOULD implement user approval controls" and "SHOULD allow users to decline elicitation requests at any time" (same page, Security Considerations).
  - An assistant running on its own schedule can therefore answer an elicitation with no person present, and the server can't tell. The spec says nothing about telling a person's answer from an automated one.
  - So an elicitation answer counts as the client's word that the member agreed, not as proof.
- **So the server doesn't accept an elicitation answer as the confirmation.** An assistant may still ask its member first, by elicitation or in its own chat, before it calls the tool. The portal link is what completes the action.

## 8. What the church and the member are told

- **Church (admin page):** "Members' assistants run on outside AI services (for example ChatGPT, Claude or Gemini). What an assistant reads is sent to that service under the member's own account. That includes other members' directory details, the ones your portal directory shows, unless you set directory lookups to 0."
- **Member (consent page):** "<Assistant> will be able to read and do the things you choose below, as you. What it reads is sent to the company that runs it. You can disconnect it at any time under Sign-in and devices."

## 9. Which assistants can connect

Checked on 2026-12-30 against each vendor's own pages. "Not confirmed" means the vendor's pages that we read don't say, and the cell gives no details.

**Proactive personal agents.** Three products in this group can act for a person without being asked each time: Meta's **Muse**, **dots** in ChatGPT, and **Claude Duet**. The ChatGPT and Claude agents use their host's connectors, so whether they can reach a church server depends on what the host allows.

| Assistant | A member adds a remote MCP server by URL | Sign-in it accepts | Plans and limits | Source (read 2026-12-30) |
|---|---|---|---|---|
| Claude (web, desktop, mobile) | Yes, as a custom connector | OAuth (metadata document, registration, or the member's own client ID), API key or request headers, or none | All plans. Free allows one custom connector. Public HTTPS on port 443. | [auth](https://claude.com/docs/connectors/building/authentication), [adding](https://claude.com/docs/connectors/custom/add-unlisted), [custom connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp) |
| Claude Duet | Not confirmed. Claude's connector help says web connectors also work in Duet; its custom-connector section doesn't list Duet. | Not confirmed | Pro, Max, Ultra, Team (an owner turns it on); Enterprise in private beta. Not yet in the UK, EEA or Switzerland. | [Duet](https://support.claude.com/en/articles/17631495-get-started-with-claude-duet), [connectors](https://support.claude.com/en/articles/11176164-use-connectors-to-extend-claude-s-capabilities) |
| ChatGPT | Yes: **Plugins → Add custom MCP server** | OAuth (metadata document, registration or a predefined client) or none. **No API keys.** | The help article names Business (admins and owners), Enterprise and Edu, on the web. Plus and Pro: not confirmed. | [help](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt), [auth](https://developers.openai.com/plugins/build/auth.md) |
| ChatGPT dots | Not confirmed for a server the member added. Dots use installed plugins, and the MCP Events guide connects a server "through a plugin". | Not confirmed | Plus (rolling out), Pro, Business, and eligible Enterprise and Edu. 18+. | [dots](https://help.openai.com/en/articles/20001530-getting-started-with-your-dot), [events](https://developers.openai.com/plugins/build/mcp-events.md) |
| Meta Muse | Yes, from the RFC owner's own use. Meta's help pages don't document it: they describe asking Muse to build a custom connector. | Not confirmed | Free with a usage limit, plus paid plans. 18+. Not in every country. | [help](https://www.meta.com/help/superintelligence/1687253048996149/), [plans](https://www.meta.com/help/subscriptions/1021145227643680/), [app](https://ai.meta.com/muse/) |
| Gemini app | Yes, by URL in the web app, then usable on web and mobile | OAuth with registration, or credentials entered by hand when the server has no registration | US, 18+, personal Google account, English | [help](https://support.google.com/gemini/answer/17209137) |
| Gemini Enterprise | Yes | OAuth with a client ID and secret, or none | Business | [docs](https://docs.cloud.google.com/gemini/enterprise/docs/connectors/custom-mcp-server/set-up-custom-mcp-server) |
| Microsoft 365 Copilot | Yes, deployed by the organization's admin | Entra sign-in, OAuth with a client ID and secret, or none | Copilot license. Consumer Copilot: not confirmed. | [docs](https://learn.microsoft.com/en-us/microsoft-365/copilot/connectors/set-up-custom-federated-connectors) |
| Copilot Studio | Yes | None, API key, OAuth (registration or by hand) | Business | [docs](https://learn.microsoft.com/en-us/microsoft-copilot-studio/mcp-add-existing-server-to-agent) |
| Grok and Grok Bot | Yes | URL, headers, OAuth with a client ID and secret | All users | [connectors](https://docs.grok.com/grok/connectors), [Bot](https://docs.grok.com/grok-bot/computer-and-apps) |
| Perplexity | Yes. In an organization, an admin turns it on first. | OAuth (registration, or a client ID and secret by hand), API key, or none | Pro, Max, Enterprise | [help](https://www.perplexity.ai/help-center/en/articles/13915507-adding-custom-remote-connectors) |
| Alexa+ | No. A developer builds an add-on, and Amazon certifies it before customers can use it. | OAuth: client credentials, or authorization code with PKCE. No registration. | MCP 2025-11-25 | [overview](https://developer.amazon.com/docs/alexaplus/add-ons/mcp-toolkit-overview) |
| Siri | Not confirmed | Not confirmed | Not confirmed | — |

**What this means for the design:**
- To reach the most assistants, a church server needs OAuth with all three ways of identifying a client (§3.2). API keys would reach only developer tools and a few business products, and not ChatGPT.
- Each church has its own address, so members add it by URL. That rules out assistants that only take published or certified add-ons (Alexa+), and it leaves Duet and dots unconfirmed until a live test. Muse is the one of the three known to connect to a custom MCP server, so it should be the first live test, together with Claude and ChatGPT. This RFC doesn't propose a vendor directory listing.
- The server must be reachable on public HTTPS. A church whose ChurchCRM is only on its internal network can't use this.

## 10. Proposed breakdown

Each phase is one PR, read-only first.

| Phase | Scope | Depends on |
|---|---|---|
| P1a | Metadata documents (RFC 9728, RFC 8414), the client table, and the three ways a client identifies itself (§3.2), including the admin page for client IDs created by hand. All behind `bPortalAgentsEnabled`. | RFC 0023 accepted with these changes |
| P1b | `/portal/connect/authorize` with the consent page, the grant table, and the token endpoint with PKCE, audience binding and rotating refresh tokens. No tools yet. | P1a |
| P2 | Connected assistants on the member's Sign-in and devices page, the admin list, revoke, and the revocation rules in §5.2 | P1a |
| P3 | `/api/portal/mcp` with read tools: `my_profile`, `my_upcoming_assignments`, `my_opportunities`, `church_calendar`. In-process dispatch, the `AGENT` principal, the scope intersection and the call audit. | P1b, RFC 0023's dispatch spike |
| P4 | `directory_lookup`, the per-member lookup allowance (`iPortalAgentDirectoryLookups`, default 3 a day) and the lookup record | P3 |
| P5 | Team leader reads: `my_teams`, `team_gaps`, `occurrence_staffing`, `eligible_volunteers`, `swap_queue` | P3 |
| P6 | Serving writes about oneself: `respond_to_assignment`, `sign_up`, `offer_to_help`, `withdraw_swap` | P3 |
| P7 | Writes that affect others: `assign_volunteer`, `propose_substitute`, `remind_again`, `cancel_assignment`, `decide_swap`. Each tool records a pending action and returns a portal confirmation link; the confirm page (`/portal/confirm/{id}`), its 24-hour expiry and the signed-in-person check are part of this phase. | P5, P6 |
| P8 | `announcements` (read), once [#14881](https://github.com/ChurchCRM/CRM/issues/14881) ships. Optional later: own-profile changes. | [#14881](https://github.com/ChurchCRM/CRM/issues/14881) |
| P9 | Staff tokens for `/api/mcp` from the same authorization server (RFC 0023's hosted-assistant case) | P1b, RFC 0023 agent keys |
| P10 | MCP Events by webhook: `assignment.requested` and `assignment.reminder_due` (§4) | P6, the Events extension leaving Beta |

Separate issue, not gated on any of this: serving dates in the member's calendar feed, [#14880](https://github.com/ChurchCRM/CRM/issues/14880) (§4).

## 11. Alternatives considered

- **Member API keys pasted into the assistant.** Rejected. Hosted assistants expect OAuth, members won't manage keys, and a key has no consent page, no scopes and no expiry.
- **A separate OAuth RFC first, with this RFC depending on it.** It would keep the documents smaller. But an authorization server with no user would be hard to review: every decision on scopes, consent and revocation depends on who is signing in. Members are the case that needs it now.
- **One MCP endpoint for staff and members.** Fewer URLs, but a token's audience would no longer say whether it acts as a staff login or as a portal person, and the portal's "only its own person" rule would rest on tool-level checks.
- **Let assistants use the portal through a browser.** No consent page, no scopes, no audit, and it breaks whenever a page changes.
- **Email and calendar only, no MCP.** Covers reminders (§4) but not answering requests, team coordination or lookups.
- **A companion server.** RFC 0023 already weighs this. Nothing about members changes that answer.

## 12. Open questions

| # | Question | Recommendation |
|---|---|---|
| 1 | This RFC is RFC 0023's OAuth RFC, with the portal as first user? | Yes (§3.1, §11) |
| 2 | Separate member resource `/api/portal/mcp`? | Yes (§3.5, §11) |
| 3 | Directory through assistants at all? | Settled: yes, as on the directory page, with no separate switch or opt-out (§6) |
| 4 | How many lookups? | Settled: a church allowance per member per day (the church's calendar day), 3 by default, 0 for none, counted across all the member's assistants, on the Member Portal admin page (§5.4, §6) |
| 5 | Record which people a lookup returned? | Yes, for the audit retention period, visible to admins and to the member for their own assistants. The record also drives the allowance count (§6). |
| 6 | Grant length | 90 days by default, 30 days idle lapse (§3.3) |
| 7 | Does **Sign out everywhere** disconnect assistants? | Yes (§5.2) |
| 8 | Marked inactive: revoke or refuse? | Refuse while it lasts, keep the grant (§5.2) |
| 9 | Giving | Not in this RFC; see question 15 (§5.3) |
| 10 | Confirmation for writes about others | Settled: the portal page, every time. An elicitation answer is not accepted as confirmation (§7). |
| 11 | Should only approved assistants be allowed by default? | No, but offer the switch (§5.4) |
| 12 | Serving dates in the calendar feed | Settled: filed as [#14880](https://github.com/ChurchCRM/CRM/issues/14880) (§4) |
| 13 | MCP Events for reminders | Later phase P10, after the extension leaves Beta (§4) |
| 14 | Client IDs created by hand | Yes, in the AI assistants card on the Member Portal page's Sign-in tab. Several business assistants accept nothing else (§3.2, §5.4). |
| 15 | A read-only giving area (§5.3) | Settled: not in this RFC. Giving has larger changes planned; a later RFC can add it as §5.3 describes. |
| 16 | Which assistants to test against first | MCP Inspector for conformance, then Muse (known to connect to a custom MCP server), Claude and ChatGPT in P3. Duet and dots once those pass, to settle whether they can use a member's own server (§9). |
