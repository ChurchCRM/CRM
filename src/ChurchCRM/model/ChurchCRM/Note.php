<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\Note as BaseNote;
use ChurchCRM\Service\PersonDeletionService;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * User-authored person or family note ('note_nte').
 * System timeline audit events live in 'timeline_event' (TimelineEvent).
 */
class Note extends BaseNote
{
    /**
     * Locks the people this note points at, so a deletion that is checking
     * their history (PersonDeletionService::assertCanDelete) finishes first
     * instead of deleting a note it never saw (#10485).
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        PersonDeletionService::lockFamily((int) $this->getFamId(), $con);
        PersonDeletionService::lockPeople([(int) $this->getPerId(), (int) $this->getEnteredBy(), (int) $this->getEditedBy()], $con);

        return parent::preSave($con);
    }

    public function setEntered($enteredBy): void
    {
        $this->setDateEntered(new \DateTimeImmutable());
        $this->setEnteredBy($enteredBy);
    }

    /** Notes people write are shown as written. */
    public function getDisplayText(): string
    {
        return (string) $this->getText();
    }

    public function getEditLink(): string
    {
        return '#note-' . $this->getId();
    }

    public function getDeleteLink(): string
    {
        return 'data-delete-note-' . $this->getId();
    }

    public function getDisplayEditedDate(string $format = 'Y-m-d h:i:s'): string
    {
        if (!empty($this->getDateLastEdited())) {
            return $this->getDateLastEdited($format);
        }

        return $this->getDateEntered($format);
    }

    public function getDisplayEditedBy(): int
    {
        if ($this->getEditedBy() !== 0) {
            return $this->getEditedBy();
        }

        return $this->getEnteredBy();
    }

    public function isPrivate(): bool
    {
        return $this->getPrivate() !== 0;
    }

    /**
     * The one read rule for user notes. Every note needs notes access; a private
     * note is for its author and those who may read private notes; being an
     * administrator is not enough.
     */
    public function isVisibleTo(User $user): bool
    {
        if (!$user->canReadNotes($this->getPerId(), $this->getFamId())) {
            return false;
        }

        return !$this->isPrivate()
            || $this->isWrittenBy($user)
            || $user->canReadPrivateNotes($this->getPerId(), $this->getFamId());
    }

    /** Anyone who may write notes edits a note they can see. */
    public function canBeEditedBy(User $user): bool
    {
        return $user->canWriteNotes() && $this->isVisibleTo($user);
    }

    /** The author deletes a note, or an administrator who can edit it. */
    public function canBeDeletedBy(User $user): bool
    {
        return $this->canBeEditedBy($user) && ($this->isWrittenBy($user) || $user->isAdmin());
    }

    /** Only the author decides whether a note is private. */
    public function canHavePrivacyChangedBy(User $user): bool
    {
        return $this->canBeEditedBy($user) && $this->isWrittenBy($user);
    }

    private function isWrittenBy(User $user): bool
    {
        return $this->getEnteredBy() === $user->getId();
    }
}
