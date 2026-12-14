# Install flow contract

How a ChurchCRM install comes into being, and which part of the system owns
each step. This split is deliberate; changes that move a responsibility from
one side of it to the other need a design discussion first.

## Setup writes Config.php, nothing else

The setup wizard (`src/setup/`) validates the server requirements and the
database connection, then writes `Include/Config.php`. That is its whole job.

- Setup makes no decision based on the database's contents. It does not check
  whether the database is empty, and it never refuses an install because the
  database already has tables.
- Setup copy never suggests emptying a database. A database that cannot be
  used at all is a connection problem, and the wizard reports it as one.

## The bootstrap prepares the database

On the first load after Config.php exists, the bootstrap and upgrade path
own the schema: creating it on an empty database, and recreating or upgrading
it when an existing database needs it. All database preparation lives there,
never in setup.

## Reconnecting is re-running setup

An existing install that loses Config.php (or replaces its container without
the config) recovers by pointing setup at its existing database. Setup writes
a fresh Config.php and the bootstrap picks the existing data back up. This is
a supported path, and setup changes must not break it.
