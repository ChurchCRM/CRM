<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\FamilyEmailMoveQuery;
use ChurchCRM\model\ChurchCRM\FamilyImportantDateQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\LifecycleRecordQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\LoginAsPersonSessionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\MultibuyQuery;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonDeviceQuery;
use ChurchCRM\model\ChurchCRM\PersonEmailChangeQuery;
use ChurchCRM\model\ChurchCRM\PersonImportantDateQuery;
use ChurchCRM\model\ChurchCRM\PersonPasskeyQuery;
use ChurchCRM\model\ChurchCRM\UserPasskeyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninRequestQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\PortalGrantQuery;
use ChurchCRM\model\ChurchCRM\PortalSigninAuditQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\ReportPresetQuery;
use ChurchCRM\model\ChurchCRM\TokenQuery;
use ChurchCRM\model\ChurchCRM\Token;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserRoleQuery;
use ChurchCRM\model\ChurchCRM\UserSettingQuery;
use ChurchCRM\model\ChurchCRM\VolunteerAssignmentQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\model\ChurchCRM\VolunteerNotificationQuery;
use ChurchCRM\model\ChurchCRM\VolunteerQualificationQuery;
use ChurchCRM\model\ChurchCRM\VolunteerRequirementDefaultQuery;
use ChurchCRM\model\ChurchCRM\VolunteerResponseQuery;
use ChurchCRM\model\ChurchCRM\VolunteerScopeQuery;
use ChurchCRM\model\ChurchCRM\VolunteerSwapQuery;
use ChurchCRM\model\ChurchCRM\WhyCameQuery;
use ChurchCRM\Portal\Auth\LoginAsPersonEndReason;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Merges two person records that are the same human into one surviving record.
 *
 * Everything attached to the duplicate moves to the winner inside one transaction, then the
 * emptied duplicate is removed through the normal person deletion, whose history guard runs
 * again and rolls the merge back if anything still points at the duplicate. The merge is
 * one-way; a note on the winner records who merged which record and what moved. The winner
 * keeps the more private directory choice of the two: hidden details and not being listed. A
 * home phone or address it takes over that the duplicate's family hid stays hidden as the winner's own.
 */
final class PersonMergeService
{
    public const string NOTE_TYPE = 'merge';
    public const string TAKE_DUPLICATE = 'duplicate';
    public const string FAMILY_ROLE_PICK = 'familyRole';

    /** Geocoding follows the address it was computed from. */
    private const array ADDRESS_GEOCODE_COLUMNS = ['Latitude', 'Longitude', 'GeocodeTriedAt'];

    /**
     * What the merge would do, for the confirmation screen.
     *
     * Conflicts are values both records hold differently; each has a pick key, and the
     * winner's value is kept unless the pick key is sent as TAKE_DUPLICATE. Fills are values
     * only the duplicate holds; the winner takes them. `headless` lists the families left with
     * no Head of Household for each family-role pick (`winner`, `duplicate`).
     *
     * @return array{
     *     winner: array<string, mixed>,
     *     duplicate: array<string, mixed>,
     *     blockers: list<string>,
     *     conflicts: list<array{key: string, label: string, winner: string, duplicate: string}>,
     *     fills: list<array{label: string, value: string}>,
     *     moves: list<array{label: string, count: int}>,
     *     account: list<string>,
     *     warnings: list<string>,
     *     headless: array{winner: list<string>, duplicate: list<string>},
     *     planHash: string
     * }
     */
    public function preview(Person $winner, Person $duplicate, int $actorId, ?ConnectionInterface $con = null): array
    {
        $winnerUser = UserQuery::create()->findPk((int) $winner->getId(), $con);
        $duplicateUser = UserQuery::create()->findPk((int) $duplicate->getId(), $con);

        $conflicts = [];
        $fills = [];
        foreach ($this->personFields() as $key => [$label, $columns]) {
            $winnerValue = $this->fieldValue($winner, $columns);
            $duplicateValue = $this->fieldValue($duplicate, $columns);
            if ($duplicateValue === '' || $duplicateValue === $winnerValue) {
                continue;
            }
            if ($winnerValue === '') {
                $fills[] = ['label' => $label, 'value' => $this->displayField($key, $duplicate)];
            } else {
                $conflicts[] = ['key' => 'person:' . $key, 'label' => $label, 'winner' => $this->displayField($key, $winner), 'duplicate' => $this->displayField($key, $duplicate)];
            }
        }

        if ($this->hasFamilyRolePick($winner, $duplicate)) {
            $conflicts[] = [
                'key' => self::FAMILY_ROLE_PICK,
                'label' => gettext('Family Role'),
                'winner' => $winner->getFamilyRoleName(),
                'duplicate' => $duplicate->getFamilyRoleName(),
            ];
        }

        $custom = (new CustomFieldService())->comparePersonValues((int) $winner->getId(), (int) $duplicate->getId());
        foreach ($custom['conflicts'] as $field) {
            $conflicts[] = ['key' => 'custom:' . $field['id'], 'label' => $field['name'], 'winner' => $field['winner'], 'duplicate' => $field['duplicate']];
        }
        foreach ($custom['fills'] as $field) {
            $fills[] = ['label' => $field['name'], 'value' => $field['value']];
        }

        foreach ($this->propertyConflicts((int) $winner->getId(), (int) $duplicate->getId(), $con) as $propertyId => [$name, $winnerValue, $duplicateValue]) {
            $conflicts[] = ['key' => 'property:' . $propertyId, 'label' => sprintf(gettext('Property: %s'), $name), 'winner' => $winnerValue, 'duplicate' => $duplicateValue];
        }
        foreach ($this->groupRoleConflicts((int) $winner->getId(), (int) $duplicate->getId(), $con) as $groupId => [$name, $winnerRole, $duplicateRole]) {
            $conflicts[] = ['key' => 'group:' . $groupId, 'label' => sprintf(gettext('Role in %s'), $name), 'winner' => $winnerRole, 'duplicate' => $duplicateRole];
        }
        $customFields = new CustomFieldService();
        $stored = [
            'custom' => [$customFields->getPersonValues((int) $winner->getId()), $customFields->getPersonValues((int) $duplicate->getId())],
            'groupprop' => [],
            'personGiving' => $this->personGivingFingerprint((int) $duplicate->getId(), $con),
        ];
        foreach ($this->duplicateGroupsWithProperties((int) $duplicate->getId(), $con) as $groupId => $groupName) {
            $stored['groupprop'][$groupId] = $customFields->getGroupPropertyValues($groupId, [(int) $winner->getId(), (int) $duplicate->getId()]);
            $values = $customFields->compareGroupPropertyValues($groupId, (int) $winner->getId(), (int) $duplicate->getId());
            foreach ($values['conflicts'] as $field) {
                $conflicts[] = ['key' => 'groupprop:' . $groupId . ':' . $field['id'], 'label' => $groupName . ': ' . $field['name'], 'winner' => $field['winner'], 'duplicate' => $field['duplicate']];
            }
            foreach ($values['fills'] as $field) {
                $fills[] = ['label' => $groupName . ': ' . $field['name'], 'value' => $field['value']];
            }
        }

        $plan = [
            'winner' => $this->summary($winner, $winnerUser),
            'duplicate' => $this->summary($duplicate, $duplicateUser),
            'blockers' => $this->blockers($winner, $duplicate, $winnerUser, $duplicateUser, $actorId, $con),
            'conflicts' => $conflicts,
            'fills' => $fills,
            'moves' => $this->moveCounts($winner, $duplicate, $winnerUser, $duplicateUser, $con),
            'account' => $this->accountOutcome($winner, $duplicate, $winnerUser, $duplicateUser),
            'warnings' => $this->familyWarnings($winner, $duplicate, $con),
            'headless' => [
                'winner' => $this->familiesLeftWithoutHead($winner, $duplicate, false, $con),
                'duplicate' => $this->familiesLeftWithoutHead($winner, $duplicate, true, $con),
            ],
        ];
        $plan['planHash'] = self::hashPlan($plan, $stored);

        return $plan;
    }

