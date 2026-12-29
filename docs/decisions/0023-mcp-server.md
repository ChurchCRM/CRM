# An MCP server for ChurchCRM

**Status:** Proposed; no release commitment. Tracked in [#12694](https://github.com/ChurchCRM/CRM/issues/12694).

[Epic #12694](https://github.com/ChurchCRM/CRM/issues/12694) tracks this work. ChurchCRM already has a REST API that apps and integrations build on. This RFC proposes the agent-facing counterpart: a Model Context Protocol (MCP) endpoint in every install, so an AI agent a church trusts can find and add people, manage group membership, and do the other daily work staff do, through tools the agent can discover and call.

## Why

Churches are starting to ask assistants to do church office work, and developers are starting to build agent workflows the way they already build API integrations. Without a first-party endpoint, that work happens through screen scraping or one-off private scripts: unaudited, brittle, and outside the permission system. A built-in MCP endpoint keeps agent work on the same services, permissions and audit trail as everything else.

## Proposal

- **Endpoint in core.** The install serves MCP at a fixed path under its existing API routing, using the MCP specification's streamable HTTP transport and JSON-RPC messages, so standard MCP clients connect with no custom code. The endpoint is off by default and enabled by an administrator.
- **Tools wrap the API services.** Each tool calls the same service layer the REST API uses. There is no second data path, so permission checks, property and custom field visibility (including the active/inactive flags), and validation behave identically for agents and apps.
- **Authentication is the existing API key.** The agent acts as the key's user and can do nothing that user cannot do. Every write is logged against that user, so agent work is attributable in the same audit history as staff work.
- **Tool surface v1** covers the daily work: people and family search, create and update; group membership reads and changes; event and attendance reads; property assignment. Custom fields are readable with the same visibility rules as the API.
- **Out of v1:** giving and finance writes, deletes of people or records, and admin or system configuration tools. These can be proposed as later RFCs once the permission story for agents has run in production.

## Security considerations

- API keys are currently stored in plaintext and authenticated by direct lookup (#11495). Agent-held keys raise the value of fixing that; hashed key storage is a prerequisite in the epic, not an optional extra.
- A key's scope is the user's permissions, nothing wider. Tools must check permissions per call, not per connection, because a session can outlive a permission change.
- Rate limiting and request logging follow the existing API behaviour, so a misbehaving agent is visible and stoppable by revoking its key.
- Church data rules do not change: the endpoint serves the church's own install to callers the church authorised, and nothing is sent anywhere else.

## Alternatives considered

- **A separate companion MCP server** that a church or developer runs alongside ChurchCRM and points at the REST API. Faster to iterate and independently versioned, but it is one more thing for a church to install, update and secure, and most churches will never install it. The built-in endpoint reaches every church that upgrades.
- **No MCP; document the REST API for agent frameworks.** Leaves each agent builder to invent their own tool mapping, with no shared permission or audit conventions.

## Open questions

1. Built into core as proposed, or companion server first to prove demand?
2. API key authentication only, or OAuth as well for hosted agent platforms?
3. Should giving reads ship in v1 behind an explicit per-key scope, or wait for a later RFC?
4. Which MCP clients do we test against first, so the transport and tool shapes are proven against real agents before release?
