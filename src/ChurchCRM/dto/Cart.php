<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2r;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\GroupService;
use ChurchCRM\Service\PersonService;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class Cart
{
    private const string SESSION_KEY = 'aPeopleCart';

    /**
     * @return int[]
     */
    public static function getPersonIds(): array
    {
        return array_values(array_map(intval(...), array_filter($_SESSION[self::SESSION_KEY] ?? [], is_numeric(...))));
    }

    public static function hasPerson($PersonID): bool
    {
        return in_array($PersonID, $_SESSION[self::SESSION_KEY] ?? [], false);
    }

    /**
     * False for an empty list.
     */
    public static function hasAllPeople(array $PersonIDs): bool
    {
        foreach ($PersonIDs as $PersonID) {
            if (!self::hasPerson($PersonID)) {
                return false;
            }
        }

        return $PersonIDs !== [];
    }

    public static function addPerson($PersonID): bool
    {
        if (!is_numeric($PersonID)) {
            throw new \Exception(gettext('PersonID for Cart must be numeric'), 400);
        }
        if (!self::hasPerson($PersonID)) {
            $_SESSION[self::SESSION_KEY][] = (int)$PersonID;
            return true; // Person was added
        }
        return false; // Person already existed
    }

    public static function addPersonArray($PersonArray): array
    {
        $result = [
            'added' => [],
            'duplicate' => []
        ];
        
        foreach ($PersonArray as $PersonID) {
            if (Cart::addPerson($PersonID)) {
                $result['added'][] = (int)$PersonID;
            } else {
                $result['duplicate'][] = (int)$PersonID;
            }
        }
        
        return $result;
    }

    public static function addGroup($GroupID): void
    {
        if (!is_numeric($GroupID)) {
            throw new \Exception(gettext('GroupID for Cart must be numeric'), 400);
        }
        $GroupMembers = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId($GroupID)
            ->find();
        foreach ($GroupMembers as $GroupMember) {
            Cart::addPerson($GroupMember->getPersonId());
        }
    }

    public static function addFamily($FamilyID): array
    {
        if (!is_numeric($FamilyID)) {
            throw new \Exception(gettext('FamilyID for Cart must be numeric'), 400);
        }
        
        $result = [
            'added' => [],
            'duplicate' => []
        ];
        
        $FamilyMembers = PersonQuery::create()
            ->filterByFamId($FamilyID)
            ->find();
        foreach ($FamilyMembers as $FamilyMember) {
            if (Cart::addPerson($FamilyMember->getId())) {
                $result['added'][] = (int)$FamilyMember->getId();
            } else {
                $result['duplicate'][] = (int)$FamilyMember->getId();
            }
        }
        
        return $result;
    }

    public static function intersectArrayWithPeopleCart($aIDs): void
    {
        if (isset($_SESSION[self::SESSION_KEY]) && is_array($aIDs)) {
            $_SESSION[self::SESSION_KEY] = array_intersect($_SESSION[self::SESSION_KEY], $aIDs);
        }
    }

    public static function removePerson($PersonID): void
    {
        // make sure the cart array exists
        // we can't remove anybody if there is no cart
        if (!is_numeric($PersonID)) {
            throw new \Exception(gettext('PersonID for Cart must be numeric'), 400);
        }
        if (isset($_SESSION[self::SESSION_KEY])) {
            $aTempArray[] = $PersonID; // the only element in this array is the ID to be removed
            $_SESSION[self::SESSION_KEY] = array_values(array_diff($_SESSION[self::SESSION_KEY], $aTempArray));
        }
    }

    public static function removePersonArray($aIDs): void
    {
        // make sure the cart array exists
        // we can't remove anybody if there is no cart
        if (isset($_SESSION[self::SESSION_KEY]) && is_array($aIDs)) {
            $_SESSION[self::SESSION_KEY] = array_values(array_diff($_SESSION[self::SESSION_KEY], $aIDs));
        }
    }

    public static function removeGroup($GroupID): void
    {
        if (!is_numeric($GroupID)) {
            throw new \Exception(gettext('GroupID for Cart must be numeric'), 400);
        }
        $GroupMembers = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId($GroupID)
            ->find();
        foreach ($GroupMembers as $GroupMember) {
            Cart::removePerson($GroupMember->getPersonId());
        }
    }

    public static function removeFamily($FamilyID): void
    {
        if (!is_numeric($FamilyID)) {
            throw new \Exception(gettext('FamilyID for Cart must be numeric'), 400);
        }
        $FamilyMembers = PersonQuery::create()
            ->filterByFamId($FamilyID)
            ->find();
        foreach ($FamilyMembers as $FamilyMember) {
            Cart::removePerson($FamilyMember->getId());
        }
    }

    public static function hasPeople(): bool
    {
        return self::countPeople() !== 0;
    }

    public static function countPeople(): int
    {
        return count($_SESSION[self::SESSION_KEY] ?? []);
    }

    /**
     * Returns the current cart person IDs as a comma-separated string.
     */
    public static function getCartIdString(): string
    {
        return implode(',', array_filter(self::getPersonIds()));
    }

    public static function countFamilies()
    {
        $persons = PersonQuery::create()
            ->distinct()
            ->select(['Person.FamId'])
            ->filterById(self::getPersonIds())
            ->orderByFamId()
            ->find();

        return $persons->count();
    }

    public static function emptyToGroup($GroupID, $RoleID): array
    {
        $groupService = new GroupService();
        $failedPeople = [];

        foreach (self::getPersonIds() as $element) {
            if ($groupService->addUserToGroup($GroupID, $element, (int) $RoleID) === false) {
                $failedPeople[] = $element;
            }
        }

        $_SESSION[self::SESSION_KEY] = $failedPeople;

        return $failedPeople;
    }

    /**
     * Assign all eligible cart people (famId === 0) to a family with per-person roles.
     *
     * When $con is provided the method participates in the caller's transaction
     * (no nested begin/commit) and does NOT clear the session cart — the caller
     * is responsible for clearing it after a successful commit.
     *
     * When $con is null the method manages its own transaction and clears the
     * session cart on success.
     *
     * @param int                    $familyId       ID of the target family (must already exist)
     * @param array                  $roleByPersonId Map of personId => familyRoleId for eligible persons
     * @param ConnectionInterface|null $con          Optional connection; omit to manage own transaction
     * @return int  Number of persons actually assigned
     */
    public static function emptyToFamily(int $familyId, array $roleByPersonId, ?ConnectionInterface $con = null): int
    {
        $assigned = 0;
        $ownTransaction = ($con === null);
        if ($ownTransaction) {
            $con = Propel::getConnection();
            $con->beginTransaction();
        }
        try {
            // Iterate $roleByPersonId rather than the raw session array (fixes F5).
            // This eliminates the race where a person added in another tab between the
            // route's DB snapshot (T1) and this loop (T2) would be missing from
            // $roleByPersonId and previously caused an InvalidArgumentException.
            // All values in $roleByPersonId are guaranteed non-zero by the route.
            foreach ($roleByPersonId as $personId => $roleId) {
                $person = PersonQuery::create()->findOneById((int) $personId);
                if ($person === null || $person->getFamId() !== null) {
                    // Skip missing or already-in-a-family persons (fixes B3)
                    continue;
                }
                $person->setFamId($familyId)->setFmrId((int) $roleId)->save($con);
                PersonQuery::create()->filterById($person->getId())->update(['IsGuardian' => false], $con);
                $assigned++;
            }
            if ($ownTransaction) {
                $con->commit();
                self::emptyAll();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $con->rollBack();
            }
            throw $e;
        }
        return $assigned;
    }

    public static function getCartPeople()
    {
        return PersonQuery::create()
            ->filterById(self::getPersonIds())
            ->leftJoinWithFamily()
            ->find();
    }

    /**
     * Returns unique email addresses for all people in the cart.
     * Respects the iDoNotEmailPropertyId exclusion setting.
     *
     * The configured sToEmailAddress is intentionally NOT included here; it is a system
     * setting the composer reads from window.CRM.comm.defaultEmailToAddress and offers as a
     * removable default recipient.
     *
     * @return string[]
     */
    public static function getEmails(): array
    {
        return array_column(self::getEmailRecipients(), 'email');
    }

    /**
     * Returns the cart people who can be emailed, one entry per unique address, with the
     * person id and name so the composer can send by id (POST /api/email/send).
     * Respects the iDoNotEmailPropertyId exclusion setting.
     *
     * @return list<array{personId: int, familyId: null, name: string, email: string}>
     */
    public static function getEmailRecipients(): array
    {
        $cartIds = array_values(array_filter(self::getPersonIds(), fn (int $id): bool => $id > 0));
        if ($cartIds === []) {
            return [];
        }

        // Delegate to PersonService to avoid duplicating the DoNotEmail exclusion logic
        $doNotEmailSet = (new PersonService())->buildDoNotEmailSet($cartIds);

        $recipients = [];
        $emailsSeen = [];
        // No per_fam_ID filter here: the cart may intentionally contain persons
        // with per_fam_ID=NULL (unassigned). We email whoever is in the cart.
        foreach (PersonQuery::create()->filterByActive()
            ->filterById($cartIds)
            ->filterByEmail('', Criteria::NOT_EQUAL)
            ->find() as $cartPerson) {
            if (isset($doNotEmailSet[(int) $cartPerson->getId()])) {
                continue;
            }
            $email = trim((string) $cartPerson->getEmail());
            if ($email !== '' && !isset($emailsSeen[strtolower($email)])) {
                $emailsSeen[strtolower($email)] = true;
                $recipients[] = PersonService::mailingRecipient($cartPerson, $email);
            }
        }

        return $recipients;
    }

    public static function getSMSLink(): string
    {
        /* @var $cartPerson ChurchCRM\Person */
        $people = Cart::getCartPeople();
        $SMSNumberArray = [];
        foreach ($people as $cartPerson) {
            if (!empty($cartPerson->getCellPhone())) {
                $SMSNumberArray[] = $cartPerson->getCellPhone();
            }
        }

        return implode(',', $SMSNumberArray);
    }

    public static function emptyAll(): void
    {
        $_SESSION[self::SESSION_KEY] = [];
    }
}