    /**
     * Fingerprint of everything the confirmation shows about the outcome: values, fills,
     * counts, the login outcome and the warnings, plus the stored custom field and group
     * property values behind them, since a displayed name can stand for more than one stored
     * person id. A merge runs only against the same plan.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $stored
     */
    private static function hashPlan(array $plan, array $stored): string
    {
        return hash('sha256', (string) json_encode([
            (int) $plan['winner']['id'],
            (int) $plan['duplicate']['id'],
            $plan['conflicts'],
            $plan['fills'],
            $plan['moves'],
            $plan['account'],
            $plan['warnings'],
            $plan['headless'],
            $stored,
        ]));
    }

    /**
     * Merges the duplicate into the winner and removes the duplicate.
     *
     * @param array<string, string> $picks conflict key => TAKE_DUPLICATE for each conflict the duplicate's value wins
     * @param string $planHash the `planHash` of the preview the administrator confirmed
     *
     * @return list<array{label: string, count: int}> what moved, by kind
     */
    public function merge(int $winnerId, int $duplicateId, array $picks, bool $confirmNoHead, string $planHash, int $actorId): array
    {
        if ($winnerId === $duplicateId) {
            throw new PersonMergeBlockedException(gettext('Choose two different people to merge.'));
        }

        $con = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $changed = gettext('The two records changed since the confirmation was shown. Review the merge again.');
        // Read before the transaction opens, so its snapshot starts after the locks below.
        $familyIds = $this->familyIds([$winnerId, $duplicateId], $con);
        $pooling = Propel::isInstancePoolingEnabled();
        Propel::disableInstancePooling();
        $con->beginTransaction();
        try {
            // Family rows first, then people with the administrator who records the merge in
            // finance history: the order FinanceAuditService::lockActor() describes.
            foreach ($familyIds as $familyId) {
                PersonDeletionService::lockFamily($familyId, $con);
            }
            PersonDeletionService::lockPeople([$winnerId, $duplicateId, $actorId], $con);
            // Lock sign-in rows before preview reads them. On MariaDB with snapshot
            // isolation, a later lock of a row this transaction already read fails
            // if Disable sign-in committed in between.
            foreach ([$winnerId, $duplicateId] as $personId) {
                PersonSigninQuery::create()->filterByPersonId($personId)->lockForUpdate()->findOne($con);
            }
            $winner = PersonQuery::create()->findPk($winnerId, $con);
            $duplicate = PersonQuery::create()->findPk($duplicateId, $con);
            if ($winner === null || $duplicate === null) {
                throw new PersonMergeBlockedException(gettext('One of the two people no longer exists.'));
            }
            if ($this->familyIds([$winnerId, $duplicateId], $con) !== $familyIds) {
                throw new PersonMergeBlockedException($changed);
            }

            $plan = $this->preview($winner, $duplicate, $actorId, $con);
            if ($plan['blockers'] !== []) {
                throw new PersonMergeBlockedException(implode(' ', $plan['blockers']));
            }
            if (!hash_equals($plan['planHash'], $planHash)) {
                throw new PersonMergeBlockedException($changed);
            }
            $conflictKeys = array_column($plan['conflicts'], 'key');
            $taken = [];
            foreach ($picks as $key => $choice) {
                if ($choice !== self::TAKE_DUPLICATE) {
                    continue;
                }
                if (!in_array($key, $conflictKeys, true)) {
                    throw new PersonMergeBlockedException($changed);
                }
                $taken[] = (string) $key;
            }
            $takeFamilyRole = in_array(self::FAMILY_ROLE_PICK, $taken, true);
            if ($plan['headless'][$takeFamilyRole ? 'duplicate' : 'winner'] !== [] && !$confirmNoHead) {
                throw new PersonMergeBlockedException(gettext('Confirm that the family will have no Head of Household.'));
            }

            $winnerUser = UserQuery::create()->findPk($winnerId, $con);
            $duplicateUser = UserQuery::create()->findPk($duplicateId, $con);
            $duplicateUserName = $duplicateUser?->getUserName();
            $photo = $duplicate->getPhoto();

            $this->mergeProfile($winner, $duplicate, $taken, $takeFamilyRole, $actorId, $con);
            $this->moveGroups($winnerId, $duplicateId, $taken, $con);
            $this->moveProperties($winnerId, $duplicateId, $taken, $con);
            $this->moveHistory($winnerId, $duplicateId, $con);
            (new GivingAttributionService($actorId))->movePersonDonations($duplicateId, $winnerId, $con);
            $this->moveVolunteering($winnerId, $duplicateId, $con);
            $this->moveAccount($winnerId, $duplicateId, $winnerUser, $duplicateUser, $con);
            $this->movePortal($winnerId, $duplicateId, $winnerUser !== null && $duplicateUser !== null, $con);
            $this->repointActors($winnerId, $duplicateId, $con);
            (new FinanceAuditService())->repointActor($duplicateId, $winnerId, $actorId, $con);
            CanadianDonationReceiptService::repointActor($duplicateId, $winnerId, $actorId, $con);

            $this->writeAuditNote($winnerId, $duplicate, $plan['moves'], $duplicateUserName, $winnerUser !== null && $duplicateUser !== null, $actorId, $con);

            $duplicate->reload(false, $con);
            $duplicate->delete($con);

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        } finally {
            if ($pooling) {
                Propel::enableInstancePooling();
            }
        }

        // Files cannot roll back, so the photo moves only after the merge has committed.
        if (!$photo->moveTo($winnerId)) {
            LoggerUtils::getAppLogger()->error('Merged person photo could not be moved; it stays under the removed id', ['winnerId' => $winnerId, 'duplicateId' => $duplicateId]);
        }
        LoggerUtils::getAppLogger()->info('Person records merged', ['winnerId' => $winnerId, 'duplicateId' => $duplicateId, 'actorId' => $actorId]);

        return $plan['moves'];
    }

