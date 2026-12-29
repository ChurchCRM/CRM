<?php

namespace ChurchCRM\model\ChurchCRM;

use DateTimeImmutable;
use Propel\Runtime\ActiveQuery\PropelQuery;
use Propel\Runtime\Propel;

/**
 * Stored geocode of a Family or Person address.
 *
 * Coordinates set: found. No coordinates with GeocodeTriedAt set: tried, no match.
 * Neither: never tried. A provider that could not answer records nothing, so the row stays untried.
 */
trait GeocodedAddress
{
    public const GEOCODE_FOUND = 'found';
    public const GEOCODE_NOT_FOUND = 'not_found';
    public const GEOCODE_UNTRIED = 'untried';

    public function hasLatitudeAndLongitude(): bool
    {
        return !empty($this->getLatitude()) && !empty($this->getLongitude());
    }

    public function getGeocodeStatus(): string
    {
        if ($this->hasLatitudeAndLongitude()) {
            return self::GEOCODE_FOUND;
        }

        return $this->getGeocodeTriedAt() === null ? self::GEOCODE_UNTRIED : self::GEOCODE_NOT_FOUND;
    }

    /** @param array{Latitude: float|int|string, Longitude: float|int|string}|null $coordinates null records "tried, no match" */
    public function recordGeocode(?array $coordinates): void
    {
        $this->setLatitude($coordinates['Latitude'] ?? null);
        $this->setLongitude($coordinates['Longitude'] ?? null);
        $this->setGeocodeTriedAt(new DateTimeImmutable());
    }

    /**
     * Stores a lookup's answer, unless the address or coordinates changed while the service was asked:
     * a lookup can take seconds, and a later save must win over an answer for the old address.
     *
     * @param array{Latitude: float|int|string, Longitude: float|int|string}|null $coordinates null records "tried, no match"
     * @return bool false when the record changed or is gone and nothing was stored
     */
    public function storeGeocodeIfUnchanged(?array $coordinates): bool
    {
        $connection = Propel::getWriteConnection($this->buildPkeyCriteria()->getDbName());

        return $connection->transaction(function () use ($connection, $coordinates): bool {
            $stored = PropelQuery::from(self::class)
                ->select(['Address1', 'Address2', 'City', 'State', 'Zip', 'Country', 'Latitude', 'Longitude'])
                ->filterByPrimaryKey($this->getPrimaryKey())
                ->lockForUpdate()
                ->findOne($connection);
            if ($stored === null) {
                return false;
            }
            foreach ($stored as $column => $value) {
                $current = $this->getByName($column);
                $same = in_array($column, ['Latitude', 'Longitude'], true)
                    ? (float) $value === (float) $current
                    : trim((string) $value) === trim((string) $current);
                if (!$same) {
                    return false;
                }
            }

            $this->recordGeocode($coordinates);
            $this->saveWithoutUpdateNote($connection);

            return true;
        });
    }

    /** Back to untried when an address column changed and the caller set no geocode column itself. */
    protected function forgetGeocodeOnAddressChange(array $addressColumns, array $geocodeColumns): void
    {
        $touched = static fn (array $columns, self $row): bool => array_reduce(
            $columns,
            static fn (bool $any, string $column): bool => $any || $row->isColumnModified($column),
            false,
        );

        if ($touched($addressColumns, $this) && !$touched($geocodeColumns, $this)) {
            $this->setLatitude(null);
            $this->setLongitude(null);
            $this->setGeocodeTriedAt(null);
        }
    }
}
