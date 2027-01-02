# Developing ChurchCRM

This guide is the starting point for contributors changing the ChurchCRM core application. User and administrator instructions belong on [docs.churchcrm.io](https://docs.churchcrm.io).

## Get the code (fast clone)

The full Git history is over 3 GB, mostly old screenshots and compiled translation
files. The current code is under 100 MB. Don't use a plain `git clone`. Use one
of these instead:

```bash
# Recommended: complete commit history, old file versions download only when needed
git clone --filter=blob:none https://github.com/ChurchCRM/CRM.git

# Fastest: latest commit only
git clone --depth 1 https://github.com/ChurchCRM/CRM.git
```

If you're contributing from a fork, use the same flags with your fork's URL.
Both kinds of clone work normally for branching, committing, pushing, and opening
pull requests. To fill in the full history of a `--depth 1` clone later, run
`git fetch --unshallow`.

Just installing ChurchCRM? You don't need Git. Download the
[latest release](https://github.com/ChurchCRM/CRM/releases/latest) or follow the
[installation guide](https://docs.churchcrm.io).

## Windows (WSL2 + Docker)

On Windows, develop inside WSL2 and run the tools in the dev container. Node,
PHP and Composer come from the image.

1. Install WSL2 with Ubuntu. In PowerShell as administrator, run the command
   below, restart if asked, then open Ubuntu and create your Linux user.

   ```powershell
   wsl --install -d Ubuntu
   ```

   If the Ubuntu download stalls, rerun the install command with `--web-download`.

   On images without the Microsoft Store (Windows LTSC, some CI images),
   `wsl --install` can print nothing and never return. Enable
   `Microsoft-Windows-Subsystem-Linux` and `VirtualMachinePlatform` first
   (`dism /online /enable-feature /featurename:<name> /all`), restart, then
   import the distribution from the
   [Ubuntu cloud image](https://cloud-images.ubuntu.com/wsl/releases/)
   with `wsl --import`; that path needs no Store download.

2. Install [Docker Desktop](https://docs.docker.com/desktop/setup/install/windows-install/).
   Keep **Settings > General > Use the WSL 2 based engine** on, and turn on your
   distribution under **Settings > Resources > WSL Integration**.

   On Windows builds below Docker Desktop's minimum, install
   [Docker Engine and the Compose plugin in Ubuntu](https://docs.docker.com/engine/install/ubuntu/)
   and [give your Ubuntu user access to Docker](https://docs.docker.com/engine/install/linux-postinstall/).
   Run `docker compose version` in Ubuntu to verify Compose is available. Run the
   remaining commands in the Ubuntu terminal.

3. Clone into the Linux filesystem, such as your home directory, not under
   `/mnt/c`. Files under `/mnt/c` are much slower to use from Linux, and a
   checkout made with Git for Windows can have CRLF line endings.

   ```bash
   mkdir -p ~/projects
   cd ~/projects
   git clone --filter=blob:none https://github.com/ChurchCRM/CRM.git
   cd CRM
   ```

4. Start the [dev stack](docker/docker-compose.dev.yaml) and build the project.
   The first run downloads images and dependencies, and ends with lint.

   ```bash
   bash scripts/dev/setup-dev.sh --docker
   ```

   Then open `http://localhost`, choose **Staff login**, and sign in with
   `admin` / `changeme`. If Docker Engine runs inside Ubuntu, keep the Ubuntu
   terminal open while using the stack from Windows. To stop the stack and
   start it again later:

   ```bash
   docker compose -f docker/docker-compose.dev.yaml stop
   docker compose -f docker/docker-compose.dev.yaml up -d
   ```

5. Before pushing, run lint in the container:

   ```bash
   docker compose -f docker/docker-compose.dev.yaml exec -T --user "$(id -u):$(id -g)" \
     -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp webserver bash -c \
     'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run lint'
   ```

   `Setup/SetupTokenTest.php` currently expects `src/Include/Config.php` to be
   absent. Docker setup creates that file before lint runs, so this test can
   fail during setup and when running lint against the configured checkout.

   If `command -v npm` points under `/mnt/`, Git hooks may pick up Windows npm.
   Use a Linux-only `PATH` when committing so the hook can use the container.

### Native Windows

Use the container for setup, builds, tests and full lint. Individual Biome
checks can run on a fresh Windows checkout. Full lint also runs PHP and shell
script tests. Check the [Windows contributor support tracker](https://github.com/ChurchCRM/CRM/issues/13127)
for known native Windows failures.

## Shared environment setup

Humans, CI, and coding agents use the same commands. Run setup while network
access is available, then retain dependencies and images for offline work.
Setup does not change application behavior or install real church data.

### Choose a setup path

| Path | Host prerequisites | Command |
| --- | --- | --- |
| Native build and PHP tests | Git, Bash, Node 24/npm, PHP 8.4+, Composer | `bash scripts/dev/setup-dev.sh` |
| Container build and PHP tests | Git, Bash, running Docker Engine and Compose v2 | `bash scripts/dev/setup-dev.sh --docker` |
| Native build and integration stack | Native prerequisites plus Docker Engine/Compose v2, curl, Cypress OS libraries | `bash scripts/dev/setup-dev.sh --integration` |

The container path provisions PHP, Composer, and Node using the existing
[docker/Dockerfile.churchcrm-apache-php8](docker/Dockerfile.churchcrm-apache-php8)
and [dev Compose stack](docker/docker-compose.dev.yaml). It leaves the dev stack
running. Run its tools inside the container (see below).

To skip the local image build, use the public prebuilt dev image from GHCR.
Docker selects the native Linux architecture (`amd64` or `arm64`) automatically.
No registry login is required.

```bash
docker pull ghcr.io/churchcrm/crm-dev:latest
bash scripts/dev/setup-dev.sh --docker-prebuilt
```

The setup command pulls the image, tags it for the existing dev Compose stack
and `pr-check.sh`, then installs the checkout's dependencies inside it. Use
`--docker` to rebuild locally when changing the Dockerfile or Apache configuration.

Native setup uses the host's installed runtimes; it never changes OS repositories or uses sudo to
replace them. Missing prerequisites stop setup with a diagnostic.

Editors that support dev containers, such as VS Code with the Dev Containers
extension, can run the container path for you: open the checkout and choose
**Reopen in Container**. [.devcontainer/devcontainer.json](.devcontainer/devcontainer.json)
starts the same dev stack, runs the same setup inside it, and opens a terminal
in the workspace as the `vscode` user, where `npm run lint`, the build and the
PHP tests run directly. Commands that drive Docker, such as
`bash scripts/dev/pr-check.sh` and the `npm run docker:*` scripts, run from a
terminal on the host. The first start takes several minutes. On Windows, open
it from a clone inside WSL2, not under `C:\`.
If the container fails to start with `address already in use`, another program
holds one of the stack's ports (80, 3306, 1025, 8025), such as a local MySQL or
web server. Stop it, or set `WEBSERVER_PORT`, `DATABASE_PORT`, `MAILSERVER_PORT`
or `MAILSERVER_GUI_PORT` in the environment your editor starts from, then
rebuild the container.

Native setup runs locked `npm ci`, the full build (Composer dependencies, ORM,
frontend, signatures), locked PHP test tooling, PHP readiness checks, and lint. It explicitly defers the
Cypress download to integration setup. Integration setup installs Cypress,
retries a failed download once with `--force`, verifies the executable/OS
libraries, builds/pulls the existing test images, starts services, and checks
readiness. It fails if any step fails. Install browser OS libraries through your
OS package manager before integration setup; the script does not elevate privileges.

Use a disposable checkout. Setup's Docker paths write `src/Include/Config.php`
using [docker/Config.php](docker/Config.php). The local placeholders in
[docker/.env](docker/.env) are database `churchcrm`, user `churchcrm`, password
`changeme`, host `database:3306` inside Docker. They are development fixtures.

PHP requirements come from [src/composer.json](src/composer.json): PDO, bcmath,
curl, fileinfo, filter, gd, gettext, iconv, mbstring, session, zip, zlib.
The [installer](src/ChurchCRM/Service/AppIntegrityService.php) also checks UTF-8
PCRE, Phar, SimpleXML, GD functions, rewriting, and writable Include/Images
(including Person/Family) directories. The image supplies pdo_mysql for the ORM,
XML, exif, intl, and OPcache too. Check the web user's permissions separately
from CLI PHP. Versions are defined by `.nvmrc`, `package.json`, and
`src/composer.json`; CI uses PHP 8.4.

### Check readiness without installing anything

These checks run before application tests and work without internet access:

```bash
npm run env:check -- static
npm run env:check -- php
npm run env:check -- integration
npm run env:check -- integration --services
```

| Mode | Checks |
| --- | --- |
| `static` (default) | Node version, Git, PHP version, Composer, Biome and TypeScript executables |
| `php` | Static checks plus required extensions, application autoloader, PHP test runner, both Composer projects' platform requirements |
| `integration` | PHP checks plus Docker daemon, Compose, Cypress verification, built frontend and signatures |
| `integration --services` | Also running test services, database health, HTTP login page |

Every failed check prints a remedy and exits nonzero. Passing means these
prerequisites are available, not that tests pass or dependency caches match a
changed lockfile. After changing lockfiles, rerun setup online. Use `npm run lint`,
`npm run build:php:validate`, `npm run test:php`, and focused Cypress specs for
verification. Fast PHP tests need both vendor trees and no running stack.
PHP/Composer are needed for full lint, which validates both Composer locks and runs
the fast PHP suite. Package layout, focused commands and isolated database/HTTP
tests are documented in [tests/php/README.md](tests/php/README.md).

For the container path, run the same checks and tests inside the dev image as
your own user, so the files they write stay yours:

```bash
docker compose -f docker/docker-compose.dev.yaml exec -T --user "$(id -u):$(id -g)" \
  -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp webserver bash -c \
  'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run env:check -- php && npm run test:php'
```

`npm run docker:dev:build` and `npm run docker:dev:watch` run the build the same way.
With no Node on the host, the git hooks run `npm run lint` in this container.

Use the native integration path for host-side Cypress. The dev and test stacks
share default ports; stop one before starting the other. `--services` checks the
test Compose project, not the dev stack. Docker's CLI alone is insufficient;
the executing user must have access to a running daemon.

### Services and offline sessions

The existing test stack runs Apache with rewriting, MariaDB 10.11, and Mailpit v1.
On a fresh database it loads `src/mysql/install/Install.sql`, then
`cypress/data/seed.sql`, and waits for DB health before starting the webserver.
Open `http://localhost` with local test login `admin` / `changeme`.
Mailpit captures SMTP at `mailserver:1025` and exposes its inbox on port 8025.
Host-side Cypress uses database `127.0.0.1:3306` by default. See
[docker/README.md](docker/README.md) for profiles and port overrides;
`CYPRESS_BASE_URL` selects the HTTP target when using a non-default port.

Keep `node_modules/` (including dev/optional packages), `src/vendor/`, built
assets/signatures, Cypress's binary cache, and Docker images between setup and
offline work. Repeat readiness checks after resuming; services may need restarting
with `npm run docker:test:start`. Lockfile/image/runtime changes can require a
new online setup. No readiness check fetches missing packages.

`npm run docker:test:reset:db` destroys and recreates only the disposable fixture
database. Stop with `npm run docker:test:stop`; `docker:test:down` removes volumes.
For Playwright captures, use the separate worktree/project in
[marketing-visuals-pipeline.md](.agents/skills/churchcrm/marketing-visuals-pipeline.md)
with the main stack stopped (one ChurchCRM stack runs at a time),
and prepare Chromium plus OS libraries online with `npm run marketing:install`.

## Services

After `npm run docker:test:start`, the test environment provides:

| Service | URL | Purpose |
|---|---|---|
| ChurchCRM | `http://localhost` | Application under development |
| Mailpit | `http://localhost:8025` | Captured test email |

The default ChurchCRM login is `admin` / `changeme`. Change it in any real deployment.

After a demo import on a fresh install, `/portal/login` has a button for each demo member.

## Typical development loop

```bash
# Start the test environment
npm run docker:test:start

# Rebuild PHP and frontend assets
npm run build

# Run static checks
npm run lint

# Run the complete Cypress suite
npm run test

# Stop the test environment while keeping its volumes
npm run docker:test:stop
```

PHP changes are bind-mounted and normally require only a browser refresh. After changing JavaScript, TypeScript, or CSS, run `npm run build:frontend`.

### Debugging PHP

Xdebug is installed in the dev image but off by default. To step-debug, set `XDEBUG_MODE="debug"` in `docker/.env`, restart the dev stack, and in VS Code install the PHP Debug extension and start **Listen for Xdebug (dev container)** from `.vscode/launch.json`, then load the page. Breakpoints in `src/` map to `/var/www/html` in the container.

### Focused tests

```bash
npm run test:api
npm run test:ui
npx cypress run --config-file cypress/configs/docker.config.ts \
  --spec "cypress/e2e/path/to/example.spec.js"
```

Use the smallest relevant test while developing, then run the broader required checks before opening a pull request. See [`cypress/README.md`](cypress/README.md) for test organization and [`docker/README.md`](docker/README.md) for the test and CI container profiles.

## Useful commands

| Command | Purpose |
|---|---|
| `npm run build` | Build PHP dependencies and frontend assets |
| `npm run build:php` | Validate PHP and install Composer dependencies |
| `npm run build:frontend` | Build JavaScript and CSS assets |
| `npm run docker:test:start` | Start the local test services |
| `npm run docker:test:setup` | Start the test services as a new install: empty database, no `Config.php` |
| `npm run docker:test:logs` | Follow test-service logs |
| `npm run docker:test:login:web` | Open a shell in the web container |
| `npm run docker:test:reset:db` | Rebuild the test database: `Install.sql`, then `cypress/data/seed.sql` |
| `npm run docker:test:reset:db:clear` | Empty the test database and remove `Config.php`, so `http://localhost` opens the setup wizard (database host `crm-database`, name and login from `docker/.env`). `docker:test:start`, then `docker:test:reset:db`, restores the seeded site |
| `npm run docker:dev:start` | Start the development stack (PHP/Composer/Node all available in-container) |
| `npm run docker:dev:build` | Run `composer install` + the full `npm run build` inside the development container |
| `npm run docker:dev:watch` | Run `webpack --watch` inside the development container |
| `npm run lint` | Run the repository's static checks |
| `npm run test` | Run all Cypress tests |

`package.json` is the source of truth for available commands.

## Repository map

| Path | Contents |
|---|---|
| `src/` | PHP application and runtime assets |
| `src/ChurchCRM/` | Domain models, services, utilities, and generated Propel classes |
| `src/api/` | API application and routes |
| `src/<module>/` | MVC modules (`admin`, `people`, `system`, …): `index.php`, `routes/`, `views/` |
| `orm/schema.xml` | Propel database schema source |
| `cypress/e2e/` | End-to-end API and UI tests |
| `docker/` | Development, test, and CI container definitions |
| `.agents/skills/` | Task-specific instructions for coding agents |

## Development rules

- Use Propel ORM for application database access. Schema changes start in `orm/schema.xml` and require a versioned migration.
- Put reusable business logic in service classes rather than route handlers or templates.
- Use Slim patterns for new routes and pages.
- Use Tabler and Bootstrap 5 components for UI work.
- Wrap user-visible text with the project localization helpers.
- Add or update tests with every behavior change.
- Link pull requests to an open issue.
- Keep secrets, production data, and real personal information out of commits.

Detailed, task-specific guidance is indexed in [`.agents/skills/churchcrm/SKILL.md`](.agents/skills/churchcrm/SKILL.md). Load only the guidance relevant to the work being performed.

## Database changes

1. Update `orm/schema.xml`.
2. Add the corresponding versioned migration under `src/mysql/upgrade/` and register it in `src/mysql/upgrade.json`.
3. Regenerate Propel models when required:

   ```bash
   npm run build:orm
   ```

4. Update `src/mysql/install/Install.sql`. `cypress/data/seed.sql` holds test data only and changes only when a spec needs a row (`.agents/skills/churchcrm/ci-test-infrastructure.md`).
5. Test both an existing installation upgrade and a fresh installation.

Make schema changes in `orm/schema.xml`; generated Propel model files are build output.

## Before opening a pull request

1. Confirm the pull request is linked to an issue.
2. Run the build appropriate to the change.
3. Run the PR check against the running stack. It runs lint, the Cypress specs your branch changes (add others with `--spec`), and screenshots of the pages you name in light and dark at desktop, tablet and phone width. It prints the Validation block for the pull request:

   ```bash
   bash scripts/dev/pr-check.sh --spec cypress/e2e/ui/a.spec.js --page /people/dashboard
   ```

   With Node on the host this runs `node scripts/dev/pr-check.js`; with only Docker on Linux or macOS it runs that script in the dev image, which carries the docker CLI. On Windows, run it from WSL 2. Specs and screenshots run from the Cypress and Playwright images on the host network; on Docker Desktop, turn on host networking in Settings → Resources → Network. Screenshots land in `pr-screenshots/` (git-ignored).
4. Review application and PHP logs for unexpected errors.
5. Update user documentation when behavior visible to users changes.
6. Complete the repository pull-request template and paste the Validation block.

Read [`CONTRIBUTING.md`](CONTRIBUTING.md) for contribution policy and community expectations.

## Getting help

- Use [GitHub Issues](https://github.com/ChurchCRM/CRM/issues) for confirmed bugs and planned work.
- Use [Discord](https://discord.gg/tuWyFzj3Nj) for contributor questions and collaboration.
- Use [docs.churchcrm.io](https://docs.churchcrm.io) for installation, administration, and product usage.
