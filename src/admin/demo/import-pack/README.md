# Kansas City demo import pack

These three CSVs use the same congregation as the bundled demo data. From the repository root, refresh them with `node scripts/dev/generate-demo-import-pack.js`. The export uses a fixed identity seed and the 2024 and 2025 calendar years so repeated generation produces identical files.

1. Upload `people.csv` in the people importer. Map **Family ID**, **Envelope**, **External Person ID**, and **Group** along with the personal fields. The group column uses semicolons between memberships.
2. Upload `giving-detail.csv` as giving history and `pledges.csv` as pledges. In both files, match families using **Envelope Number**. The numbers match the people file's **Envelope** column, including when two households share a surname.
3. Use **Category** for the fund on both imports. Match existing funds or create the missing ones in the finance import preview. Select ISO date format if prompted.

The pack represents people, household links, group memberships, gifts, and pledges. The full demo loader also supplies group roles and types, deposit batches, fundraising, events, photos, and volunteer schedules.

## Public download

Each release attaches the three files as assets. The docs moving-in guide links these stable URLs, which always resolve to the newest release:

- `https://github.com/ChurchCRM/CRM/releases/latest/download/people.csv`
- `https://github.com/ChurchCRM/CRM/releases/latest/download/giving-detail.csv`
- `https://github.com/ChurchCRM/CRM/releases/latest/download/pledges.csv`

`release-publish.yml` uploads them and fails the release if any asset is missing.
