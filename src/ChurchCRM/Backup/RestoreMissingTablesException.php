<?php

namespace ChurchCRM\Backup;

class RestoreMissingTablesException extends \RuntimeException
{
    /**
     * @param string[] $tables
     */
    public function __construct(public readonly array $tables)
    {
        parent::__construct('The backup does not have these tables: ' . implode(', ', $tables));
    }
}
