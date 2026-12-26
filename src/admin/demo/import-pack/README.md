# Kansas City demo import pack

These three CSVs are a made-up congregation for practising an import. They are maintained by hand. The Cypress spec `cypress/e2e/ui-admin/admin.import-batches.spec.js` imports all three, so an importer change that no longer reads them fails CI: update the files in the same pull request.

1. Upload `people.csv` in the people importer. Map **Family ID**, **Envelope**, **External Person ID**, and **Group** along with the personal fields. The group column uses semicolons between memberships.
2. Upload `giving-detail.csv` as giving history and `pledges.csv` as pledges. In both files, match families using **Envelope Number**. The numbers match the people file's **Envelope** column, including when two households share a surname.
3. Use **Category** for the fund on both imports. Match existing funds or create the missing ones in the finance import preview. Select ISO date format if prompted.

The pack represents people, household links, group memberships, gifts, and pledges. The full demo loader also supplies group roles and types, deposit batches, fundraising, events, photos, and volunteer schedules.
