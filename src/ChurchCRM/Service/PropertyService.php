<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Property;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\PropertyTypeQuery;
use ChurchCRM\model\ChurchCRM\Map\PropertyTableMap;
use ChurchCRM\model\ChurchCRM\Map\RecordPropertyTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Central access point for the property_pro / record2property_r2p tables.
 * Assignment lookups hide the pro_Class letter ('f' for Family, 'p' for
 * Person) so callers only pass an entity.
 */
class PropertyService
{
    public const CLASS_FAMILY = 'f';
    public const CLASS_PERSON = 'p';
    public const CLASS_GROUP = 'g';
    public const NAME_MAX_LENGTH = 200;
    public const PROMPT_MAX_LENGTH = 255;
    public const PROPERTY_SETTINGS = ['iDoNotEmailPropertyId', 'iDoNotSmsPropertyId'];

    /** @return list<int> */
    public static function protectedIds(?ConnectionInterface $connection = null): array
    {
        $query = ConfigQuery::create()->filterByName(self::PROPERTY_SETTINGS);
        if ($connection !== null) {
            $query->lockForUpdate();
        }

        return array_map(intval(...), $query->select('Value')->find($connection)->toArray());
    }

    public static function setActive(int $id, bool $active): ?Property
    {
        $connection = Propel::getWriteConnection(PropertyTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($id, $active, $connection): ?Property {
            $property = PropertyQuery::create()->filterByProId($id)->lockForUpdate()->findOne($connection);
            if ($property !== null) {
                if (!$active) {
                    self::requireUnprotected([$id], $connection);
                }
                $property->setProActive($active)->save($connection);
            }

            return $property;
        });
    }

    public static function deleteDefinition(int $id): bool
    {
        $connection = Propel::getWriteConnection(PropertyTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($id, $connection): bool {
            $property = PropertyQuery::create()->filterByProId($id)->lockForUpdate()->findOne($connection);
            if ($property === null) {
                return false;
            }
            self::deleteDefinitions([$id], $connection);

            return true;
        });
    }

    public static function deleteType(int $id): bool
    {
        $connection = Propel::getWriteConnection(PropertyTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($id, $connection): bool {
            $type = PropertyTypeQuery::create()->filterByPrtId($id)->lockForUpdate()->findOne($connection);
            if ($type === null) {
                return false;
            }
            $ids = PropertyQuery::create()->filterByProPrtId($id)->orderByProId()
                ->lockForUpdate()->select('ProId')->find($connection)->toArray();
            if ($ids !== []) {
                self::deleteDefinitions($ids, $connection);
            }
            $type->delete($connection);

            return true;
        });
    }

    private static function deleteDefinitions(array $ids, ConnectionInterface $connection): void
    {
        self::requireUnprotected($ids, $connection);
        RecordPropertyQuery::create()->filterByPropertyId($ids)->delete($connection);
        PropertyQuery::create()->filterByProId($ids)->delete($connection);
    }

    private static function requireUnprotected(array $ids, ConnectionInterface $connection): void
    {
        if (array_intersect($ids, self::protectedIds($connection)) !== []) {
            throw new \DomainException(gettext('In Use'));
        }
    }

    public static function lockActive(int $id, ConnectionInterface $connection): bool
    {
        return PropertyQuery::create()->filterByProId($id)->filterByProActive(true)
            ->lockForUpdate()->select('ProId')->findOne($connection) !== null;
    }

    public static function deleteAssignments(string $class, int $recordId, ConnectionInterface $connection): void
    {
        $propertyIds = PropertyQuery::create()
            ->filterByProClass($class)
            ->select('ProId')
            ->find($connection)
            ->toArray();
        if ($propertyIds !== []) {
            RecordPropertyQuery::create()
                ->filterByRecordId($recordId)
                ->filterByPropertyId($propertyIds)
                ->delete($connection);
        }
    }

