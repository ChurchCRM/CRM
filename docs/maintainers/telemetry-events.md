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

There is one cycle, the daily `heartbeat`, and it has the same shape every day. Everything else is sent when it happens.

Errors are sent the moment they happen, so a bad release shows up within minutes of the first church installing it. "One a day" only stops repeats: the same event goes out once per install, release, UTC day and key. A church that upgrades at noon reports again for the new release at noon.

It works like this. The first request of the day creates an empty file in the server's temp folder, or in `Include/cache/telemetry` when that folder cannot be used, and later requests see it and send nothing. A failed send is tried again after an hour. When no file can be created nothing is sent, because it would repeat on every request. The files are thrown away after two days, and losing one costs at most a duplicate.

Duplicates merge in PostHog. The event's `uuid` is made from the same install, release, UTC day and key as the file, and PostHog keeps one event per `uuid`, usually within minutes. This covers a church whose web and scheduler containers each have their own temp folder, and a server that clears it between runs. The standalone error pages do not set a `uuid`.

## Settings

Telemetry keeps no history of its own. It has two settings:

| Setting | What it is |
|---|---|
| `sSystemID` | The installation ID |
| `sTelemetryLevel` | `default` or `full`. Empty until an administrator answers the question in the notification center, which means Default |

`Include/SystemID.php` holds the ID that every sender uses: the app, the error pages and the browser. `sSystemID` is its copy in the database, and either one restores the other. Restoring a backup brings back the ID stored in it. Only when neither can be read (a new container whose database is down, or a folder that cannot be written before setup) is the ID a hash that starts with `install-`; leave those IDs out of install counts.

## Reading the numbers

The fleet scripts live outside this repository and follow these rules.

- **Count installs, not events.** One broken install can send the same failure on many days. Every total is distinct install IDs.
- **Versions and activity come from `heartbeat`**, which every install sends. `page_view` comes only from installs that turned it on: show it as a sample, with its number of installs.
- **Reporting is not using.** A Docker health check produces a heartbeat. An install is **used** when its latest `active_users_bucket` is `1`, `2-5` or `6+`. `0` means nobody signed in for 30 days. A missing bucket means unknown.
- **Classify an install by its latest `install_profile`.** An install that tried the demo data and then started fresh is a real church; keep "ever a demo" as a separate flag. Leave out `demo` and `test`.
- **Upgrades**: `upgrade_started`, `upgrade_completed` and `upgrade_failed` all carry `from_version` and `to_version`. `upgrade_failed` also says why in `failure_reason`. Take the starting version from `upgrade_started`: a large upgrade that another visitor's request finishes can name a version in between. An event can be lost, so a start without an end counts as unfinished only when no later `heartbeat` carries that `to_version`. Restoring a backup from an older release upgrades it too: `restore_completed` on the same day marks that.
- **Setup funnel**: `setup_started`, then `setup_completed`, then a heartbeat two days later. `install_failed` and `requirements_failed` say where it stopped. An install that starts fresh sends `start_fresh_completed` and then a second `setup_completed`. A restore can give a new install the ID stored in the backup: `restore_completed` with `into_fresh_install` marks it, so do not count the old ID as a new install or the first ID as a church that left. `unconfigured_id` links events sent before the install had its ID.
- **Install channel**: use the first `install_source` seen for an install ID. Starting fresh clears the database, and the value with it.
- **Errors**: group `log_error` by `message`, `exception_class`, `exception_file` and `exception_line`. An upgrade failure is in `upgrade_failed` only.

## Shared properties

`baseProperties()`: `$lib`, `crm_version`, `install_profile`, `locale`, `timezone`, `php_version`, `memory_limit_mb`, `os_family`, `install_path_type`, and when known `church_country`, `install_source`, `container`, `database_engine`, `database_version`.
`lifecycleProperties()`: base plus `setup_locale` when set. Every event is sent with `$process_person_profile = false`, `$geoip_disable = true`, `ip=0`, and `distinct_id` = the install ID. Every event carries `crm_version` and `install_profile`. Installs with profile `test` send nothing.

## Levels

- **every level** — sent at `default` and `full`.
- **full** — only when the admin opts in to the `full` tier.
- `heartbeat` includes `people_bucket` and `families_bucket` at both levels when available. Each is a range (`0`, `1-50`, `51-200`, `201-500`, `501-1000`, `1001-5000`, `5000+`); no individual person or family record is sent.

## Events

