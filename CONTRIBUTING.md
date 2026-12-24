# How to Contribute to ChurchCRM

ChurchCRM is built by volunteers and a small maintainer team, and this page is the whole workflow in one place. Work starts as an issue: anyone can report a problem, maintainers shape it into an agreed task with clear acceptance checks, and a contributor claims it before coding. Pull requests run automated checks, get a human review that blocks only on real harm, and merge into the next release once the checks pass. Some of the help you will meet along the way is automated, and this guide says plainly which parts, so you always know what is happening and who decides.

**You don't need to write code to make a meaningful contribution.** The project needs people who improve the product, documentation, translations, testing, design, and community experience.

## How work moves

- **Report.** Anyone can open an issue. You usually get a first response within a day.
- **Shape.** A maintainer checks for existing work, agrees the outcome and acceptance checks with you, and settles any design or security questions. See the [issue readiness guide](docs/contributing/issue-readiness.md).
- **Claim.** Comment on the issue to claim it before you code, so two people never build the same thing.
- **Build.** Open a pull request from a fork. Start it as a draft while you work.
- **Review and merge.** Automated checks run, a human reviews, and a maintainer merges. Merged work ships in the next release, and the person who reported the issue gets a note when it ships.

Timers keep work from going quiet:

- After 45 days with no reply, an issue gets a check-in asking if it is still needed. If nobody answers within 14 more days, it closes. Issues labeled `Security`, `security-delete-required`, `Epic`, or `good first issue` never close this way.
- A claimed issue gets a check-in after a week of silence. After three weeks, it goes back to the pool for someone else.
- For how work moves from report to release, and what *approved*, *ready*, and *scheduled* mean, see the [feature lifecycle guide](docs/contributing/feature-lifecycle.md).

## Finding work

Labels tell you what kind of help an issue is asking for:

- **`help wanted`** means the project wants outside help on a clear, agreed task. Some experience helps, and a maintainer will shepherd your pull request.
- **`good first issue`** is a smaller subset of `help wanted`, made for newcomers. It is one task that lands in one pull request, written up so you can start cold: current behavior, wanted behavior, where the code lives, and how to check your work. It always carries the `help wanted` label too.
- **`Epic`** is a parent issue that tracks smaller child issues. One contributor can claim a whole epic and work the children in order. Until an epic is claimed, each child can be claimed on its own.
- Bugs are marked with the Bug issue type, not a label.

