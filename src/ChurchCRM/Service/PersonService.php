<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\data\Countries;
use ChurchCRM\data\States;
use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Portal\Auth\EmailChangeChannel;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SurnameUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

class PersonService
{
    /** @var array<int, string>|null */
    private static ?array $loginDeletionBlockedReasons = null;

    /**
     * Reasons the signed-in user may not delete each person who has a login, keyed by person ID.
     * People without a login, or whom the user may delete, are absent.
     *
     * @return array<int, string>
     */
    public static function getLoginDeletionBlockedReasons(): array
    {
        if (self::$loginDeletionBlockedReasons !== null) {
            return self::$loginDeletionBlockedReasons;
        }

        if (!AuthenticationManager::getCurrentUser()->isDeleteRecordsEnabled()) {
            return self::$loginDeletionBlockedReasons = [];
        }

        $personIds = array_map(intval(...), UserQuery::create()->select('PersonId')->find()->toArray());
        $currentUser = AuthenticationManager::getCurrentUser();
        $currentId = (int) $currentUser->getId();
        $isAdmin = $currentUser->isAdmin();
        // The signed-in administrator is always another signed-in-capable administrator for everyone else.
        $othersAreSafe = $isAdmin && $currentUser->canSignIn();

        $reasons = [];
        $userService = new UserService();
        $owner = (new OwnerService())->current();
        foreach ($personIds as $personId) {
            if ($personId === $currentId) {
                $reasons[$personId] = gettext("Can't delete yourself");
            } elseif (!$isAdmin) {
                $reasons[$personId] = gettext('Only an administrator can delete a person who has a login.');
            } elseif ($personId === (int) $owner?->getId()) {
                $reasons[$personId] = OwnerService::protectedReason($owner, $currentUser);
            } elseif (!$othersAreSafe && $userService->isLastAdmin($personId)) {
                $reasons[$personId] = gettext('The last administrator cannot be deleted.');
            }
        }

        return self::$loginDeletionBlockedReasons = $reasons;
    }

    /**
     * @return array<mixed, array<'address'|'displayName'|'familyID'|'familyRole'|'firstName'|'id'|'lastName'|'role'|'photoURI'|'title'|'uri', mixed>>
     */
    /**
     * Self-registered people reviewed on their own: individuals from the public form
     * and people a member proposed for their existing family in the Member Portal
     * (#9865). Members of a self-registered family are reviewed with that family.
     */
    public static function selfRegisteredPersonQuery(): PersonQuery
    {
        $query = PersonQuery::create()->filterByEnteredBy(Person::SELF_REGISTER);
        $selfRegisteredFamilyIds = FamilyQuery::create()
            ->filterByEnteredBy(Person::SELF_REGISTER)
            ->select('Id')
            ->find()
            ->getData();
        if ($selfRegisteredFamilyIds !== []) {
            $query->filterByFamId(null, Criteria::ISNULL)
                ->_or()
                ->filterByFamId($selfRegisteredFamilyIds, Criteria::NOT_IN);
        }

        return $query;
    }

    public function search(string $searchTerm, bool $includeFamilyRole = true): array
    {
        $searchLikeString = '%' . $searchTerm . '%';
        $people = PersonQuery::create()
            ->filterByFirstName($searchLikeString, Criteria::LIKE)
            ->_or()->filterByMiddleName($searchLikeString, Criteria::LIKE)
            ->_or()->filterByLastName($searchLikeString, Criteria::LIKE)
            ->_or()->filterByEmail($searchLikeString, Criteria::LIKE)
            ->limit(15)->find();
        $return = [];
        foreach ($people as $person) {
            $values['id'] = $person->getId();
            $values['familyID'] = $person->getFamId();
            $values['firstName'] = $person->getFirstName();
            $values['lastName'] = $person->getLastName();
            $values['displayName'] = $person->getFullName();
            $values['uri'] = $person->getViewURI();
            $values['photoURI'] = $person->getPhoto()->getPhotoURI();
            $values['title'] = $person->getTitle();
            $values['address'] = $person->getAddress();
            $values['role'] = $person->getFamilyRoleName();

            if ($includeFamilyRole) {
                $familyRole = '(';
                if ($values['familyID']) {
                    $roleText = $person->getFamilyRole() ? $person->getFamilyRoleName() : gettext('Part');
                    $familyLink = '<a href="people/family/' . $values['familyID'] . '">' . $person->getFamily()->getName() . '</a>';
                    $familyRole .= sprintf(gettext('%1$s of the %2$s family'), $roleText, $familyLink) . ' )';
                } else {
                    $familyRole = gettext('(No assigned family)');
                }
                $values['familyRole'] = $familyRole;
            }
            $return[] = $values;
        }

        return $return;
    }

