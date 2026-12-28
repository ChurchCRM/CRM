---
title: "Observability, Logging & Metrics"
intent: "Logging in MVC pages and APIs"
tags: ["logging","observability"]
prereqs: ["[[code-standards]]","[[development-workflows]]"]
complexity: "beginner"
---

# Logging

- Log with `LoggerUtils::getAppLogger()`.
- Add context you already hold: user id, route, operation (for example `group.enroll`).
- The message is fixed text; values go in the context. Warnings and errors are sent to the project without their context: [telemetry.md](./telemetry.md).
- Keep secrets, donation amounts tied to a person, and raw request bodies out of logs.
- ChurchCRM ships application logs and the events in `telemetry.md`. Metrics endpoints and alerting stacks start from an issue.

## Tests

- Assert user-visible behavior.
- A log assertion matches a stable message string, not a timestamp.
