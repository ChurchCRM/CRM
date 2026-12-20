<?php

namespace ChurchCRM\Exceptions;

/**
 * Thrown when one or more CSV records cannot be read, carrying every record's reason.
 */
class ImportRowsInvalidException extends \InvalidArgumentException
{
    /** @param array<int, string> $errors reason per CSV record number */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode("\n", $errors));
    }
}
