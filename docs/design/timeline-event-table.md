# Design note: a dedicated timeline event table

**The point is RBAC simplification.** Historically, the person and family timelines drew
their audit stream — record created, edited, photo changed, group membership, account
lifecycle, merges — from `note_nte`, where system events were stored as notes with
special types. That meant timeline reads and writes inherited the notes permission model,
plus special-case visibility handling (#9036, corrected by #9039): plain-auth users saw
audit items but not notes, system types were never gated on the Notes permission, and
private rows had to vanish rather than redact. Giving the timeline its own table gives
each store one clear permission rule: notes in `note_nte` follow the notes rules, and
events in `timeline_event` follow the timeline event rules.

Target release: **7.10.0** (tracked under #13010 and #13011).

## The change

1. **Dedicated `timeline_event` table.** System audit rows move out of `note_nte` into an
   append-only **`timeline_event`** table:
   - `tev_ID` (`int unsigned`, primary key, auto-increment)
   - `tev_per_ID` (`mediumint(9) unsigned`, nullable, FK → `person_per.per_ID` `ON DELETE RESTRICT`)
   - `tev_fam_ID` (`mediumint(9) unsigned`, nullable, FK → `family_fam.fam_ID` `ON DELETE RESTRICT`)
   - `tev_Type` (`varchar(50)`, not null)
   - `tev_Actor` (`mediumint(8)`, signed, not null, default `0` — holds person IDs and the
     existing `Person::SELF_REGISTER` / `SELF_VERIFY` / `UPGRADE` / `SCHEDULED_TASK`
     sentinels)
   - `tev_Restricted` (`tinyint(1) unsigned`, not null, default `0`)
   - `tev_Text` (`text`, nullable)
   - `tev_Payload` (`text`, nullable — optional JSON metadata)
   - `tev_OccurredAt` (`datetime`, not null)
   - Indexed on `(tev_per_ID, tev_OccurredAt)`, `(tev_fam_ID, tev_OccurredAt)`,
     `(tev_Actor)`, and `(tev_Type, tev_OccurredAt)`.
2. **One writer.** `TimelineService::record(...)` is the single write entry point for
   audit events. Every audit-writer site (Person, Family, and User models, portal
   self-service, sign-in services, merge services, directory listing, grades, status
   changes, address suggestions, group membership, and note-deletion tombstones) writes
   through it; no audit type is written to `note_nte`.
3. **Read from the new table.** `TimelineService` reads audit rows from `timeline_event`,
   user notes from `note_nte`, and keeps merging event attendance (`event_attend`) and
   email history (`email_log_eml`) live. Same timeline, same categories and filter chips,
   same visibility outcomes.
4. **Notes become notes only.** After the move, `note_nte` holds user-authored notes
   exclusively. `Note::isVisibleTo()` always requires `canReadNotes()`, `Note::isUserNote()`
   and the `/api/note/{id}` audit-type special cases are removed, and system events are
   never addressable through notes CRUD endpoints.

## Private merge rows (#13010)

**Decision:** Keep private merge rows in `timeline_event` with an explicit
`tev_Restricted` boolean column (default `0`), rather than leaving them in `note_nte`.

**Why:** Leaving private `merge` rows in `note_nte` would keep `note_nte` mixed (forcing
every note consumer and endpoint to keep excluding audit types), whereas storing them as
`type = 'note'` would turn immutable merge audit evidence into editable, deletable user
notes shown in the Notes tab and Latest Notes widget. Keeping both halves of a merge
audit (public summary and restricted detail) in `timeline_event` preserves audit
immutability and keeps `note_nte` strictly for user notes.

**Visibility and audit rule (`TimelineEvent::isVisibleTo(User $user)`):**

- **Standard events (`tev_Restricted = 0`):** visible to any authenticated user who can
  view the record.
- **Restricted events (`tev_Restricted = 1`):** written by `FamilyMergeService` (counts
  of pledges/payments, Canadian donation receipts and moved serials, notes, email history,
  and values taken from the duplicate) and `PersonMergeService` (count of pledges and
  payments credited to the duplicate person). Visible **only** to the actor who recorded
  the event (`tev_Actor === $user->getId()`) or a user with `canReadPrivateNotes()`.
  Ordinary staff, non-author notes users, and non-owner administrators cannot see them;
  hidden events are omitted completely (no placeholder).
- **Read audit and merge safety:** Non-author reads of restricted events are logged to
  `role_audit` under `notes.private.read` (recording `timelineEventId`). `PersonMergeService`
  blocks merging a duplicate login who authored restricted timeline events into another
  login unless the merging actor holds `canReadPrivateNotes()`, matching the private-note
  authorship guard.

## Person and family deletion guard (#13011)

`PersonDeletionService` keeps full deletion protection for moved audit rows:

- `PersonDeletionService::assertCanDelete()` blocks hard deletion when the person has any
  row in `note_nte` (as subject, author, or editor) **or** any substantive row in
  `timeline_event` (`tev_Type NOT IN ('create', 'edit')`) where the person is the subject
  (`tev_per_ID`) or the actor (`tev_Actor`).
- `PersonDeletionService::assertFamilyNotesCanBeDeleted()` blocks family deletion when the
  family has any row in `note_nte` **or** any substantive row in `timeline_event`
  (`tev_Type NOT IN ('create', 'edit')`) for `tev_fam_ID`.
- `TimelineEvent::preSave()` acquires the same `lockFamily()` / `lockPeople()` row locks
  as `Note::preSave()` so concurrent event writes cannot race a deletion check.
- When a person or family with only `create`/`edit` events is deleted, those events are
  deleted inside the deletion transaction before removing the parent row.

## Upgrade migration (7.10.0)

`src/mysql/upgrade/7.10.0-timeline-event.sql` creates `timeline_event` and, inside one
transaction so a crash rolls back cleanly and re-runs are idempotent:

1. Copies **only** rows from `note_nte` whose `nte_Type` is in the explicit audit-type
   allowlist (`create`, `edit`, `directory`, `photo`, `group`, `verify`, `verify-link`,
   `verify-URL`, `user`, `login`, `delete-note`, `grade`, `merge`). Untyped legacy rows
   (`NULL` / `''`) and any pastoral note categories remain in `note_nte` behind
   `canReadNotes()`.
2. Preserves `tev_Restricted = CASE WHEN nte_Private <> 0 THEN 1 ELSE 0 END` and
   `tev_OccurredAt = COALESCE(nte_DateLastEdited, nte_DateEntered)`.
3. Deletes those migrated audit rows from `note_nte`.

## Resolved design decisions

1. **Payload vs text:** `tev_Text` stores the English sentence JSON
   (`TimelineEvent::setSystemText()`) or rendered audit text; `tev_Payload` is a nullable
   JSON column for structured target references.
2. **Tombstones:** `delete-note` stores the translated author message in `tev_Text`
   (`TimelineEvent::NOTE_DELETED`) and `{"deletedNoteId": <id>}` in `tev_Payload`. It
   never stores the deleted note's content.
3. **Family events:** Stored per family (`tev_fam_ID`), preserving historical family
   timeline entries even when members move or leave.
4. **Retention:** Audit events live as long as the record does (`ON DELETE RESTRICT`
   foreign keys), matching the previous `note_nte` retention guarantee.
