<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\CreateRefusedException;
use ChurchCRM\model\ChurchCRM\FamilyCustom;
use ChurchCRM\model\ChurchCRM\FamilyCustomMaster;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonCustomTableMap;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PersonCustomMaster;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonCustomQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use InvalidArgumentException;
use PDO;
use Propel\Generator\Model\Datatype\ColumnType;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The one place that decides who may see and change a custom field, and the one place that
 * writes custom field values.
 *
 * A field's FieldSecurity is an option id of list 5 (`*_custom_master`); canView() maps it to
 * the permission a user needs. The `cN` value columns are added per install, so the generated
 * Propel models do not know them: they are read with virtual columns and written here through
 * Propel Criteria with fixed table and column patterns, never SQL built from request input.
 */
class CustomFieldService
{
    public const COLUMN_TYPES = [
        1 => "ENUM('false', 'true')",
        2 => 'DATE',
        3 => 'VARCHAR(50)',
        4 => 'VARCHAR(100)',
        5 => 'TEXT',
        6 => 'YEAR',
        7 => "ENUM('winter', 'spring', 'summer', 'fall')",
        8 => 'INT',
        9 => 'MEDIUMINT(9)',
        10 => 'DECIMAL(10,2)',
        11 => 'VARCHAR(30)',
        12 => 'TINYINT(4)',
    ];

    /** @var array<int, string>|null FieldSecurity option id => permission name */
    private static ?array $securityNames = null;

    /** @var array<string, array{scope: string, name: string, column: string, fieldSecurity: int}> Malformed definitions skipped by the read paths, keyed by scope + column */
    private array $skippedFields = [];

    /**
     * Whether the signed-in user may see a custom field with this FieldSecurity option id.
     * A missing or unknown option id is never visible to anyone but an administrator.
     */
    public function canView(?int $fieldSecurityOptionId): bool
    {
        if (!AuthenticationManager::isUserAuthenticated()) {
            return false;
        }

        return AuthenticationManager::getCurrentUser()
            ->isEnabledSecurity($this->getSecurityNames()[$fieldSecurityOptionId] ?? '');
    }

    /**
     * @return list<PersonCustomMaster> in display order
     */
    public function getVisiblePersonFields(): array
    {
        $visible = [];
        foreach (PersonCustomMasterQuery::create()->orderByOrder()->find() as $field) {
            if (!self::isValidColumnName($field->getId())) {
                $this->skipField('person', (string) $field->getName(), $field->getId(), (int) $field->getFieldSecurity());
                continue;
            }
            if ($this->canView($field->getFieldSecurity())) {
                $visible[] = $field;
            }
        }

        return $visible;
    }

    /**
     * @return list<FamilyCustomMaster> in display order
     */
    public function getVisibleFamilyFields(): array
    {
        $visible = [];
        foreach (FamilyCustomMasterQuery::create()->orderByOrder()->find() as $field) {
            if (!self::isValidColumnName($field->getField())) {
                $this->skipField('family', (string) $field->getName(), $field->getField(), (int) $field->getFieldSecurity());
                continue;
            }
            if ($this->canView($field->getFieldSecurity())) {
                $visible[] = $field;
            }
        }

        return $visible;
    }

