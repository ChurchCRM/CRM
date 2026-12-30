# Large-dataset upgrade benchmark

Run the benchmark with:

```sh
npm run benchmark:upgrade:large
```

The command starts a throwaway MariaDB 10.11 container on `127.0.0.1:33318`, loads the repository's ChurchInfo 1.3.1 fixture into isolated benchmark databases, and executes the registered upgrade files in order. It creates the large synthetic data at the 7.8.0 checkpoint, runs the 7.8.0-to-current path twice, then repeats that recent path from a separate clean checkpoint. It reports each SQL statement and file duration, including each statement a PHP migration file runs.

Pick the database engine with `--image`:

```sh
node tests/php/benchmark/benchmark-large-upgrade.js --image mysql:8.4
```

The image must already be on the machine (`docker run --pull never`); the command never downloads one. `mariadb:<tag>` and `mysql:<tag>` images are accepted. Set `UPGRADE_BENCHMARK_PORT` when host port 33318 is occupied.

The harness mirrors the order in `upgrade.json`. Like `UpgradeService`, it runs `LegacyZeroDateRepair` before the first upgrade file, and it connects with the application's own connection settings (`Bootstrapper`), so the measured path runs in the application's SQL mode. It invokes the PHP migration files after initializing the application. It does not run the web request loop: timing each SQL statement requires the harness to execute the same SQL statements individually.

The oldest included fixture is ChurchInfo 1.3.1; the repository has no 1.2.14 dump. The timing report focuses on 7.8.0-to-current and does not claim an exact 1.2.14 starting-schema run.

The command starts only its own database container and leaves running ChurchCRM stacks alone. Other running stacks share the host's CPU and disk, so stop the ones you own for a clean measurement and record the ones that stayed up.

Requirements: Docker, PHP extensions from `npm run env:check -- php`, and installed PHP dependencies (`npm run build:php`).

The harness uses a temporary `src/Include/Config.php` to initialize ChurchCRM for PHP migrations. Start from a checkout without an existing `src/Include/Config.php`. The command removes the temporary config and the database container when it exits, including after Ctrl+C.

## Timing report — 2026-12-28

The measured checkout was package version 7.10.0 (`master` at `c373005b18`). PHP was 8.4.14; Docker Desktop ran with 12 CPUs and 16 GiB on Apple silicon. Three other ChurchCRM test stacks, the main development stack and unrelated containers were running during every run, so the absolute numbers carry host noise; compare engines and files, not single milliseconds.

| Engine | Reported version |
|---|---|
| MariaDB 10.11 | `10.11.19-MariaDB-ubu2204` |
| MariaDB 11.4 | `11.4.13-MariaDB-ubu2404` |
| MariaDB 11.8 | `11.8.9-MariaDB-ubu2404` |
| MySQL 8.0 | `8.0.46` |
| MySQL 8.4 | `8.4.13` |

Every run completed through 7.10.0, and the post-upgrade `UpgradeService` check and core table count smoke check passed.

The synthetic generator is deterministic and contains no real church data. Counts at the 7.8.0 checkpoint:

| Table | Rows |
|---|---:|
| `family_fam` | 9,000 |
| `person_per` | 25,000 (every tenth person has no family) |
| `pledge_plg` | 400,000 (200,000 groups, each holding a pledge and a payment) |
| `pledge_denominations_pdem` | 200,000 |
| `email_log_eml` | 500,000 |
| `event_attend` | 100,000 |
| `note_nte` | 50,001 (half person notes, half family notes, plus one fixture row) |

### 7.9.3 legacy schema parity

`7.9.3-legacy-schema-parity.php` turns the legacy `0` "no family" and "no person" values into `NULL` on the people and note tables. Seconds per statement, as the range over two full runs and the separate 7.8.0-to-current run:

| Statement | MariaDB 10.11 | MariaDB 11.4 | MariaDB 11.8 | MySQL 8.0 | MySQL 8.4 |
|---|---:|---:|---:|---:|---:|
| `ALTER TABLE person_per MODIFY per_fam_ID ... NULL` | 0.09–0.10 | 0.09–0.10 | 0.09 | 0.26–1.94 | 0.21–0.25 |
| `UPDATE person_per SET per_fam_ID = NULL WHERE per_fam_ID = 0` (about 2,500 rows) | 0.02 | 0.02–0.03 | 0.02 | 0.05–0.42 | 0.05 |
| `ALTER TABLE note_nte MODIFY nte_per_ID ... NULL` | 0.07–0.08 | 0.07–0.08 | 0.07–0.08 | 0.23–1.43 | 0.16–0.49 |
| `UPDATE note_nte SET nte_per_ID = NULL WHERE nte_per_ID = 0` (about 25,000 rows) | 0.06–0.07 | 0.07 | 0.06–0.07 | 0.16–0.50 | 0.12–0.38 |
| `UPDATE note_nte SET nte_fam_ID = NULL WHERE nte_fam_ID = 0` (about 25,000 rows) | 0.06–0.07 | 0.07–0.08 | 0.06–0.07 | 0.16–1.06 | 0.11–0.13 |
| Whole file | 0.33–0.36 | 0.35–0.38 | 0.33–0.35 | 1.00–5.87 | 0.72–1.34 |

