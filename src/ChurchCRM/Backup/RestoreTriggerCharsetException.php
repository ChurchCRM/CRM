<?php

namespace ChurchCRM\Backup;

/**
 * A custom trigger in the live database whose text a rollback could not send back unchanged.
 */
class RestoreTriggerCharsetException extends \RuntimeException
{
    public function __construct(public readonly string $trigger, public readonly string $characterSet)
    {
        parent::__construct("Trigger $trigger was created with character set $characterSet, which a rollback cannot send its text in");
    }
}
