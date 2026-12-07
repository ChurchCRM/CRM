<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\dto\Photo;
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
     * The record's Photo. When the GUID read succeeds (loaded by loadPhotoGuids or lazily
     * here), an empty value is trusted, so Photo does not query it a second time.
     */
    protected function newPhoto(string $photoType): Photo
    {
        try {
            $guid = $this->getGuid();
            $known = !$this->exportingRecord;
        } catch (\Throwable $e) {
            $guid = null;
            $known = false;
        }

        return new Photo($photoType, (int) $this->getId(), $guid, $known);
    }

    /**
     * One query for the GUIDs a list will use as photo file names.
     * Guid is left out of the list SELECT, so each getPhoto() would read it alone.
     *
     * Rendering the list is also a first touch: a listed record with an empty GUID and a
     * photo still on its legacy {id}.ext name is healed here (GUID created, file copied to the GUID name),
     * so the list links the GUID name directly. Records with no photo are never written.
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

        $guidless = [];
        foreach ($rows as $row) {
            $record = $byId[(int) ($row['Id'] ?? 0)] ?? null;
            if ($record === null) {
                continue;
            }
            $guid = $row['Guid'] ?? null;
            $guid = is_string($guid) && Photo::isGuid($guid) ? $guid : null;
            $record->rememberPhotoGuid($guid);
            if ($guid === null) {
                $guidless[] = $record;
            }
        }

        if ($guidless === []) {
            return;
        }
        $photoType = (new \ReflectionClass(static::class))->getShortName();
        foreach ($guidless as $record) {
            // Constructing the Photo performs the heal, and only when a legacy-named
            // file actually exists for the record.
            // The GUID was just read as empty: skip the per-row lookup.
            $photo = new Photo($photoType, (int) $record->getId(), null, true);
            if ($photo->getGuid() !== null) {
                $record->rememberPhotoGuid($photo->getGuid());
            }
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
