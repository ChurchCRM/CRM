<?php

namespace ChurchCRM\Exceptions;

/**
 * A refused finance import commit that the treasurer can repair by returning
 * to an earlier wizard step (4 Match families, 5 Map funds).
 */
class FinanceImportRepairException extends \InvalidArgumentException
{
    public function __construct(public readonly int $repairStep, string $message)
    {
        parent::__construct($message);
    }
}
