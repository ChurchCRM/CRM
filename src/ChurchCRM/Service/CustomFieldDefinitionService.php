<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\FamilyCustomMaster;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyCustomMasterTableMap;
use ChurchCRM\model\ChurchCRM\Map\FamilyCustomTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonCustomMasterTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonCustomTableMap;
use ChurchCRM\model\ChurchCRM\PersonCustomMaster;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * Defines, orders and removes person and family custom fields.
 *
 * A definition is a `person_custom_master` / `family_custom_master` row keyed by its value
 * column name (`c1`, `c2`, ...). Its values live in that column of `person_custom` /
 * `family_custom`, so removing a definition also drops the column. Display order is a
 * contiguous 1..N sequence.
 */
class CustomFieldDefinitionService
{
    public const DIRECTIONS = ['up', 'down'];

    private const int GROUP_MEMBER_TYPE_ID = 9;

    private const int CUSTOM_LIST_TYPE_ID = 12;

    // List ids 0-9 are reserved for the built-in lists.
    private const int LAST_RESERVED_LIST_ID = 9;

    /**
     * @param string $recordType 'person' or 'family'
     */
    public function find(string $recordType, string $field): PersonCustomMaster|FamilyCustomMaster|null
    {
        return match ($recordType) {
            'person' => PersonCustomMasterQuery::create()->findPk($field),
            'family' => FamilyCustomMasterQuery::create()->findPk($field),
            default => throw new \InvalidArgumentException('Unknown custom field record type: ' . $recordType),
        };
    }

    /**
     * Adds a person custom field and its value column. A custom drop-down field also gets a
     * new list with one example option. An unknown type adds nothing.
     *
     * @return string|null why the name was refused
     */
    public function addPersonField(string $name, int $typeId, int $fieldSecurity): ?string
    {
        $name = InputUtils::sanitizeText($name);
        if ($name === '') {
            return gettext('You must enter a name');
        }
        if (!isset(CustomFieldService::COLUMN_TYPES[$typeId])) {
            return null;
        }
        if (PersonCustomMasterQuery::create()->filterByName($name)->count() > 0) {
            return gettext('That field name already exists.');
        }

        $customFieldService = new CustomFieldService();
        ['column' => $column, 'order' => $order] = $customFieldService->getNextFieldColumn(PersonCustomTableMap::TABLE_NAME);
        $customFieldService->addFieldColumn(PersonCustomTableMap::TABLE_NAME, $column, $typeId);

        (new PersonCustomMaster())
            ->setOrder($order)
            ->setId($column)
            ->setName($name)
            ->setSpecial($typeId === self::CUSTOM_LIST_TYPE_ID ? $this->createOptionList() : null)
            ->setFieldSecurity($fieldSecurity)
            ->setTypeId($typeId)
            ->save();

        return null;
    }

    /**
     * True for a Person from Group field that still has no group (never chosen, or the group was
     * deleted) and whose name and security the administrator left unchanged. Such a field is not
     * saved and does not block the save; editing it, or clearing a group that exists, still does.
     *
     * @param array{name: string, fieldSecurity: int, special?: int} $values submitted, name already sanitized
     */
    private function isUntouchedWithoutGroup(array $values, int $storedGroupId, string $storedName, int $storedSecurity): bool
    {
        if (($values['special'] ?? null) !== 0) {
            return false;
        }
        if ($storedGroupId > 0 && GroupQuery::create()->findPk($storedGroupId) !== null) {
            return false;
        }

        return $values['name'] === $storedName && $values['fieldSecurity'] === $storedSecurity;
    }

