<?php

namespace ChurchCRM\Backup;

class RestoreNewerBackupException extends \RuntimeException
{
    public function __construct(public readonly string $backupVersion, public readonly string $runningVersion)
    {
        parent::__construct("The backup is from ChurchCRM $backupVersion, newer than the running $runningVersion");
    }
}