    /**
     * RecordProperty rows assigned to the entity, with their definitions.
     *
     * @param Family|Person $entity
     */
    public static function getAssigned($entity): ObjectCollection
    {
        return RecordPropertyQuery::create()
            ->filterByRecordId($entity->getId())
            ->usePropertyQuery()
                ->filterByProClass(self::classFor($entity))
                ->orderByProName()
            ->endUse()
            ->with('Property')
            ->find();
    }

    /**
     * Active properties of the same class as the entity (master list for the picker).
     *
     * @param Family|Person $entity
     */
    public static function getActiveDefinitions($entity): ObjectCollection
    {
        return PropertyQuery::create()
            ->filterByProClass(self::classFor($entity))
            ->filterByProActive(true)
            ->orderByProName()
            ->find();
    }

    /**
     * Property types a property of the given class can be filed under.
     */
    public static function getTypes(string $class): ObjectCollection
    {
        return PropertyTypeQuery::create()
            ->filterByPrtClass($class)
            ->orderByPrtName()
            ->find();
    }

    /**
     * Counts properties and assignments for each property type.
     *
     * @param list<int> $propertyTypeIds
     * @return array<int, array{properties: int, assignments: int}>
     */
    public static function getTypeUsageCounts(array $propertyTypeIds): array
    {
        $counts = [];
        foreach ($propertyTypeIds as $propertyTypeId) {
            $counts[(int) $propertyTypeId] = ['properties' => 0, 'assignments' => 0];
        }

        if ($counts === []) {
            return $counts;
        }

        $propertyTypeIdsByPropertyId = [];
        $propertyRows = PropertyQuery::create()
            ->filterByProPrtId(array_keys($counts))
            ->select(['ProId', 'ProPrtId'])
            ->find();
        foreach ($propertyRows as $row) {
            $propertyId = (int) $row['ProId'];
            $propertyTypeId = (int) $row['ProPrtId'];
            $propertyTypeIdsByPropertyId[$propertyId] = $propertyTypeId;
            $counts[$propertyTypeId]['properties']++;
        }

        if ($propertyTypeIdsByPropertyId === []) {
            return $counts;
        }

        $assignmentRows = RecordPropertyQuery::create()
            ->filterByPropertyId(array_keys($propertyTypeIdsByPropertyId))
            ->withColumn('COUNT(*)', 'AssignmentCount')
            ->groupByPropertyId()
            ->select(['PropertyId', 'AssignmentCount'])
            ->find();
        foreach ($assignmentRows as $row) {
            $propertyTypeId = $propertyTypeIdsByPropertyId[(int) $row['PropertyId']] ?? null;
            if ($propertyTypeId !== null) {
                $counts[$propertyTypeId]['assignments'] += (int) $row['AssignmentCount'];
            }
        }

        return $counts;
    }

    /**
     * Saves a property definition when the input is valid. The property keeps its class;
     * its type must belong to the same class.
     *
     * @return array<string, string> error message per field (type, name, prompt); empty when saved
     */
    public static function saveDefinition(Property $property, int $propertyTypeId, string $name, string $description, string $prompt): array
    {
        $errors = [];
        $typeMatchesClass = PropertyTypeQuery::create()
            ->filterByPrtId($propertyTypeId)
            ->filterByPrtClass($property->getProClass())
            ->count() > 0;
        if (!$typeMatchesClass) {
            $errors['type'] = gettext('You must select a type');
        }
        if ($name === '') {
            $errors['name'] = gettext('You must enter a name');
        } elseif (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            $errors['name'] = sprintf(gettext('The name can be at most %d characters'), self::NAME_MAX_LENGTH);
        }
        if (mb_strlen($prompt) > self::PROMPT_MAX_LENGTH) {
            $errors['prompt'] = sprintf(gettext('The prompt can be at most %d characters'), self::PROMPT_MAX_LENGTH);
        }
        if ($errors !== []) {
            return $errors;
        }

        $property
            ->setProPrtId($propertyTypeId)
            ->setProName($name)
            ->setProDescription($description)
            ->setProPrompt($prompt)
            ->save();

        return [];
    }