    /**
     * Saves the name, security option and group of the submitted person custom fields.
     * Nothing is saved when any of them is refused. A Person from Group field with no group is
     * left as it is when the administrator did not change it, so it does not block other edits.
     *
     * @param array<string, array{name: string, fieldSecurity: int, special?: int}> $submitted keyed by field id
     *
     * @return array<string, array{name?: string, special?: string}> errors keyed by field id
     */
    public function savePersonFields(array $submitted): array
    {
        $changes = [];
        $errors = [];
        foreach (PersonCustomMasterQuery::create()->orderByOrder()->find() as $field) {
            $id = $field->getId();
            if (!isset($submitted[$id])) {
                continue;
            }
            $values = $submitted[$id];
            if ((int) $field->getTypeId() !== self::GROUP_MEMBER_TYPE_ID) {
                unset($values['special']);
            }
            $values['name'] = InputUtils::sanitizeText($values['name']);
            if ($this->isUntouchedWithoutGroup($values, (int) $field->getSpecial(), (string) $field->getName(), (int) $field->getFieldSecurity())) {
                continue;
            }
            if ($values['name'] === '') {
                $errors[$id]['name'] = gettext('You must enter a name');
            }
            if (($values['special'] ?? null) === 0) {
                $errors[$id]['special'] = gettext('You must select a group.');
            }
            $changes[] = [$field, $values];
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach ($changes as [$field, $values]) {
            $field->setName($values['name'])->setFieldSecurity($values['fieldSecurity']);
            if (isset($values['special'])) {
                $field->setSpecial($values['special']);
            }
            $field->save();
        }

        return [];
    }

/**
     * Adds a family custom field and its value column. A custom drop-down field also gets a
     * new list with one example option. An unknown type adds nothing.
     *
     * @return string|null why the name was refused
     */
    public function addFamilyField(string $name, int $typeId, int $fieldSecurity): ?string
    {
        $name = InputUtils::sanitizeText($name);
        if ($name === '') {
            return gettext('You must enter a name');
        }
        if (!isset(CustomFieldService::COLUMN_TYPES[$typeId])) {
            return null;
        }
        if (FamilyCustomMasterQuery::create()->filterByName($name)->count() > 0) {
            return gettext('That field name already exists.');
        }

        $customFieldService = new CustomFieldService();
        ['column' => $column, 'order' => $order] = $customFieldService->getNextFieldColumn(FamilyCustomTableMap::TABLE_NAME);
        $customFieldService->addFieldColumn(FamilyCustomTableMap::TABLE_NAME, $column, $typeId);

        (new FamilyCustomMaster())
            ->setOrder($order)
            ->setField($column)
            ->setName($name)
            ->setCustomSpecial($typeId === self::CUSTOM_LIST_TYPE_ID ? $this->createOptionList() : null)
            ->setFieldSecurity($fieldSecurity)
            ->setTypeId($typeId)
            ->save();

        return null;
    }

    /**
     * Saves the name, security option and group of the submitted family custom fields.
     * Nothing is saved when any of them is refused. A Person from Group field with no group is
     * left as it is when the administrator did not change it, so it does not block other edits.
     *
     * @param array<string, array{name: string, fieldSecurity: int, special?: int}> $submitted keyed by field id
     *
     * @return array<string, array{name?: string, special?: string}> errors keyed by field id
     */
    public function saveFamilyFields(array $submitted): array
    {
        $changes = [];
        $errors = [];
        foreach (FamilyCustomMasterQuery::create()->orderByOrder()->find() as $field) {
            $id = (string) $field->getPrimaryKey();
            if (!isset($submitted[$id])) {
                continue;
            }
            $values = $submitted[$id];
            if ((int) $field->getTypeId() !== self::GROUP_MEMBER_TYPE_ID) {
                unset($values['special']);
            }
            $values['name'] = InputUtils::sanitizeText($values['name']);
            if ($this->isUntouchedWithoutGroup($values, (int) $field->getCustomSpecial(), (string) $field->getName(), (int) $field->getFieldSecurity())) {
                continue;
            }
            if ($values['name'] === '') {
                $errors[$id]['name'] = gettext('You must enter a name');
            }
            if (($values['special'] ?? null) === 0) {
                $errors[$id]['special'] = gettext('You must select a group.');
            }
            $changes[] = [$field, $values];
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach ($changes as [$field, $values]) {
            $field->setName($values['name'])->setFieldSecurity($values['fieldSecurity']);
            if (isset($values['special'])) {
                $field->setCustomSpecial($values['special']);
            }
            $field->save();
        }

        return [];
    }

    /**
     * Swaps a field with the one directly above ('up') or below ('down') it.
     *
     * The definition row is re-read under a write lock inside the transaction:
     * the object passed in may have been fetched before a concurrent move
     * changed its order, and the neighbour lookup must use the current order,
     * not the stale in-memory one. Propel's instance pool would hand the
     * locked re-read back as the object already in memory without hydrating
     * it, so the definition is dropped from the pool first. Locking both
     * rows serializes concurrent moves on the same pair, so two swaps cannot
     * interleave and duplicate an order (#11602).
     *
     * @return bool false when no field sits in that direction
     */
    public function move(PersonCustomMaster|FamilyCustomMaster $definition, string $direction): bool
    {
        if (!in_array($direction, self::DIRECTIONS, true)) {
            throw new \InvalidArgumentException('Direction must be "up" or "down"');
        }

        $connection = Propel::getWriteConnection($this->valuesTableMap($definition)::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            // Drop the definition from Propel's instance pool first: without
            // this, the locked re-read below returns the pooled object as-is
            // and getOrder() still reports the order from before the lock.
            $this->definitionTableMap($definition)::removeInstanceFromPool($definition);
            $current = $this->createQuery($definition)
                ->filterByPrimaryKey($definition->getPrimaryKey())
                ->lockForUpdate()
                ->findOne($connection);
            if ($current === null) {
                $connection->rollBack();

                return false;
            }

            $order = (int) $current->getOrder();
            $neighbourOrder = $direction === 'up' ? $order - 1 : $order + 1;
            $neighbour = $this->createQuery($definition)
                ->filterByOrder($neighbourOrder)
                ->lockForUpdate()
                ->findOne($connection);
            if ($neighbour === null) {
                $connection->rollBack();

                return false;
            }

            $neighbour->setOrder($order)->save($connection);
            $current->setOrder($neighbourOrder)->save($connection);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        // Keep the object the caller holds in step with the row just moved,
        // as the previous implementation did by saving through it.
        $definition->setOrder($neighbourOrder);

        return true;
    }

    /**
     * Repairs a definition whose stored column name is not a `cN` value: renames it to the next
     * free `cN`, adds that column to the values table and, when the old column physically exists
     * there, copies its values across. The old column stays in place. A failure leaves the
     * definition as it was.
     *
     * @return array{column: string, carriedOver: bool} the new column, and whether stored values were copied
     */
    public function repair(PersonCustomMaster|FamilyCustomMaster $definition): array
    {
        $oldColumn = (string) $definition->getPrimaryKey();
        if (CustomFieldService::isValidColumnName($oldColumn)) {
            throw new \InvalidArgumentException('The custom field is not damaged: ' . $oldColumn);
        }

        $isPerson = $definition instanceof PersonCustomMaster;
        $valuesMap = $this->valuesTableMap($definition);
        $definitionMap = $this->definitionTableMap($definition);
        $table = $valuesMap::TABLE_NAME;
        $masterTable = $definitionMap::TABLE_NAME;
        $fieldColumn = $isPerson ? 'custom_Field' : 'fam_custom_Field';
        $connection = Propel::getWriteConnection($valuesMap::DATABASE_NAME);

        $physical = $connection->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(\PDO::FETCH_COLUMN);
        $highest = 0;
        foreach ($physical as $name) {
            if (preg_match('/\Ac([0-9]+)\z/i', (string) $name, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }
        foreach ($this->createQuery($definition)->find() as $other) {
            if (preg_match('/\Ac([0-9]+)\z/i', (string) $other->getPrimaryKey(), $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }
        $newColumn = 'c' . ($highest + 1);

        $oldPhysical = null;
        foreach ($physical as $name) {
            if ((string) $name === $oldColumn) {
                $oldPhysical = (string) $name;
                break;
            }
        }

        (new CustomFieldService())->addFieldColumn($table, $newColumn, (int) $definition->getTypeId());
        try {
            if ($oldPhysical !== null) {
                $quotedOld = '`' . str_replace('`', '``', $oldPhysical) . '`';
                $connection->exec('UPDATE `' . $table . '` SET `' . $newColumn . '` = ' . $quotedOld); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
            }
            $statement = $connection->prepare('UPDATE `' . $masterTable . '` SET `' . $fieldColumn . '` = ? WHERE `' . $fieldColumn . '` = ?'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
            $statement->execute([$newColumn, $oldColumn]);
        } catch (\Throwable $e) {
            $connection->exec('ALTER TABLE `' . $table . '` DROP COLUMN `' . $newColumn . '`'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
            throw $e;
        }
        $definitionMap::removeInstanceFromPool($definition);

        return ['column' => $newColumn, 'carriedOver' => $oldPhysical !== null];
    }

    /**
     * Removes a field: its list options (custom drop-down fields), its value column with all
     * stored values, and its definition. The fields after it move up one place.
     */
    public function delete(PersonCustomMaster|FamilyCustomMaster $definition): void
    {
        $column = (string) $definition->getPrimaryKey();
        if (preg_match('/^c\d+$/', $column) !== 1) {
            throw new \InvalidArgumentException('Invalid custom field column: ' . $column);
        }

        if ((int) $definition->getTypeId() === self::CUSTOM_LIST_TYPE_ID) {
            $listId = $definition instanceof PersonCustomMaster ? $definition->getSpecial() : $definition->getCustomSpecial();
            ListOptionQuery::create()->filterById((int) $listId)->delete();
        }

        // MySQL commits DDL implicitly, so the column goes first: a failed DROP leaves the
        // definition in place rather than a column of values no definition points to.
        $tableMap = $this->valuesTableMap($definition);
        $connection = Propel::getWriteConnection($tableMap::DATABASE_NAME);
        // `DROP ... IF EXISTS` for a column is MariaDB-only syntax: MySQL rejects it
        // with a 1064 syntax error. Check information_schema first, then issue
        // a plain DROP COLUMN, which both servers accept. The table name is a class
        // constant and $column is validated against /^c\d+$/ above.
        $tableExists = (int) $connection->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $tableMap::TABLE_NAME . "'" // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        )->fetchColumn();
        if ($tableExists === 0) {
            // A missing value table is a failure, not an already-dropped column:
            // throwing here leaves the definition in place (the DROP-first ordering
            // above), instead of silently deleting a definition whose values were
            // never dropped. A missing column on an existing table stays a no-op.
            throw new \RuntimeException('Custom field value table does not exist: ' . $tableMap::TABLE_NAME);
        }
        $columnExists = (int) $connection->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $tableMap::TABLE_NAME . "' AND COLUMN_NAME = '" . $column . "'" // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        )->fetchColumn();
        if ($columnExists > 0) {
            $connection->exec('ALTER TABLE `' . $tableMap::TABLE_NAME . '` DROP COLUMN `' . $column . '`'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
        }

        $order = (int) $definition->getOrder();
        $definition->delete($connection);

        $laterFields = $this->createQuery($definition)
            ->filterByOrder($order, Criteria::GREATER_THAN)
            ->orderByOrder()
            ->find($connection);
        foreach ($laterFields as $laterField) {
            $laterField->setOrder((int) $laterField->getOrder() - 1)->save($connection);
        }
    }

    private function createOptionList(): int
    {
        $lastList = ListOptionQuery::create()->orderById(Criteria::DESC)->findOne();
        $listId = max((int) ($lastList?->getId() ?? 0), self::LAST_RESERVED_LIST_ID) + 1;

        (new ListOption())
            ->setId($listId)
            ->setOptionId(1)
            ->setOptionSequence(1)
            ->setOptionName(gettext('Default Option'))
            ->save();

        return $listId;
    }

    private function createQuery(PersonCustomMaster|FamilyCustomMaster $definition): PersonCustomMasterQuery|FamilyCustomMasterQuery
    {
        return $definition instanceof PersonCustomMaster
            ? PersonCustomMasterQuery::create()
            : FamilyCustomMasterQuery::create();
    }

    /**
     * @return class-string<PersonCustomMasterTableMap|FamilyCustomMasterTableMap>
     */
    private function definitionTableMap(PersonCustomMaster|FamilyCustomMaster $definition): string
    {
        return $definition instanceof PersonCustomMaster ? PersonCustomMasterTableMap::class : FamilyCustomMasterTableMap::class;
    }

    /**
     * @return class-string<PersonCustomTableMap|FamilyCustomTableMap>
     */
    private function valuesTableMap(PersonCustomMaster|FamilyCustomMaster $definition): string
    {
        return $definition instanceof PersonCustomMaster ? PersonCustomTableMap::class : FamilyCustomTableMap::class;
    }
}
