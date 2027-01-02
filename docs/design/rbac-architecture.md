# RBAC architecture

**Status:** Roles and V1 switches side by side, built in [#13899](https://github.com/ChurchCRM/CRM/pull/13899). Section 11 lists what is left. Section 8 is a later cutover with no release set.
**Inputs:** [RFC 0002](../decisions/0002-rbac-redesign.md) and audits [#10515](https://github.com/ChurchCRM/CRM/issues/10515), [#10516](https://github.com/ChurchCRM/CRM/issues/10516), [#10519](https://github.com/ChurchCRM/CRM/issues/10519). Where the RFC and this document differ, this document is what ships.
**Audience:** most installs have one login and few have more than ten. The defaults fit a small church; a larger one builds its own roles.

## 1. Decisions

Decided by George, October to December 2026.

| ID | Decision |
|---|---|
| A1 | **Side by side.** `AuthorizationService` evaluates roles first, then the V1 switches. `sAuthorizationMode` is `roles-only` on a new church and on one whose only login became the Owner (A12), and `both` on every other upgraded church. Roles only is one-way: a church on it cannot go back. |
| A2 | **Nobody is converted, and nobody gets a V1 switch any more.** The upgrade seeds the role catalog and yesterday's switches keep working, read as role permissions. New logins get roles only. A notification asks administrators to move the others, and nothing is preselected for them. |
| A3 | **V1 columns stay** until the cutover (§8). |
| A4 | **Legacy Administrator** holds every permission. It stands in for the `usr_Admin` switch and is not offered as a role. |
| A5 | **Church Administrator** does everything except giving, fundraisers and notes. |
| A6 | **Any administrator gives any role** to anyone but themselves, including Church Administrator. The change is audited and the person is emailed. |
| A7 | **The setup wizard creates the Owner** with a password the installer chooses. New installs use roles only. |
| A8 | **The Owner is a superuser,** including private notes. An exception to RFC P6. Owner is a mark on one login, not a role: it cannot be copied, given or disabled. |
| A9 | **Admin-only split:** `export.people`, `communication.log.read` and `notes.private.read` are permissions of their own. |
| A10 | **Five built-in roles** (§4.1). A login holds any number of them and gets the sum. A login with no role can view people, families and events. |
| A11 | **No second approver.** With one or two administrators in most churches there is nobody to approve. |
| A12 | **Owner at sign-in:** in a church with no Owner, the only login, when it is an administrator, becomes the Owner at sign-in without being asked (`OwnerService::claimForOnlyLogin()`), and the church moves to roles only. With more than one, an administrator chooses among the administrators, and a notification asks until one is chosen. This covers an upgraded church and one whose installer set only the old Admin switch. |
| A13 | **The cutover is not an automatic upgrade** (§8). The side-by-side release upgrades automatically. |
| A14 | **Custom roles** are built from access areas. A single permission is never given to a login; a church makes a role that includes it. |
| A15 | **Any role can be disabled.** It cannot be given and gives nothing to the people who hold it. They keep it, so enabling it restores their access. |

## 2. V1 permission table (what exists today)

V1 authorization is 12 switches, the predicates derived from them, and four implicit rules. Every check goes through a method on `User` (`src/ChurchCRM/model/ChurchCRM/User.php`), which is the seam the cutover uses (§5). Every switch predicate starts with `isAdmin() ||`, so `usr_Admin` implies every switch.

### 2.1 Switches

| # | Switch | Stored in | Predicate | What it gates (callers on `master`) |
|---|---|---|---|---|
| 1 | Admin | `user_usr.usr_Admin` | `isAdmin()` | The whole `/admin` app (`AdminRoleAuthMiddleware`), users, settings, plugins, imports, logs, every user's email log (others see their own), text messages, CSV export, kiosk admin, property types, Login as Person, other users' private notes (`canReadPrivateNotes()`); and implies every switch below. About 95 direct `isAdmin()` calls |
| 2 | Add Records | `usr_AddRecords` | `isAddRecordsEnabled()` | New person and family, cart-to-family, donated items and paddle numbers |
| 3 | Edit Records | `usr_EditRecords` | `isEditRecordsEnabled()`, `canReadAttendance()` | Person/family editors, properties on people, Why Came, verify report, group member properties, Sunday School edits, another person's attendance |
| 4 | Delete Records | `usr_DeleteRecords` | `isDeleteRecordsEnabled()` | Delete person and family only (`DeleteRecordRoleAuthMiddleware` on the people API) |
| 5 | Manage Groups | `usr_ManageGroups` | `isManageGroupsEnabled()` | Groups, group properties, group cart, Sunday School admin, events tied to groups |
| 6 | Finance | `usr_Finance` | `isFinanceEnabled()` | Deposits, pledges, envelopes, all finance reports, finance search, giving on person and family pages. Also needs `bEnabledFinance` |
| 7 | Manage Fundraisers | `usr_ManageFundraisers` | `isManageFundraisersEnabled()` | Fundraisers, including their deletes. Also needs `bEnabledFundraiser` |
| 8 | Manage Ministries | `usr_ManageMinistries` | `isManageMinistriesEnabled()` | Every ministry and team (volunteer v2) |
| 9 | Manage My Ministries | `usr_ManageMyMinistries` | `isManageMyMinistriesEnabled()`, `isVolunteerCoordinatorEnabled()` | Opens the coordinator area; the ministries in it are the login's `volunteer_scope_vscp` rows. Coordinator also needs at least one row |
| 10 | Notes | `usr_Notes` | `isNotesEnabled()`, `canReadNotes()`, `canWriteNoteOnFamily()` | Read and write non-private notes on any person and family |
| 11 | Add Events | `userconfig_ucfg` `bAddEvent` | `canManageEvents()`, `isAddEventEnabled()` | Create events and calendars (`AddEventsRoleAuthMiddleware`, `CalendarWriteRoleAuthMiddleware`). `canManageEvents()` also needs `bEnabledEvents`; `isAddEventEnabled()` (2 callers) does not, and the cutover aligns it |
| 12 | Email (mailto) | `userconfig_ucfg` `bEmailMailto` | `isEmailEnabled()` | Email-all and mailto links (`EmailRoleAuthMiddleware`) |

Derived predicates that combine a switch with data, and keep their bodies at cutover:

| Predicate | Answer today |
|---|---|
| `canViewEvents()` | Every staff user when `bEnabledEvents` is on |
| `canWriteEvents()` | `canManageEvents()`, or a ministry coordinator for their ministry's events |
| `isVolunteerTeamLeaderEnabled()` | Holds a team scope in `volunteer_scope_vscp`; no switch |
| `canReadAttendance($personId)` | The person themselves, or Edit Records |

`isEnabledSecurity('bXxx')` maps the same switches by name for the menu (`Menu.php`) and custom field security (`CustomFieldService`). It is part of the seam.

### 2.2 Implicit rules

| Rule | Where | Parity requirement |
|---|---|---|
| Any signed-in staff account reads every person and family | `canReadPerson()`, `canReadFamily()` return `true` | Every role, including a role with no permissions, keeps directory read |
| A portal session is never staff | `PortalMemberUser` returns `false` from every switch predicate; `StaffRoleAuthMiddleware` | The service denies every staff permission to a portal principal, whatever data it carries |
| Module flags gate on top of permissions | `bEnabledFinance`, `bEnabledFundraiser`, `bEnabledEvents` | A flag still turns the module off for everyone, including Owner |
| Own private notes | `Note::isVisibleTo()` | An author with notes access always reads their own private notes; `notes.private.read` covers only other authors' notes |

### 2.3 Gaps the inventory already shows

Recorded so the cutover does not copy them by accident; each is fixed in its own issue, not in the cutover.

- `isAdmin()` gates features that are not system administration: CSV export, every user's email log, text messages, other users' private notes. Under A5 these need their own permissions (§4.4).
- The `isAdmin() ||` bypass inside each predicate is what makes an admin hold every switch. A core-only Administrator (A5) works only if that bypass moves into the Legacy Administrator role's grants (§5.2).
- Custom field security goes through `CustomFieldService` ([#10952](https://github.com/ChurchCRM/CRM/pull/10952)); the service maps the switches by name, so it moves to the registry unchanged.

## 3. Target model

### 3.1 Permission registry

`src/ChurchCRM/Authorization/PermissionRegistry.php` lists every staff permission key. Keys are lowercase and dot-separated (`people.update`). Each entry declares:

- `key`, a stable string never reused
- `module`, the feature flag that must be on, if any
- `sensitivity`: `ordinary` or `sensitive`. Recorded for review and audit; it does not change who may give a role (A11)
- `since`, the release that added it

Unknown keys deny. Routes do not invent keys. The Member Portal has its own registry (`src/ChurchCRM/Portal/Permissions/`); the two share `Decision`, `EffectiveGrant` and the scope class, and stay separate so a portal capability is never granted to staff by key collision.

### 3.2 Roles

| Kind | Who edits it | Where |
|---|---|---|
| Built-in role | ChurchCRM, in code | `BuiltinRoles`, offered through `UserRoleService::CHURCH_ROLES` |
| Access area | ChurchCRM, in code | The smaller `BuiltinRoles` entries. A checkbox in the role form, never given to a login |
| Custom role | The church | `role_rol` with kind `custom`, read by `CustomRoles` |

Grants of built-in roles come from code. The rows in `role_grant_rgr` mirror them, and `BuiltinRolesUpgradeTest` fails when code, `Install.sql` and the upgrade script differ.

The effective set is the **union** of the grants of a login's roles that are not disabled, then **intersected** with module flags, the staff boundary and scope.

### 3.3 Grants

A grant is one indivisible unit: `permission` + `scope`. There are two scopes:

- `all`: the whole church
- `my-ministries`: the rows in `volunteer_scope_vscp` for the user, answered by `VolunteerAuthorizationService` as today

`my-ministries` is resolved per user at decision time, so one built-in role serves every coordinator. The portal's fixed scopes (`ministry` 12, `team` 4) are for grants given to one person; staff gains them only when a feature needs a grant on a named record.

Roles combine whole grants; a scope from one role never attaches to an action from another. New scope types arrive only with a policy implementation and negative tests (RFC §9 F0 contract).

### 3.4 Principals

| Principal | Notes |
|---|---|
| Owner | At most one login per install. Superuser (A8). Cannot be deleted, disabled or have its roles changed by anyone else; hands ownership to another administrator who can sign in, with their password |
| Staff user | `user_usr` row with roles |
| Portal member | No `user_usr` row (member sign-in, 7.8.3). The session is a `PortalPrincipal`; volunteer services see it as the in-memory `PortalMemberUser`. Authorized by `PortalAuthorizationService` and `portal_grant_pgr`, not by this model |
| Kiosk, API token | Device and service principals with their own scopes (RFC §8); unchanged |

## 4. Roles

### 4.1 Built-in roles

In the order the pages show them, after the Owner. Every role in this table can be disabled.

| Role | For | Can do |
|---|---|---|
| Church Administrator | The person who runs ChurchCRM | Users, roles, settings, system, backup and restore, people, groups, events, places, ministries, email, email, email settings, imports and exports, finance settings. Not giving, fundraisers or notes |
| Office Staff | The church office | Add and edit people and families; groups, Sunday School, events, calendars, places, email, people CSV export |
| Pastor | Pastors and care leaders | Everything Office Staff can do, plus reading and writing notes |
| Finance Manager | Treasurer or bookkeeper | Deposits, pledges, finance reports, fundraisers, finance settings, statement wording, signature image, finance import |
| Ministry Coordinator | Someone who leads a ministry | The teams and schedules of the ministries they coordinate, and Ministry Settings |

Deleting people and families belongs to Church Administrator alone. Other people's private notes belong to the Owner alone.

### 4.2 Access areas

What a custom role is built from. All but **People: Export**, **Email: Log**, **Email Settings**, **Finance: Settings**, **Notes: Read**, **Manage places** and **Groups: Member Roles** also stand in for a V1 switch.

| Area | Grants (scope `all` unless stated) |
|---|---|
| People: Add | `people.create`, `families.create`, `cart.to-family` |
| People: Edit | `people.update`, `families.update`, `people.properties.assign`, `whycame.update`, `people.verify`, `groups.member-properties.update`, `people.register.update`, `people.register.read` |
| People: Delete | `people.delete`, `families.delete` |
| People: Export | `export.people` |
| Notes: Read | `notes.read` |
| Notes: Read and Write | `notes.read`, `notes.create` |
| Groups: Manage | `groups.manage`, `groups.properties.manage`, `sundayschool.manage` |
| Groups: Member Roles | `groups.roles.manage` |
| Groups: Settings | `groups.settings.manage` |
| Finance | `finance.deposits.manage`, `finance.pledges.manage`, `finance.reports.read` |
| Finance: Settings | Finance, plus `finance.settings.manage` |
| Ministry Settings | `ministries.settings.manage` |
| Fundraisers: Manage | `fundraisers.manage` |
| Events: Add | `events.create`, `calendars.manage` |
| Email | `email.mailto` |
| Email: Log | `communication.log.read` |
| Email Settings | `email.settings.manage` |
| Ministries: Manage All | `ministries.access`, `ministries.manage` |
| Ministries: Manage Mine | `ministries.access`; `ministries.manage` scope `my-ministries` |
| Manage places | `places.manage` |

Administrator access is not an area, so a custom role never decides who the last administrator is.

### 4.3 Notes

`Note` holds these rules and every page and API asks it. A login without `notes.read` sees no notes at all.

| Action | Who |
|---|---|
| Read a shared note | `notes.read` |
| Read a private note | Its author, or `notes.private.read` (the Owner) |
| Add a note | `notes.create` |
| Edit a note | Anyone with `notes.create` who can read it. The timeline names the author and the last editor |
| Delete a note | Its author, or an administrator who can edit it |
| Make a note private or shared | Its author only |

A private note someone may not read is "not found", never "not allowed". An administrator without `notes.private.read` cannot merge a person who wrote private notes into a record with its own login, because authorship moves with the merge.

### 4.4 Admin-only features

| Feature | Permission |
|---|---|
| Users, roles, settings, system, plugins, upgrade, logs, people and attendance import, Login as Person, property types, option lists, custom fields | `system.admin` |
| Back up, download and restore the database: the Backup and Restore pages, their API, and the upgrade wizard's backup step | `system.admin` and `system.backup`. Church Administrator and Legacy Administrator hold both |
| Finance settings, statement settings, signature image | `finance.settings.manage` |
| Ministry Settings and its five configuration keys | `ministries.settings.manage` |
| Finance import | `finance.settings.manage` and `finance.deposits.manage` |
| CSV Export page, ChMeetings export | `export.people` |
| CSV and Print on people lists, People Report CSV, label CSV | `export.people`, or a login not yet moved to roles (A2). Group, class and check-in rosters follow the permission of their page |
| Other users' email log | `communication.log.read`. The mail server's error text and deleting the queue need `system.admin` |
| Email settings: enable email, inbox preview text, Do Not Email property | `email.settings.manage`. The SMTP server, its credentials, timeout and encryption, the Copy Church Email address and Deposit Posted Notification stay with `system.admin`, so a delegate cannot send administrator password reset links through a server they chose or send deposit totals to an address they chose. Email Debug stays with `system.admin` |
| Other users' private notes | `notes.private.read` |
| Group Member Roles Editor (`/admin/system/options?mode=grproles`) and the writes to a group's role list | `groups.roles.manage`. Every other option list stays with `system.admin` |
| Group Types Editor (`/admin/system/options?mode=grptypes`) and the writes to the group types list | `groups.settings.manage` |

`AdminAppRoleAuthMiddleware` closes `/admin` to everyone but administrators. It opens the finance paths and setting names it lists to `finance.settings.manage`, the export paths to `export.people`, the email log to `communication.log.read`, Email Settings and the setting names in `AdminAppRoleAuthMiddleware::EMAIL_SETTINGS` to `email.settings.manage`, `/admin/system/options` to `groups.roles.manage` or `groups.settings.manage` (the route narrows it per list), and `/admin/ministry-settings` and its five settings to `ministries.settings.manage`. A new admin page is administrators-only until it is added there. `BackupRestoreRoleAuthMiddleware` closes the backup and restore pages and their API to administrators without `system.backup`, and the admin pages hide their backup and restore links from them. `FinanceAppRoleAuthMiddleware` closes `/finance` to everyone without `finance.deposits.manage`, except the statement settings page and its API, which open to `finance.settings.manage`. Folders on the server (signature storage, receipt archive) stay with administrators.

## 5. Authorization service and the cutover seam

### 5.1 Service

`AuthorizationService::can(User $user, string $permission): bool` answers for a login. `decide(AccessPrincipal, string): Decision` carries `allowed` and a machine-readable `reason`, and `decideAll()` answers for a set of roles nobody has saved yet, which is how the preview works. A login's roles load once per request; a change takes effect on its next request.

### 5.2 The seam

The `User` predicates in §2.1 keep their names and call `can()`:

```php
public function isFinanceEnabled(): bool
{
    return $this->can('finance.deposits.manage');
}
```

The service implements the implicit rules of §2.2:

- A portal principal is denied every staff permission.
- A module that is off denies everyone, including the Owner.
- `directory.read` and `events.read` are granted to every staff login.

One key per area is enforced through a predicate. These keys are granted together with that key and are not checked on their own: `families.create`, `families.update`, `families.delete`, `cart.to-family`, `people.properties.assign`, `whycame.update`, `people.verify`, `groups.member-properties.update`, `groups.properties.manage`, `sundayschool.manage`, `finance.pledges.manage`, `finance.reports.read`, `calendars.manage`. Access areas bundle them, so every checkbox in the role form is one the app enforces. A key is offered on its own only after its callers check it.

### 5.3 Single source of truth

New code calls a `User` predicate or `can()`. It never reads a `usr_*` permission column. `npm run lint` fails on one (`scripts/lint/validate-legacy-permission-reads.js`).

## 6. Owner safeguards

- Nobody else can delete the Owner's login, disable its sign-in, change its password, turn off its 2FA, change its sign-in email or change its roles (`OwnerService::protectedReason()`).
- Handing over ownership needs the Owner's password. The previous Owner stays an administrator, their V1 switches are turned off, and every administrator and the church's own email address are told by email.
- When the Owner can no longer sign in, any administrator chooses a new one. Marking the Owner inactive or deceased opens the place, so only an administrator can do it, on the Owner's own record. A family status change or a merge never does it as a side effect. Only the Owner can merge the Owner's record, because a merge can change the email that receives their password reset.
- Nobody else can edit the Owner's login: its name, password, API key, two-factor settings and per-user settings. An administrator can still clear failed sign-ins.
- An Owner who would lose administrator access by handing over, because Church Administrator is disabled, is asked to enable it first.
- Only the Owner resets the database, or any administrator while there is no Owner.
- A restore replaces every login, the Owner's included, so none of these safeguards covers it. Anyone with `system.backup` can restore, and until custom administrator roles exist that is every Church Administrator and Legacy Administrator as well as the Owner.
- Login as Person never opens a staff account, so never the Owner's.

## 7. Data model

| Table | Columns | Notes |
|---|---|---|
| `role_rol` | `rol_ID`, `rol_Key` (unique), `rol_Name`, `rol_Kind` (`builtin`, `custom`), `rol_Version`, `rol_CopiedFrom`, `rol_Disabled` | Built-in rows seeded idempotently by key |
| `role_grant_rgr` | `rgr_ID`, `rgr_rol_ID` FK, `rgr_Permission`, `rgr_Scope` | Unique (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) |
| `user_role_uro` | `uro_usr_ID` FK, `uro_rol_ID` FK, `uro_AssignedBy_usr_ID`, `uro_ApprovedBy_usr_ID`, `uro_AssignedAt` | `uro_ApprovedBy_usr_ID` is unused (A11). Primary key (`uro_usr_ID`, `uro_rol_ID`); cascades on user delete |
| `role_audit_rau` | `rau_ID`, `rau_Actor_usr_ID`, `rau_Subject_usr_ID`, `rau_Action`, `rau_Detail` JSON, `rau_Time` | `role.assigned`, `role.revoked`, `legacy.revoked`, `role.created`, `role.updated`, `role.deleted`, `role.disabled`, `role.enabled`, `owner.changed`, `notes.private.read`. A read of another author's private note has `{"noteId": …}` as its detail. A reader treats a `rau_Detail` that is not JSON as the plain value it holds |
| `user_usr.usr_IsOwner` | boolean, at most one true | Enforced in `OwnerService` and by the setup wizard |

All access goes through Propel models and the service; no page writes these tables directly (same rule and lint pattern as custom fields).

## 8. Future cutover (not this release)

No release is set. It starts when churches have moved their people to roles, and it needs its own approval. Until then the V1 columns stay and keep working in `both` mode.

1. **Upgrade script** (future release; one script, run once, only from the upgrade wizard; A13):
   1. Refuse to run unless a backup was taken in the same upgrade session (the upgrade wizard's Backup step, `src/admin/views/upgrade.php`, becomes mandatory for this release).
   2. Seed the registry's built-in roles.
   3. For each user: one assignment per switch that is on (A2); `usr_Admin` users get Legacy Administrator (A4). Assignments a user already holds to standalone roles that are not V1 switches (for example `places-manager`, §4.1) carry over unchanged.
   4. Mark the Owner: the administrator running the upgrade wizard (A13), when the church has no Owner yet. The report names them to every administrator and says how to hand it over.
   5. Verify: for every user, the effective permission set computed from roles equals the set computed from the columns plus the grants of any standalone role assignments carried over at step 3. If any user differs, abort and roll back the transaction.
   6. Drop `usr_Admin`, `usr_AddRecords`, `usr_EditRecords`, `usr_DeleteRecords`, `usr_ManageGroups`, `usr_Finance`, `usr_ManageFundraisers`, `usr_ManageMinistries`, `usr_ManageMyMinistries`, `usr_Notes`, and the `bAddEvent` and `bEmailMailto` rows of `userconfig_ucfg` (A3). Step 3 reads the effective `ucfg_permission` value, including the per-user row copied from the `ucfg_per_id = 0` default.
2. **Parity gate before merge:** a fixture set covers every switch alone, every pair, admin, zero switches, a portal principal, a coordinator with and without scope rows, and each module flag off. Each fixture runs the V1 predicates on `master` and the V2 predicates on the branch against the same database and must agree. The Cypress side is the persona matrix of the [authorization test strategy](authz-test-strategy.md) (`cypress/support/personas-data.js`, `cypress/support/gates/coverage.js`): the cutover changes seed data, not specs.
3. **Rollback:** restore the backup and reinstall the previous release. The release notes say so plainly.

## 9. Setup wizard

The wizard asks for the Owner's first name, last name, email and password, and creates that login as the Owner. There is no default password. A new install starts in `roles-only` mode. Other logins are created afterwards from the user editor.

## 10. Administrator workflow

The server enforces every rule below; the pages explain it.

### 10.1 Where it lives

| Page | What it does |
|---|---|
| Users & Roles `/admin/system/access` | Counts, roles with how many hold each, the logins that still rely on V1 switches, and the button that turns the switches off for good |
| Access History `/admin/system/access/history` | Administrators can filter and page through access changes and reads of someone else's private notes. The reader and time are visible to all administrators. The note number requires `notes.private.read` |
| Roles `/admin/system/roles` | Owner first, then built-in, custom and disabled roles, with what each allows and who holds it. Copy, disable, enable; create, edit and delete custom roles |
| Move to roles `/admin/system/access/migrate` | For each login on V1 switches: the closest roles, and what the person gains and loses |
| Choose the Owner `/admin/system/owner` | Pick an administrator who can sign in |
| Users `/admin/system/users` | Roles column, filter by role or by legacy permissions, Owner badge |
| User view `/admin/system/users/{id}` | Roles held, and each permission with a reason |
| User editor `/new`, `/{id}/edit` | Role cards and a live preview of access |

### 10.2 Journeys

| Job | What the administrator does | Rules the service applies |
|---|---|---|
| Morning after the upgrade | Nothing. Access is unchanged. With more than one login, a notification lists those still on V1 switches | A1, A2, A12 |
| Move people to roles | Users & Roles → Move to Roles → read the suggestion for a person → tick to confirm → save | A stale suggestion is refused. The person's switches are replaced by the roles |
| Edit someone still on V1 switches | User editor → choose roles → confirm | Saving always replaces the switches with the chosen roles. A switch cannot be kept or turned on |
| Finish the move | Users & Roles → Use only roles → confirm | Refused, naming the logins, while anyone would lose access. Permanent |
| Add a staff member | Users → Add User → pick the person → pick roles → read the preview → save | A login with no role is view only |
| Change someone's roles | User view → Edit → save | Effective on their next request. Nobody changes their own roles except the Owner. The last administrator cannot be removed |
| A job no built-in role fits | Roles → Copy or New Role → tick areas → save, then give it to people | A role someone holds cannot be deleted. You cannot edit a role you hold unless you are the Owner |
| A role the church does not use | Roles → Disable | Refused when nobody would be left to manage ChurchCRM |
| "Why can't Jane do X?" | User view shows the row and its reason | The row uses the predicate the page uses |
| Staff member leaves | Disable sign-in or delete the user | Assignments go with the user; audit rows stay |
| Owner moves on | Users & Roles → Change the Owner → password | §6 |

### 10.3 Role picker

- Cards show the built-in roles, then the church's own, each with one plain sentence on who it is for. No permission matrix.
- A disabled role is not shown, unless the person holds it. Then it can be unticked and not ticked again.
- The Owner's cards are all on and locked.
- Removing the last role asks first.
- V1 switches are listed as read-only. The preview shows what the chosen roles give, and saving asks before it turns the switches off.

## 11. What is left

| Item | Issue | When |
|---|---|---|
| Sunday School Teacher: manage Sunday School groups only | [#14410](https://github.com/ChurchCRM/CRM/issues/14410) | Follow-up |
| Finance custom fields when Finance is off | [#12225](https://github.com/ChurchCRM/CRM/issues/12225) | Needs a decision |
| Settings access per area (People, Groups, Ministries), as Finance has | not filed | Needs a decision: custom field security and member sign-in settings sit among them |
| Check the bundled keys of §5.2 on their own | not filed | When a church needs one apart from its area |
| Cutover: convert, verify, drop the columns | [#11717](https://github.com/ChurchCRM/CRM/issues/11717), §8 | Later, no release set |

Not planned: a second approver for sensitive roles ([#11719](https://github.com/ChurchCRM/CRM/issues/11719), A11).
