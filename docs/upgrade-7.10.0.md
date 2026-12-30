# Upgrade to ChurchCRM 7.10.0

Everyone keeps their access on upgrade. For churches with multiple logins, old permissions continue working until an administrator moves each login to roles. If the only login is an administrator, it becomes the Owner and the church starts using roles only.

## Back up and upgrade

Take a complete backup before upgrading and keep a copy outside the installation. Follow your usual ChurchCRM upgrade process. Staff can continue signing in with their existing access while you plan the move to roles.

To roll back the upgrade, restore the pre-upgrade backup with the previous ChurchCRM version. Work entered after that backup will need to be re-entered.

## Choose the Owner

The Owner is one protected login with full access, including other people's private notes. If the Owner spot is open, go to **Admin → Users & Roles → Choose the Owner** and select an administrator who can sign in. The setup process creates the Owner for a new church, which starts with roles only.

## Choose roles for staff

| Built-in role | What it allows |
| --- | --- |
| Church Administrator | Manage users, roles, system settings, people and families (including deletion), groups, events, places, ministries, email, imports, exports, and finance settings. Assign Finance Manager for giving and fundraising work or Pastor for notes. |
| Office Staff | Add and edit people and families, manage groups, Sunday School, events, calendars and places, open email links, and export people as CSV. |
| Pastor | Do the same work as Office Staff and read and write notes. Private notes are visible to their author and the Owner. |
| Finance Manager | Manage deposits, pledges, fundraisers and finance settings, run finance reports, and import giving data. |
| Ministry Coordinator | Manage the teams and schedules of the ministries they coordinate. |

Staff can hold multiple roles. To build a role for a different job, open **Admin → Users & Roles → Manage Roles** and choose **New Role**, or choose **Copy** on an existing role. Name the role, select the access areas the job needs, and save. Then assign the role in the staff member's login editor.

## Move existing logins to roles

1. Open **Admin → Users & Roles → Move to roles**. Review the suggested roles and what each person would gain or lose. Confirm the people you are ready to move.
2. You can also edit one login directly. Review the access preview before saving because saving replaces that login's old permissions with the selected roles. New logins use roles from the start.
3. Once staff have the access they need and nobody relies on old permissions, select **Use only roles** in **Users & Roles**. This permanently turns off old permissions.
