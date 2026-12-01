<?php

namespace ChurchCRM\model\ChurchCRM;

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
     * The GUID for photo file names (#10195), or null when it cannot be read, for example on a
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
