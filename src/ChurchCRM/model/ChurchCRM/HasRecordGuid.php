<?php

namespace ChurchCRM\model\ChurchCRM;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;
use Ramsey\Uuid\Uuid;

trait HasRecordGuid
{
    private bool $exportingRecord = false;

    public function preInsert(?ConnectionInterface $con = null): bool
    {
        $this->setGuid(Uuid::uuid4()->toString());

        return parent::preInsert($con);
    }

    public function getGuid(?ConnectionInterface $con = null): ?string
    {
        // Array exports leave the GUID lazy, including on older upgrade schemas.
        return $this->exportingRecord ? null : parent::getGuid($con);
    }

    /**
     * The GUID for photo file names, or null when it cannot be read, for example on a
     * schema from before the GUID columns while an upgrade runs.
     */
    protected function getGuidForPhoto(): ?string
    {
        try {
            return $this->getGuid();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * One query for the GUIDs a list will use as photo file names.
     * Guid is left out of the list SELECT, so each getPhoto() would read it alone.
     *
     * @param iterable<self> $records
     */
    public static function loadPhotoGuids(iterable $records): void
    {
        $byId = [];
        foreach ($records as $record) {
            $id = (int) $record->getId();
            if ($id > 0) {
                $byId[$id] = $record;
            }
        }
        if ($byId === []) {
            return;
        }

        $queryClass = static::class . 'Query';
        try {
            $rows = $queryClass::create()
                ->filterById(array_keys($byId), Criteria::IN)
                ->select(['Id', 'Guid'])
                ->find();
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $record = $byId[(int) ($row['Id'] ?? 0)] ?? null;
            if ($record === null) {
                continue;
            }
            $guid = $row['Guid'] ?? null;
            $record->rememberPhotoGuid(is_string($guid) ? $guid : null);
        }
    }

    private function rememberPhotoGuid(?string $guid): void
    {
        $field = strtolower(static::TABLE_MAP::translateFieldName(
            'Guid',
            TableMap::TYPE_PHPNAME,
            TableMap::TYPE_FIELDNAME,
        ));
        $this->{$field} = $guid;
        $this->{$field . '_isLoaded'} = true;
    }

    protected function setGuid($value): static
    {
        if ($this->isNew()) {
            parent::setGuid($value);
        }

        return $this;
    }

    protected function exportWithoutGuid(string $keyType, bool $includeLazyLoadColumns, array $alreadyDumpedObjects, bool $includeForeignObjects): array
    {
        $wasExporting = $this->exportingRecord;
        $this->exportingRecord = true;
        try {
            $array = parent::toArray($keyType, $includeLazyLoadColumns, $alreadyDumpedObjects, $includeForeignObjects);
        } finally {
            $this->exportingRecord = $wasExporting;
        }
        unset($array[static::TABLE_MAP::translateFieldName('Guid', TableMap::TYPE_PHPNAME, $keyType)]);

        return $array;
    }
}
