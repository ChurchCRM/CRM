<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\TimelineEvent;
use ChurchCRM\model\ChurchCRM\User;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

const AUTHOR = 10;
const OTHER = 20;

function viewer(int $id, bool $write, bool $admin = false, bool $readPrivate = false): User
{
    $user = new class extends User {
        public bool $read = true;
        public bool $write = false;
        public bool $admin = false;
        public bool $readPrivate = false;

        public function canReadNotes(?int $personId = null, ?int $familyId = null): bool
        {
            return $this->read;
        }

        public function canWriteNotes(): bool
        {
            return $this->write;
        }

        public function isAdmin(): bool
        {
            return $this->admin;
        }

        public function canReadPrivateNotes(?int $personId = null, ?int $familyId = null): bool
        {
            return $this->readPrivate;
        }
    };
    $user->setPersonId($id);
    $user->write = $write;
    $user->admin = $admin;
    $user->readPrivate = $readPrivate;

    return $user;
}

function note(bool $private, ?string $type = 'note'): Note
{
    $note = new Note();
    $note->setEnteredBy(AUTHOR);
    $note->setPrivate($private ? 1 : 0);
    $note->setType($type);

    return $note;
}

function timelineEvent(string $type, bool $restricted = false): TimelineEvent
{
    $event = new TimelineEvent();
    $event->setActorId(AUTHOR);
    $event->setType($type);
    $event->setRestricted($restricted);

    return $event;
}

// [viewer, edit shared, delete shared, edit private, delete private, change privacy]
$cases = [
    'author' => [viewer(AUTHOR, true), true, true, true, true, true],
    'author who may no longer write notes' => [viewer(AUTHOR, false), false, false, false, false, false],
    'another note writer' => [viewer(OTHER, true), true, false, false, false, false],
    'reader' => [viewer(OTHER, false), false, false, false, false, false],
    'administrator without notes' => [viewer(OTHER, false, admin: true), false, false, false, false, false],
    'administrator who writes notes' => [viewer(OTHER, true, admin: true), true, true, false, false, false],
    'owner' => [viewer(OTHER, true, admin: true, readPrivate: true), true, true, true, true, false],
];
foreach ($cases as $who => [$user, $editShared, $deleteShared, $editPrivate, $deletePrivate, $privacy]) {
    Assert::same($editShared, note(false)->canBeEditedBy($user), "$who edits a shared note");
    Assert::same($deleteShared, note(false)->canBeDeletedBy($user), "$who deletes a shared note");
    Assert::same($editPrivate, note(true)->canBeEditedBy($user), "$who edits a private note");
    Assert::same($deletePrivate, note(true)->canBeDeletedBy($user), "$who deletes a private note");
    Assert::same($privacy, note(false)->canHavePrivacyChangedBy($user), "$who makes a shared note private");
    Assert::same($privacy, note(true)->canHavePrivacyChangedBy($user), "$who shares a private note");
}

// User notes in note_nte always require notes access.
$noAccess = viewer(OTHER, false);
$noAccess->read = false;
foreach ([null, '', 'note'] as $type) {
    Assert::false(note(false, $type)->isVisibleTo($noAccess), 'Notes need notes access');
    Assert::true(note(false, $type)->isVisibleTo(viewer(OTHER, false)));
}

// Timeline events in timeline_event: standard events are visible to any authenticated viewer;
// restricted events (e.g. private merge details, #13010) stay restricted to the actor and
// users who may read private notes.
foreach (['create', 'verify', 'delete-note', 'merge'] as $type) {
    Assert::true(timelineEvent($type, false)->isVisibleTo($noAccess), "Any staff login sees a public $type event");
    Assert::true(timelineEvent($type, false)->isVisibleTo(viewer(OTHER, true)), "Notes user sees a public $type event");
    Assert::false(timelineEvent($type, true)->isVisibleTo($noAccess), "Restricted $type event hidden from non-notes user");
    Assert::false(timelineEvent($type, true)->isVisibleTo(viewer(OTHER, true)), "Restricted $type event hidden from non-author notes user");
    Assert::false(timelineEvent($type, true)->isVisibleTo(viewer(OTHER, true, admin: true)), "Restricted $type event hidden from non-owner admin");
    Assert::true(timelineEvent($type, true)->isVisibleTo(viewer(AUTHOR, false)), "Restricted $type event visible to its actor");
    Assert::true(timelineEvent($type, true)->isVisibleTo(viewer(OTHER, false, admin: true, readPrivate: true)), "Restricted $type event visible to private-note reader");
}