New to the project? Filter the [open issues](https://github.com/ChurchCRM/CRM/issues) by `good first issue`, or ask on [Discord](https://discord.gg/tuWyFzj3Nj) and a maintainer will point you to something concrete.

Ideas and larger features follow a different path. ChurchCRM can accept a design without scheduling the build. Before opening a large proposal, read the [community feedback policy](docs/decisions/0003-rfc-community-prioritization.md) and check the [RFC portfolio](https://github.com/ChurchCRM/CRM/issues/10550).

## Automation and AI

Some of the help here is automated. This is what it does, and what it never does:

- **Hazel** (the `churchcrm-hazel` bot) is an assistant run by the maintainers. It writes most first responses, applies triage labels, sends the stale and claim check-ins described above, and notifies reporters when their issue ships.
- **CodeRabbit** posts an automated review on pull requests. Treat it as a helpful first read, not a verdict.
- Maintainers also run AI build agents on some fully written-up issues. Those issues carry an `agent:` label. Good first issues are never given to the build agents. They are reserved for people.
- **A human maintainer makes every merge decision.** No bot merges, closes your work on its own judgment, or has the last word in a disagreement.

Using AI tools on your own contribution is welcome:

- Say so in the pull request description. Naming the tool is enough.
- You own the change. You need to understand it, be able to explain it in review, and meet the same testing bar as any other pull request.
- Never submit AI output you have not read and run yourself.

## Your first pull request

1. Fork the repository and make a partial clone of your fork: `git clone --filter=blob:none https://github.com/<you>/ChurchCRM.git`. The full history is over 3 GB.
2. With Docker running: `bash scripts/dev/setup-dev.sh --docker`. The app runs at http://localhost/ (sign in as `admin` / `changeme`), and the commit hook runs the lint gate for you. [DEVELOPING.md](DEVELOPING.md) has the details and a native path.
3. Make the change on a branch, with a Cypress spec for any behavior change.
4. Run `bash scripts/dev/pr-check.sh --page /the/page/you/changed`. It runs lint and your changed specs, takes the screenshots, and prints the Validation block for your description.
5. Sync your fork if it is behind (`gh repo sync <you>/ChurchCRM`), push, and open a draft pull request. Paste the Validation block and attach the important screenshots.
6. Pull request CI runs on the draft without its Cypress groups. When it is green and the work is done, mark the pull request Ready; that starts the Cypress groups. CodeRabbit's review is a first read: fix what is real and say so on the thread.

## What a pull request needs

- **Link an issue.** Pull requests that change user-visible behavior (features, bug fixes) must link an open issue. CI, docs, tooling, dependency, and trivial pull requests do not need one; say why in the description.
- **`test-summary` green.** Every pull request runs pull request CI, and its `test-summary` check must pass before merge.
- **Draft means still working.** Draft pull requests skip the Cypress groups. When the work is finished, mark the pull request Ready yourself; that starts them. The full suite also runs on a schedule and gates releases.
- **Stack when changes share code.** If your change builds on another open pull request, or touches the same code as one, open yours against that pull request's branch instead of master, and say so in the description (for example: part 2 of 2, base: the other branch). Stacking keeps shared code written once and avoids merge conflicts later. Independent changes stay as separate pull requests against master.
- **A Cypress spec for behavior changes.** New or changed behavior needs a Cypress end-to-end spec in the same pull request. A PHP test is added only for an assertion a Cypress spec cannot make, such as a pure function, a security property that is not an HTTP status, or upgrade mechanics; the [PHP tests README](tests/php/README.md) states the rule.
- **Screenshots for UI changes.** Attach desktop screenshots, plus tablet or phone where it matters, and say in the description what you tested, including light and dark themes.
- **Review blocks only on harm.** Reviewers block a merge only for data loss, wrong money, a workflow a church cannot complete, or a security or permission regression. Style preferences are suggestions, not blockers. [What maintainers look for](docs/contributing/pr-review.md) has the full list.
- On merge, automation stamps the release milestone on the pull request and its issues. You do not need to set milestones yourself.

## Ways to help without code

| Your skill | How you help |
|------------|-------------|
| **QA tester** | Find bugs, test new features, validate fixes |
| **Translator** | Translate ChurchCRM into your language |
| **Documentation writer** | User guides, admin docs, developer documentation |
| **Writer / content creator** | Blog posts, tutorials, case studies |
| **Designer** | UI/UX improvements, logo work, social graphics |
| **Community helper** | Answer questions on Discord and GitHub |
| **Marketer** | Help churches discover ChurchCRM |

- **Test.** Try common workflows on the [live demo](https://churchcrm.io/demo.html?utm_source=github&utm_medium=referral&utm_campaign=github_content&utm_content=crm_contributing_demo) and report what is confusing or broken. The [Bug Reporting Guide](https://docs.churchcrm.io/administration/bug-reporting-and-diagnostics) shows what to include.
- **Translate.** Translations live in this repo, one file per language: `src/locale/i18n/<locale>.json`, keyed by the English text. Edit the value for your language and open a pull request. Missing terms are listed by `npm run locale:missing`. See [Localization for Translators](https://github.com/ChurchCRM/CRM/wiki/Localization-For-Translators).
- **Write docs.** The [documentation site](https://docs.churchcrm.io) is Markdown in the [docs.churchcrm.io repository](https://github.com/ChurchCRM/docs.churchcrm.io), and you can [edit pages in the browser](https://docs.github.com/en/repositories/working-with-files/managing-files/editing-files). Good guides lead with the outcome, the decisions, and the gotchas.
- **Write content.** Blog posts, church testimonials, and tutorials help congregations understand ChurchCRM. Open an issue with the `Documentation` label, or share a draft on [Discord](https://discord.gg/tuWyFzj3Nj).
- **Design.** Screenshots, promotional graphics, social images, and UI feedback all help. Share work on Discord in `#design` or open an issue with the `UI` label.
- **Help the community.** Answer questions on [Discord](https://discord.gg/tuWyFzj3Nj) or GitHub. If you have used ChurchCRM for a while, your experience is valuable.
- **Share.** Reviews on software directories and word of mouth in your church network help other churches find ChurchCRM.

## Developer quick start

1. Make sure you have a [GitHub account](https://github.com/signup/free).
2. Join [Discord](https://discord.gg/tuWyFzj3Nj) and introduce yourself.
3. Clone with `git clone --filter=blob:none` ([why](DEVELOPING.md#get-the-code-fast-clone)), then set up your [development environment](DEVELOPING.md).
4. Using [Claude Code](https://claude.com/claude-code)? Start with [ONBOARDING.md](ONBOARDING.md) for a guided setup and workflow tailored to this project.
5. Claim an issue, build, and open a pull request.

**Build a plugin instead?** Add a feature ChurchCRM does not include yet, without modifying core code. Plugins survive upgrades and can be shared in the community registry. Start with [Creating Community Plugins](https://github.com/ChurchCRM/CRM/wiki/Creating-Community-Plugins). Keep custom features in plugins: upgrades overwrite changes to ChurchCRM source files.

The default development login is `admin` / `changeme`. Change it in any real deployment.

## Code of Conduct

All contributors are expected to follow our [Code of Conduct](CODE_OF_CONDUCT.md). We are a welcoming, respectful community.

Thank you. Every contribution, no matter how small, helps a church somewhere run a little better.
