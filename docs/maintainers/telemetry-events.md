# Telemetry event catalogue

Source of truth for what an install sends to PostHog. Code: `src/ChurchCRM/Service/TelemetryService.php` and `src/errors/template.php` (standalone error pages), browser: `webpack/telemetry.js`. Change this file in the same PR as any change to an event name, property, level or dedupe rule. The rules a change must follow are in [`telemetry.md`](../../.agents/skills/churchcrm/telemetry.md).

## Where data goes

PostHog (`us.i.posthog.com`) is the only destination. Three senders exist: `TelemetryService`, the standalone error pages, and `webpack/telemetry.js` for uncaught browser errors.

| Stays on the church's server | Why |
|---|---|
| Log context, exception text, stack trace arguments | Can hold any record value |
| The sign-in, router and content-security logs | They name users, pages and addresses |
| Query strings, record IDs, raw request paths, IP addresses, the web address and server name | They identify a church or a person |
| Anything from an install with profile `test` | Development, CI and test installs send nothing |

## Time

Every day and time is **UTC**: the dedupe days on the install, the event timestamps, the PostHog project, and the days in the fleet report. `timezone` is a property of the install (its configured zone name), not the basis of any time.

There is one cycle, the daily `heartbeat`, and it has the same shape every day. Everything else is sent when it happens. The once-per-day markers for `install_failed`, `requirements_failed`, `install_gaps`, `version_mismatch` and `log_error` are empty files in the server's temp folder, or in `Include/cache/telemetry` when that folder cannot hold them. When neither can, the event is not sent, because it would repeat on every request.

## Reading the numbers

The fleet scripts live outside this repository and follow these rules.

- **Count installs, not events.** One broken install can send the same failure on many days. Every total is distinct install IDs.
- **Versions and activity come from `heartbeat`**, which every install sends. `page_view` comes only from installs that turned it on: show it as a sample, with its number of installs.
- **Reporting is not using.** A Docker health check produces a heartbeat. An install is **used** when its latest `active_users_bucket` is `1`, `2-5` or `6+`. `0` means nobody signed in for 30 days. A missing bucket means unknown.
- **Classify an install by its latest `install_profile`.** An install that tried the demo data and then started fresh is a real church; keep "ever a demo" as a separate flag. Leave out `demo` and `test`.
- **Upgrades**: `upgrade_started`, `upgrade_completed` and `upgrade_failed` all carry `from_version` and `to_version`. Started without completed or failed is an upgrade that never finished.
- **Setup funnel**: `install_observed`, then `setup_completed` or `start_fresh_completed`, then a heartbeat two days later. A restore can give a new install the ID stored in the backup: `restore_completed` with `into_fresh_install` marks it, so do not count the old ID as a new install or the first ID as a church that left. `unconfigured_id` links events sent before the install had its ID.
- **Errors**: group `log_error` by `message`, `exception_class`, `exception_file` and `exception_line`. An upgrade failure is in `upgrade_failed` only.

## Shared properties

`baseProperties()`: `$lib`, `crm_version`, `install_profile`, `locale`, `timezone`, `php_version`, `memory_limit_mb`, `os_family`, `install_path_type`, and when known `church_country`, `install_source`, `container`, `database_engine`, `database_version`.
`lifecycleProperties()`: base plus `setup_locale` when set. Every event is sent with `$process_person_profile = false`, `$geoip_disable = true`, `ip=0`, and `distinct_id` = the install ID. Every event carries `crm_version` and `install_profile`. Installs with profile `test` send nothing.

## Levels

- **every level** — sent at `default` and `full`.
- **full** — only when the admin opts in to the `full` tier.
- `install_observed` and `heartbeat` include `people_bucket` and `families_bucket` at both levels when available. Each is a range (`0`, `1-50`, `51-200`, `201-500`, `501-1000`, `1001-5000`, `5000+`); no individual person or family record is sent.

## Events

