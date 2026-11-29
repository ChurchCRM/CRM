<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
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
     * The editor and the only administrator who can sign in are never deactivated this way.
     */
    public function setFamilyActive(Family $family, bool $active, int $editorId): ?string
    {
        if ($family->isActive() === $active) {
            return null;
        }

        return Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME)->transaction(function () use ($family, $active, $editorId): ?string {
            $this->saveFamilyStatus(
                $family,
                $active,
                $active ? gettext('Marked the Family as Active') : gettext('Marked the Family as Inactive'),
                $editorId
            );

            return $active ? $this->reactivateMembers($family, $editorId) : $this->deactivateMembers($family, $editorId);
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

        $family = FamilyQuery::create()->findPk($familyId);
        if ($family === null || $family->isActive() === $isActive) {
            return null;
        }

        if ($isActive) {
            $this->saveFamilyStatus($family, true, gettext('Family reactivated automatically with a member'), $editorId);

            return sprintf(gettext('The %s family was inactive and has been reactivated.'), $family->getName());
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

    private function deactivateMembers(Family $family, int $editorId): ?string
    {
        $userService = new UserService();
        $deactivated = [];
        $kept = [];
        foreach (PersonQuery::create()->filterByFamId($family->getId())->find() as $person) {
            if (!$this->isActiveMember($person)) {
                continue;
            }
            $personId = (int) $person->getId();
            if ($personId === $editorId || $userService->isLastSignInCapableAdmin($personId)) {
                $kept[] = $person->getFullName();
                continue;
            }
            $this->saveMemberStatus($person, false, $editorId);
            $deactivated[] = $person->getFullName();
        }

        $messages = [];
        if ($deactivated !== []) {
            $messages[] = sprintf(gettext('Deactivated with the family: %s.'), implode(', ', $deactivated));
        }
        if ($kept !== []) {
            $messages[] = sprintf(gettext('Still active, because you cannot deactivate yourself or the only administrator who can sign in: %s.'), implode(', ', $kept));
        }

        return $messages === [] ? null : implode(' ', $messages);
    }

    private function reactivateMembers(Family $family, int $editorId): ?string
    {
        $reactivated = [];
        $members = PersonQuery::create()
            ->filterByFamId($family->getId())
            ->filterByDateDeactivated(null, Criteria::ISNOTNULL)
            ->filterByLiving()
            ->find();
        foreach ($members as $person) {
            $this->saveMemberStatus($person, true, $editorId);
            $reactivated[] = $person->getFullName();
        }

        return $reactivated === [] ? null : sprintf(gettext('Reactivated with the family: %s.'), implode(', ', $reactivated));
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
