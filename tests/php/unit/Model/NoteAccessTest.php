<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Note;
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

$noAccess = viewer(OTHER, false);
$noAccess->read = false;
foreach ([null, '', 'note'] as $type) {
    Assert::false(note(false, $type)->isVisibleTo($noAccess), 'Notes need notes access');
    Assert::true(note(false, $type)->isVisibleTo(viewer(OTHER, false)));
    Assert::true(note(false, $type)->isUserNote(), 'A row with no type is a note, not a system entry');
}
foreach (['create', 'verify', 'delete-note'] as $type) {
    Assert::true(note(false, $type)->isVisibleTo($noAccess), "Any staff login sees a $type entry");
    Assert::false(note(true, $type)->isVisibleTo($noAccess), "A private $type entry stays private");
    Assert::false(note(false, $type)->isUserNote());
    Assert::false(note(false, $type)->canBeEditedBy(viewer(AUTHOR, true, true, true)), "Nobody edits a $type entry");
    Assert::false(note(false, $type)->canBeDeletedBy(viewer(AUTHOR, true, true, true)), "Nobody deletes a $type entry");
}