    /**
     * @return array<mixed, array<int|string, mixed>>
     */
    public function getPeopleEmailsAndGroups(): array
    {
        // Step 1: Load people with emails and their group memberships.
        // Use LEFT JOIN so that people with an email but no group memberships are NOT silently
        // excluded (an INNER JOIN would drop them).
        // Group is NOT a direct relation of Person (it goes through Person2group2roleP2g2r),
        // so it cannot be joined here; groups are batch-loaded separately below.
        $people = PersonQuery::create()
            ->filterByEmail('', Criteria::NOT_EQUAL)
            ->leftJoinWithPerson2group2roleP2g2r()
            ->orderById()
            ->distinct()
            ->find();

        // Step 2: Collect all group IDs referenced by any membership.
        $allGroupIds = [];
        foreach ($people as $person) {
            foreach ($person->getPerson2group2roleP2g2rs() as $membership) {
                $gid = $membership->getGroupId();
                if ($gid !== null && $gid > 0) {
                    $allGroupIds[$gid] = true;
                }
            }
        }

        // Step 3: Batch-load all needed Group rows (single query — avoids N+1 on getGroup() calls).
        $groupMap = [];
        if ($allGroupIds !== []) {
            $groups = GroupQuery::create()->findPks(array_keys($allGroupIds));
            foreach ($groups as $g) {
                $groupMap[$g->getId()] = $g;
            }
        }

        // Step 4: Collect all unique (listId, optionId) pairs needed for role names.
        $roleLookupsNeeded = [];
        foreach ($people as $person) {
            foreach ($person->getPerson2group2roleP2g2rs() as $membership) {
                $group = $groupMap[$membership->getGroupId()] ?? null;
                if ($group !== null) {
                    $listId = $group->getRoleListId();
                    $optionId = $membership->getRoleId();
                    $roleLookupsNeeded[$listId] ??= [];
                    $roleLookupsNeeded[$listId][$optionId] = true;
                }
            }
        }

        // Batch-load all ListOption rows needed for role names: [listId][optionId] => optionName
        $roleNameMap = [];
        if ($roleLookupsNeeded !== []) {
            foreach ($roleLookupsNeeded as $listId => $optionIds) {
                $optionIdArray = array_keys($optionIds);
                $roles = ListOptionQuery::create()
                    ->filterById($listId)
                    ->filterByOptionId($optionIdArray)
                    ->find();

                $roleNameMap[$listId] ??= [];
                foreach ($roles as $role) {
                    $roleNameMap[$listId][$role->getOptionId()] = $role->getOptionName();
                }
            }
        }

        // Build result using pre-loaded data (no N+1 queries)
        $result = [];
        $processedPersonIds = [];
        foreach ($people as $person) {
            $personId = $person->getId();
            if (isset($processedPersonIds[$personId])) {
                continue;
            }
            $processedPersonIds[$personId] = true;

            $personData = [
                'id' => $personId,
                'email' => $person->getEmail(),
                'firstName' => $person->getFirstName(),
                'lastName' => $person->getLastName(),
            ];

            foreach ($person->getPerson2group2roleP2g2rs() as $membership) {
                $group = $groupMap[$membership->getGroupId()] ?? null;
                if ($group !== null) {
                    $listId = $group->getRoleListId();
                    $optionId = $membership->getRoleId();
                    $roleName = $roleNameMap[$listId][$optionId] ?? '';
                    $personData[$group->getName()] = $roleName;
                }
            }

            $result[] = $personData;
        }

        return $result;
    }