    /**
     * Checks the create wizards' custom field input (dates in ISO) against the person or
     * family fields the user may see. A value that cannot be saved as entered is an error,
     * including one for a field restricted or deleted since the form opened.
     *
     * @param 'person'|'family' $scope
     * @return array{values: array<string, string>, errors: array<string, string>} both keyed by field id
     */
    public function checkCreateValues(string $scope, array $raw): array
    {
        $types = [];
        foreach ($scope === 'person' ? PersonCustomMasterQuery::create()->find() : FamilyCustomMasterQuery::create()->find() as $field) {
            $types[$field instanceof PersonCustomMaster ? $field->getId() : $field->getField()] = (int) $field->getTypeId();
        }
        $visible = [];
        foreach ($scope === 'person' ? $this->getVisiblePersonFields() : $this->getVisibleFamilyFields() as $field) {
            $visible[$field instanceof PersonCustomMaster ? $field->getId() : $field->getField()] = true;
        }

        $values = [];
        $errors = [];
        foreach ($raw as $fieldId => $rawValue) {
            if ($rawValue === null) {
                continue;
            }
            if (!is_string($rawValue)) {
                $errors[$fieldId] = gettext('Invalid value');
                continue;
            }
            $value = CustomFieldUtils::cleanInput($rawValue);
            $type = $types[$fieldId] ?? 0;
            // What an untouched select sends; anything else was entered by someone.
            $entered = !in_array($value, ['', '0', 'none'], true);
            if (!isset($visible[$fieldId])) {
                if ($value !== '' && CustomFieldUtils::toColumnValue($type, $value) !== null) {
                    $errors[$fieldId] = gettext('This custom field can no longer be saved. Reload the page and try again.');
                }
                continue;
            }
            if ($type === 2) {
                if ($value !== '' && DateTimeUtils::parseIsoDate($value) === '') {
                    $errors[$fieldId] = gettext('Not a valid date');
                    continue;
                }
            } elseif (!CustomFieldUtils::validate($type, $value, $fieldId, $errors)) {
                continue;
            }
            unset($errors[$fieldId]);
            if ($entered && CustomFieldUtils::toColumnValue($type, $value) === null) {
                $errors[$fieldId] = gettext('Invalid value');
                continue;
            }
            $values[$fieldId] = $value;
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Saves values checked by {@see checkCreateValues()}, refusing the create when the writer
     * leaves an entered value out because access changed in between.
     *
     * @param 'person'|'family' $scope
     * @param array<string, string> $values
     *
     * @throws CreateRefusedException
     */
    public function saveCreateValues(string $scope, int $recordId, array $values): void
    {
        if ($values !== []) {
            $connection = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
            $fieldIds = array_keys($values);
            $person = $scope === 'person';
            $idColumn = $person ? 'Id' : 'Field';
            $query = $person
                ? PersonCustomMasterQuery::create()->filterById($fieldIds)
                : FamilyCustomMasterQuery::create()->filterByField($fieldIds);
            // Read current permissions without Propel's instance pool and hold them through commit.
            $security = array_column($query->select([$idColumn, 'FieldSecurity'])->lockForUpdate()->find($connection)->toArray(), 'FieldSecurity', $idColumn);
            foreach ($values as $fieldId => $value) {
                if (!array_key_exists($fieldId, $security) || !$this->canView($security[$fieldId])) {
                    if ($value !== '') {
                        throw new CreateRefusedException('customFields.' . $fieldId, gettext('This custom field can no longer be saved. Reload the page and try again.'));
                    }
                    unset($values[$fieldId]);
                }
            }
        }
        $written = $scope === 'person' ? $this->savePersonValues($recordId, $values) : $this->saveFamilyValues($recordId, $values);
        foreach ($values as $fieldId => $value) {
            if ($value !== '' && !in_array($fieldId, $written, true)) {
                throw new CreateRefusedException('customFields.' . $fieldId, gettext('This custom field can no longer be saved. Reload the page and try again.'));
            }
        }
    }

    /**
     * Whether a stored field column name is usable (c1, c2, ...). Definitions written by
     * older versions can hold other values; the read paths skip those fields instead of
     * failing, and the write paths keep rejecting them.
     */
    public static function isValidColumnName(string $column): bool
    {
        return preg_match('/\Ac[0-9]+\z/', $column) === 1;
    }

    /**
     * The malformed person field definitions the read paths skip, recording and logging
     * any not seen yet by this service instance.
     *
     * @return list<array{scope: string, name: string, column: string, fieldSecurity: int}>
     */
    public function skippedPersonFields(bool $forEditor = false): array
    {
        foreach (PersonCustomMasterQuery::create()->find() as $field) {
            if (!self::isValidColumnName($field->getId())) {
                $this->skipField('person', (string) $field->getName(), $field->getId(), (int) $field->getFieldSecurity());
            }
        }

        return $this->skippedFieldsForScope('person', $forEditor);
    }

    /**
     * The malformed family field definitions the read paths skip, recording and logging
     * any not seen yet by this service instance.
     *
     * @return list<array{scope: string, name: string, column: string, fieldSecurity: int}>
     */
    public function skippedFamilyFields(bool $forEditor = false): array
    {
        foreach (FamilyCustomMasterQuery::create()->find() as $field) {
            if (!self::isValidColumnName($field->getField())) {
                $this->skipField('family', (string) $field->getName(), $field->getField(), (int) $field->getFieldSecurity());
            }
        }

        return $this->skippedFieldsForScope('family', $forEditor);
    }

    /**
     * @return list<array{scope: string, name: string, column: string, fieldSecurity: int}>
     */
    private function skippedFieldsForScope(string $scope, bool $forEditor): array
    {
        $result = [];
        foreach ($this->skippedFields as $skipped) {
            if ($skipped['scope'] !== $scope) {
                continue;
            }
            if ($forEditor && !$this->canView($skipped['fieldSecurity'])) {
                // The warning still shows, but a field the user may not see is not named.
                $skipped['name'] = '';
            }
            $result[] = $skipped;
        }

        return $result;
    }

    /**
     * Merges delete the duplicate's custom values row, so a merge must not run while a
     * definition in its scope is skipped: the skipped field's values cannot be compared
     * or carried over, and deleting the row would lose them silently.
     */
    private function refuseMergeWhenFieldsSkipped(string $scope): void
    {
        $skipped = $scope === 'person' ? $this->skippedPersonFields() : $this->skippedFamilyFields();
        if ($skipped === []) {
            return;
        }
        $first = $skipped[0];
        $label = $first['name'] !== '' ? $first['name'] : $first['column'];

        throw new InvalidArgumentException(sprintf(gettext('This merge cannot run while a custom field definition is damaged (%s). Repair or remove that definition first, so no saved values are lost.'), $label));
    }

    /**
     * Saving a directory preset rebuilds its options from the visible field list, so a
     * skipped person field's option would silently drop out of the saved preset. Refuse
     * the save while a person definition is damaged, for the same reason merges refuse.
     */
    public function refuseDirectoryPresetSaveWhenFieldsSkipped(): void
    {
        $skipped = $this->skippedPersonFields();
        if ($skipped === []) {
            return;
        }
        $first = $skipped[0];
        $label = $first['name'] !== '' ? $first['name'] : $first['column'];

        throw new InvalidArgumentException(sprintf(gettext('This preset cannot be saved while a custom field definition is damaged (%s). Repair or remove that definition first, so no saved options are lost.'), $label));
    }

    public function getPersonValues(int $personId): array
    {
        $fields = $this->getVisiblePersonFields();
        if ($fields === []) {
            return [];
        }
        $query = PersonCustomQuery::create();
        foreach ($fields as $field) {
            $this->assertColumn($field->getId());
            $query->addAsColumn($field->getId(), $field->getId());
        }
        $record = $query->findOneByPerId($personId);
        $values = [];
        foreach ($fields as $field) {
            $values[$field->getId()] = $record?->getVirtualColumn($field->getId()) ?? '';
        }
        return $values;
    }

    public function getFamilyValues(int $familyId, ?ConnectionInterface $con = null): array
    {
        $fields = $this->getVisibleFamilyFields();
        if ($fields === []) {
            return [];
        }
        $query = FamilyCustomQuery::create()->filterByFamId($familyId);
        foreach ($fields as $field) {
            $this->assertColumn($field->getField());
            $query->addAsColumn($field->getField(), $field->getField());
        }
        if ($con !== null && $con->inTransaction()) {
            $query->lockForUpdate();
        }
        $record = $query->findOne($con);
        $values = [];
        foreach ($fields as $field) {
            $values[$field->getField()] = $record?->getVirtualColumn($field->getField()) ?? '';
        }
        return $values;
    }

    /**
     * Stored person custom values for these people, as [person id, column] pairs.
     *
     * Every defined field counts, including ones the signed-in user cannot see,
     * because the stored row is removed as a whole.
     *
     * @param int[] $personIds
     *
     * @return list<array{0: int, 1: string}>
     */
    public function storedPersonValueKeys(array $personIds, ?ConnectionInterface $connection = null, bool $lock = false): array
    {
        $personIds = self::positiveIds($personIds);
        if ($personIds === []) {
            return [];
        }

        $query = PersonCustomQuery::create()->filterByPerId($personIds, Criteria::IN);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $this->storedValueKeys(
            PersonCustomMasterQuery::create(),
            static fn (PersonCustomMaster $field): string => $field->getId(),
            $query,
            'getPerId',
            $connection,
            'person',
        );
    }

    /**
     * Stored family custom values for these families, as [family id, column] pairs.
     *
     * Every defined field counts, including ones the signed-in user cannot see,
     * because the stored row is removed as a whole.
     *
     * @param int[] $familyIds
     *
     * @return list<array{0: int, 1: string}>
     */
    public function storedFamilyValueKeys(array $familyIds, ?ConnectionInterface $connection = null, bool $lock = false): array
    {
        $familyIds = self::positiveIds($familyIds);
        if ($familyIds === []) {
            return [];
        }

        $query = FamilyCustomQuery::create()->filterByFamId($familyIds, Criteria::IN);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $this->storedValueKeys(
            FamilyCustomMasterQuery::create(),
            static fn (FamilyCustomMaster $field): string => $field->getField(),
            $query,
            'getFamId',
            $connection,
            'family',
        );
    }

    /**
     * Holds the family_custom row for the rest of the transaction so a family editor
     * save waits instead of changing values the merge has already confirmed.
     */
    public function lockFamilyValues(int $familyId, ConnectionInterface $con): void
    {
        if (!$con->inTransaction()) {
            return;
        }
        FamilyCustomQuery::create()->filterByFamId($familyId)->lockForUpdate()->select(['FamId'])->find($con);
    }

    /**
     * Saves the submitted values of the person custom fields the signed-in user may see.
     * Every other column keeps its stored value.
     *
     * @param array<string, string> $submitted field id (c1, c2, ...) => cleaned form value
     *
     * @return list<string> the field ids written
     */
    public function savePersonValues(int $personId, array $submitted): array
    {
        $values = [];
        foreach ($this->getVisiblePersonFields() as $field) {
            $id = $field->getId();
            if (array_key_exists($id, $submitted)) {
                $values[$id] = CustomFieldUtils::toColumnValue((int) $field->getTypeId(), trim((string) $submitted[$id]));
            }
        }
        if ($values === []) {
            return [];
        }

        $con = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        $con->transaction(function () use ($personId, $values, $con): void {
            if (PersonQuery::create()->filterById($personId)->lockForUpdate()->findOne($con) === null) {
                throw new InvalidArgumentException(gettext('That person no longer exists.'));
            }
            if (PersonCustomQuery::create()->filterByPerId($personId)->findOne($con) === null) {
                (new PersonCustom())->setPerId($personId)->save($con);
            }
            $this->updateColumns('person_custom', 'per_ID', $personId, $values, $con);
        });

        return array_keys($values);
    }

    /**
     * Writes stored column values straight back to a person's row, with no field-security or type conversion.
     *
     * @param array<string, ?string> $values column => stored value
     */
    public function restorePersonColumns(int $personId, array $values, ConnectionInterface $con): void
    {
        if ($values !== []) {
            $this->updateColumns('person_custom', 'per_ID', $personId, $values, $con);
        }
    }

    /**
     * Names the submitted person fields whose values differ from the saved record.
     *
     * @param array<string, string> $submitted
     * @return list<string>
     */
    public function getUnsavedPersonFieldNames(int $personId, array $submitted): array
    {
        $stored = $this->getPersonValues($personId);
        $names = [];
        foreach ($this->getVisiblePersonFields() as $field) {
            $id = $field->getId();
            if (!array_key_exists($id, $submitted) || !array_key_exists($id, $stored)) {
                continue;
            }
            $type = (int) $field->getTypeId();
            $before = CustomFieldUtils::toColumnValue($type, (string) $stored[$id]);
            $after = CustomFieldUtils::toColumnValue($type, trim($submitted[$id]));
            // DECIMAL pads amounts with zeros when it stores them.
            if ($type === 10 && $before !== null && $after !== null && (float) $before === (float) $after) {
                continue;
            }
            if ($before !== $after) {
                $names[] = $field->getName();
            }
        }

        return $names;
    }

    /**
     * Compares two people's person custom field values, in display order. A value only the
     * second person holds is a fill; two different values are a conflict.
     *
     * @return array{conflicts: list<array{id: string, name: string, winner: string, duplicate: string}>, fills: list<array{id: string, name: string, value: string}>}
     */
    public function comparePersonValues(int $winnerId, int $duplicateId): array
    {
        $this->refuseMergeWhenFieldsSkipped('person');
        $winner = $this->getPersonValues($winnerId);
        $duplicate = $this->getPersonValues($duplicateId);
        $result = ['conflicts' => [], 'fills' => []];
        foreach ($this->getVisiblePersonFields() as $field) {
            $id = $field->getId();
            $winnerValue = trim((string) ($winner[$id] ?? ''));
            $duplicateValue = trim((string) ($duplicate[$id] ?? ''));
            if ($duplicateValue === '' || $duplicateValue === $winnerValue) {
                continue;
            }
            $display = fn (string $value): string => (string) CustomFieldUtils::display((int) $field->getTypeId(), $value, $field->getSpecial());
            if ($winnerValue === '') {
                $result['fills'][] = ['id' => $id, 'name' => $field->getName(), 'value' => $display($duplicateValue)];
            } else {
                $result['conflicts'][] = ['id' => $id, 'name' => $field->getName(), 'winner' => $display($winnerValue), 'duplicate' => $display($duplicateValue)];
            }
        }

        return $result;
    }

    /**
     * Gives the winner each person custom field value it lacks from the duplicate, and the
     * duplicate's value for the conflicting fields listed in $takeFromDuplicate.
     *
     * @param string[] $takeFromDuplicate field ids (c1, c2, ...)
     */
    public function mergePersonValues(int $winnerId, int $duplicateId, array $takeFromDuplicate): void
    {
        $this->refuseMergeWhenFieldsSkipped('person');
        $winner = $this->getPersonValues($winnerId);
        $duplicate = $this->getPersonValues($duplicateId);
        $values = [];
        foreach ($duplicate as $id => $value) {
            $value = trim((string) $value);
            $winnerValue = trim((string) ($winner[$id] ?? ''));
            if ($value !== '' && ($winnerValue === '' || in_array($id, $takeFromDuplicate, true))) {
                $values[$id] = $value;
            }
        }
        if ($values === []) {
            return;
        }

        if (PersonCustomQuery::create()->findOneByPerId($winnerId) === null) {
            (new PersonCustom())->setPerId($winnerId)->save();
        }
        $this->updateColumns('person_custom', 'per_ID', $winnerId, $values);
    }

    /**
     * Points every "Person from Group" value (custom field type 9) that names one person at
     * another, in person custom fields and in group properties.
     */
    public function replacePersonReferences(int $fromPersonId, int $toPersonId): void
    {
        foreach (GroupPropMasterQuery::create()->filterByTypeId(9)->find() as $property) {
            $this->replaceColumnValue('groupprop_' . $property->getGrpId(), $property->getField(), $fromPersonId, $toPersonId);
        }
        foreach (PersonCustomMasterQuery::create()->filterByTypeId(9)->find() as $field) {
            $this->replaceColumnValue('person_custom', $field->getId(), $fromPersonId, $toPersonId);
        }
    }

    /**
     * Compares two members' values for one group's properties (`groupprop_N`), in property
     * order. A value only the second member holds is a fill (a first member with no row holds
     * none); two different values are a conflict.
     *
     * @return array{conflicts: list<array{id: string, name: string, winner: string, duplicate: string}>, fills: list<array{id: string, name: string, value: string}>}
     */
    public function compareGroupPropertyValues(int $groupId, int $winnerId, int $duplicateId): array
    {
        $rows = $this->getGroupPropertyValues($groupId, [$winnerId, $duplicateId]);
        $result = ['conflicts' => [], 'fills' => []];
        if (!isset($rows[$duplicateId])) {
            return $result;
        }
        foreach (GroupPropMasterQuery::create()->filterByGrpId($groupId)->orderByPropId()->find() as $property) {
            $id = $property->getField();
            $winnerValue = trim((string) ($rows[$winnerId][$id] ?? ''));
            $duplicateValue = trim((string) ($rows[$duplicateId][$id] ?? ''));
            if ($duplicateValue === '' || $duplicateValue === $winnerValue) {
                continue;
            }
            $display = fn (string $value): string => (string) CustomFieldUtils::display((int) $property->getTypeId(), $value, $property->getSpecial());
            if ($winnerValue === '') {
                $result['fills'][] = ['id' => $id, 'name' => (string) $property->getName(), 'value' => $display($duplicateValue)];
            } else {
                $result['conflicts'][] = ['id' => $id, 'name' => (string) $property->getName(), 'winner' => $display($winnerValue), 'duplicate' => $display($duplicateValue)];
            }
        }

        return $result;
    }

    /**
     * Gives a member's group property values (`groupprop_N`) to another member of the same
     * group. When both have values, the second member keeps theirs, takes each value they lack,
     * and takes the first member's value for the properties listed in $takeFromDuplicate; the
     * first member's row is then removed.
     *
     * @param string[] $takeFromDuplicate property ids (c1, c2, ...)
     */
    public function moveGroupPropertyValues(int $groupId, int $fromPersonId, int $toPersonId, array $takeFromDuplicate = []): void
    {
        $table = 'groupprop_' . $groupId;
        $rows = $this->getGroupPropertyValues($groupId, [$fromPersonId, $toPersonId]);
        if (!isset($rows[$fromPersonId])) {
            return;
        }
        $connection = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        $from = (new Criteria(PersonCustomTableMap::DATABASE_NAME))->setPrimaryTableName($table);
        $from->add($table . '.per_ID', $fromPersonId);

        if (!isset($rows[$toPersonId])) {
            $rekey = new Criteria(PersonCustomTableMap::DATABASE_NAME);
            $rekey->add($table . '.per_ID', $toPersonId);
            $from->doUpdate($rekey, $connection);

            return;
        }

        $values = [];
        foreach ($rows[$fromPersonId] as $column => $value) {
            if ($column === 'per_ID' || trim((string) $value) === '') {
                continue;
            }
            if (trim((string) ($rows[$toPersonId][$column] ?? '')) === '' || in_array($column, $takeFromDuplicate, true)) {
                $values[(string) $column] = (string) $value;
            }
        }
        if ($values !== []) {
            $this->updateColumns($table, 'per_ID', $toPersonId, $values);
        }
        $from->doDelete($connection);
    }

    /**
     * Saves the submitted values of the family custom fields the signed-in user may see.
     * Every other column keeps its stored value.
     *
     * @param array<string, string> $submitted field id (c1, c2, ...) => cleaned form value
     *
     * @return list<string> the field ids written
     */
    public function saveFamilyValues(int $familyId, array $submitted): array
    {
        $values = [];
        foreach ($this->getVisibleFamilyFields() as $field) {
            $id = $field->getField();
            if (array_key_exists($id, $submitted)) {
                $values[$id] = CustomFieldUtils::toColumnValue((int) $field->getTypeId(), trim((string) $submitted[$id]));
            }
        }

        $con = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            // Family row, then family_custom: the same order a family merge locks.
            PersonDeletionService::lockFamily($familyId, $con);
            if (!FamilyQuery::create()->filterById($familyId)->exists($con)) {
                throw new InvalidArgumentException(gettext('That family no longer exists.'));
            }
            $this->ensureFamilyRow($familyId, $con);
            if ($values !== []) {
                $this->updateColumns('family_custom', 'fam_ID', $familyId, $values, $con);
            }
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        return array_keys($values);
    }

    /**
     * Compares two families' family custom field values, in display order. A value only the
     * second family holds is a fill; two different values are a conflict.
     *
     * @return array{conflicts: list<array{id: string, name: string, winner: string, duplicate: string}>, fills: list<array{id: string, name: string, value: string}>}
     */
    public function compareFamilyValues(int $winnerId, int $duplicateId, ?ConnectionInterface $con = null): array
    {
        $this->refuseMergeWhenFieldsSkipped('family');
        $winner = $this->getFamilyValues($winnerId, $con);
        $duplicate = $this->getFamilyValues($duplicateId, $con);
        $result = ['conflicts' => [], 'fills' => []];
        foreach ($this->getVisibleFamilyFields() as $field) {
            $id = $field->getField();
            $winnerValue = trim((string) ($winner[$id] ?? ''));
            $duplicateValue = trim((string) ($duplicate[$id] ?? ''));
            if ($duplicateValue === '' || $duplicateValue === $winnerValue) {
                continue;
            }
            $display = fn (string $value): string => (string) CustomFieldUtils::display((int) $field->getTypeId(), $value, $field->getCustomSpecial());
            if ($winnerValue === '') {
                $result['fills'][] = ['id' => $id, 'name' => $field->getName(), 'value' => $display($duplicateValue)];
            } else {
                $result['conflicts'][] = ['id' => $id, 'name' => $field->getName(), 'winner' => $display($winnerValue), 'duplicate' => $display($duplicateValue)];
            }
        }

        return $result;
    }

    /**
     * Gives the winning family each family custom field value it lacks from the duplicate
     * family, and the duplicate's value for the conflicting fields listed in $takeFromDuplicate.
     *
     * @param string[] $takeFromDuplicate field ids (c1, c2, ...)
     */
    public function mergeFamilyValues(int $winnerId, int $duplicateId, array $takeFromDuplicate, ?ConnectionInterface $con = null): void
    {
        $this->refuseMergeWhenFieldsSkipped('family');
        $winner = $this->getFamilyValues($winnerId, $con);
        $duplicate = $this->getFamilyValues($duplicateId, $con);
        $values = [];
        foreach ($duplicate as $id => $value) {
            $value = trim((string) $value);
            $winnerValue = trim((string) ($winner[$id] ?? ''));
            if ($value !== '' && ($winnerValue === '' || in_array($id, $takeFromDuplicate, true))) {
                $values[$id] = $value;
            }
        }
        if ($values === []) {
            return;
        }

        $this->ensureFamilyRow($winnerId, $con);
        $this->updateColumns('family_custom', 'fam_ID', $winnerId, $values, $con);
    }

    /**
     * Makes sure a family has a row for its custom field values.
     */
    public function ensureFamilyRow(int $familyId, ?ConnectionInterface $con = null): void
    {
        $query = FamilyCustomQuery::create()->filterByFamId($familyId);
        if ($con !== null && $con->inTransaction()) {
            $query->lockForUpdate();
        }
        if ($query->findOne($con) === null) {
            (new FamilyCustom())->setFamId($familyId)->save($con);
        }
    }

    /**
     * Empties every "Person from Group" value (custom field type 9) that points at a person
     * who has left that group, in person custom fields and in group properties.
     */
    public function clearGroupMemberReferences(int $groupId, int $personId, ConnectionInterface $connection): void
    {
        foreach (GroupPropMasterQuery::create()->filterByTypeId(9)->filterBySpecial($groupId)->find($connection) as $property) {
            $this->replaceColumnValue('groupprop_' . $property->getGrpId(), $property->getField(), $personId, null, $connection);
        }
        foreach (PersonCustomMasterQuery::create()->filterByTypeId(9)->filterBySpecial($groupId)->find($connection) as $field) {
            $this->replaceColumnValue('person_custom', $field->getId(), $personId, null, $connection);
        }
    }

    /**
     * Saves a member's values for the properties of one group (`groupprop_N`). Group
     * properties have no field security; the caller has already required Edit Records.
     *
     * @param array<string, string> $submitted property id (c1, c2, ...) => cleaned form value
     */
    public function saveGroupPropertyValues(int $groupId, int $personId, array $submitted): void
    {
        $values = [];
        foreach (GroupPropMasterQuery::create()->filterByGrpId($groupId)->orderByPropId()->find() as $property) {
            $id = $property->getField();
            $values[$id] = CustomFieldUtils::toColumnValue((int) $property->getTypeId(), trim((string) ($submitted[$id] ?? '')));
        }
        if ($values !== []) {
            $this->updateColumns('groupprop_' . $groupId, 'per_ID', $personId, $values);
        }
    }

    /**
     * Reads the property values of one group's members (`groupprop_N`).
     * Group properties have no field security; the caller has already authorised the group.
     *
     * @param int[] $personIds
     * @return array<int, array<string, ?string>> person id => property id (c1, c2, ...) => stored value
     */
    public function getGroupPropertyValues(int $groupId, array $personIds): array
    {
        $table = 'groupprop_' . $groupId;
        $this->assertTable($table);

        $personIds = array_values(array_unique(array_map(intval(...), $personIds)));
        if ($personIds === []) {
            return [];
        }

        $statement = Propel::getConnection(PersonCustomTableMap::DATABASE_NAME)->prepare(
            'SELECT * FROM `' . $table . '` WHERE per_ID IN (' . implode(',', array_fill(0, count($personIds), '?')) . ')'
        );
        $statement->execute($personIds);

        $values = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $values[(int) $row['per_ID']] = $row;
        }

        return $values;
    }

    /** @return array{column: string, order: int} */
    public function getNextFieldColumn(string $table): array
    {
        $this->assertTable($table);
        $connection = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        $columns = $connection->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        $order = count($columns);

        // Field numbering follows the final physical column even when display order changes.
        $column = 'c' . ((int) mb_substr($columns[$order - 1], 1) + 1);
        $this->assertColumn($column);

        return ['column' => $column, 'order' => $order];
    }

    public function addFieldColumn(string $table, string $column, int $type): void
    {
        $this->assertTable($table);
        $this->assertColumn($column);
        $columnType = self::COLUMN_TYPES[$type] ?? throw new InvalidArgumentException('Invalid custom field type');

        $connection = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        $connection->exec("ALTER TABLE `$table` ADD `$column` $columnType DEFAULT NULL");
    }

    public function createGroupPropertyTable(int $groupId): void
    {
        Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME)->exec(
            "CREATE TABLE IF NOT EXISTS groupprop_$groupId (
                per_ID mediumint(8) unsigned NOT NULL default '0',
                PRIMARY KEY (per_ID),
                UNIQUE KEY per_ID (per_ID)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function dropGroupPropertyTable(int $groupId): void
    {
        Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME)->exec("DROP TABLE IF EXISTS groupprop_$groupId");
    }

    /**
     * Drops a value column with all its stored values, in SQL both MySQL and MariaDB accept. A
     * column that is already gone is a no-op; a missing table throws, so the caller keeps the
     * definition of values that were never dropped.
     */
    public function dropFieldColumn(string $table, string $column): void
    {
        $this->assertTable($table);
        $this->assertColumn($column);

        $connection = Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME);
        // `DROP ... IF EXISTS` for a column is MariaDB-only, so look the names up first. Both are validated above.
        $tableExists = (int) $connection->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'" // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        )->fetchColumn();
        if ($tableExists === 0) {
            throw new \RuntimeException('Custom field value table does not exist: ' . $table);
        }
        $columnExists = (int) $connection->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "' AND COLUMN_NAME = '" . $column . "'" // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        )->fetchColumn();
        if ($columnExists > 0) {
            $connection->exec('ALTER TABLE `' . $table . '` DROP COLUMN `' . $column . '`'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        }
    }

    private function replaceColumnValue(string $table, string $column, int $personId, ?int $replacement, ?ConnectionInterface $connection = null): void
    {
        $this->assertTable($table);
        $this->assertColumn($column);

        if ($table === 'person_custom') {
            // The generated person_custom table map lists only per_ID; the cN columns are added per
            // install. Register this one for the request so Criteria can bind a condition on it.
            $tableMap = Propel::getServiceContainer()
                ->getDatabaseMap(PersonCustomTableMap::DATABASE_NAME)
                ->getTable(PersonCustomTableMap::TABLE_NAME);
            if (!$tableMap->hasColumn($column)) {
                $tableMap->addColumn($column, strtoupper($column), ColumnType::INTEGER, false, null, null);
            }
        }

        $select = new Criteria(PersonCustomTableMap::DATABASE_NAME);
        $select->add($table . '.' . $column, $personId);
        $update = new Criteria(PersonCustomTableMap::DATABASE_NAME);
        $update->add($table . '.' . $column, $replacement);

        $select->doUpdate($update, $connection ?? Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME));
    }

