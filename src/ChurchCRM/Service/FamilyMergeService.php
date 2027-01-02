<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\Scope;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Exceptions\FamilyMergeBlockedException;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\FamilyEmailMoveQuery;
use ChurchCRM\model\ChurchCRM\FamilyImportantDateQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FamilyRelationshipQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\PortalGrant;
use ChurchCRM\model\ChurchCRM\PortalGrantQuery;
use ChurchCRM\Portal\Permissions\PortalCapabilityRegistry;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Merges two family records that are the same household into one surviving family.
 *
 * The duplicate family's members move into the winner and everything keyed to the duplicate
 * family (pledges and payments, notes, properties, custom fields, important dates, email history, the family
 * email move log) re-points to the winner inside one transaction. The duplicate family is then
 * removed only when nothing points at it any more; otherwise the merge rolls back and both
 * families are untouched. The merge is one-way; a note on the winner records who merged which
 * family and what moved. A family detail either family hid from the directories stays hidden.
 *
 * The member people themselves are never merged: two records of the same human stay two
 * records in the winner, for the person merge to combine.
 */
final class FamilyMergeService
{
    public const string NOTE_TYPE = 'merge';
    public const string TAKE_DUPLICATE = 'duplicate';

    /** Geocoding follows the address it was computed from. */
    private const array ADDRESS_GEOCODE_COLUMNS = ['Latitude', 'Longitude', 'GeocodeTriedAt'];

    /**
     * What the merge would do, for the confirmation screen.
     *
     * Conflicts are values both families hold differently; each has a pick key, and the
     * winner's value is kept unless the pick key is sent as TAKE_DUPLICATE. Fills are values
     * only the duplicate holds; the winner takes them. `members` lists the duplicate family's
     * members, who all move. `samePeople` lists members of the two families who look like the
     * same person; they stay separate records.
     *
     * @return array{
     *     winner: array<string, mixed>,
     *     duplicate: array<string, mixed>,
     *     blockers: list<string>,
     *     conflicts: list<array{key: string, label: string, winner: string, duplicate: string}>,
     *     fills: list<array{label: string, value: string}>,
     *     members: list<array{id: int, name: string, role: string, url: string, deceased: bool}>,
     *     samePeople: list<array{winner: array{id: int, name: string, deceased: bool}, duplicate: array{id: int, name: string, deceased: bool}}>,
     *     moves: list<array{label: string, count: int}>,
     *     warnings: list<string>,
     *     planHash: string
     * }
     */
    public function preview(Family $winner, Family $duplicate, ?ConnectionInterface $con = null): array
    {
        $winnerId = (int) $winner->getId();
        $duplicateId = (int) $duplicate->getId();

        $conflicts = [];
        $fills = [];
        foreach ($this->familyFields() as $key => [$label, $columns]) {
            $winnerValue = $this->fieldValue($winner, $columns);
            $duplicateValue = $this->fieldValue($duplicate, $columns);
            if ($duplicateValue === '' || $duplicateValue === $winnerValue) {
                continue;
            }
            if ($winnerValue === '') {
                $fills[] = ['label' => $label, 'value' => $this->displayField($key, $duplicate)];
            } else {
                $conflicts[] = ['key' => 'family:' . $key, 'label' => $label, 'winner' => $this->displayField($key, $winner), 'duplicate' => $this->displayField($key, $duplicate)];
            }
        }

        $customFields = new CustomFieldService();
        $custom = $customFields->compareFamilyValues($winnerId, $duplicateId, $con);
        foreach ($custom['conflicts'] as $field) {
            $conflicts[] = ['key' => 'custom:' . $field['id'], 'label' => $field['name'], 'winner' => $field['winner'], 'duplicate' => $field['duplicate']];
        }
        foreach ($custom['fills'] as $field) {
            $fills[] = ['label' => $field['name'], 'value' => $field['value']];
        }

        foreach ($this->propertyConflicts($winnerId, $duplicateId, $con) as $propertyId => [$name, $winnerValue, $duplicateValue]) {
            $conflicts[] = ['key' => 'property:' . $propertyId, 'label' => sprintf(gettext('Property: %s'), $name), 'winner' => $winnerValue, 'duplicate' => $duplicateValue];
        }
        $photo = $this->photoConflict($winner, $duplicate);
        if ($photo !== null) {
            $conflicts[] = $photo;
        }
        $portalGrants = $this->portalGrantConflicts($duplicateId, $con);
        foreach ($portalGrants as $grant) {
            $conflicts[] = $grant;
        }

        $winnerMembers = $this->members($winnerId, $con);
        $duplicateMembers = $this->members($duplicateId, $con);
        $warnings = $this->warnings($winner, $duplicate, $winnerMembers, $duplicateMembers);
        if ($photo !== null) {
            $warnings[] = gettext('Both families have a photo. The photo you do not keep is removed.');
        }
        if ($portalGrants !== []) {
            $warnings[] = gettext('A portal permission that names the duplicate family stops working unless you move it. Moving it covers the kept family, including people and records that were only in the kept family.');
        }

        $plan = [
            'winner' => $this->summary($winner, count($winnerMembers)),
            'duplicate' => $this->summary($duplicate, count($duplicateMembers)),
            'blockers' => $this->blockers($winner, $duplicate, $con),
            'conflicts' => $conflicts,
            'fills' => $fills,
            'members' => array_map(fn (Person $member): array => [
                'id' => (int) $member->getId(),
                'name' => $member->getFullName(),
                'role' => $member->getFamilyRoleName(),
                'url' => $member->getViewURI(),
                'deceased' => $member->isDeceased(),
            ], $duplicateMembers),
            'samePeople' => $this->samePeople($winnerMembers, $duplicateMembers),
            'moves' => $this->moveCounts($winner, $duplicate, $duplicateMembers, $con),
            'warnings' => $warnings,
        ];
        $plan['planHash'] = self::hashPlan($plan, [
            'custom' => [$customFields->getFamilyValues($winnerId, $con), $customFields->getFamilyValues($duplicateId, $con)],
            'paymentIds' => [
                [trim((string) $winner->getScanCheck()), trim((string) $winner->getScanCredit())],
                [trim((string) $duplicate->getScanCheck()), trim((string) $duplicate->getScanCredit())],
            ],
            'canadianReceipts' => array_map(intval(...), CanadianDonationReceiptQuery::create()->filterByFamId($duplicateId)->orderById()->select(['Id'])->find($con)->toArray()),
        ]);

        return $plan;
    }