    /**
     * Build the set of person IDs that should be excluded from mailing lists
     * because the configured "Do Not Email" property is assigned to them.
     *
     * @param int[] $personIds Optional subset of person IDs to check (for efficiency).
     *                         When empty, checks all records for the property.
     * @return array<int, true> Map of personId → true
     */
    public function buildDoNotEmailSet(array $personIds = []): array
    {
        $propId = (int) SystemConfig::getValue('iDoNotEmailPropertyId');
        if ($propId <= 0) {
            return [];
        }
        $query = RecordPropertyQuery::create()->filterByPropertyId($propId);
        if ($personIds !== []) {
            $query->filterByRecordId($personIds);
        }
        $set = [];
        foreach ($query->find() as $r) {
            $set[(int) $r->getRecordId()] = true;
        }
        return $set;
    }

    /**
     * Returns mailing email lists for all active-family people, grouped by classification role.
     * Respects the iDoNotEmailPropertyId exclusion setting.
     *
     * Member recipients only. The church default address (sToEmailAddress) is a system
     * setting handled by the composer at render time, not returned here.
     *
     * `recipients` carries the person id and name next to each address so the composer can
     * send by id (POST /api/email/send) instead of by address.
     *
     * @return array{emails: string[], byRole: array<string, string[]>, recipients: list<array{personId: int, familyId: null, name: string, email: string}>}
     */
    public function getMailingEmails(): array
    {
        $doNotEmailSet = $this->buildDoNotEmailSet();

        $roleNameMap = [];
        foreach (ListOptionQuery::create()->filterById(1)->find() as $opt) {
            $roleNameMap[(int) $opt->getOptionId()] = $opt->getOptionName();
        }

        $persons = PersonQuery::create()->filterByActive()
            ->filterByFamId(null, Criteria::ISNOTNULL)
            ->leftJoinWithFamily()
            ->useQuery('Family')
                ->filterByDateDeactivated(null)
            ->endUse()
            ->filterByLiving()
            ->filterByEmail('', Criteria::NOT_EQUAL)
            ->find();

        $emails = [];
        $byRole = [];
        $recipients = [];
        $emailsSeen = [];

        foreach ($persons as $person) {
            if (isset($doNotEmailSet[(int) $person->getId()])) {
                continue;
            }
            $email = trim((string) $person->getEmail());
            if ($email === '' || isset($emailsSeen[strtolower($email)])) {
                continue;
            }
            $emailsSeen[strtolower($email)] = true;
            $emails[] = $email;
            $recipients[] = self::mailingRecipient($person, $email);

            $roleName = $roleNameMap[(int) $person->getClsId()] ?? gettext('Member');
            $byRole[$roleName][] = $email;
        }

        return ['emails' => $emails, 'byRole' => $byRole, 'recipients' => $recipients];
    }

    /**
     * One entry of the `recipients` array returned by the mailing-list methods.
     *
     * @return array{personId: int, familyId: null, name: string, email: string}
     */
    public static function mailingRecipient(Person $person, string $email): array
    {
        return [
            'personId' => (int) $person->getId(),
            'familyId' => null,
            'name'     => $person->getFullName(),
            'email'    => $email,
        ];
    }

    /**
     * Returns mailing email addresses for all members of a specific group,
     * grouped by their group role.
     * Respects the iDoNotEmailPropertyId exclusion setting.
     *
     * Member recipients only. The church default address (sToEmailAddress) is a system
     * setting handled by the composer at render time, not returned here.
     *
     * @param \ChurchCRM\model\ChurchCRM\Group $group The Group object (already loaded by GroupMiddleware)
     * @return array{emails: string[], byRole: array<string, string[]>, recipients: list<array{personId: int, familyId: null, name: string, email: string}>}
     */
    public function getGroupMailingEmails(Group $group): array
    {
        $groupId = (int) $group->getId();
        $memberships = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId($groupId)
            ->innerJoinWithPerson()
            ->usePersonQuery()
                ->filterByActive()
            ->endUse()
            ->find();

        $personIds = [];
        foreach ($memberships as $m) {
            $person = $m->getPerson();
            if ($person !== null) {
                $personIds[] = (int) $person->getId();
            }
        }

        // Short-circuit: no members → nothing to exclude (avoids a full RecordProperty scan)
        $doNotEmailSet = $personIds !== [] ? $this->buildDoNotEmailSet($personIds) : [];

        // Build role name map from the already-loaded Group (avoids an extra DB query)
        $roleNameMap = [];
        foreach (ListOptionQuery::create()->filterById((int) $group->getRoleListId())->find() as $opt) {
            $roleNameMap[(int) $opt->getOptionId()] = $opt->getOptionName();
        }

        $emails = [];
        $byRole = [];
        $recipients = [];
        $emailsSeen = [];

        foreach ($memberships as $membership) {
            $person = $membership->getPerson();
            if ($person === null) {
                continue;
            }
            if ($person->isDeceased()) {
                continue;
            }
            if (isset($doNotEmailSet[(int) $person->getId()])) {
                continue;
            }
            $email = trim((string) $person->getEmail());
            if ($email === '' || isset($emailsSeen[strtolower($email)])) {
                continue;
            }
            $emailsSeen[strtolower($email)] = true;
            $emails[] = $email;
            $recipients[] = self::mailingRecipient($person, $email);

            $roleName = $roleNameMap[(int) $membership->getRoleId()] ?? gettext('Member');
            $byRole[$roleName][] = $email;
        }

        return ['emails' => $emails, 'byRole' => $byRole, 'recipients' => $recipients];
    }