    /**
     * @param int[] $personIds
     *
     * @return list<int> the families these people belong to, sorted
     */
    private function familyIds(array $personIds, ConnectionInterface $con): array
    {
        $ids = array_map(intval(...), PersonQuery::create()->filterById($personIds, Criteria::IN)->select(['FamId'])->find($con)->toArray());
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Groups with group-specific properties that the duplicate belongs to.
     *
     * @return array<int, string> group id => group name
     */
    private function duplicateGroupsWithProperties(int $duplicateId, ?ConnectionInterface $con): array
    {
        $groups = [];
        foreach (Person2group2roleP2g2rQuery::create()->filterByPersonId($duplicateId)->orderByGroupId()->find($con) as $membership) {
            $group = GroupQuery::create()->findPk($membership->getGroupId(), $con);
            if ($group !== null && $group->getHasSpecialProps()) {
                $groups[(int) $group->getId()] = (string) $group->getName();
            }
        }

        return $groups;
    }

    /**
     * Person fields a merge compares. Each key covers the columns that change together.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function personFields(): array
    {
        return [
            'Title' => [gettext('Title'), ['Title']],
            'FirstName' => [gettext('First Name'), ['FirstName']],
            'MiddleName' => [gettext('Middle Name'), ['MiddleName']],
            'LastName' => [gettext('Last Name'), ['LastName']],
            'Suffix' => [gettext('Suffix'), ['Suffix']],
            'Gender' => [gettext('Gender'), ['Gender']],
            'BirthDate' => [gettext('Birth Date'), ['BirthMonth', 'BirthDay', 'BirthYear']],
            'Address' => [gettext('Address'), ['Address1', 'Address2', 'City', 'State', 'Zip', 'Country']],
            'HomePhone' => [gettext('Home Phone'), ['HomePhone']],
            'WorkPhone' => [gettext('Work Phone'), ['WorkPhone']],
            'CellPhone' => [gettext('Mobile Phone'), ['CellPhone']],
            'Email' => [gettext('Email'), ['Email']],
            'WorkEmail' => [gettext('Work / Other Email'), ['WorkEmail']],
            'Classification' => [gettext('Classification'), ['ClsId']],
            'Grade' => [gettext('Grade'), ['GradeId']],
            'Envelope' => [gettext('Envelope'), ['Envelope']],
            'MembershipDate' => [gettext('Membership Date'), ['MembershipDate']],
            'FriendDate' => [gettext('Friend Date'), ['FriendDate']],
            'DateDeceased' => [gettext('Deceased'), ['DateDeceased']],
            'Facebook' => ['Facebook', ['Facebook']],
            'Twitter' => ['X', ['Twitter']],
            'LinkedIn' => ['LinkedIn', ['LinkedIn']],
        ];
    }

    /**
     * The stored value of a field as one comparable string; '' when the field is blank.
     *
     * @param list<string> $columns
     */
    private function fieldValue(Person $person, array $columns): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $value = $person->getByName($column);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }
            $value = trim((string) $value);
            $parts[] = $value === '0' ? '' : $value;
        }

        return implode('', $parts) === '' ? '' : implode("\x1F", $parts);
    }

    private function displayField(string $key, Person $person): string
    {
        return match ($key) {
            'Gender' => $person->getGenderName(),
            'BirthDate' => $this->displayBirthDate($person),
            'Address' => implode(', ', array_filter(array_map(trim(...), [
                (string) $person->getAddress1(), (string) $person->getAddress2(), (string) $person->getCity(),
                (string) $person->getState(), (string) $person->getZip(), (string) $person->getCountry(),
            ]), fn (string $part): bool => $part !== '')),
            'Classification' => (string) $person->getClassificationName(),
            'Grade' => (string) $person->getGradeName(),
            'MembershipDate', 'FriendDate', 'DateDeceased' => DateTimeUtils::formatDate($person->getByName($key)?->format('Y-m-d')),
            default => (string) $person->getByName($key),
        };
    }

    private function displayBirthDate(Person $person): string
    {
        $month = (int) $person->getBirthMonth();
        $day = (int) $person->getBirthDay();
        $year = (int) $person->getBirthYear();
        if ($month > 0 && $day > 0) {
            return $year > 0
                ? DateTimeUtils::formatDate(sprintf('%04d-%02d-%02d', $year, $month, $day))
                // 2000 is a leap year, so 29 February formats; the format has no year.
                : (new \DateTimeImmutable(sprintf('2000-%02d-%02d', $month, $day)))->format(SystemConfig::getValue('sDateFormatNoYear'));
        }

        return $year > 0 ? (string) $year : '';
    }

    /** A family role is picked whenever the winner belongs to a family and the two roles differ. */
    private function hasFamilyRolePick(Person $winner, Person $duplicate): bool
    {
        return (int) $winner->getFamId() > 0 && (int) $duplicate->getFmrId() > 0
            && (int) $winner->getFmrId() !== (int) $duplicate->getFmrId();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Person $person, ?User $user): array
    {
        $family = (int) $person->getFamId() > 0 ? $person->getFamily() : null;

        return [
            'id' => (int) $person->getId(),
            'name' => $person->getFullName(),
            'url' => $person->getViewURI(),
            'family' => $family?->getName(),
            'familyRole' => $family !== null ? $person->getFamilyRoleName() : null,
            'email' => (string) $person->getEmail(),
            'userName' => $user?->getUserName(),
            'active' => $person->isActive(),
        ];
    }

    /**
     * Reasons the merge may not run at all.
     *
     * @return list<string>
     */
    private function blockers(Person $winner, Person $duplicate, ?User $winnerUser, ?User $duplicateUser, int $actorId, ?ConnectionInterface $con): array
    {
        $blockers = [];
        if ((int) $winner->getId() === (int) $duplicate->getId()) {
            $blockers[] = gettext('Choose two different people to merge.');

            return $blockers;
        }
        if ((int) $duplicate->getId() === $actorId) {
            $blockers[] = gettext('You are signed in as the duplicate record. Merge it while signed in as another administrator, or keep your own record instead.');
        }
        // A merge can change the email that receives the Owner's password reset link.
        $actor = UserQuery::create()->findPk($actorId, $con);
        $ownerReason = OwnerService::protectedReason($winnerUser, $actor) ?? OwnerService::protectedReason($duplicateUser, $actor);
        if ($ownerReason !== null) {
            $blockers[] = $ownerReason;
        }
        // Authorship moves with the merge, so the kept login would read private notes the duplicate wrote.
        if ($winnerUser !== null && !$actor?->canReadPrivateNotes()
            && NoteQuery::create()->filterByEnteredBy((int) $duplicate->getId())->filterByPrivate(0, Criteria::NOT_EQUAL)->exists($con)
        ) {
            $blockers[] = gettext("The duplicate wrote private notes, and the kept record's login would be able to read them. Ask the Owner to merge these records.");
        }
        if ($winnerUser !== null && $duplicateUser !== null) {
            if ($duplicateUser->getIsOwner() && !$winnerUser->getIsOwner()) {
                $blockers[] = gettext("The duplicate's login is the owner of this install, and the kept record's login is not. Keep the owner's record instead.");
            }
            if ((new UserService())->isLastAdmin((int) $duplicate->getId())) {
                $blockers[] = gettext("The duplicate's login is the last administrator. Keep that record, or make the kept record's login an administrator first.");
            }
        }

        if ($duplicateUser !== null && $winnerUser === null && !$duplicateUser->canSignIn()) {
            $blockers[] = gettext("The duplicate's login cannot sign in now, and moving it would let it sign in again. Keep the duplicate's record instead.");
        }
        // The duplicate's sign-in record moves here, and its disabled flag also blocks a staff login.
        if ($winnerUser !== null && $duplicateUser === null
            && $this->portalMoves((int) $winner->getId(), false, $con)
            && PersonSigninQuery::create()->filterByPersonId((int) $duplicate->getId())->filterBySignInDisabled(true)->exists($con)
        ) {
            $blockers[] = gettext("Sign-in is disabled for the duplicate, and merging would disable the kept record's login. Enable sign-in on the duplicate first.");
        }
        if ($winnerUser !== null && empty($winner->getDateDeceased()) && !empty($duplicate->getDateDeceased())
            && (new UserService())->isLastSignInCapableAdmin((int) $winner->getId())) {
            $blockers[] = gettext("The duplicate is marked deceased, and that date would fill in on the kept record, whose login is the only administrator who can sign in.");
        }
        if ($winnerUser?->getIsOwner() && empty($winner->getDateDeceased()) && !empty($duplicate->getDateDeceased())) {
            $blockers[] = gettext("The duplicate is marked deceased, and that date would fill in on the kept record, whose login is the Owner's. Clear the date on the duplicate first.");
        }

        $familyId = (int) $duplicate->getFamId();
        if ($familyId > 0 && $familyId !== (int) $winner->getFamId()
            && PersonDeletionService::countFamilyMembers($familyId, $con) === 1
            && PledgeQuery::create()->filterByFamId($familyId)->exists($con)
        ) {
            $blockers[] = gettext("The duplicate is the only member of a family with pledges or payments. Merge the two families first, so that giving is not left on a family with no members.");
        }

        if ((new ImportantDateService())->mergeHasConflictingDates($winner, $duplicate, $con)) {
            $blockers[] = gettext('Both records have an important date of the same single-date type. Resolve the dates before merging.');
        }

        return $blockers;
    }

    /**
     * @return list<string>
     */
    private function familyWarnings(Person $winner, Person $duplicate, ?ConnectionInterface $con): array
    {
        $familyId = (int) $duplicate->getFamId();
        if ($familyId === 0 || $familyId === (int) $winner->getFamId()) {
            return [];
        }
        $family = FamilyQuery::create()->findPk($familyId, $con);
        $warnings = [sprintf(gettext('%1$s leaves the %2$s family. %3$s stays in their own family.'), $duplicate->getFullName(), (string) $family?->getName(), $winner->getFullName())];
        if (PersonQuery::create()->filterByFamId($familyId)->count($con) === 1) {
            $warnings[] = sprintf(gettext('The %s family will have no members. It is kept, not deleted.'), (string) $family?->getName());
        }

        return $warnings;
    }

    /**
     * Names of the families that have a Head of Household now and would have none after the
     * merge, given which family role the winner ends up with.
     *
     * @return list<string>
     */
    private function familiesLeftWithoutHead(Person $winner, Person $duplicate, bool $takeDuplicateRole, ?ConnectionInterface $con): array
    {
        $headRoles = array_map(intval(...), array_filter(explode(',', (string) SystemConfig::getValue('sDirRoleHead')), is_numeric(...)));
        $winnerRole = $takeDuplicateRole && $this->hasFamilyRolePick($winner, $duplicate) ? (int) $duplicate->getFmrId() : (int) $winner->getFmrId();
        $names = [];
        foreach (array_unique(array_filter([(int) $winner->getFamId(), (int) $duplicate->getFamId()])) as $familyId) {
            $members = PersonQuery::create()->filterByFamId($familyId)->find($con);
            $headsBefore = 0;
            $headsAfter = 0;
            $membersAfter = 0;
            foreach ($members as $member) {
                $isHead = in_array((int) $member->getFmrId(), $headRoles, true);
                $headsBefore += $isHead ? 1 : 0;
                if ((int) $member->getId() === (int) $duplicate->getId()) {
                    continue;
                }
                $membersAfter++;
                if ((int) $member->getId() === (int) $winner->getId()) {
                    $isHead = in_array($winnerRole, $headRoles, true);
                }
                $headsAfter += $isHead ? 1 : 0;
            }
            if ($headsBefore > 0 && $headsAfter === 0 && $membersAfter > 0) {
                $names[] = (string) FamilyQuery::create()->findPk($familyId, $con)?->getName();
            }
        }

        return $names;
    }

    /**
     * What happens to each login, in plain sentences.
     *
     * @return list<string>
     */
    private function accountOutcome(Person $winner, Person $duplicate, ?User $winnerUser, ?User $duplicateUser): array
    {
        if ($duplicateUser === null) {
            return $winnerUser === null ? [] : [sprintf(gettext('The login %s stays as it is.'), $winnerUser->getUserName())];
        }
        if ($winnerUser === null) {
            return [sprintf(gettext('The login %1$s moves to %2$s, with its password, two-factor authentication, roles and settings.'), $duplicateUser->getUserName(), $winner->getFullName())];
        }

        return [
            sprintf(gettext('The login %s stays as it is.'), $winnerUser->getUserName()),
            sprintf(gettext('The login %s is removed with the duplicate. Nothing from it moves to the kept login.'), $duplicateUser->getUserName()),
            gettext('Its password, two-factor authentication, API key, passkeys and remembered devices stop working.'),
        ];
    }

    /**
     * Counts of what moves to the winner, by kind. Kinds with nothing to move are left out.
     *
     * @return list<array{label: string, count: int}>
     */
    private function moveCounts(Person $winner, Person $duplicate, ?User $winnerUser, ?User $duplicateUser, ?ConnectionInterface $con): array
    {
        $id = (int) $duplicate->getId();
        $count = fn (ModelCriteria $query): int => $query->count($con);
        $portalMoves = $this->portalMoves((int) $winner->getId(), $winnerUser !== null && $duplicateUser !== null, $con);

        $kinds = [
            gettext('Notes') => $count(NoteQuery::create()->filterByPerId($id)),
            gettext('Important Dates') => $count(PersonImportantDateQuery::create()->filterByPersonId($id)),
            gettext('Attendance and check-ins') => $count(EventAttendQuery::create()->filterByPersonId($id)),
            gettext('Group Memberships') => $count(Person2group2roleP2g2rQuery::create()->filterByPersonId($id)),
            gettext('Volunteer assignments') => $count(VolunteerAssignmentQuery::create()->filterByPersonId($id)),
            gettext('Volunteer responses and swaps') => $count(VolunteerResponseQuery::create()->filterByPersonId($id))
                + $count(VolunteerSwapQuery::create()->filterByProposedByPersonId($id)->_or()->filterByProposedPersonId($id)),
            gettext('Volunteer qualifications, scopes and standing slots') => $count(VolunteerQualificationQuery::create()->filterByPersonId($id))
                + $count(VolunteerScopeQuery::create()->filterByPersonId($id))
                + $count(VolunteerRequirementDefaultQuery::create()->filterByPersonId($id)),
            gettext('Volunteer notifications') => $count(VolunteerNotificationQuery::create()->filterByPersonId($id)),
            gettext('Fundraiser items, purchases and paddle numbers') => $count(DonatedItemQuery::create()->filterByDonorId($id)->_or()->filterByBuyerId($id))
                + $count(MultibuyQuery::create()->filterByMbPerId($id))
                + $count(PaddleNumQuery::create()->filterByPnPerId($id)),
            gettext('Event contacts') => $count(EventQuery::create()->filterByPrimaryContactPersonId($id)->_or()->filterBySecondaryContactPersonId($id)),
            gettext('Email History') => $count(EmailLogQuery::create()->filterByPerId($id)),
            gettext('Church register entries') => $count(LifecycleRecordQuery::create()->filterByPersonId($id)->_or()->filterByPartnerPersonId($id)->_or()->filterByOfficiantPersonId($id)),
            self::personGivingLabel() => $count(PledgeQuery::create()->filterByPerId($id)),
            self::financeChangesLabel() => $count(FinanceAuditQuery::create()->filterByActorPerId($id)),
            self::receiptActionsLabel() => CanadianDonationReceiptService::actorCount($id, $con),
            gettext('Properties') => $count(RecordPropertyQuery::create()->filterByRecordId($id)->usePropertyQuery()->filterByProClass('p')->endUse()),
            gettext('Why Came') => WhyCameQuery::create()->filterByPerId((int) $winner->getId())->exists($con) ? 0 : $count(WhyCameQuery::create()->filterByPerId($id)),
            gettext('Member portal sign-in, passkeys and devices') => $portalMoves ? $count(PersonSigninQuery::create()->filterByPersonId($id))
                + $count(PersonPasskeyQuery::create()->filterByPersonId($id))
                + $count(PersonDeviceQuery::create()->filterByPersonId($id)) : 0,
            gettext('Member portal access grants') => $count(PortalGrantQuery::create()->filterByPersonId($id)),
            gettext('Login') => $duplicateUser !== null && $winnerUser === null ? 1 : 0,
            gettext('Photo') => $duplicate->getPhoto()->hasUploadedPhoto() && !$winner->getPhoto()->hasUploadedPhoto() ? 1 : 0,
        ];

        $moves = [];
        foreach ($kinds as $label => $total) {
            if ($total > 0) {
                $moves[] = ['label' => $label, 'count' => $total];
            }
        }

        return $moves;
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string}> property id => [name, winner value, duplicate value]
     */
    private function propertyConflicts(int $winnerId, int $duplicateId, ?ConnectionInterface $con): array
    {
        $conflicts = [];
        foreach ($this->personProperties($duplicateId, $con) as $propertyId => $duplicateProperty) {
            $winnerProperty = $this->personProperties($winnerId, $con)[$propertyId] ?? null;
            $duplicateValue = trim((string) $duplicateProperty->getPropertyValue());
            if ($winnerProperty === null || $duplicateValue === '' || $duplicateValue === trim((string) $winnerProperty->getPropertyValue())) {
                continue;
            }
            $conflicts[$propertyId] = [gettext($duplicateProperty->getProperty($con)->getProName()), (string) $winnerProperty->getPropertyValue(), $duplicateValue];
        }

        return $conflicts;
    }

    /**
     * @return array<int, \ChurchCRM\model\ChurchCRM\RecordProperty> property id => assignment
     */
    private function personProperties(int $personId, ?ConnectionInterface $con): array
    {
        $properties = [];
        foreach (RecordPropertyQuery::create()->filterByRecordId($personId)->usePropertyQuery()->filterByProClass('p')->endUse()->find($con) as $assignment) {
            $properties[(int) $assignment->getPropertyId()] = $assignment;
        }

        return $properties;
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string}> group id => [group name, winner role, duplicate role]
     */
    private function groupRoleConflicts(int $winnerId, int $duplicateId, ?ConnectionInterface $con): array
    {
        $conflicts = [];
        foreach (Person2group2roleP2g2rQuery::create()->filterByPersonId($duplicateId)->find($con) as $membership) {
            $winnerMembership = Person2group2roleP2g2rQuery::create()->filterByPersonId($winnerId)->filterByGroupId($membership->getGroupId())->findOne($con);
            if ($winnerMembership === null || (int) $winnerMembership->getRoleId() === (int) $membership->getRoleId()) {
                continue;
            }
            $group = GroupQuery::create()->findPk($membership->getGroupId(), $con);
            $roleName = fn (int $roleId): string => (string) ListOptionQuery::create()
                ->filterById((int) $group?->getRoleListId())->filterByOptionId($roleId)->findOne($con)?->getOptionName();
            $conflicts[(int) $membership->getGroupId()] = [(string) $group?->getName(), $roleName((int) $winnerMembership->getRoleId()), $roleName((int) $membership->getRoleId())];
        }

        return $conflicts;
    }

    /**
     * @param list<string> $taken conflict keys the duplicate's value wins
     */
    private function mergeProfile(Person $winner, Person $duplicate, array $taken, bool $takeFamilyRole, int $actorId, ConnectionInterface $con): void
    {
        $copied = [];
        foreach ($this->personFields() as $key => [, $columns]) {
            $duplicateValue = $this->fieldValue($duplicate, $columns);
            if ($duplicateValue === '') {
                continue;
            }
            if ($this->fieldValue($winner, $columns) !== '' && !in_array('person:' . $key, $taken, true)) {
                continue;
            }
            foreach ($key === 'Address' ? [...$columns, ...self::ADDRESS_GEOCODE_COLUMNS] : $columns as $column) {
                $winner->setByName($column, $duplicate->getByName($column));
            }
            $copied[] = $key;
        }
        if ($takeFamilyRole && $this->hasFamilyRolePick($winner, $duplicate)) {
            $winner->setFmrId((int) $duplicate->getFmrId());
        }
        // The most private directory choice wins: a detail either record hid stays hidden, and
        // either record being left out of the directories leaves the kept one out. Staff can list
        // someone again in one step; a detail or a name published by mistake cannot be taken back.
        foreach (['DirectoryOptOut', ...array_values(DirectoryListingService::PERSON_FIELDS)] as $column) {
            if ((bool) $duplicate->getByName($column)) {
                $winner->setByName($column, true);
            }
        }
        // A home phone or address taken over from the duplicate that was its family's, hidden by that
        // family's head, becomes the winner's own: it stays hidden as one.
        $duplicateFamily = DirectoryListingService::storedFamilyRow((int) $duplicate->getFamId(), $con);
        $copies = $duplicateFamily === null ? [] : DirectoryListingService::hiddenFamilyCopies(DirectoryListingService::contactRow($duplicate), $duplicateFamily);
        if (in_array('HomePhone', $copied, true) && ($copies['homePhone'] ?? false)) {
            $winner->setDirectoryHideHomePhone(true);
        }
        if (in_array('Address', $copied, true) && ($copies['address'] ?? false)) {
            $winner->setDirectoryHideAddress(true);
        }
        $winner->setDateLastEdited(new \DateTimeImmutable())->setEditedBy($actorId);
        $winner->saveWithoutUpdateNote($con);

        $customTaken = [];
        foreach ($taken as $key) {
            if (str_starts_with($key, 'custom:')) {
                $customTaken[] = substr($key, 7);
            }
        }
        (new CustomFieldService())->mergePersonValues((int) $winner->getId(), (int) $duplicate->getId(), $customTaken);

        if (!WhyCameQuery::create()->filterByPerId((int) $winner->getId())->exists($con)) {
            WhyCameQuery::create()->filterByPerId((int) $duplicate->getId())->update(['PerId' => (int) $winner->getId()], $con);
        }
    }

    /**
     * @param list<string> $taken
     */
    private function moveGroups(int $winnerId, int $duplicateId, array $taken, ConnectionInterface $con): void
    {
        $customFields = new CustomFieldService();
        foreach (Person2group2roleP2g2rQuery::create()->filterByPersonId($duplicateId)->find($con) as $membership) {
            $groupId = (int) $membership->getGroupId();
            $winnerMembership = Person2group2roleP2g2rQuery::create()->filterByPersonId($winnerId)->filterByGroupId($groupId);
            if ((clone $winnerMembership)->exists($con)) {
                if (in_array('group:' . $groupId, $taken, true)) {
                    $winnerMembership->update(['RoleId' => (int) $membership->getRoleId()], $con);
                }
                Person2group2roleP2g2rQuery::create()->filterByPersonId($duplicateId)->filterByGroupId($groupId)->delete($con);
            } else {
                Person2group2roleP2g2rQuery::create()->filterByPersonId($duplicateId)->filterByGroupId($groupId)->update(['PersonId' => $winnerId], $con);
            }
            if (GroupQuery::create()->findPk($groupId, $con)?->getHasSpecialProps()) {
                $prefix = 'groupprop:' . $groupId . ':';
                $columns = array_map(
                    fn (string $key): string => substr($key, strlen($prefix)),
                    array_values(array_filter($taken, fn (string $key): bool => str_starts_with($key, $prefix))),
                );
                $customFields->moveGroupPropertyValues($groupId, $duplicateId, $winnerId, $columns);
            }
        }
        $customFields->replacePersonReferences($duplicateId, $winnerId);
    }

    /**
     * @param list<string> $taken
     */
    private function moveProperties(int $winnerId, int $duplicateId, array $taken, ConnectionInterface $con): void
    {
        $winnerProperties = $this->personProperties($winnerId, $con);
        foreach ($this->personProperties($duplicateId, $con) as $propertyId => $assignment) {
            $duplicateAssignment = RecordPropertyQuery::create()->filterByRecordId($duplicateId)->filterByPropertyId($propertyId);
            if (!isset($winnerProperties[$propertyId])) {
                $duplicateAssignment->update(['RecordId' => $winnerId], $con);
                continue;
            }
            if (in_array('property:' . $propertyId, $taken, true)) {
                RecordPropertyQuery::create()->filterByRecordId($winnerId)->filterByPropertyId($propertyId)
                    ->update(['PropertyValue' => $assignment->getPropertyValue()], $con);
            }
            $duplicateAssignment->delete($con);
        }
    }

    /**
     * Notes, attendance, events, email, fundraiser activity and family email moves.
     */
    private function moveHistory(int $winnerId, int $duplicateId, ConnectionInterface $con): void
    {
        NoteQuery::create()->filterByPerId($duplicateId)->update(['PerId' => $winnerId], $con);
        PersonImportantDateQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
        FamilyEmailMoveQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        // One attendance row per event and person: the earliest check-in and the latest check-out survive.
        foreach (EventAttendQuery::create()->filterByPersonId($duplicateId)->find($con) as $duplicateRow) {
            $winnerRow = EventAttendQuery::create()->filterByEventId($duplicateRow->getEventId())->filterByPersonId($winnerId)->findOne($con);
            if ($winnerRow === null) {
                continue;
            }
            $checkin = $duplicateRow->getCheckinDate();
            if ($checkin !== null && ($winnerRow->getCheckinDate() === null || $checkin < $winnerRow->getCheckinDate())) {
                $winnerRow->setCheckinDate($checkin)->setCheckinId($duplicateRow->getCheckinId());
            }
            $checkout = $duplicateRow->getCheckoutDate();
            if ($checkout !== null && ($winnerRow->getCheckoutDate() === null || $checkout > $winnerRow->getCheckoutDate())) {
                $winnerRow->setCheckoutDate($checkout)->setCheckoutId($duplicateRow->getCheckoutId());
            }
            $winnerRow->save($con);
            EventAttendQuery::create()->filterByAttendId($duplicateRow->getAttendId())->delete($con);
        }
        EventAttendQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        EventQuery::create()->filterByPrimaryContactPersonId($duplicateId)->update(['PrimaryContactPersonId' => $winnerId], $con);
        EventQuery::create()->filterBySecondaryContactPersonId($duplicateId)->update(['SecondaryContactPersonId' => $winnerId], $con);
        EmailLogQuery::create()->filterByPerId($duplicateId)->update(['PerId' => $winnerId], $con);
        DonatedItemQuery::create()->filterByDonorId($duplicateId)->update(['DonorId' => $winnerId], $con);
        DonatedItemQuery::create()->filterByBuyerId($duplicateId)->update(['BuyerId' => $winnerId], $con);
        MultibuyQuery::create()->filterByMbPerId($duplicateId)->update(['MbPerId' => $winnerId], $con);
        PaddleNumQuery::create()->filterByPnPerId($duplicateId)->update(['PnPerId' => $winnerId], $con);

        LifecycleRecordQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
        LifecycleRecordQuery::create()->filterByPartnerPersonId($duplicateId)->update(['PartnerPersonId' => $winnerId], $con);
        LifecycleRecordQuery::create()->filterByOfficiantPersonId($duplicateId)->update(['OfficiantPersonId' => $winnerId], $con);
        LifecycleRecordQuery::create()->filterByPersonId($winnerId)->filterByPartnerPersonId($winnerId)->update(['PartnerPersonId' => null], $con);
    }

    private function moveVolunteering(int $winnerId, int $duplicateId, ConnectionInterface $con): void
    {
        // Where both hold the same qualification, scope or standing slot, the winner's row survives.
        foreach (VolunteerQualificationQuery::create()->filterByPersonId($duplicateId)->find($con) as $row) {
            if (VolunteerQualificationQuery::create()->filterByPersonId($winnerId)->filterByPositionId($row->getPositionId())->exists($con)) {
                VolunteerQualificationQuery::create()->filterById($row->getId())->delete($con);
            }
        }
        VolunteerQualificationQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        foreach (VolunteerScopeQuery::create()->filterByPersonId($duplicateId)->find($con) as $row) {
            if (VolunteerScopeQuery::create()->filterByPersonId($winnerId)->filterByScopeType($row->getScopeType())->filterByScopeId($row->getScopeId())->exists($con)) {
                VolunteerScopeQuery::create()->filterById($row->getId())->delete($con);
            }
        }
        VolunteerScopeQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        foreach (VolunteerRequirementDefaultQuery::create()->filterByPersonId($duplicateId)->find($con) as $row) {
            if (VolunteerRequirementDefaultQuery::create()->filterByPersonId($winnerId)->filterByRequirementId($row->getRequirementId())->exists($con)) {
                VolunteerRequirementDefaultQuery::create()->filterById($row->getId())->delete($con);
            }
        }
        VolunteerRequirementDefaultQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        // One assignment per occurrence, position and person. When both hold the same slot the
        // winner's assignment survives and takes the duplicate's responses, swaps and sent
        // notifications, so that history stays attached and readable.
        foreach (VolunteerAssignmentQuery::create()->filterByPersonId($duplicateId)->find($con) as $assignment) {
            $kept = VolunteerAssignmentQuery::create()->filterByPersonId($winnerId)
                ->filterByOccurrenceId($assignment->getOccurrenceId())->filterByPositionId($assignment->getPositionId())->findOne($con);
            if ($kept === null) {
                continue;
            }
            $from = (int) $assignment->getId();
            $to = (int) $kept->getId();
            VolunteerResponseQuery::create()->filterByAssignmentId($from)->update(['AssignmentId' => $to], $con);
            VolunteerSwapQuery::create()->filterByAssignmentId($from)->update(['AssignmentId' => $to], $con);
            VolunteerNotificationQuery::create()->filterByAssignmentId($from)->filterByStatus('pending')->delete($con);
            VolunteerNotificationQuery::create()->filterByAssignmentId($from)->update(['AssignmentId' => $to], $con);
            VolunteerAssignmentQuery::create()->filterByReplacesAssignmentId($from)->filterById($to, Criteria::NOT_EQUAL)->update(['ReplacesAssignmentId' => $to], $con);
            VolunteerAssignmentQuery::create()->filterById($to)->filterByReplacesAssignmentId($from)->update(['ReplacesAssignmentId' => null], $con);
            VolunteerAssignmentQuery::create()->filterById($from)->delete($con);
        }
        VolunteerAssignmentQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        VolunteerResponseQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
        VolunteerSwapQuery::create()->filterByProposedByPersonId($duplicateId)->update(['ProposedByPersonId' => $winnerId], $con);
        VolunteerSwapQuery::create()->filterByProposedPersonId($duplicateId)->update(['ProposedPersonId' => $winnerId], $con);
        VolunteerNotificationQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
    }

    /**
     * The login is keyed by the person id. When only the duplicate has one it is re-keyed to the
     * winner, with everything keyed by it; when both have one, the duplicate's is removed with
     * the duplicate record (Person::preDelete) and nothing transfers.
     */
    private function moveAccount(int $winnerId, int $duplicateId, ?User $winnerUser, ?User $duplicateUser, ConnectionInterface $con): void
    {
        TokenQuery::create()->filterByType(Token::TYPE_PASSWORD)->filterByReferenceId($duplicateId)->delete($con);
        if ($duplicateUser === null) {
            return;
        }

        if ($winnerUser === null) {
            // Rows keyed by the login's id hold foreign keys without ON UPDATE, so they are set
            // aside while the login row is re-keyed and written back under the winner's id. The
            // reads lock the rows so a concurrent User Editor commit is not overwritten.
            UserQuery::create()->filterByPersonId($duplicateId)->lockForUpdate()->findOne($con);
            $settings = UserSettingQuery::create()->filterByUserId($duplicateId)->lockForUpdate()->find($con);
            $roles = UserRoleQuery::create()->filterByUserId($duplicateId)->lockForUpdate()->find($con);
            $configs = UserConfigQuery::create()->filterByPeronId($duplicateId)->lockForUpdate()->find($con);
            $presets = ReportPresetQuery::create()->filterByUserId($duplicateId)->lockForUpdate()->find($con);
            $passkeys = UserPasskeyQuery::create()->filterByUserId($duplicateId)->orderById()->lockForUpdate()->find($con);
            $settingCopies = array_map(fn ($setting) => $setting->copy(), iterator_to_array($settings));
            $roleCopies = array_map(fn ($role) => $role->copy(), iterator_to_array($roles));
            $configCopies = array_map(fn ($config) => $config->copy(), iterator_to_array($configs));
            $presetCopies = array_map(fn ($preset) => $preset->copy(), iterator_to_array($presets));
            $passkeyCopies = array_map(fn ($passkey) => $passkey->copy(), iterator_to_array($passkeys));
            UserSettingQuery::create()->filterByUserId($duplicateId)->delete($con);
            UserRoleQuery::create()->filterByUserId($duplicateId)->delete($con);
            UserConfigQuery::create()->filterByPeronId($duplicateId)->delete($con);
            ReportPresetQuery::create()->filterByUserId($duplicateId)->delete($con);
            UserPasskeyQuery::create()->filterByUserId($duplicateId)->delete($con);

            UserQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
            foreach ($settingCopies as $setting) {
                $setting->setUserId($winnerId)->save($con);
            }
            foreach ($roleCopies as $role) {
                $role->setUserId($winnerId)->save($con);
            }
            foreach ($configCopies as $config) {
                $config->setPeronId($winnerId)->save($con);
            }
            foreach ($presetCopies as $preset) {
                $preset->setUserId($winnerId)->save($con);
            }
            // A kept person whose sign-in is already disabled must not inherit
            // these keys: turning sign-in back on would revive them.
            $turnedOff = Propel::disableInstancePooling();
            try {
                $winnerState = PersonSigninQuery::create()->filterByPersonId($winnerId)->lockForUpdate()->findOne($con);
                $winnerSignInDisabled = $winnerState !== null && $winnerState->getSignInDisabled();
            } finally {
                if ($turnedOff) {
                    Propel::enableInstancePooling();
                }
            }
            if (!$winnerSignInDisabled) {
                foreach ($passkeyCopies as $passkey) {
                    $passkey->setUserId($winnerId)->save($con);
                }
            }
        } else {
            UserConfigQuery::create()->filterByPeronId($duplicateId)->delete($con);
        }

        EmailLogQuery::create()->filterByUsrId($duplicateId)->update(['UsrId' => $winnerId], $con);
        PersonSigninQuery::create()->filterByDisabledByUserId($duplicateId)->update(['DisabledByUserId' => $winnerId], $con);
        PortalGrantQuery::create()->filterByGrantedByUserId($duplicateId)->update(['GrantedByUserId' => $winnerId], $con);
        UserRoleQuery::create()->filterByAssignedByUserId($duplicateId)->update(['AssignedByUserId' => $winnerId], $con);
        UserRoleQuery::create()->filterByApprovedByUserId($duplicateId)->update(['ApprovedByUserId' => $winnerId], $con);
    }

    /**
     * The duplicate's member-portal sign-in, passkeys and devices move only when the winner
     * has none of their own and the duplicate's login is not being removed. Two credential
     * sets are never combined; otherwise they are removed with the duplicate.
     */
    private function portalMoves(int $winnerId, bool $bothHaveLogins, ?ConnectionInterface $con): bool
    {
        return !$bothHaveLogins
            && !PersonSigninQuery::create()->filterByPersonId($winnerId)->exists($con)
            && !PersonPasskeyQuery::create()->filterByPersonId($winnerId)->exists($con)
            && !PersonDeviceQuery::create()->filterByPersonId($winnerId)->exists($con);
    }

    private function movePortal(int $winnerId, int $duplicateId, bool $bothHaveLogins, ConnectionInterface $con): void
    {
        if ($this->portalMoves($winnerId, $bothHaveLogins, $con)) {
            PersonSigninQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
            PersonPasskeyQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
            PersonDeviceQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
        }
        PersonSigninRequestQuery::create()->filterByPersonId($duplicateId)->delete($con);
        PersonEmailChangeQuery::create()->filterByPersonId($duplicateId)->delete($con);

        foreach (PortalGrantQuery::create()->filterByPersonId($duplicateId)->find($con) as $grant) {
            if (PortalGrantQuery::create()->filterByPersonId($winnerId)->filterByCapability($grant->getCapability())
                ->filterByScopeType($grant->getScopeType())->filterByScopeId($grant->getScopeId())->exists($con)) {
                PortalGrantQuery::create()->filterById($grant->getId())->delete($con);
            }
        }
        PortalGrantQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);

        // Sign-in audit and Login as Person history cascade with the person row, so they are
        // kept on the winner; a session still open on the duplicate ends here.
        LoginAsPersonSessionQuery::create()->filterByPersonId($duplicateId)->filterByEnded(null, Criteria::ISNULL)
            ->update(['Ended' => new \DateTimeImmutable(), 'EndReason' => LoginAsPersonEndReason::ENDED->value], $con);
        LoginAsPersonSessionQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
        PortalSigninAuditQuery::create()->filterByPersonId($duplicateId)->update(['PersonId' => $winnerId], $con);
    }

    /**
     * Who entered, edited, granted or checked in a record: the same human, so the winner.
     */
    private function repointActors(int $winnerId, int $duplicateId, ConnectionInterface $con): void
    {
        $actorColumns = [
            [PersonImportantDateQuery::class, ['EnteredBy', 'EditedBy']],
            [FamilyImportantDateQuery::class, ['EnteredBy', 'EditedBy']],
            [PersonQuery::class, ['EnteredBy', 'EditedBy']],
            [FamilyQuery::class, ['EnteredBy', 'EditedBy']],
            [NoteQuery::class, ['EnteredBy', 'EditedBy']],
            [LifecycleRecordQuery::class, ['EnteredBy', 'EditedBy']],
            [PledgeQuery::class, ['EditedBy']],
            [DepositQuery::class, ['Enteredby']],
            [DonatedItemQuery::class, ['Enteredby']],
            [FundRaiserQuery::class, ['EnteredBy']],
            [ExpenseQuery::class, ['EnteredBy']],
            [EventAttendQuery::class, ['CheckinId', 'CheckoutId']],
            [VolunteerMinistryQuery::class, ['CreatedByPersonId']],
            [VolunteerQualificationQuery::class, ['GrantedByPersonId']],
            [VolunteerScopeQuery::class, ['GrantedByPersonId']],
            [VolunteerRequirementDefaultQuery::class, ['SetByPersonId']],
            [VolunteerAssignmentQuery::class, ['AssignedByPersonId']],
            [VolunteerSwapQuery::class, ['DecidedByPersonId']],
        ];
        foreach ($actorColumns as [$queryClass, $columns]) {
            foreach ($columns as $column) {
                $queryClass::create()->filterBy($column, $duplicateId)->update([$column => $winnerId], $con);
            }
        }
    }

    /**
     * The preview's count of finance history the duplicate recorded. It stays out of the
     * merge note, which anyone who can read the person's timeline sees without the Finance role.
     */
    private static function financeChangesLabel(): string
    {
        return gettext('Finance changes recorded by the duplicate');
    }

    /** The preview's count of pledges and payments credited to the duplicate person. */
    private static function personGivingLabel(): string
    {
        return gettext('Pledges and payments credited to this person');
    }

    /**
     * Underlying row ids and attribution behind the person-credited giving count, so
     * adding, removing or re-crediting a gift between preview and confirmation invalidates the plan.
     *
     * @return list<array{0: int, 1: ?int, 2: ?int, 3: string, 4: string}>
     */
    private function personGivingFingerprint(int $personId, ?ConnectionInterface $con): array
    {
        $rows = [];
        foreach (PledgeQuery::create()->filterByPerId($personId)->orderById()->find($con) as $row) {
            $rows[] = [
                (int) $row->getId(),
                $row->getFamId() === null ? null : (int) $row->getFamId(),
                $row->getPerId() === null ? null : (int) $row->getPerId(),
                (string) $row->getGroupKey(),
                (string) $row->getPledgeOrPayment(),
            ];
        }

        return $rows;
    }

    /** The preview's count of receipt register actions by the duplicate. Like finance history, it stays out of the merge note. */
    private static function receiptActionsLabel(): string
    {
        return gettext('Canadian receipt actions by the duplicate');
    }

    /**
     * @param list<array{label: string, count: int}> $moves
     */
    private function writeAuditNote(int $winnerId, Person $duplicate, array $moves, ?string $duplicateUserName, bool $loginRemoved, int $actorId, ConnectionInterface $con): void
    {
        $givingCount = null;
        foreach ($moves as $move) {
            if ($move['label'] === self::personGivingLabel()) {
                $givingCount = $move['count'];
            }
        }
        $moves = array_filter($moves, static fn (array $move): bool => !in_array($move['label'], [self::financeChangesLabel(), self::receiptActionsLabel(), self::personGivingLabel()], true));
        $actor = PersonQuery::create()->findPk($actorId, $con);
        $lines = [sprintf(
            gettext('%1$s merged the duplicate record %2$s (#%3$d) into this person.'),
            $actor?->getFullName() ?? (string) $actorId,
            $duplicate->getFullName(),
            (int) $duplicate->getId()
        )];
        if ($moves === []) {
            $lines[] = gettext('Nothing else moved.');
        }
        foreach ($moves as $move) {
            $lines[] = sprintf('%s: %d', $move['label'], $move['count']);
        }
        if ($loginRemoved && $duplicateUserName !== null) {
            $lines[] = sprintf(gettext("The duplicate's login %s was removed."), $duplicateUserName);
        }

        $note = new Note();
        $note->setPerId($winnerId);
        $note->setType(self::NOTE_TYPE);
        $note->setPrivate(0);
        $note->setText(implode('<br>', array_map(InputUtils::escapeHTML(...), $lines)));
        $note->setEntered($actorId);
        $note->save($con);

        if ($givingCount !== null && $givingCount > 0) {
            $private = new Note();
            $private->setPerId($winnerId);
            $private->setType(self::NOTE_TYPE);
            $private->setPrivate($actorId);
            $private->setText(InputUtils::escapeHTML(sprintf('%s: %d', self::personGivingLabel(), $givingCount)));
            $private->setEntered($actorId);
            $private->save($con);
        }
    }
}
