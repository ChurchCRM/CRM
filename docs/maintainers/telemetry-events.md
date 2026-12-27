# Telemetry event catalogue

Source of truth for what an install sends to PostHog. Code: `src/ChurchCRM/Service/TelemetryService.php`, browser: `webpack/telemetry.js`. Change this file in the same PR as any change to an event name, property, level or dedupe rule, and bump the version below.

**Catalogue version: 5**

| Version | Change |
|---------|--------|
| 1 | First catalogue. |
| 2 | 7.9.3: heartbeat reports an explicit zero active-user bucket. |
| 3 | 7.9.3: `log_error` at Error or above carries the logged exception's class, file, line and trace (never its message), and its dedupe key includes the exception class, file and line. |
| 4 | 7.9.3: backup restore sends `restore_completed` (with `into_fresh_install`) instead of `start_fresh_completed`. |
| 5 | 7.9.3: document destination-side and bootstrap-stop `upgrade_started` triggers and `sTelemetryUpgradeStartedVersion` dedupe. |

## Day basis

- **Install-side dedupe days are UTC calendar days** (`gmdate('Y-m-d')`): the heartbeat (`sTelemetryHeartbeatDate`), and the once-per-day markers for `install_failed`, `requirements_failed`, `install_gaps`, `version_mismatch`, `upgrade_failed` and `log_error`.
- **Fleet report days are Pacific calendar days** (`America/Los_Angeles`) of the event timestamp. A heartbeat sent at 23:00 UTC can fall on a different report day than the UTC day that claimed it; read per-day counts with that in mind.
- A `heartbeat` in the trailing **30** Pacific days shows **reporting presence** only: a Docker health check that loads the front page produces one, so a heartbeat does not show that anyone used the install. **Used (active) installs** are the installs whose latest heartbeat carries an `active_users_bucket` of `1`, `2-5` or `6+` — users who signed in within the last 30 days in the install's own timezone. A bucket of `0` is a successful count of nobody signed in; a missing bucket means the activity is unknown, because the count failed or the heartbeat predates the bucket.
- Release-day figures in the report are Pacific calendar days from the release date, not rolling 24-hour windows.

The fleet scripts (`fleet_pull.py`, `render_fleet_report.py`) live outside this repository and must follow the same basis.

## Shared properties

`baseProperties()`: `$lib`, `crm_version`, `install_profile`, `locale`, `timezone`, `php_version`, `memory_limit_mb`, `os_family`, `install_path_type`, and when known `church_country`, `install_source`, `container`, `database_engine`, `database_version`.
`lifecycleProperties()`: base plus `setup_locale` when set. Every event is sent with `$process_person_profile = false`, `$geoip_disable = true`, `ip=0`, and `distinct_id` = the install ID. Installs with profile `test` send nothing.

## Levels

- **every level** — sent at `default` and `full`.
- **full** — only when the admin opts in to the `full` tier.

## Events

