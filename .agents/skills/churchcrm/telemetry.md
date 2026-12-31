---
title: "Telemetry"
intent: "What an install may send to the project, and how to add or change an event"
tags: ["telemetry","privacy","logging","posthog"]
prereqs: ["[[code-standards]]","[[observability-logging-metrics]]"]
complexity: "intermediate"
---

# Telemetry

Telemetry exists to find and fix problems for every church. It describes the software, never a church. The list of events is [`telemetry-events.md`](../../../docs/maintainers/telemetry-events.md).

## Before you add anything

1. Name the decision the data changes. No decision, no data.
2. Check whether an event or property already answers it. One fact is sent once, by one event.
3. Prefer a property on the daily `heartbeat`. There is no second cycle.

## What may be sent

- Fixed codes, versions, ranges, country, language, time zone name, release file paths, class names with file and line.
- Never a name, email, address, phone, note, amount, record ID, user permission, file name a church chose, search text, URL, host name or IP address.
- Counts of people, families or accounts are ranges.
- A page path is sent only as cleaned by `TelemetryService::cleanNotFoundPath()`: only the app's own route folders stay (for example `people` or `admin`), numbers become `{id}`, anything else (names, phone numbers, record names) becomes `{other}`, and no query string, host or fragment is kept.
- Free text is never sent. A new property takes its value from a fixed list, or from a check that rejects anything else.
- The name of an unapproved community plugin is sent as `plugin`.
- All days and times are UTC (`gmdate()`).

## Log messages

`LoggerUtils::getAppLogger()` sends the message of every warning and error. The context and the exception text stay on the server.

```php
$logger->error('Giving statement email failed to send', ['familyId' => $familyId, 'exception' => $e]);
```

- The message is one string literal. `npm run lint` (`telemetry logs`) fails on a variable.
- Pass the exception as `'exception' => $e` at Error level; its class, file and line are sent.
- `'telemetry' => false` in the context keeps a record local: expected behavior, or a failure another event reports.
- Sign-in events use `getAuthLogger()`, which is never sent.

## Sending an event

- Add a `capture...()` method to `TelemetryService`. Pages, routes and services call that method and never PostHog.
- The method calls `captureDaily($event, $key, static fn (): array => [...])`: sent as soon as the response is out, and at most once per install, release, key and UTC day. Build the payload inside the closure, so it can neither slow nor break the page.
- Report a thing in the code that does it, when it happens. Never store what was sent, and never work out later what must have happened.
- Telemetry has two settings, `sSystemID` and `sTelemetryLevel`. Do not add another, and do not add a file that must survive.
- A page that cannot load the app uses `standaloneReportInstallFailure()`.
- Browser events send only the properties in `SENT_PROPERTIES`.
- Two levels exist: Default, and Full, which adds page views when an administrator turns them on. Do not add a level or a switch.

## In the same PR

- The event's row in `telemetry-events.md`.
- The plain-language list on the Debug page (`src/admin/views/debug.php`) when a church would see something new. Write it for a church secretary: what is shared and why it helps.
- A unit test that asserts the payload, and that a name, email and ID placed in the input are absent.
