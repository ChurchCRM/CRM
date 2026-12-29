# Demo member numbers

The `externalId` field in `people.json` supplies a permanent member number. Family numbers use `F-00001` through `F-09999`. Person numbers use `P-00001` through `P-09999`, shared by family members and individuals. Assign the next unused number for each new record. Keep the assigned number with the record when editing, reordering, or regenerating the file, and retire it when removing the record.

Generated households use a separate range starting at `F-10001` and `P-10010`. A generated family number is 10,000 plus its one-based row in `kansas-city-addresses.csv` (excluding the header). A generated person number is 10,000 plus ten times that row number plus the zero-based household slot. Keep existing address rows and household slots in place when extending the generator so reruns keep the same numbers.

Use a person's `P-` number in `groups.json` roster `preferred` entries. The importer resolves it exactly and still accepts email references from older fixtures. An unresolved reference produces an import warning with the group and role.
