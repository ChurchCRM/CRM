<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Utils\DateTimeUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * Keeps a family's active status and its people's in step.
 *
 * Every change returns the sentence the person making it must be told, or null when nothing else changed.
 */
class FamilyStatusService
{
    /** Living, not deactivated and outside the Inactive classifications. */
    public function isActiveMember(Person $person): bool
    {
        return $person->isActive()
            && !$person->isDeceased()
            && !(new ClassificationService())->isInactive((int) $person->getClsId());
    }

    /**
     * Activate or deactivate a family together with its people.
     *
     * The editor and the only administrator who can sign in are never deactivated this way,
     * and only an administrator changes people with a staff account or portal permissions.
     */
    public function setFamilyActive(Family $family, bool $active, User $editor): ?string
    {
        if ($family->isActive() === $active) {
            return null;
        }

        return Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME)->transaction(function () use ($family, $active, $editor): ?string {
            $editorId = (int) $editor->getId();
            $this->saveFamilyStatus(
                $family,
                $active,
                $active ? gettext('Marked the Family as Active') : gettext('Marked the Family as Inactive'),
                $editorId
            );

            return $active ? $this->reactivateMembers($family, $editor) : $this->deactivateMembers($family, $editor);
        });
    }

    /**
     * Apply a saved change in one person's status to their family.
     *
     * @param bool $wasActive isActiveMember() before the change
     */
    public function followMember(Person $person, bool $wasActive, int $editorId): ?string
    {
        $isActive = $this->isActiveMember($person);
        $familyId = (int) $person->getFamId();
        if ($isActive === $wasActive || $familyId <= 0) {
            return null;
        }

        // Locked so two edits to one family cannot each act on the other's stale view.
        return Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME)->transaction(
            fn (): ?string => $this->moveFamily($familyId, $isActive, $editorId)
        );
    }

    private function moveFamily(int $familyId, bool $isActive, int $editorId): ?string
    {
        $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        PersonDeletionService::lockFamily($familyId, $connection);
        $family = FamilyQuery::create()->findPk($familyId, $connection);
        $family?->reload(false, $connection);
        if ($family === null || $family->isActive() === $isActive) {
            return null;
        }

        if ($isActive) {
            $this->saveFamilyStatus($family, true, gettext('Family set active automatically with a member'), $editorId);

            return sprintf(gettext('The %s family was inactive and has been set active.'), $family->getName());
        }

        if ($this->hasActiveMember($family)) {
            return null;
        }

        $this->saveFamilyStatus($family, false, gettext('Family set inactive automatically: no active members remain'), $editorId);

        return sprintf(gettext('The %s family has no active members left and was set inactive.'), $family->getName());
    }

    private function hasActiveMember(Family $family): bool
    {
        return PersonQuery::create()
            ->filterByFamId($family->getId())
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->filterByLiving()
            ->filterByActiveClassification()
            ->count() > 0;
    }

    /** Staff accounts and portal permissions are an administrator's to switch off or back on. */
    private function isReservedForAdmin(Person $person, User $editor): bool
    {
        return !$editor->isAdmin() && (new SignInEmailPolicy())->needsAdministrator($person);
    }

    private function deactivateMembers(Family $family, User $editor): ?string
    {
        $editorId = (int) $editor->getId();
        $userService = new UserService();
        $deactivated = [];
        $kept = [];
        $reserved = [];
        $owner = (new OwnerService())->current();
        $ownerName = null;
        foreach (PersonQuery::create()->filterByFamId($family->getId())->find() as $person) {
            if (!$this->isActiveMember($person)) {
                continue;
            }
            $personId = (int) $person->getId();
            if ($personId !== $editorId && $personId === (int) $owner?->getId()) {
                $ownerName = $person->getFullName();
                continue;
            }
            if ($personId === $editorId || $userService->isLastSignInCapableAdmin($personId)) {
                $kept[] = $person->getFullName();
                continue;
            }
            if ($this->isReservedForAdmin($person, $editor)) {
                $reserved[] = $person->getFullName();
                continue;
            }
            $this->saveMemberStatus($person, false, $editorId);
            $deactivated[] = $person->getFullName();
        }

        $messages = [];
        if ($deactivated !== []) {
            $messages[] = sprintf(gettext('Set inactive with the family: %s.'), implode(', ', $deactivated));
        }
        if ($kept !== []) {
            $messages[] = sprintf(gettext('Still active, because you cannot set yourself or the only administrator who can sign in inactive: %s.'), implode(', ', $kept));
        }
        if ($ownerName !== null) {
            $messages[] = sprintf(gettext('Still active, because they are the Owner: %s.'), $ownerName);
        }
        if ($reserved !== []) {
            $messages[] = sprintf(gettext('Still active, because only an administrator can set people with a staff account or portal permissions inactive: %s.'), implode(', ', $reserved));
        }

        return $messages === [] ? null : implode(' ', $messages);
    }

    private function reactivateMembers(Family $family, User $editor): ?string
    {
        $reactivated = [];
        $reserved = [];
        $members = PersonQuery::create()
            ->filterByFamId($family->getId())
            ->filterByDateDeactivated(null, Criteria::ISNOTNULL)
            ->filterByLiving()
            ->find();
        foreach ($members as $person) {
            if ($this->isReservedForAdmin($person, $editor)) {
                $reserved[] = $person->getFullName();
                continue;
            }
            $this->saveMemberStatus($person, true, (int) $editor->getId());
            $reactivated[] = $person->getFullName();
        }

        $messages = [];
        if ($reactivated !== []) {
            $messages[] = sprintf(gettext('Set active with the family: %s.'), implode(', ', $reactivated));
        }
        if ($reserved !== []) {
            $messages[] = sprintf(gettext('Still inactive, because only an administrator can set people with a staff account or portal permissions active: %s.'), implode(', ', $reserved));
        }

        return $messages === [] ? null : implode(' ', $messages);
    }

    private function saveFamilyStatus(Family $family, bool $active, string $noteText, int $editorId): void
    {
        $now = DateTimeUtils::getNowDateTime();
        $family->setDateDeactivated($active ? null : $now);

        $note = new Note();
        $note->setFamId($family->getId());
        $note->setText($noteText);
        $note->setType('edit');
        $note->setEntered($editorId);
        $note->save();

        $family->setDateLastEdited($now);
        $family->setEditedBy($editorId);
        $family->saveWithoutUpdateNote();
    }

    private function saveMemberStatus(Person $person, bool $active, int $editorId): void
    {
        $today = DateTimeUtils::getToday();
        $person->setDateDeactivated($active ? null : $today);

        $note = new Note();
        $note->setPerId($person->getId());
        $note->setText($active ? gettext('Marked the Person as Active with the family') : gettext('Marked the Person as Inactive with the family'));
        $note->setType('edit');
        $note->setEntered($editorId);
        $note->save();

        $person->setDateLastEdited($today);
        $person->setEditedBy($editorId);
        $person->saveWithoutUpdateNote();
    }
}