| Event | Trigger | Properties (beyond shared) | Level | Dedupe |
|-------|---------|----------------------------|-------|--------|
| `install_observed` | First lifecycle sync of an install with no covered version | lifecycle + `plugins_installed`, `plugins_active`, `plugins_custom_count`, `unconfigured_id` (when it differs from the install ID) | every level | Once per version change; acknowledged send stores `sTelemetryLifecycleVersion` |
| `upgrade_completed` | Lifecycle sync finds the installed version differs from the covered version | lifecycle + plugin properties + `from_version` | every level | Same as above |
| `heartbeat` | Lifecycle sync on a request | lifecycle + `telemetry_level`, `active_users_bucket` (`0`, `1`, `2-5`, `6+`; absent when the count is unavailable) | every level | One per UTC day (`sTelemetryHeartbeatDate`), claimed after acknowledgement |
| `setup_started` | Setup wizard first render | lifecycle + `locale` (rendered locale) | every level | Once per install (milestone file) |
| `setup_completed` | Schema built by the wizard | lifecycle + `unconfigured_id` | every level | Once per install |
| `start_fresh_completed` | Schema built after Start Fresh | lifecycle | every level | Once per install |
| `restore_completed` | Backup restore completed | lifecycle + `into_fresh_install` (boolean) | every level | Once per install |
| `data_choice` | First data choice on a new install | lifecycle + `choice` (`demo`, `import`, `empty`, `restore`) | every level | Once per install; new installs only |
| `first_login` | First staff sign-in of a new install | lifecycle | every level | Once per install; new installs only |
| `import_completed` | First completed import of a new install | lifecycle + `import_type` (`people`, `roster`, `finance`) | every level | Once per install; new installs only |
| `upgrade_started` | Admin starts applying a release, lifecycle sync sees a newer version without a recorded start (manual/Docker/panel upgrade), or bootstrap stops for a pending/failed database upgrade | lifecycle + `from_version`, `to_version` | every level | Once per destination version (`sTelemetryUpgradeStartedVersion`, acknowledged send); an install moving off older updater code that sent `upgrade_started` without writing the marker emits one extra start |
| `upgrade_sql_completed` / `upgrade_sql_failed` | One upgrade SQL script finished or failed | base + `upgrade_version`, `duration_ms` (failed from an SQL error adds `database_error`, scrubbed) | every level | None |
| `upgrade_script_interrupted` | An upgrade script did not finish | base + `upgrade_version`, `elapsed_ms` | every level | None |
| `upgrade_failed` | An upgrade cannot run or fails | lifecycle + `from_version`, `failure_reason` (`no_upgrade_path`, `script_interrupted`, `sql_error`, `other`), `upgrade_version`, `upgrade_script` when a repo-relative path | every level | One per UTC day per from-version and reason (`sTelemetryUpgradeFailureKey`) |
| `version_mismatch` | Failed-upgrade page or database-newer page shown | lifecycle + `db_version`, `mismatch_state` (`upgrade_failed`, `database_newer`) | every level | One per UTC day per state and DB version, per profile and level |
| `install_failed` | First install fails | lifecycle + `failure_reason` (fixed codes, else `other`), `database_error_code`, database properties | every level | One per UTC day per install and `failure_reason`, from the setup wizard and the standalone error pages alike. Count churches that never finished setup by install ID; raw event counts are attempts |
| `setup_checks_bypassed` | Setup completed past failed system checks | lifecycle + `failed_checks` | every level | None |
| `requirements_failed` | Requirements check fails before config loads | lifecycle + `failed_requirements` | every level | One per UTC day per set of failures |
| `install_gaps` | Missing or changed release files, unmet checks | `missing_files`, `changed_files`, `unmet_checks` only | every level | One per UTC day per install |
| `update_notice_shown` | Header update notice rendered | `$lib`, `crm_version`, `available_version`, `is_admin` | every level; not `test` or `demo` profiles | Caller: once per user session per version |
| `update_notice_clicked` | Notice followed | as above + `target` (`upgrade`, `release_notes`) | every level; not `test` or `demo` profiles | None |
| `log_error` | Application log record at Warning or above | base + `level`, `message` (scrubbed, 500 chars), `channel`, `correlation_id`; `route_pattern`, `required_role`, `role_flags` for "User lacks required role"; at Error or above with a logged exception, `exception_class`, `exception_file`, `exception_line`, `exception_trace` (file and line of the first 20 frames, no arguments) | every level | One per UTC day per level, message and exception class, file and line, per profile and level |
| `page_view` | Route rendered | base + `route` (route pattern with numeric IDs as `{id}`) | full | None |
| `$exception` | Uncaught browser error (PostHog JS, `capture_exceptions`) | PostHog exception payload + shared properties, host details scrubbed | per page-load config; not `test` profile | PostHog client |

## Contract changes

When an event's properties, trigger or dedupe rule change, add a row to the version table with the release and what moved, so a dashboard built on the old shape can be read correctly.