    /**
     * Fingerprint of everything the confirmation shows about the outcome: values, fills, the
     * member list, counts and warnings, the stored custom field values, and the raw scanned
     * check and card values behind the masked preview. A merge runs only against the same plan.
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
            array_column($plan['members'], 'id'),
            $plan['samePeople'],
            $plan['moves'],
            $plan['warnings'],
            $stored,
        ]));
    }

    /**
     * Merges the duplicate family into the winner and removes the duplicate family.
     *
     * @param array<string, string> $picks conflict key => TAKE_DUPLICATE for each conflict the duplicate's value wins
     * @param string $planHash the `planHash` of the preview the administrator confirmed
     *
     * @return list<array{label: string, count: int}> what moved, by kind
     */
    public function merge(int $winnerId, int $duplicateId, array $picks, string $planHash, int $actorId): array
    {
        if ($winnerId === $duplicateId) {
            throw new FamilyMergeBlockedException(gettext('Choose two different families to merge.'));
        }

        $con = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $changed = gettext('The two families changed since the confirmation was shown. Review the merge again.');
        $pooling = Propel::isInstancePoolingEnabled();
        Propel::disableInstancePooling();
        $photoStaged = false;
        $duplicatePhoto = null;
        $duplicateHasPhoto = false;
        $moves = [];
        $con->beginTransaction();
        try {
            // Family rows first, then their members: the order note writers and deletion use.
            $familyIds = [$winnerId, $duplicateId];
            sort($familyIds);
            foreach ($familyIds as $familyId) {
                PersonDeletionService::lockFamily($familyId, $con);
            }
            PersonDeletionService::lockPeople(
                [...array_map(intval(...), PersonQuery::create()->filterByFamId($familyIds, Criteria::IN)->select(['Id'])->find($con)->toArray()), $actorId],
                $con,
            );
            $customFields = new CustomFieldService();
            foreach ($familyIds as $familyId) {
                $customFields->lockFamilyValues($familyId, $con);
            }

            $winner = FamilyQuery::create()->findPk($winnerId, $con);
            $duplicate = FamilyQuery::create()->findPk($duplicateId, $con);
            if ($winner === null || $duplicate === null) {
                throw new FamilyMergeBlockedException(gettext('One of the two families no longer exists.'));
            }

            $plan = $this->preview($winner, $duplicate, $con);
            if ($plan['blockers'] !== []) {
                throw new FamilyMergeBlockedException(implode(' ', $plan['blockers']));
            }
            if (!hash_equals($plan['planHash'], $planHash)) {
                throw new FamilyMergeBlockedException($changed);
            }
            $conflictKeys = array_column($plan['conflicts'], 'key');
            $taken = [];
            foreach ($picks as $key => $choice) {
                if ($choice !== self::TAKE_DUPLICATE) {
                    continue;
                }
                if (!in_array($key, $conflictKeys, true)) {
                    throw new FamilyMergeBlockedException($changed);
                }
                $taken[] = (string) $key;
            }
            $duplicatePhoto = $duplicate->getPhoto();
            $winnerHasPhoto = $winner->getPhoto()?->hasUploadedPhoto() === true;
            $duplicateHasPhoto = $duplicatePhoto?->hasUploadedPhoto() === true;

            $this->mergeProfile($winner, $duplicate, $taken, $actorId, $con);
            $this->moveProperties($winnerId, $duplicateId, $taken, $con);
            $this->moveMembers($winner, $duplicateId, $actorId, $con);
            $movedReceiptSerials = $this->moveHistory($winnerId, $duplicateId, $actorId, $con);
            $this->moveRelationships($winnerId, $duplicateId, $con);
            $this->applyPortalGrants($winnerId, $duplicateId, $plan, $taken, $con);

            $this->writeAuditNote($winner, $duplicate, $plan, $taken, $movedReceiptSerials, $actorId, $con);

            $this->assertNothingPointsAt($duplicateId, $con);
            FamilyCustomQuery::create()->filterByFamId($duplicateId)->delete($con);
            $duplicate->reload(false, $con);
            // FAMILY_DELETED fires from Family::postDelete(), as for any other family removal.
            $duplicate->delete($con);

            // Copy before commit. A failed copy rolls the merge back and leaves both photos in place.
            $takePhoto = in_array('family:Photo', $taken, true);
            if ($duplicatePhoto !== null && $duplicateHasPhoto && (!$winnerHasPhoto || $takePhoto)) {
                if (!$duplicatePhoto->stageCopyOnto($winnerId)) {
                    throw new FamilyMergeBlockedException(gettext('The family photo could not be copied. Nothing was changed.'));
                }
                $photoStaged = true;
            }

            $moves = $plan['moves'];
            $con->commit();
        } catch (\Throwable $e) {
            if ($photoStaged && $duplicatePhoto !== null) {
                $duplicatePhoto->restoreStagedCopy();
            }
            $con->rollBack();
            throw $e;
        } finally {
            if ($pooling) {
                Propel::enableInstancePooling();
            }
        }

        if ($duplicateHasPhoto && $duplicatePhoto !== null) {
            $source = $duplicatePhoto->getPhotoURI();
            $duplicatePhoto->delete();
            if ($source !== null && is_file($source)) {
                LoggerUtils::getAppLogger()->error('Merged family photo could not be removed; the file remains', ['path' => $source, 'winnerId' => $winnerId, 'duplicateId' => $duplicateId]);
            }
        }
        if ($photoStaged && $duplicatePhoto !== null) {
            $duplicatePhoto->discardStagedBackup();
        }
        LoggerUtils::getAppLogger()->info('Family records merged', ['winnerId' => $winnerId, 'duplicateId' => $duplicateId, 'actorId' => $actorId]);

        return $moves;
    }