| Event | Trigger | Properties (beyond shared) | Level | Dedupe |
|-------|---------|----------------------------|-------|--------|
| `install_observed` | First lifecycle sync of an install with no covered version, once the database is at the installed version | lifecycle + `plugins_installed`, `plugins_active`, `plugins_custom_count`, `unconfigured_id` (when it differs from the install ID) | every level | Once per version change; acknowledged send stores `sTelemetryLifecycleVersion` |
| `upgrade_completed` | Lifecycle sync finds the installed version differs from the covered version, once the database is at the installed version | lifecycle + plugin properties + `from_version`, `to_version` | every level | Once per version change |
| `heartbeat` | Lifecycle sync on a request | lifecycle + `telemetry_level`, `active_users_bucket` (`0`, `1`, `2-5`, `6+`; absent when the count is unavailable), people and family ranges when available | every level | One per UTC day (`sTelemetryHeartbeatDate`), claimed after acknowledgement |
| `setup_started` | Setup wizard first render | lifecycle + `locale` (rendered locale) | every level | Once per install (milestone file) |
| `setup_completed` | Schema built into an empty database by any install method, except after Start Fresh | lifecycle + `setup_method` (`wizard`, `env`, `installer`) + `unconfigured_id` | every level | Once per install |
| `start_fresh_completed` | Schema built after Start Fresh | lifecycle | every level | Once per install |
| `restore_completed` | Backup restore completed | lifecycle + `into_fresh_install` (boolean) | every level | Once per install |
| `data_choice` | First data choice on a new install | lifecycle + `choice` (`demo`, `import`, `empty`, `restore`) | every level | Once per install; new installs only |
| `first_login` | First staff sign-in of a new install | lifecycle | every level | Once per install; new installs only |
| `import_completed` | First completed import of a new install | lifecycle + `import_type` (`people`, `roster`, `finance`) | every level | Once per install; new installs only |
| `upgrade_started` | Admin starts applying a release, lifecycle sync sees a newer version without a recorded start (manual/Docker/panel upgrade), or bootstrap stops for a pending/failed database upgrade | lifecycle + `from_version`, `to_version` | every level | Once per destination version (`sTelemetryUpgradeStartedVersion`, or a marker file while the old schema cannot store it, after an acknowledged send); an install moving off older updater code that sent `upgrade_started` without writing the marker emits one extra start |
| `upgrade_failed` | An upgrade cannot run or fails | lifecycle + `from_version`, `to_version`, `upgrade_version` (the step that failed), `failure_reason` (`no_upgrade_path`, `script_interrupted`, `sql_error`, `other`), `upgrade_script` when a repo-relative path, `database_error` for `sql_error` (cut at the first quoted value) | every level | One per UTC day per from-version and reason (`sTelemetryUpgradeFailureKey`) |
| `version_mismatch` | Failed-upgrade page or database-newer page shown | lifecycle + `db_version`, `mismatch_state` (`upgrade_failed`, `database_newer`) | every level | One per UTC day per state and DB version, per profile and level |
| `install_failed` | First install fails | lifecycle + `failure_reason` (fixed codes, else `other`), `database_error_code`, database properties | every level | One per UTC day per install and `failure_reason`, from the setup wizard and the standalone error pages alike. Count churches that never finished setup by install ID; raw event counts are attempts |
| `setup_checks_bypassed` | Setup completed past failed system checks | lifecycle + `failed_checks` | every level | None |
| `requirements_failed` | Requirements check fails before config loads | lifecycle + `failed_requirements` | every level | One per UTC day per set of failures |
| `install_gaps` | Missing or changed release files, unmet checks | lifecycle + `missing_files`, `changed_files`, `unmet_checks` | every level | One per UTC day per install |
| `update_notice_shown` | Header update notice rendered | `$lib`, `crm_version`, `available_version`, `is_admin` | every level; not `test` or `demo` profiles | Caller: once per user session per version |
| `update_notice_clicked` | Notice followed | as above + `target` (`upgrade`, `release_notes`) | every level; not `test` or `demo` profiles | None |
| `log_error` | Application log record at Warning or above | base + `level`, `message` (the fixed text of the message; numbers become `#`); `route_pattern` and `required_role` for "User lacks required role"; at Error or above with a logged exception, `exception_class`, `exception_file`, `exception_line`, `exception_trace` (file and line of the first 20 frames, no arguments). Code from a community plugin that does not match the approved registry, and any file outside `src/`, is sent as `plugin` | every level | One per UTC day per level, message and exception class, file and line. Records with context `telemetry => false` are not sent: a signed-out visit, and upgrade failures that `upgrade_failed` already explains |
| `fatal_error` | PHP stops on a fatal error | base + `error_type`, `message`, `file`, `line`. An uncaught application exception sends its class only; PHP's own errors keep their text | every level | One per UTC day per error, file and line |
| `database_failed` | An error page is shown because the database cannot be reached | see Standalone error pages | every level | One per UTC day per install and reason |
| `page_view` | Route rendered | base + `route` (route pattern with numeric IDs as `{id}`) | full | None |
| `$exception` | Uncaught browser error | shared properties, browser and system name and version, page path with IDs masked, error type and stack position. Text is kept only for `TypeError`, `ReferenceError` and `RangeError`, without quoted values. `SENT_PROPERTIES` in `webpack/telemetry.js` lists everything allowed | every level; not `test` profile | PostHog client |

## Standalone error pages

`php-error.php`, a broken config, and `Bootstrapper::systemFailure()` send through `standaloneReportInstallFailure()` in `src/errors/template.php`. A reason that starts with `database_` is `database_failed`; every other reason is `install_failed`. The page cannot load configuration, so the payload is the context on disk and in the process:

`failure_reason`, `php_version`, `crm_version` (from `composer.json`), `install_profile`, `$lib`, `$geoip_disable`, `$process_person_profile`.

When the page can see them: `install_source` (the `CHURCHCRM_INSTALL_SOURCE` environment value), `container` (`docker` when `/.dockerenv` exists, otherwise `podman` when `/run/.containerenv` exists), and `database_error_code` (the MySQL error number the caller passes).

`install_profile` uses the same test override, CI, git checkout, development system ID, and Softaculous demo-host rules as `TelemetryService::installProfile()`. Profile `test` sends nothing. Each reason is sent once per UTC day per install, matching the install_failed dedupe; a failed or rejected delivery is retried by the next error page.