    /**
     * Creates one property of the given class and type per line of text, with an empty
     * description and prompt. Blank lines, names longer than NAME_MAX_LENGTH and names
     * already used in the class (ignoring case), in the text or in the database, are skipped.
     *
     * @throws \InvalidArgumentException when the type does not belong to the class
     *
     * @return array{created: int, skipped: int}
     */
    public static function createMany(string $class, int $propertyTypeId, string $text): array
    {
        $typeMatchesClass = PropertyTypeQuery::create()
            ->filterByPrtId($propertyTypeId)
            ->filterByPrtClass($class)
            ->count() > 0;
        if (!$typeMatchesClass) {
            throw new \InvalidArgumentException(gettext('You must select a type'));
        }

        $taken = [];
        foreach (PropertyQuery::create()->filterByProClass($class)->select('ProName')->find() as $existingName) {
            $taken[mb_strtolower((string) $existingName)] = true;
        }

        $created = 0;
        $skipped = 0;
        $connection = Propel::getWriteConnection(PropertyTableMap::DATABASE_NAME);
        $connection->transaction(function () use ($class, $propertyTypeId, $text, $connection, &$taken, &$created, &$skipped): void {
            foreach (preg_split('/\R/u', $text) as $line) {
                $name = InputUtils::sanitizeText($line);
                $key = mb_strtolower($name);
                if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH || isset($taken[$key])) {
                    $skipped++;
                    continue;
                }
                (new Property())
                    ->setProClass($class)
                    ->setProPrtId($propertyTypeId)
                    ->setProName($name)
                    ->setProDescription('')
                    ->setProPrompt('')
                    ->save($connection);
                $taken[$key] = true;
                $created++;
            }
        });

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Assigns a person property to each person who does not already have it.
     * An existing assignment is left as it is, including its value. People who
     * do not exist are ignored.
     *
     * @param list<int|string> $personIds
     *
     * @return array{assigned: int, alreadyHad: int}
     *
     * @throws \InvalidArgumentException when the property is missing or is not a person property
     */
    public static function assignToPeople(int $propertyId, array $personIds, string $value): array
    {
        $property = self::requirePersonProperty($propertyId);
        $personIds = self::normalizePersonIds($personIds);
        if ($personIds === []) {
            return ['assigned' => 0, 'alreadyHad' => 0];
        }

        $storedValue = self::valueForAssignment($property, $value);
        $connection = Propel::getWriteConnection(RecordPropertyTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($connection, $property, $personIds, $storedValue): array {
            PersonDeletionService::lockPeople($personIds, $connection);
            $existingPeople = self::existingPersonIds($personIds, $connection);
            if ($existingPeople === []) {
                return ['assigned' => 0, 'alreadyHad' => 0];
            }

            $alreadyHadIds = self::peopleWithProperty((int) $property->getProId(), $existingPeople, $connection);
            $assigned = 0;
            foreach ($existingPeople as $personId) {
                if (isset($alreadyHadIds[$personId])) {
                    continue;
                }
                (new RecordProperty())
                    ->setPropertyId($property->getProId())
                    ->setRecordId($personId)
                    ->setPropertyValue($storedValue)
                    ->save($connection);
                $assigned++;
            }

            return ['assigned' => $assigned, 'alreadyHad' => count($alreadyHadIds)];
        });
    }

