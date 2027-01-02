<?php

namespace ChurchCRM\Exceptions;

/**
 * Thrown when finance import matches or totals at commit differ from the
 * preview the treasurer approved, carrying the recomputed preview so the
 * treasurer can re-confirm with the new numbers before anything is saved.
 */
class FinanceImportPreviewChangedException extends \RuntimeException
{
    /** @param array<string, mixed> $preview the preview recomputed at commit time */
    public function __construct(public readonly array $preview, string $message)
    {
        parent::__construct($message);
    }
}