    /**
     * Family fields a merge compares. Each key covers the columns that change together.
     *
     * Active status and the self-registration review flag are not compared: the winner keeps
     * its own.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function familyFields(): array
    {
        return [
            'Name' => [gettext('Family Name'), ['Name']],
            'Address' => [gettext('Address'), ['Address1', 'Address2', 'City', 'State', 'Zip', 'Country']],
            'SecondAddress' => [gettext('Second Address'), ['SecondAddress1', 'SecondAddress2', 'SecondCity', 'SecondState', 'SecondZip', 'SecondCountry', 'SecondIsMailing']],
            'HomePhone' => [gettext('Home Phone'), ['HomePhone']],
            'WeddingDate' => [gettext('Wedding Date'), ['Weddingdate']],
            'Envelope' => [gettext('Envelope'), ['Envelope']],
            'SendNewsletter' => [gettext('Send Newsletter'), ['SendNewsletter']],
            'ScanCheck' => [gettext('Scanned check'), ['ScanCheck']],
            'ScanCredit' => [gettext('Scanned card'), ['ScanCredit']],
            'ExternalId' => [gettext('External Family ID'), ['ExternalId']],
        ];
    }

    /**
     * The stored value of a field as one comparable string; '' when the field is blank.
     *
     * @param list<string> $columns
     */
    private function fieldValue(Family $family, array $columns): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $value = $family->getByName($column);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '';
            }
            $value = trim((string) $value);
            if ($column === 'SendNewsletter') {
                $parts[] = strtoupper($value) === 'TRUE' ? 'TRUE' : 'FALSE';
                continue;
            }
            // 0 is a blank envelope; any other 0, such as an External Family ID, is a value. Newsletter FALSE is a stored choice, handled above.
            $parts[] = $column === 'Envelope' && $value === '0' ? '' : $value;
        }

        return implode('', $parts) === '' ? '' : implode("\x1F", $parts);
    }

    private function displayField(string $key, Family $family): string
    {
        $join = static fn (array $parts): string => implode(', ', array_filter(array_map(static fn ($part): string => trim((string) $part), $parts), static fn (string $part): bool => $part !== ''));

        return match ($key) {
            'Address' => $join([$family->getAddress1(), $family->getAddress2(), $family->getCity(), $family->getState(), $family->getZip(), $family->getCountry()]),
            'SecondAddress' => $join([$family->getSecondAddress1(), $family->getSecondAddress2(), $family->getSecondCity(), $family->getSecondState(), $family->getSecondZip(), $family->getSecondCountry()])
                . ($family->getSecondIsMailing() ? ' (' . gettext('Mailing Address') . ')' : ''),
            'WeddingDate' => DateTimeUtils::formatDate($family->getWeddingdate('Y-m-d')),
            'SendNewsletter' => $family->getSendNewsletter() === 'TRUE' ? gettext('Yes') : gettext('No'),
            // Scanned bank and card strings are shown by their last four characters only.
            'ScanCheck', 'ScanCredit' => '…' . substr(trim((string) $family->getByName($key)), -4),
            default => (string) $family->getByName($key),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Family $family, int $memberCount): array
    {
        return [
            'id' => (int) $family->getId(),
            'name' => (string) $family->getName(),
            'url' => $family->getViewURI(),
            'address' => $this->displayField('Address', $family),
            'envelope' => (int) $family->getEnvelope(),
            'memberCount' => $memberCount,
            'active' => $family->isActive(),
        ];
    }

    /**
     * Reasons the merge may not run at all.
     *
     * @return list<string>
     */
    private function blockers(Family $winner, Family $duplicate, ?ConnectionInterface $con): array
    {
        if ((int) $winner->getId() === (int) $duplicate->getId()) {
            return [gettext('Choose two different families to merge.')];
        }

        $blockers = [];

        if ((new ImportantDateService())->mergeHasConflictingDates($winner, $duplicate, $con)) {
            $blockers[] = gettext('Both records have an important date of the same single-date type. Resolve the dates before merging.');
        }

        return $blockers;
    }

    /**
     * @return list<Person>
     */
    private function members(int $familyId, ?ConnectionInterface $con): array
    {
        $members = [];
        foreach (PersonQuery::create()->filterByFamId($familyId)->orderByFmrId()->orderById()->find($con) as $member) {
            $members[] = $member;
        }

        return $members;
    }

    /**
     * Members of the two families who look like the same person: the same first and last name
     * and no birth date that tells them apart. They stay two records after the family merge.
     *
     * @param list<Person> $winnerMembers
     * @param list<Person> $duplicateMembers
     *
     * @return list<array{winner: array{id: int, name: string, deceased: bool}, duplicate: array{id: int, name: string, deceased: bool}}>
     */
    private function samePeople(array $winnerMembers, array $duplicateMembers): array
    {
        $key = static fn (Person $person): string => mb_strtolower(trim((string) $person->getFirstName()) . "\x1F" . trim((string) $person->getLastName()));
        $birthDate = static fn (Person $person): array => [(int) $person->getBirthYear(), (int) $person->getBirthMonth(), (int) $person->getBirthDay()];
        $compatible = static function (array $a, array $b): bool {
            return array_all([0, 1, 2], static fn (int $part): bool => $a[$part] <= 0 || $b[$part] <= 0 || $a[$part] === $b[$part]);
        };

        $pairs = [];
        foreach ($duplicateMembers as $duplicateMember) {
            foreach ($winnerMembers as $winnerMember) {
                if ($key($winnerMember) === $key($duplicateMember) && $compatible($birthDate($winnerMember), $birthDate($duplicateMember))) {
                    $pairs[] = [
                        'winner' => ['id' => (int) $winnerMember->getId(), 'name' => $winnerMember->getFullName(), 'deceased' => $winnerMember->isDeceased()],
                        'duplicate' => ['id' => (int) $duplicateMember->getId(), 'name' => $duplicateMember->getFullName(), 'deceased' => $duplicateMember->isDeceased()],
                    ];
                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * Counts of what moves to the winner, by kind. Kinds with nothing to move are left out.
     *
     * @param list<Person> $duplicateMembers
     *
     * @return list<array{label: string, count: int}>
     */
    private function moveCounts(Family $winner, Family $duplicate, array $duplicateMembers, ?ConnectionInterface $con): array
    {
        $id = (int) $duplicate->getId();
        $winnerPhoto = $winner->getPhoto();
        $duplicatePhoto = $duplicate->getPhoto();

        $kinds = [
            gettext('Members') => count($duplicateMembers),
            gettext('Pledges and payments') => PledgeQuery::create()->filterByFamId($id)->count($con),
            self::canadianReceiptsLabel() => CanadianDonationReceiptQuery::create()->filterByFamId($id)->count($con),
            gettext('Notes') => NoteQuery::create()->filterByFamId($id)->count($con),
            gettext('Important Dates') => FamilyImportantDateQuery::create()->filterByFamilyId($id)->count($con),
            gettext('Properties') => count($this->familyProperties($id, $con)),
            gettext('Email History') => EmailLogQuery::create()->filterByFamId($id)->count($con),
            gettext('Family email moves') => FamilyEmailMoveQuery::create()->filterByFamilyId($id)->count($con),
            gettext('Photo') => $duplicatePhoto !== null && $duplicatePhoto->hasUploadedPhoto() && !($winnerPhoto !== null && $winnerPhoto->hasUploadedPhoto()) ? 1 : 0,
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
     * @param list<Person> $winnerMembers
     * @param list<Person> $duplicateMembers
     *
     * @return list<string>
     */
    private function warnings(Family $winner, Family $duplicate, array $winnerMembers, array $duplicateMembers): array
    {
        $warnings = [gettext('Family merge moves people; it never merges them. Members who are the same person stay two records in the kept family. Merge them afterwards with Merge Duplicate People.')];
        if (!$duplicate->isActive() && $winner->isActive()) {
            $warnings[] = sprintf(gettext('The %s family is inactive. The kept family stays active.'), (string) $duplicate->getName());
        }

        $headRoles = array_map(intval(...), array_filter(explode(',', (string) SystemConfig::getValue('sDirRoleHead')), is_numeric(...)));
        $heads = array_values(array_filter([...$winnerMembers, ...$duplicateMembers], static fn (Person $member): bool => in_array((int) $member->getFmrId(), $headRoles, true)));
        if (count($heads) > 1) {
            $warnings[] = sprintf(
                gettext('The kept family will have %1$d Heads of Household: %2$s.'),
                count($heads),
                implode(', ', array_map(static fn (Person $member): string => $member->getFullName(), $heads))
            );
        }

        return $warnings;
    }

    /**
     * @return array<int, RecordProperty> property id => assignment
     */
    private function familyProperties(int $familyId, ?ConnectionInterface $con): array
    {
        $properties = [];
        foreach (RecordPropertyQuery::create()->filterByRecordId($familyId)->usePropertyQuery()->filterByProClass('f')->endUse()->find($con) as $assignment) {
            $properties[(int) $assignment->getPropertyId()] = $assignment;
        }

        return $properties;
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string}> property id => [name, winner value, duplicate value]
     */
    private function propertyConflicts(int $winnerId, int $duplicateId, ?ConnectionInterface $con): array
    {
        $winnerProperties = $this->familyProperties($winnerId, $con);
        $conflicts = [];
        foreach ($this->familyProperties($duplicateId, $con) as $propertyId => $duplicateProperty) {
            $winnerProperty = $winnerProperties[$propertyId] ?? null;
            $duplicateValue = trim((string) $duplicateProperty->getPropertyValue());
            if ($winnerProperty === null || $duplicateValue === '' || $duplicateValue === trim((string) $winnerProperty->getPropertyValue())) {
                continue;
            }
            $conflicts[$propertyId] = [(string) $duplicateProperty->getProperty($con)->getProName(), (string) $winnerProperty->getPropertyValue(), $duplicateValue];
        }

        return $conflicts;
    }

    /**
     * @param list<string> $taken conflict keys the duplicate's value wins
     */
    private function mergeProfile(Family $winner, Family $duplicate, array $taken, int $actorId, ConnectionInterface $con): void
    {
        foreach ($this->familyFields() as $key => [, $columns]) {
            if ($this->fieldValue($duplicate, $columns) === '') {
                continue;
            }
            if ($this->fieldValue($winner, $columns) !== '' && !in_array('family:' . $key, $taken, true)) {
                continue;
            }
            foreach ($key === 'Address' ? [...$columns, ...self::ADDRESS_GEOCODE_COLUMNS] : $columns as $column) {
                $winner->setByName($column, $duplicate->getByName($column));
            }
        }
        // A family detail either head of household hid from the directories stays hidden: the most
        // private choice wins, whichever family's address or home phone is kept.
        if ($duplicate->getDirectoryHideAddress($con)) {
            $winner->setDirectoryHideAddress(true);
        }
        if ($duplicate->getDirectoryHideHomePhone($con)) {
            $winner->setDirectoryHideHomePhone(true);
        }
        $winner->setDateLastEdited(new \DateTimeImmutable())->setEditedBy($actorId);
        $winner->saveWithoutUpdateNote($con);

        $customTaken = [];
        foreach ($taken as $key) {
            if (str_starts_with($key, 'custom:')) {
                $customTaken[] = substr($key, 7);
            }
        }
        (new CustomFieldService())->mergeFamilyValues((int) $winner->getId(), (int) $duplicate->getId(), $customTaken, $con);
    }

    /**
     * The union of both families' properties. The same property with different values is a pick.
     *
     * @param list<string> $taken
     */
    private function moveProperties(int $winnerId, int $duplicateId, array $taken, ConnectionInterface $con): void
    {
        $winnerProperties = $this->familyProperties($winnerId, $con);
        foreach ($this->familyProperties($duplicateId, $con) as $propertyId => $assignment) {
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
     * Every member of the duplicate family becomes a member of the winner.
     *
     * A person holds exactly one family (per_fam_ID), so re-keying each member row leaves every
     * person of either family with one membership, in the winner. Family roles stay as they are.
     * A member's copy of the duplicate's hidden home phone or address that the winner does not hold
     * would count as the member's own there, so it gets the member's own hide first.
     */
    private function moveMembers(Family $winner, int $duplicateId, int $actorId, ConnectionInterface $con): void
    {
        $winnerId = (int) $winner->getId();
        $duplicateRow = DirectoryListingService::storedFamilyRow($duplicateId, $con);
        if ($duplicateRow !== null) {
            DirectoryListingService::keepMemberCopiesHidden($duplicateId, $duplicateRow, DirectoryListingService::contactRow($winner), $con);
        }
        PersonQuery::create()->filterByFamId($duplicateId)->update([
            'FamId' => $winnerId,
            'IsGuardian' => false,
            'DateLastEdited' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'EditedBy' => $actorId,
        ], $con);
    }

    /**
     * Giving, Canadian receipts, notes, email history and the family email move log.
     *
     * @return list<string> Canadian receipt serials moved to the winner
     */
    private function moveHistory(int $winnerId, int $duplicateId, int $actorId, ConnectionInterface $con): array
    {
        // Giving is keyed to the family: statements, envelopes and pledge reports follow the winner.
        (new GivingAttributionService($actorId))->moveFamilyDonations($duplicateId, $winnerId, $con);
        $movedReceiptSerials = CanadianDonationReceiptService::mergeFamilyReceipts($duplicateId, $winnerId, $actorId, $con);
        NoteQuery::create()->filterByFamId($duplicateId)->update(['FamId' => $winnerId], $con);
        FamilyImportantDateQuery::create()->filterByFamilyId($duplicateId)->update(['FamilyId' => $winnerId], $con);
        // eml_fam_ID cascades on delete: re-pointing keeps the history.
        EmailLogQuery::create()->filterByFamId($duplicateId)->update(['FamId' => $winnerId], $con);
        FamilyEmailMoveQuery::create()->filterByFamilyId($duplicateId)->update(['FamilyId' => $winnerId], $con);

        return $movedReceiptSerials;
    }

    /**
     * Re-point related-family links from the duplicate onto the winner before
     * ON DELETE CASCADE removes the duplicate family row.
     */
    private function moveRelationships(int $winnerId, int $duplicateId, ConnectionInterface $con): void
    {
        $rows = FamilyRelationshipQuery::create()
            ->filterByFamilyId($duplicateId)
            ->_or()
            ->filterByRelatedFamilyId($duplicateId)
            ->find($con);

        $relationships = new FamilyRelationshipService();

        foreach ($rows as $row) {
            $famId = (int) $row->getFamilyId();
            $relId = (int) $row->getRelatedFamilyId();
            $type = (string) $row->getType();

            if ($famId === $duplicateId) {
                $otherId = $relId;
                $typeFromDuplicate = $type;
            } else {
                $otherId = $famId;
                $typeFromDuplicate = FamilyRelationshipService::reverseType($type);
            }

            if ($otherId === $winnerId) {
                $row->delete($con);
                continue;
            }

            $nokForDuplicate = $relationships->isNextOfKinFor($row, $duplicateId);
            $nokForOther = $relationships->isNextOfKinFor($row, $otherId);

            [$firstId, $secondId, $storedType] = $winnerId < $otherId
                ? [$winnerId, $otherId, $typeFromDuplicate]
                : [$otherId, $winnerId, FamilyRelationshipService::reverseType($typeFromDuplicate)];

            $existing = FamilyRelationshipQuery::create()
                ->filterByFamilyId($firstId)
                ->filterByRelatedFamilyId($secondId)
                ->findOne($con);

            // A mark on either copy stays when both households already share the other family.
            if ($existing !== null && (int) $existing->getId() !== (int) $row->getId()) {
                if ($nokForDuplicate) {
                    $relationships->applyNextOfKin($existing, $winnerId, true);
                }
                if ($nokForOther) {
                    $relationships->applyNextOfKin($existing, $otherId, true);
                }
                if ($nokForDuplicate || $nokForOther) {
                    $existing->save($con);
                }
                $row->delete($con);
                continue;
            }

            $row->setFamilyId($firstId);
            $row->setRelatedFamilyId($secondId);
            $row->setType($storedType);
            $row->setNextOfKin(false);
            $row->setReverseNextOfKin(false);
            $relationships->applyNextOfKin($row, $winnerId, $nokForDuplicate);
            $relationships->applyNextOfKin($row, $otherId, $nokForOther);
            $row->save($con);
        }
    }

    /**
     * The data-integrity check before the duplicate family is removed (RFC 0015): anything
     * still keyed to it would be destroyed or orphaned, so the merge rolls back instead.
     */
    private function assertNothingPointsAt(int $duplicateId, ConnectionInterface $con): void
    {
        $left = [];
        if (PersonQuery::create()->filterByFamId($duplicateId)->exists($con)) {
            $left[] = gettext('Members');
        }
        if (PledgeQuery::create()->filterByFamId($duplicateId)->exists($con)) {
            $left[] = gettext('Pledges and payments');
        }
        if (CanadianDonationReceiptQuery::create()->filterByFamId($duplicateId)->exists($con)) {
            $left[] = self::canadianReceiptsLabel();
        }
        if (NoteQuery::create()->filterByFamId($duplicateId)->exists($con)) {
            $left[] = gettext('Notes');
        }
        if (FamilyImportantDateQuery::create()->filterByFamilyId($duplicateId)->exists($con)) {
            $left[] = gettext('Important Dates');
        }
        if ($this->familyProperties($duplicateId, $con) !== []) {
            $left[] = gettext('Properties');
        }
        if (EmailLogQuery::create()->filterByFamId($duplicateId)->exists($con)
            || FamilyEmailMoveQuery::create()->filterByFamilyId($duplicateId)->exists($con)) {
            $left[] = gettext('Email History');
        }
        if (PortalGrantQuery::create()->filterByScopeType(Scope::FAMILY)->filterByScopeId($duplicateId)->exists($con)) {
            $left[] = gettext('Portal permissions');
        }
        if (FamilyRelationshipQuery::create()->filterByFamilyId($duplicateId)->_or()->filterByRelatedFamilyId($duplicateId)->exists($con)) {
            $left[] = gettext('Related Families');
        }
        if ($left !== []) {
            throw new FamilyMergeBlockedException(sprintf(gettext('The merge stopped because records still point at the duplicate family: %s. Nothing was changed.'), implode(', ', $left)));
        }
    }

    /**
     * @return array{key: string, label: string, winner: string, duplicate: string}|null
     */
    private function photoConflict(Family $winner, Family $duplicate): ?array
    {
        $winnerPhoto = $winner->getPhoto();
        $duplicatePhoto = $duplicate->getPhoto();
        if ($winnerPhoto === null || $duplicatePhoto === null || !$winnerPhoto->hasUploadedPhoto() || !$duplicatePhoto->hasUploadedPhoto()) {
            return null;
        }

        return [
            'key' => 'family:Photo',
            'label' => gettext('Photo'),
            'winner' => gettext('Keep this photo'),
            'duplicate' => gettext("Use the duplicate family's photo"),
        ];
    }

    /**
     * Active portal permissions that name the duplicate family. The kept value drops the
     * permission. Choosing the duplicate moves it onto the kept family, which then covers
     * that family's other members and records.
     *
     * @return list<array{key: string, label: string, winner: string, duplicate: string}>
     */
    private function portalGrantConflicts(int $duplicateId, ?ConnectionInterface $con): array
    {
        $conflicts = [];
        foreach ($this->portalGrants($duplicateId, $con) as $grant) {
            if (!$this->grantIsActive($grant)) {
                continue;
            }
            $capability = PortalCapabilityRegistry::get((string) $grant->getCapability());
            $person = $con === null ? $grant->getPerson() : $grant->getPerson($con);
            $conflicts[] = [
                'key' => 'portal:' . (int) $grant->getId(),
                'label' => sprintf(gettext('Portal permission for %s'), $person?->getFullName() ?? ('#' . (int) $grant->getPersonId())),
                'winner' => gettext('Stops working'),
                'duplicate' => $capability?->label ?? (string) $grant->getCapability(),
            ];
        }

        return $conflicts;
    }

    /**
     * @return list<PortalGrant>
     */
    private function portalGrants(int $familyId, ?ConnectionInterface $con): array
    {
        $grants = [];
        $query = PortalGrantQuery::create()->filterByScopeType(Scope::FAMILY)->filterByScopeId($familyId)->orderById();
        if ($con !== null && $con->inTransaction()) {
            $query->lockForUpdate();
        }
        foreach ($query->find($con) as $grant) {
            $grants[] = $grant;
        }

        return $grants;
    }

    private function grantIsActive(PortalGrant $grant): bool
    {
        $endsAt = $grant->getEndsAt('Y-m-d H:i:s');
        if ($endsAt === null || $endsAt === '') {
            return true;
        }
        // Same comparison the portal uses: the stored clock, not an absolute instant.
        $now = (new \DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone()))->format('Y-m-d H:i:s');

        return $endsAt > $now;
    }

    /**
     * @param array<string, mixed> $plan
     * @param list<string> $taken
     */
    private function applyPortalGrants(int $winnerId, int $duplicateId, array $plan, array $taken, ConnectionInterface $con): void
    {
        $planned = [];
        foreach ($plan['conflicts'] as $conflict) {
            if (str_starts_with($conflict['key'], 'portal:')) {
                $planned[] = (int) substr($conflict['key'], 7);
            }
        }
        sort($planned);

        $grants = $this->portalGrants($duplicateId, $con);
        $active = [];
        foreach ($grants as $grant) {
            if ($this->grantIsActive($grant)) {
                $active[] = (int) $grant->getId();
            }
        }
        sort($active);
        if ($planned !== $active) {
            throw new FamilyMergeBlockedException(gettext('The two families changed since the confirmation was shown. Review the merge again.'));
        }

        foreach ($grants as $grant) {
            $move = $this->grantIsActive($grant) && in_array('portal:' . (int) $grant->getId(), $taken, true);
            if (!$move) {
                $grant->delete($con);
                continue;
            }
            $kept = PortalGrantQuery::create()
                ->filterByPersonId($grant->getPersonId())
                ->filterByCapability($grant->getCapability())
                ->filterByScopeType(Scope::FAMILY)
                ->filterByScopeId($winnerId)
                ->findOne($con);
            if ($kept instanceof PortalGrant && $this->grantIsActive($kept)) {
                $grant->delete($con);
                continue;
            }
            // One row per person, capability and scope: an ended grant on the kept family gives way.
            $kept?->delete($con);
            $grant->setScopeId($winnerId)->save($con);
        }
    }

    /**
     * @param array<string, mixed> $plan
     * @param list<string> $taken
     * @param list<string> $movedReceiptSerials
     */
    private function writeAuditNote(Family $winner, Family $duplicate, array $plan, array $taken, array $movedReceiptSerials, int $actorId, ConnectionInterface $con): void
    {
        $actor = PersonQuery::create()->findPk($actorId, $con);
        $intro = sprintf(
            gettext('%1$s merged the duplicate family %2$s (#%3$d) into this family.'),
            $actor?->getFullName() ?? (string) $actorId,
            (string) $duplicate->getName(),
            (int) $duplicate->getId()
        );
        $public = [$intro];
        if ($plan['members'] !== []) {
            $public[] = sprintf(gettext('Members moved: %s'), implode(', ', array_column($plan['members'], 'name')));
        }
        $private = [];
        $publicMoves = 0;
        foreach ($plan['moves'] as $move) {
            $line = sprintf('%s: %d', $move['label'], $move['count']);
            if ($this->moveIsRestricted($move['label'])) {
                $private[] = $line;
            } else {
                $public[] = $line;
                $publicMoves++;
            }
        }
        if ($publicMoves === 0 && $private === [] && $plan['members'] === []) {
            $public[] = gettext('Nothing else moved.');
        }

        $takenLabels = [];
        foreach ($plan['conflicts'] as $conflict) {
            if (in_array($conflict['key'], $taken, true)) {
                $takenLabels[] = $conflict['label'];
            }
        }
        $takenLabels = [...$takenLabels, ...array_column($plan['fills'], 'label')];
        if ($movedReceiptSerials !== []) {
            $private[] = sprintf(gettext('Canadian receipt serials moved: %s'), implode(', ', $movedReceiptSerials));
        }
        if ($takenLabels !== []) {
            $private[] = sprintf(gettext('Values taken from the duplicate family: %s'), implode(', ', $takenLabels));
        }

        $this->saveMergeNote((int) $winner->getId(), $public, false, $actorId, $con);
        if ($private !== []) {
            $this->saveMergeNote((int) $winner->getId(), [$intro, ...$private], true, $actorId, $con);
        }
    }

    private static function canadianReceiptsLabel(): string
    {
        return gettext('Canadian donation receipts');
    }

    /**
     * Giving, Canadian receipts, notes and email history are not visible to every staff member who can open the family.
     */
    private function moveIsRestricted(string $label): bool
    {
        return in_array($label, [
            gettext('Pledges and payments'),
            self::canadianReceiptsLabel(),
            gettext('Notes'),
            gettext('Email History'),
        ], true);
    }

    /**
     * @param list<string> $lines
     */
    private function saveMergeNote(int $familyId, array $lines, bool $private, int $actorId, ConnectionInterface $con): void
    {
        $note = new Note();
        $note->setFamId($familyId);
        $note->setType(self::NOTE_TYPE);
        $note->setPrivate($private ? 1 : 0);
        $note->setText(implode('<br>', array_map(InputUtils::escapeHTML(...), $lines)));
        $note->setEntered($actorId);
        $note->save($con);
    }
}
