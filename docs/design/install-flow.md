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

## Container installs supply Config.php

The Docker production stack writes Config.php from its environment on every
start, so replacing or upgrading a container never reopens setup. This needs
an Apache image from 7.9.0 on; older images ignore the variables. Any
container-based install keeps Config.php outside the container.

## Reconnecting is a recovery path

Setup is unauthenticated while Config.php is missing: anyone who reaches the
site can point it at a database. An install that has lost Config.php recovers
by pointing setup at its existing database, with the site unreachable from
untrusted networks until setup finishes. Setup writes a fresh Config.php and
the bootstrap picks the existing data back up. Docs present this as incident
recovery, never as a routine step, and setup changes must not break it.