The other parity statements touch small tables and each stayed under 0.01 seconds on MariaDB, 0.03 seconds on MySQL 8.4 and 0.18 seconds on MySQL 8.0.

Lock windows use the statement wall time as the upper bound: each statement runs in autocommit, and the `ALTER TABLE ... MODIFY` statements rebuild the table while holding its metadata lock. The harness does not collect concurrent-session lock waits. The longest hot-table window was the `person_per` rebuild at 1.94 seconds on MySQL 8.0; on MariaDB every window stayed under 0.11 seconds. No parity statement needs chunking.

MySQL 8.0 varied most between runs (1.00–5.87 seconds for the parity file). The three runs upgrade identical data, so that spread is host load, not data size.

### Recent path per file

Seconds for the files that dominate the 7.8.0-to-current path, as the range over the three runs:

| Upgrade file | MariaDB 10.11 | MariaDB 11.4 | MariaDB 11.8 | MySQL 8.0 | MySQL 8.4 |
|---|---:|---:|---:|---:|---:|
| `LegacyZeroDateRepair` at the 7.8.0 checkpoint | 0.20 | 0.22 | 0.21 | 0.30 | 0.24 |
| `7.8.1.sql` | 14.4–14.5 | 14.7–14.8 | 14.1–14.2 | 8,856–9,285 | 7,756–8,032 |
| `7.8.5-email-log-cascade.sql` | 5.0 | 5.0–5.1 | 4.4–4.5 | 7.2–11.9 | 7.0–7.4 |
| `7.9.3-legacy-schema-parity.php` | 0.33–0.36 | 0.35–0.38 | 0.33–0.35 | 1.00–5.87 | 0.72–1.34 |
| `7.10.0-builtin-roles.sql` | 0.05 | 0.05–0.06 | 0.05–0.06 | 0.17–0.91 | 0.09–0.12 |
| Whole 7.8.0-to-current path | 23.9–24.1 | 24.4–24.7 | 23.0–23.2 | 8,895–9,305 | 7,772–8,049 |

### `7.8.1.sql` on MySQL

Seconds for the three large statements in `7.8.1.sql`:

| Statement | MariaDB 10.11 | MariaDB 11.4 | MariaDB 11.8 | MySQL 8.0 | MySQL 8.4 |
|---|---:|---:|---:|---:|---:|
| Denomination rekey `UPDATE pledge_denominations_pdem ... JOIN` | 5.4 | 5.4 | 5.2 | 8,843–9,267 | 7,745–8,011 |
| Payment rekey `UPDATE pledge_plg ... JOIN` | 7.1–7.3 | 7.2–7.3 | 7.0 | 8.6–8.9 | 6.6–6.9 |
| `UPDATE email_log_eml SET eml_Attempts = 1 ...` | 1.6 | 1.8–1.9 | 1.7 | 4.3–7.8 | 3.4–13.8 |

The denomination rekey joins `pledge_denominations_pdem.pdem_plg_GroupKey` (`utf8mb4`, the table's 7.6.4 definition) to a grouped read of `pledge_plg.plg_GroupKey`, which an upgraded database still holds as `utf8mb3` until `7.8.7-remaining-utf8mb4.sql`. MySQL cannot use `pdem_groupkey_idx` across the two character sets, so it scans the denomination table once per rekeyed group. With the two columns in one character set, MySQL looks each group up by key and the same statement took 6.5 seconds. MariaDB is not affected.

The cost grows with rekeyed groups times denomination rows: about 0.2 microseconds per pair on this host. The benchmark is the worst case on both factors. Every synthetic group holds both a pledge and a payment, which in real data happens only for the GroupKey collision #10725 repaired, and the denomination table holds 200,000 rows, while a real database reaching 7.8.1 has only the cash counts recorded since 7.6.4. A database with 500 colliding groups and 1,000 denomination rows needs about 0.1 seconds.

No upgrade SQL was changed. Changes to the measured statements belong in separate work with before/after runs of this command.