    /**
     * Get a list of families with head of household information.
     *
     * @param bool $allowAll When true, allows loading all families without search/classification filter
     *
     * @return array<int, string> Family list keyed by family ID, with formatted name and household head info
     */
    public function getFamilyList(string $dirRoleHead, string $dirRoleSpouse, int $classification = 0, ?string $searchTerm = null, bool $allowAll = false): array
    {
        // Require minimum 2 characters for search, or classification filter, to prevent loading entire database
        $hasValidSearch = $searchTerm !== null && mb_strlen(trim($searchTerm)) >= 2;
        $hasClassification = $classification > 0;

        if (!$hasValidSearch && !$hasClassification && !$allowAll) {
            return [];
        }

        // Build family query using Propel ORM
        $familyQuery = FamilyQuery::create();

        if ($hasClassification) {
            // Get family IDs that have persons with this classification
            $familyIds = PersonQuery::create()
                ->filterByClsId($classification)
                ->filterByFamId(null, Criteria::ISNOTNULL)
                ->select(['FamId'])
                ->distinct()
                ->find()
                ->toArray();

            if (empty($familyIds)) {
                return [];
            }
            $familyQuery->filterById($familyIds);
        }

        if ($hasValidSearch) {
            $familyQuery->filterByName('%' . trim($searchTerm) . '%', Criteria::LIKE);
        }

        $families = $familyQuery->orderByName()->find();

        // Build head of household roles array
        $headRoles = array_filter(array_map(intval(...), explode(',', $dirRoleHead ?: '1')));
        $spouseRole = max(0, (int) $dirRoleSpouse);
        if ($spouseRole > 0) {
            $headRoles[] = $spouseRole;
        }

        // Get all heads of household and spouses
        $headPersons = PersonQuery::create()
            ->filterByFmrId($headRoles)
            ->filterByFamId(null, Criteria::ISNOTNULL)
            ->orderByFamId()
            ->find();

        $aHead = [];
        foreach ($headPersons as $person) {
            $famId = $person->getFamId();
            $firstName = $person->getFirstName();
            if ($firstName) {
                if (isset($aHead[$famId])) {
                    $aHead[$famId] .= ' & ' . $firstName;
                } else {
                    $aHead[$famId] = $firstName;
                }
            }
        }

        // Build display array
        $familyArray = [];
        foreach ($families as $family) {
            $name = $family->getName();
            $famId = $family->getId();

            if (isset($aHead[$famId])) {
                $name .= ', ' . $aHead[$famId];
            }
            $name .= ' ' . $family->getAddress();

            $familyArray[$famId] = $name;
        }

        return $familyArray;
    }

    /**
     * Get count of people missing gender data.
     *
     * @return int Count of people with Gender = 0 (excluding system record)
     */
    public function getMissingGenderDataCount(): int
    {
        return PersonQuery::create()
            ->filterByGender(0)
            ->filterById(1, Criteria::NOT_EQUAL)
            ->count();
    }

    /**
     * Get count of people missing family role data.
     *
     * @return int Count of people with FmrId = 0 and assigned to a family
     */
    public function getMissingRoleDataCount(): int
    {
        return PersonQuery::create()
            ->filterByFmrId(0)
            ->filterById(1, Criteria::NOT_EQUAL)
            ->filterByFamId(null, Criteria::ISNOTNULL)
            ->count();
    }

