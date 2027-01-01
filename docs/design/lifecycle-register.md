# Lifecycle register

> **Status: proposed.** Decisions 1 and 2 gate implementation in #11555 and need maintainer approval before code lands.
>
> **BLUF**
> Baptisms, marriages, funerals and the other milestones a church records are **register entries** in core: a typed record on the person, a register page per type with period counts and a printable view, and a church-editable type list. The family wedding date and the person's date deceased stay the source of truth for those facts; a register entry fills a blank one and warns when it disagrees. Implements [RFC 0017](../decisions/0017-lifecycle-tracking.md), tracked in #11555.

## Decisions (the RFC's open questions)

| # | Question | Decision | Why |
|---|----------|----------|-----|
| 1 | Core or core plugin | **Core** | Almost every church baptises, marries and buries. The entry belongs on the person record, in the merge and deletion rules, and in the person API. Denominational variance is handled by the type list, not by making the feature optional. A church that keeps no register sees an empty card and never opens the register page. |
| 2 | Fixed or church-defined types | **Church-defined names on three fixed kinds** | Each type has a name the church edits and a kind the code reads: `general` (one person), `marriage` (two people) or `funeral` (ties to date deceased). Six types ship: Baptism, Dedication, Confirmation, Marriage, Ordination, Funeral. Admins rename, reorder, hide or add types. Reports count by type, so renaming never breaks them. |
| 3 | Permissions | **Staff read the person card; register permissions write and list** | Any staff user who can open the person sees the entries. `people.register.update` adds, edits and deletes them (`ChurchRegisterWriteRoleAuthMiddleware`). `people.register.read` opens and prints the cross-person register page (`ChurchRegisterReadRoleAuthMiddleware`). Both come with the People: Edit area, Office Staff, Pastor and Church Administrator, so a login that could edit people keeps the register. Nothing reaches the Member Portal or member feeds, the same pastoral-sensitivity call #11449 made for death anniversaries. Types are admin-only. |
| 4 | Marriage and the family | **One entry, two people; the family wedding date stays authoritative** | The entry is stored once on the first person with a partner (a person in the system or a name). Both records show it. When both partners belong to the same family and its wedding date is blank, saving the entry fills it, so anniversaries, the calendar and the directory pick it up with no new date math. When the family date differs, the entry saves and the user is told which date is on the family. Family structure stays manual. |
| 5 | Funeral and date deceased | **Separate facts, linked by a warning** | A funeral date is the service date, not the death date. Saving a funeral entry for someone with no date deceased saves and warns, pointing at the person editor. |
| 6 | Migration | **Out of v1** | Entry by hand. A custom-field import is a later slice if churches ask. |
| 7 | Print format | **The register page prints** | The register view is the printable register: entry reference, date, name, partner, officiant, witnesses, place. Browser print with the app chrome hidden. Certificates are out of scope. |
| 8 | Annual dates (#11449) | **No lifecycle date math** | Anniversaries come from the family wedding date that the marriage entry fills, so #11449's shared annual-date work covers them. The register's own reporting is per-period counts and lists over plain date ranges. |

## Data

`lifecycle_type_lct` — `lct_ID`, `lct_Name`, `lct_Kind` (`general` \| `marriage` \| `funeral`), `lct_Sequence`, `lct_Active`.

`lifecycle_record_lcr` — `lcr_ID`, `lcr_lct_ID` → type (restrict), `lcr_per_ID` → person (cascade), `lcr_Date`, `lcr_partner_per_ID` → person (set null) and `lcr_PartnerName`, `lcr_officiant_per_ID` → person (set null) and `lcr_OfficiantName`, `lcr_Witnesses`, `lcr_Place`, `lcr_RegisterRef`, `lcr_Notes`, entered/edited by and when.

Names of a linked partner or officiant are stored with the link, so the printed register still reads correctly if the linked person is later removed.

## Integrity

- A person who is the subject or the partner of an entry cannot be deleted (`PersonDeletionService`, category "register entries"); set them inactive instead.
- Merging people moves the duplicate's entries, partner links and officiant links to the winner.
- A type with entries cannot be deleted; hide it instead.

## Surfaces

- **Person record, Overview tab:** "Register" section listing the person's entries (including marriages where they are the partner), with add, edit and delete for `people.register.update`.
- **People → Register** (`/people/register`, `people.register.read`): type and year filters, one count tile per type for the year, the entry table, and Print.
- **People Settings → Register Types** (`/admin/people/register-types`): rename, reorder, hide and add types.
- **API:** `GET /api/person/{id}/register`, `POST /api/person/{id}/register`, `PUT|DELETE /api/register/{entryId}`, `GET /api/register?type=&year=`; admin `GET|POST /admin/api/register-types`, `PUT|DELETE /admin/api/register-types/{id}`.

## Not in v1

Certificates and denominational templates, import from custom fields, a register area separate from People: Edit, multi-campus scoping.
