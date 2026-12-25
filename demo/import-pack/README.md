# Kansas City demo import pack

These three CSVs use the same congregation as the bundled demo data. The pack lives in this repository at `demo/import-pack/`; it is sample material and does not ship with the product. From the repository root, refresh them with `node scripts/dev/generate-demo-import-pack.js`, which generates them from the demo data in `src/admin/demo/`. The export uses a fixed identity seed and the 2024 and 2025 calendar years so repeated generation produces identical files.

The import page and the docs link to the files here:

- https://github.com/ChurchCRM/CRM/raw/master/demo/import-pack/people.csv
- https://github.com/ChurchCRM/CRM/raw/master/demo/import-pack/giving-detail.csv
- https://github.com/ChurchCRM/CRM/raw/master/demo/import-pack/pledges.csv

1. Upload `people.csv` in the people importer. Map **Family ID**, **Envelope**, **External Person ID**, and **Group** along with the personal fields. The group column uses semicolons between memberships.
2. Upload `giving-detail.csv` as giving history and `pledges.csv` as pledges. In both files, match families using **Envelope Number**. The numbers match the people file's **Envelope** column, including when two households share a surname.
3. Use **Category** for the fund on both imports. Match existing funds or create the missing ones in the finance import preview. Select ISO date format if prompted.

The pack represents people, household links, group memberships, gifts, and pledges. The full demo loader also supplies group roles and types, deposit batches, fundraising, events, photos, and volunteer schedules.