    /**
     * Get count of people missing classification data.
     *
     * @return int Count of people with ClsId = 0 (excluding system record)
     */
    public function getMissingClassificationDataCount(): int
    {
        return PersonQuery::create()
            ->filterByClsId(0)
            ->filterById(1, Criteria::NOT_EQUAL)
            ->count();
    }

    /**
     * Problems that stop a person record from being saved, keyed by form field. Empty when it can be saved.
     *
     * @param array<string, mixed> $fields the record as {@see saveRecord()} takes it
     * @return array<string, string>
     */
    public function validateRecord(?Person $person, array $fields, User $editor): array
    {
        $errors = [];

        if (!Person::externalIdFits($fields['externalId'])) {
            $errors['externalId'] = sprintf(
                gettext('External ID can be at most %d characters. This one has %d.'),
                Person::EXTERNAL_ID_MAX_LENGTH,
                mb_strlen($fields['externalId'], 'UTF-8')
            );
        }

        if ($fields['lastName'] === '') {
            $errors['lastName'] = gettext('Enter a last name.');
        }

        $month = (int) $fields['birthMonth'];
        $day = (int) $fields['birthDay'];
        $year = (int) $fields['birthYear'];
        if ($month > 0 xor $day > 0) {
            $errors['birthDate'] = gettext('Invalid Birth Date: Missing birth month or day.');
        } elseif ($year > 0 && $month === 0 && $day === 0) {
            $errors['birthDate'] = gettext('Invalid Birth Date: Missing birth month and day.');
        } elseif ($year < 0) {
            $errors['birthYear'] = gettext('Invalid Year');
        } elseif ($year > 0 && $month > 0 && $day > 0 && !checkdate($month, $day, $year)) {
            $errors['birthDate'] = gettext('Invalid Birth Date.');
        }

        if ($fields['isDeceased'] && $person !== null && !$person->isNew()
            && (new UserService())->isLastSignInCapableAdmin((int) $person->getId())) {
            $errors['dateDeceased'] = gettext("Can't mark the only administrator who can sign in as deceased");
        }
        if ($fields['isDeceased'] && $person !== null && !$person->isNew() && empty($person->getDateDeceased())) {
            $ownerReason = OwnerService::statusRefusal((int) $person->getId(), $editor);
            if ($ownerReason !== null) {
                $errors['dateDeceased'] = $ownerReason;
            }
        }

        if ($fields['email'] !== '' && !EmailAddress::isValid($fields['email'])) {
            $errors['email'] = EmailAddress::validationMessage();
        } elseif ($person !== null && !$person->isNew()) {
            $refusal = (new SignInEmailPolicy())->changeRefusal($person, $fields['email'], $editor);
            if ($refusal !== null) {
                $errors['email'] = $refusal;
            }
        }

        if ($fields['workEmail'] !== '' && !EmailAddress::isValid($fields['workEmail'])) {
            $errors['workEmail'] = EmailAddress::validationMessage();
        }

        return $errors;
    }