    /**
     * Removes a person property from each person who has it. Duplicate assignment
     * rows for the same person are removed together and counted once. People who
     * do not exist are ignored.
     *
     * @param list<int|string> $personIds
     *
     * @return array{removed: int, didNotHave: int}
     *
     * @throws \InvalidArgumentException when the property is missing or is not a person property
     */
    public static function removeFromPeople(int $propertyId, array $personIds): array
    {
        $property = self::requirePersonProperty($propertyId);
        $personIds = self::normalizePersonIds($personIds);
        if ($personIds === []) {
            return ['removed' => 0, 'didNotHave' => 0];
        }

        $connection = Propel::getWriteConnection(RecordPropertyTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($connection, $property, $personIds): array {
            PersonDeletionService::lockPeople($personIds, $connection);
            $existingPeople = self::existingPersonIds($personIds, $connection);
            if ($existingPeople === []) {
                return ['removed' => 0, 'didNotHave' => 0];
            }

            $hadIds = self::peopleWithProperty((int) $property->getProId(), $existingPeople, $connection);
            if ($hadIds !== []) {
                RecordPropertyQuery::create()
                    ->filterByPropertyId($property->getProId())
                    ->filterByRecordId(array_keys($hadIds), Criteria::IN)
                    ->delete($connection);
            }

            $removed = count($hadIds);

            return ['removed' => $removed, 'didNotHave' => count($existingPeople) - $removed];
        });
    }

    /**
     * @throws \InvalidArgumentException when the property is missing or is not a person property
     */
    private static function requirePersonProperty(int $propertyId): Property
    {
        $property = PropertyQuery::create()->findPk($propertyId);
        if (!$property instanceof Property || $property->getProClass() !== self::CLASS_PERSON) {
            throw new \InvalidArgumentException(gettext('Choose a person property'));
        }

        return $property;
    }

    /**
     * A property with no prompt stores an empty value. A prompted property stores
     * the sanitized text, or N/A when that text is empty — the same rule as assigning
     * the property to one person.
     */
    private static function valueForAssignment(Property $property, string $value): string
    {
        if (trim((string) $property->getProPrompt()) === '') {
            return '';
        }

        $value = InputUtils::sanitizeText($value);

        return $value === '' ? 'N/A' : $value;
    }

    /**
     * @param list<int|string> $personIds
     *
     * @return list<int>
     */
    private static function normalizePersonIds(array $personIds): array
    {
        $ids = [];
        foreach ($personIds as $personId) {
            if (is_numeric($personId) && (int) $personId > 0) {
                $ids[(int) $personId] = (int) $personId;
            }
        }

        return array_values($ids);
    }

    /**
     * @param list<int> $personIds
     *
     * @return list<int>
     */
    private static function existingPersonIds(array $personIds, ConnectionInterface $connection): array
    {
        if ($personIds === []) {
            return [];
        }

        $rows = PersonQuery::create()
            ->filterById($personIds, Criteria::IN)
            ->select('Id')
            ->find($connection);

        $ids = [];
        foreach ($rows as $row) {
            $id = self::intFromColumn($row);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Distinct people among $personIds who have the property, including when more
     * than one assignment row was stored for the same person.
     *
     * @param list<int> $personIds
     *
     * @return array<int, true>
     */
    private static function peopleWithProperty(int $propertyId, array $personIds, ConnectionInterface $connection): array
    {
        if ($personIds === []) {
            return [];
        }

        $rows = RecordPropertyQuery::create()
            ->filterByPropertyId($propertyId)
            ->filterByRecordId($personIds, Criteria::IN)
            ->select('RecordId')
            ->distinct()
            ->find($connection);

        $people = [];
        foreach ($rows as $row) {
            $id = self::intFromColumn($row);
            if ($id > 0) {
                $people[$id] = true;
            }
        }

        return $people;
    }

    private static function intFromColumn(mixed $value): int
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return (int) $value;
    }

    /**
     * @param Family|Person $entity
     */
    private static function classFor($entity): string
    {
        if ($entity instanceof Family) {
            return self::CLASS_FAMILY;
        }
        if ($entity instanceof Person) {
            return self::CLASS_PERSON;
        }
        throw new \InvalidArgumentException('Properties are only supported for Family and Person entities');
    }
}
