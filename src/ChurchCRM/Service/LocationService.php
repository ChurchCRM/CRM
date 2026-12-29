<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\Location;
use ChurchCRM\model\ChurchCRM\LocationQuery;
use ChurchCRM\model\ChurchCRM\Map\EventTableMap;
use ChurchCRM\model\ChurchCRM\Map\LocationTableMap;
use ChurchCRM\Utils\InputUtils;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

final class LocationService
{
    private const array TEXT_FIELDS = [
        'Name' => [256, false],
        'Address' => [255, false],
        'City' => [255, false],
        'State' => [45, false],
        'Zip' => [45, false],
        'Country' => [45, false],
        'Phone' => [45, true],
        'Email' => [255, true],
        'Timezone' => [45, true],
    ];

    public function list(bool $activeOnly = false): array
    {
        $query = LocationQuery::create()->orderByLocationName()->orderByLocationId();
        if ($activeOnly) {
            $query->filterByIsActive(true);
        }
        $locations = $query->find()->getArrayCopy('LocationId');
        $usage = $this->usage(array_keys($locations));
        $result = [];
        foreach ($locations as $id => $location) {
            $result[] = $this->describe($location, $usage[$id] ?? []);
        }
        usort($result, static fn (array $left, array $right): int => $right['UseCount'] <=> $left['UseCount']);

        return $result;
    }

    /** Active places for an event picker: id and name only, so a hidden address never leaves. */
    public function pickerList(): array
    {
        return array_map(
            static fn (array $place): array => ['Id' => $place['Id'], 'Name' => $place['Name']],
            $this->list(true)
        );
    }

    /**
     * Loads the places of these events in one query. Propel's instance pool then
     * serves each event's getLocation() without a query of its own.
     *
     * @param iterable<Event> $events
     */
    public function preloadPlaces(iterable $events): void
    {
        $ids = [];
        foreach ($events as $event) {
            $id = (int) $event->getLocationId();
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids !== []) {
            LocationQuery::create()->findPks(array_values($ids));
        }
    }

    public function get(int $id): ?array
    {
        $location = LocationQuery::create()->findPk($id);

        return $location === null ? null : $this->describe($location, $this->usage([$id])[$id] ?? []);
    }

    public function create(array $input): array
    {
        $location = new Location();
        $location->setLocationType(0);
        $this->apply($location, $input);
        $location->save();

        return $this->describe($location);
    }

    public function update(int $id, array $input): ?array
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(LocationTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($connection, $id, $input): ?array {
            $location = $this->lock($id, $connection);
            if ($location === null) {
                return null;
            }
            $this->apply($location, $input);
            $location->save($connection);

            return $this->describe($location, $this->usage([$id], $connection)[$id] ?? []);
        });
    }

    public function delete(int $id): bool
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(LocationTableMap::DATABASE_NAME);

        return $connection->transaction(function () use ($connection, $id): bool {
            $location = $this->lock($id, $connection);
            if ($location === null) {
                return false;
            }
            $count = (int) ($this->usage([$id], $connection)[$id]['UseCount'] ?? 0);
            if ($count > 0) {
                throw new DomainException(sprintf(gettext('Used by %d records. Deactivate it instead, or reassign them first.'), $count));
            }
            $location->delete($connection);

            return true;
        });
    }

    private function lock(int $id, ConnectionInterface $connection): ?Location
    {
        // Hydrate from the locked row even when the place was read earlier.
        LocationTableMap::removeInstanceFromPool($id);

        return LocationQuery::create()->filterByLocationId($id)->lockForUpdate()->findOne($connection);
    }

    private function usage(array $ids, ?ConnectionInterface $connection = null): array
    {
        if ($ids === []) {
            return [];
        }

        // Each feature that stores a place reference contributes its stored rows here.
        $rows = EventQuery::create()
            ->filterByLocationId($ids)
            ->groupByLocationId()
            ->select(['LocationId'])
            ->addAsColumn('UseCount', 'COUNT(*)')
            ->addAsColumn('LastUsedAt', 'MAX(' . EventTableMap::COL_EVENT_START . ')')
            ->find($connection);

        return $rows->getArrayCopy('LocationId');
    }

    /**
     * @param array<string, mixed> $usage
     */
    private function describe(Location $location, array $usage = []): array
    {
        return [
            'Id' => $location->getLocationId(),
            'Name' => $location->getLocationName(),
            'Address' => $location->getLocationAddress(),
            'City' => $location->getLocationCity(),
            'State' => $location->getLocationState(),
            'Zip' => $location->getLocationZip(),
            'Country' => $location->getLocationCountry(),
            'Phone' => $location->getLocationPhone(),
            'Email' => $location->getLocationEmail(),
            'Timezone' => $location->getLocationTimzezone(),
            'IsActive' => $location->getIsActive(),
            'ShowAddress' => $location->getShowAddress(),
            'UseCount' => (int) ($usage['UseCount'] ?? 0),
            'LastUsedAt' => $usage['LastUsedAt'] ?? null,
        ];
    }

    private function apply(Location $location, array $input): void
    {
        $fields = [];
        foreach (self::TEXT_FIELDS as $field => [$limit, $nullable]) {
            if (!$location->isNew() && !array_key_exists($field, $input)) {
                continue;
            }
            $value = array_key_exists($field, $input) ? $input[$field] : ($nullable ? null : '');
            if ($nullable && $value === null) {
                $fields[$field] = null;
                continue;
            }
            if (!is_string($value) || mb_strlen(trim($value)) > $limit) {
                throw new InvalidArgumentException(sprintf(gettext('%1$s must be text of at most %2$d characters.'), $field, $limit));
            }
            $value = trim(InputUtils::sanitizeText($value));
            $fields[$field] = $nullable && $value === '' ? null : $value;
        }

        if (($fields['Name'] ?? $location->getLocationName()) === '') {
            throw new InvalidArgumentException(gettext('Enter a place name.'));
        }
        if (isset($fields['Email']) && !filter_var($fields['Email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(gettext('Please enter a valid email address'));
        }
        if (isset($fields['Timezone']) && !in_array($fields['Timezone'], DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException(gettext('Choose a valid time zone.'));
        }
        foreach (['IsActive', 'ShowAddress'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if (!is_bool($input[$field])) {
                throw new InvalidArgumentException(sprintf(gettext('%s must be true or false.'), $field));
            }
            $fields[$field] = $input[$field];
        }
        foreach ($fields as $field => $value) {
            $column = match ($field) {
                'IsActive', 'ShowAddress' => $field,
                'Timezone' => 'LocationTimzezone',
                default => 'Location' . $field,
            };
            $location->setByName($column, $value);
        }
    }
}
