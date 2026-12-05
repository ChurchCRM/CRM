<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\Location as BaseLocation;
use ChurchCRM\model\ChurchCRM\Map\LocationTableMap;
use Propel\Runtime\Map\TableMap;

/**
 * Skeleton subclass for representing a row from the 'locations' table.
 *
 * This is a table for storing all physical locations (Church Offices, Events, etc)
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Location extends BaseLocation
{
    public function toJSON(bool $includeLazyLoadColumns = true, string $keyType = TableMap::TYPE_PHPNAME): string
    {
        $data = $this->toArray($keyType, $includeLazyLoadColumns, [], true);
        // Keep the legacy event location response shape when new place-only fields are added.
        foreach (['IsActive', 'ShowAddress'] as $field) {
            unset($data[LocationTableMap::translateFieldName($field, TableMap::TYPE_PHPNAME, $keyType)]);
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