    /**
     * @param array<string, ?string> $values column => value; NULL stores NULL
     */
    private function updateColumns(string $table, string $keyColumn, int $key, array $values, ?ConnectionInterface $con = null): void
    {
        $this->assertTable($table);

        $select = new Criteria(PersonCustomTableMap::DATABASE_NAME);
        $select->add($table . '.' . $keyColumn, $key);

        $update = new Criteria(PersonCustomTableMap::DATABASE_NAME);
        foreach ($values as $column => $value) {
            $this->assertColumn((string) $column);
            $update->add($table . '.' . $column, $value);
        }

        $select->doUpdate($update, $con ?? Propel::getWriteConnection(PersonCustomTableMap::DATABASE_NAME));
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * @return list<array{0: int, 1: string}>
     */
    private function storedValueKeys(
        ModelCriteria $fieldQuery,
        callable $columnName,
        ModelCriteria $valueQuery,
        string $idGetter,
        ?ConnectionInterface $connection,
        string $scope,
    ): array {
        $columns = [];
        foreach ($fieldQuery->find($connection) as $field) {
            $name = $columnName($field);
            if (!self::isValidColumnName($name)) {
                $this->skipField($scope, (string) $field->getName(), $name, (int) $field->getFieldSecurity());
                // This scan backs destructive removal (ImportBatchService): an incomplete
                // scan must stop the removal, not under-report the values it deletes.
                throw new InvalidArgumentException(sprintf(gettext('Stored custom field values cannot be verified while a field definition is damaged (%s). Repair or remove that definition first.'), $field->getName() !== '' ? $field->getName() : $name));
            }
            $columns[] = $name;
            $valueQuery->addAsColumn($name, $name);
        }
        if ($columns === []) {
            return [];
        }

        $keys = [];
        foreach ($valueQuery->find($connection) as $row) {
            $id = (int) $row->{$idGetter}();
            foreach ($columns as $name) {
                if (!$row->hasVirtualColumn($name)) {
                    continue;
                }
                $value = $row->getVirtualColumn($name);
                if ($value === null || trim((string) $value) === '') {
                    continue;
                }
                $keys[] = [$id, $name];
            }
        }
        usort($keys, static fn (array $left, array $right): int => $left[0] <=> $right[0] ?: strcmp($left[1], $right[1]));

        return $keys;
    }

    private function assertTable(string $table): void
    {
        if (preg_match('/\A(person_custom|family_custom|groupprop_[0-9]+)\z/', $table) !== 1) {
            throw new \InvalidArgumentException('Unknown custom field table');
        }
    }

    private function assertColumn(string $column): void
    {
        if (!self::isValidColumnName($column)) {
            throw new \InvalidArgumentException('Invalid custom field column: ' . $column);
        }
    }

    private function skipField(string $scope, string $name, string $column, int $fieldSecurity): void
    {
        $key = $scope . ':' . $column;
        if (isset($this->skippedFields[$key])) {
            return;
        }
        $this->skippedFields[$key] = ['scope' => $scope, 'name' => $name, 'column' => $column, 'fieldSecurity' => $fieldSecurity];
        LoggerUtils::getAppLogger()->warning(
            'Skipping a custom field whose stored column name is not usable; the field is not shown and its saved values are unchanged.',
            ['scope' => $scope, 'fieldName' => $name, 'column' => $column],
        );
    }

    /**
     * @return array<int, string>
     */
    private function getSecurityNames(): array
    {
        if (self::$securityNames === null) {
            self::$securityNames = [];
            foreach (ListOptionQuery::create()->filterById(5)->find() as $option) {
                self::$securityNames[$option->getOptionId()] = $option->getOptionName();
            }
        }

        return self::$securityNames;
    }
}