| Event | Trigger | Properties (beyond shared) | Level | Dedupe |
|-------|---------|----------------------------|-------|--------|
| `heartbeat` | First request of a day | lifecycle + `telemetry_level`, `active_users_bucket` (`0`, `1`, `2-5`, `6+`; absent when the count is unavailable), people and family ranges when available | every level | One a day |
| `setup_started` | Setup wizard shown | lifecycle + `locale` (rendered locale) | every level | One a day |
| `setup_completed` | Schema built into an empty database by any install method | lifecycle + `setup_method` (`wizard`, `env`, `installer`) + `unconfigured_id` (when it differs from the install ID) | every level | One a day |
| `start_fresh_completed` | Administrator cleared the database to start again | lifecycle | every level | One a day |
| `restore_completed` | Backup restore completed | lifecycle + `into_fresh_install` (boolean) | every level | One a day |
| `import_completed` | Import completed | lifecycle + `import_type` (`people`, `roster`, `finance`) | every level | One a day per type |
| `upgrade_started` | The database upgrade begins, however the new files arrived (in-app, manual, Docker, hosting panel) | lifecycle + `from_version`, `to_version` | every level | One a day per `to_version` |
| `upgrade_completed` | The database reached the installed version | lifecycle + `from_version`, `to_version`, `plugins_installed`, `plugins_active`, `plugins_custom_count` | every level | One a day per `to_version` |
| `upgrade_failed` | An upgrade cannot run or fails | lifecycle + `from_version`, `to_version`, `upgrade_version` (the step that failed), `failure_reason` (`database_below_minimum`, `files_not_replaced`, `no_upgrade_path`, `script_interrupted`, `sql_error`, `other`), `upgrade_script` when a repo-relative path, `database_error` for `sql_error` (cut at the first quoted value) | every level | One a day per from-version and reason |
| `version_mismatch` | Page shown because the database is newer than the files | lifecycle + `db_version`, `mismatch_state` (`database_newer`) | every level | One a day per database version |
| `install_failed` | First install fails | lifecycle + `failure_reason` (fixed codes, else `other`), `database_error_code`, database properties | every level | One a day per install and `failure_reason`, from the setup wizard and the standalone error pages alike. Count churches that never finished setup by install ID; raw event counts are attempts |
| `setup_checks_bypassed` | Setup completed past failed system checks | lifecycle + `failed_checks` | every level | One a day |
| `requirements_failed` | Requirements check fails before config loads | lifecycle + `failed_requirements` | every level | One a day per set of failures |
| `install_gaps` | Missing or changed release files, unmet checks | lifecycle + `missing_files`, `changed_files`, `unmet_checks` | every level | One a day per install |
| `update_notice_shown` | Header update notice rendered | `$lib`, `crm_version`, `available_version`, `is_admin` | every level; not `test` or `demo` profiles | Caller: once per user session per version |
| `update_notice_clicked` | Notice followed | as above + `target` (`upgrade`, `release_notes`) | every level; not `test` or `demo` profiles | None |
| `log_error` | Application log record at Warning or above | base + `level`, `message` (the fixed text of the message; numbers become `#`); `route_pattern` and `required_role` for "User lacks required role"; at Error or above with a logged exception, `exception_class`, `exception_file`, `exception_line`, `exception_trace` (file and line of the first 20 frames, no arguments). Code from a community plugin that does not match the approved registry, and any file outside `src/`, is sent as `plugin` | every level | One a day per level, message and exception class, file and line. Records with context `telemetry => false` are not sent: a signed-out visit, and upgrade failures that `upgrade_failed` already explains |
| `fatal_error` | PHP stops on a fatal error | base + `error_type`, `message`, `file`, `line`. An uncaught application exception sends its class only; PHP's own errors keep their text | every level | One a day per error, file and line |
| `database_failed` | An error page is shown because the database cannot be reached | see Standalone error pages | every level | One a day per install and reason |
| `page_not_found` | A request for a page that does not exist, signed in or out (old bookmarks included). Missing `.js` and `.css` files are not sent | base + `path` (only the app's own route folders kept, such as `people` or `admin`; numbers `{id}`; anything else, including names and phone numbers, `{other}`; no query string, host or fragment; at most six segments) + `from_same_install` (boolean: the referrer names this install's host; the referrer itself is never sent) | every level | One a day per cleaned path and referrer flag; at most 50 a day per install |
| `install_failed` with `failure_reason` `missing_vendor` | The missing-`vendor` page is shown (standalone, no autoloader) | as `install_failed` | every level | One a day per install and reason |
| `page_view` | Route rendered | base + `route` (route pattern with numeric IDs as `{id}`) | full | None |
| `$exception` | Uncaught browser error | shared properties, browser and system name and version, page path with IDs masked, error type and stack position. Text is kept only for `TypeError`, `ReferenceError` and `RangeError`, without quoted values. `SENT_PROPERTIES` in `webpack/telemetry.js` lists everything allowed | every level; not `test` profile | PostHog client |

## Standalone error pages

`php-error.php`, a broken config, and `Bootstrapper::systemFailure()` send through `standaloneReportInstallFailure()` in `src/errors/template.php`. A reason that starts with `database_` is `database_failed`; every other reason is `install_failed`. The page cannot load configuration, so the payload is the context on disk and in the process:

`failure_reason`, `php_version`, `crm_version` (from `composer.json`), `install_profile`, `$lib`, `$geoip_disable`, `$process_person_profile`.

When the page can see them: `install_source` (the `CHURCHCRM_INSTALL_SOURCE` environment value), `container` (`docker` when `/.dockerenv` exists, otherwise `podman` when `/run/.containerenv` exists), and `database_error_code` (the MySQL error number the caller passes).

`install_profile` uses the same test override, CI, git checkout, development system ID, and Softaculous demo-host rules as `TelemetryService::installProfile()`. Profile `test` sends nothing. Each reason is sent once per UTC day per install and release; a failed or rejected delivery is retried by the next error page.
