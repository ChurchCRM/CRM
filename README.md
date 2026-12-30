# ChurchCRM

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="src/Images/churchcrm-logo-paper-blue.svg">
  <source media="(prefers-color-scheme: light)" srcset="src/Images/churchcrm-logo-ink-blue.svg">
  <img src="src/Images/churchcrm-logo-ink-blue.svg" alt="ChurchCRM logo" width="240">
</picture>

ChurchCRM is free, open-source church management software. Churches self-host it to manage people and families, groups, events and attendance, giving, and volunteers, with no per-member fees and no subscription. Your data stays yours.

**[churchcrm.io](https://churchcrm.io/?utm_source=github&utm_medium=referral&utm_campaign=github_content&utm_content=crm_readme_badge)** is the project's home: what ChurchCRM does, who it is for, and how to get it. This repository is the source code, and the fastest way to understand the project is the website.

[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg)](LICENSE)
[![GitHub All Releases](https://img.shields.io/github/downloads/ChurchCRM/CRM/total?color=blue&logo=github)](https://github.com/ChurchCRM/CRM/releases)
[![Latest Release](https://img.shields.io/github/v/release/churchcrm/crm?label=Latest%20Release)](https://github.com/ChurchCRM/CRM/releases/latest)
[![Latest Release Downloads](https://img.shields.io/github/downloads/ChurchCRM/CRM/latest/total?label=latest%20downloads&color=green)](https://github.com/ChurchCRM/CRM/releases/latest)
[![GitHub contributors](https://img.shields.io/github/contributors/churchcrm/crm.svg)](https://github.com/ChurchCRM/CRM/graphs/contributors)

## Try it or install it

- **[Try the live demo](https://churchcrm.io/demo.html?utm_source=github&utm_medium=referral&utm_campaign=github_content&utm_content=crm_readme_demo)**: a private, temporary ChurchCRM instance, created for you to explore. It expires automatically; use fictional data only.
- **[Install ChurchCRM](https://churchcrm.io/install.html?utm_source=github&utm_medium=referral&utm_campaign=github_content&utm_content=crm_readme_install)**: run it on your own hosting with the official installation guidance.
- **[Run it on PikaPods](https://www.pikapods.com/apps/churchcrm)**: one-click managed hosting. PikaPods sets ChurchCRM up for you and handles updates, with no server to run.
- **[Run it with Docker](https://docs.churchcrm.io/installation/docker)**: official `churchcrm/crm` images on Docker Hub, built for amd64 and arm64 from each stable release.
- **[Read the documentation](https://docs.churchcrm.io/?utm_source=github&utm_medium=referral&utm_campaign=github_content&utm_content=crm_readme_docs)**: installation, configuration, administration, and user guides.

Churches use ChurchCRM for the whole flow of church life: **People & families → Groups → Events & attendance → Giving & financial tracking → Volunteers → Reports**. It is translated into many languages by AI, and volunteers correct the translation where it is wrong; see the [translation status](locale/locale-audit.md).

### PHP session storage

Set `session.gc_maxlifetime` in your web server's PHP configuration to at least
the ChurchCRM **Session Timeout (seconds)** setting (`iSessionTimeout`, default
`3600`). PHP can delete idle session files after its configured lifetime, while
ChurchCRM uses its own timeout to sign users out.

ChurchCRM's Docker images set `session.gc_maxlifetime` to `604800` seconds (seven
days). If you set a longer ChurchCRM timeout, raise the PHP value too. On a
manual install, use your hosting control panel or the web server's `php.ini`.
In Docker, mount an override `.ini` file under `/usr/local/etc/php/conf.d/`.
Apply the same retention to any scheduled session cleanup or other PHP apps
that share the session directory, or give ChurchCRM its own `session.save_path`.

## Contributing

Real churches rely on what contributors build here, and new contributors are welcome, however you found the project.

Find work in the issue tracker:

- **[Good first issues](https://github.com/ChurchCRM/CRM/issues?q=is%3Aissue+is%3Aopen+label%3A%22good+first+issue%22)**: small, self-contained, and clearly described. Start here if you are new.
- **[Epics](https://github.com/ChurchCRM/CRM/issues?q=is%3Aissue+is%3Aopen+type%3AEpic)**: bigger projects, claimed whole when you want one substantial project.
- **[Help wanted](https://github.com/ChurchCRM/CRM/issues?q=is%3Aissue+is%3Aopen+label%3A%22help+wanted%22)**: everything else open to contributors.

Claim before you build: comment on the issue, wait to be assigned, and work on one claim at a time. [DEVELOPING.md](DEVELOPING.md) covers getting the code, architecture, builds, and testing; [CONTRIBUTING.md](CONTRIBUTING.md) covers filing issues and submitting pull requests; the docs site has a [contributing guide](https://docs.churchcrm.io/contributing) and a [Docker development setup](https://docs.churchcrm.io/developers/docker). Cloning? The full history is over 3 GB, so clone with `git clone --filter=blob:none` to keep the download small.

Questions and ideas that are not issues belong in [GitHub Discussions](https://github.com/ChurchCRM/CRM/discussions), and the community gathers on [Discord](https://discord.gg/tuWyFzj3Nj).

## License

ChurchCRM is open source under the [MIT License](LICENSE).

Thank you to every contributor, past and present. Your work makes ChurchCRM better with every release.

*Disclosure: PikaPods offered ChurchCRM a revenue share (credit back). That is not a reason we recommend them; the recommendation stands on the product.*