    /**
     * Saves a person record checked by {@see validateRecord()}. A familyId of -1 creates a family
     * named after the person. Returns the saved person and the notice, if any, about their
     * family's active status changing with them.
     *
     * @param array<string, mixed>  $fields       title, firstName, middleName, lastName, suffix, gender,
     *                                            address1, address2, city, state, zip, country, homePhone,
     *                                            workPhone, cellPhone, email, workEmail, birthMonth, birthDay,
     *                                            birthYear, hideAge, familyId, familyRoleId, classificationId,
     *                                            gradeId, membershipDate, friendDate (ISO or ''), isDeceased,
     *                                            dateDeceased (ISO or ''), facebook, twitter, linkedIn, telegram, max, vk, externalId
     * @param array<string, string> $customValues field id (c1, c2, ...) => cleaned value
     * @param int[] $groupIds groups to add the person to, before the custom values are written
     * @return array{person: Person, familyMessage: ?string, failedGroupIds: int[], customError: ?string}
     */
    public function saveRecord(?Person $person, array $fields, array $customValues, User $editor, array $groupIds = []): array
    {
        $isNew = $person === null || $person->isNew();
        $familyId = (int) $fields['familyId'];
        // Created inside the person transaction so a rejected envelope does not leave an empty family.
        $createFamily = $familyId === -1;
        $familyRoleId = ($createFamily || $familyId > 0) ? (int) $fields['familyRoleId'] : 0;

        $familyStatus = new FamilyStatusService();
        $wasActiveMember = null;
        $markedDeceased = !$isNew && $fields['isDeceased'] && empty($person->getDateDeceased());
        if ($isNew) {
            $person = (new Person())
                ->setDateEntered(date('YmdHis'))
                ->setEnteredBy($editor->getId());
        } else {
            $wasActiveMember = $familyStatus->isActiveMember($person);
            $person
                ->setDateLastEdited(date('YmdHis'))
                ->setEditedBy($editor->getId());
        }

        // Clearing Address 1 on a family member clears every own-address field, so the family's address applies.
        $clearingFamilyAddress = !$isNew && $familyId > 0 && trim((string) $fields['address1']) === '';
        if ($clearingFamilyAddress) {
            foreach (['address1', 'address2', 'city', 'state', 'zip', 'country'] as $key) {
                $fields[$key] = '';
            }
        }

        $isGuardian = !empty($fields['isGuardian']);
        $isGuardianOriginal = array_key_exists('isGuardianOriginal', $fields)
            ? !empty($fields['isGuardianOriginal'])
            : ($isNew ? false : (bool) $person->getIsGuardian());
        $guardianChanged = $isGuardian !== $isGuardianOriginal;
        $oldFamilyId = $isNew ? 0 : (int) $person->getFamId();

        $birthYear = (int) $fields['birthYear'];
        $person
            ->setTitle($fields['title'])
            ->setFirstName($fields['firstName'])
            ->setMiddleName($fields['middleName'])
            ->setLastName($fields['lastName'])
            ->setSuffix($fields['suffix'])
            ->setGender((int) $fields['gender'])
            ->setAddress1($fields['address1'])
            ->setAddress2($fields['address2'])
            ->setCity($fields['city'])
            ->setState($clearingFamilyAddress ? '' : States::keepStoredIfSame($fields['country'], $person->getState(), $fields['state']))
            ->setZip($fields['zip'])
            ->setCountry($clearingFamilyAddress ? '' : Countries::keepStoredIfSame($person->getCountry(), $fields['country']))
            ->setHomePhone($fields['homePhone'])
            ->setWorkPhone($fields['workPhone'])
            ->setCellPhone($fields['cellPhone'])
            ->setEmail($fields['email'])
            ->setWorkEmail($fields['workEmail'])
            ->setBirthYear($birthYear >= 1000 && $birthYear <= 9999 ? $birthYear : null)
            ->setBirthMonth((int) $fields['birthMonth'])
            ->setBirthDay((int) $fields['birthDay'])
            ->setFamId($familyId > 0 ? $familyId : null)
            ->setFmrId($familyRoleId)
            ->setClsId((int) $fields['classificationId'])
            ->setGradeId($fields['gradeId'])
            ->setFlags($fields['hideAge'] ? 1 : 0)
            ->setFacebook($fields['facebook'])
            ->setTwitter($fields['twitter'])
            ->setLinkedIn($fields['linkedIn'])
            ->setTelegram($fields['telegram'])
            ->setMax($fields['max'])
            ->setVk($fields['vk'])
            ->setExternalId($fields['externalId'] !== '' ? $fields['externalId'] : null)
            ->setMembershipDate($fields['membershipDate'] !== '' ? $fields['membershipDate'] : null)
            ->setFriendDate($fields['friendDate'] !== '' ? $fields['friendDate'] : null)
            ->setDateDeceased($fields['isDeceased'] ? ($fields['dateDeceased'] !== '' ? $fields['dateDeceased'] : date('Y-m-d')) : null);

        $envelopeToSave = (int) ($fields['envelope'] ?? 0);
        $currentEnvelope = $isNew ? 0 : (int) ($person->getEnvelope() ?? 0);
        if ($editor->isFinanceEnabled()) {
            $person->setEnvelope($envelopeToSave);
        }
        // Recheck under the envelope lock so a second save sees this write.
        $lockEnvelope = $editor->isFinanceEnabled()
            && EnvelopeService::personEnvelopesEnabled()
            && $envelopeToSave > 0
            && $envelopeToSave !== $currentEnvelope;

        // The save and the sign-in changes it causes commit together, against the
        // address on record when the row is locked, not when the form was read.
        $emailPolicy = new SignInEmailPolicy();
        $commitPerson = function () use ($person, $familyId, $isNew, $emailPolicy, $editor, $lockEnvelope, $envelopeToSave, $currentEnvelope, $createFamily, $fields, $isGuardian, $guardianChanged, $oldFamilyId): void {
            $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
            $envelopeOriginal = array_key_exists('envelopeOriginal', $fields) ? (int) $fields['envelopeOriginal'] : $currentEnvelope;
            $writesEnvelope = $editor->isFinanceEnabled() && ($isNew ? $envelopeToSave > 0 : $envelopeToSave !== $envelopeOriginal);
            // Read before the transaction opens, so its reads start after the locks below.
            $storedFamilyId = $createFamily && !$isNew ? (int) PersonQuery::create()->filterById($person->getId())->select('FamId')->findOne($connection) : 0;
            $turnedOff = ($lockEnvelope || $writesEnvelope) && Propel::disableInstancePooling();
            $connection->beginTransaction();
            try {
                if ($writesEnvelope) {
                    EnvelopeService::lockEnvelopeSettings($connection);
                }
                $envelopeOn = $editor->isFinanceEnabled() && EnvelopeService::personEnvelopesEnabled();
                if ($editor->isFinanceEnabled()) {
                    $person->setEnvelope($envelopeToSave);
                } elseif ($isNew) {
                    $person->setEnvelope(EnvelopeService::newPersonEnvelope($envelopeOn, $envelopeToSave));
                } elseif (!$isNew) {
                    $person->setEnvelope($currentEnvelope);
                }
                if ($createFamily) {
                    if (!$isNew) {
                        // The family row first, then the person: the order merges and deletions lock in.
                        PersonDeletionService::lockFamily($storedFamilyId, $connection);
                        PersonQuery::create()->filterById($person->getId())->lockForUpdate()->select(['Id'])->find($connection);
                    }
                    $hidden = DirectoryListingService::hiddenNow($person, $connection);
                    $family = (new Family())
                        ->setDirectoryHideAddress($hidden['address'])
                        ->setDirectoryHideHomePhone($hidden['homePhone'])
                        ->setName(SurnameUtils::familyName((string) $fields['lastName']))
                        ->setAddress1($fields['address1'])
                        ->setAddress2($fields['address2'])
                        ->setCity($fields['city'])
                        ->setState($fields['state'])
                        ->setZip($fields['zip'])
                        ->setCountry($fields['country'])
                        ->setHomePhone($fields['homePhone'])
                        ->setDateEntered(new \DateTimeImmutable())
                        ->setEnteredBy($editor->getId());
                    $family->save($connection);
                    $family->reload(false, $connection);
                    $familyId = (int) $family->getId();
                    $person->setFamId($familyId);
                }
                // Family row first, then the person row: the same order a family merge locks.
                if ($familyId > 0) {
                    PersonDeletionService::lockFamily($familyId, $connection);
                    if (!FamilyQuery::create()->filterById($familyId)->exists($connection)) {
                        throw new \InvalidArgumentException(gettext('That family no longer exists. Choose a family and try again.'));
                    }
                }
                if (EnvelopeService::shouldGuardPersonEnvelope($writesEnvelope, $envelopeOn, $envelopeToSave)) {
                    EnvelopeService::guardPerson($isNew ? 0 : (int) $person->getId(), $envelopeToSave, $connection);
                }
                if (!$isNew && $envelopeOn && array_key_exists('envelopeOriginal', $fields)) {
                    $locked = PersonQuery::create()->filterById($person->getId())->lockForUpdate()->select(['Id', 'Envelope'])->findOne($connection);
                    $stored = (int) ($locked['Envelope'] ?? 0);
                    $write = $locked === null ? null : EnvelopeService::personEnvelopeWrite($stored, $envelopeOriginal, $envelopeToSave);
                    if ($write === null) {
                        throw new \InvalidArgumentException(gettext('An envelope number on this page changed since it was loaded. Nothing was saved.'));
                    }
                    $person->setEnvelope($write);
                } elseif (!$isNew && $editor->isFinanceEnabled() && !$envelopeOn) {
                    $person->setEnvelope($envelopeToSave);
                } elseif (!$isNew) {
                    $locked = PersonQuery::create()->filterById($person->getId())->lockForUpdate()->select(['Id', 'Envelope'])->findOne($connection);
                    if ($locked !== null) {
                        $person->setEnvelope((int) ($locked['Envelope'] ?? 0));
                    }
                }
                $oldEmail = $isNew
                    ? null
                    : (string) PersonQuery::create()->filterById($person->getId())->lockForUpdate()->select(['Email'])->findOne($connection);
                $nextIsGuardian = null;
                if ($isNew) {
                    $person->setIsGuardian($isGuardian);
                } else {
                    $lockedGuardianRow = PersonQuery::create()
                        ->filterById($person->getId())
                        ->lockForUpdate()
                        ->select(['FamId', 'IsGuardian'])
                        ->findOne($connection);
                    $lockedFamilyId = (int) ($lockedGuardianRow['FamId'] ?? $oldFamilyId);
                    $targetFamilyId = $familyId > 0 ? $familyId : 0;
                    if ($lockedFamilyId !== $targetFamilyId) {
                        $nextIsGuardian = false;
                    } elseif ($guardianChanged) {
                        $nextIsGuardian = $isGuardian;
                    }
                }
                $person->save($connection);
                // per_IsGuardian is lazyLoad="true" with default false, so setIsGuardian(false) on an
                // unloaded Person instance is treated as a no-op by Propel; write explicitly inside tx.
                if (!$isNew && $nextIsGuardian !== null) {
                    PersonQuery::create()
                        ->filterById($person->getId())
                        ->update(['IsGuardian' => $nextIsGuardian], $connection);
                    $person->setIsGuardian($nextIsGuardian);
                }
                $person->reload(false, $connection);
                $emailPolicy->recordChange($person, $oldEmail, EmailChangeChannel::STAFF, $editor);
                $connection->commit();
            } catch (\Throwable $e) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }

                throw $e;
            } finally {
                if ($turnedOff) {
                    Propel::enableInstancePooling();
                }
            }
        };
        $commitPerson();
        if ($markedDeceased) {
            (new OwnerService())->notifyStatusChange((int) $person->getId(), $editor, true);
        }

        $familyMessage = $wasActiveMember === null
            ? null
            : $familyStatus->followMember($person, $wasActiveMember, (int) $editor->getId());

        if ($person->hasOwnAddress() && $person->getGeocodeStatus() === Person::GEOCODE_UNTRIED) {
            (new FamilyService())->autoGeocodePerson($person);
        }

        $personId = (int) $person->getId();
        (new Photo('Person', $personId))->refresh();

        // Groups first, so a custom value the database refuses cannot leave the person without them.
        $failedGroupIds = $this->addToGroups($personId, $groupIds);

        $customError = null;
        $customFieldService = new CustomFieldService();
        try {
            if ($isNew) {
                (new PersonCustom())->setPerId($personId)->save();
            }
            $customFieldService->savePersonValues($personId, $customValues);
        } catch (\InvalidArgumentException $e) {
            $customError = $e->getMessage();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Person custom field values could not be saved', ['personId' => $personId, 'exception' => $e]);
            $customError = gettext('The person record was saved. Please review your custom field changes and try again.');
            try {
                $unsavedFields = $customFieldService->getUnsavedPersonFieldNames($personId, $customValues);
                if ($unsavedFields !== []) {
                    $customError = sprintf(gettext('The person record was saved. Your changes to these custom fields still need to be saved (%s).'), implode(', ', $unsavedFields));
                }
            } catch (\Throwable $lookupError) {
                LoggerUtils::getAppLogger()->warning('Unsaved person custom fields could not be identified', ['personId' => $personId, 'exception' => $lookupError]);
            }
        }

        return ['person' => $person, 'familyMessage' => $familyMessage, 'failedGroupIds' => $failedGroupIds, 'customError' => $customError];
    }

    /**
     * Adds a person to each group with the group's default role. Returns the group ids that failed.
     *
     * @param int[] $groupIds
     * @return int[]
     */
    public function addToGroups(int $personId, array $groupIds): array
    {
        $groupService = new GroupService();
        $failed = [];
        foreach ($groupIds as $groupId) {
            if ($groupService->addUserToGroup($groupId, $personId, 0) === false) {
                $failed[] = $groupId;
            }
        }

        return $failed;
    }
}
